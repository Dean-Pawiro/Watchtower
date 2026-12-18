// Subtitle files and which line shows when (client/src/lib/subtitles.js).
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { cueAt, parseSubtitles } from '../../client/src/lib/subtitles.js';

test('subtitles: SRT and WebVTT, without formatting tags', () => {
  const srt = '1\r\n00:00:01,500 --> 00:00:03,000\r\n{\\an8}<i>Hello</i>\r\nthere\r\n\r\n2\r\n01:00:00,000 --> 01:00:02,000\r\nLate\r\n';
  assert.deepEqual(parseSubtitles(srt), [
    { start: 1.5, end: 3, text: 'Hello\nthere' },
    { start: 3600, end: 3602, text: 'Late' },
  ]);
  assert.deepEqual(parseSubtitles('WEBVTT\n\n00:05.000 --> 00:06.250\nHi'), [{ start: 5, end: 6.25, text: 'Hi' }]);
});

test('subtitles: the right line at the right time', () => {
  const cues = [{ start: 1, end: 3, text: 'a' }, { start: 2, end: 2.5, text: 'b' }, { start: 10, end: 12, text: 'c' }];
  const at = (t) => cueAt(cues, t)?.text ?? null;
  assert.deepEqual([at(0), at(1), at(2.2), at(2.8), at(5), at(10), at(12)], [null, 'a', 'b', 'a', null, 'c', null]);
});
