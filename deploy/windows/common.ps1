# Fonctions communes aux scripts Windows du QCM (dot-sourcées : . "$PSScriptRoot\common.ps1").
# Compatible Windows PowerShell 5.1 (celui livré avec Windows 10/11). Aucun droit administrateur requis,
# sauf pour la règle de pare-feu (autoriser-pare-feu.ps1).

$script:Project = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path

# Version PORTABLE (voir App\Support\DataDir) : QCM\runtime (Apache + PHP fournis), QCM\application (ce projet), QCM\donnees (.env,
# database.sqlite, storage). Installation classique : tout reste dans le dossier du projet, Apache et PHP viennent de WAMP.
$script:Root     = Split-Path $script:Project -Parent
$script:Portable = ((Split-Path $script:Project -Leaf) -eq 'application') -and (Test-Path (Join-Path $script:Root 'donnees'))
$script:Data     = if ($script:Portable) { Join-Path $script:Root 'donnees' } else { $script:Project }
$script:Storage  = Join-Path $script:Data 'storage'
$script:EnvFile  = Join-Path $script:Data '.env'
$script:DbFile   = if ($script:Portable) { Join-Path $script:Data 'database.sqlite' } else { Join-Path $script:Project 'database\database.sqlite' }
$script:Runtime  = Join-Path $script:Storage 'runtime'
$script:Logs     = Join-Path $script:Storage 'logs'
if ($script:Portable) { $env:QCM_DATA_DIR = $script:Data }   # les processus PHP lancés d'ici visent la même base
# php.ini dédié pour TOUS les PHP lancés d'ici, y compris ceux que PHP relance lui-même (schedule:work exécute chaque tâche
# dans un nouveau php.exe, sans « -c ») : sinon ils prendraient le php.ini de WAMP (Xdebug) ou, en portable, aucun (sans mbstring).
$env:PHPRC = Join-Path $script:Runtime 'php.ini'

function Write-Utf8NoBom([string]$Path, [string]$Text) {
    [IO.File]::WriteAllText($Path, $Text, (New-Object Text.UTF8Encoding $false))
}

# Chemin Windows -> chemin avec « / » (attendu par Apache et php.ini)
function ConvertTo-Fwd([string]$Path) { return ($Path -replace '\\', '/') }

# Retrouve Apache et PHP dans WAMP. PHP 8.4 de préférence : sous PHP < 8.4, Laravel ignore 'transaction_mode' => 'IMMEDIATE' pour SQLite\n# et les écritures simultanées échouent avec « database is locked » (mesuré). PHP 8.3 reste un repli (avec avertissement).
function Find-Wamp([string]$WampDir = 'C:\wamp64') {
    if (-not (Test-Path (Join-Path $WampDir 'bin\apache'))) {
        throw "WAMP introuvable dans '$WampDir'. Indiquez son dossier avec -WampDir (ex. -WampDir D:\wamp64)."
    }
    $apache = Get-ChildItem (Join-Path $WampDir 'bin\apache') -Directory -Filter 'apache2*' | Sort-Object Name -Descending | Select-Object -First 1
    if (-not $apache -or -not (Test-Path (Join-Path $apache.FullName 'bin\httpd.exe'))) { throw "Apache introuvable dans WAMP ($WampDir)." }

    $php = $null
    foreach ($v in 'php8.4*', 'php8.3*') {
        $php = Get-ChildItem (Join-Path $WampDir 'bin\php') -Directory -Filter $v -ErrorAction SilentlyContinue | Sort-Object Name -Descending | Select-Object -First 1
        if ($php -and (Test-Path (Join-Path $php.FullName 'php8apache2_4.dll'))) { break } else { $php = $null }
    }
    if (-not $php) { throw "Aucun PHP 8.3 ou 8.4 (avec php8apache2_4.dll) trouvé dans WAMP ($WampDir\bin\php)." }

    [pscustomobject]@{
        ApacheDir = $apache.FullName
        HttpdExe  = Join-Path $apache.FullName 'bin\httpd.exe'
        PhpDir    = $php.FullName
        PhpExe    = Join-Path $php.FullName 'php.exe'
        PhpName   = $php.Name
    }
}

