// Composant Alpine du QCM.
// Le serveur reste l'autorité (échéance, notation). Ici : interface + enregistrement FIABLE des réponses.
//
// Chaque clic devient une opération horodatée gardée sur l'appareil (localStorage) jusqu'à confirmation du serveur ;
// l'envoi est rejoué automatiquement (réessais, retour du réseau, retour de veille, battement de cœur) : une coupure
// du Wi-Fi ou la mise en veille du téléphone ne fait perdre aucune réponse. La logique pure est dans sync.js (testée).
import {
    restore, recordAnswer, recordFlag, recordPos, pendingCount, takeBatch, ack, reconcile, clockOffset, backoff, serialize,
} from './sync';
import { makeGate, undoFor } from './guard';
import { restoreEvents, serializeEvents, pendingEvents, takeEvents, ackEvents, makeTracker } from './events';

const pad2 = (n) => String(n).padStart(2, '0');

// localStorage peut être indisponible (navigation privée, stockage plein) : on retombe sur la mémoire sans planter.
const mem = {};
const storage = {
    get(k) { try { return localStorage.getItem(k); } catch { return mem[k] ?? null; } },
    set(k, v) { try { localStorage.setItem(k, v); } catch { mem[k] = v; } },
    del(k) { try { localStorage.removeItem(k); } catch { delete mem[k]; } },
};

