/**
 * Errors of CREATE PROCEDURE / FUNCTION / TRIGGER / EVENT: the server counts the lines of the whole
 * statement, the editor shows only the body.
 * @module views/_routine-error
 */

/**
 * @param {string} message  of the server
 * @param {string} sql      failed statement
 * @param {string} body
 * @returns {number|null} line of the body (from 1); null when the error is not in the body
 */
export function bodyLine(message, sql, body) {
  const text = body.trimEnd();
  const start = text ? sql.indexOf(text) : -1;
  // MySQL: "... near 'x' at line 7", PostgreSQL: "LINE 7: ..."
  const line = [...message.matchAll(/\bat line (\d+)|^LINE (\d+):/gm)].pop();
  if (start < 0 || !line) return null;
  const n = Number(line[1] || line[2]) - (sql.slice(0, start).split('\n').length - 1);
  return n >= 1 && n <= text.split('\n').length ? n : null;
}
