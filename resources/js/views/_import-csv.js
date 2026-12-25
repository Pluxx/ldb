/**
 * CSV side of the import view without DOM: text encoding and delimiter detection, a small parser
 * for the preview of the first rows and the default file column → table column mapping.
 * @module views/_import-csv
 */
/** Bytes of the file read for the preview. */
export const PREVIEW_BYTES = 256 * 1024;
export const PREVIEW_ROWS = 10;
const DELIMS = [',', ';', '\t', '|'];

/** Backend encoding id → WHATWG TextDecoder label. */
const DECODER = {
  'UTF-8': 'utf-8', 'UTF-16': 'utf-16le', 'UTF-16LE': 'utf-16le', 'UTF-16BE': 'utf-16be',
  'SJIS-win': 'shift_jis', 'eucJP-win': 'euc-jp', GB18030: 'gb18030', 'BIG-5': 'big5',
  'EUC-KR': 'euc-kr', UHC: 'euc-kr', 'ISO-8859-1': 'windows-1252', 'ISO-8859-9': 'windows-1254', 'ISO-8859-11': 'windows-874',
};
const decoderLabel = (id) => DECODER[id] || String(id).toLowerCase();

/**
 * Encodings to try (in order) when a file is not valid UTF-8, by UI locale; else Windows-1252. Only
 * the multibyte ones can be ruled out by a file, and they often accept Western text: "ck" after an
 * umlaut is a valid Shift_JIS character.
 */
const GUESS = {
  ja: ['SJIS-win', 'eucJP-win'], 'zh-CN': ['GB18030'], 'zh-TW': ['BIG-5'], ko: ['UHC'], ru: ['Windows-1251'],
  vi: ['Windows-1258'], ar: ['Windows-1256'], ur: ['Windows-1256'], he: ['Windows-1255'], pl: ['Windows-1250'], tr: ['Windows-1254'],
};

/** @param {boolean} [strict]  null when a byte is not valid; a character cut off by the end of the preview is */
function decode(bytes, enc, strict = false) {
  try { return new TextDecoder(decoderLabel(enc), { fatal: strict }).decode(bytes, { stream: strict && bytes.length === PREVIEW_BYTES }); } catch { return null; }
}

/**
 * Guess the encoding of a file from its first bytes: byte order mark, valid UTF-8, then the
 * usual legacy encodings of the UI locale.
 * @param {Uint8Array} bytes
 * @param {{id: string}[]} encodings  offered by the server
 * @param {string} language  UI locale
 * @returns {string|null} encoding id; null when nothing fits
 */
export function guessEncoding(bytes, encodings, language) {
  const offered = (id) => encodings.some((e) => e.id === id);
  if (bytes[0] === 0xff && bytes[1] === 0xfe) return offered('UTF-16LE') ? 'UTF-16LE' : 'UTF-16';
  if (bytes[0] === 0xfe && bytes[1] === 0xff) return 'UTF-16BE';
  if (decode(bytes, 'UTF-8', true) !== null) return 'UTF-8';
  const order = [...(GUESS[language] || []), 'Windows-1252'];
  return order.find((id) => offered(id) && decode(bytes, id, true) !== null) || null;
}

/** Count delimiter candidates outside quotes over the first lines and pick the most consistent one. */
function detectDelimiter(text, enclosure = '"') {
  const lines = [];
  let cur = '';
  let q = false;
  for (let i = 0; i < text.length && lines.length < 20; i++) {
    const c = text[i];
    if (c === enclosure) q = !q;
    if (!q && (c === '\n' || c === '\r')) { if (cur) lines.push(cur); cur = ''; continue; }
    cur += c;
  }
  if (cur && lines.length < 2) lines.push(cur);
  let best = ',';
  let bestScore = 0;
  for (const d of DELIMS) {
    const counts = lines.map((l) => {
      let n = 0;
      let inq = false;
      for (const c of l) { if (c === enclosure) inq = !inq; else if (!inq && c === d) n++; }
      return n;
    });
    if (!counts.length || !counts[0]) continue;
    const consistent = counts.filter((n) => n === counts[0]).length / counts.length;
    const score = consistent * 100 + counts[0];
    if (score > bestScore) { bestScore = score; best = d; }
  }
  return best;
}

/** Minimal RFC 4180 parser for the preview; drops blank lines and, when `partial`, an incomplete last record. */
function parseCsv(text, delim, enclosure, maxRecords, partial) {
  const out = [];
  let row = [];
  let field = '';
  let q = false;
  let quoted = false; // a line with only "" is a record, a blank line is not
  let i = 0;
  const enc = enclosure || '"';
  for (; i < text.length && out.length < maxRecords; i++) {
    const c = text[i];
    if (q) {
      if (c === enc) {
        if (text[i + 1] === enc) { field += enc; i++; } else q = false;
      } else field += c;
    } else if (c === enc && field === '') { q = true; quoted = true; }
    else if (c === delim) { row.push(field); field = ''; }
    else if (c === '\n' || c === '\r') {
      if (c === '\r' && text[i + 1] === '\n') i++;
      row.push(field); field = '';
      if (row.length > 1 || row[0] !== '' || quoted) out.push(row);
      row = [];
      quoted = false;
    } else field += c;
  }
  if (out.length < maxRecords && !partial && (field !== '' || row.length || quoted)) { row.push(field); out.push(row); }
  return out;
}

/**
 * First rows of a CSV file.
 * @param {Uint8Array} bytes
 * @param {{encoding: string, delimiter: string, enclosure: string}} o  delimiter: a character or "auto"
 * @returns {{rows: string[][], delim: string}|null} null: this browser can't decode the encoding
 */
export function previewCsv(bytes, { encoding, delimiter, enclosure }) {
  const text = decode(bytes, encoding);
  if (text === null) return null;
  const clean = text.replace(/^\uFEFF/, '');
  const delim = delimiter === 'auto' ? detectDelimiter(clean, enclosure) : delimiter;
  return { rows: parseCsv(clean, delim, enclosure, PREVIEW_ROWS + 1, bytes.length >= PREVIEW_BYTES), delim };
}

/**
 * Default mapping: header names (case-insensitive) or position.
 * @param {string[][]} rows  preview rows, including the header row
 * @param {string[]} tableCols
 * @param {boolean} header
 * @returns {string[]} per file column the table column, '' = skip
 */
export function defaultMapping(rows, tableCols, header) {
  const width = rows.reduce((m, r) => Math.max(m, r.length), 0);
  const lower = new Map(tableCols.map((n) => [n.toLowerCase(), n]));
  return Array.from({ length: width }, (_, i) => {
    if (header) return lower.get(String(rows[0]?.[i] ?? '').trim().toLowerCase()) || '';
    return tableCols[i] || '';
  });
}
