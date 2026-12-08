<#
  LANCEUR DU QCM (double-clic sur « Lancer le QCM.bat »).

  Ce que fait ce script, dans l'ordre :
    1. vérifie l'installation (WAMP, PHP 8.4, extensions, fichiers, espace disque) et explique chaque problème ;
    2. prépare l'application (fichier .env, base SQLite, banque de questions, compte formateur au premier lancement) ;
    3. met en cache la configuration et fait une sauvegarde de démarrage ;
    4. démarre le serveur (Apache dédié, 200 connexions simultanées) et le planificateur (sauvegardes toutes les 10 minutes) ;
    5. détecte l'adresse du PC sur le réseau, l'affiche avec un QR code, ouvre la page « Salle » ;
    6. empêche la mise en veille et SURVEILLE : relance le serveur s'il tombe, prévient si l'adresse change ;
    7. à l'arrêt (Ctrl+C, fermeture de la fenêtre ou « Arrêter le QCM ») : sauvegarde finale puis arrêt propre.

  Options : -WampDir D:\wamp64   -Port 8080   -NoBrowser   -NonInteractive   -AutoStopAfter 60 (secondes, pour les essais)
#>
param(
    [string]$WampDir = 'C:\wamp64',
    [int]$Port = 0,
    [switch]$NoBrowser,
    [switch]$NonInteractive,
    [int]$AutoStopAfter = 0
)
$ErrorActionPreference = 'Stop'
. "$PSScriptRoot\common.ps1"
try { [Console]::OutputEncoding = [Text.Encoding]::UTF8 } catch {}
$Host.UI.RawUI.WindowTitle = 'QCM - Serveur de salle (ne fermez pas cette fenêtre)'

$stopFlag = Join-Path $script:Runtime 'stop.flag'
$mainPidFile = Join-Path $script:Runtime 'lanceur.pid'
New-Item -ItemType Directory -Force -Path $script:Runtime, $script:Logs | Out-Null

# État partagé (global : le gestionnaire de fermeture de la fenêtre s'exécute dans un autre contexte)
$global:QcmState = @{ Apache = $null; Scheduler = $null; Mdns = $null; Wamp = $null; Cleaned = $false; Started = $false; LastUrl = ''; AlertedUrl = ''; Restarts = @() }

function global:Invoke-QcmCleanup {
    $s = $global:QcmState
    if ($s.Cleaned) { return }
    $s.Cleaned = $true
    # Une instance qui n'a RIEN démarré (par exemple un 2e lancement refusé) ne doit toucher à rien : ni processus, ni fichiers, ni caches
    # de l'instance qui tourne déjà.
    if (-not $s.Started) { return }
    try {
        Write-Host ''; Write-Host '== Arrêt en cours...' -ForegroundColor Cyan
        if ($s.Wamp) {
            try { Write-Host '  Sauvegarde finale...'; $o = (Invoke-QcmArtisan $s.Wamp @('qcm:backup', '--reason=arret')).Trim(); Write-Host "  $o" } catch { Write-Host '  (sauvegarde finale impossible)' -ForegroundColor Yellow }
        }
        if ($s.Scheduler) { Stop-Tree $s.Scheduler.Id }
        if ($s.Mdns) { Stop-Tree $s.Mdns.Id }
        if ($s.Apache) { Stop-Tree $s.Apache.Id }
        if ($s.Wamp) { try { Invoke-QcmArtisan $s.Wamp @('optimize:clear') | Out-Null } catch {} }   # retire les caches (sinon php artisan test viserait la vraie base)
        try { Set-KeepAwake $false } catch {}
        $mine = Join-Path $script:Runtime 'lanceur.pid'
        if ((Test-Path $mine) -and ([string](Get-Content $mine -ErrorAction SilentlyContinue)).Trim() -eq "$PID") { [IO.File]::Delete($mine) }
        foreach ($f in @((Join-Path $script:Runtime 'stop.flag'), (Join-Path $script:Runtime 'httpd.pid'))) { if (Test-Path $f) { [IO.File]::Delete($f) } }
        Write-Host '  QCM arrêté. Vous pouvez fermer cette fenêtre.' -ForegroundColor Green
    } catch { Write-Host "  Erreur à l'arrêt : $($_.Exception.Message)" -ForegroundColor Red }
}# Fermeture de la fenêtre (croix) : Windows laisse quelques secondes pour ce nettoyage.
Register-EngineEvent -SourceIdentifier PowerShell.Exiting -Action { Invoke-QcmCleanup } | Out-Null

