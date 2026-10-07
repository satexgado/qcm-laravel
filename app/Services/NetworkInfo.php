<?php

namespace App\Services;

use App\Models\Setting;
use BaconQrCode\Encoder\Encoder;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Adresse(s) du PC serveur sur le réseau local, trouvée AUTOMATIQUEMENT (pas d'IP fixe à configurer dans la box).
 *
 * Sources (toutes locales, aucune ne demande internet) :
 *  - net_get_interfaces() de PHP : toutes les adresses IPv4 et leur état (rapide, tous systèmes) ;
 *  - table de routage (`route print -4`, indépendante de la langue) : quelle interface porte la route par défaut et sa
 *    métrique = la connexion que Windows considère comme principale (rapide) ;
 *  - PowerShell (lent : ~6 s), seulement pour les NOMS (Wi-Fi/Ethernet, carte virtuelle ?) : lancé en arrière-plan, mis en cache.
 *
 * Classement (voir rank()) : IPv4 privée + interface active + route par défaut > Ethernet/Wi-Fi > cartes virtuelles/VPN ;
 * 169.254.x.x (pas de réseau) et 127.x sont exclues. L'admin peut imposer une adresse dans Réglages.
 */
class NetworkInfo
{
    private const VIRTUAL = '/VMware|VirtualBox|Hyper-V|vEthernet|WSL|Docker|Tailscale|ZeroTier|OpenVPN|TAP-|Wintun|WireGuard|Bluetooth|VPN|Npcap|Loopback|Virtual|Teredo|isatap/i';

    public function __construct(
        private ?Closure $ifaces = null,   // fn(): array<int, array{address:string, up:bool}>
        private ?Closure $routes = null,   // fn(): array<string, int>  adresse d'interface => métrique de la route par défaut
        private ?Closure $names = null,    // fn(): array<string, array{alias?:string, description?:string, media?:string, virtual?:bool}>  par adresse
        private ?Closure $ssid = null,     // fn(): ?string
        private ?Closure $own = null,      // fn(): array<int, string>  toutes les adresses du PC (IPv4 + IPv6)
    ) {
        $this->ifaces ??= fn () => self::phpInterfaces();
        $this->routes ??= fn () => self::windowsDefaultRoutes();
        $this->names ??= fn () => self::cachedPowerShellNames();
        $this->ssid ??= fn () => self::windowsSsid();
        $this->own ??= fn () => self::allOwnAddresses();
    }

    // ------------------------------------------------------------------ classement (fonction pure, testée)

    public static function isPrivate(string $ip): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return false;
        }
        [$a, $b] = array_map('intval', explode('.', $ip));

        return $a === 10 || ($a === 172 && $b >= 16 && $b <= 31) || ($a === 192 && $b === 168);
    }

    public static function isLinkLocal(string $ip): bool
    {
        return str_starts_with($ip, '169.254.');
    }

    /**
     * @param  array<int, array{address:string, up:bool, alias?:?string, description?:?string, media?:?string, virtual?:?bool, metric?:?int}>  $raw
     * @return array<int, array<string, mixed>> candidats triés du meilleur au moins bon
     */
    public static function rank(array $raw): array
    {
        $out = [];
        foreach ($raw as $r) {
            $ip = $r['address'];
            if (! ($r['up'] ?? false) || ! self::isPrivate($ip) || self::isLinkLocal($ip)) {
                continue;
            }
            $text = trim(($r['alias'] ?? '').' '.($r['description'] ?? '').' '.($r['media'] ?? ''));
            $virtual = ($r['virtual'] ?? null) === true || preg_match(self::VIRTUAL, $text) === 1;
            $type = match (true) {
                $virtual => 'virtuelle',
                (bool) preg_match('/802\.11|wi-?fi|wlan|wireless/i', $text) => 'wifi',
                (bool) preg_match('/802\.3|ethernet|gbe|lan/i', $text) => 'ethernet',
                default => 'autre',
            };
            $metric = $r['metric'] ?? null;
            $score = 0;
            $score += $metric !== null ? 100 - min(50, intdiv($metric, 20)) : 0;   // route par défaut (le plus petit = connexion principale)
            $score += match ($type) { 'ethernet' => 12, 'wifi' => 10, default => 0 };
            $score -= $type === 'virtuelle' ? 200 : 0;

            // Libellé lisible : « Wi-Fi · connexion principale » (le type n'est répété que s'il n'est pas déjà dans le nom)
            $extra = match (true) { $type === 'virtuelle' => 'carte virtuelle / VPN', $metric !== null => 'connexion principale', default => null };
            $alias = $r['alias'] ?? match ($type) { 'wifi' => 'Wi-Fi', 'ethernet' => 'Câble', default => 'Interface' };

            $out[] = [
                'address' => $ip, 'interface' => $r['alias'] ?? null, 'description' => $r['description'] ?? null, 'type' => $type,
                'metric' => $metric, 'score' => $score, 'label' => $alias.($extra ? ' · '.$extra : ''),
            ];
        }
        usort($out, fn ($a, $b) => [$b['score'], $a['address']] <=> [$a['score'], $b['address']]);

        return $out;
    }

    // ------------------------------------------------------------------ API

    /** @return array<int, array<string, mixed>> */
    public function candidates(): array
    {
        $routes = ($this->routes)();
        $names = ($this->names)();
        $raw = [];
        foreach (($this->ifaces)() as $i) {
            $raw[] = $i + ($names[$i['address']] ?? []) + ['metric' => $routes[$i['address']] ?? null];
        }

        return self::rank($raw);
    }

    /** Adresse retenue : celle imposée par l'admin si elle existe encore, sinon la meilleure détectée. @return ?array<string, mixed> */
    public function selected(): ?array
    {
        $c = $this->candidates();
        $forced = Setting::get('room.selected_ip');
        if ($forced) {
            foreach ($c as $x) {
                if ($x['address'] === $forced) {
                    return $x + ['forced' => true];
                }
            }
        }

        return $c[0] ?? null;
    }

    public function wifiName(): ?string
    {
        $manual = trim((string) Setting::get('room.wifi_name', ''));

        return $manual !== '' ? $manual : Cache::remember('net.ssid', 10, fn () => ($this->ssid)() ?: '');
    }

    /** Adresse(s) du PC lui-même (une page demandée par l'IP du PC arrive avec cette adresse comme origine). @return array<int, string> */
    public function ownAddresses(): array
    {
        return array_values(array_unique(array_merge(['127.0.0.1', '::1'], ($this->own)())));
    }

    /** La requête vient-elle du PC serveur lui-même (localhost OU sa propre adresse réseau) ? */
    public function isLocalRequest(?string $remoteAddr): bool
    {
        if ($remoteAddr === null || $remoteAddr === '') {
            return false;
        }
        $remoteAddr = explode('%', $remoteAddr)[0];   // IPv6 : retire l'identifiant de zone (fe80::1%12)

        return in_array($remoteAddr, $this->ownAddresses(), true);
    }

    public static function url(string $address, int $port): string
    {
        return 'http://'.$address.($port === 80 ? '' : ':'.$port);
    }

    // ------------------------------------------------------------------ QR codes (hors ligne)

    public static function qrSvg(string $text, int $size = 360): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle($size, 2), new SvgImageBackEnd));

        return preg_replace('/^<\?xml[^>]*\?>\s*/', '', $writer->writeString($text));
    }

    /** Matrice du QR (lignes de 0/1) pour l'affichage en console. @return array<int, array<int, int>> */
    public static function qrMatrix(string $text): array
    {
        $m = Encoder::encode($text, \BaconQrCode\Common\ErrorCorrectionLevel::M(), 'UTF-8')->getMatrix();
        $rows = [];
        for ($y = 0; $y < $m->getHeight(); $y++) {
            $row = [];
            for ($x = 0; $x < $m->getWidth(); $x++) {
                $row[] = $m->get($x, $y);
            }
            $rows[] = $row;
        }

        return $rows;
    }

    // ------------------------------------------------------------------ sources par défaut

    /** Toutes les adresses du PC, IPv4 et IPv6, y compris celles d'interfaces inactives. @return array<int, string> */
    public static function allOwnAddresses(): array
    {
        $out = [];
        foreach ((function_exists('net_get_interfaces') ? @net_get_interfaces() : false) ?: [] as $i) {
            foreach ($i['unicast'] ?? [] as $u) {
                if (! empty($u['address'])) {
                    $out[] = explode('%', $u['address'])[0];
                }
            }
        }

        return array_values(array_unique($out));
    }

    /** @return array<int, array{address:string, up:bool}> */
    public static function phpInterfaces(bool $withLoopback = false): array
    {
        $out = [];
        foreach ((function_exists('net_get_interfaces') ? @net_get_interfaces() : false) ?: [] as $name => $i) {
            foreach ($i['unicast'] ?? [] as $u) {
                $ip = $u['address'] ?? null;
                if (($u['family'] ?? 0) === 2 && $ip && ($withLoopback || ! str_starts_with($ip, '127.'))) {
                    $out[] = ['address' => $ip, 'up' => (bool) ($i['up'] ?? false)];
                }
            }
        }

        return $out;
    }

    /** `route print -4` : routes par défaut (0.0.0.0/0) → [adresse de l'interface => métrique]. @return array<string, int> */
    public static function windowsDefaultRoutes(): array
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return [];
        }
        $txt = (string) @shell_exec('route print -4 2>NUL');
        preg_match_all('/^\s*0\.0\.0\.0\s+0\.0\.0\.0\s+\S+\s+(\d+\.\d+\.\d+\.\d+)\s+(\d+)/m', $txt, $m, PREG_SET_ORDER);
        $routes = [];
        foreach ($m as $r) {
            $routes[$r[1]] = min($routes[$r[1]] ?? PHP_INT_MAX, (int) $r[2]);
        }

        return $routes;
    }

    /** Nom du Wi-Fi connecté (Windows : netsh, indépendant de la langue pour la ligne « SSID »). */
    public static function windowsSsid(): ?string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return null;
        }
        $txt = (string) @shell_exec('netsh wlan show interfaces 2>NUL');
        // « SSID » mais pas « BSSID »
        // En français le « : » est précédé d'une espace insécable (U+00A0), que \s ne reconnaît pas.
        if (preg_match('/^\s*SSID[\s\x{00A0}]*:[\s\x{00A0}]*(.+?)[\s\x{00A0}]*$/miu', $txt, $m) || preg_match('/^\s*SSID[\s\xA0]*:[\s\xA0]*(.+?)[\s\xA0]*$/mi', $txt, $m)) {
            $enc = mb_detect_encoding($m[1], ['UTF-8', 'Windows-1252', 'CP850'], true) ?: 'Windows-1252';

            return $enc === 'UTF-8' ? $m[1] : mb_convert_encoding($m[1], 'UTF-8', $enc);
        }

        return null;
    }

    /**
     * Noms des interfaces (PowerShell, ~6 s) : jamais attendu pendant une requête web. Un fichier de cache (10 min) est lu ;
     * s'il manque ou s'il est périmé, une mise à jour est lancée en arrière-plan et sera disponible à la prochaine demande.
     *
     * @return array<string, array{alias?:string, description?:string, media?:string, virtual?:bool}>
     */
    public static function cachedPowerShellNames(): array
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return [];
        }
        $file = storage_path('runtime/netinfo-names.json');
        $fresh = is_file($file) && time() - filemtime($file) < 600;
        if (! $fresh) {
            self::refreshNamesInBackground($file);
        }
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($data) ? $data : [];
    }

    private static function refreshNamesInBackground(string $file): void
    {
        $lock = $file.'.lock';
        if (is_file($lock) && time() - filemtime($lock) < 60) {
            return;   // une mise à jour est déjà en cours
        }
        @touch($lock);
        $ps = '$r=@(Get-NetIPConfiguration | ForEach-Object { $c=$_; $c.IPv4Address | ForEach-Object { [pscustomobject]@{ ip=$_.IPAddress; alias=$c.InterfaceAlias; description=$c.InterfaceDescription; media=[string]$c.NetAdapter.PhysicalMediaType; virtual=[bool]$c.NetAdapter.Virtual } } });'
            .'$m=@{}; foreach($x in $r){ $m[$x.ip]=@{alias=$x.alias;description=$x.description;media=$x.media;virtual=$x.virtual} };'
            .'[IO.File]::WriteAllText(\''.str_replace("'", "''", $file).'\', (ConvertTo-Json -InputObject $m -Compress -Depth 4), (New-Object Text.UTF8Encoding $false))';
        // « start /B » : lancé en arrière-plan, la requête web n'attend pas.
        @pclose(@popen('start "" /B powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -EncodedCommand '.base64_encode(mb_convert_encoding($ps, 'UTF-16LE', 'UTF-8')).' >NUL 2>&1', 'r'));
    }

    /** Version synchrone (console, au démarrage) : attend PowerShell et met à jour le cache des noms. */
    public static function refreshNamesNow(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return;
        }
        $file = storage_path('runtime/netinfo-names.json');
        @mkdir(dirname($file), 0775, true);
        $ps = '$r=@(Get-NetIPConfiguration | ForEach-Object { $c=$_; $c.IPv4Address | ForEach-Object { [pscustomobject]@{ ip=$_.IPAddress; alias=$c.InterfaceAlias; description=$c.InterfaceDescription; media=[string]$c.NetAdapter.PhysicalMediaType; virtual=[bool]$c.NetAdapter.Virtual } } });'
            .'$m=@{}; foreach($x in $r){ $m[$x.ip]=@{alias=$x.alias;description=$x.description;media=$x.media;virtual=$x.virtual} }; [Console]::OutputEncoding=[Text.Encoding]::UTF8; ConvertTo-Json -InputObject $m -Compress -Depth 4';
        $out = (string) @shell_exec('powershell.exe -NoProfile -NonInteractive -ExecutionPolicy Bypass -EncodedCommand '.base64_encode(mb_convert_encoding($ps, 'UTF-16LE', 'UTF-8')).' 2>NUL');
        if (is_array(json_decode($out, true))) {
            file_put_contents($file, trim($out));
        }
    }
}
