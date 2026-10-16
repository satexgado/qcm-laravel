# QCM d'évaluation JCI — Laravel 12 + SQLite

Version Laravel de l'application `base/` (fichier HTML autonome). PHP **8.3** requis (le `composer.lock` est résolu pour la plateforme 8.3.0).

## Ce qui change par rapport à l'application d'origine

- Les données (tentatives, réglages, banque) sont dans **SQLite** côté serveur, partagées entre tous les navigateurs.
- Le **score est calculé par le serveur** ; les bonnes réponses ne sont jamais envoyées au candidat avant la soumission ; l'échéance fait foi côté serveur.
- **Évaluations sur convocation** : le formateur crée, dans l'onglet *Convocations*, un candidat + un type (normale / approfondie) ; un **code personnel à usage unique** (ex. `K7M2Q-9XDRT`) est généré, que le candidat saisit pour lancer son évaluation (le code identifie la personne et le type). Pour repasser, nouvelle convocation (bouton « Nouvelle convocation » depuis un résultat). Création unitaire ou par lot, annulation possible. Le compte formateur est un compte Laravel.
- **Entraînement libre et anonyme** pour tout le monde (aucun code, aucune saisie) : 20 questions / 20 min, refaisable. **Évaluation normale** (30 / 35 min) et **approfondie** (40 / 45 min) uniquement sur convocation. Questions, durée et seuil de chaque type se règlent dans *Réglages* (défauts dans `config/qcm.php`, posés par le seeder). Les tentatives déjà démarrées gardent leurs valeurs ; l'espace formateur sépare les entraînements (« Anonyme ») des évaluations (filtre « Type de test », évaluations par défaut).
- PDF (dompdf) et Excel (maatwebsite/excel) générés côté serveur, sans CDN.

## Installation (développement)

```bash
composer install
cp .env.example .env && php artisan key:generate
touch database/database.sqlite            # Windows : type nul > database\database.sqlite
php artisan migrate --seed                # schéma + banque de 417 questions + réglages par défaut
php artisan storage:link
php artisan qcm:make-admin formateur@exemple.org   # demande le mot de passe (12 car. min.)
npm install && npm run build              # le build (public/build) est versionné
php artisan serve
```

Tests : `composer test` (SQLite en mémoire, ne touche jamais `database.sqlite`).

## Déploiement (serveur PHP 8.3)

Extensions PHP : `pdo_sqlite`, `sqlite3`, `mbstring`, `xml`, `dom`, `zip`, `gd`, `fileinfo`, `openssl`, `ctype`, `tokenizer`.

