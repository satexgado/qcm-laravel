// Éditeur de question (formulaire d'édition ET lignes de l'aperçu d'import Excel).
// Les propositions sont saisies ici et envoyées sous forme de champs cachés options[] / correct[] (voir _question-fields.blade.php).
const MAX = 8;

export default (init) => ({
    type: init.type || 'u',
    opts: (init.options || []).map((o) => ({ label: o.label ?? '', correct: !!o.correct })),
    asked: init.asked || 0,                 // question déjà posée : on peut modifier ou ajouter, pas retirer ni changer le type
    minOpts: init.asked ? (init.options || []).length : 2,
    locked: (init.open || 0) > 0,           // test en cours contenant cette question : bonnes réponses et nombre de propositions figés (le serveur refuse sinon)

    init() {
        if (this.type === 'v') this.toVF();
        while (this.type !== 'v' && this.opts.length < 2) this.opts.push({ label: '', correct: false });
    },
    get isVF() { return this.type === 'v'; },
    get canAdd() { return !this.isVF && !this.locked && this.opts.length < MAX; },
    get canRemove() { return !this.isVF && !this.locked && !this.asked && this.opts.length > 2; },
    get canMove() { return !this.isVF && !this.asked; },
    letter(i) { return String.fromCharCode(65 + i); },

    toVF() {
        const t = this.opts[0]?.correct ?? false;
        const f = this.opts[1]?.correct ?? false;
        this.opts = [{ label: 'Vrai', correct: t && !f }, { label: 'Faux', correct: f && !t }];
    },
    setType(t) {
        if (this.asked) return;
        const goodCount = this.opts.filter((o) => o.correct).length;
        this.type = t;
        if (t === 'v') { this.toVF(); return; }
        if (this.opts.length < 2 || (this.opts[0].label === 'Vrai' && this.opts[1].label === 'Faux' && this.opts.length === 2)) {
            this.opts = [0, 1, 2, 3].map((i) => ({ label: '', correct: i === 0 }));
        }
        if (t === 'u' && goodCount > 1) {
            let seen = false;
            this.opts.forEach((o) => { if (o.correct && seen) o.correct = false; else if (o.correct) seen = true; });
        }
    },
    add() { if (this.canAdd) this.opts.push({ label: '', correct: false }); },
    remove(i) { if (this.canRemove) this.opts.splice(i, 1); },
    move(i, d) {
        const j = i + d;
        if (!this.canMove || j < 0 || j >= this.opts.length) return;
        [this.opts[i], this.opts[j]] = [this.opts[j], this.opts[i]];
    },
    /** Choix unique / vrai-faux : une seule bonne réponse ; choix multiples : case à cocher. */
    pick(i) {
        if (this.locked) return;
        if (this.type === 'm') this.opts[i].correct = !this.opts[i].correct;
        else this.opts.forEach((o, k) => { o.correct = k === i; });
    },
    get goodCount() { return this.opts.filter((o) => o.correct).length; },
});
