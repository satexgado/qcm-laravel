<#
  DIAGNOSTIC RÉSEAU : « les téléphones n'arrivent pas à se connecter » → ce script cherche la cause et la dit en français.
  Peut être lancé serveur démarré ou arrêté (« Diagnostic reseau.bat »).
#>
param([string]$WampDir = 'C:\wamp64', [int]$Port = 0)
$ErrorActionPreference = 'Continue'
. "$PSScriptRoot\common.ps1"
try { [Console]::OutputEncoding = [Text.Encoding]::UTF8 } catch {}
$bad = 0

Write-Host ''; Write-Host '  DIAGNOSTIC DU QCM' -ForegroundColor Cyan

Write-Step '1. Installation'
try { $wamp = Find-QcmRuntime $WampDir; Write-Ok "Serveur : $(Get-QcmRuntimeLabel $wamp)"; if ($wamp.PhpName -notmatch '^php8\.[4-9]') { Write-Warn 'PHP 8.4 recommandé.' } } catch { Write-Ko $_.Exception.Message; $bad++; $wamp = $null }
if ($wamp) { $m = Get-MissingPhpExtensions $wamp; if ($m.Count) { Write-Ko "Extensions PHP manquantes : $($m -join ', ')"; $bad++ } else { Write-Ok 'Extensions PHP présentes' } }
if ($wamp) { if (Test-QcmPhpRuns $wamp) { Write-Ok 'PHP démarre (bibliothèques Visual C++ présentes)' } else { Write-Ko 'PHP ne démarre pas : installez « Microsoft Visual C++ 2015-2022 (x64) » (vc_redist.x64.exe, site de Microsoft).'; $bad++ } }
if ($script:Portable) { Write-Ok "Version portable, données dans : $script:Data" }
if (Test-QcmRemovableDrive) { Write-Warn 'Le QCM est sur une clé USB / un disque amovible : copiez-le sur le disque du PC pour une vraie session.' }

Write-Step '2. Serveur'
$pidFile = Join-Path $script:Runtime 'lanceur.pid'
$running = (Test-Path $pidFile) -and (Test-Alive ([int](Get-Content $pidFile -ErrorAction SilentlyContinue)))
if ($running) { Write-Ok 'Le lanceur est en cours d''exécution.' } else { Write-Warn 'Le QCM n''est pas lancé (double-clic sur « Lancer le QCM »).' }
if ($Port -le 0) {
    $conf = Join-Path $script:Runtime 'httpd-qcm.conf'
    if (Test-Path $conf) { $Port = [int]([regex]::Match((Get-Content $conf -Raw), 'Listen 0\.0\.0\.0:(\d+)').Groups[1].Value) }
    if ($Port -le 0) { $Port = 8080 }
}
$listen = Get-NetTCPConnection -State Listen -LocalPort $Port -ErrorAction SilentlyContinue
if ($listen) {
    if (@($listen | Where-Object { $_.LocalAddress -in '0.0.0.0', '::' }).Count) { Write-Ok "Le port $Port écoute sur TOUTES les interfaces réseau (les téléphones peuvent l'atteindre)." }
    else { Write-Ko "Le port $Port n'écoute que sur $($listen[0].LocalAddress) : les téléphones ne pourront pas se connecter."; $bad++ }
} elseif ($running) { Write-Ko "Le lanceur tourne mais rien n'écoute sur le port $Port : consultez $($script:Logs)\apache-error.log."; $bad++ }
try { $p = Invoke-WebRequest "http://127.0.0.1:$Port/ping" -UseBasicParsing -TimeoutSec 8; if ($p.Content -match 'QCM OK') { Write-Ok 'Le serveur répond sur ce PC (/ping : QCM OK).' } } catch { if ($running) { Write-Ko 'Le serveur ne répond pas sur ce PC.'; $bad++ } }

