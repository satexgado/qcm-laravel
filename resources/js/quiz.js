// Composant Alpine du QCM. Le serveur reste l'autorité (échéance, notation) : ici, interface + autosauvegarde.
const pad2 = (n) => String(n).padStart(2, '0');

export default (cfg) => ({
    questions: cfg.questions,
    answers: cfg.answers ?? {},   // { questionId: [optionId, …] }
    flags: cfg.flags ?? {},       // { questionId: true }
    cur: Math.min(cfg.cur ?? 0, cfg.questions.length - 1),
    urls: cfg.urls,
    offset: cfg.serverNow - Date.now(),
    deadline: cfg.deadline,
    now: Date.now(),
    isMobile: window.innerWidth < 900,
    drawer: false,
    confirm: false,
    submitting: false,
    toast: '',
    chain: Promise.resolve(),

    init() {
        this._tick = setInterval(() => this.tick(), 1000);
        window.addEventListener('resize', () => {
            const m = window.innerWidth < 900;
            if (m !== this.isMobile) { this.isMobile = m; this.drawer = false; }
        });
        window.addEventListener('keydown', (e) => this.onKey(e));
        this.tick();
    },

    // ---- chrono (heure serveur) ----
    tick() {
        this.now = Date.now();
        if (this.remaining <= 0 && !this.submitting) this.finish('auto');
    },
    get remaining() { return this.deadline - (this.now + this.offset); },
    get clock() {
        const t = Math.max(0, Math.ceil(this.remaining / 1000));
        return pad2(Math.floor(t / 60)) + ':' + pad2(t % 60);
    },
    get tone() { return this.remaining <= 60000 ? 'danger' : this.remaining <= 600000 ? 'warn' : 'ok'; },
    get timerHint() { return this.tone === 'danger' ? "Moins d'1 min" : this.tone === 'warn' ? 'Moins de 10 min' : 'Temps restant'; },

    // ---- navigation / état ----
    get q() { return this.questions[this.cur]; },
    get total() { return this.questions.length; },
    get isMulti() { return this.q.type === 'm'; },
    get answered() { return this.questions.filter((x) => (this.answers[x.id] || []).length).length; },
    get unanswered() { return this.total - this.answered; },
    has(q) { return (this.answers[q.id] || []).length > 0; },
    isSel(optId) { return (this.answers[this.q.id] || []).includes(optId); },
    letter(i) { return String.fromCharCode(65 + i); },
    short(q) { return q.text.length > 80 ? q.text.slice(0, 77).trimEnd() + '…' : q.text; },
    answerText(q) {
        const ids = this.answers[q.id] || [];
        if (!ids.length) return 'Sans réponse';
        return q.options.filter((o) => ids.includes(o.id)).map((o) => o.label).join(' ; ');
    },
    recapState(q, i) { return this.flags[q.id] ? 'flag' : this.has(q) ? 'done' : 'todo'; },

    go(i) {
        if (i < 0 || i >= this.total) return;
        this.cur = i;
        this.drawer = false;
        this.send('PUT', this.urls.position, { index: i });
        window.scrollTo(0, 0);
    },
    onKey(e) {
        if (e.key === 'Escape') { this.confirm = false; this.drawer = false; return; }
        if (this.confirm || this.drawer || /INPUT|TEXTAREA|SELECT/.test(e.target.tagName || '')) return;
        if (e.key === 'ArrowRight') this.go(this.cur + 1);
        if (e.key === 'ArrowLeft') this.go(this.cur - 1);
    },

    select(optId) {
        const q = this.q;
        let cur = this.answers[q.id] || [];
        cur = q.type === 'm' ? (cur.includes(optId) ? cur.filter((x) => x !== optId) : [...cur, optId]) : [optId];
        const next = { ...this.answers };
        if (cur.length) next[q.id] = cur; else delete next[q.id];
        this.answers = next;
        this.send('PUT', this.urls.answers, { question_id: q.id, option_ids: cur });
    },
    toggleFlag() {
        const q = this.q, f = { ...this.flags };
        if (f[q.id]) delete f[q.id]; else f[q.id] = true;
        this.flags = f;
        this.send('PUT', this.urls.flag, { question_id: q.id, flagged: !!f[q.id] });
    },

    // ---- réseau (requêtes sérialisées pour conserver l'ordre) ----
    send(method, url, body) {
        const run = async () => {
            try {
                const r = await fetch(url, {
                    method,
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': cfg.csrf },
                    body: JSON.stringify(body),
                });
                if (r.status === 409) return this.toResult(); // temps écoulé / déjà terminé : le serveur a clos la tentative
                if (!r.ok) throw new Error(r.status);
            } catch (e) {
                this.flash('Enregistrement impossible : vérifiez votre connexion.');
            }
        };
        this.chain = this.chain.then(run);
        return this.chain;
    },
    async finish(mode) {
        if (this.submitting) return;
        this.submitting = true;
        this.confirm = false;
        await this.chain;
        try {
            const r = await fetch(this.urls.submit, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': cfg.csrf },
                body: JSON.stringify({ mode }),
            });
            if (!r.ok && r.status !== 409) throw new Error(r.status);
            this.toResult();
        } catch (e) {
            this.submitting = false;
            this.flash('Validation impossible : vérifiez votre connexion puis réessayez.');
        }
    },
    toResult() { window.location.href = this.urls.result; },
    flash(msg) {
        this.toast = msg;
        clearTimeout(this._t);
        this._t = setTimeout(() => (this.toast = ''), 3500);
    },
});
