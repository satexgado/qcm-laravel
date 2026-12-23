# Guide d'installation et d'utilisation — QCM en salle de formation

Ce guide explique comment faire passer le QCM à **jusqu'à 100 personnes en même temps**, depuis leur téléphone ou leur ordinateur, **sans internet**, avec un seul PC Windows qui sert de serveur.

> **En une phrase** : vous double-cliquez sur **« Lancer le QCM »** sur le PC serveur, vous projetez la page qui s'ouvre (adresse + QR code), les participants la scannent, et c'est parti.

---

## 1. Comment ça marche (schéma simple)

```
   Téléphones et PC des participants ──(Wi-Fi de la salle)──►  Box / routeur  ◄──(Wi-Fi ou câble)──  PC SERVEUR (Windows)
                                                                                                   « Lancer le QCM »
```

- Le **PC serveur** héberge le QCM et enregistre toutes les réponses dans un fichier sur son disque.
- Les participants se connectent à l'**adresse** affichée (par exemple `http://192.168.1.8:8080`). Pas besoin d'internet : tout fonctionne en réseau local.
- **Deux façons de passer le test** :
  - **Évaluation** (normale ou approfondie) : le formateur crée une **convocation** par candidat ; le candidat saisit son **code personnel** (à usage unique).
  - **Entraînement** : ouvert à tous, sans code ni nom, pour réviser.

---

## 2. Ce qu'il faut

