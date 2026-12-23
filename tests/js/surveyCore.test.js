import test from 'node:test';
import assert from 'node:assert/strict';
import { newToken, isToken, nextDelay, parseWords, toggleOption, createPending, markDirty, markSent, dirtyIds, mergeAnswers, hasAnswer, isTransientStatus } from '../../resources/js/surveyCore.js';
import { randomFillSync } from 'node:crypto';

const rb = (n) => randomFillSync(new Uint8Array(n));

test('le jeton d\'appareil est aléatoire, base64url et accepté par le serveur (22 à 64 caractères)', () => {
    const a = newToken(rb), b = newToken(rb);
    assert.notEqual(a, b);
    assert.ok(isToken(a));
    assert.match(a, /^[A-Za-z0-9_-]{32}$/);
    assert.ok(!isToken('court') && !isToken(null) && !isToken('a'.repeat(65)));
});

test('délai de relevé : suit le conseil du serveur avec ±20 % d\'aléa', () => {
    assert.equal(nextDelay({ hint: 5, rand: 0.5 }), 5000);
    assert.equal(nextDelay({ hint: 5, rand: 0 }), 4000);
    assert.equal(nextDelay({ hint: 5, rand: 1 }), 6000);
    assert.equal(nextDelay({ hint: undefined, rand: 0.5 }), 5000);   // sans conseil : 5 s
    assert.equal(nextDelay({ hint: 0.1, rand: 0.5 }), 2000);         // jamais plus vite que 2 s
    assert.equal(nextDelay({ hint: 999, rand: 0.5 }), 60000);
});

test('après des échecs, le client ralentit au lieu d\'insister (30 s au plus)', () => {
    const base = nextDelay({ hint: 5, rand: 0.5, failures: 0 });
    assert.ok(nextDelay({ hint: 5, rand: 0.5, failures: 1 }) > base);
    assert.equal(nextDelay({ hint: 5, rand: 0.5, failures: 10 }), 30000);
});

test('nuage de mots : 3 mots au plus, sans doublon, 40 caractères', () => {
    assert.deepEqual(parseWords('un, deux  trois quatre'), ['un', 'deux', 'trois']);
    assert.deepEqual(parseWords('Merci merci MERCI'), ['Merci']);
    assert.deepEqual(parseWords('  ,; '), []);
    assert.equal(parseWords('x'.repeat(100))[0].length, 40);
});

test('choix unique : remplace, et recliquer désélectionne', () => {
    assert.deepEqual(toggleOption([], 1, 'choix_unique'), [1]);
    assert.deepEqual(toggleOption([1], 2, 'choix_unique'), [2]);
    assert.deepEqual(toggleOption([2], 2, 'choix_unique'), []);
});

test('choix multiple : ajoute, retire, respecte le maximum, ne modifie pas le tableau d\'origine', () => {
    const cur = [1];
    assert.deepEqual(toggleOption(cur, 2, 'choix_multiple', 2), [1, 2]);
    assert.deepEqual(cur, [1]);
    assert.deepEqual(toggleOption([1, 2], 3, 'choix_multiple', 2), [1, 2]);   // maximum atteint
    assert.deepEqual(toggleOption([1, 2], 2, 'choix_multiple', 2), [1]);
    assert.deepEqual(toggleOption([1, 2, 3], 4, 'choix_multiple', null), [1, 2, 3, 4]);
});

test('une modification faite PENDANT un envoi n\'est pas effacée par l\'accusé de l\'envoi précédent', () => {
    const p = createPending();
    markDirty(p, 7, { v: 'a' });
    const sent = p.items[7].seq;
    markDirty(p, 7, { v: 'ab' });          // l'utilisateur continue de saisir
    markSent(p, 7, sent);                   // l'accusé du 1er envoi arrive
    assert.deepEqual(dirtyIds(p), [7]);     // la version « ab » reste à envoyer
    markSent(p, 7, p.items[7].seq);
    assert.deepEqual(dirtyIds(p), []);
});

test('la réponse du serveur n\'écrase jamais une saisie non envoyée', () => {
    const p = createPending();
    markDirty(p, 1, {});
    const local = { 1: { text: 'en cours' }, 2: { text: 'ancien' } };
    const server = { 1: { text: 'vieux serveur' }, 2: { text: 'nouveau serveur' }, 3: { text: 'autre appareil' } };
    assert.deepEqual(mergeAnswers(local, server, p), { 1: { text: 'en cours' }, 2: { text: 'nouveau serveur' }, 3: { text: 'autre appareil' } });
});

test('réponse présente selon le type de question', () => {
    assert.ok(hasAnswer({ type: 'choix_unique' }, { options: [3] }));
    assert.ok(!hasAnswer({ type: 'choix_multiple' }, { options: [] }));
    assert.ok(hasAnswer({ type: 'echelle' }, { number: 0 }) === true);
    assert.ok(!hasAnswer({ type: 'echelle' }, { number: null }));
    assert.ok(!hasAnswer({ type: 'texte' }, { text: '   ' }));
    assert.ok(hasAnswer({ type: 'nuage' }, { wordsText: 'bien, super' }));
    assert.ok(!hasAnswer({ type: 'texte' }, undefined));
});

test('une panne passagère du serveur ne fait jamais perdre une réponse, un refus métier est définitif', () => {
    for (const s of [500, 502, 503, 504, 429, 408]) assert.equal(isTransientStatus(s), true, String(s));
    for (const s of [200, 204, 404, 409, 422]) assert.equal(isTransientStatus(s), false, String(s));
});
