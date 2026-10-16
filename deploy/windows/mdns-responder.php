<?php

/**
 * Répondeur mDNS du QCM : fait répondre « qcm.local » (nom réglable) avec l'adresse IP du PC sur le réseau, pour que les
 * participants puissent taper http://qcm.local:8080 au lieu d'une adresse numérique. Lancé en arrière-plan par lancer-qcm.ps1
 * (php.exe de WAMP, extension « sockets »), arrêté avec lui. IPv4 uniquement. Ne répond qu'aux questions sur SON nom.
 *
 * Réglages relus dans la base toutes les 10 s (Réglages › Réseau) : activé/désactivé, nom court ; l'adresse suit le réseau.
 */

use App\Services\Mdns;
use App\Services\NetworkInfo;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

const MDNS_GROUP = '224.0.0.251';
const MDNS_PORT = 5353;

function out(string $m): void
{
    fwrite(STDOUT, '['.date('Y-m-d H:i:s').'] '.$m.PHP_EOL);
}

if (! extension_loaded('sockets')) {
    out('Extension PHP « sockets » absente : répondeur mDNS impossible.');
    exit(2);
}

$sock = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
socket_set_option($sock, SOL_SOCKET, SO_REUSEADDR, 1);   // coexiste avec le service mDNS de Windows
if (! @socket_bind($sock, '0.0.0.0', MDNS_PORT)) {
    out('Impossible de se lier au port UDP 5353 : '.socket_strerror(socket_last_error($sock)));
    exit(3);
}
if (! @socket_set_option($sock, IPPROTO_IP, MCAST_JOIN_GROUP, ['group' => MDNS_GROUP, 'interface' => 0])) {
    out('Abonnement au groupe multicast impossible : '.socket_strerror(socket_last_error($sock)));
    exit(4);
}
@socket_set_option($sock, IPPROTO_IP, IP_MULTICAST_TTL, 255);
out('Répondeur mDNS démarré (UDP 5353).');

$refreshAt = 0;
$enabled = true;
$name = 'qcm.local';
$ip = null;
$announced = null;

while (true) {
    if (time() >= $refreshAt) {
        $refreshAt = time() + 10;
        try {
            $s = DB::table('settings')->whereIn('key', ['room.mdns', 'room.mdns_name'])->pluck('value', 'key');
            $enabled = (string) ($s['room.mdns'] ?? '1') !== '0';
            $short = strtolower((string) ($s['room.mdns_name'] ?? 'qcm'));
            $name = (preg_match('/^[a-z0-9-]{1,30}$/', $short) ? $short : 'qcm').'.local';
            $ip = app(NetworkInfo::class)->selected()['address'] ?? null;
        } catch (Throwable $e) {
            out('Lecture des réglages impossible : '.$e->getMessage());
        }
        // Annonce spontanée quand le nom ou l'adresse change (met à jour les caches des appareils).
        if ($enabled && $ip && $announced !== $name.'|'.$ip) {
            $announced = $name.'|'.$ip;
            out("« $name » → $ip");
            @socket_sendto($sock, Mdns::answer($name, $ip), strlen(Mdns::answer($name, $ip)), 0, MDNS_GROUP, MDNS_PORT);
        }
    }

    $read = [$sock];
    $w = $e = null;
    if (@socket_select($read, $w, $e, 1) < 1) {
        continue;
    }
    $buf = '';
    $from = '';
    $port = 0;
    if (! @socket_recvfrom($sock, $buf, 9000, 0, $from, $port) || ! $enabled || ! $ip) {
        continue;
    }

    $qs = Mdns::questions($buf);
    if (! $qs || ! Mdns::wants($qs, $name)) {
        continue;
    }
    $legacy = $port !== MDNS_PORT;   // résolveur « ancien » : réponse unicast avec son identifiant et sa question
    $asked = array_values(array_filter($qs, fn ($q) => strcasecmp($q['name'], $name) === 0))[0];
    if ($legacy) {
        $id = unpack('nid', $buf)['id'];
        $pkt = Mdns::answer($name, $ip, 120, ['id' => $id, 'raw' => $asked['raw']]);
        @socket_sendto($sock, $pkt, strlen($pkt), 0, $from, $port);
    } else {
        $pkt = Mdns::answer($name, $ip);
        $unicast = $asked['unicast'];
        @socket_sendto($sock, $pkt, strlen($pkt), 0, $unicast ? $from : MDNS_GROUP, $unicast ? $port : MDNS_PORT);
    }
}
