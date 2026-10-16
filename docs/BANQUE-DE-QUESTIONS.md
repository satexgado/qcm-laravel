# Banque de questions : modifier, exporter, importer (Excel)

Tout se passe dans l'espace formateur, onglet **Banque de questions** (sur le PC serveur).

## Modifier une question
- **« + Nouvelle question »** ou **« Modifier »** sur une question existante.
- Champs : thème (ou nouveau thème), type (choix unique, choix multiples, vrai/faux), énoncé, propositions (2 à 8, avec les bonnes réponses cochées), explication, source, question active ou non.
- Règles : choix unique = exactement 1 bonne réponse ; choix multiples = au moins 2 bonnes réponses et au moins 1 mauvaise ; propositions toutes différentes ; vrai/faux = « Vrai » et « Faux » avec 1 bonne réponse.
- Une question **déjà posée à des candidats** peut être corrigée (textes) et recevoir une proposition de plus, mais on ne peut plus **changer son type ni retirer une proposition** ; elle ne peut pas être supprimée (désactivez-la). Si elle est dans un **test en cours**, ses bonnes réponses sont verrouillées jusqu'à la fin du test.
- Les notes déjà calculées ne changent jamais ; le détail d'un ancien résultat affiche la bonne réponse actuelle.

## Exporter en Excel
Bouton **« Exporter la banque (Excel) »** (ou « Exporter les N affichées » quand un filtre est actif). Fichier `.xlsx` : une feuille **Questions** (une ligne par question) et une feuille **Mode d'emploi**.

| Colonne | Contenu |
|---|---|
| Code | Q001… (laisser vide pour une nouvelle question) |
| Thème, Type, Question | Type : Choix unique / Choix multiples / Vrai / Faux |
| Option A … Option H | une proposition par colonne, sans trou (vides pour Vrai/Faux) |
| Bonne(s) réponse(s) | lettres : `B` ou `A,C` ; pour Vrai/Faux : `Vrai` ou `Faux` |
| Explication, Source | textes |
| Active | Oui / Non (vide = inchangé, « Oui » pour une nouvelle) |

Toutes les cellules sont du texte : un contenu qui commence par `=` n'est jamais calculé et `1944` reste `1944`.

## Importer depuis Excel (avec aperçu)
1. **« Importer (Excel) »**, choisir le fichier `.xlsx` (5 Mo, 2 000 lignes au plus) puis **Analyser**. **Rien n'est enregistré.**
2. L'**aperçu** classe chaque ligne : **Nouvelle**, **Modifiée** (avec les champs modifiés), **Inchangée**, **Erreur** (numéro de ligne et raisons) ou **Refusée** (règles des questions déjà posées).
3. L'aperçu est **modifiable** : « Modifier cette ligne » ouvre les mêmes champs que le formulaire ; « Mettre à jour l'aperçu » revalide la ligne ; « Revenir au contenu du fichier » annule vos corrections ; « Exclure » laisse la ligne de côté. Une ligne en erreur se corrige donc sur place, sans refaire le fichier.
4. Un thème inconnu est signalé : cochez **« Créer les nouveaux thèmes »** si c'est voulu (garde-fou contre les fautes de frappe).
5. **« Enregistrer N question(s) »** : une **sauvegarde automatique** est faite d'abord, puis les lignes valides sont écrites. Les lignes en erreur, refusées, exclues ou inchangées sont ignorées.
- Un code connu met à jour la question ; un code inconnu crée la question avec ce code ; pas de code = nouveau code attribué. Les questions **absentes du fichier ne sont jamais supprimées**.
- L'aperçu dure 30 minutes et n'est visible que par le formateur qui l'a créé.

## Attention : la base fait foi
Au premier lancement, la banque est importée depuis `database/seeders/data/questions.json`. Ensuite, **la base de données est la référence** : relancer `php artisan db:seed --class=QuestionsSeeder` **écraserait** vos modifications avec le contenu du fichier JSON. Pour transporter ou archiver la banque, utilisez l'export Excel (ou une sauvegarde de la base).

## Après une mise à jour de l'application
Redémarrez le QCM (`Arreter le QCM.bat` puis `Lancer le QCM.bat`) pour que le nouveau code soit chargé.
