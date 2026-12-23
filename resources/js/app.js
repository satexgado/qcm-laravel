import Alpine from 'alpinejs';
import quiz from './quiz';
import admin from './admin';
import questionFields from './questionFields';
import surveyPage from './survey';
import { surveyEditor, surveyPilot, surveyScreen } from './surveyAdmin';

window.Alpine = Alpine;

Alpine.data('quiz', quiz);
Alpine.data('adminPage', admin);
Alpine.data('questionFields', questionFields);
Alpine.data('surveyPage', surveyPage);
Alpine.data('surveyEditor', surveyEditor);
Alpine.data('surveyPilot', surveyPilot);
Alpine.data('surveyScreen', surveyScreen);

// Accueil : retrouve un test en cours mémorisé sur cet appareil (même si le cookie de session a disparu).
Alpine.data('resumeLocal', (serverKnows = false) => ({
    found: null,
    label: 'Reprendre mon test',
    async init() {
        if (serverKnows) return;   // la page affiche déjà « Reprendre » (le serveur connaît la session)
        try {
            for (let i = 0; i < localStorage.length; i++) {
                const k = localStorage.key(i);
                if (!k || !k.startsWith('qcm:open:')) continue;
                const d = JSON.parse(localStorage.getItem(k) || '{}');
                const r = await fetch(d.url + '/sync', { method: 'PUT', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ ops: [] }) });
                if (r.status === 200) { this.found = d.url; return; }
                if (r.status === 409 || r.status === 404) { localStorage.removeItem(k); localStorage.removeItem('qcm:a:' + k.slice(9)); }
            }
        } catch { /* réseau ou stockage indisponible : on n'affiche rien */ }
    },
}));

// Page Salle : met à jour l'adresse, le QR et l'alerte toutes les 10 s (l'adresse peut changer : DHCP, Wi-Fi reconnecté…).
Alpine.data('roomPage', (initial) => ({
    ...initial,
    lost: false,
    init() { setInterval(() => this.refresh(), 10000); },
    get host() { return (this.url || '').replace(/^https?:\/\//, ''); },
    async refresh() {
        try {
            const r = await fetch('/salle/state', { headers: { Accept: 'application/json' }, cache: 'no-store' });
            if (!r.ok) throw new Error(r.status);
            Object.assign(this, await r.json());
            this.lost = false;
        } catch { this.lost = true; }
    },
}));

// Bandeau d'alerte de l'espace formateur quand l'adresse du serveur a changé pendant la session.
Alpine.data('roomWatch', () => ({
    changed: false, url: '', announced: '',
    init() { this.check(); setInterval(() => this.check(), 30000); },
    async check() {
        try {
            const d = await (await fetch('/salle/state', { headers: { Accept: 'application/json' }, cache: 'no-store' })).json();
            this.changed = d.changed; this.url = d.url || ''; this.announced = d.announced || '';
        } catch { /* réseau momentanément indisponible */ }
    },
    async ack() {
        const token = document.querySelector('meta[name=csrf-token]')?.content;
        await fetch('/admin/room/ack', { method: 'POST', headers: { 'X-CSRF-TOKEN': token, Accept: 'application/json' } });
        this.changed = false;
    },
}));

Alpine.start();
