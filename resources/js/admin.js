// Petits comportements de l'espace formateur : modale de détail, sélection multiple de la banque.
export default (cfg = {}) => ({
    detailOpen: false,
    selected: [],
    visibleIds: cfg.visibleIds ?? [],

    openDetail() { this.detailOpen = true; document.body.classList.add('overflow-hidden'); },
    closeDetail() { this.detailOpen = false; document.body.classList.remove('overflow-hidden'); },

    get allSelected() { return this.visibleIds.length > 0 && this.visibleIds.every((id) => this.selected.includes(id)); },
    toggleAll() { this.selected = this.allSelected ? [] : [...this.visibleIds]; },
});