# Apache + PHP à utiliser : ceux fournis dans « runtime » (version portable) en priorité, sinon ceux de WAMP.
function Find-QcmRuntime([string]$WampDir = 'C:\wamp64') {
    $rt = Join-Path $script:Root 'runtime'
    $httpd = Join-Path $rt 'apache\bin\httpd.exe'
    $php = Join-Path $rt 'php\php.exe'
    if ((Test-Path $httpd) -and (Test-Path $php) -and (Test-Path (Join-Path $rt 'php\php8apache2_4.dll'))) {
        $v = (Get-Item $php).VersionInfo.ProductVersion
        return [pscustomobject]@{
            ApacheDir = Join-Path $rt 'apache'; HttpdExe = $httpd; PhpDir = Join-Path $rt 'php'; PhpExe = $php
            PhpName = "php$v"; Kind = 'portable'
        }
    }
    $w = Find-Wamp $WampDir
    $w | Add-Member -NotePropertyName Kind -NotePropertyValue 'wamp'
    return $w
}

# Description lisible du serveur utilisé (messages du lanceur et du diagnostic).
function Get-QcmRuntimeLabel($Rt) {
    if ($Rt.Kind -eq 'portable') { return "Apache et $($Rt.PhpName) fournis avec le QCM (aucune installation nécessaire)" }
    return "WAMP : Apache $(Split-Path $Rt.ApacheDir -Leaf), $($Rt.PhpName)"
}

# PHP démarre-t-il ? Échoue surtout sur un PC sans les bibliothèques Visual C++ (normalement fournies dans runtime\php).
function Test-QcmPhpRuns($Rt) {
    try { $null = & $Rt.PhpExe -n -r 'echo 1;' 2>&1; return ($LASTEXITCODE -eq 0) } catch { return $false }
}

# Dossier sur une clé USB ou un disque amovible ? (possible, mais lent et risqué pour la base avec 100 participants)
function Test-QcmRemovableDrive {
    try { return ((New-Object IO.DriveInfo $script:Project.Substring(0, 1)).DriveType -eq [IO.DriveType]::Removable) } catch { return $false }
}

# Premier port libre parmi 80, 8080, 8081... (WAMP occupe souvent le 80).
function Find-FreePort([int[]]$Candidates = @(80, 8080, 8081, 8082, 8090, 8888)) {
    foreach ($p in $Candidates) {
        $l = $null
        try {
            $l = New-Object Net.Sockets.TcpListener([Net.IPAddress]::Any, $p)
            $l.Start(); $l.Stop()
            return $p
        } catch { if ($l) { try { $l.Stop() } catch {} } }
    }
    throw "Aucun port libre trouvé parmi : $($Candidates -join ', ')."
}

# Adresse IPv4 du réseau local : interface active AVEC passerelle par défaut (écarte VPN, cartes virtuelles, 169.254.x.x).
# (La détection complète et le classement sont faits par l'application elle-même en phase 3.)
function Get-LanIPv4 {
    try {
        $cfg = Get-NetIPConfiguration -ErrorAction Stop | Where-Object { $_.IPv4DefaultGateway -and $_.NetAdapter.Status -eq 'Up' }
        foreach ($c in $cfg) {
            foreach ($a in $c.IPv4Address) {
                if ($a.IPAddress -notlike '169.254.*') { return [pscustomobject]@{ Address = $a.IPAddress; Interface = $c.InterfaceAlias; Description = $c.InterfaceDescription } }
            }
        }
    } catch {}
    return $null
}

# Profil réseau (Privé / Public) de l'interface : un réseau « Public » bloque les connexions entrantes.
function Get-NetworkCategory([string]$InterfaceAlias) {
    try { return (Get-NetConnectionProfile -InterfaceAlias $InterfaceAlias -ErrorAction Stop).NetworkCategory } catch { return $null }
}

# Règle de pare-feu du QCM : 'ok', 'absente', ou 'autre' (elle vise un autre Apache : dossier du QCM déplacé, WAMP <-> portable).
function Get-QcmFirewallState($Rt = $null) {
    try { $rules = @(Get-NetFirewallRule -DisplayName 'QCM - Apache dedie*' -ErrorAction Stop | Where-Object { $_.Enabled -eq 'True' }) } catch { return 'absente' }
    if (-not $rules.Count) { return 'absente' }
    if (-not $Rt) { return 'ok' }
    foreach ($r in $rules) {
        $prog = try { ($r | Get-NetFirewallApplicationFilter -ErrorAction Stop).Program } catch { $null }
        if ($prog -and ([IO.Path]::GetFullPath($prog) -eq [IO.Path]::GetFullPath($Rt.HttpdExe))) { return 'ok' }
    }
    return 'autre'
}

