<#
  ARRÊT PROPRE du QCM : demande au lanceur de s'arrêter (sauvegarde finale incluse) ; s'il ne répond pas ou n'existe plus,
  nettoie les processus restants (serveur et planificateur du QCM uniquement : le WAMP habituel n'est jamais touché).
#>
param([int]$WaitSeconds = 60)
$ErrorActionPreference = 'Stop'
. "$PSScriptRoot\common.ps1"

$pidFile = Join-Path $script:Runtime 'lanceur.pid'
$flag = Join-Path $script:Runtime 'stop.flag'

if (Test-Path $pidFile) {
    $p = [int](Get-Content $pidFile -ErrorAction SilentlyContinue)
    if (Test-Alive $p) {
        Write-Host 'Arrêt demandé au lanceur (sauvegarde finale puis arrêt)...'
        Set-Content -Path $flag -Value (Get-Date -Format o)
        $until = (Get-Date).AddSeconds($WaitSeconds)
        while ((Test-Alive $p) -and (Get-Date) -lt $until) { Start-Sleep -Milliseconds 500 }
        if (-not (Test-Alive $p)) { Write-Host 'QCM arrêté proprement.' -ForegroundColor Green } else { Write-Host 'Le lanceur ne répond pas : arrêt forcé.' -ForegroundColor Yellow; Stop-Tree $p }
    }
}

# Processus orphelins (arrêt brutal, fenêtre fermée de force…) : reconnus à leur ligne de commande.
$orph = @(Get-CimInstance Win32_Process -ErrorAction SilentlyContinue | Where-Object {
        ($_.Name -eq 'httpd.exe' -and $_.CommandLine -like '*httpd-qcm.conf*') -or ($_.Name -eq 'php.exe' -and $_.CommandLine -like '*schedule:work*' -and $_.CommandLine -like "*$($script:Project)*") -or ($_.Name -eq 'php.exe' -and $_.CommandLine -like '*mdns-responder.php*')
    })
foreach ($o in $orph) { Write-Host "Nettoyage d'un processus resté actif : $($o.Name) ($($o.ProcessId))" -ForegroundColor Yellow; Stop-Tree $o.ProcessId }
foreach ($f in @($pidFile, $flag, (Join-Path $script:Runtime 'httpd.pid'))) { if (Test-Path $f) { [IO.File]::Delete($f) } }
if (Test-Path (Join-Path $script:Project 'bootstrap\cache\config.php')) {   # caches de la session : à retirer (sinon php artisan test viserait la vraie base)
    try { $w = Find-QcmRuntime; Invoke-QcmArtisan $w @('optimize:clear') | Out-Null } catch {}
}
Write-Host 'Le QCM est arrêté.' -ForegroundColor Green