try {
    Clear-Host
    Write-Host ''
    Write-Host '  ============================================================' -ForegroundColor Cyan
    Write-Host '    QCM D''EVALUATION  -  SERVEUR DE SALLE (reseau local)' -ForegroundColor Cyan
    Write-Host '  ============================================================' -ForegroundColor Cyan

    # ------------------------------------------------------------------ 0. déjà lancé ?
    if (Test-Path $mainPidFile) {
        $old = [int](Get-Content $mainPidFile -ErrorAction SilentlyContinue)
        if (Test-Alive $old -and $old -ne $PID) { throw "Le QCM est déjà lancé (une autre fenêtre « Lancer le QCM » est ouverte). Utilisez-la, ou lancez « Arrêter le QCM »." }
        [IO.File]::Delete($mainPidFile)   # reste d'un arrêt brutal
    }
    if (Test-Path $stopFlag) { [IO.File]::Delete($stopFlag) }

    # ------------------------------------------------------------------ 1. vérifications
    Write-Step "Vérification de l'installation"
    $problems = 0
    try { $wamp = Find-QcmRuntime $WampDir } catch { Write-Ko $_.Exception.Message; throw "Serveur introuvable : utilisez la version portable du QCM (dossier « runtime » fourni), ou installez WAMP et indiquez son dossier : Lancer le QCM.bat -WampDir D:\wamp64" }
    $global:QcmState.Wamp = $wamp
    Write-Ok "Serveur : $(Get-QcmRuntimeLabel $wamp)"
    if ($script:Portable) { Write-Ok "Données : $script:Data" }
    if (-not (Test-QcmPhpRuns $wamp)) {
        Write-Ko "PHP ne démarre pas sur ce PC ($($wamp.PhpExe)). Cause la plus fréquente : bibliothèques « Microsoft Visual C++ 2015-2022 (x64) » absentes. Installez-les (vc_redist.x64.exe, site de Microsoft), puis relancez."
        $problems++
    }
    if ($wamp.PhpName -notmatch '^php8\.[4-9]') { Write-Warn "PHP 8.4 ou plus est recommandé (vous avez $($wamp.PhpName)) : avec une version plus ancienne, les enregistrements simultanés de 100 participants peuvent échouer. Activez PHP 8.4 dans WAMP." }
    if (Test-QcmRemovableDrive) { Write-Warn "Le QCM tourne depuis une clé USB ou un disque amovible : c'est possible pour un essai, mais lent et risqué pour la base pendant une vraie session. Copiez plutôt tout le dossier du QCM sur le disque du PC (Documents, Bureau...)." }
    $missing = Get-MissingPhpExtensions $wamp
    if ($missing.Count) { Write-Ko "Extensions PHP manquantes dans $($wamp.PhpName) : $($missing -join ', ')"; $problems++ } else { Write-Ok 'Extensions PHP nécessaires présentes' }
    if (-not (Test-Path (Join-Path $script:Project 'vendor\autoload.php'))) { Write-Ko "Dossier « vendor » absent : exécutez « composer install --no-dev » (une fois, avec internet)."; $problems++ } else { Write-Ok "Bibliothèques de l'application présentes" }
    if (-not (Test-Path (Join-Path $script:Project 'public\build\manifest.json'))) { Write-Ko "Interface compilée absente (public\build) : exécutez « npm install » puis « npm run build » (une fois, avec internet)."; $problems++ } else { Write-Ok 'Interface compilée présente (aucun chargement depuis internet)' }
    $free = Get-FreeDiskMb $script:Project
    if ($free -ne $null -and $free -lt 300) { Write-Ko "Espace disque insuffisant : $free Mo libres (300 Mo minimum)."; $problems++ } elseif ($free -ne $null) { Write-Ok "Espace disque : $free Mo libres" }
    if ($problems) { throw "$problems problème(s) à corriger avant de pouvoir démarrer (voir ci-dessus)." }

    # ------------------------------------------------------------------ 2. préparation de l'application
    Write-Step "Préparation de l'application"
    if ($Port -le 0) { $Port = Find-FreePort }
    $env:QCM_PORT = "$Port"
    Write-Ok "Port du serveur : $Port$(if ($Port -ne 80) { ' (le port 80 est utilisé par un autre programme, par exemple WAMP : c''est normal)' })"
    $conf = New-QcmConfig $wamp $Port
    $check = (cmd /c "`"$($wamp.HttpdExe)`" -t -f `"$conf`" -d `"$($wamp.ApacheDir)`" 2>&1") -join "`n"
    if ($check -notmatch 'Syntax OK') { throw "Configuration du serveur invalide :`n$check" }
    Write-Ok 'Configuration du serveur générée et vérifiée'

    $envFile = $script:EnvFile
    if (-not (Test-Path $envFile)) {
        Copy-Item (Join-Path $script:Project '.env.example') $envFile
        Invoke-QcmArtisanChecked $wamp @('key:generate', '--force', '--no-interaction') -Fail | Out-Null
        Write-Ok 'Fichier de configuration (.env) créé, clé de chiffrement générée'
    } else { Write-Ok 'Fichier de configuration (.env) présent' }

    $dbFile = $script:DbFile
    if (-not (Test-Path $dbFile)) { New-Item -ItemType File -Force -Path $dbFile | Out-Null; Write-Ok 'Base de données créée (premier lancement)' }
    Invoke-QcmArtisanChecked $wamp @('migrate', '--force', '--no-interaction') -Fail | Out-Null
    Write-Ok 'Base de données à jour'
    $st = (Invoke-QcmArtisanChecked $wamp @('qcm:status', '--json') -Fail).Trim() | ConvertFrom-Json
    if ($st.questions -eq 0) {
        Write-Host '  Import de la banque de questions (premier lancement)...'
        Invoke-QcmArtisanChecked $wamp @('db:seed', '--force', '--no-interaction') -Fail | Out-Null
        $st = (Invoke-QcmArtisanChecked $wamp @('qcm:status', '--json') -Fail).Trim() | ConvertFrom-Json
    }
    Write-Ok "Banque de questions : $($st.questions) questions"
    if (-not $st.php_ok) { Write-Warn "PHP $($st.php) : transactions SQLite « IMMEDIATE » inactives (PHP 8.4 requis pour 100 participants en toute sécurité)." }
    if ($st.admins -eq 0) {
        Write-Warn "Aucun compte formateur : il faut en créer un pour accéder à l'espace formateur."
        if ($NonInteractive) { Write-Warn "Créez-le plus tard avec : php artisan qcm:make-admin votre@email.org" } else {
            $mail = Read-Host '  Adresse e-mail du formateur'
            if ($mail) { & $wamp.PhpExe -c (Join-Path $script:Runtime 'php.ini') (Join-Path $script:Project 'artisan') 'qcm:make-admin' $mail; if ($LASTEXITCODE -eq 0) { Write-Ok 'Compte formateur créé' } }
        }
    } else { Write-Ok "Compte formateur : $($st.admins)" }

    # ------------------------------------------------------------------ 3. réseau + cache + sauvegarde de démarrage
    Write-Step 'Détection du réseau (quelques secondes)'
    $lan = $null
    try { $lan = (Invoke-QcmArtisan $wamp @('qcm:lan', "--port=$Port", '--announce', '--refresh', '--json')).Trim() | ConvertFrom-Json } catch {}
    if ($lan -and $lan.address) {
        $env:APP_URL = $lan.url
        Write-Ok "Adresse du PC sur le réseau : $($lan.url)  ($($lan.label))"
        if ($lan.candidates.Count -gt 1) { Write-Warn "Plusieurs adresses détectées ($(($lan.candidates | ForEach-Object { $_.address }) -join ', ')) : si les téléphones n'arrivent pas à se connecter, choisissez l'adresse dans Espace formateur > Réglages." }
    } else { Write-Warn "Aucun réseau détecté : connectez le PC au Wi-Fi ou au câble de la salle. L'adresse s'affichera sur la page Salle dès que le réseau sera là." }

    Write-Host '  Mise en cache (configuration, routes, vues)...'
    Invoke-QcmArtisanChecked $wamp @('optimize:clear') | Out-Null
    foreach ($c in 'config:cache', 'route:cache', 'view:cache', 'qcm:warm-views', 'event:cache') { Invoke-QcmArtisanChecked $wamp @($c) -Fail | Out-Null }
    Write-Ok 'Application optimisée pour la session'
    # Version portable : le lien public\storage (logo) pointe vers un chemin absolu ; on le refait à chaque démarrage (dossier déplacé…).
    if ($script:Portable) { Invoke-QcmArtisan $wamp @('storage:link', '--force') | Out-Null }

    try { $o = (Invoke-QcmArtisan $wamp @('qcm:backup', '--reason=demarrage')).Trim(); Write-Ok $o } catch { Write-Warn 'Sauvegarde de démarrage impossible.' }

    # ------------------------------------------------------------------ 4. démarrage des services
    Write-Step 'Démarrage du serveur'
    $global:QcmState.Apache = Start-QcmApache $wamp $conf
    if (-not (Wait-Port $Port 25)) {
        $log = Join-Path $script:Logs 'apache-error.log'
        $tail = if (Test-Path $log) { (Get-Content $log -Tail 8) -join "`n" } else { '(pas de journal)' }
        throw "Le serveur n'a pas démarré sur le port $Port.`n$tail"
    }
    $ping = try { (Invoke-WebRequest "http://127.0.0.1:$Port/ping" -UseBasicParsing -TimeoutSec 15).Content } catch { '' }
    if ($ping -notmatch 'QCM OK') { throw "Le serveur répond mais l'application ne démarre pas : consultez $($script:Logs)\laravel.log et $($script:Logs)\php-error.log." }
    Write-Ok 'Serveur démarré (200 connexions simultanées) et application opérationnelle'

    $global:QcmState.Scheduler = Start-Background $wamp.PhpExe @('-c', "`"$(Join-Path $script:Runtime 'php.ini')`"", "`"$(Join-Path $script:Project 'artisan')`"", 'schedule:work') 'planificateur'
    Write-Ok 'Planificateur démarré (sauvegarde toutes les 10 min, clôture des tests abandonnés)'
    # Adresse mémorisable « qcm.local » (mDNS). Facultatif : une panne du répondeur ne gêne jamais le QCM.
    $global:QcmState.Mdns = Start-Background $wamp.PhpExe @('-c', "`"$(Join-Path $script:Runtime 'php.ini')`"", "`"$(Join-Path $PSScriptRoot 'mdns-responder.php')`"") 'mdns'
    Start-Sleep -Milliseconds 800
    if (Test-Alive $global:QcmState.Mdns.Id) { Write-Ok 'Nom mémorisable actif (voir Réglages › Adresse mémorisable ; l''adresse numérique reste la référence)' } else { Write-Warn "Le nom mémorisable (mDNS) n'a pas démarré : voir $($script:Logs)\mdns.log. Le QCM fonctionne normalement avec son adresse numérique." }
    $global:QcmState.Started = $true
    Set-Content -Path $mainPidFile -Value $PID
    try { Set-KeepAwake $true; Write-Ok "Mise en veille bloquée tant que cette fenêtre reste ouverte" } catch { Write-Warn "Impossible de bloquer la mise en veille : désactivez-la dans les paramètres d'alimentation de Windows." }

    # ------------------------------------------------------------------ 5. avertissements réseau
    switch (Get-QcmFirewallState $wamp) {
        'ok'    { Write-Ok 'Pare-feu : règle du QCM présente' }
        'autre' { Write-Warn "Pare-feu : la règle du QCM vise un autre emplacement (dossier du QCM déplacé ou copié ?). Les téléphones ne pourront pas se connecter. Relancez UNE FOIS « Autoriser le pare-feu.bat »." }
        default { Write-Warn "Pare-feu : aucune règle pour le QCM. Les téléphones ne pourront pas se connecter. Lancez UNE FOIS « Autoriser le pare-feu.bat »." }
    }
    try {
        $pub = @(Get-NetConnectionProfile -ErrorAction Stop | Where-Object { $_.NetworkCategory -eq 'Public' -and $_.IPv4Connectivity -ne 'Disconnected' })
        if ($pub.Count) { Write-Warn "Le réseau « $($pub[0].Name) » est en profil PUBLIC : Windows bloque alors les connexions des téléphones. Lancez « Autoriser le pare-feu.bat » (il propose de le passer en Privé)." }
    } catch {}

    # ------------------------------------------------------------------ 6. affichage de l'adresse
    $url = if ($lan -and $lan.url) { $lan.url } else { "http://localhost:$Port" }
    $global:QcmState.LastUrl = $url
    Write-Host ''
    Write-Host '  ============================================================' -ForegroundColor Green
    Write-Host '    LE QCM EST PRET' -ForegroundColor Green
    Write-Host '  ============================================================' -ForegroundColor Green
    Write-Host ''
    Write-Host "    Adresse pour les participants :  $url" -ForegroundColor White
    if ($lan -and $lan.wifi) { Write-Host "    Reseau Wi-Fi :                   $($lan.wifi)" }
    Write-Host "    Page a projeter :                http://localhost:$Port/salle"
    Write-Host "    Espace formateur (sur ce PC) :   http://localhost:$Port/admin"
    Write-Host ''
    if ($lan -and $lan.matrix) { Show-QrCode $lan.matrix; Write-Host '' }
    Write-Host '    NE FERMEZ PAS cette fenetre pendant la session.' -ForegroundColor Yellow
    Write-Host '    Pour arreter : Ctrl+C ici, ou double-clic sur « Arreter le QCM ».' -ForegroundColor Yellow
    Write-Host ''
    if (-not $NoBrowser) { Start-Process "http://localhost:$Port/salle" | Out-Null }

    # ------------------------------------------------------------------ 7. surveillance
    $began = Get-Date; $tick = 0
    while ($true) {
        Start-Sleep -Seconds 2; $tick++
        if (Test-Path $stopFlag) { Write-Host '  Arrêt demandé.'; break }
        if ($AutoStopAfter -gt 0 -and ((Get-Date) - $began).TotalSeconds -ge $AutoStopAfter) { Write-Host "  Arrêt automatique ($AutoStopAfter s)."; break }

        # Le serveur tombe ? On le relance (au plus 5 fois en 10 minutes, sinon on le dit clairement).
        if (-not (Test-Alive $global:QcmState.Apache.Id)) {
            $global:QcmState.Restarts = @($global:QcmState.Restarts | Where-Object { ((Get-Date) - $_).TotalMinutes -lt 10 }) + (Get-Date)
            if ($global:QcmState.Restarts.Count -gt 5) { Write-Ko "Le serveur s'arrête sans cesse : consultez $($script:Logs)\apache-error.log. Arrêt du lanceur."; break }
            Write-Warn "$(Get-Date -Format 'HH:mm:ss')  Le serveur s'est arrêté : redémarrage automatique..."
            $global:QcmState.Apache = Start-QcmApache $wamp $conf
            if (Wait-Port $Port 25) { Write-Ok "$(Get-Date -Format 'HH:mm:ss')  Serveur relancé." } else { Write-Ko 'Redémarrage impossible.' }
        }
        if (-not (Test-Alive $global:QcmState.Scheduler.Id)) {
            Write-Warn "$(Get-Date -Format 'HH:mm:ss')  Le planificateur s'est arrêté : redémarrage."
            $global:QcmState.Scheduler = Start-Background $wamp.PhpExe @('-c', "`"$(Join-Path $script:Runtime 'php.ini')`"", "`"$(Join-Path $script:Project 'artisan')`"", 'schedule:work') 'planificateur'
        }

        if ($global:QcmState.Mdns -and -not (Test-Alive $global:QcmState.Mdns.Id) -and ($tick % 30 -eq 0)) {   # relance discrète (sans bruit) toutes les minutes
            $global:QcmState.Mdns = Start-Background $wamp.PhpExe @('-c', "`"$(Join-Path $script:Runtime 'php.ini')`"", "`"$(Join-Path $PSScriptRoot 'mdns-responder.php')`"") 'mdns'
        }

        # Toutes les 30 s : l'adresse du PC a-t-elle changé ? (Wi-Fi reconnecté, nouveau bail DHCP…)
        if ($tick % 15 -eq 0) {
            $rs = Get-RoomState $Port
            if ($rs -and $rs.url -and $rs.changed -and $global:QcmState.AlertedUrl -ne $rs.url) {
                $global:QcmState.AlertedUrl = $rs.url
                [Console]::Beep(880, 300)
                Write-Host ''
                Write-Host "  !!! $(Get-Date -Format 'HH:mm:ss')  L'ADRESSE DU SERVEUR A CHANGE !" -ForegroundColor Red
                Write-Host "      Nouvelle adresse : $($rs.url)   (les participants avaient : $($rs.announced))" -ForegroundColor Red
                Write-Host '      Les participants deja connectes peuvent perdre la connexion : montrez-leur la page Salle (nouvelle adresse + QR).' -ForegroundColor Red
                try { $n = (Invoke-QcmArtisan $wamp @('qcm:lan', "--port=$Port", '--json')).Trim() | ConvertFrom-Json; if ($n.matrix) { Show-QrCode $n.matrix } } catch {}
                Write-Host ''
            }
        }
    }
}
catch {
    Write-Host ''
    Write-Host "  ERREUR : $($_.Exception.Message)" -ForegroundColor Red
    $script:Failed = $true
}
finally {
    Invoke-QcmCleanup
}
if ($script:Failed) { exit 1 }