function Test-QcmFirewallRule($Rt = $null) { return ((Get-QcmFirewallState $Rt) -eq 'ok') }

function Wait-Port([int]$Port, [int]$TimeoutSec = 20) {
    $until = (Get-Date).AddSeconds($TimeoutSec)
    while ((Get-Date) -lt $until) {
        try {
            $c = New-Object Net.Sockets.TcpClient
            $c.Connect('127.0.0.1', $Port); $c.Close(); return $true
        } catch { Start-Sleep -Milliseconds 300 }
    }
    return $false
}

# Génère php-qcm.ini et httpd-qcm.conf dans storage\runtime à partir des modèles.
function New-QcmConfig($Wamp, [int]$Port) {
    # Identifiant de la mémoire partagée d'opcache, propre à CE serveur (Apache + dossier de données) : sans lui, deux Apache
    # avec la même version de PHP (WAMP et version portable, deux copies portables) se partagent le même segment et le second
    # s'arrête (« Opcode handlers are unusable due to ASLR »).
    $sha = [Security.Cryptography.SHA1]::Create()
    $hash = $sha.ComputeHash([Text.Encoding]::UTF8.GetBytes(("$($Wamp.HttpdExe)|$($script:Runtime)").ToLowerInvariant()))
    $cacheId = 'qcm' + (-join ($hash[0..5] | ForEach-Object { $_.ToString('x2') }))
    New-Item -ItemType Directory -Force -Path $script:Runtime, $script:Logs | Out-Null
    $map = @{
        '{{APACHE_DIR}}' = ConvertTo-Fwd $Wamp.ApacheDir
        '{{PHP_DIR}}'    = ConvertTo-Fwd $Wamp.PhpDir
        '{{RUNTIME}}'    = ConvertTo-Fwd $script:Runtime
        '{{LOGS}}'       = ConvertTo-Fwd $script:Logs
        '{{DOCROOT}}'    = ConvertTo-Fwd (Join-Path $script:Project 'public')
        '{{PORT}}'       = "$Port"
        '{{CACHE_ID}}'   = $cacheId
    }
    foreach ($pair in @(@('php-qcm.ini.template', 'php.ini'), @('httpd-qcm.conf.template', 'httpd-qcm.conf'))) {
        $text = [IO.File]::ReadAllText((Join-Path $PSScriptRoot $pair[0]), [Text.Encoding]::UTF8)
        foreach ($k in $map.Keys) { $text = $text.Replace($k, $map[$k]) }
        Write-Utf8NoBom (Join-Path $script:Runtime $pair[1]) $text
    }
    return (Join-Path $script:Runtime 'httpd-qcm.conf')
}

# Lance une commande artisan avec le PHP choisi et le php.ini dédié (sans Xdebug). Retourne la sortie texte.
function Invoke-QcmArtisan($Wamp, [string[]]$Arguments) {
    $ini = Join-Path $script:Runtime 'php.ini'
    if (-not (Test-Path $ini)) { New-QcmConfig $Wamp 0 | Out-Null }   # génère php.ini si besoin
    $oldPath = $env:PATH; $env:PATH = "$($Wamp.PhpDir);$env:PATH"
    try { return (& $Wamp.PhpExe -c $ini (Join-Path $script:Project 'artisan') @Arguments 2>&1 | Out-String) }
    finally { $env:PATH = $oldPath }
}

# ===================================================================== briques du lanceur (phase 6)

function Write-Ok([string]$m)   { Write-Host "  [OK]  $m" -ForegroundColor Green }
function Write-Warn([string]$m) { Write-Host "  [!]   $m" -ForegroundColor Yellow }
function Write-Ko([string]$m)   { Write-Host "  [KO]  $m" -ForegroundColor Red }
function Write-Step([string]$m) { Write-Host ""; Write-Host "== $m" -ForegroundColor Cyan }

# Arrête un processus ET ses enfants (Apache lance un processus fils ; schedule:work aussi).
function Stop-Tree([int]$ProcessId) {
    if ($ProcessId -gt 0 -and (Get-Process -Id $ProcessId -ErrorAction SilentlyContinue)) { & taskkill.exe /PID $ProcessId /T /F 2>&1 | Out-Null }
}

function Test-Alive([int]$ProcessId) { return [bool]($ProcessId -gt 0 -and (Get-Process -Id $ProcessId -ErrorAction SilentlyContinue)) }