Write-Step '3. Réseau du PC'
$cfgs = @()
try { $cfgs = @(Get-NetIPConfiguration -ErrorAction Stop | Where-Object { $_.NetAdapter.Status -eq 'Up' -and $_.IPv4Address }) } catch {}
if (-not $cfgs.Count) { Write-Ko 'Aucune connexion réseau active : connectez le PC au Wi-Fi ou au câble de la salle.'; $bad++ }
$best = $null
foreach ($c in $cfgs) {
    $ip = $c.IPv4Address[0].IPAddress
    $cat = try { (Get-NetConnectionProfile -InterfaceAlias $c.InterfaceAlias -ErrorAction Stop).NetworkCategory } catch { '?' }
    $gw = if ($c.IPv4DefaultGateway) { 'passerelle ' + $c.IPv4DefaultGateway.NextHop } else { 'sans passerelle' }
    $virt = $c.InterfaceDescription -match 'VMware|VirtualBox|Hyper-V|vEthernet|WSL|Docker|Tailscale|ZeroTier|VPN|TAP'
    Write-Host ("    {0,-22} {1,-16} profil {2,-8} {3}{4}" -f $c.InterfaceAlias, $ip, $cat, $gw, $(if ($virt) { '  (carte virtuelle / VPN)' }))
    if ($c.IPv4DefaultGateway -and -not $virt -and -not $best) { $best = [pscustomobject]@{ Ip = $ip; Alias = $c.InterfaceAlias; Cat = $cat } }
    if ($cat -eq 'Public' -and -not $virt -and $ip -notlike '169.254.*') { Write-Ko "« $($c.InterfaceAlias) » est en profil réseau PUBLIC : Windows bloque les connexions entrantes. Lancez « Autoriser le pare-feu.bat » (il propose de le passer en Privé)."; $bad++ }
}
if ($best) { Write-Ok "Adresse à donner aux participants : http://$($best.Ip):$Port   (interface « $($best.Alias) »)" }
$ssid = [regex]::Match((netsh wlan show interfaces 2>$null | Out-String), '(?m)^\s*SSID[\s\u00A0]*:[\s\u00A0]*(.+?)\s*$').Groups[1].Value
if ($ssid) { Write-Ok "Wi-Fi connecté : $ssid" }

Write-Step '4. Pare-feu Windows'
switch (Get-QcmFirewallState $wamp) {
    'ok'    { Write-Ok 'Règle du QCM présente (réseaux privés).' }
    'autre' { Write-Ko 'La règle du QCM vise un autre emplacement (dossier déplacé ou copié ?) : les téléphones sont bloqués. Relancez UNE FOIS « Autoriser le pare-feu.bat ».'; $bad++ }
    default { Write-Ko 'Aucune règle pour le QCM : les téléphones sont bloqués. Lancez UNE FOIS « Autoriser le pare-feu.bat ».'; $bad++ }
}

Write-Step '5. Joignabilité par l''adresse réseau (depuis ce PC)'
if ($best -and $running) {
    try { $p = Invoke-WebRequest "http://$($best.Ip):$Port/ping" -UseBasicParsing -TimeoutSec 8; if ($p.Content -match 'QCM OK') { Write-Ok "http://$($best.Ip):$Port répond." } } catch { Write-Ko "http://$($best.Ip):$Port ne répond pas depuis ce PC."; $bad++ }
}

Write-Step '5b. Nom mémorisable (qcm.local)'
$mdnsProc = @(Get-CimInstance Win32_Process -ErrorAction SilentlyContinue | Where-Object { $_.Name -eq 'php.exe' -and $_.CommandLine -like '*mdns-responder.php*' })
if (Get-NetFirewallRule -DisplayName 'QCM - nom qcm.local (mDNS)' -ErrorAction SilentlyContinue) { Write-Ok 'Règle de pare-feu du nom mémorisable présente (UDP 5353).' } else { Write-Warn 'Pas de règle pour le nom qcm.local : relancez UNE FOIS « Autoriser le pare-feu.bat » (facultatif : l''adresse numérique et le QR code fonctionnent sans).' }
if ($mdnsProc.Count) {
    Write-Ok 'Le répondeur du nom mémorisable tourne.'
    $pg = (ping -n 1 -w 2500 qcm.local 2>$null) -join ' '
    if ($pg -match '\d+\.\d+\.\d+\.\d+') { Write-Ok "Ce PC résout bien « qcm.local » ($($Matches[0]))." } else { Write-Warn 'Ce PC ne résout pas « qcm.local » (nom désactivé dans Réglages, ou nom modifié ?). Les autres appareils peuvent différer.' }
} elseif ($running) { Write-Warn "Le répondeur du nom mémorisable ne tourne pas (désactivé dans Réglages ou erreur : voir $($script:Logs)\mdns.log). Sans gravité." }

