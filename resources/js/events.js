// Journal des sorties de la page pendant un test (logique PURE, sans DOM ni réseau : testée avec « node --test »).
//
// Une « sortie » = le candidat quitte la page (autre onglet ou application, écran verrouillé, rechargement, perte du focus).
// On enregistre un événement `leave` puis un événement `return`. Les événements en attente sont gardés sur l'appareil jusqu'à
// confirmation du serveur (même principe que les réponses) ; le serveur les rend idempotents (un doublon est ignoré).

export const GAP_MS = 800;        // deux événements identiques plus proches que cela sont fusionnés
export const BLUR_DELAY_MS = 1000; // une perte de focus ne compte que si elle dure (clic dans la barre d'adresse, bandeau de notification…)
export const MAX_BATCH = 50;

export function createEvents(initial = {}) {
    return {
        away: !!initial.away,                    // le candidat est-il actuellement hors de la page ?
        lastLeave: initial.lastLeave ?? null,     // horodatage du dernier « leave » (anti-doublon)
        lastReturn: initial.lastReturn ?? null,
        pending: Array.isArray(initial.pending) ? initial.pending.map((e) => ({ ...e })) : [],   // [{k, ts, src}] dans l'ordre
    };
}

/** @returns {boolean} vrai si un événement a été enregistré */
export function recordLeave(store, ts, src = 'vis') {
    if (store.away) return false;
    if (store.lastLeave !== null && Math.abs(ts - store.lastLeave) < GAP_MS) return false;
    store.away = true;
    store.lastLeave = ts;
    store.pending.push({ k: 'leave', ts, src });
    return true;
}

export function recordReturn(store, ts, src = 'vis') {
    if (!store.away) return false;
    if (store.lastReturn !== null && Math.abs(ts - store.lastReturn) < GAP_MS) return false;
    store.away = false;
    store.lastReturn = ts;
    store.pending.push({ k: 'return', ts, src });
    return true;
}

export function pendingEvents(store) {
    return store.pending.length;
}

/** Prépare un lot (sans rien retirer : on ne retire qu'après confirmation). */
export function takeEvents(store, max = MAX_BATCH) {
    const events = store.pending.slice(0, max).map((e) => ({ ...e }));

    return { events, count: events.length };
}

/** Le serveur a confirmé : on retire les événements envoyés (les plus anciens, dans l'ordre). */
export function ackEvents(store, batch) {
    if (!batch || !batch.count) return;
    const sent = new Set(batch.events.map((e) => e.k + ':' + e.ts));
    store.pending = store.pending.filter((e) => !sent.has(e.k + ':' + e.ts));
}

export function serializeEvents(store) {
    return JSON.stringify({ away: store.away, lastLeave: store.lastLeave, lastReturn: store.lastReturn, pending: store.pending });
}

export function restoreEvents(raw) {
    try {
        return createEvents(raw ? JSON.parse(raw) : {});
    } catch {
        return createEvents();
    }
}

/**
 * Relie les sources du navigateur (visibilité, focus, fermeture de page) au journal.
 * L'horloge et les minuteurs sont injectés : le comportement est testable sans navigateur.
 *
 * @param {object} store
 * @param {{now: () => number, setTimer: Function, clearTimer: Function, onEvent: () => void}} env
 */
export function makeTracker(store, env) {
    let blurTimer = null;
    const leave = (src) => { if (recordLeave(store, env.now(), src)) env.onEvent(); };
    const back = (src) => { if (recordReturn(store, env.now(), src)) env.onEvent(); };
    const cancelBlur = () => { if (blurTimer !== null) { env.clearTimer(blurTimer); blurTimer = null; } };

    return {
        hidden() { cancelBlur(); leave('vis'); },
        visible() { back('vis'); },
        /** Perte de focus : comptée seulement si elle dure plus de BLUR_DELAY_MS. */
        blur() {
            if (blurTimer !== null || store.away) return;
            blurTimer = env.setTimer(() => { blurTimer = null; leave('blur'); }, BLUR_DELAY_MS);
        },
        focus(pageVisible = true) { cancelBlur(); if (pageVisible) back('focus'); },
        pagehide() { cancelBlur(); leave('hide'); },
        /** Au chargement de la page : si le candidat était « parti » (rechargement), il est de retour. */
        load() { back('load'); },
    };
}