| Élément | Détail |
|---|---|
| **Un PC Windows 10 ou 11** (le « PC serveur ») | Branché sur secteur, pas un petit portable en économie d'énergie. Le Mac n'est pas pris en charge. |
| **WAMP** installé dessus — *ou* la **version portable** (rien à installer, voir chapitre 24) | Il fournit le serveur web. Dossier habituel : `C:\wamp64`. **PHP 8.4** doit être présent dans WAMP (c'est le cas si vous voyez un dossier `C:\wamp64\bin\php\php8.4.xx`). |
| **Un routeur ou une borne Wi-Fi** | Voir le chapitre 8 : c'est le point le plus important pour 100 personnes. |
| Les fichiers du QCM | Le dossier `qcm-laravel` (celui qui contient « Lancer le QCM.bat »). |

> Vous n'avez **pas besoin** de démarrer WAMP : le QCM utilise seulement les programmes de WAMP, avec son propre réglage, sans toucher à vos autres sites.

---

## 3. Première installation (une seule fois, avec internet)

1. **Copiez le dossier `qcm-laravel`** sur le PC serveur (par exemple dans `Documents`).
2. Vérifiez que le dossier contient bien `vendor` et `public\build`. S'ils manquent (copie incomplète), ouvrez un terminal dans le dossier et lancez, avec internet :
   - `composer install --no-dev`
   - `npm install` puis `npm run build`
3. **Double-cliquez sur `Lancer le QCM.bat`.** Au premier lancement, il :
   - crée le fichier de configuration et la clé de sécurité ;
   - crée la base de données et importe les **417 questions** ;
   - vous demande de **créer le compte formateur** : tapez votre adresse e-mail puis choisissez un mot de passe (12 caractères minimum). **Notez-le** : il n'y a pas de « mot de passe oublié » (voir le dépannage).
4. **Autorisation du pare-feu (indispensable, une seule fois)** : fermez le QCM (voir §5), puis double-cliquez sur **`Autoriser le pare-feu.bat`** et acceptez la fenêtre Windows « Voulez-vous autoriser… ». Si votre réseau est classé « Public », le script propose de le passer en « Privé » : répondez **O**.
   *Sans cette étape, les téléphones ne peuvent pas atteindre le PC.*

Après cela, **internet n'est plus nécessaire**.

---

## 4. Le déroulé d'une session

### La veille ou avant l'arrivée des participants
1. Branchez le PC serveur, connectez-le au **réseau de la salle** (Wi-Fi ou câble).
2. Double-cliquez sur **`Lancer le QCM.bat`**. En une vingtaine de secondes, la fenêtre affiche « **LE QCM EST PRÊT** », l'adresse et un QR code, et la **page Salle** s'ouvre dans le navigateur.
3. **Ne fermez pas la fenêtre noire** pendant la session. Réduisez-la si elle vous gêne.
4. **Testez avec un téléphone** : connectez-le au Wi-Fi de la salle et ouvrez `http://<adresse>/ping` (l'adresse est affichée dans la fenêtre). Il doit afficher **QCM OK**. Sinon, voir le dépannage.
5. Faites un **test avec plusieurs vrais téléphones** (5 à 10), idéalement la veille, avec le matériel de la salle.

### Préparer les évaluations
1. Sur le PC serveur, ouvrez **`http://localhost:8080/admin`** (le port exact est affiché dans la fenêtre) et connectez-vous.
2. Onglet **Convocations** :
   - **Une convocation** : nom, prénom, type (normale 30 questions / 35 min, approfondie 40 questions / 45 min). Un **code** du type `K7M2Q-9XDRT` apparaît.
   - **Plusieurs d'un coup** : collez une liste « NOM;Prénom » (une ligne par candidat).
   - Communiquez à chaque candidat **son code** (le bouton *Copier* aide). Un code ne sert **qu'une fois**.
3. **QR code personnel** : sur chaque ligne, le bouton **QR** affiche le QR du candidat ; **« Imprimer les cartes QR »** produit une planche A4 (nom, type, QR, code en secours) pour toutes les convocations en attente (selon les filtres). Le candidat scanne, voit « Bonjour… », appuie sur **Commencer** : plus de code à taper. Le QR contient l'adresse actuelle du PC : si elle change, réimprimez les cartes (le code manuel reste valable).
4. Pour **repasser** un test à quelqu'un : bouton **« Nouvelle convocation »** (sur sa ligne dans *Résultats*). Pour **annuler** un code : bouton *Annuler*.

### Pendant la session
- **Projetez la page Salle** (`http://localhost:8080/salle`) : adresse en grand, QR code, nom du Wi-Fi. Les participants scannent le QR ou tapent l'adresse.
- Les candidats saisissent leur **code** et répondent. Ceux qui veulent s'**entraîner** cliquent sur « Commencer l'entraînement » (aucune saisie).
- Suivez les **Résultats** en direct dans l'espace formateur (rafraîchir la page). Les tentatives « En cours » sont visibles.
- Vous pouvez imprimer la **fiche A4** de la page Salle (bouton « Imprimer la fiche A4 ») et l'afficher à l'entrée.

### Après la session

**Attestation de réussite** : sur chaque évaluation réussie (pas les entraînements), *Résultats › Attestation* télécharge une page A4 à imprimer et signer, sans la note. Le nom et la fonction du signataire se saisissent dans *Réglages*.
1. Onglet **Résultats** : consultez ou exportez (**Exporter Excel**) ; PDF individuel par candidat.
2. Onglet **Sauvegardes** : vérifiez qu'une sauvegarde récente existe, et téléchargez-la pour la ranger ailleurs.
3. Arrêtez le QCM : double-clic sur **`Arreter le QCM.bat`** (ou `Ctrl+C` dans la fenêtre noire). Une **sauvegarde finale** est faite automatiquement.

---

## 5. Démarrer et arrêter — les 4 fichiers à double-cliquer

| Fichier | À quoi il sert |
|---|---|
| **Lancer le QCM.bat** | Démarre tout (serveur, sauvegardes automatiques, affichage de l'adresse). Empêche aussi la mise en veille du PC tant que la fenêtre est ouverte. |
| **Arreter le QCM.bat** | Arrête proprement (avec sauvegarde finale). À utiliser aussi si une fenêtre a été fermée de force. |
| **Autoriser le pare-feu.bat** | À faire **une seule fois** (voir §3). |
| **Diagnostic reseau.bat** | À lancer quand « les téléphones ne se connectent pas » : il cherche la cause et l'explique. |

Pendant que le QCM tourne, le lanceur **surveille** : si le serveur s'arrête, il le **relance tout seul** ; si l'adresse du PC change, il **affiche une alerte rouge** avec la nouvelle adresse et un nouveau QR code.

---

## 6. Et si le Wi-Fi coupe pendant un test ?

Ce cas est prévu : **aucune réponse n'est perdue**.

- Chaque réponse est **gardée sur le téléphone** et envoyée au serveur dès que possible. Un bandeau orange « Hors connexion — vos réponses sont gardées sur cet appareil » s'affiche ; le candidat peut **continuer à répondre**.
- Au retour du réseau (ou quand le téléphone sort de veille), tout est **renvoyé automatiquement**. L'indicateur repasse à « ✓ Réponses enregistrées ».
- Si le candidat **recharge la page** ou ferme l'onglet : ses réponses non envoyées sont retrouvées et renvoyées.
- Il peut **reprendre sur un autre appareil** : il saisit de nouveau son code (le test en cours est repris).
- Le **chronomètre est celui du serveur** : changer l'heure du téléphone ne sert à rien.
- **Fin du temps pendant une coupure** : les réponses données *avant* la fin mais envoyées *après* sont acceptées pendant **2 minutes** (réglable dans *Réglages*). Elles sont signalées au formateur dans le détail de la tentative. Aucune réponse donnée après la fin n'est acceptée.

---

## 7. Partager la connexion d'un téléphone (en dépannage)

Si la salle n'a pas de Wi-Fi, un téléphone peut créer un réseau (« point d'accès », « partage de connexion ») :

1. Activez le partage de connexion Wi-Fi sur le téléphone, notez le nom et le mot de passe.
2. Connectez **le PC serveur** à ce réseau, puis lancez le QCM : il détecte l'adresse tout seul (elle est différente de celle d'une box).
3. Connectez les participants au même réseau.

⚠ **Limite importante** : un téléphone n'accepte en général que **8 à 10 appareils**. C'est **insuffisant pour 100 participants**. Pour 100 personnes, il faut un vrai routeur ou une borne Wi-Fi (chapitre suivant). Les iPhone et certains Android refusent aussi parfois que les appareils se « voient » entre eux : si l'adresse ne répond pas, c'est probablement cela.

---

## 8. Le Wi-Fi : le vrai point sensible pour 100 personnes

Les mesures faites avec 100 participants simulés montrent que **le serveur tient** (aucune erreur, réponses en moins de 0,12 s). Ces mesures **ne testent pas le Wi-Fi**. Pour 100 appareils, le risque est le matériel :

- Beaucoup de **box d'opérateur** gèrent mal plus de 30 à 50 appareils en même temps. Préférez un **routeur ou une borne Wi-Fi professionnelle** (ou deux bornes).
- Utilisez le **Wi-Fi 5 GHz** si possible.
- **Désactivez l'« isolation des clients »** (aussi appelée *AP isolation*, *isolation Wi-Fi*, *réseau invité*) : elle empêche les téléphones de joindre le PC.
- N'utilisez **pas** le « réseau invité » de la box : il est presque toujours isolé.
- Vérifiez que le **serveur DHCP** peut distribuer au moins 150 adresses.
- Idéal : **brancher le PC serveur en câble** sur le routeur, pour décharger le Wi-Fi.
- Faites un **essai avec beaucoup de téléphones** avant le jour J.

**Sécurité du réseau de la session.** Le QCM fonctionne en `http://` (non chiffré) sur le réseau local : un participant qui connaît le mot de passe du Wi-Fi et dispose d'outils d'interception pourrait, en théorie, lire le trafic d'un voisin (son jeton de test) et modifier ses réponses. C'est peu probable mais, pour une évaluation à enjeu :

- Utilisez un **Wi-Fi dédié à la session**, avec un mot de passe qui ne sert qu'à elle (pas le Wi-Fi de l'entreprise ou de la maison) ; changez-le entre deux promotions.
- Si votre routeur le permet, **branchez le PC serveur en câble** et activez l'isolation **entre appareils Wi-Fi** uniquement : les téléphones joignent toujours le PC (en câble) mais plus les autres téléphones. Testez avec `http://<adresse>/ping` avant la session ; si la page ne charge plus, désactivez l'isolation.
- Laissez activé le réglage **« Espace formateur accessible uniquement depuis le PC serveur »** (Réglages) : le mot de passe formateur ne circule alors jamais sur le Wi-Fi.
- Les **données** (base, sauvegardes) contiennent les noms et les résultats en clair : gardez le dossier du QCM sur le disque du PC plutôt que sur une clé USB, et activez si possible le chiffrement **BitLocker** de Windows.