Write-Step '6. Sauvegardes et journaux'
$backups = @(Get-ChildItem (Join-Path $script:Project 'storage\app\backups') -Filter 'qcm-*.zip' -ErrorAction SilentlyContinue | Sort-Object LastWriteTime -Descending)
if ($backups.Count) { $age = [int]((Get-Date) - $backups[0].LastWriteTime).TotalMinutes; if ($running -and $age -gt 30) { Write-Warn "Dernière sauvegarde il y a $age min." } else { Write-Ok "Dernière sauvegarde : il y a $age min ($($backups.Count) fichier(s))." } } else { Write-Warn 'Aucune sauvegarde pour l''instant.' }
$free = Get-FreeDiskMb $script:Project; if ($free -ne $null) { if ($free -lt 500) { Write-Warn "Espace disque faible : $free Mo." } else { Write-Ok "Espace disque : $free Mo libres." } }
$lg = Join-Path $script:Logs 'laravel.log'
if (Test-Path $lg) {
    # Seulement les erreurs des 2 dernières heures (le journal garde tout l'historique).
    $since = (Get-Date).AddHours(-2)
    $recent = @(Select-String -Path $lg -Pattern '^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\] \w+\.ERROR' -ErrorAction SilentlyContinue | Where-Object { [datetime]::ParseExact($_.Matches[0].Groups[1].Value, 'yyyy-MM-dd HH:mm:ss', $null) -gt $since })
    if ($recent.Count) { $l = $recent[-1].Line; Write-Warn "$($recent.Count) erreur(s) dans $($script:Logs)\laravel.log ces 2 dernières heures (dernière : $($l.Substring(0, [Math]::Min(120, $l.Length))))" } else { Write-Ok 'Aucune erreur récente dans le journal.' }
}
Write-Step '7. Performances du PC serveur'
$bat = @(Get-CimInstance Win32_Battery -ErrorAction SilentlyContinue)
if ($bat.Count -and $bat[0].BatteryStatus -eq 1) { Write-Warn 'Le PC fonctionne sur BATTERIE : branchez-le sur secteur (le processeur est bridé et la batterie peut se vider en pleine session).' } elseif ($bat.Count) { Write-Ok 'PC branché sur secteur.' }
$scheme = (powercfg /getactivescheme 2>$null) -join ' '
if ($scheme -match 'Économie|Economie|Power saver') { Write-Warn "Plan d'alimentation « Économie d'énergie » actif : choisissez « Performances élevées » ou « Équilibré » (Paramètres > Système > Alimentation)." } elseif ($scheme) { Write-Ok "Plan d'alimentation : $(($scheme -replace '.*\((.*)\).*', '$1'))" }
try {
    $excl = @((Get-MpPreference -ErrorAction Stop).ExclusionPath)
    $covered = @($excl | Where-Object { $_ -and $script:Project.StartsWith($_, [StringComparison]::OrdinalIgnoreCase) }).Count -gt 0
    if ($covered) { Write-Ok 'Dossier du QCM exclu de l''analyse en temps réel de Windows Defender.' }
    elseif ($excl.Count -eq 1 -and -not $excl[0]) { Write-Warn 'Le dossier du QCM n''est pas exclu de l''analyse en temps réel de Windows Defender (ou la liste est masquée sans droits administrateur). Voir GUIDE-INSTALLATION.md, « Antivirus ».' }
    else { Write-Warn 'Le dossier du QCM n''est pas exclu de l''analyse en temps réel de Windows Defender : cela peut ralentir. Voir GUIDE-INSTALLATION.md, « Antivirus ».' }
} catch { Write-Warn 'Windows Defender : exclusions non lisibles (droits administrateur requis). Voir GUIDE-INSTALLATION.md, « Antivirus ».' }
if (Test-Path $lg) {
    $slow = @(Select-String -Path $lg -Pattern 'Requête lente' -ErrorAction SilentlyContinue | Where-Object { $_.Line -match '^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\]' -and [datetime]::ParseExact($Matches[1], 'yyyy-MM-dd HH:mm:ss', $null) -gt (Get-Date).AddHours(-1) })
    if ($slow.Count -gt 20) { Write-Warn "$($slow.Count) requête(s) lente(s) (> 300 ms) cette dernière heure : voir « Requête lente » dans $($script:Logs)\laravel.log." } else { Write-Ok 'Peu ou pas de requêtes lentes cette dernière heure.' }
}
Write-Host ''
if ($best) {
    Write-Host '  TEST A FAIRE DEPUIS UN TELEPHONE (connecté au même Wi-Fi) :' -ForegroundColor Cyan
    Write-Host "     ouvrir  http://$($best.Ip):$Port/ping      -> doit afficher « QCM OK »" -ForegroundColor White
    Write-Host '     - « QCM OK » : tout est bon.' 
    Write-Host '     - page qui ne charge pas alors que ce diagnostic est vert : « isolation des clients » activée sur la box / le routeur'
    Write-Host '       (option « AP isolation », « isolation Wi-Fi », « réseau invité »). Désactivez-la ou utilisez le Wi-Fi principal.'
}
Write-Host ''
if ($bad) { Write-Host "  => $bad problème(s) trouvé(s) (lignes [KO] ci-dessus)." -ForegroundColor Red } else { Write-Host '  => Aucun problème détecté côté PC.' -ForegroundColor Green }