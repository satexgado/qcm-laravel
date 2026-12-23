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


---

# Optimisations de performance (7 oct. 2026) — avant / après

Même PC, même outil (`qcm:loadtest --scenario=all`), pile réelle (Apache, PHP 8.4). « Avant » = rapport ci-dessus (100) et mesure de référence à 200 faite avant les modifications.
Erreurs HTTP : 100 participants 0 → 0 ; 200 participants 0 → 0.

| Participants | Scénario | Requête | p95 avant (ms) | p95 après (ms) | p99 avant (ms) | p99 après (ms) |
|---|---|---|---|---|---|---|
| 100 participants | steady | POST /evaluation | 54 | 69 | 72 | 87 |
| 100 participants | steady | PUT sync | 48 | 62 | 66 | 84 |
| 100 participants | steady | POST submit | 58 | 71 | 68 | 84 |
| 100 participants | start-burst | POST /evaluation | 182 | 95 | 462 | 110 |
| 100 participants | start-burst | PUT sync | 111 | 107 | 213 | 156 |
| 100 participants | start-burst | POST submit | 97 | 78 | 144 | 147 |
| 100 participants | submit-burst | POST /evaluation | 64 | 70 | 97 | 80 |
| 100 participants | submit-burst | PUT sync | 49 | 61 | 100 | 74 |
| 100 participants | submit-burst | POST submit | 81 | 90 | 115 | 200 |
| 200 participants | steady | POST /evaluation | 209 | 120 | 523 | 138 |
| 200 participants | steady | PUT sync | 80 | 88 | 218 | 151 |
| 200 participants | steady | POST submit | 69 | 120 | 148 | 165 |
| 200 participants | start-burst | POST /evaluation | 3958 | 486 | 5539 | 1249 |
| 200 participants | start-burst | PUT sync | 2507 | 479 | 4248 | 1537 |
| 200 participants | start-burst | POST submit | 3159 | 246 | 4925 | 407 |
| 200 participants | submit-burst | POST /evaluation | 102 | 97 | 375 | 116 |
| 200 participants | submit-burst | PUT sync | 79 | 84 | 292 | 141 |
| 200 participants | submit-burst | POST submit | 194 | 208 | 352 | 458 |