---

## 9. Sauvegardes — rien ne se perd

- Une sauvegarde est faite **automatiquement toutes les 10 minutes** (si quelque chose a changé), **au démarrage** et **à l'arrêt**. Elle est **cohérente** même pendant que les participants répondent.
- Elles sont dans `storage\app\backups`. On garde les 24 plus récentes, une par heure sur 48 h, une par jour sur 30 jours.
- **Copie sur une clé USB** (recommandé) : *Espace formateur › Sauvegardes › « Copie sur un second dossier »* : indiquez par exemple `E:\Sauvegardes-QCM`. Chaque sauvegarde y est aussi copiée.
- **Restaurer** : *Sauvegardes › Restaurer…* sur la ligne voulue, tapez **RESTAURER** pour confirmer. L'état actuel est d'abord sauvegardé ; les participants sont mis en pause quelques secondes, puis reprennent. Tout est remplacé par le contenu de la sauvegarde (questions, convocations, résultats, comptes formateurs).
- **Télécharger / importer** : pour déplacer les données d'un PC à l'autre.

---

**Mot de passe sur les sauvegardes (recommandé)** : *Sauvegardes › « Protéger les sauvegardes par un mot de passe »*. La base est alors chiffrée dans chaque **nouvelle** archive, copie sur clé USB comprise ; les anciennes restent en clair (supprimez-les si besoin). Sur ce PC rien à retaper ; sur un autre PC, le mot de passe est demandé à l'import et à la restauration. **Notez-le : s'il est perdu, personne ne peut ouvrir les archives ailleurs.**

