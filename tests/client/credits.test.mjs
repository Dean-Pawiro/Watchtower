// When the next-episode countdown may start at the credits (client/src/lib/credits.js).
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { creditsSkip, creditsStart } from '../../client/src/lib/credits.js';

const outro = (start, end = null) => [{ kind: 'intro', start: 60, end: 120 }, { kind: 'outro', start, end }];

test('credits: start there when they run to the end', () => {
  assert.equal(creditsStart(outro(2400), 2600), 2400);
  assert.equal(creditsStart(outro(1300, 1390), 1420), 1300); // anime: a 30 s preview follows
});

test('credits: unknown without times or a length', () => {
  assert.equal(creditsStart([], 2600), null);
  assert.equal(creditsStart(outro(2400), 0), null);
  assert.equal(creditsStart(outro(2400), undefined), null);
});

test('credits: never cut off a scene after them', () => {
  assert.equal(creditsStart(outro(2400, 2500), 2600), null);
});

test('credits skip: next episode when they run to the end', () => {
  assert.deepEqual(creditsSkip(outro(2400), 2600), { start: 2400, to: null });
  assert.deepEqual(creditsSkip(outro(1300, 1390), 1420), { start: 1300, to: null }); // preview counts as the end
});

test('credits skip: jump to the scene after them', () => {
  assert.deepEqual(creditsSkip(outro(2400, 2500), 2600), { start: 2400, to: 2500 });
});

test('credits skip: nothing without usable times', () => {
  assert.equal(creditsSkip([], 2600), null);
  assert.equal(creditsSkip(outro(2400, 2500), 0), null);
  assert.equal(creditsSkip(outro(100, 190), 2600), null); // opening credits
  assert.equal(creditsSkip(outro(2700), 2600), null); // past the end
});

test('credits: ignore times that cannot be right', () => {
  assert.equal(creditsStart(outro(100), 2600), null); // opening credits
  assert.equal(creditsStart(outro(2700), 2600), null); // past the end
});