function Get-FreeDiskMb([string]$Path) {
    try { return [int]((Get-PSDrive -Name ((Resolve-Path $Path).Path.Substring(0, 1))).Free / 1MB) } catch { return $null }
}

# Extensions PHP indispensables (présence des DLL dans le dossier ext du PHP choisi).
function Get-MissingPhpExtensions($Wamp) {
    $need = 'curl', 'fileinfo', 'gd', 'intl', 'mbstring', 'openssl', 'pdo_sqlite', 'sqlite3', 'sockets', 'zip'
    return @($need | Where-Object { -not (Test-Path (Join-Path $Wamp.PhpDir "ext\php_$_.dll")) })
}

# Lance un programme en arrière-plan (fenêtre masquée), sortie dans un journal. Retourne le processus.
function Start-Background([string]$Exe, [string[]]$Arguments, [string]$LogName) {
    New-Item -ItemType Directory -Force -Path $script:Logs | Out-Null
    $out = Join-Path $script:Logs "$LogName.log"; $err = Join-Path $script:Logs "$LogName.err.log"
    return Start-Process -FilePath $Exe -ArgumentList $Arguments -WorkingDirectory $script:Project -WindowStyle Hidden -PassThru -RedirectStandardOutput $out -RedirectStandardError $err
}

# Affiche un QR code (matrice de 0/1) dans la console, en blocs de couleur (fiable dans toutes les consoles Windows).
function Show-QrCode($Matrix) {
    $n = $Matrix.Count
    for ($y = -2; $y -lt ($n + 2); $y++) {
        $line = '  '
        Write-Host $line -NoNewline
        $x = -2
        while ($x -lt ($n + 2)) {
            $dark = ($y -ge 0 -and $y -lt $n -and $x -ge 0 -and $x -lt $n -and $Matrix[$y][$x] -eq 1)
            $run = 0
            while (($x + $run) -lt ($n + 2)) {
                $xx = $x + $run
                $d = ($y -ge 0 -and $y -lt $n -and $xx -ge 0 -and $xx -lt $n -and $Matrix[$y][$xx] -eq 1)
                if ($d -ne $dark) { break }
                $run++
            }
            Write-Host (' ' * (2 * $run)) -NoNewline -BackgroundColor $(if ($dark) { 'Black' } else { 'White' })
            $x += $run
        }
        Write-Host ''
    }
}

# Empêche la mise en veille tant que le script tourne (aucun droit administrateur requis ; relâché tout seul à l'arrêt du processus).
function Set-KeepAwake([bool]$On) {
    if (-not ('Qcm.Power' -as [type])) {
        Add-Type -Namespace Qcm -Name Power -MemberDefinition '[System.Runtime.InteropServices.DllImport("kernel32.dll")] public static extern uint SetThreadExecutionState(uint f);'
    }
    # ES_CONTINUOUS | ES_SYSTEM_REQUIRED | ES_DISPLAY_REQUIRED (garde aussi l'écran allumé : la page Salle est projetée)
    $flags = if ($On) { [uint32]2147483651 } else { [uint32]2147483648 }
    [void][Qcm.Power]::SetThreadExecutionState($flags)
}

# Démarre l'Apache dédié (processus masqué). Le dossier de PHP est mis en tête du PATH (voir httpd-qcm.conf.template).
function Start-QcmApache($Wamp, [string]$Conf) {
    $env:PATH = "$($Wamp.PhpDir);$($script:OriginalPath)"
    return Start-Process -FilePath $Wamp.HttpdExe -ArgumentList @('-f', "`"$Conf`"", '-d', "`"$($Wamp.ApacheDir)`"") -WorkingDirectory $script:Project -WindowStyle Hidden -PassThru
}

# Commande artisan avec le PHP choisi et renvoie la sortie ; $Fail = lever une erreur si le code retour n'est pas 0.
function Invoke-QcmArtisanChecked($Wamp, [string[]]$Arguments, [switch]$Fail) {
    $out = Invoke-QcmArtisan $Wamp $Arguments
    if ($Fail -and $LASTEXITCODE -ne 0) { throw "La commande « artisan $($Arguments -join ' ') » a échoué :`n$out" }
    return $out
}

function Get-RoomState([int]$Port) {
    try { return (Invoke-RestMethod -Uri "http://127.0.0.1:$Port/salle/state" -TimeoutSec 5 -Headers @{ Accept = 'application/json' }) } catch { return $null }
}

$script:OriginalPath = $env:PATH