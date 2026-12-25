/**
 * New user dialog: the GRANT statements of the privilege presets.
 * @module views/_admin-grant-presets
 */

/** GRANT statements of a preset (all / read) on one database. */
export function grantSql(driver, preset, user, host, db) {
  if (!preset || !db) return [];
  if (driver === 'pgsql') {
    const qi = (s) => `"${String(s).replace(/"/g, '""')}"`;
    if (preset === 'all') {
      return [`GRANT ALL PRIVILEGES ON DATABASE ${qi(db)} TO ${qi(user)};`, `GRANT ALL PRIVILEGES ON SCHEMA public TO ${qi(user)};`,
        ...['TABLES', 'SEQUENCES', 'FUNCTIONS'].map((kind) => `GRANT ALL PRIVILEGES ON ALL ${kind} IN SCHEMA public TO ${qi(user)};`)];
    }
    return [`GRANT CONNECT ON DATABASE ${qi(db)} TO ${qi(user)};`, `GRANT USAGE ON SCHEMA public TO ${qi(user)};`, `GRANT SELECT ON ALL TABLES IN SCHEMA public TO ${qi(user)};`];
  }
  if (driver === 'sqlsrv') { // rights belong to the login's user in the database
    const qi = (s) => `[${String(s).replace(/]/g, ']]')}]`;
    const name = `N'${String(user).replace(/'/g, "''")}'`;
    return [
      `USE ${qi(db)};`,
      `IF DATABASE_PRINCIPAL_ID(${name}) IS NULL CREATE USER ${qi(user)} FOR LOGIN ${qi(user)};`,
      `ALTER ROLE ${preset === 'all' ? 'db_owner' : 'db_datareader'} ADD MEMBER ${qi(user)};`,
    ];
  }
  const ql = (s) => `'${String(s).replace(/\\/g, '\\\\').replace(/'/g, "''")}'`;
  const acct = `${ql(user)}@${ql(host || '%')}`;
  // the name is a pattern here: unescaped, `my_db` would also grant on "my1db"
  const ident = `\`${String(db).replace(/[\\_%]/g, '\\$&').replace(/`/g, '``')}\``;
  if (preset === 'all') return [`GRANT ALL PRIVILEGES ON ${ident}.* TO ${acct};`];
  return [`GRANT SELECT, SHOW VIEW ON ${ident}.* TO ${acct};`];
}
