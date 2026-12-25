// Run: npm test
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { PREVIEW_BYTES, guessEncoding, previewCsv } from './_import-csv.js';

const offered = ['UTF-8', 'SJIS-win', 'eucJP-win', 'GB18030', 'BIG-5', 'UHC', 'Windows-1250', 'Windows-1251', 'Windows-1252', 'Windows-1254', 'Windows-1255', 'Windows-1256', 'Windows-1258'].map((id) => ({ id }));
const latin1 = (s) => Uint8Array.from(s, (c) => c.charCodeAt(0));
const german = latin1('name;ort\nB\u00e4cker;K\u00e4stner\n');

test('Western text is not taken for Japanese', () => {
  for (const language of ['de', 'en', 'fr', 'id', 'hi']) assert.equal(guessEncoding(german, offered, language), 'Windows-1252', language);
});

test('the UI language decides what else a file may be', () => {
  const expected = { ja: 'SJIS-win', ru: 'Windows-1251', pl: 'Windows-1250', tr: 'Windows-1254', he: 'Windows-1255', ar: 'Windows-1256', ur: 'Windows-1256', vi: 'Windows-1258' };
  for (const [language, encoding] of Object.entries(expected)) assert.equal(guessEncoding(german, offered, language), encoding, language);
  assert.equal(guessEncoding(latin1('x\xe9\n'), offered, 'ja'), 'Windows-1252', 'not valid in any Japanese encoding');
  assert.equal(guessEncoding(new TextEncoder().encode('Bäcker'), offered, 'ja'), 'UTF-8');
});

test('a character cut off at the end of the preview does not change the encoding', () => {
  for (const shift of [0, 1, 2]) {
    const text = new TextEncoder().encode('x'.repeat(shift) + 'あ'.repeat(PREVIEW_BYTES / 3 + 1));
    assert.equal(guessEncoding(text.subarray(0, PREVIEW_BYTES), offered, 'ja'), 'UTF-8', `shift ${shift}`);
  }
  assert.equal(guessEncoding(latin1('caf\xe9'), offered, 'en'), 'Windows-1252', 'the end of a whole file cuts nothing off');
});

test('preview: "" is a record, a blank line is not (as on the server)', () => {
  const rows = (text) => previewCsv(latin1(text), { encoding: 'UTF-8', delimiter: 'auto', enclosure: '"' }).rows;
  assert.deepEqual(rows('note\n""\n\nx\n""'), [['note'], [''], ['x'], ['']]);
});
