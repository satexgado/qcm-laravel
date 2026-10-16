<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Services\NetworkInfo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Page « Salle » à projeter au tableau : adresse en grand, QR code, nom du Wi-Fi, fiche A4.
 * Publique et en lecture seule : elle n'affiche que ce que les participants doivent connaître pour se connecter
 * (pas de déconnexion automatique sur le vidéoprojecteur).
 */
class RoomController extends Controller
{
    public function __construct(private NetworkInfo $net)
    {
    }

    /** @return array<string, mixed> */
    public static function stateFor(NetworkInfo $net, int $port): array
    {
        $sel = $net->selected();
        $address = $sel['address'] ?? null;
        $announced = Setting::get('room.announced');
        $url = $address ? NetworkInfo::url($address, $port) : null;

        return [
            'address' => $address,
            'port' => $port,
            'url' => $url,
            'qr' => $url ? Cache::remember('qr:'.md5($url), 3600, fn () => NetworkInfo::qrSvg($url)) : null,
            'wifi' => $net->wifiName() ?: null,
            'candidates' => array_map(fn ($c) => ['address' => $c['address'], 'label' => $c['label'], 'selected' => $c['address'] === $address], $net->candidates()),
            // « changed » : l'adresse n'est plus celle qui a été annoncée aux participants (réseau reconnecté, DHCP…).
            'changed' => (bool) ($announced && $address !== $announced),
            'announced' => $announced ? NetworkInfo::url($announced, $port) : null,
            'checked_at' => now()->format('H:i:s'),
            // Noms mémorisables (mDNS), en plus de l'adresse numérique : le nom court choisi, et le nom du PC.
            'names' => $address ? self::friendlyNames($port) : [],
        ];
    }

    /** @return array<int, string> */
    public static function friendlyNames(int $port): array
    {
        $suffix = $port === 80 ? '' : ':'.$port;
        $names = [];
        if (Setting::mdnsEnabled()) {
            $names[] = 'http://'.Setting::mdnsName().'.local'.$suffix;
        }
        $host = strtolower((string) gethostname());
        if ($host !== '' && preg_match('/^[a-z0-9-]{1,63}$/', $host)) {
            $names[] = 'http://'.$host.'.local'.$suffix;
        }

        return array_values(array_unique($names));
    }

    public function show(Request $request)
    {
        $state = self::stateFor($this->net, $request->getPort());
        // Quand la page est ouverte depuis le PC serveur, ce qui s'affiche EST l'adresse annoncée.
        if ($state['address'] && $this->net->isLocalRequest($request->ip())) {
            Setting::set('room.announced', $state['address']);
            $state['changed'] = false;
        }

        return view('room', ['state' => $state, 'title' => Setting::get('title')]);
    }

    public function state(Request $request): JsonResponse
    {
        return response()->json(self::stateFor($this->net, $request->getPort()))->header('Cache-Control', 'no-store');
    }

    /** L'admin confirme qu'il a prévenu les participants de la nouvelle adresse. */
    public function acknowledge(Request $request)
    {
        $sel = $this->net->selected();
        if ($sel) {
            Setting::set('room.announced', $sel['address']);
        }

        return $request->expectsJson() ? response()->json(['ok' => true]) : back()->with('status', 'Nouvelle adresse notée.');
    }
}