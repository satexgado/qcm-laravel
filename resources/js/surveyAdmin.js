// Espace formateur : éditeur de sondage, pilotage d'une session en direct, projection.

let keySeq = 0;
const blankItem = () => ({ key: ++keySeq, id: null, type: 'choix_unique', text: '', help: '', required: false, max_choices: '', low_label: '', high_label: '', options: ['', ''], existing: false });

/** Éditeur : les questions sont envoyées en champs « items[i][…] » d'un formulaire ordinaire (pas de JSON). */
export function surveyEditor(cfg) {
    return {
        items: (cfg.items || []).map((it) => ({ ...blankItem(), ...it, options: [...(it.options || [])] })),
        locked: !!cfg.locked,
        mode: cfg.mode || 'questionnaire',
        add() { this.items.push(blankItem()); },
        remove(i) { if (!(this.locked && this.items[i].existing)) this.items.splice(i, 1); },
        move(i, d) {
            const j = i + d;
            if (j < 0 || j >= this.items.length) return;
            [this.items[i], this.items[j]] = [this.items[j], this.items[i]];
        },
        typeChanged(it) {
            if (['choix_unique', 'choix_multiple'].includes(it.type)) { while (it.options.length < 2) it.options.push(''); }
        },
    };
}

const csrf = () => document.querySelector('meta[name=csrf-token]')?.content || '';

/** Mise à jour périodique + actions : l'état complet revient dans chaque réponse (le pilotage ne dépend pas du prochain relevé). */
function liveBase(cfg, everyMs) {
    return {
        d: cfg.initial,
        error: '',
        busy: false,
        _t: null,
        init() { this.schedule(); document.addEventListener('visibilitychange', () => { if (!document.hidden) this.refresh(); }); },
        schedule() { clearTimeout(this._t); this._t = setTimeout(async () => { await this.refresh(); this.schedule(); }, everyMs); },
        async refresh() {
            try {
                const r = await fetch(cfg.dataUrl, { headers: { Accept: 'application/json' }, cache: 'no-store' });
                if (r.status === 401 || r.status === 419 || r.redirected) { this.error = 'Session expirée : rechargez la page et reconnectez-vous.'; return; }
                if (r.ok) { this.d = await r.json(); this.error = ''; }
            } catch { this.error = 'Connexion au serveur perdue : nouvel essai en cours…'; }
        },
        async post(url, body) {
            this.busy = true;
            try {
                const r = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() }, body: JSON.stringify(body) });
                const j = await r.json().catch(() => ({}));
                if (r.ok) { this.d = j; this.error = ''; } else { this.error = j.message || 'Action refusée.'; if (j.data) this.d = j.data; }
            } catch { this.error = 'Connexion au serveur perdue : action non envoyée.'; } finally { this.busy = false; }
        },
        cloudSize(w) {
            const words = this.d.results?.words || [];
            const max = Math.max(1, ...words.map((x) => x.count));
            return 16 + Math.round(40 * w.count / max);
        },
    };
}

export function surveyPilot(cfg) {
    return {
        ...liveBase(cfg, 2000),
        act(action, itemId = null) { return this.post(cfg.actUrl, { action, item_id: itemId }); },
        moderate(id, action) { return this.post(cfg.qaUrl.replace('__ID__', id), { action }); },
        get running() { return this.d.survey.status === 'ouvert'; },
        get pendingCount() { return (this.d.qa || []).filter((q) => q.status === 'en_attente').length; },
        statusLabel(s) { return { attente: 'En attente', ouverte: 'Ouverte', fermee: 'Fermée' }[s] || s; },
    };
}

export function surveyScreen(cfg) {
    return {
        ...liveBase(cfg, 2000),
        get onScreen() { return (this.d.qa || []).find((q) => q.on_screen) || null; },
        get waiting() { return !this.onScreen && !this.d.current; },
    };
}
