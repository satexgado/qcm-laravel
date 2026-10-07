# Mesures de charge — phase 1

Outil : `php artisan qcm:loadtest` (participants simulés en parallèle, mêmes requêtes qu'un navigateur : accueil → code → quiz → réponses espacées de 3 à 8 s → validation → résultat).
Serveur : Apache dédié (binaires WAMP, 200 threads) + mod_php, SQLite. Générateur de charge sur **le même PC** (boucle locale : le Wi-Fi n'est donc pas mesuré). Le 7 octobre 2026.

| Configuration | Participants | Requêtes | Erreurs | Terminés | p95 réponse | p95 démarrage | p95 validation |
|---|---|---|---|---|---|---|---|
| Avant (sessions/cache dans SQLite, debug) — 30 participants | 30 | 374 | 7 | 26/30 | 47 ms | 146 ms | 63 ms |
| Avant — 60 participants | 60 | 682 | 31 | 41/60 | 52 ms | 1848 ms | 61 ms |
| Avant — 100 participants (régime établi) | 100 | 1141 | 768 | 0/100 | 2055 ms | 5008 ms | 2053 ms |
| Étape 1 : fichiers + debug off + config en cache, PHP 8.3 — 100 participants | 100 | 1482 | 30 | 80/100 | 40 ms | 60 ms | 61 ms |
| Étape 1 — démarrage groupé | 100 | 655 | 56 | 56/100 | 44 ms | 64 ms | 44 ms |
| Étape 1 — validation groupée | 100 | 978 | 42 | 74/100 | 37 ms | 85 ms | 52 ms |
| **Final** : + transactions IMMEDIATE (PHP 8.4) — régime établi | 100 | 1625 | 0 | 100/100 | 39 ms | 64 ms | 70 ms |
| **Final** — démarrage groupé (100 en 5 s) | 100 | 862 | 0 | 100/100 | 68 ms | 119 ms | 83 ms |
| **Final** — validation groupée (100 en 3 s) | 100 | 1062 | 0 | 100/100 | 50 ms | 64 ms | 99 ms |

## Ce que les mesures ont révélé (par ordre d'importance)

1. **« database is locked » dès 30-60 participants**, malgré `busy_timeout` : sous PHP 8.3, Laravel ignore `transaction_mode` et ouvre des transactions « DEFERRED » ; une transaction qui lit puis écrit échoue *immédiatement* au moindre conflit. Corrigé par `'transaction_mode' => 'IMMEDIATE'`, **effectif seulement sous PHP ≥ 8.4** (le lanceur choisit donc PHP 8.4 ; un test échoue si PHP < 8.4).
2. **Lecture de `.env` à chaque requête** : sous charge, elle échouait de temps en temps (erreur 500 « clé de chiffrement absente »). Corrigé par la mise en cache de la configuration (le lanceur la fait à chaque démarrage et la retire à l'arrêt ; un garde-fou empêche de lancer les tests avec une config en cache, sinon ils viseraient la vraie base).
3. **Sessions et cache dans SQLite** : chaque requête écrivait dans la base. Déplacés dans des fichiers.
4. Au premier essai à 100 participants (configuration d'origine), **Apache s'est arrêté** en cours de test sans message. Non reproduit depuis (3 passages complets à 100 + essais à 30 et 60) ; à surveiller lors de la recette finale (essai de durée, phase 7).

## Limites de ces mesures
- Boucle locale : ni latence Wi-Fi, ni perte de paquets, ni limite du routeur. Le goulot réel à 100 appareils sera le matériel Wi-Fi.
- Ces chiffres seront refaits en phase 7 avec le protocole de réponse définitif (synchronisation hors-ligne de la phase 2).