// Protections contre les taps involontaires (logique pure, testée avec `node --test`).

/**
 * Porte anti double tap : renvoie une fonction qui répond `true` (action autorisée) puis `false` pour tout appel
 * survenant dans les `ms` millisecondes suivantes. `clock` est injectable pour les tests.
 */
export function makeGate(ms, clock = () => Date.now()) {
    let last = -Infinity;

    return () => {
        const t = clock();
        if (t - last < ms) return false;
        last = t;

        return true;
    };
}

/**
 * Mémoire d'annulation d'une modification de réponse : ne se déclenche que si une réponse existait déjà et change.
 * Renvoie `{ q, prev }` à restaurer, ou null s'il n'y a rien à annuler (première réponse, ou réponse identique).
 */
export function undoFor(q, before, after) {
    const b = [...(before || [])].sort();
    const a = [...(after || [])].sort();
    if (!b.length || (a.length === b.length && a.every((v, i) => v === b[i]))) return null;

    return { q, prev: [...(before || [])] };
}
