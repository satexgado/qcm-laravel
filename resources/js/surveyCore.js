// Logique PURE du client « sondage » (sans DOM ni réseau) : testée avec `node --test` (tests/js/surveyCore.test.js).

/** Jeton d'appareil : 24 octets aléatoires en base64url (32 caractères). `randomBytes(n)` renvoie un Uint8Array. */
export function newToken(randomBytes) {
    let s = '';
    for (const b of randomBytes(24)) s += String.fromCharCode(b);
    return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

/** Panne passagère du serveur (5xx : occupé, maintenance), trop de requêtes ou délai dépassé : on garde la réponse et on réessaie. Un 4xx métier (question fermée…) est définitif. */
export const isTransientStatus = (status) => status >= 500 || status === 429 || status === 408;

export const isToken = (t) => typeof t === 'string' && /^[A-Za-z0-9_-]{22,64}$/.test(t);

/**
 * Délai avant le prochain relevé. `hint` = secondes conseillées par le serveur (en-tête X-Poll) ; ±20 % d'aléa pour que 200 téléphones
 * ne frappent pas ensemble ; après des échecs, on ralentit (jusqu'à 30 s) au lieu d'insister.
 */
export function nextDelay({ hint, failures = 0, rand = Math.random() }) {
    const base = Math.max(2, Math.min(60, Number(hint) || 5)) * 1000;
    let d = base * (0.8 + 0.4 * rand);
    if (failures > 0) d = Math.min(30000, d * 2 ** Math.min(failures, 4));
    return Math.round(d);
}

/** Nuage de mots : « un, deux  trois quatre » → ['un','deux','trois'] (3 mots au plus, 40 caractères chacun, sans doublon). */
export function parseWords(text, max = 3) {
    const seen = new Set();
    const out = [];
    for (const raw of String(text || '').split(/[,;\n]+|\s+/)) {
        const w = raw.trim().slice(0, 40);
        const k = w.toLowerCase();
        if (w && !seen.has(k)) { seen.add(k); out.push(w); }
        if (out.length >= max) break;
    }
    return out;
}

/** Choix : unique = remplace ; multiple = ajoute/retire, sans dépasser `max` (null = illimité). Renvoie un NOUVEAU tableau. */
export function toggleOption(current, id, type, max = null) {
    if (type === 'choix_unique') return current.length === 1 && current[0] === id ? [] : [id];
    if (current.includes(id)) return current.filter((x) => x !== id);
    if (max !== null && max > 0 && current.length >= max) return current;
    return [...current, id];
}

// ---- Réponses en attente d'envoi (conservées si le réseau tombe) ----
export const createPending = () => ({ items: {} });

/** Note une modification : un numéro de version par question permet de ne pas effacer une modification faite PENDANT un envoi. */
export function markDirty(p, itemId, payload) {
    const prev = p.items[itemId];
    p.items[itemId] = { payload, seq: (prev ? prev.seq : 0) + 1 };
}

export const dirtyIds = (p) => Object.keys(p.items).map(Number);

/** Envoi réussi : retire la question seulement si elle n'a pas été modifiée entre-temps. */
export function markSent(p, itemId, seq) {
    if (p.items[itemId] && p.items[itemId].seq === seq) delete p.items[itemId];
}

export const isDirty = (p, itemId) => !!p.items[itemId];

/** Les réponses du serveur ne doivent jamais écraser ce que l'utilisateur vient de saisir et n'a pas encore envoyé. */
export function mergeAnswers(local, server, pending) {
    const out = { ...local };
    for (const [id, v] of Object.entries(server || {})) {
        if (!isDirty(pending, id)) out[id] = v;
    }
    return out;
}

/** Une question « obligatoire » a-t-elle une réponse ? */
export function hasAnswer(item, a) {
    if (!a) return false;
    switch (item.type) {
        case 'choix_unique': case 'choix_multiple': return (a.options || []).length > 0;
        case 'echelle': return a.number !== null && a.number !== undefined && a.number !== '';
        case 'texte': return String(a.text || '').trim() !== '';
        case 'nuage': return parseWords(a.wordsText ?? (a.words || []).join(' ')).length > 0;
        default: return false;
    }
}
