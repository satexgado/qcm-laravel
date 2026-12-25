# QCM d'évaluation en salle — Laravel 12 + SQLite

> Faire passer un QCM à **100 à 200 personnes en même temps**, depuis leur téléphone ou leur ordinateur, **sans internet**, avec un seul PC Windows comme serveur.

![Laravel 12](https://img.shields.io/badge/Laravel-12-FF2D20?logo=laravel&logoColor=white)
![PHP 8.4](https://img.shields.io/badge/PHP-8.4-777BB4?logo=php&logoColor=white)
![SQLite](https://img.shields.io/badge/SQLite-WAL-003B57?logo=sqlite&logoColor=white)
![Alpine.js](https://img.shields.io/badge/Alpine.js-3-8BC0D0?logo=alpinedotjs&logoColor=white)
![Tailwind CSS 4](https://img.shields.io/badge/Tailwind_CSS-4-06B6D4?logo=tailwindcss&logoColor=white)
![Hors ligne](https://img.shields.io/badge/réseau-local_uniquement-2ea44f)
[![Licence MIT](https://img.shields.io/badge/licence-MIT-blue)](LICENSE)
[![Télécharger](https://img.shields.io/github/v/release/satexgado/qcm-laravel?label=t%C3%A9l%C3%A9charger&color=2ea44f)](https://github.com/satexgado/qcm-laravel/releases/latest)

Le formateur double-clique sur **« Lancer le QCM »**, projette la page qui s'affiche (adresse + QR code), et les participants scannent pour commencer. Les réponses sont enregistrées sur le PC serveur, le score est calculé côté serveur, et les résultats se consultent, s'exportent (Excel) et s'impriment (PDF) depuis l'espace formateur.

<p align="center">
  <img src="docs/screenshots/salle.png" alt="Page Salle projetée : adresse, QR code et consignes pour rejoindre le QCM" width="860">
</p>

---

## Sommaire

- [Captures d'écran](#captures-décran)
- [Fonctionnalités](#fonctionnalités)
- [Sondages et sessions en direct](#sondages-et-sessions-en-direct)
- [Démarrage rapide (salle de formation)](#démarrage-rapide-salle-de-formation)
- [Installation développeur](#installation-développeur)
- [Architecture](#architecture)
- [Fiabilité et performances](#fiabilité-et-performances)
- [Sécurité](#sécurité)
- [Commandes utiles](#commandes-utiles)
- [Tests](#tests)
- [Déploiement sur un serveur PHP classique](#déploiement-sur-un-serveur-php-classique)
- [Documentation](#documentation)
- [Licence](#licence)

---

## Captures d'écran

*Données de démonstration : candidats fictifs.*

### Côté candidat (téléphone)

<table>
  <tr>
    <td align="center" width="33%"><img src="docs/screenshots/candidat-accueil.png" alt="Accueil : saisie du code personnel ou entraînement libre" width="260"><br><sub>Accueil : code personnel ou entraînement</sub></td>
    <td align="center" width="33%"><img src="docs/screenshots/candidat-question.png" alt="Question avec chrono, progression et état de sauvegarde" width="260"><br><sub>Question : chrono serveur, sauvegarde automatique</sub></td>
    <td align="center" width="33%"><img src="docs/screenshots/candidat-resultat.png" alt="Résultat : score, admission et réussite par thème" width="260"><br><sub>Résultat détaillé par thème</sub></td>
  </tr>
</table>

### Côté candidat (ordinateur)

<img src="docs/screenshots/pc-evaluation.png" alt="Évaluation sur ordinateur : question à choix multiples, chrono et récapitulatif des réponses" width="100%">
<p align="center"><sub>Évaluation : question, chrono serveur et récapitulatif cliquable des 30 questions</sub></p>

<table>
  <tr>
    <td align="center" width="50%"><img src="docs/screenshots/pc-entrainement.png" alt="Entraînement rapide sur ordinateur, sans code ni inscription"><br><sub>Entraînement libre, sans code</sub></td>
    <td align="center" width="50%"><img src="docs/screenshots/pc-resultat.png" alt="Résultat sur ordinateur : score, admission et réussite par thème"><br><sub>Résultat et réussite par thème</sub></td>
  </tr>
</table>

### Côté formateur

**Tableau de bord en direct** : connexion, progression et sorties de page de chaque candidat, actualisé toutes les 5 secondes.

<img src="docs/screenshots/formateur-en-direct.png" alt="Tableau de bord en direct de la session" width="100%">

<table>
  <tr>
    <td align="center" width="50%"><img src="docs/screenshots/formateur-resultats.png" alt="Liste des résultats avec filtres et actions de session"><br><sub>Résultats, filtres et outils de session</sub></td>
    <td align="center" width="50%"><img src="docs/screenshots/formateur-detail.png" alt="Détail d'une tentative avec le journal des sorties de page"><br><sub>Détail d'une tentative et sorties de page</sub></td>
  </tr>
</table>

### Sondages et sessions en direct

<table>
  <tr>
    <td align="center" width="50%"><img src="docs/screenshots/sondages-pilotage.png" alt="Pilotage d’une session : question en cours, résultats et questions du public"><br><sub>Pilotage : question en cours et questions du public</sub></td>
    <td align="center" width="50%"><img src="docs/screenshots/sondages-projection.png" alt="Écran projeté : résultats, QR code et code pour rejoindre"><br><sub>Projection dans la salle</sub></td>
  </tr>
</table>

<table>
  <tr>
    <td align="center" width="50%"><img src="docs/screenshots/sondages-liste.png" alt="Liste des sondages avec leurs actions"><br><sub>Liste des sondages</sub></td>
    <td align="center" width="50%"><img src="docs/screenshots/sondages-resultats.png" alt="Résultats d’un questionnaire"><br><sub>Résultats, export Excel et PDF</sub></td>
  </tr>
</table>

<p align="center"><img src="docs/screenshots/sondages-editeur.png" alt="Éditeur de sondage : réglages et questions" width="560"><br><sub>Création d’un sondage</sub></p>

<table>
  <tr>
    <td align="center" width="33%"><img src="docs/screenshots/participant-questionnaire.png" alt="Questionnaire sur téléphone" width="260"><br><sub>Questionnaire</sub></td>
    <td align="center" width="33%"><img src="docs/screenshots/participant-sondage-direct.png" alt="Question en direct sur téléphone avec résultats" width="260"><br><sub>Question en direct</sub></td>
    <td align="center" width="33%"><img src="docs/screenshots/participant-questions-public.png" alt="Questions du public et votes sur téléphone" width="260"><br><sub>Questions du public</sub></td>
  </tr>
</table>

### Attestation et protection des données

<table>
  <tr>
    <td align="center" width="50%"><img src="docs/screenshots/formateur-attestation.png" alt="Bouton Attestation dans la liste des résultats"><br><sub>Attestation depuis les résultats</sub></td>
    <td align="center" width="50%"><img src="docs/screenshots/attestation.png" alt="Attestation de réussite en PDF"><br><sub>Le document à signer</sub></td>
  </tr>
</table>

<table>
  <tr>
    <td align="center" width="50%"><img src="docs/screenshots/sauvegardes-mot-de-passe.png" alt="Sauvegardes protégées par mot de passe"><br><sub>Sauvegardes chiffrées</sub></td>
    <td align="center" width="50%"><img src="docs/screenshots/purge-anciennes-donnees.png" alt="Aperçu avant effacement des anciennes données"><br><sub>Effacement des anciennes données</sub></td>
  </tr>
</table>

### Version portable (Windows)

**Un double-clic sur « Lancer le QCM.bat »** : le lanceur vérifie l'installation, démarre Apache et PHP fournis dans le dossier, puis affiche l'adresse et le QR code à donner aux participants. [Télécharger](https://github.com/satexgado/qcm-laravel/releases/latest/download/QCM-portable.zip)

<p align="center"><img src="docs/screenshots/portable-lanceur.png" alt="Fenêtre du lanceur de la version portable : vérifications, adresse et QR code" width="560"></p>

---

## Fonctionnalités

### Côté candidat
- **Trois types de test** : *entraînement* libre et anonyme (refaisable), *évaluation normale* et *évaluation approfondie* sur convocation. Nombre de questions, durée et seuil réglables par type.
- **Code personnel à usage unique** (ex. `K7M2Q-9XDRT`) ou **QR code personnel** : le code identifie la personne et le type de test.
- **Chrono basé sur l'heure du serveur**, sauvegarde automatique à chaque réponse, navigation ←/→, récapitulatif avant validation.
- **Résistant aux coupures Wi-Fi** : les réponses sont gardées sur l'appareil et resynchronisées dès le retour du réseau, sans doublon.
- **Résultat détaillé à l'écran** (score, réussite par thème, correction question par question selon le réglage) et **PDF** téléchargeable.
- Interface pensée pour le téléphone : grandes zones tactiles et protections contre les appuis accidentels.

### Côté formateur
- **Convocations** unitaires ou par lot, cartes QR imprimables (planche A4), annulation, nouvelle convocation depuis un résultat.
- **Tableau de bord en direct** : qui est connecté, qui avance, qui a quitté la page.
- **Journal des sorties de page** : chaque passage hors de l'onglet est daté et mesuré (seuil réglable).
- **Incidents de session** : ajouter du temps (à un candidat ou à tous), rouvrir un test validé par erreur, terminer tous les tests, verrouiller les nouveaux départs.
- **Résultats** filtrables et triables, détail par tentative, **export Excel**, **PDF**, **statistiques**.
- **Banque de questions** : édition dans l'interface, **import / export Excel** avec aperçu modifiable avant enregistrement.
- **Notation partielle** pour les choix multiples (voir [Comment le score est calculé](GUIDE-INSTALLATION.md#15-comment-le-score-est-calculé)).
- **Comptes formateurs**, **journal d'audit** des actions sensibles, correction du nom d'un candidat.
- **Sauvegardes** automatiques (démarrage, arrêt, avant import) et restauration en un clic, avec **chiffrement AES-256 facultatif** par mot de passe.
- **Attestation de réussite** en PDF pour les évaluations réussies (logo, signataire réglable, sans la note).
- **Effacement des anciennes données personnelles** (6 à 36 mois), avec aperçu, confirmation et sauvegarde préalable.

### Côté salle
- Lanceur Windows **à double-cliquer** (Apache de WAMP + PHP 8.4), page **Salle** avec adresse et QR code à projeter.
- **Adresse mémorisable** `http://qcm.local:8080` grâce à un petit répondeur mDNS intégré (en plus de l'adresse IP).
- Scripts de **diagnostic réseau** et d'**autorisation du pare-feu**.

---

## Sondages et sessions en direct

Un module **séparé du QCM** (nouvelles tables, aucune convocation ni tentative concernée) pour interroger une salle, façon Slido, sans rien installer : le participant saisit un **code à 6 caractères** ou scanne un QR code.

- **Questionnaire rapide** : chacun répond à son rythme, résultats visibles « à la fermeture », « dès qu'on a terminé » ou jamais.
- **Session en direct** : l'animateur ouvre les questions une par une, affiche les résultats, passe à la suivante ; un **écran de projection** (plein écran, QR code inclus) suit en temps réel.
- **Types de questions** : choix unique, choix multiple, échelle de 1 à 5, réponse libre, nuage de mots.
- **Q&R du public** : questions des participants, votes, validation préalable facultative, mise à l'écran, filtre de mots interdits.
- **Anonymat réglable** (anonyme, prénom, nom) ; aucun compte, l'appareil est reconnu par un jeton aléatoire dont seule l'empreinte est conservée.
- **Frein au vote répété** : 3 participations au maximum depuis une même adresse réseau (`QCM_SURVEY_MAX_PER_IP`, désactivable par sondage).
- **Résultats** à l'écran, **export Excel** et **PDF**, suppression avec sauvegarde automatique préalable.
- **Temps réel sans WebSocket** : relevés courts dont **le serveur fixe le rythme** selon l'affluence (téléphones : 3 à 10 s ; projection : 2 s), réponse « inchangé » quasi gratuite ; l'interface `LiveChannel` permettrait de passer à Reverb plus tard.
- Mesuré sur la pile réelle (Apache + PHP 8.4) : **200 téléphones simulés, 0 erreur, p99 ≈ 125 ms** (voir [docs/RAPPORT-CHARGE.md](docs/RAPPORT-CHARGE.md#sondages-et-sessions-en-direct)). Guide pas à pas : [chapitre 25 du guide](GUIDE-INSTALLATION.md#25-sondages-et-sessions-en-direct).

---

## Démarrage rapide (salle de formation)

Prérequis : un PC **Windows 10/11** avec **WAMP** et **PHP 8.4**, et un routeur ou une borne Wi-Fi. Pas besoin d'internet le jour J.

**Version portable (recommandée)** : un dossier qui embarque Apache et PHP 8.4. Rien à installer, ni WAMP ni PHP : on copie le dossier sur n'importe quel PC Windows 64 bits et on double-clique. Les données (base, configuration, sauvegardes, logo) vivent à part dans `donnees\`, ce qui permet de remplacer l'application sans y toucher.

**[⬇ Télécharger QCM-portable.zip](https://github.com/satexgado/qcm-laravel/releases/latest/download/QCM-portable.zip)** (environ 80 Mo), décompresser, puis suivre `LISEZMOI.txt`. Toutes les versions : [page des releases](https://github.com/satexgado/qcm-laravel/releases).

Pour la fabriquer soi-même depuis le dépôt :

```powershell
powershell -ExecutionPolicy Bypass -File deploy\windows\construire-portable.ps1 -Zip
```

Détails : [GUIDE-INSTALLATION.md, chapitre 24](GUIDE-INSTALLATION.md#24-version-portable-sans-wamp-ni-php-à-installer).

| Fichier à double-cliquer | Rôle |
|---|---|
| `Autoriser le pare-feu.bat` | Une seule fois (administrateur) : ouvre le port du QCM et le mDNS. |
| `Lancer le QCM.bat` | Démarre le serveur et ouvre la page **Salle** à projeter. |
| `Diagnostic reseau.bat` | Vérifie le réseau, le pare-feu, l'antivirus et `qcm.local`. |
| `Arreter le QCM.bat` | Arrête proprement (avec sauvegarde). |

Le guide pas à pas, écrit pour un formateur non technicien, est ici : **[GUIDE-INSTALLATION.md](GUIDE-INSTALLATION.md)** (installation, déroulé d'une session, Wi-Fi pour 100 personnes, sauvegardes, dépannage).

---

## Installation développeur

```bash
git clone https://github.com/satexgado/qcm-laravel.git
cd qcm-laravel
composer install
cp .env.example .env && php artisan key:generate
touch database/database.sqlite          # Windows : type nul > database\database.sqlite
php artisan migrate --seed              # schéma + banque de questions + réglages par défaut
php artisan storage:link
php artisan qcm:make-admin formateur@exemple.org   # mot de passe demandé (12 caractères min.)
npm install && npm run build            # le build (public/build) est versionné
php artisan serve
```

- Candidat : `http://127.0.0.1:8000` · Espace formateur : `http://127.0.0.1:8000/admin`
- Par défaut, l'espace formateur n'est accessible que depuis le PC serveur lui-même (option dans *Réglages*).

> **PHP 8.4 est requis pour le serveur de salle.** Sous PHP 8.3, Laravel ignore le mode de transaction SQLite `IMMEDIATE` et les écritures simultanées peuvent échouer (« database is locked »). Le `composer.lock` reste résolu pour PHP 8.3 afin de pouvoir développer sur l'une ou l'autre version.

---

## Architecture

```
Téléphones / PC des participants ──Wi-Fi──► Routeur ◄── PC serveur Windows
                                                         ├─ Apache (WAMP) + PHP 8.4
                                                         ├─ Laravel 12 ── SQLite (WAL)
                                                         └─ Répondeur mDNS « qcm.local »
```

| Dossier | Contenu |
|---|---|
| `app/Services/` | Logique métier : `AttemptService` (démarrage, réponses, soumission), `Scorer`, `QuestionPicker` (tirage équilibré par thème), `AttemptAdmin` (temps ajouté, réouverture), `LiveBoard`, `AttemptEventSummary`, `ResultPdf`, `BackupService`, `Mdns`, `Audit`… |
| `app/Http/Controllers/` | Parcours candidat (`ParticipantController`, `AttemptController`) et espace formateur (`Admin/*`). |
| `resources/js/` | `quiz.js` (composant Alpine du QCM), `events.js` (détection des sorties de page), logique de resynchronisation hors ligne. |
| `deploy/windows/` | Lanceur PowerShell, modèles de configuration Apache/PHP, répondeur mDNS, diagnostic. |
| `database/seeders/data/` | Banque de questions initiale (JSON). |

**Choix techniques**
- **SQLite en mode WAL** avec `busy_timeout` et transactions `IMMEDIATE` : un seul fichier, aucune base à installer, et 200 écritures simultanées tiennent sans verrou.
- **Synchronisation idempotente** (`PUT /attempt/{token}/sync`) : le client peut renvoyer la même réponse autant de fois que nécessaire (coupure, rechargement), le serveur ne compte qu'une fois.
- **Aucune dépendance en ligne** : polices, scripts et styles sont compilés et servis localement ; PDF (dompdf) et Excel (maatwebsite/excel) générés sur le serveur.

---

## Fiabilité et performances

Tests de charge sur la pile réelle (Apache + PHP 8.4 + SQLite), commande `qcm:loadtest` :

| Participants | Scénarios | Résultat |
|---|---|---|
| 100 | régime établi, démarrage groupé, validation groupée | **0 erreur**, 100/100 jusqu'au résultat |
| 200 | régime établi, démarrage groupé, validation groupée | **0 erreur**, 200/200 jusqu'au résultat |

Détails, latences p50/p95/p99 et réglages du PC : [docs/RAPPORT-CHARGE.md](docs/RAPPORT-CHARGE.md).

---

## Sécurité

- **Score calculé par le serveur** ; les bonnes réponses ne sont jamais envoyées avant la soumission ; l'échéance fait foi côté serveur.
- Espace formateur **réservé au PC serveur** par défaut (adresse d'origine lue sans faire confiance aux en-têtes de proxy), déconnexion après inactivité, sessions invalidées au changement de mot de passe.
- **Limitation des essais** : codes personnels, démarrages d'entraînement et connexion formateur.
- Une tentative n'est accessible que par son **jeton** (ULID) ; un lien QR affiche une confirmation avant tout démarrage.
- En-têtes de sécurité, `no-store` sur les pages de test et d'administration, **neutralisation des formules** dans les exports et imports Excel.
- **Journal d'audit** (comptes, temps ajouté, réouvertures, imports, restaurations, renommages), sans aucun mot de passe stocké.

---

## Commandes utiles

| Commande | Rôle |
|---|---|
| `php artisan qcm:make-admin <email>` | Crée un compte formateur. |
| `php artisan qcm:status` | Résumé de l'installation (base, banque, compte formateur, version de PHP). |
| `php artisan qcm:backup --reason=manuelle` | Sauvegarde de la base. |
| `php artisan qcm:restore [fichier.zip] [--yes]` | Liste ou restaure une sauvegarde. |
| `php artisan qcm:rescore [--apply]` | Recalcule les scores (simulation par défaut). |
| `php artisan qcm:close-expired` | Clôture les tentatives dont le temps est écoulé (planifiée). |
| `php artisan qcm:loadtest --url=… --users=100 --scenario=all` | Test de charge (jamais pendant une vraie session). |
| `php artisan qcm:loadtest-survey --url=… --users=100` | Test de charge des sondages (crée puis supprime son propre sondage ; jamais pendant une vraie session). |
| `php artisan qcm:warm-views` | Précompile les vues Blade. |
| `deploy\windows\construire-portable.ps1 [-Zip] [-AvecDonnees] [-Force]` | Fabrique la version portable (Apache + PHP inclus). |

---

## Tests

```bash
php artisan test   # tests PHP (SQLite en mémoire, ne touche jamais database.sqlite)
npm test           # tests JavaScript (resynchronisation, sorties de page)
```

Arrêtez le QCM avant de lancer les tests : la configuration mise en cache par le lanceur fausserait l'isolation.

---

## Déploiement sur un serveur PHP classique

Le projet vise d'abord la salle de formation sous Windows, mais il tourne sur tout serveur PHP 8.4.

Extensions PHP : `pdo_sqlite`, `sqlite3`, `mbstring`, `xml`, `dom`, `zip`, `gd`, `fileinfo`, `openssl`, `ctype`, `tokenizer`, `sockets` (pour `qcm.local`).

1. Placer le projet **hors** du dossier web ; la racine web pointe sur `public/`.
2. `composer install --no-dev -o`
3. `.env` : `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=…`, puis `php artisan key:generate` (et `SESSION_SECURE_COOKIE=true` en HTTPS).
4. `touch database/database.sqlite && php artisan migrate --force --seed && php artisan storage:link`
5. `php artisan qcm:make-admin <email>`
6. `php artisan config:cache && php artisan route:cache && php artisan view:cache`
7. Droits d'écriture sur `storage/`, `bootstrap/cache/` **et `database/`** (SQLite y crée ses fichiers `-wal` et `-shm`).
8. Planificateur : `* * * * * cd /chemin/projet && php artisan schedule:run >> /dev/null 2>&1`

---

## Documentation

| Document | Pour qui |
|---|---|
| [GUIDE-INSTALLATION.md](GUIDE-INSTALLATION.md) | Formateur : installation, session, Wi-Fi, sauvegardes, incidents, dépannage. |
| [docs/BANQUE-DE-QUESTIONS.md](docs/BANQUE-DE-QUESTIONS.md) | Édition de la banque, format Excel d'import/export. |
| [docs/RAPPORT-CHARGE.md](docs/RAPPORT-CHARGE.md) | Méthode et résultats des tests de charge. |

> Une fois la banque modifiée dans l'application, **la base fait foi** : ne relancez plus `QuestionsSeeder`, il écraserait vos modifications.

---

## Licence

Distribué sous licence [MIT](LICENSE).
