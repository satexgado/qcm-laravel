# Rapport de charge final — 100 participants (pile réelle)

Mesures faites le 2026-10-07 sur le PC serveur (Windows 11, 16 cœurs, 31 Go), lancé par `Lancer le QCM` : Apache de WAMP dédié, PHP 8.4.15, SQLite en WAL, adresse réseau réelle `http://192.168.1.8:8080`.
Outil : `php artisan qcm:loadtest --users=100 --scenario=all` (100 participants simulés, ~30 questions, réponses toutes les 3–8 s, validation).

**Limite de la mesure** : le client de test tourne sur le *même PC* que le serveur. Le Wi-Fi et les vrais téléphones ne sont pas testés ; le CPU est partagé avec l'outil de test (résultat donc plutôt pessimiste côté serveur, optimiste côté réseau).
## Passe 1 — réseau stable

### Scénario `steady` — 100 participants, 90.9 s, 1613 requêtes (17.7 req/s), **0 erreur**, 100/100 arrivés au bout

| Requête | Nb | Erreurs | p50 ms | p95 ms | p99 ms | max ms |
|---|---|---|---|---|---|---|
| GET / | 100 | 0 | 23 | 33 | 36 | 45 |
| POST /evaluation | 100 | 0 | 36 | 54 | 72 | 144 |
| GET /attempt (page du QCM) | 100 | 0 | 29 | 41 | 62 | 98 |
| PUT sync | 1113 | 0 | 27 | 48 | 66 | 122 |
| POST submit | 100 | 0 | 34 | 58 | 68 | 80 |
| GET result | 100 | 0 | 19 | 31 | 33 | 45 |

### Scénario `start-burst` — 100 participants, 21.3 s, 865 requêtes (40.5 req/s), **0 erreur**, 100/100 arrivés au bout

| Requête | Nb | Erreurs | p50 ms | p95 ms | p99 ms | max ms |
|---|---|---|---|---|---|---|
| GET / | 100 | 0 | 23 | 31 | 69 | 124 |
| POST /evaluation | 100 | 0 | 67 | 182 | 462 | 1052 |
| GET /attempt (page du QCM) | 100 | 0 | 35 | 55 | 68 | 86 |
| PUT sync | 365 | 0 | 30 | 111 | 213 | 802 |
| POST submit | 100 | 0 | 38 | 97 | 144 | 168 |
| GET result | 100 | 0 | 19 | 34 | 59 | 63 |

### Scénario `submit-burst` — 100 participants, 50.2 s, 1078 requêtes (21.5 req/s), **0 erreur**, 100/100 arrivés au bout

| Requête | Nb | Erreurs | p50 ms | p95 ms | p99 ms | max ms |
|---|---|---|---|---|---|---|
| GET / | 100 | 0 | 23 | 36 | 131 | 135 |
| POST /evaluation | 100 | 0 | 37 | 64 | 97 | 137 |
| GET /attempt (page du QCM) | 100 | 0 | 29 | 75 | 117 | 148 |
| PUT sync | 578 | 0 | 26 | 49 | 100 | 146 |
| POST submit | 100 | 0 | 37 | 81 | 115 | 123 |
| GET result | 100 | 0 | 19 | 29 | 102 | 122 |

## Passe 2 — 20 % des participants coupés 15 s (réponses renvoyées en lot)

### Scénario `steady` — 100 participants, 91.6 s, 1570 requêtes (17.1 req/s), **0 erreur**, 100/100 arrivés au bout

| Requête | Nb | Erreurs | p50 ms | p95 ms | p99 ms | max ms |
|---|---|---|---|---|---|---|
| GET / | 100 | 0 | 23 | 32 | 36 | 87 |
| POST /evaluation | 100 | 0 | 37 | 58 | 134 | 176 |
| GET /attempt (page du QCM) | 100 | 0 | 28 | 43 | 98 | 115 |
| PUT sync | 1070 | 0 | 27 | 48 | 124 | 185 |
| POST submit | 100 | 0 | 37 | 84 | 143 | 162 |
| GET result | 100 | 0 | 17 | 30 | 32 | 33 |

### Scénario `start-burst` — 100 participants, 21.5 s, 782 requêtes (36.4 req/s), **0 erreur**, 100/100 arrivés au bout

| Requête | Nb | Erreurs | p50 ms | p95 ms | p99 ms | max ms |
|---|---|---|---|---|---|---|
| GET / | 100 | 0 | 23 | 30 | 36 | 162 |
| POST /evaluation | 100 | 0 | 59 | 181 | 246 | 295 |
| GET /attempt (page du QCM) | 100 | 0 | 36 | 51 | 160 | 226 |
| PUT sync | 282 | 0 | 30 | 84 | 201 | 354 |
| POST submit | 100 | 0 | 39 | 147 | 204 | 317 |
| GET result | 100 | 0 | 18 | 30 | 148 | 175 |

### Scénario `submit-burst` — 100 participants, 49 s, 1004 requêtes (20.5 req/s), **0 erreur**, 100/100 arrivés au bout

| Requête | Nb | Erreurs | p50 ms | p95 ms | p99 ms | max ms |
|---|---|---|---|---|---|---|
| GET / | 100 | 0 | 22 | 36 | 161 | 225 |
| POST /evaluation | 100 | 0 | 37 | 60 | 157 | 177 |
| GET /attempt (page du QCM) | 100 | 0 | 29 | 44 | 170 | 211 |
| PUT sync | 504 | 0 | 27 | 56 | 169 | 246 |
| POST submit | 100 | 0 | 37 | 67 | 257 | 464 |
| GET result | 100 | 0 | 19 | 135 | 195 | 239 |

## Constats

- **0 erreur HTTP, 0 « database is locked »** (journal Laravel vérifié) sur les 6 scénarios, 100/100 participants menés jusqu'au résultat.
- Le pire cas observé est le **démarrage groupé** (100 démarrages en quelques secondes) : p95 de `POST /evaluation` ≈ 180 ms, max ≈ 1 s. Tout le reste reste sous ~0,5 s en p99.
- Mémoire : Apache ≈ 160 Mo au repos après les tests (processus unique multi-threads, 200 threads).
- Mesures antérieures (`storage/app/loadtest`) : avant corrections (sessions en SQLite, PHP 8.3) puis après ; voir `docs/charge-phase1.md`. Le passage à PHP 8.4 est nécessaire pour que la transaction SQLite `IMMEDIATE` soit appliquée.
- Une sauvegarde déclenchée pendant la charge n'a causé aucune erreur (test `backup-pendant-charge`).

## Ce que ces chiffres ne disent pas

Le goulot réel pour 100 appareils est le **Wi-Fi** (voir `GUIDE-INSTALLATION.md` §8). Faire un essai avec de vrais téléphones avant le jour J.
