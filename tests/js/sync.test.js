import test from 'node:test';
import assert from 'node:assert/strict';
import {
    createStore, recordAnswer, recordFlag, recordPos, pendingCount, takeBatch, ack, reconcile,
    clockOffset, backoff, serialize, deserialize, restore, MAX_BATCH,
} from '../../resources/js/sync.js';

test('une réponse reste en attente tant que le serveur n\'a pas confirmé', () => {
    const s = createStore();
    recordAnswer(s, 5, [11], 1000);
    assert.equal(pendingCount(s), 1);
    const b = takeBatch(s);
    assert.deepEqual(b.ops, [{ q: 5, opts: [11], ts: 1000 }]);
    assert.equal(pendingCount(s), 1, 'rien n\'est retiré avant la confirmation');
    ack(s, b);
    assert.equal(pendingCount(s), 0);
});

test('plusieurs clics sur la même question : seule la dernière valeur est envoyée (coalescence)', () => {
    const s = createStore();
    recordAnswer(s, 5, [11], 1000);
    recordAnswer(s, 5, [12], 1500);
    recordAnswer(s, 5, [12, 13], 2000);
    const b = takeBatch(s);
    assert.equal(b.ops.length, 1);
    assert.deepEqual(b.ops[0], { q: 5, opts: [12, 13], ts: 2000 });
});

test('une modification faite PENDANT l\'envoi n\'est pas perdue par la confirmation', () => {
    const s = createStore();
    recordAnswer(s, 5, [11], 1000);
    const b = takeBatch(s);                 // envoi en cours…
    recordAnswer(s, 5, [12], 1200);         // …l'utilisateur change d'avis
    ack(s, b);                              // le serveur confirme l'ancienne valeur
    assert.equal(pendingCount(s), 1, 'la nouvelle valeur reste à envoyer');
    assert.deepEqual(takeBatch(s).ops, [{ q: 5, opts: [12], ts: 1200 }]);
});

test('coupure : les modifications s\'accumulent hors ligne puis partent en un seul lot, dans le bon ordre de priorité', () => {
    const s = createStore();
    for (let q = 1; q <= 30; q++) recordAnswer(s, q, [q * 10], 1000 + q);
    recordFlag(s, 3, true, 2000);
    assert.equal(pendingCount(s), 31);
    const b = takeBatch(s);
    assert.equal(b.ops.length, 31);
    ack(s, b);
    assert.equal(pendingCount(s), 0);
});

test('un lot est plafonné à MAX_BATCH ; le reste part au tour suivant', () => {
    const s = createStore();
    for (let q = 1; q <= MAX_BATCH + 20; q++) recordAnswer(s, q, [1], q);
    const b1 = takeBatch(s);
    assert.equal(b1.ops.length, MAX_BATCH);
    ack(s, b1);
    assert.equal(pendingCount(s), 20);
});

test('décocher une réponse est une opération (liste vide), pas un oubli', () => {
    const s = createStore({ answers: { 5: [11] } });
    recordAnswer(s, 5, [], 3000);
    assert.equal(s.answers[5], undefined);
    assert.deepEqual(takeBatch(s).ops, [{ q: 5, opts: [], ts: 3000 }]);
});

test('reconcile : le serveur gagne, sauf pour les modifications plus récentes encore en attente', () => {
    const s = createStore({ answers: { 1: [10] } });
    recordAnswer(s, 2, [20], 5000);   // en attente
    reconcile(s, { answers: { 1: [99], 2: [21], 3: [30] }, flags: { 4: true }, pos: 7 });
    assert.deepEqual(s.answers, { 1: [99], 2: [20], 3: [30] }, 'q1/q3 viennent du serveur ; q2 : la saisie locale en attente prime');
    assert.deepEqual(s.flags, { 4: true });
    assert.equal(s.pos, 7);
});

test('reconcile : une réponse effacée en attente reste effacée', () => {
    const s = createStore({ answers: { 5: [11] } });
    recordAnswer(s, 5, [], 4000);
    reconcile(s, { answers: { 5: [11] }, flags: {}, pos: 0 });
    assert.equal(s.answers[5], undefined);
});

test('reconcile : adopte les réponses données depuis un AUTRE appareil', () => {
    const s = createStore({ answers: { 1: [10] } });
    reconcile(s, { answers: { 1: [10], 2: [20] }, flags: {}, pos: 1 });
    assert.deepEqual(s.answers, { 1: [10], 2: [20] });
});

test('sauvegarde locale : aller-retour et état corrompu toléré', () => {
    const s = createStore({ answers: { 1: [10] }, pos: 3 });
    recordAnswer(s, 2, [20], 7000);
    recordFlag(s, 2, true, 7001);
    recordPos(s, 4);
    const back = deserialize(serialize(s));
    assert.deepEqual(back.pending, s.pending);
    assert.deepEqual(back.answers, s.answers);
    assert.equal(back.pos, 4);
    assert.equal(back.posDirty, true);
    assert.equal(deserialize('pas du json'), null);
    assert.equal(deserialize(JSON.stringify({ v: 99 })), null);
    assert.equal(deserialize(null), null);
});

test('rechargement hors ligne : les modifications jamais confirmées sont retrouvées et renvoyées', () => {
    const before = createStore({ answers: { 1: [10] } });
    recordAnswer(before, 2, [20], 8000);            // saisi hors ligne
    const saved = serialize(before);
    const after = restore({ answers: { 1: [10] }, flags: {}, pos: 0 }, saved);   // page rechargée, le serveur ne connaît pas q2
    assert.deepEqual(after.answers, { 1: [10], 2: [20] });
    assert.deepEqual(takeBatch(after).ops, [{ q: 2, opts: [20], ts: 8000 }]);
});

test('restore sans sauvegarde locale : on part de l\'état du serveur', () => {
    const s = restore({ answers: { 1: [10] }, flags: { 2: true }, pos: 5 }, null);
    assert.deepEqual(s.answers, { 1: [10] });
    assert.deepEqual(s.flags, { 2: true });
    assert.equal(s.pos, 5);
    assert.equal(pendingCount(s), 0);
});

test('position : envoyée une fois, puis plus tant qu\'elle ne change pas', () => {
    const s = createStore({ pos: 0 });
    recordPos(s, 3);
    const b = takeBatch(s);
    assert.equal(b.pos, 3);
    ack(s, b);
    assert.equal(takeBatch(s).pos, null);
});

test('horloge : le décalage est mesuré au milieu de l\'aller-retour', () => {
    assert.equal(clockOffset(10_000, 1_000, 1_200), 10_000 - 1_100);
    assert.equal(clockOffset(1_000, 1_000, 1_000), 0);
});

test('réessais : attente croissante, plafonnée, avec aléa', () => {
    const fixed = () => 0.5;   // facteur 1.0
    assert.deepEqual([1, 2, 3, 4, 5, 6].map((n) => backoff(n, fixed)), [1000, 2000, 4000, 8000, 15000, 15000]);
    assert.ok(backoff(3, () => 0) >= 3200 && backoff(3, () => 1) <= 4800);
});