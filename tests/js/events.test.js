import test from 'node:test';
import assert from 'node:assert/strict';
import {
    createEvents, recordLeave, recordReturn, takeEvents, ackEvents, pendingEvents, serializeEvents, restoreEvents, makeTracker, GAP_MS, BLUR_DELAY_MS,
} from '../../resources/js/events.js';

/** Horloge et minuteurs factices. */
function env() {
    let t = 1000;
    const timers = new Map();
    let id = 0;
    const e = {
        now: () => t,
        advance(ms) {
            const end = t + ms;
            for (;;) {
                const due = [...timers.entries()].filter(([, v]) => v.at <= end).sort((a, b) => a[1].at - b[1].at)[0];
                if (!due) break;
                timers.delete(due[0]);
                t = due[1].at;
                due[1].fn();
            }
            t = end;
        },
        setTimer: (fn, ms) => { const i = ++id; timers.set(i, { fn, at: t + ms }); return i; },
        clearTimer: (i) => timers.delete(i),
        changes: 0,
        onEvent() { this.changes++; },
    };
    return e;
}

test('une sortie puis un retour sont enregistrés dans l\'ordre', () => {
    const s = createEvents();
    assert.equal(recordLeave(s, 5000, 'vis'), true);
    assert.equal(s.away, true);
    assert.equal(recordReturn(s, 9000, 'vis'), true);
    assert.equal(s.away, false);
    assert.deepEqual(s.pending.map((e) => [e.k, e.ts]), [['leave', 5000], ['return', 9000]]);
});

test('une sortie alors qu\'on est déjà parti, ou un retour sans sortie, sont ignorés', () => {
    const s = createEvents();
    assert.equal(recordReturn(s, 1000), false);
    recordLeave(s, 2000);
    assert.equal(recordLeave(s, 3000), false);
    assert.equal(pendingEvents(s), 1);
});

test('deux événements identiques très rapprochés sont fusionnés', () => {
    const s = createEvents();
    recordLeave(s, 10000);
    recordReturn(s, 10100);                         // retour immédiat : enregistré
    assert.equal(recordLeave(s, 10100 + GAP_MS - 1), true, 'un autre leave est possible (kind différent du dernier return)');
    const s2 = createEvents();
    recordLeave(s2, 10000);
    s2.away = false;                                 // simule un retour ailleurs
    assert.equal(recordLeave(s2, 10000 + GAP_MS - 1), false, 'même leave < GAP_MS : fusionné');
    assert.equal(recordLeave(s2, 10000 + GAP_MS + 1), true);
});

test('le lot envoyé est retiré seulement après confirmation, et dans la limite du lot', () => {
    const s = createEvents();
    for (let i = 0; i < 60; i++) { s.away = false; recordLeave(s, 100000 + i * 5000); }
    const b = takeEvents(s, 50);
    assert.equal(b.count, 50);
    assert.equal(pendingEvents(s), 60, 'rien n\'est retiré avant la confirmation');
    ackEvents(s, b);
    assert.equal(pendingEvents(s), 10);
    const b2 = takeEvents(s);
    assert.equal(b2.count, 10);
    ackEvents(s, b2);
    assert.equal(pendingEvents(s), 0);
});

test('un événement ajouté pendant l\'envoi n\'est pas perdu', () => {
    const s = createEvents();
    recordLeave(s, 1000);
    const b = takeEvents(s);
    recordReturn(s, 4000);                           // arrive après la prise du lot
    ackEvents(s, b);
    assert.deepEqual(s.pending.map((e) => e.k), ['return']);
});

test('sauvegarde et restauration (rechargement hors ligne) conservent l\'état', () => {
    const s = createEvents();
    recordLeave(s, 7000, 'vis');
    const r = restoreEvents(serializeEvents(s));
    assert.equal(r.away, true);
    assert.deepEqual(r.pending, s.pending);
    assert.equal(restoreEvents('pas du json').away, false);
    assert.equal(restoreEvents(null).pending.length, 0);
});

test('le suivi : onglet masqué puis visible', () => {
    const e = env();
    const s = createEvents();
    const tr = makeTracker(s, e);
    tr.hidden();
    e.advance(5000);
    tr.visible();
    assert.deepEqual(s.pending.map((x) => [x.k, x.ts, x.src]), [['leave', 1000, 'vis'], ['return', 6000, 'vis']]);
    assert.equal(e.changes, 2);
});

test('le suivi : une perte de focus brève (< 1 s) n\'est pas une sortie', () => {
    const e = env();
    const s = createEvents();
    const tr = makeTracker(s, e);
    tr.blur();
    e.advance(BLUR_DELAY_MS - 100);
    tr.focus(true);
    e.advance(5000);
    assert.equal(s.pending.length, 0);
    assert.equal(s.away, false);
});

test('le suivi : une perte de focus durable est une sortie, le retour du focus un retour', () => {
    const e = env();
    const s = createEvents();
    const tr = makeTracker(s, e);
    tr.blur();
    e.advance(BLUR_DELAY_MS + 50);
    assert.equal(s.away, true);
    assert.equal(s.pending[0].src, 'blur');
    e.advance(3000);
    tr.focus(true);
    assert.deepEqual(s.pending.map((x) => x.k), ['leave', 'return']);
});

test('le suivi : « masqué » annule un blur en attente (pas de double sortie)', () => {
    const e = env();
    const s = createEvents();
    const tr = makeTracker(s, e);
    tr.blur();
    tr.hidden();
    e.advance(5000);
    assert.deepEqual(s.pending.map((x) => x.k), ['leave']);
    assert.equal(s.pending[0].src, 'vis');
});

test('le suivi : un focus alors que la page est encore masquée ne ramène pas le candidat', () => {
    const e = env();
    const s = createEvents();
    const tr = makeTracker(s, e);
    tr.hidden();
    e.advance(2000);
    tr.focus(false);
    assert.equal(s.away, true);
    tr.visible();
    assert.equal(s.away, false);
});

test('rechargement de la page : la sortie « hide » est refermée au chargement', () => {
    const e = env();
    const s = createEvents();
    makeTracker(s, e).pagehide();
    const saved = serializeEvents(s);
    e.advance(2500);
    const s2 = restoreEvents(saved);
    makeTracker(s2, e).load();
    assert.deepEqual(s2.pending.map((x) => [x.k, x.src]), [['leave', 'hide'], ['return', 'load']]);
    assert.equal(s2.away, false);
});
