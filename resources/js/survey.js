import { newToken, isToken, nextDelay, parseWords, toggleOption, createPending, markDirty, dirtyIds, markSent, mergeAnswers, hasAnswer, isTransientStatus } from './surveyCore';

/** Stockage local tolérant (navigation privée, stockage refusé) : retombe sur la mémoire. */
function store() {
    const mem = {};
    let ls = null;
    try { ls = window.localStorage; ls.setItem('__t', '1'); ls.removeItem('__t'); } catch { ls = null; }
    return {
        get: (k) => { try { return ls ? ls.getItem(k) : (mem[k] ?? null); } catch { return mem[k] ?? null; } },
        set: (k, v) => { try { ls ? ls.setItem(k, v) : (mem[k] = v); } catch { mem[k] = v; } },
    };
}

export default function surveyPage(cfg) {
    const kv = store();
    const rnd = (n) => { const a = new Uint8Array(n); (window.crypto || window.msCrypto).getRandomValues(a); return a; };

    return {
        s: null,                // état reçu du serveur
        version: null,
        token: '',
        answers: {},            // réponses locales par question : { options, number, text, wordsText }
        pending: createPending(),
        errors: {},             // message par question
        missing: [],
        loading: true,
        gone: false,
        offline: false,
        failures: 0,
        hint: 5,
        names: { first: '', last: '' },
        limited: '', nameError: '',
        qaText: '', qaMsg: '', qaBusy: false, voting: {},
        editing: false,
        busyComplete: false,
        _t: null, _flush: null, _joining: false,

        // ------------------------------------------------------------ démarrage
        async init() {
            let t = kv.get('survey:dev:' + cfg.code);
            if (!isToken(t)) { t = newToken(rnd); kv.set('survey:dev:' + cfg.code, t); }
            this.token = t;
            try { this.pending = JSON.parse(kv.get('survey:pending:' + cfg.code) || 'null') || createPending(); } catch { this.pending = createPending(); }
            try { this.answers = JSON.parse(kv.get('survey:answers:' + cfg.code) || '{}') || {}; } catch { this.answers = {}; }

            document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') { this.failures = 0; this.tick(true); } });
            window.addEventListener('online', () => { this.failures = 0; this.tick(true); });
            await this.refresh();
            this.loading = false;
            this.schedule();
        },

        schedule() {
            clearTimeout(this._t);
            this._t = setTimeout(() => this.tick(), nextDelay({ hint: this.hint, failures: this.failures }));
        },

        /** Un relevé ; l'onglet caché ne consomme rien (il reprend dès qu'il redevient visible). */
        async tick(now = false) {
            if (document.visibilityState !== 'visible' && !now) { this.schedule(); return; }
            await this.flush();
            await this.refresh();
            this.schedule();
        },

        headers() { return { Accept: 'application/json', 'X-Device': this.token }; },

        // ------------------------------------------------------------ état
        async refresh() {
            try {
                const url = cfg.state + (this.version && this.s?.mine?.joined ? '?v=' + encodeURIComponent(this.version) : '');
                const r = await fetch(url, { headers: this.headers(), cache: 'no-store' });
                const poll = parseInt(r.headers.get('X-Poll') || '', 10);
                if (poll) this.hint = poll;
                if (r.status === 204) { this.failures = 0; this.offline = false; return; }
                if (r.status === 404) { this.gone = true; return; }
                if (!r.ok) throw new Error(String(r.status));
                this.apply(await r.json());
                this.failures = 0; this.offline = false;
                if (!this.s.mine.joined) await this.autoJoin();
            } catch { this.failures++; this.offline = true; }
        },

        apply(j) {
            this.s = j;
            this.version = j.version;
            this.answers = this.mergeServer(j.mine.answers);
            kv.set('survey:answers:' + cfg.code, JSON.stringify(this.answers));
        },

        mergeServer(serverAnswers) {
            const conv = {};
            for (const [id, a] of Object.entries(serverAnswers || {})) conv[id] = { options: a.options || [], number: a.number ?? null, text: a.text || '', wordsText: (a.words || []).join(' ') };
            return mergeAnswers(this.answers, conv, this.pending);
        },

        async autoJoin() {
            if (this._joining || this.limited || !this.s || this.s.survey.status !== 'ouvert') return;
            if (this.s.survey.anonymity === 'anonyme') await this.join();   // rien à demander : on inscrit l'appareil sans formulaire
        },

        async join() {
            this._joining = true; this.nameError = '';
            try {
                const r = await fetch(cfg.join, { method: 'POST', headers: { ...this.headers(), 'Content-Type': 'application/json' }, body: JSON.stringify({ first_name: this.names.first, last_name: this.names.last }) });
                const j = await r.json().catch(() => ({}));
                if (r.ok) { this.apply(j); this.failures = 0; this.limited = ''; } else if (j.reason === 'limite') { this.limited = j.message; } else { this.nameError = j.message || 'Impossible de rejoindre.'; }
            } catch { this.nameError = 'Connexion impossible : réessayez.'; } finally { this._joining = false; }
        },

        // ------------------------------------------------------------ affichage
        get isDirect() { return this.s?.survey.mode === 'direct'; },
        get items() { return this.s?.items || []; },
        get open() { return this.s?.survey.status === 'ouvert'; },
        get needsName() { return !this.limited && !!this.s && !this.s.mine.joined && this.s.survey.anonymity !== 'anonyme' && this.open; },
        get completed() { return !!this.s?.mine.completed && !this.editing; },
        canAnswer(it) { return this.open && (!this.isDirect || (this.s.current === it.id && it.status === 'ouverte')); },
        ans(it) { return this.answers[it.id] || { options: [], number: null, text: '', wordsText: '' }; },
        picked(it, optId) { return (this.ans(it).options || []).includes(optId); },
        resultFor(it) { return this.s?.results?.[it.id] || null; },
        showResult(it) { return !!this.resultFor(it) && (!this.isDirect || it.results_shown); },
        words(it) { return parseWords(this.ans(it).wordsText); },
        cloud(w, list) { const max = Math.max(1, ...list.map((x) => x.count)); return 15 + Math.round(26 * w.count / max); },

        // ------------------------------------------------------------ réponses
        edit(it, patch) {
            this.errors[it.id] = '';
            this.answers = { ...this.answers, [it.id]: { ...this.ans(it), ...patch } };
            const a = this.answers[it.id];
            markDirty(this.pending, it.id, { item_id: it.id, options: a.options, number: a.number, text: a.text, words: parseWords(a.wordsText) });
            this.persist();
            clearTimeout(this._flush);
            this._flush = setTimeout(() => this.flush(), it.type === 'texte' || it.type === 'nuage' ? 700 : 150);
        },
        pick(it, optId) { if (this.canAnswer(it)) this.edit(it, { options: toggleOption(this.ans(it).options || [], optId, it.type, it.max_choices) }); },
        scale(it, n) { if (this.canAnswer(it)) this.edit(it, { number: this.ans(it).number === n ? null : n }); },

        persist() {
            kv.set('survey:pending:' + cfg.code, JSON.stringify(this.pending));
            kv.set('survey:answers:' + cfg.code, JSON.stringify(this.answers));
        },

        /** Envoie ce qui est en attente. Idempotent côté serveur : un renvoi après coupure ne crée pas de doublon. */
        async flush() {
            for (const id of dirtyIds(this.pending)) {
                const entry = this.pending.items[id];
                if (!entry) continue;
                try {
                    const r = await fetch(cfg.answer, { method: 'PUT', headers: { ...this.headers(), 'Content-Type': 'application/json' }, body: JSON.stringify(entry.payload) });
                    if (r.ok) { markSent(this.pending, id, entry.seq); this.failures = 0; this.offline = false; continue; }
                    // Panne passagère du serveur (5xx : occupé, maintenance…), trop de requêtes ou délai dépassé : la réponse reste en attente et repart au prochain relevé.
                    if (isTransientStatus(r.status)) { this.failures++; this.offline = true; break; }
                    const j = await r.json().catch(() => ({}));
                    if (j.reason === 'non_inscrit') { await this.join(); return; }
                    markSent(this.pending, id, entry.seq);   // refus définitif : inutile de réessayer
                    this.errors[id] = j.message || 'Réponse refusée.';
                    this.version = null;   // l'état a changé côté serveur (question fermée…) : on le recharge
                } catch { this.failures++; this.offline = true; break; }
            }
            this.persist();
        },

        async complete() {
            this.busyComplete = true; this.missing = [];
            await this.flush();
            try {
                const r = await fetch(cfg.complete, { method: 'POST', headers: { ...this.headers(), 'Content-Type': 'application/json' }, body: '{}' });
                const j = await r.json().catch(() => ({}));
                if (r.ok) { this.editing = false; this.version = null; await this.refresh(); window.scrollTo({ top: 0, behavior: 'smooth' }); }
                else if (j.reason === 'obligatoires') { this.missing = j.missing || []; this.$nextTick?.(() => document.getElementById('q-' + this.missing[0])?.scrollIntoView({ behavior: 'smooth', block: 'center' })); }
                else this.errors[0] = j.message || 'Envoi impossible.';
            } catch { this.errors[0] = 'Connexion impossible : vos réponses sont gardées sur cet appareil, réessayez.'; } finally { this.busyComplete = false; }
        },
        isMissing(it) { return this.missing.includes(it.id) && !hasAnswer(it, this.ans(it)); },

        // ------------------------------------------------------------ Q&R
        async ask() {
            const text = this.qaText.trim();
            if (text.length < 3 || this.qaBusy) return;
            this.qaBusy = true; this.qaMsg = '';
            try {
                const r = await fetch(cfg.ask, { method: 'POST', headers: { ...this.headers(), 'Content-Type': 'application/json' }, body: JSON.stringify({ text }) });
                const j = await r.json().catch(() => ({}));
                if (r.ok) { this.qaText = ''; this.qaMsg = j.pending ? "Merci ! Votre question sera publiée après validation de l'animateur." : 'Merci ! Votre question est publiée.'; this.version = null; await this.refresh(); }
                else this.qaMsg = j.message || 'Envoi impossible.';
            } catch { this.qaMsg = 'Connexion impossible : réessayez.'; } finally { this.qaBusy = false; }
        },
        isVoted(q) { return (this.s?.mine.voted || []).includes(q.id); },
        async vote(q) {
            if (this.voting[q.id] || !this.s?.survey.qa_enabled || this.s.survey.qa_locked) return;
            const on = !this.isVoted(q);
            this.voting[q.id] = true;
            // Affichage immédiat (le serveur reste maître : il renvoie le vrai total).
            this.s.mine.voted = on ? [...this.s.mine.voted, q.id] : this.s.mine.voted.filter((x) => x !== q.id);
            q.votes += on ? 1 : -1;
            try {
                const r = await fetch(cfg.vote.replace('__ID__', q.id), { method: 'PUT', headers: { ...this.headers(), 'Content-Type': 'application/json' }, body: JSON.stringify({ voted: on }) });
                const j = await r.json().catch(() => ({}));
                if (r.ok) q.votes = j.votes; else { this.version = null; await this.refresh(); }
            } catch { this.s.mine.voted = on ? this.s.mine.voted.filter((x) => x !== q.id) : [...this.s.mine.voted, q.id]; q.votes += on ? -1 : 1; } finally { this.voting[q.id] = false; }
        },
    };
}
