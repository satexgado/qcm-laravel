import test from 'node:test';
import assert from 'node:assert/strict';
import { makeGate, undoFor } from '../../resources/js/guard.js';
import { createStore, recordAnswer, takeBatch } from '../../resources/js/sync.js';

test('la porte anti double tap refuse les appels rapprochés puis réautorise', () => {
    let t = 1000;
    const gate = makeGate(400, () => t);
    assert.equal(gate(), true);
    t = 1200; assert.equal(gate(), false);   // double tap
    t = 1399; assert.equal(gate(), false);
    t = 1400; assert.equal(gate(), true);     // assez d'écart
    t = 1500; assert.equal(gate(), false);
});

test('undoFor : seulement quand une réponse existante change', () => {
    assert.equal(undoFor(1, [], [5]), null);                       // première réponse : rien à annuler
    assert.equal(undoFor(1, undefined, [5]), null);
    assert.equal(undoFor(1, [5], [5]), null);                      // identique
    assert.equal(undoFor(1, [5, 6], [6, 5]), null);                // même ensemble, autre ordre
    assert.deepEqual(undoFor(1, [5], [7]), { q: 1, prev: [5] });   // choix unique modifié
    assert.deepEqual(undoFor(2, [5, 6], [5]), { q: 2, prev: [5, 6] }); // choix multiple décoché
    assert.deepEqual(undoFor(2, [5], []), { q: 2, prev: [5] });    // dernière case décochée
});

test('annuler = ré-enregistrer l\'ancienne réponse avec un horodatage plus récent (elle l\'emporte)', () => {
    const s = createStore();
    recordAnswer(s, 1, [5], 1000);   // réponse initiale
    recordAnswer(s, 1, [7], 2000);   // tap involontaire
    recordAnswer(s, 1, [5], 3000);   // annulation
    assert.deepEqual(s.answers[1], [5]);
    const b = takeBatch(s);
    assert.deepEqual(b.ops, [{ q: 1, opts: [5], ts: 3000 }]);
});
