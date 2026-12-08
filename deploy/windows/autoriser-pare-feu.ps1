<#
  Autorise le serveur du QCM (httpd.exe fourni avec la version portable, sinon celui de WAMP) à recevoir les connexions des
  téléphones sur le réseau PRIVÉ. À exécuter UNE FOIS par PC, en administrateur (le .bat s'en charge : il demande la confirmation
  Windows), et de nouveau si le dossier du QCM est déplacé.
  La règle est liée au programme (pas à un port) : elle reste valable si le port change, et n'ouvre rien d'autre.
#>
param([string]$WampDir = 'C:\wamp64')
$ErrorActionPreference = 'Stop'
. "$PSScriptRoot\common.ps1"

$wamp = Find-QcmRuntime $WampDir
Write-Host "Serveur autorisé : $($wamp.HttpdExe)"
$name = 'QCM - Apache dedie (reseau local)'

# Retire les anciennes règles du QCM qui visent CE programme ou un programme disparu (dossier déplacé) ; garde les autres
# (WAMP et version portable peuvent coexister sur le même PC).
function Remove-StaleQcmRules([string]$DisplayName, [string]$Program) {
    foreach ($r in @(Get-NetFirewallRule -DisplayName $DisplayName -ErrorAction SilentlyContinue)) {
        $p = try { ($r | Get-NetFirewallApplicationFilter -ErrorAction Stop).Program } catch { $null }
        if (-not $p -or -not (Test-Path $p) -or ([IO.Path]::GetFullPath($p) -eq [IO.Path]::GetFullPath($Program))) { $r | Remove-NetFirewallRule }
    }
}

Remove-StaleQcmRules $name $wamp.HttpdExe
New-NetFirewallRule -DisplayName $name -Direction Inbound -Action Allow -Protocol TCP -Program $wamp.HttpdExe `
    -Profile Private, Domain -Description "Permet aux appareils du réseau local d'ouvrir le QCM (serveur Apache dédié)." | Out-Null
Write-Host "Règle créée : les appareils du réseau PRIVÉ peuvent maintenant joindre le QCM." -ForegroundColor Green

# Nom mémorisable « qcm.local » (mDNS) : UDP 5353 entrant, pour le php.exe du répondeur.
$nameMdns = 'QCM - nom qcm.local (mDNS)'
Remove-StaleQcmRules $nameMdns $wamp.PhpExe
New-NetFirewallRule -DisplayName $nameMdns -Direction Inbound -Action Allow -Protocol UDP -LocalPort 5353 -Program $wamp.PhpExe `
    -Profile Private, Domain -Description "Permet aux appareils du réseau local de trouver le QCM par son nom (qcm.local)." | Out-Null
Write-Host "Règle créée : le nom « qcm.local » peut être résolu par les appareils du réseau PRIVÉ." -ForegroundColor Green

$lan = Get-LanIPv4
if ($lan) {
    $cat = Get-NetworkCategory $lan.Interface
    Write-Host ("Réseau actuel : {0} (profil : {1})" -f $lan.Interface, $cat)
    if ($cat -eq 'Public') {
        Write-Host "Ce réseau est en profil 'Public' : Windows bloque alors les connexions entrantes, même avec la règle." -ForegroundColor Yellow
        $rep = Read-Host "Le passer en profil 'Privé' maintenant ? (O/N)"
        if ($rep -match '^[oOyY]') {
            Set-NetConnectionProfile -InterfaceAlias $lan.Interface -NetworkCategory Private
            Write-Host "Profil changé en 'Privé'." -ForegroundColor Green
        }
    }
}
