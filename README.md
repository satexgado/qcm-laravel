# QCM d'évaluation JCI — Laravel 12 + SQLite

Version Laravel de l'application `base/` (fichier HTML autonome). PHP **8.3** requis (le `composer.lock` est résolu pour la plateforme 8.3.0).

## Ce qui change par rapport à l'application d'origine

- Les données (tentatives, réglages, banque) sont dans **SQLite** côté serveur, partagées entre tous les navigateurs.
- Le **score est calculé par le serveur** ; les bonnes réponses ne sont jamais envoyées au candidat avant la soumission ; l'échéance fait foi côté serveur.
- Le code d'accès et le compte formateur ne sont plus dans le code : code d'accès haché en base (modifiable dans *Réglages*), formateur = compte Laravel.
- « Autoriser une nouvelle tentative » est une action du formateur (le « code formateur » côté candidat n'existe plus).
- **3 types de test au choix du candidat** : Entraînement rapide (20 questions / 20 min, refaisable librement), Évaluation normale (30 / 35 min) et Évaluation approfondie (40 / 45 min), une tentative par évaluation et par type. Questions, durée et seuil de chaque type se règlent dans *Réglages* (défauts dans `config/qcm.php`, posés par le seeder). Les tentatives déjà démarrées gardent leurs valeurs ; l'espace formateur sépare les entraînements des évaluations (filtre « Type de test », évaluations par défaut).
- PDF (dompdf) et Excel (maatwebsite/excel) générés côté serveur, sans CDN.

## Installation (développement)

```bash
composer install
cp .env.example .env && php artisan key:generate
touch database/database.sqlite            # Windows : type nul > database\database.sqlite
# renseigner QCM_ACCESS_CODE dans .env (code d'accès initial des candidats)
php artisan migrate --seed                # schéma + banque de 417 questions + code d'accès initial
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
3. `.env` de production : `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://…`, `php artisan key:generate`, `SESSION_SECURE_COOKIE=true` (HTTPS), `QCM_ACCESS_CODE=…`.
4. `touch database/database.sqlite && php artisan migrate --force --seed && php artisan storage:link`
5. `php artisan qcm:make-admin <email>`
6. `php artisan config:cache && php artisan route:cache && php artisan view:cache`
7. Droits d'écriture pour l'utilisateur web sur `storage/`, `bootstrap/cache/` **et le dossier `database/`** (SQLite crée des fichiers `-wal`/`-shm` à côté de la base).
8. Cron (clôture automatique des tentatives abandonnées) : `* * * * * cd /chemin/projet && php artisan schedule:run >> /dev/null 2>&1`
9. Sauvegarde : copier `database/database.sqlite` (idéalement via `sqlite3 database.sqlite ".backup sauvegarde.sqlite"`) et `storage/app/public/` (logo).

Mises à jour de la banque : modifier `database/seeders/data/questions.json` puis `php artisan db:seed --class=QuestionsSeeder` — l'import est idempotent, ne supprime aucune option (donc aucune réponse déjà donnée) et conserve l'état actif/inactif des questions.

## Architecture

- `app/Services/` : `QuestionPicker` (tirage de 20 questions en alternant les thèmes), `AttemptService` (démarrage, réponses, soumission/notation), `Scorer`, `NameNormalizer`, `AttemptReport`, `ResultPdf`.
- `app/Http/Controllers/` : parcours candidat (`ParticipantController`, `AttemptController`) et `Admin/*` (résultats, stats, banque, réglages, export).
- `resources/js/quiz.js` : composant Alpine du QCM (chrono basé sur l'heure serveur, autosauvegarde, récap, raccourcis ←/→).
- Sécurité : limitation des essais du code d'accès (8 échecs / 5 min / IP) et de la connexion formateur (5 / 5 min), tentative accessible uniquement depuis la session qui l'a démarrée (jeton ULID), en-têtes de sécurité, `no-store` sur les pages de tentative/admin, neutralisation des formules Excel.