1. Déposer le projet **hors** du dossier web ; le *document root* doit pointer sur `public/`.
2. `composer install --no-dev -o` (sinon livrer `vendor/` précompilé si pas d'accès SSH).
3. `.env` de production : `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://…`, `php artisan key:generate`, `SESSION_SECURE_COOKIE=true` (HTTPS).
4. `touch database/database.sqlite && php artisan migrate --force --seed && php artisan storage:link`
5. `php artisan qcm:make-admin <email>`
6. `php artisan config:cache && php artisan route:cache && php artisan view:cache`
7. Droits d'écriture pour l'utilisateur web sur `storage/`, `bootstrap/cache/` **et le dossier `database/`** (SQLite crée des fichiers `-wal`/`-shm` à côté de la base).
8. Cron (clôture automatique des tentatives abandonnées) : `* * * * * cd /chemin/projet && php artisan schedule:run >> /dev/null 2>&1`
9. Sauvegarde : copier `database/database.sqlite` (idéalement via `sqlite3 database.sqlite ".backup sauvegarde.sqlite"`) et `storage/app/public/` (logo).

Mises à jour de la banque : à partir d'un `questions.js` révisé, `node database/seeders/data/convert-questions.mjs <questions.js>` régénère `database/seeders/data/questions.json` (et refuse d'écrire si un contrôle d'intégrité échoue) ; relire le `git diff`, **arrêter le QCM**, faire une sauvegarde (`php artisan qcm:backup`), puis `php artisan db:seed --class=QuestionsSeeder --force` (`--force` est obligatoire en production, sinon la commande attend une confirmation) — l'import est idempotent, ne supprime aucune option (donc aucune réponse déjà donnée) et conserve l'état actif/inactif des questions.

## Architecture

- `app/Services/` : `QuestionPicker` (tirage de 20 questions en alternant les thèmes), `AttemptService` (démarrage, réponses, soumission/notation), `Scorer`, `NameNormalizer`, `AttemptReport`, `ResultPdf`.
- `app/Http/Controllers/` : parcours candidat (`ParticipantController`, `AttemptController`) et `Admin/*` (résultats, stats, banque, réglages, export).
- `resources/js/quiz.js` : composant Alpine du QCM (chrono basé sur l'heure serveur, autosauvegarde, récap, raccourcis ←/→).
- Sécurité : limitation des essais de code personnel (8 erreurs / 5 min / IP) et des démarrages d'entraînement (30 / 10 min / IP) et de la connexion formateur (5 / 5 min), tentative accessible uniquement depuis la session qui l'a démarrée (jeton ULID), en-têtes de sécurité, `no-store` sur les pages de tentative/admin, neutralisation des formules Excel.

## Réseau local (salle de formation, sans internet)

Profil de configuration : `.env.example` (sessions/cache en fichiers, `APP_DEBUG=false`, transactions SQLite `IMMEDIATE`).
**PHP ≥ 8.4 obligatoire pour le serveur de salle** : sous PHP 8.3, Laravel ignore `transaction_mode` et les écritures simultanées échouent avec « database is locked » (voir `docs/charge-phase1.md`).

Test de charge (sur un serveur réellement démarré, hors session réelle) :

```bash
php artisan qcm:loadtest --url=http://192.168.1.8:8080 --users=100 --scenario=all
```

Scénarios : `steady` (régime établi), `start-burst` (100 démarrages en 5 s), `submit-burst` (100 validations en 3 s). Le rapport est enregistré dans `storage/app/loadtest/`.
Serveur de test Windows (Apache de WAMP) : `deploy/windows/demarrer-test.ps1 -Optimize` (la config en cache est retirée à l'arrêt, `-Stop`, car elle fausserait les tests).

### Lancement en salle (Windows) et documentation

- **Guide pas à pas** : [GUIDE-INSTALLATION.md](GUIDE-INSTALLATION.md) (installation, session, Wi-Fi, sauvegardes, dépannage).
- Double-clic : `Lancer le QCM.bat`, `Arreter le QCM.bat`, `Diagnostic reseau.bat`, `Autoriser le pare-feu.bat` (une seule fois).
- **Rapport de charge** (100 participants, pile réelle) : [docs/RAPPORT-CHARGE.md](docs/RAPPORT-CHARGE.md).
- Tests : `php artisan test` (PHP) et `npm test` (resynchronisation). Arrêter le QCM avant (caches de configuration).
- Exigence serveur : **PHP 8.4** pour la salle (le mode de transaction SQLite `IMMEDIATE` est ignoré par Laravel sous PHP 8.3).
- **QR personnel** : bouton « QR » par convocation et planche de cartes A4 (`/admin/invitations/cartes`) ; le lien `/e/{code}` affiche une confirmation puis démarre par POST (aucun démarrage au simple scan).
- **Notation** : choix unique / vrai-faux = 1 point ou 0 ; choix multiples = (bonnes cochées − mauvaises cochées) ÷ nombre de bonnes réponses, minimum 0 (`Scorer::points`). Score décimal (`attempts.score`), points par question dans `attempt_questions.points`. `php artisan qcm:rescore [--apply]` recalcule les tentatives terminées (simulation par défaut).

- **Banque de questions** : modification dans l'admin, export et import Excel avec aperçu modifiable : voir [docs/BANQUE-DE-QUESTIONS.md](docs/BANQUE-DE-QUESTIONS.md). Une fois la banque modifiée dans l'application, la base fait foi : ne relancez plus `QuestionsSeeder` (il écraserait vos modifications).
