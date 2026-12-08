<#
  PHASE 0 - Prototype jetable : démarre une instance Apache DÉDIÉE (binaires de WAMP, PHP 8.3, php.ini sans Xdebug)
  qui sert l'application sur toutes les interfaces réseau, puis fait quelques vérifications.
  Le vrai lanceur (double-clic) arrive en phase 6 et réutilise ces briques.

  Utilisation :   powershell -ExecutionPolicy Bypass -File deploy\windows\demarrer-test.ps1
                  powershell -ExecutionPolicy Bypass -File deploy\windows\demarrer-test.ps1 -Stop
#>
param(
    [string]$WampDir = 'C:\wamp64',
    [int]$Port = 0,
    [switch]$Stop,
    [switch]$NoTest,
    [string[]]$EnvVar = @(),   # ex. -EnvVar 'SESSION_DRIVER=database','APP_DEBUG=true' (prioritaires sur .env) : sert à comparer des profils
    [switch]$Optimize          # met configuration, routes et vues en cache avant de démarrer (évite la relecture de .env à chaque requête)
)
$ErrorActionPreference = 'Stop'
. "$PSScriptRoot\common.ps1"

$pidFile = Join-Path $script:Runtime 'launcher.pid'

if ($Stop) {
    if (Test-Path $pidFile) {
        $p = [int](Get-Content $pidFile -ErrorAction SilentlyContinue)
        if ($p) { & taskkill.exe /PID $p /T /F | Out-Null }
        [IO.File]::Delete($pidFile)
        Write-Host 'Apache dédié arrêté.' -ForegroundColor Green
        # Enlève les caches (sinon php artisan test ou une modification de code utiliseraient d'anciennes routes)
        try { $w = Find-QcmRuntime $WampDir; Invoke-QcmArtisan $w @('optimize:clear') | Out-Null } catch {}
    } else { Write-Host "Rien à arrêter (pas de fichier $pidFile)." }
    return
}

if ((Test-Path $pidFile) -and (Get-Process -Id ([int](Get-Content $pidFile)) -ErrorAction SilentlyContinue)) {
    throw "Une instance tourne déjà (PID $(Get-Content $pidFile)). Arrêtez-la d'abord avec -Stop."
}
if (-not (Test-Path (Join-Path $script:Project 'public\build\manifest.json'))) {
    throw "Les assets compilés manquent (public\build). Lancez 'npm run build' une fois (avec internet) avant la salle."
}

$wamp = Find-QcmRuntime $WampDir
if ($Port -le 0) { $Port = Find-FreePort }
Write-Host ("Apache : {0}" -f $wamp.ApacheDir)
Write-Host ("PHP    : {0}  (mod_php)" -f $wamp.PhpName)
Write-Host ("Projet : {0}" -f $script:Project)
Write-Host ("Port   : {0}" -f $Port)

$conf = New-QcmConfig $wamp $Port

# 1) Contrôle de la syntaxe avant de démarrer
$check = (cmd /c "`"$($wamp.HttpdExe)`" -t -f `"$conf`" -d `"$($wamp.ApacheDir)`" 2>&1") -join "`n"
if ($check -notmatch 'Syntax OK') { throw "Configuration Apache invalide :`n$check" }
Write-Host 'Configuration Apache : Syntax OK' -ForegroundColor Green

# 2) Démarrage (fenêtre masquée) - le fichier .pid du lanceur sert à l'arrêt
#    Le dossier de PHP passe en tête du PATH du processus : ses DLL (openssl, sqlite, icu...) doivent être celles de CETTE version.
$env:PATH = "$($wamp.PhpDir);$env:PATH"
foreach ($kv in $EnvVar) { $k, $v = $kv -split '=', 2; [Environment]::SetEnvironmentVariable($k, $v, 'Process'); Write-Host ('Variable : {0}={1}' -f $k, $v) }
if ($Optimize) { Write-Host 'Mise en cache de la configuration, des routes et des vues...'; Invoke-QcmArtisan $wamp @('config:cache') | Out-Null; Invoke-QcmArtisan $wamp @('route:cache') | Out-Null; Invoke-QcmArtisan $wamp @('view:cache') | Out-Null }
$proc = Start-Process -FilePath $wamp.HttpdExe -ArgumentList @('-f', "`"$conf`"", '-d', "`"$($wamp.ApacheDir)`"") `
    -WorkingDirectory $script:Project -WindowStyle Hidden -PassThru
Set-Content -Path $pidFile -Value $proc.Id
if (-not (Wait-Port $Port 20)) {
    $err = if (Test-Path (Join-Path $script:Logs 'apache-error.log')) { (Get-Content (Join-Path $script:Logs 'apache-error.log') -Tail 15) -join "`n" } else { '(pas de journal)' }
    & taskkill.exe /PID $proc.Id /T /F | Out-Null
    throw "Apache n'a pas démarré sur le port $Port.`nDernières lignes du journal :`n$err"
}
Write-Host "Apache démarré (PID $($proc.Id))." -ForegroundColor Green

if ($NoTest) { return }

# 3) Vérifications
function Test-Url([string]$Url) {
    try {
        $r = Invoke-WebRequest -Uri $Url -UseBasicParsing -TimeoutSec 20 -Headers @{ 'Accept-Encoding' = 'gzip' }
        $enc = $r.Headers['Content-Encoding']
        return [pscustomobject]@{ Url = $Url; Statut = $r.StatusCode; Compression = $(if ($enc) { $enc } else { 'aucune' }); Taille = $r.RawContentLength; Ok = ($r.Content -match 'Passer mon') }
    } catch { return [pscustomobject]@{ Url = $Url; Statut = 'ERREUR'; Compression = '-'; Taille = 0; Ok = $false; Detail = $_.Exception.Message } }
}
Write-Host "`n== Réponses de l'application ==" -ForegroundColor Cyan
$results = @(Test-Url "http://127.0.0.1:$Port/")
$lan = Get-LanIPv4
if ($lan) { $results += Test-Url "http://$($lan.Address):$Port/" }
$results | Format-Table -AutoSize | Out-String | Write-Host

Write-Host '== Réseau ==' -ForegroundColor Cyan
if ($lan) {
    $cat = Get-NetworkCategory $lan.Interface
    Write-Host ("Adresse du PC sur le réseau : http://{0}:{1}   (interface : {2})" -f $lan.Address, $Port, $lan.Interface)
    Write-Host ("Profil réseau : {0}" -f $(if ($cat) { $cat } else { 'inconnu' }))
    if ($cat -eq 'Public') { Write-Host "ATTENTION : réseau en profil 'Public' -> le pare-feu bloquera les téléphones. Passez-le en 'Privé' (autoriser-pare-feu.bat)." -ForegroundColor Yellow }
} else { Write-Host "Aucune adresse réseau détectée (pas de Wi-Fi/câble avec passerelle)." -ForegroundColor Yellow }
if (Test-QcmFirewallRule) { Write-Host 'Pare-feu : règle QCM présente.' -ForegroundColor Green }
else { Write-Host "Pare-feu : AUCUNE règle pour le QCM -> les téléphones ne pourront pas se connecter. Lancez deploy\windows\autoriser-pare-feu.bat (une seule fois)." -ForegroundColor Yellow }
Write-Host "`nArrêt : powershell -ExecutionPolicy Bypass -File deploy\windows\demarrer-test.ps1 -Stop"
