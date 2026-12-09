// Petits comportements de l'espace formateur : modale de détail, sélection multiple de la banque, volet de modification rapide.
export default (cfg = {}) => ({
    detailOpen: false,
    selected: [],
    visibleIds: cfg.visibleIds ?? [],
    quickIds: cfg.quickIds ?? [],
    quick: { open: false, loading: false, saving: false, edited: false, html: '', id: null },

    // Aperçu d'impact (suppression / fusion) : affiché en modale ; sans JavaScript, la page de secours prend le relais.
    impact: { open: false, html: '', busy: false },

    init() {
        if (cfg.openId) this.openQuick(cfg.openId);
        // Menus déroulants (<details>) : se ferment au clic en dehors, ou sur Échap.
        const closeMenus = (except = null) => this.$root.querySelectorAll('details[open]').forEach((d) => { if (d !== except) d.open = false; });
        document.addEventListener('click', (e) => closeMenus(e.target.closest?.('details')));
        document.addEventListener('keydown', (e) => { if (e.key === 'Escape') closeMenus(); });
        this.$root.addEventListener('submit', (e) => {
            const f = e.target;
            if (f.matches?.('form[action$="/admin/bank/preview"]')) { e.preventDefault(); this.openImpact(f); }
            else if (f.matches?.('[data-impact-form]')) { e.preventDefault(); this.applyImpact(f); }
        });
    },

    async impactRequest(form) {
        const r = await fetch(form.getAttribute('action'), {
            method: 'POST', body: new FormData(form), credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-Modal': '1' },
        });
        return r;
    },

    showImpact(html) {
        this.impact.html = html;
        this.impact.open = true;
        document.body.classList.add('overflow-hidden');
        setTimeout(() => document.querySelector('[data-impact-modal] [data-autofocus], [data-impact-modal] [data-impact-confirm], [data-impact-modal] a')?.focus(), 60);
    },

    async openImpact(form) {
        try {
            const r = await this.impactRequest(form);
            if (!r.ok) throw new Error(r.status);
            this.showImpact(await r.text());
        } catch (e) { form.submit(); }   // repli : page complète
    },

    async applyImpact(form) {
        if (this.impact.busy) return;
        this.impact.busy = true;
        try {
            const r = await this.impactRequest(form);
            if ((r.headers.get('content-type') || '').includes('json')) {
                const j = await r.json();
                if (j.ok) { location.href = j.redirect; return; }
            }
            this.showImpact(await r.text());   // refus (mot de confirmation manquant, thème protégé…) : on reste dans la modale
        } catch (e) { alert('Action impossible : connexion perdue ou session expirée. Rechargez la page.'); }
        this.impact.busy = false;
    },

    closeImpact() { this.impact.open = false; this.impact.html = ''; document.body.classList.remove('overflow-hidden'); },

    openDetail() { this.detailOpen = true; document.body.classList.add('overflow-hidden'); },
    closeDetail() { this.detailOpen = false; document.body.classList.remove('overflow-hidden'); },

    get allSelected() { return this.visibleIds.length > 0 && this.visibleIds.every((id) => this.selected.includes(id)); },
    toggleAll() { this.selected = this.allSelected ? [] : [...this.visibleIds]; },

    // --- Volet « Modifier » : le formulaire est chargé en fragment, enregistré en fetch, sans quitter la liste.
    get hasNext() { const i = this.quickIds.indexOf(this.quick.id); return i >= 0 && i < this.quickIds.length - 1; },

    async openQuick(id) {
        if (this.quick.open && this.quick.edited && !confirm('Abandonner les modifications non enregistrées ?')) return;
        this.quick = { open: true, loading: true, saving: false, edited: false, html: '', id };
        document.body.classList.add('overflow-hidden');
        try {
            const r = await fetch(`${location.pathname}/${id}/panel`, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
            if (!r.ok) throw new Error(r.status);
            this.quick.html = await r.text();
        } catch (e) {
            this.quick.html = '<p class="rounded-[10px] border border-bad bg-bad-soft p-3 text-sm text-bad-ink">Impossible de charger la question. Rechargez la page.</p>';
        }
        this.quick.loading = false;
    },

    closeQuick(reload = false) {
        if (!reload && this.quick.edited && !confirm('Abandonner les modifications non enregistrées ?')) return;
        this.quick.open = false;
        document.body.classList.remove('overflow-hidden');
        if (reload) location.reload();
    },

    async saveQuick(e) {
        const form = e.target;
        const action = e.submitter?.dataset.action ?? 'save';
        if (action === 'replace' && !confirm('Enregistrer comme nouvelle version et archiver l\'ancienne ?')) return;
        this.quick.saving = true;
        try {
            const r = await fetch(e.submitter?.getAttribute('formaction') || form.getAttribute('action'), {
                method: 'POST', body: new FormData(form), credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-Quick-Edit': '1', Accept: 'application/json' },
            });
            const j = await r.json().catch(() => null);
            if (r.ok && j?.ok) {
                this.quick.edited = false;
                if (action === 'next' && this.hasNext) { await this.openQuick(this.quickIds[this.quickIds.indexOf(this.quick.id) + 1]); }
                else { this.closeQuick(true); return; }
            } else if (j?.html) {
                this.quick.html = j.html;
                setTimeout(() => document.querySelector('[role=dialog] [data-problems]')?.focus(), 50);
            } else { alert('Enregistrement impossible (session expirée ?). Rechargez la page.'); }
        } catch (err) { alert('Enregistrement impossible : connexion perdue.'); }
        this.quick.saving = false;
    },
});