**Effacer les anciennes données** : en bas de la page *Sauvegardes*, choisissez une période (6 à 36 mois), regardez ce qui serait effacé, puis tapez **PURGER**. Une sauvegarde est faite juste avant ; elle contient encore ces données.

## 10. Changer de PC serveur

**Méthode simple** : sur l'ancien PC, *Sauvegardes* → télécharger la dernière sauvegarde. Sur le nouveau PC : installer WAMP, copier le dossier `qcm-laravel`, lancer le QCM (créer un compte formateur), puis *Sauvegardes › Importer* le fichier et **Restaurer**.
**Méthode rapide** : copier tout le dossier `qcm-laravel` (il contient la base de données) sur le nouveau PC et lancer.

Si WAMP n'est pas dans `C:\wamp64`, lancez : `Lancer le QCM.bat -WampDir D:\wamp64`.

---

## 11. Dépannage

| Problème | Cause probable | Que faire |
|---|---|---|
| **Le téléphone n'ouvre pas la page** | Pare-feu, réseau « Public », isolation des clients, mauvaise adresse | 1) `Diagnostic reseau.bat`. 2) Avez-vous fait `Autoriser le pare-feu.bat` ? 3) Téléphone sur le **bon Wi-Fi** ? 4) Essayez `http://<adresse>/ping`. 5) Désactivez l'« isolation des clients » du routeur. |
| « **Le QCM n'a pas pu démarrer** » | Un prérequis manque | Lisez les lignes **[KO]** : elles disent quoi faire (extension PHP, `composer install`, `npm run build`, espace disque…). |
| **WAMP introuvable** | WAMP installé ailleurs | `Lancer le QCM.bat -WampDir D:\wamp64` |
| **« Port 80 utilisé »** | Normal : WAMP l'occupe | Rien à faire : le QCM prend automatiquement 8080 (l'adresse affichée contient le bon port). |
| **Alerte rouge « l'adresse a changé »** | Le routeur a donné une autre adresse au PC (Wi-Fi reconnecté…) | Projetez de nouveau la page Salle (nouvelle adresse + QR). Les personnes déjà connectées peuvent devoir rescanner. |
| **Plusieurs adresses détectées** | Wi-Fi + câble, VPN, cartes virtuelles | Choisissez la bonne dans *Réglages › Réseau (page Salle)*. |
| **« Page expirée »** | Page restée ouverte très longtemps | Message normal : la page se recharge ; les réponses déjà envoyées ne sont pas perdues. |
| **« Espace réservé au PC serveur »** sur un téléphone ou un autre PC | Protection voulue : l'espace formateur n'est ouvert qu'au PC serveur | Ouvrez-le sur le PC serveur. Pour l'ouvrir ailleurs : *Réglages › Sécurité*, décocher la restriction (**depuis le PC serveur**). |
| **Oubli du mot de passe formateur** | — | Ouvrez un terminal dans le dossier et lancez : `C:\wamp64\bin\php\php8.4.15\php.exe artisan qcm:make-admin votre@email.org` (il demande un nouveau mot de passe). |
| **Le PC s'est mis en veille / a redémarré** | Coupure | Relancez **Lancer le QCM** : les données sont conservées. Les participants reprennent avec leur code (évaluations) ou leur lien. |
| **Fenêtre noire fermée par erreur** | — | Double-cliquez sur `Arreter le QCM.bat` (nettoie), puis relancez. |
| **Beaucoup d'erreurs ou lenteurs** | Wi-Fi saturé | Voir chapitre 8. `Diagnostic reseau.bat` vérifie le côté PC. |

Les journaux techniques sont dans `storage\logs` (`laravel.log`, `apache-error.log`, `php-error.log`, `lanceur`).

---

## 12. Pour les techniciens

- **Test de charge** (jamais pendant une vraie session) :
  `C:\wamp64\bin\php\php8.4.15\php.exe -c storage\runtime\php.ini artisan qcm:loadtest --url=http://192.168.1.8:8080 --users=100 --scenario=all`
  Il crée des candidats « LOADTEST » qu'il supprime ensuite. Le rapport est dans `storage\app\loadtest`. Options : `--offline-pct=20` simule des coupures Wi-Fi.
- **PHP 8.4 obligatoire** pour le serveur de salle : sous PHP 8.3, Laravel ignore le mode de transaction SQLite `IMMEDIATE` et les écritures simultanées peuvent échouer (« database is locked »).
- **Restauration en ligne de commande** : `php artisan qcm:restore` (liste) puis `php artisan qcm:restore <fichier.zip> --yes`.
- **Tests automatiques** : `php artisan test` (PHP) et `npm test` (logique de resynchronisation). Arrêtez le QCM avant (les caches de session doivent être retirés).

