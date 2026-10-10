// Convertit la banque « questions.js » (format de l'application HTML d'origine) en questions.json (lu par QuestionsSeeder).
//
//   node database/seeders/data/convert-questions.mjs <questions.js> [sortie.json]
//
// Sans dépendance. Refuse d'écrire (code de sortie 1) si un contrôle d'intégrité échoue.
// Mise à jour de la banque : convertir, relire le `git diff`, puis `php artisan db:seed --class=QuestionsSeeder`.
import { readFileSync, writeFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const [src, out = join(dirname(fileURLToPath(import.meta.url)), 'questions.json')] = process.argv.slice(2);
if (!src) { console.error('Usage : node convert-questions.mjs <questions.js> [sortie.json]'); process.exit(2); }

const win = {};
runInNewContext(readFileSync(src, 'utf8'), { window: win, Array, String });
const themes = win.QCM_THEMES;
const bank = win.QCM_BANK;
if (!Array.isArray(themes) || !Array.isArray(bank)) { console.error('Le fichier ne définit pas QCM_THEMES / QCM_BANK.'); process.exit(2); }

const errors = [];
const codes = new Set();
const questions = bank.map((q) => {
    const e = (m) => errors.push(`${q.id} : ${m}`);
    if (codes.has(q.id)) e('code en double'); codes.add(q.id);
    if (!['u', 'm', 'v'].includes(q.type)) e(`type inconnu « ${q.type} »`);
    if (!themes.includes(q.theme)) e(`thème inconnu « ${q.theme} »`);
    if (!q.q || !q.e || !q.s) e('énoncé, explication ou source vide');
    if (!Array.isArray(q.o) || q.o.length < 2) e('moins de 2 propositions');
    if (new Set(q.o).size !== q.o.length) e('libellé de proposition en double');
    if (q.o.some((l) => !String(l).trim())) e('proposition vide');
    if (!Array.isArray(q.a) || q.a.some((i) => !Number.isInteger(i) || i < 0 || i >= q.o.length)) e('index de bonne réponse invalide');
    if (new Set(q.a).size !== q.a.length) e('bonne réponse répétée');
    if (q.type === 'u' && q.a.length !== 1) e('choix unique : exactement 1 bonne réponse attendue');
    if (q.type === 'm' && q.a.length < 2) e('choix multiples : au moins 2 bonnes réponses attendues');
    if (q.type === 'v' && (q.o.length !== 2 || q.o[0] !== 'Vrai' || q.o[1] !== 'Faux' || q.a.length !== 1)) e('vrai/faux : propositions « Vrai », « Faux » et 1 bonne réponse attendues');

    return {
        code: q.id, type: q.type, theme: q.theme, text: q.q, explanation: q.e, source: q.s,
        options: q.o.map((label, i) => ({ label, correct: q.a.includes(i) })),
    };
});

if (errors.length) {
    console.error(`${errors.length} problème(s), rien n'est écrit :\n- ${errors.join('\n- ')}`);
    process.exit(1);
}

// Même présentation que le fichier existant (indentation d'1 espace) : le diff git ne montre que les vrais changements.
writeFileSync(out, JSON.stringify({ themes, questions }, null, 1) + '\n');
console.log(`${questions.length} questions, ${themes.length} thèmes → ${out}`);