## Ce qui a été changé
1. **Battement de cœur en lecture seule** (`AttemptService::sync`) : plus de transaction ni de verrou d'écriture pour un `sync` vide.
2. **API du quiz sans session ni cookies** (`PUT sync`, `POST submit`) : plus aucun fichier de session lu/écrit par requête.
3. **Démarrage d'un test** : tirage, options et mélange faits *avant* la transaction ; insertion de toutes les questions en **une requête** ; liste des questions actives en cache 60 s (invalidée quand la banque change).
4. **Validation** : 2 `UPDATE` au lieu d'un par question ; `state()` en une requête.
5. **Sessions** : ramasse-miettes aléatoire désactivé, purge horaire planifiée ; entretien SQLite planifié (`PRAGMA optimize`, `wal_checkpoint`) ; pragmas `cache_size`, `temp_store`, `mmap_size`.
6. **Vues Blade précompilées avec les bons chemins** (`qcm:warm-views`) : `view:cache` est inopérant sous Windows (chemins en `\`) et, à 200 requêtes simultanées, la première compilation d'une vue a échoué une fois (« rename … Accès refusé », HTTP 500). Corrigé au lancement.
7. **Battement avec jitter** (15 s ± 20 %) ; **journal des requêtes lentes** (> 300 ms, `QCM_SLOW_MS`) ; diagnostic : batterie, plan d'alimentation, antivirus.

## Limites
- À 200 participants le démarrage groupé reste le moment le plus lent (p95 ≈ 0,5 s, max ≈ 1,6 s) ; aucun test au-delà de 200.
- Les variations d'une mesure à l'autre (autres programmes du PC) sont de l'ordre de ±20 % sur les médianes ; seuls les écarts importants (démarrage et validation groupés) sont significatifs.
- Toujours : client de test sur le même PC, Wi-Fi non testé.


---

# Contrôle de non-régression après le journal des sorties, les points partiels, le tableau de bord en direct (16 oct. 2026)

Même PC, même outil, pile réelle (Apache, PHP 8.4). Ces mesures ne comprennent pas d'événements « sortie de la page » (l'outil de test n'en envoie pas) : elles valident surtout que les nouvelles fonctions n'ont **pas dégradé le chemin d'envoi des réponses** (le signal de vie du tableau de bord passe par un cache fichier, sans écriture en base).

| Participants | Scénario | Requête | p50 ms | p95 ms | p99 ms | max ms | Erreurs |
|---|---|---|---|---|---|---|---|
| 100 | steady | POST /evaluation | 25 | 33 | 36 | 155 | 0 |
| 100 | steady | PUT sync | 17 | 36 | 54 | 111 | 0 |
| 100 | steady | POST submit | 20 | 30 | 41 | 44 | 0 |
| 100 | start-burst | POST /evaluation | 29 | 50 | 57 | 74 | 0 |
| 100 | start-burst | PUT sync | 18 | 51 | 69 | 116 | 0 |
| 100 | start-burst | POST submit | 20 | 42 | 57 | 74 | 0 |
| 100 | submit-burst | POST /evaluation | 26 | 34 | 41 | 52 | 0 |
| 100 | submit-burst | PUT sync | 17 | 35 | 53 | 70 | 0 |
| 100 | submit-burst | POST submit | 19 | 38 | 42 | 43 | 0 |
| 200 | steady | POST /evaluation | 25 | 36 | 49 | 52 | 0 |
| 200 | steady | PUT sync | 18 | 52 | 85 | 218 | 0 |
| 200 | steady | POST submit | 21 | 40 | 59 | 68 | 0 |
| 200 | start-burst | POST /evaluation | 35 | 67 | 109 | 129 | 0 |
| 200 | start-burst | PUT sync | 29 | 110 | 217 | 563 | 0 |
| 200 | start-burst | POST submit | 27 | 70 | 159 | 202 | 0 |
| 200 | submit-burst | POST /evaluation | 26 | 39 | 59 | 82 | 0 |
| 200 | submit-burst | PUT sync | 18 | 51 | 88 | 276 | 0 |
| 200 | submit-burst | POST submit | 22 | 58 | 100 | 107 | 0 |

**Résultat : 0 erreur HTTP, aucun « database is locked » ni erreur dans le journal, 100/100 et 200/200 participants menés jusqu'au résultat.** Les latences sont au moins aussi bonnes que lors des mesures précédentes (démarrage groupé à 200 : p95 67 ms).

---

## Sondages et sessions en direct

Mesures du module Sondages, faites le 2026-12-15 sur le même PC, avec la pile réelle (Apache dédié de WAMP, PHP 8.4.15, SQLite en WAL) lancée par `deploy\windows\demarrer-test.ps1` **sur une copie de démonstration de la base** (jamais la vraie base). Outil : `php artisan qcm:loadtest-survey` — N téléphones simulés (curl_multi) qui rejoignent une session en direct, **interrogent au rythme que le serveur leur impose** (en-tête `X-Poll`), répondent (4 types de questions), posent des questions et votent, pendant qu'un animateur simulé ouvre, affiche les résultats et ferme chaque question.

### Usage normal (≤ 3 votes par téléphone)

| Téléphones | Durée | Requêtes | Débit moyen | Erreurs inattendues |
|---|---|---|---|---|
| 100 | 120 s | 2 618 | 21,8 req/s | 0 |
| 200 | 150 s | 4 490 | 29,9 req/s | 0 |

Latences à 200 téléphones (ms) :

| Requête | Nb | p50 | p95 | p99 | max |
|---|---|---|---|---|---|
| arrivée (`join`) | 200 | 55 | 85 | 109 | 159 |
| relevé (`etat`) | 3 049 | 48 | 82 | 96 | 125 |
| réponse | 521 | 56 | 83 | 99 | 110 |
| question du public | 120 | 74 | 103 | 124 | 126 |
| vote | 600 | 46 | 75 | 93 | 117 |

Les 409 comptés sont des refus normaux (réponse arrivée après la fermeture de la question par l'animateur). Les 204 (« inchangé ») sont rares ici parce que chaque réponse fait évoluer le total affiché : la charge de relevé mesurée est donc celle du pire cas.

### Saturation (200 téléphones, jusqu'à 50 votes chacun)

Scénario volontairement excessif : environ 55 votes par seconde en continu, bien plus que ce qu'une salle produit. Les écritures sont sérialisées par SQLite : au-delà d'un certain débit, la file d'attente du verrou d'écriture dépasse `busy_timeout` (10 s).

- Relevés : p99 ≈ 210 ms, aucune erreur (les lectures ne sont jamais bloquées par les écritures).
- Écritures : p95 de 1 à 2,7 s, p99 de 4 à 8 s, **13 refus 503 sur 12 129 requêtes (0,1 %)**.

Ces 503 portent `Retry-After` : le téléphone garde la réponse et réessaie tout seul. Avant ce correctif, la même situation donnait des erreurs 500 et, côté téléphone, une réponse marquée « refusée » (donc perdue) ; ce défaut a été trouvé par cette mesure.

### À savoir
- Le test a lieu **sur le PC serveur** : le réseau Wi-Fi réel (latence, pertes) n'est pas mesuré.
- Tous les téléphones simulés partagent la même adresse IP : la limite de 120 arrivées par minute s'applique, d'où l'étalement des arrivées (0,7 s par participant par défaut).
- Le serveur de développement `php artisan serve` traite une requête à la fois : il n'est pas représentatif, utilisez Apache.
- L'Apache dédié garde le code en mémoire (OPcache) : après toute modification, le redémarrer avant de mesurer.
- L'impact sur un QCM qui se déroulerait **en même temps** dans la même salle n'a pas été mesuré (les deux partagent la même base SQLite).