export default (cfg) => ({
    questions: cfg.questions,
    answers: {},                  // { idQuestion: [idOption, …] } (vue)
    flags: {},                    // { idQuestion: true } (vue)
    cur: 0,
    urls: cfg.urls,
    offset: cfg.serverNow - Date.now(),
    deadline: cfg.deadline,
    now: Date.now(),
    isMobile: window.innerWidth < 900,
    drawer: false,
    confirm: false,
    submitting: false,
    finished: false,
    expired: false,
    toast: '',
    syncState: 'saved',           // saved | saving | offline
    pendingN: 0,
    failures: 0,
    undo: null,                   // { q, prev } : dernière réponse modifiée, annulable pendant 5 s
    confirmWait: 0,               // compte à rebours avant que « Valider définitivement » soit actif

    init() {
        this._navGate = makeGate(400);   // un double tap ne doit jamais faire sauter deux questions
        const key = 'qcm:a:' + cfg.token;
        this._key = key;
        // État du serveur + modifications locales jamais confirmées (page rechargée hors ligne, onglet fermé…)
        this._st = restore({ answers: cfg.answers ?? {}, flags: cfg.flags ?? {}, pos: cfg.cur ?? 0 }, storage.get(key));
        this.cur = Math.max(0, Math.min(this._st.pos ?? 0, this.questions.length - 1));
        this.refresh();
        // Mémorise ce test pour proposer « Reprendre » sur l'accueil (utile si le cookie de session disparaît).
        storage.set('qcm:open:' + cfg.token, JSON.stringify({ url: '/attempt/' + cfg.token, t: Date.now() }));
        this.prune();

        this._tick = setInterval(() => this.tick(), 1000);
        // Battement de cœur : 15 s ±20 % (jitter), pour que 100 appareils démarrés ensemble ne frappent pas le serveur à la même seconde.
        const beat = () => {
            this._beat = setTimeout(() => { if (document.visibilityState === 'visible') this.sync(true); beat(); }, 15000 * (0.8 + Math.random() * 0.4));
        };
        beat();
        window.addEventListener('resize', () => {
            const m = window.innerWidth < 900;
            if (m !== this.isMobile) { this.isMobile = m; this.drawer = false; }
        });
        // Journal des sorties de la page (voir events.js) : désactivable par le formateur (réglage « track »).
        this._evOn = cfg.track !== false;
        this._ev = restoreEvents(this._evOn ? storage.get('qcm:ev:' + cfg.token) : null);
        this._tracker = this._evOn ? makeTracker(this._ev, {
            now: () => this.ts(), setTimer: (f, ms) => setTimeout(f, ms), clearTimer: (i) => clearTimeout(i),
            onEvent: () => { this.saveEv(); this.scheduleSync(300); },
        }) : null;
        window.addEventListener('blur', () => this._tracker?.blur());
        window.addEventListener('focus', () => this._tracker?.focus(document.visibilityState === 'visible'));
        window.addEventListener('keydown', (e) => this.onKey(e));
        window.addEventListener('online', () => { this.failures = 0; this.sync(true); });
        window.addEventListener('offline', () => { this.syncState = 'offline'; });
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible') { this._tracker?.visible(); this.failures = 0; this.sync(true); }
            else { this._tracker?.hidden(); this.flushOnLeave(); }
        });
        window.addEventListener('beforeunload', (e) => {
            if (!this.finished && pendingCount(this._st) > 0) { e.preventDefault(); e.returnValue = ''; }
        });
        window.addEventListener('pagehide', () => { this._tracker?.pagehide(); this.flushOnLeave(); });
        // Bouton « Retour » du téléphone / geste de bord : on reste sur le test (la fermeture d'onglet reste possible).
        try {
            history.pushState({ qcm: 1 }, '');
            window.addEventListener('popstate', () => {
                if (this.finished) return;
                try { history.pushState({ qcm: 1 }, ''); } catch { /* sans importance */ }
                this.flash('Pour quitter le test, utilisez « Terminer le QCM ». Vos réponses sont enregistrées.');
            });
        } catch { /* historique indisponible */ }

        this.tick();
        this._tracker?.load();   // rechargement de la page : la sortie en cours est refermée
        if (this._evOn && !this.expired) this.flash('Quitter cette page pendant le test est enregistré et visible du formateur.');
        if (pendingCount(this._st) > 0 || this._st.posDirty || pendingEvents(this._ev) > 0) this.sync(true);   // renvoie ce qui n'avait pas pu partir
    },

    // ---- état local ----
    refresh() {
        this.answers = { ...this._st.answers };
        this.flags = { ...this._st.flags };
        this.pendingN = pendingCount(this._st);
    },
    save() { storage.set(this._key, serialize(this._st)); },
    saveEv() { if (this._evOn) storage.set('qcm:ev:' + cfg.token, serializeEvents(this._ev)); },
    ts() { return Math.round(Date.now() + this.offset); },
    /** Supprime les sauvegardes locales de tests anciens (> 3 jours). */
    prune() {
        try {
            for (let i = localStorage.length - 1; i >= 0; i--) {
                const k = localStorage.key(i);
                if (k && k.startsWith('qcm:open:')) {
                    const d = JSON.parse(localStorage.getItem(k) || '{}');
                    if (!d.t || Date.now() - d.t > 3 * 86400000) { localStorage.removeItem(k); localStorage.removeItem('qcm:a:' + k.slice(9)); localStorage.removeItem('qcm:ev:' + k.slice(9)); }
                }
            }
        } catch { /* sans importance */ }
    },

    // ---- chrono (heure du serveur) ----
    tick() {
        this.now = Date.now();
        if (this.remaining <= 0 && !this.expired && !this.finished) {
            this.expired = true;       // plus aucune nouvelle réponse ; on envoie ce qui reste et le serveur clôture
            this.confirm = false;
            this.finish('auto');
        }
    },
    get remaining() { return this.deadline - (this.now + this.offset); },
    get clock() {
        const t = Math.max(0, Math.ceil(this.remaining / 1000));
        return pad2(Math.floor(t / 60)) + ':' + pad2(t % 60);
    },
    get tone() { return this.remaining <= 60000 ? 'danger' : this.remaining <= 600000 ? 'warn' : 'ok'; },
    get timerHint() { return this.tone === 'danger' ? "Moins d'1 min" : this.tone === 'warn' ? 'Moins de 10 min' : 'Temps restant'; },

    // ---- indicateur d'enregistrement ----
    get syncLabel() {
        // Sur mobile : texte court, pour que l'en-tête garde toujours la même hauteur (rien ne se décale sous le doigt).
        if (this.syncState === 'offline') return this.pendingN > 0
            ? `Hors connexion · ${this.pendingN} gardée${this.pendingN > 1 ? 's' : ''}${this.isMobile ? '' : ' sur cet appareil'}`
            : 'Hors connexion';
        if (this.syncState === 'saving' || this.pendingN > 0) return 'Enregistrement…';
        return '✓ Réponses enregistrées';
    },
    get syncTone() { return this.syncState === 'offline' ? 'text-[#ffd9a0]' : this.pendingN > 0 ? 'text-[#c9d6ee]' : 'text-[#9fe0b6]'; },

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
        if (!this._navGate()) return;
        this.cur = i;
        this.drawer = false;
        recordPos(this._st, i);
        this.save();
        this.scheduleSync(800);
        window.scrollTo(0, 0);
    },
    onKey(e) {
        if (e.key === 'Escape') { this.confirm = false; this.drawer = false; return; }
        if (this.confirm || this.drawer || /INPUT|TEXTAREA|SELECT/.test(e.target.tagName || '')) return;
        if (e.key === 'ArrowRight') this.go(this.cur + 1);
        if (e.key === 'ArrowLeft') this.go(this.cur - 1);
    },

    select(optId) {
        if (this.expired || this.finished) return;
        const q = this.q;
        let cur = this.answers[q.id] || [];
        const before = cur;
        cur = q.type === 'm' ? (cur.includes(optId) ? cur.filter((x) => x !== optId) : [...cur, optId]) : [optId];
        // Réponse déjà donnée puis modifiée : proposer d'annuler (un tap involontaire ne doit pas écraser une bonne réponse).
        const u = undoFor(q.id, before, cur);
        if (u) { this.undo = u; clearTimeout(this._undoT); this._undoT = setTimeout(() => (this.undo = null), 5000); } else if (this.undo && this.undo.q !== q.id) { this.undo = null; }
        try { navigator.vibrate?.(10); } catch { /* non pris en charge */ }
        recordAnswer(this._st, q.id, cur, this.ts());
        this.refresh();
        this.save();
        this.scheduleSync(300);
    },
    /** Restaure la réponse d'avant le dernier changement (nouvel horodatage : elle l'emporte sur le changement). */
    undoAnswer() {
        const u = this.undo;
        this.undo = null;
        clearTimeout(this._undoT);
        if (!u || this.expired || this.finished) return;
        recordAnswer(this._st, u.q, u.prev, this.ts());
        this.refresh();
        this.save();
        this.scheduleSync(300);
    },
    /** Ouvre la fenêtre de fin de test ; « Valider définitivement » n'est actif qu'après 1,5 s (un double tap ne peut pas valider). */
    openConfirm() {
        this.drawer = false;
        this.confirm = true;
        this.confirmWait = 2;
        clearTimeout(this._cw1); clearTimeout(this._cw2);
        this._cw1 = setTimeout(() => (this.confirmWait = 1), 750);
        this._cw2 = setTimeout(() => (this.confirmWait = 0), 1500);
    },
    /** Fin de test sur mobile : jamais à la place de « Suivant » ; on passe par le récapitulatif. */
    review() { this.drawer = true; },
    toggleFlag() {
        if (this.expired || this.finished) return;
        const q = this.q;
        recordFlag(this._st, q.id, !this.flags[q.id], this.ts());
        this.refresh();
        this.save();
        this.scheduleSync(300);
    },

    // ---- réseau ----
    async request(method, url, body) {
        const ctl = new AbortController();
        const to = setTimeout(() => ctl.abort(), 10000);
        try {
            const r = await fetch(url, {
                method, signal: ctl.signal,
                headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                body: JSON.stringify(body),
            });
            let json = null;
            try { json = await r.json(); } catch { /* corps vide ou non JSON */ }

            return { ok: r.ok, status: r.status, json };
        } finally { clearTimeout(to); }
    },

    scheduleSync(delay) {
        clearTimeout(this._syncT);
        this._syncT = setTimeout(() => this.sync(), delay);
    },

    /** Envoie les modifications en attente (ou, avec force, un simple battement de cœur) et adopte l'état du serveur. */
    async sync(force = false) {
        if (this._inflight || this.finished) return;
        const dirty = pendingCount(this._st) > 0 || this._st.posDirty || pendingEvents(this._ev) > 0;
        if (!dirty && !force) return;
        if (navigator.onLine === false && this.failures === 0 && dirty) { this.syncState = 'offline'; return; }

        this._inflight = true;
        if (dirty) this.syncState = 'saving';
        const batch = takeBatch(this._st);
        const evb = takeEvents(this._ev);
        const t0 = Date.now();
        let more = false;
        try {
            const r = await this.request('PUT', this.urls.sync, { ops: batch.ops, pos: batch.pos, ...(evb.count ? { events: evb.events } : {}) });
            const t1 = Date.now();
            if (r.status === 409) { this.finished = true; this.toResult(r.json?.result_url); return; }   // clôturée (temps écoulé ou autre appareil)
            if (r.status === 404) { this.flash('Test introuvable : rechargez la page ou reconnectez-vous avec votre code.'); return; }
            if (r.status === 422) { ack(this._st, batch); ackEvents(this._ev, evb); this.flash('Une réponse a été refusée par le serveur.'); } else if (!r.ok) { throw new Error('HTTP ' + r.status); } else {
                const d = r.json;
                this.offset = clockOffset(d.server_now, t0, t1);
                this.deadline = d.deadline;
                ack(this._st, batch);
                ackEvents(this._ev, evb);
                reconcile(this._st, d);
                more = pendingCount(this._st) > 0 || pendingEvents(this._ev) > 0;
            }
            this.failures = 0;
            this.syncState = more ? 'saving' : 'saved';
        } catch (e) {
            this.failures++;
            this.syncState = 'offline';
            clearTimeout(this._retryT);
            this._retryT = setTimeout(() => this.sync(true), backoff(this.failures));
        } finally {
            this._inflight = false;
            this.refresh();
            this.save();
            this.saveEv();
        }
        if (more) this.scheduleSync(50);   // d'autres lots (plus de 100 modifications accumulées hors ligne)
    },

    /** Dernière chance quand l'onglet se ferme : envoi « best effort » même si la page disparaît. */
    flushOnLeave() {
        if (this.finished || (pendingCount(this._st) === 0 && pendingEvents(this._ev) === 0)) return;
        const b = takeBatch(this._st);
        const evb = takeEvents(this._ev);
        try {
            fetch(this.urls.sync, { method: 'PUT', keepalive: true, headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ ops: b.ops, pos: b.pos, ...(evb.count ? { events: evb.events } : {}) }) });
        } catch { /* la sauvegarde locale reste */ }
    },

    /** Validation : les dernières modifications en attente partent AVEC la validation (rien n'est perdu entre les deux). */
    async finish(mode) {
        if (this.submitting || this.finished) return;
        if (mode === 'manuel' && this.confirmWait > 0) return;
        this.submitting = true;
        this.confirm = false;
        clearTimeout(this._syncT);
        try {
            const b = takeBatch(this._st, 200);
            const evb = takeEvents(this._ev);
            const r = await this.request('POST', this.urls.submit, { ops: b.ops, ...(evb.count ? { events: evb.events } : {}) });
            if (r.ok || r.status === 409) {
                this.finished = true;
                storage.del(this._key);
                storage.del('qcm:open:' + cfg.token);
                storage.del('qcm:ev:' + cfg.token);
                this.toResult(r.json?.result_url);

                return;
            }
            throw new Error('HTTP ' + r.status);
        } catch (e) {
            this.submitting = false;
            this.failures++;
            this.syncState = 'offline';
            const auto = mode === 'auto' || this.expired;
            this.flash(auto
                ? 'Pas de connexion : vos réponses sont gardées sur cet appareil. La validation sera retentée automatiquement.'
                : 'Pas de connexion : vos réponses sont gardées sur cet appareil. Cliquez à nouveau sur « Valider définitivement » quand le réseau est revenu.');
            // Fin du temps : on retente seul (le serveur clôture de toute façon après le délai de grâce).
            if (mode === 'auto' || this.expired) { clearTimeout(this._retryT); this._retryT = setTimeout(() => this.finish('auto'), backoff(this.failures)); }
        }
    },
    toResult(url) { window.location.href = url || this.urls.result; },
    flash(msg) {
        this.toast = msg;
        clearTimeout(this._t);
        this._t = setTimeout(() => (this.toast = ''), 5000);
    },
});