---

## 13. Aide-mémoire

**La veille** : lancer le QCM ✔ · tester `/ping` depuis un téléphone ✔ · essai avec plusieurs téléphones ✔ · clé USB de sauvegarde configurée ✔ · convocations créées ✔

**Le jour J** : brancher le PC (secteur + câble si possible) → `Lancer le QCM` → projeter la page Salle → distribuer les codes → surveiller.

**À la fin** : exporter l'Excel → télécharger une sauvegarde → `Arreter le QCM`.

---

## 14. Performances : réglages du PC serveur

- **Antivirus (Windows Defender)** : l'analyse en temps réel de chaque fichier lu par PHP ou écrit par la base peut ralentir nettement le serveur. Ajoutez une **exclusion** : *Sécurité Windows › Protection contre les virus et menaces › Gérer les paramètres › Exclusions › Ajouter* : le dossier `qcm-laravel` et `C:\wamp64in`. (Droits administrateur ; à faire une fois.) `Diagnostic reseau.bat` signale si ce n'est pas fait.
- **Branché sur secteur**, plan d'alimentation « Équilibré » ou « Performances élevées » (pas « Économie d'énergie »).
- **Requêtes lentes** : toute requête de plus de 300 ms est notée « Requête lente » dans `storage\logs\laravel.log` (seuil réglable avec `QCM_SLOW_MS` dans `.env`, 0 pour désactiver).
- **Copie de travail pour la salle** (sans outils de développement) : `composer install --no-dev --optimize-autoloader --classmap-authoritative` accélère le chargement des fichiers PHP.
- **Marge mesurée** : 200 participants simultanés sans erreur (voir `docs/RAPPORT-CHARGE.md`). Le Wi-Fi reste le vrai facteur limitant.

---

## 15. Comment le score est calculé

- **Choix unique et vrai/faux** : 1 point si la réponse est juste, 0 sinon.
- **Choix multiples** : chaque bonne réponse cochée rapporte une part du point (1 ÷ nombre de bonnes réponses) ; **chaque mauvaise réponse cochée en retire une part** ; une question ne peut pas donner moins de 0. Cocher toutes les propositions ne rapporte donc jamais le point complet.
  - Exemple, 3 bonnes réponses : les 3 cochées = **1** ; 2 bonnes = **0,67** ; 2 bonnes + 1 mauvaise = **0,33** ; 1 bonne + 1 mauvaise = **0** ; rien coché = **0**.
- Le score est la somme des points (ex. « 27,5 / 30 »), le pourcentage en est déduit et comparé au seuil d'admission du type de test.
- Dans le détail d'une tentative, une question à moitié juste porte le badge **« Partiel · 0,5 pt »** ; l'export Excel a une colonne « Points ».
- **Recalculer d'anciennes tentatives** (après un changement de règle, ou après avoir restauré une ancienne sauvegarde) : arrêter le QCM, puis `php artisan qcm:rescore` (simulation : affiche avant/après sans rien écrire), puis `php artisan qcm:rescore --apply`.


---

## 16. Modifier la banque de questions

