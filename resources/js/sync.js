// Logique PURE de resynchronisation du QCM (sans DOM, sans réseau) : testée avec « node --test » (tests/js).
//
// Principe : chaque modification (réponse, drapeau « à revoir ») devient une opération horodatée (heure corrigée sur celle du
// serveur). Les opérations en attente sont gardées sur l'appareil jusqu'à ce que le serveur confirme. Le serveur applique
// « la dernière écriture gagne » par question ; le client adopte ensuite l'état renvoyé par le serveur.

export const MAX_BATCH = 100;

/** @returns {Store} */
export function createStore(initial = {}) {
    return {
        answers: { ...(initial.answers || {}) },       // { idQuestion: [idOption, …] } : ce que l'utilisateur voit
        flags: { ...(initial.flags || {}) },           // { idQuestion: true }
        pos: initial.pos ?? 0,
        posDirty: false,
        pending: { a: {}, f: {} },                     // opérations non confirmées : a[q] = {opts, ts} ; f[q] = {flag, ts}
    };
}

export function recordAnswer(store, q, opts, ts) {
    const ids = [...opts];
    if (ids.length) store.answers[q] = ids; else delete store.answers[q];
    store.pending.a[q] = { opts: ids, ts };
}

export function recordFlag(store, q, flag, ts) {
    if (flag) store.flags[q] = true; else delete store.flags[q];
    store.pending.f[q] = { flag: !!flag, ts };
}

export function recordPos(store, pos) {
    if (store.pos !== pos) { store.pos = pos; store.posDirty = true; }
}

export function pendingCount(store) {
    return Object.keys(store.pending.a).length + Object.keys(store.pending.f).length;
}

/** Prépare un lot à envoyer (sans rien retirer : on ne retire qu'après confirmation du serveur). */
export function takeBatch(store, max = MAX_BATCH) {
    const ops = [];
    const sent = { a: {}, f: {} };
    for (const [q, p] of Object.entries(store.pending.a)) {
        if (ops.length >= max) break;
        ops.push({ q: Number(q), opts: p.opts, ts: p.ts });
        sent.a[q] = p.ts;
    }
    for (const [q, p] of Object.entries(store.pending.f)) {
        if (ops.length >= max) break;
        ops.push({ q: Number(q), flag: p.flag, ts: p.ts });
        sent.f[q] = p.ts;
    }
    return { ops, pos: store.posDirty ? store.pos : null, sent, sentPos: store.pos };
}

/** Le serveur a confirmé le lot : on retire les opérations envoyées, SAUF celles modifiées entre-temps (horodatage différent). */
export function ack(store, batch) {
    for (const [q, ts] of Object.entries(batch.sent.a)) {
        if (store.pending.a[q] && store.pending.a[q].ts === ts) delete store.pending.a[q];
    }
    for (const [q, ts] of Object.entries(batch.sent.f)) {
        if (store.pending.f[q] && store.pending.f[q].ts === ts) delete store.pending.f[q];
    }
    if (batch.pos !== null && store.pos === batch.sentPos) store.posDirty = false;
}

/**
 * Adopte l'état du serveur (qui a déjà appliqué notre lot et, éventuellement, les modifications d'un autre appareil),
 * puis remet par-dessus les modifications faites depuis l'envoi (encore en attente : elles sont plus récentes).
 */
export function reconcile(store, server) {
    const answers = {};
    for (const [q, ids] of Object.entries(server.answers || {})) if (ids.length) answers[q] = [...ids];
    const flags = {};
    for (const [q, v] of Object.entries(server.flags || {})) if (v) flags[q] = true;

    for (const [q, p] of Object.entries(store.pending.a)) {
        if (p.opts.length) answers[q] = [...p.opts]; else delete answers[q];
    }
    for (const [q, p] of Object.entries(store.pending.f)) {
        if (p.flag) flags[q] = true; else delete flags[q];
    }
    store.answers = answers;
    store.flags = flags;
    if (!store.posDirty && typeof server.pos === 'number') store.pos = server.pos;
}

/** Décalage entre l'horloge du serveur et celle de l'appareil, mesuré au milieu de l'aller-retour. */
export function clockOffset(serverNow, sentAt, receivedAt) {
    return serverNow - (sentAt + receivedAt) / 2;
}

/** Attente avant un nouvel essai : 1 s, 2 s, 4 s, 8 s… plafonnée à 15 s, avec un peu d'aléa (évite que 100 téléphones reviennent ensemble). */
export function backoff(failures, rnd = Math.random) {
    const base = Math.min(15000, 1000 * 2 ** Math.max(0, failures - 1));
    return Math.round(base * (0.8 + 0.4 * rnd()));
}

export function serialize(store) {
    return JSON.stringify({ v: 1, answers: store.answers, flags: store.flags, pos: store.pos, posDirty: store.posDirty, pending: store.pending });
}

/** Relit l'état sauvegardé (tolère un contenu absent ou corrompu). */
export function deserialize(json) {
    try {
        const d = JSON.parse(json);
        if (!d || d.v !== 1) return null;
        const s = createStore({ answers: d.answers, flags: d.flags, pos: d.pos });
        s.posDirty = !!d.posDirty;
        s.pending = { a: d.pending?.a || {}, f: d.pending?.f || {} };
        return s;
    } catch {
        return null;
    }
}

/**
 * Au chargement de la page : état du serveur + modifications locales jamais confirmées (page rechargée hors ligne, onglet fermé…).
 * Les modifications locales en attente sont conservées : elles seront renvoyées, le serveur tranchera par horodatage.
 */
export function restore(serverState, savedJson) {
    const saved = savedJson ? deserialize(savedJson) : null;
    const store = createStore({ answers: serverState.answers, flags: serverState.flags, pos: serverState.pos });
    if (saved) {
        store.pending = saved.pending;
        store.posDirty = saved.posDirty;
        if (saved.posDirty) store.pos = saved.pos;
        reconcile(store, serverState);
    }
    return store;
}