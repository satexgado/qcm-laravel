# Fonctions communes aux scripts Windows du QCM (dot-sourcées : . "$PSScriptRoot\common.ps1").
# Compatible Windows PowerShell 5.1 (celui livré avec Windows 10/11). Aucun droit administrateur requis,
# sauf pour la règle de pare-feu (autoriser-pare-feu.ps1).

$script:Project = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
$script:Runtime = Join-Path $script:Project 'storage\runtime'
$script:Logs    = Join-Path $script:Project 'storage\logs'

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

function Test-QcmFirewallRule {
    try { return [bool](Get-NetFirewallRule -DisplayName 'QCM - Apache dedie*' -ErrorAction Stop | Where-Object { $_.Enabled -eq 'True' }) } catch { return $false }
}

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
    New-Item -ItemType Directory -Force -Path $script:Runtime, $script:Logs | Out-Null
    $map = @{
        '{{APACHE_DIR}}' = ConvertTo-Fwd $Wamp.ApacheDir
        '{{PHP_DIR}}'    = ConvertTo-Fwd $Wamp.PhpDir
        '{{RUNTIME}}'    = ConvertTo-Fwd $script:Runtime
        '{{LOGS}}'       = ConvertTo-Fwd $script:Logs
        '{{DOCROOT}}'    = ConvertTo-Fwd (Join-Path $script:Project 'public')
        '{{PORT}}'       = "$Port"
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