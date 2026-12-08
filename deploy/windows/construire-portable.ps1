<#
  FABRIQUE LA VERSION PORTABLE DU QCM : un dossier (et un .zip) à copier sur n'importe quel PC Windows 10/11, sans WAMP ni PHP.

    QCM-portable\
    ├── Lancer le QCM.bat, Arreter le QCM.bat, Diagnostic reseau.bat, Autoriser le pare-feu.bat
    ├── runtime\apache   Apache 2.4 (copié depuis WAMP, la version testée à 200 participants)
    ├── runtime\php      PHP 8.4 + bibliothèques Visual C++ (aucune installation sur le PC cible)
    ├── application\     le code (à remplacer lors d'une mise à jour)
    └── donnees\         .env, database.sqlite, storage\ (créés au premier lancement ; à CONSERVER lors d'une mise à jour)

  À lancer sur le PC de préparation (celui qui a WAMP, Composer et ce dépôt). Internet n'est pas nécessaire.
  Exemples :
    powershell -ExecutionPolicy Bypass -File deploy\windows\construire-portable.ps1
    ... -Destination D:\QCM-portable -Zip           (dossier + archive .zip)
    ... -AvecDonnees                                (emporte aussi la base, la configuration et les sauvegardes de CE PC)
#>
param(
    [string]$Destination = '',
    [string]$WampDir = 'C:\wamp64',
    [switch]$AvecDonnees,
    [switch]$Zip,
    [switch]$Force
)
$ErrorActionPreference = 'Stop'
. "$PSScriptRoot\common.ps1"
try { [Console]::OutputEncoding = [Text.Encoding]::UTF8 } catch {}

if (-not $Destination) { $Destination = Join-Path (Split-Path $script:Project -Parent) 'QCM-portable' }
$Destination = [IO.Path]::GetFullPath($Destination)
$app = Join-Path $Destination 'application'
$data = Join-Path $Destination 'donnees'
$rtDest = Join-Path $Destination 'runtime'

function Copy-Tree([string]$From, [string]$To, [string[]]$ExcludeDirs = @(), [string[]]$ExcludeFiles = @()) {
    $rc = @($From, $To, '/E', '/NFL', '/NDL', '/NJH', '/NJS', '/NP', '/R:1', '/W:1')
    if ($ExcludeDirs.Count) { $rc += '/XD'; $rc += $ExcludeDirs }
    if ($ExcludeFiles.Count) { $rc += '/XF'; $rc += $ExcludeFiles }
    & robocopy.exe @rc | Out-Null
    if ($LASTEXITCODE -ge 8) { throw "Copie impossible : $From -> $To (robocopy $LASTEXITCODE)" }
}
function Get-SizeMb([string]$Path) { [math]::Round(((Get-ChildItem $Path -Recurse -File -Force -ErrorAction SilentlyContinue | Measure-Object Length -Sum).Sum) / 1MB) }

Write-Host ''
Write-Host '  FABRICATION DE LA VERSION PORTABLE DU QCM' -ForegroundColor Cyan
Write-Host "  Destination : $Destination"

# ------------------------------------------------------------------ 0. garde-fous
if ($script:Portable) { throw "Ce script se lance depuis le dépôt du projet, pas depuis une version portable." }
if ($Destination.StartsWith($script:Project, [StringComparison]::OrdinalIgnoreCase)) { throw "La destination ne peut pas être à l'intérieur du projet." }
if (Test-Path $Destination) {
    $ours = (Test-Path (Join-Path $Destination 'application')) -and (Test-Path (Join-Path $Destination 'runtime'))
    if (-not $Force) { throw "« $Destination » existe déjà. Relancez avec -Force pour le remplacer$(if (-not $ours) { ' (ATTENTION : ce dossier ne ressemble pas à une version portable du QCM)' })." }
    if (-not $ours) { throw "« $Destination » existe et ne ressemble pas à une version portable du QCM : supprimez-le vous-même ou choisissez une autre destination." }
    # D'abord la jonction public\storage (créée par storage:link) : retirer le LIEN seul, jamais suivre sa cible.
    $link = Join-Path $Destination 'application\public\storage'
    if ((Test-Path $link) -and ((Get-Item $link -Force).Attributes -band [IO.FileAttributes]::ReparsePoint)) { [IO.Directory]::Delete($link) }
    Remove-Item $Destination -Recurse -Force
}
if ($AvecDonnees) {
    $pidFile = Join-Path $script:Runtime 'lanceur.pid'
    if ((Test-Path $pidFile) -and (Test-Alive ([int](Get-Content $pidFile -ErrorAction SilentlyContinue)))) { throw "Le QCM est lancé : arrêtez-le avant d'emporter ses données (la base doit être au repos)." }
}
$src = Find-QcmRuntime $WampDir
if ($src.PhpName -notmatch '^php8\.[4-9]') { throw "PHP 8.4 ou plus est requis pour la version portable (trouvé : $($src.PhpName))." }
foreach ($f in 'vendor\autoload.php', 'public\build\manifest.json') { if (-not (Test-Path (Join-Path $script:Project $f))) { throw "« $f » absent : exécutez d'abord composer install et npm run build." } }

# ------------------------------------------------------------------ 1. Apache et PHP
Write-Step "Serveur : Apache ($(Split-Path $src.ApacheDir -Leaf)) et $($src.PhpName)"
Copy-Tree $src.ApacheDir (Join-Path $rtDest 'apache') -ExcludeDirs @('manual', 'htdocs', 'logs', 'cgi-bin', 'icons', 'error', 'include', 'lib') -ExcludeFiles @('*.pdb', 'wampserver.conf')
Copy-Tree $src.PhpDir (Join-Path $rtDest 'php') -ExcludeDirs @('dev', 'extras') -ExcludeFiles @('*.pdb', 'php.ini', 'phpForApache.ini', 'php.ini-*', 'wampserver.conf', 'php_xdebug*.dll', 'phpdbg*.exe', 'php-cgi.exe')
New-Item -ItemType Directory -Force -Path (Join-Path $rtDest 'apache\logs') | Out-Null

# Bibliothèques Visual C++ (déploiement « à côté de l'application », autorisé par Microsoft) : PHP et Apache démarrent sur un PC
# où le « Redistribuable Visual C++ » n'a jamais été installé. (Le CRT universel fait partie de Windows 10/11.)
$sys = if ([Environment]::Is64BitProcess) { [Environment]::SystemDirectory } else { Join-Path $env:WINDIR 'Sysnative' }
$vc = 'vcruntime140.dll', 'vcruntime140_1.dll', 'msvcp140.dll', 'msvcp140_1.dll', 'msvcp140_2.dll', 'msvcp140_atomic_wait.dll', 'concrt140.dll'
$copied = 0
foreach ($dll in $vc) {
    $from = Join-Path $sys $dll
    if (-not (Test-Path $from)) { continue }
    foreach ($to in (Join-Path $rtDest 'php'), (Join-Path $rtDest 'apache\bin')) {
        if (-not (Test-Path (Join-Path $to $dll))) { Copy-Item $from $to; $copied++ }
    }
}
if (-not (Test-Path (Join-Path $rtDest 'php\vcruntime140.dll'))) { Write-Warn 'vcruntime140.dll introuvable sur ce PC : le PC cible devra avoir le Redistribuable Visual C++ 2015-2022 (x64).' }
else { Write-Ok "Apache, PHP et bibliothèques Visual C++ copiés ($copied DLL ajoutée(s))" }

# ------------------------------------------------------------------ 2. application
Write-Step "Application"
Push-Location $script:Project
try {
    $files = @(& git -c core.quotepath=off ls-files --cached --others --exclude-standard)
    if ($LASTEXITCODE -ne 0 -or -not $files.Count) { throw "git ls-files a échoué : Git est nécessaire pour lister les fichiers du projet." }
} finally { Pop-Location }
# Ni les tests, ni les captures, ni storage (il vit dans « donnees »), ni les .bat du mode WAMP (remplacés par ceux de la racine).
$skip = '^(tests/|docs/screenshots/|storage/|\.github/|node_modules/|[^/]+\.bat$)'
$n = 0
foreach ($f in $files) {
    if ($f -match $skip -or -not (Test-Path -LiteralPath (Join-Path $script:Project $f) -PathType Leaf)) { continue }
    $to = Join-Path $app $f
    $dir = Split-Path $to -Parent
    if (-not (Test-Path -LiteralPath $dir)) { New-Item -ItemType Directory -Force -Path $dir | Out-Null }
    Copy-Item -LiteralPath (Join-Path $script:Project $f) -Destination $to
    $n++
}
New-Item -ItemType Directory -Force -Path (Join-Path $app 'bootstrap\cache') | Out-Null
Write-Ok "$n fichiers de l'application copiés"

# Dossier des données (avant Composer : la découverte des paquets démarre l'application, qui doit trouver « donnees »).
foreach ($d in 'storage\app\public', 'storage\app\private', 'storage\framework\cache\data', 'storage\framework\sessions', 'storage\framework\views', 'storage\logs', 'storage\runtime') {
    New-Item -ItemType Directory -Force -Path (Join-Path $data $d) | Out-Null
}

Copy-Tree (Join-Path $script:Project 'vendor') (Join-Path $app 'vendor')
$composer = Get-Command composer -ErrorAction SilentlyContinue
if ($composer) {
    $env:QCM_DATA_DIR = $data
    Remove-Item Env:PHPRC -ErrorAction SilentlyContinue   # composer garde le php.ini habituel de WAMP
    $oldPath = $env:PATH; $env:PATH = "$($src.PhpDir);$env:PATH"
    Push-Location $app
    # Via cmd : Composer écrit sa progression sur la sortie d'erreur, ce que PowerShell 5.1 prendrait pour un échec.
    try { $out = (cmd /c 'composer install --no-dev --optimize-autoloader --no-interaction --no-progress 2>&1') | Out-String } finally { Pop-Location; $env:PATH = $oldPath; Remove-Item Env:QCM_DATA_DIR -ErrorAction SilentlyContinue }
    if ($LASTEXITCODE -ne 0) { throw "composer install --no-dev a échoué :`n$out" }
    Write-Ok 'Bibliothèques de production installées (outils de développement retirés)'
} else {
    Write-Warn "Composer introuvable : les bibliothèques sont copiées telles quelles (outils de développement inclus, sans gêne pour le QCM)."
}

# ------------------------------------------------------------------ 3. données de CE PC (facultatif)
if ($AvecDonnees) {
    Write-Step 'Données de ce PC'
    if (Test-Path $script:EnvFile) { Copy-Item $script:EnvFile (Join-Path $data '.env'); Write-Ok 'Configuration (.env, clé de chiffrement)' }
    foreach ($ext in '', '-wal', '-shm') { if (Test-Path "$($script:DbFile)$ext") { Copy-Item "$($script:DbFile)$ext" (Join-Path $data "database.sqlite$ext") } }
    if (Test-Path (Join-Path $data 'database.sqlite')) { Write-Ok 'Base de données (résultats, convocations, banque, comptes)' }
    foreach ($d in 'app\public', 'app\backups', 'app\private') {
        $from = Join-Path $script:Storage $d
        if (Test-Path $from) { Copy-Tree $from (Join-Path $data "storage\$d") }
    }
    Write-Ok 'Logo et sauvegardes'
} else {
    Write-Ok 'Sans données : au premier lancement, le QCM crée sa base, importe les questions et demande le compte formateur.'
}

# ------------------------------------------------------------------ 4. lanceurs et notice
Write-Step 'Lanceurs'
$bats = [ordered]@{
    'Lancer le QCM.bat' = "@echo off`r`nchcp 65001 >nul`r`ntitle QCM - Serveur de salle`r`ncd /d `"%~dp0application`"`r`npowershell -NoProfile -ExecutionPolicy Bypass -File `"deploy\windows\lancer-qcm.ps1`" %*`r`nif errorlevel 1 (`r`n    echo.`r`n    echo Le QCM n'a pas pu demarrer. Lisez le message d'erreur ci-dessus.`r`n    pause`r`n)`r`n"
    'Arreter le QCM.bat' = "@echo off`r`nchcp 65001 >nul`r`ntitle QCM - Arret`r`ncd /d `"%~dp0application`"`r`npowershell -NoProfile -ExecutionPolicy Bypass -File `"deploy\windows\arreter-qcm.ps1`"`r`necho.`r`npause`r`n"
    'Diagnostic reseau.bat' = "@echo off`r`nchcp 65001 >nul`r`ntitle QCM - Diagnostic reseau`r`ncd /d `"%~dp0application`"`r`npowershell -NoProfile -ExecutionPolicy Bypass -File `"deploy\windows\diagnostic.ps1`"`r`necho.`r`npause`r`n"
    'Autoriser le pare-feu.bat' = "@echo off`r`nchcp 65001 >nul`r`nrem Une fois par PC (et apres avoir deplace le dossier) : autorise le QCM dans le pare-feu Windows.`r`ncall `"%~dp0application\deploy\windows\autoriser-pare-feu.bat`"`r`n"
}
foreach ($k in $bats.Keys) { [IO.File]::WriteAllText((Join-Path $Destination $k), $bats[$k], [Text.Encoding]::ASCII) }

$commit = try { (& git -C $script:Project log -1 --format='%h du %cd' --date=format:'%d/%m/%Y' 2>$null) } catch { '' }
$apacheV = Split-Path $src.ApacheDir -Leaf
$notice = @"
QCM D'ÉVALUATION — VERSION PORTABLE
===================================

Aucune installation : ni WAMP, ni PHP. Tout est dans ce dossier.

PREMIÈRE FOIS SUR UN PC
  1. Copiez tout ce dossier sur le disque du PC (Documents, Bureau…). Évitez de le lancer depuis une clé USB pendant une vraie session.
  2. Double-cliquez sur « Autoriser le pare-feu.bat » et acceptez la fenêtre Windows (une fois par PC, et de nouveau si vous déplacez le dossier).
  3. Double-cliquez sur « Lancer le QCM.bat ». Au tout premier lancement, il crée la base, importe les questions et vous demande
     l'adresse e-mail et le mot de passe du compte formateur.

CHAQUE SESSION
  « Lancer le QCM.bat » → projetez la page Salle → les participants scannent le QR code.
  À la fin : « Arreter le QCM.bat » (sauvegarde automatique).

VOS DONNÉES
  Tout ce qui vous appartient est dans le dossier « donnees » : base (résultats, convocations, questions), configuration, sauvegardes, logo.
  Pour changer de PC : copiez tout le dossier. Pour sauvegarder : copiez « donnees » (QCM arrêté) ou utilisez l'onglet Sauvegardes.

METTRE À JOUR
  Arrêtez le QCM, remplacez les dossiers « application » et « runtime » par ceux de la nouvelle version, GARDEZ « donnees ».
  Au lancement suivant, la base est mise à jour automatiquement.

EN CAS DE PROBLÈME
  « Diagnostic reseau.bat » cherche la cause et l'explique. Guide complet : application\GUIDE-INSTALLATION.md (section 24).

Contenu : Apache $apacheV, $($src.PhpName), application $commit. Fabriqué le $(Get-Date -Format 'dd/MM/yyyy HH:mm').
"@
[IO.File]::WriteAllText((Join-Path $Destination 'LISEZMOI.txt'), $notice, (New-Object Text.UTF8Encoding $true))
Write-Ok 'Lanceurs et notice (LISEZMOI.txt) créés'

# ------------------------------------------------------------------ 5. archive
$total = Get-SizeMb $Destination
Write-Step 'Résultat'
Write-Ok ("Dossier : {0}  ({1} Mo : serveur {2} Mo, application {3} Mo)" -f $Destination, $total, (Get-SizeMb $rtDest), (Get-SizeMb $app))
if ($Zip) {
    $zipFile = "$Destination.zip"
    if (Test-Path $zipFile) { Remove-Item $zipFile -Force }
    cmd /c "tar.exe -a -c -f `"$zipFile`" -C `"$(Split-Path $Destination -Parent)`" `"$(Split-Path $Destination -Leaf)`" 2>&1" | Out-Null
    if ($LASTEXITCODE -ne 0 -or -not (Test-Path $zipFile)) { Compress-Archive -Path $Destination -DestinationPath $zipFile -CompressionLevel Optimal }
    Write-Ok ("Archive : {0}  ({1} Mo)" -f $zipFile, [math]::Round((Get-Item $zipFile).Length / 1MB))
}
if ($AvecDonnees) { Write-Warn 'Ce dossier contient VOS données (candidats, résultats, clé de chiffrement) : ne le partagez pas.' }
Write-Host ''
