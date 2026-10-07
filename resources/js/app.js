import Alpine from 'alpinejs';
import quiz from './quiz';
import admin from './admin';

window.Alpine = Alpine;

Alpine.data('quiz', quiz);
Alpine.data('adminPage', admin);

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

Alpine.start();