Onglet **Banque de questions** : modifier une question, ajouter une question, **exporter** toute la banque en Excel, ou **importer** un fichier Excel corrigé (avec un aperçu que vous pouvez corriger avant d'enregistrer ; une sauvegarde est faite automatiquement). Détails et règles : `docs/BANQUE-DE-QUESTIONS.md`.

---

## 17. Sorties de la page pendant un test

Quand un candidat change d'onglet ou d'application, verrouille son écran ou recharge la page pendant un test, l'heure et la durée de l'absence sont enregistrées (le candidat en est informé à l'accueil et au début du test). Le formateur les voit dans le **détail du résultat** (bloc « Sorties de la page pendant le test »), avec un badge **⚠ N** dans la liste des résultats, une colonne « Sorties » triable et deux colonnes dans l'export Excel.

- **Réglages › Sorties de la page pendant un test** : activer/désactiver l'enregistrement et fixer à partir de combien de secondes une absence est « significative » (5 par défaut). Les absences plus courtes sont listées mais ne sont pas comptées.
- C'est un **indice, pas une preuve** : un écran qui se verrouille, un appel ou une notification comptent aussi comme des sorties, et un candidat peut utiliser un second appareil.
- Après une mise à jour de l'application, redémarrez le QCM (la migration de base de données est automatique).

---

## 18. Ce que le candidat voit après le test

Après avoir validé, le candidat voit directement sur la page de résultat : sa note, ses **résultats par thème**, puis le **détail question par question** (sa réponse, la bonne réponse, l'explication, avec un filtre « Seulement mes erreurs »). Le PDF reste disponible.

**Réglages › (chaque type de test) › « Après le test, le candidat voit »** : *score seulement*, *score et résultats par thème*, ou *correction complète* (par défaut). Ce réglage vaut pour la page ET pour le PDF du candidat ; le PDF et l'export du formateur restent toujours complets. Avec la correction complète, les bonnes réponses peuvent circuler entre candidats de sessions différentes : pour une évaluation à enjeu, choisissez « score seulement » ou « par thème ».

---

## 19. Comptes formateurs (onglet « Comptes »)

- **Ajouter / supprimer un formateur**, **changer son mot de passe** (le mot de passe actuel est demandé) ou **réinitialiser celui d'un collègue** : tout se fait dans l'onglet *Comptes*, sans ligne de commande. Mot de passe : 12 caractères minimum. L'identifiant (adresse e-mail) ne tient pas compte des majuscules.
- Après un changement ou une réinitialisation, **les autres sessions ouvertes avec ce compte sont fermées**.
- On ne peut ni supprimer son propre compte, ni le dernier compte.
- **Mot de passe oublié** (personne ne peut se connecter) : sur le PC serveur, `php artisan qcm:make-admin votre@email` (voir le dépannage). L'espace formateur n'étant ouvert qu'au PC serveur et l'application étant hors ligne, il n'y a pas de lien « mot de passe oublié » par e-mail.
- Les actions sensibles sont notées dans un **journal d'audit** (qui, quoi, quand, depuis quelle adresse) ; aucun mot de passe n'y figure.

---

## 20. Incidents pendant une session

**Résultats › panneau « Session en cours »** (et détail d'un résultat) :
- **Ajouter du temps** à un test en cours (+1, +5, +10, +15 min ou durée libre, 120 min au plus par action) ou **à tous les tests en cours** (incident collectif : Wi-Fi, panne de courant…). Le navigateur du candidat adopte la nouvelle échéance en moins de 20 secondes.
- **Rouvrir un test validé** (clic « Valider » par erreur, incident technique) pendant N minutes après sa validation (30 par défaut, réglable dans *Réglages › Réouverture d'un test validé*, 0 = désactivé). Le test redevient « en cours » avec le temps restant que vous choisissez ; les réponses et le journal des sorties sont conservés ; la note est effacée puis recalculée à la prochaine validation. La page de résultat du candidat revient au quiz toute seule.
- **Terminer tous les tests en cours** : valide et note tous les tests avec les réponses déjà données (mention « Terminée par le formateur »).
- **Verrouiller les nouveaux départs** : plus aucun nouveau test (évaluation, entraînement, lien personnel) ne démarre tant que c'est verrouillé ; les tests en cours et les reprises ne sont pas affectés. Pratique pour donner un signal de départ commun.

Toutes ces actions sont notées dans l'onglet **Journal** (qui, quoi, quand, depuis quelle adresse). Elles ne sont possibles que depuis le PC serveur, connecté comme formateur.

---

## 21. Tableau de bord en direct (onglet « En direct »)

Pendant une session, l'onglet **En direct** (actualisé toutes les 5 secondes) montre : le nombre de tests en cours, d'appareils **en ligne / instables / déconnectés**, la progression moyenne, puis une ligne par test en cours : candidat, **temps restant** (orange sous 10 min, rouge sous 1 min), **progression** (questions répondues / total), questions « à revoir », **sorties de la page** (et « hors de la page » si le candidat n'est pas sur le quiz à cet instant), état de connexion (« en ligne · il y a 5 s »), et les actions **+5 min** et **Détail**. En bas : les 10 derniers tests terminés. Les commandes de session (temps pour tous, terminer tous les tests, verrouiller les départs) sont reprises en haut de la page.

- **État de connexion** : un appareil est « en ligne » s'il a donné signe de vie depuis moins de 35 s, « instable » entre 35 et 90 s, « déconnecté » au-delà. Un candidat dont l'écran est verrouillé ou qui est sur une autre application n'envoie plus de signal : il apparaît instable puis déconnecté (cela ne veut pas dire que ses réponses sont perdues : elles sont gardées sur son appareil et renvoyées à son retour).
- Le tableau de bord ne charge pas le serveur : le signal de vie est gardé dans un petit cache, sans écriture dans la base de données.

---

## 22. Adresse mémorisable : « qcm.local »

En plus de l'adresse numérique et du QR code, le QCM annonce un **nom court** sur le réseau (protocole mDNS, aussi appelé Bonjour). Les participants peuvent alors taper **qcm.local:8080** (ou le nom du PC, par exemple *MON-PC.local:8080*) dans leur navigateur. La page **Salle** et la fiche A4 affichent ces noms sous l'adresse numérique.

- **Qui peut s'en servir** : iPhone, iPad, Mac, Windows 10/11, Linux : oui. **Android : inégal** selon la version et le navigateur (certains téléphones ne résolvent pas les noms en .local). Le **QR code et l'adresse numérique restent la référence** ; le nom court est un confort pour la saisie à la main.
- **Mise en place (une seule fois)** : relancer **« Autoriser le pare-feu.bat »** (il ajoute l'autorisation du port UDP 5353), puis relancer le QCM. Le démarrage affiche « Nom mémorisable actif ».
- **Réglages › Adresse mémorisable** : activer/désactiver et choisir le nom court (lettres minuscules, chiffres, tirets). Le changement est pris en compte en moins de 10 secondes.
- **Sans « :8080 »** : le QCM prend le port 80 s'il est libre. WAMP l'occupe en général : arrêtez le service WAMP pendant les sessions, ou demandez à un technicien une redirection de port (`netsh interface portproxy add v4tov4 listenport=80 connectport=8080 listenaddress=0.0.0.0`, en administrateur, une fois).
- **Dépannage** : *Diagnostic reseau.bat* (étape 5b) vérifie la règle de pare-feu, le répondeur et que ce PC résout bien le nom. Si un autre appareil du réseau porte déjà le même nom, choisissez un autre nom court. Journal : `storage\logs\mdns.log`.


## 23. Corriger le nom ou le prénom d'un candidat

Dans **Convocations**, **Résultats** et sur la page **Détail** d'un résultat, le bouton **✎ Nom** ouvre une petite fenêtre : corrigez le nom et/ou le prénom, puis **Enregistrer**. La correction s'applique partout (convocations, résultats, PDF et exports générés ensuite, cartes QR) car toutes les données pointent vers la même fiche. Le code personnel et le score ne changent pas.

- Le nom est mis en majuscules sans accents, le prénom en « Prénom Composé ».
- Si un **autre** candidat porte déjà ce nom, la modification est refusée (aucune fusion automatique).
- Les PDF et exports déjà téléchargés ne sont pas modifiés.
- Chaque correction est notée dans le **Journal** (« Candidat renommé », avec l'ancien nom).


## 24. Version portable (sans WAMP ni PHP à installer)

La version portable est un dossier qui contient **tout** : le serveur web (Apache), PHP 8.4 et l'application. On la copie sur n'importe quel PC Windows 10/11 64 bits et on double-clique : rien à installer.

```
QCM-portable\
├── Lancer le QCM.bat          ← chaque session
├── Arreter le QCM.bat         ← fin de session (sauvegarde automatique)
├── Autoriser le pare-feu.bat  ← une fois par PC (et après un déplacement du dossier)
├── Diagnostic reseau.bat
├── LISEZMOI.txt
├── runtime\      Apache + PHP fournis (ne pas modifier)
├── application\  le code du QCM (remplacé à chaque mise à jour)
└── donnees\      VOS données : base, configuration (.env), sauvegardes, logo, journaux
```

**Première fois sur un PC**
1. Copiez le dossier (ou décompressez `QCM-portable.zip`) sur le **disque** du PC : Documents, Bureau… Une clé USB fonctionne mais elle est lente : à éviter pendant une vraie session (le lanceur et le diagnostic préviennent).
2. Double-cliquez sur **« Autoriser le pare-feu.bat »** et acceptez la fenêtre Windows.
3. Double-cliquez sur **« Lancer le QCM.bat »**. Au tout premier lancement, il crée la base, importe les questions et demande l'e-mail et le mot de passe du compte formateur.

**Ce qu'il faut savoir**
- **Déplacer ou copier le dossier** : tout continue de fonctionner (les chemins sont recalculés à chaque lancement), **sauf le pare-feu** : la règle Windows vise l'emplacement exact du serveur. Relancez « Autoriser le pare-feu.bat » une fois ; le lanceur et le diagnostic signalent ce cas (« la règle vise un autre emplacement »).
- **Vos données sont toutes dans `donnees`**. Pour changer de PC, copiez tout le dossier. Pour sauvegarder à la main, copiez `donnees` QCM arrêté (ou utilisez l'onglet Sauvegardes).
- **Mettre à jour** : arrêtez le QCM, remplacez `application` et `runtime` par ceux de la nouvelle version, **gardez `donnees`**. La base est mise à jour au lancement suivant.
- **Journaux** : `donnees\storage\logs\` (au lieu de `storage\logs\` dans l'installation WAMP).
- **WAMP et version portable sur le même PC** : possible, ils ne se gênent pas (règles de pare-feu distinctes). Ne lancez pas les deux en même temps sur le même port.
- **« PHP ne démarre pas (Visual C++) »** : les bibliothèques Visual C++ sont incluses dans le dossier ; si le message apparaît quand même, installez « Microsoft Visual C++ Redistributable 2015-2022 (x64) » depuis le site de Microsoft.

**Fabriquer la version portable (technicien, depuis le dépôt, sur un PC où WAMP + PHP 8.4 sont installés)**

```powershell
powershell -ExecutionPolicy Bypass -File deploy\windows\construire-portable.ps1 -Zip
```

- Crée `QCM-portable\` à côté du dépôt (et `QCM-portable.zip` avec `-Zip`, environ 80 Mo). `-Destination <dossier>` pour choisir ailleurs, `-Force` pour remplacer une version portable existante.
- Copie Apache et PHP depuis WAMP (sans documentation ni outils de débogage), les bibliothèques Visual C++, les fichiers suivis par git, puis installe les dépendances de production (`composer install --no-dev`).
- Par défaut **sans données** (base vierge). `-AvecDonnees` copie aussi la base, `.env`, les sauvegardes et le logo actuels (QCM arrêté) : pratique pour emporter une installation existante sur un autre PC.
- Prérequis : `vendor` et `public\build` présents (`composer install`, `npm run build`).

---

## 25. Sondages et sessions en direct

L'onglet **Sondages** sert à interroger la salle (avis, quiz d'ouverture, nuage de mots, questions du public). Il est indépendant du QCM : rien ne change pour les convocations ni les évaluations.

### Créer un sondage
1. **Sondages → Nouveau sondage**. Donnez un titre et choisissez le **type** :
   - *Questionnaire rapide* : chacun répond quand il veut, à son rythme.
   - *Session en direct* : vous ouvrez les questions une par une et vous pilotez.
2. Choisissez l'**identité** des participants (anonyme, prénom facultatif, prénom et nom obligatoires) et, pour un questionnaire, quand les **résultats** leur sont montrés.
3. Ajoutez les questions (choix unique ou multiple, échelle de 1 à 5, réponse libre, nuage de mots). En session en direct, vous pouvez autoriser les **questions du public** (Q&R), avec ou sans validation préalable.
4. Enregistrez : le sondage reçoit un **code à 6 caractères** et un lien. Il reste en brouillon tant que vous ne l'ouvrez pas.

### Lancer
- **Questionnaire** : *Ouvrir* depuis la liste. Les participants rejoignent depuis la page d'accueil (« Rejoindre un sondage ») avec le code, ou par le lien / QR code. *Fermer* quand vous avez fini.
- **Session en direct** : ouvrez **Piloter**, puis *Démarrer la session*. Ouvrez une question (« Ouvrir »), *Afficher les résultats*, puis *Question suivante*. **Ouvrir la projection** affiche, en plein écran sur le vidéoprojecteur, la question, le nombre de réponses, les résultats et le QR code pour rejoindre.
- **Q&R** : les questions arrivent dans le volet « Questions du public » du pilotage : publier, masquer, marquer répondue, **mettre à l'écran** (une seule à la fois). *Fermer les questions* empêche d'en poser de nouvelles.

### Après la session
- **Résultats** : totaux par question, nuage de mots, réponses libres (visibles de vous seul, masquables une par une).
- **Export Excel** (synthèse, détail, réponses, Q&R) et **PDF**.
- **Archiver** retire un sondage de la liste sans rien perdre ; **Supprimer** (mot de confirmation) crée d'abord une sauvegarde automatique.
- Les **mots interdits** (page Sondages) masquent automatiquement une réponse libre ou une question du public pour modération.

### Bon à savoir
- **Sans internet** : tout fonctionne sur le Wi-Fi de la salle, comme le QCM. Le participant n'a aucun compte à créer.
- **Coupure Wi-Fi** : les réponses sont gardées sur le téléphone et repartent au retour du réseau ; une panne passagère du serveur (occupé) fait réessayer automatiquement, sans perdre la réponse.
- **Affluence** : le serveur espace lui-même les relevés des téléphones quand la salle est grande (de 3 s à 10 s) ; rien à régler. Au-delà de **120 arrivées par minute depuis une même adresse**, les nouvelles arrivées sont temporairement refusées (cas d'un partage de connexion unique) : patientez quelques secondes.
- **Après une mise à jour** : redémarrer le serveur (*Arrêter le QCM*, puis *Lancer le QCM*) applique automatiquement la nouvelle structure de base.
- Les sondages sont inclus dans les **sauvegardes** et la **restauration**.
