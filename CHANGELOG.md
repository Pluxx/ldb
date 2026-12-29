# Changelog

All notable changes to LDB are documented here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## [Unreleased]

### Security
- **Two-factor authentication** could be skipped by writing the user name differently: `'root'` in quotes on MySQL and MariaDB, other case or trailing blanks on SQL Server, a name over 63 bytes on PostgreSQL. All spellings now count as one login.
- **Read-only connections:** the check reads numbers, names and comments of MySQL as the server does, and refuses more statements and functions that write.
- **Private folders** for sessions, attempts and two-factor records are checked more strictly, and `bin/setup` protects a new `data_dir` with an `.htaccess`.
- **`only_presets`** also applies to SQLite, which then needs a preset.
- **Privileges** can only be changed with the fingerprint of the previewed plan.
- **Markdown export:** `<` is escaped, so that data cannot add HTML to the page.
- **CSV export:** cells that start with a line feed are neutralised, too.

### Added
- `import_max_unpacked` (4 GiB): limit for the unpacked size of compressed import files.

### Fixed
- **Renaming a MySQL or MariaDB database** deleted triggers, events and routines that the account was not allowed to see. The old database now stays when some may be hidden, and the result says so.
- **Changing a SQLite table** deleted its triggers if they were created with the table name in another case.
- **Import:** damaged or incomplete archives were imported up to the damage and reported as complete, and only the first part of some `.bz2` files was read. Files in another encoding than the chosen one lost characters or all rows after the first wrong one. Both are now refused before anything changes.
- **Import into tables without transactions** (MyISAM) could insert rows twice, store wrong values as `0` and report too few rows.
- **SQL import:** errors after the first result of a procedure were hidden.
- **Saving a routine, trigger or event** that fails restores the original with its `sql_mode`; accounts that cannot set the definer keep the object, too.
- **Editing rows in MyISAM tables:** a failed batch no longer claims that all changes were undone.
- **Computed columns on SQL Server:** changes of `PERSISTED` and of NULL / NOT NULL were ignored.
- **Leaving a running import** asks first.
- **XML export** keeps carriage returns.

## [0.2.0] - 2026-12-25

This release closes several security holes, see **Security**. Please upgrade, above all if you use SQLite or read-only connections to PostgreSQL or SQL Server.

### Added
- **Installer:** `ldb-installer.php`, one file that contains the whole release. Upload it, open it in the browser and choose the database servers; it also upgrades an existing copy and keeps its configuration. A code from a file on the server protects it, and it deletes itself afterwards. It also runs on the command line.
- **Setup:** `bin/setup` can set up SQLite (folder and password hash).
- Imports up to 64 MB work without changing `php.ini` where the server reads `public/.user.ini` or `public/.htaccess` (PHP's default is 2 MB).
- **DDEV:** optional SQL Server 2022 with `ddev sqlserver on|off` (pdo_sqlsrv and pdo_dblib in the web image, preset, integration tests); SQL Server integration tests now cover statistics, insights, cancel, settings, import/export and privileges.
- **DDEV environment** (`ddev start`, `ddev ldb-test`) with MariaDB, MySQL, PostgreSQL and SQLite demo databases; `LDB_CONFIG_FILE` selects the config file.
- **Browse:** show/hide columns (remembered per table), record view with previous/next and keyboard navigation, auto-refresh (5/15/30/60 s, pauses while editing or hidden), a **Stop** button for slow pages and counts, and statistics for selected cells (count, sum, average, min, max).
- **Copy:** a column as an `IN (…)` list; INSERT copies use each engine's quoting.
- **Table Statistics tab:** health panel (sizes, reclaimable space, dead rows, auto-increment headroom, last analyze/vacuum, missing primary key) and a column profile (NULL share, distinct values, min/max/average, top 10 values, histograms); large tables are sampled (`stats_sample_rows`) and runs can be stopped.
- **Database insights:** size breakdown per table (data, indexes, free space), growth tracking with daily snapshots kept in the browser, and index health (duplicate, redundant and unused indexes, tables without primary key, foreign keys without index) with copyable DROP statements.
- **Navigation:** recent and pinned tables in the sidebar and the command palette.
- **SQL editor:** every result set has its own export menu; history records duration and rows and shows run count, average and p95 per statement.
- **Direct login for control panels** (`signon.php`): a panel page posts the database credentials from an allowed origin; off by default, origin-checked, same checks and rate limit as the login form, two-factor step kept. Optional `frame_ancestors` for embedding.
- **Easy configuration:** `bin/setup` wizard (`--check`, `--print-secret`, `--defaults`), `LDB_<OPTION>` environment overrides, validation with "did you mean" hints, and a regrouped `config.sample.php`.
- **PHP 8.5:** supported and tested in CI; the driver-specific PDO constants that PHP 8.5 deprecates are no longer used.
- **Coding style:** the PHP code follows PER-CS 2.0, enforced with PHP-CS-Fixer in CI (`composer cs`, `composer cs-fix`).
- **Environment tags:** presets can set `'env' => 'production' | 'staging' | 'development' | 'test'`; LDB shows a coloured badge, a stripe at the top of the window and a tab-title prefix for such connections.
- **Browser tests:** a Playwright suite (`npm run test:e2e`, desktop, mobile and right-to-left projects, axe accessibility checks) that runs against DDEV or the docker compose stack, each spec in its own throw-away database, and an `e2e` CI job; [TESTING.md](TESTING.md) describes every test layer and what a new feature must add.

- **SQL suggestions** follow the position in the statement: tables after `FROM` / `JOIN` / `INTO`, columns of the tables in use elsewhere; aliases, CTE names, `schema.table` and comma joins are understood, columns shared by several tables are offered qualified (`u.id`), names match in the middle (`email` finds `user_email`), and names that need quotes get them.
- **Tab completes** the word before the cursor even when the suggestion list is closed, and indents when there is nothing to complete.
- **Browse:** the context menu of a cell filters by its value (`status = paid`, `status != paid`).
- **SQL editor:** results can be downloaded as CSV.
- **Browse:** go from a row to the rows of other tables that refer to it (context menu).
- **Browse:** set one value in all selected rows.
- **Browse:** saved filters per table, kept in the browser.
- **Browse:** copy rows as SQL `UPDATE` or as a `WHERE` condition; column comments in the header.
- **SQL editor:** variables (`:customer`) are asked for before a query runs.
- **SQL editor:** join conditions from the foreign keys are suggested after `ON`.
- **SQL editor:** the browser tab title shows when a query in a background tab is done.
- **F1** shows the most important keyboard shortcuts.

### Changed
- **After the update everyone has to log in once more**, because sessions only accept the encryption key LDB created for them.
- **Moving a table** uses the server's own command and keeps indexes, constraints and foreign keys. MySQL and MariaDB refuse to move tables with triggers. **Copying a table** keeps its foreign keys, on SQL Server also indexes, checks and computed columns, and lists beforehand what cannot be copied.
- **CSV import** with "Empty the table first" asks first and replaces all rows or none (except MySQL and MariaDB tables without transactions).
- SQL exports of a whole database include routines, triggers and events by default, and the page says so. Export file names use the local time.
- **Dropping a user** removes the account's privileges or database users in all databases (PostgreSQL, SQL Server) and is refused while it owns objects or passed privileges on. Previews of revoked privileges name every other account that loses them, and changes are refused if the privileges changed after the preview.
- SQL editor: the Run button says whether it runs everything or the selection. Tabs are kept per server, and a closed tab can be brought back. The question before risky statements covers `GO` batches, `WITH`, `EXPLAIN ANALYZE` and comments that MySQL runs. Query results with renamed columns can no longer be edited.
- Schema comparison names what it cannot compare instead of reporting no differences, and destructive changes are not ticked at first.
- Logging in with a new SQLite file name creates the file, as documented (`.sqlite`, `.sqlite3`, `.db`, `.db3`). A port that is not valid is refused instead of replaced by the default port.
- MySQL before 8.0.13 gives a clear message when a default value is an expression. `bin/setup` checks its input.
- PostgreSQL and SQLite dumps contain triggers only with "Include routines, triggers and events", as on the other servers.
- CSV exports mark binary cells with `base64:`. The CSV import removes the apostrophe that protects cells starting with `=`, `+`, `-` or `@` from being run as formulas.
- **Login:** the first server of the configuration is chosen on the first visit. When a login fails, the page says in plain words whether the server does not answer or the user name or password is wrong.
- A new database opens after it was created. Questions about destructive actions start on "Cancel". The insert form shows the default values of lists and dates.
- **Build:** the mock API for UI work without PHP (`?mock=1`) is only in the development build (`npm run dev`), no longer in releases.
- Smaller downloads: only the selected language is loaded (the other 19 languages also fetched the English texts, about 110 KB), and the login status is requested at the same time. The command palette is loaded when it is first needed, and unused CSS is gone.
- SQL editor: labels make way before the toolbar wraps onto a second row. Column headers and the Search tab shorten the type before the column name.
- System databases (`mysql`, `information_schema`, `master` …) no longer offer "Drop database".
- **New logo:** an L that holds two records on a rounded dark blue square, in the sidebar, on the login page and as the browser tab icon.
- **New design, shared with the hosting panel BulwarkCP:** quiet white sheets on a grey page (dark grey in the dark theme), rounded corners, near-black buttons and links, and colour only where something needs attention. States that are fine show a green sign and a grey word. New light and dark palettes, also for SQL highlighting, charts, the ER diagram (including its SVG/PNG export), the installer and the sign-on error page; drawn check boxes and radio buttons, and outlined buttons for destructive actions.
- **Sidebar:** always dark and as high as the window, with the logo and the version at its top. **Toggle sidebar** closes it to a narrow rail with a search button; the choice and the width are remembered.
- **Fonts:** Noto Sans and Noto Sans Mono from your own server (45 KB for English; other scripts load only when a page shows them), so LDB looks the same on every system. Vietnamese, Hebrew, Hindi, Bengali, Chinese, Japanese and Korean keep the system fonts.
- **Accessibility:** WCAG 2.2 AA on every screen in both themes. Text contrast is at least 4.5:1 and control edges at least 3:1; there is one solid focus ring; links are underlined; wide tables scroll with the keyboard; "more contrast" and forced-colours settings are respected. Errors and toasts with an action stay until closed.
- ER diagram: screen readers can read the columns of a table, and tables outside the highlighted relations stay readable instead of fading out.
- Column widths can be set without dragging: click a column edge (or use the header's context menu) to fit the content, or press Shift+Left/Right on a column header. A click on the sidebar edge or the SQL editor divider steps through sizes, and **Move table…** in the ER diagram places a table with a click.
- **Motion:** menus grow out of their button, dialogs and toasts spring in and out, the mark of the current tab, choice and sidebar row glides to its new place, and a new theme fades over the whole page. Loading placeholders appear only when loading takes noticeable time. The data grid and the SQL editor stay without animation. Everything follows "reduce motion" of the system; **Animations** in the theme menu overrides it.
- Faster input: the SQL editor updates only changed lines (long scripts), the data grid reuses rows while scrolling and selecting, and view code is loaded when a link is hovered or focused.
- Paging in Browse starts at the first row of the new page. On touch screens, opening the sidebar no longer raises the keyboard.
- Browse toolbar collapses secondary buttons to icons when labels don't fit (long translations), keeping the search field usable; a "Sorted by … (hidden)" chip shows a sort on a hidden column.
- Record view shows the absolute row number and continues on the previous/next page.
- SQL editor: one export menu per result set (set 1 also has "Export result…").
- Sidebar table menu includes Search and Statistics; the palette shows the pin hint only for pinnable items.
- Toasts no longer cover the pager or the pending-changes bar.

### Security
- **Exporting an SQL query or a filtered table** ran whatever it was given: a `DELETE` changed data, and on read-only SQL Server connections the filter could be used to change the database. Exports now take one reading statement, in a read-only session on every connection.
- **"Explain" could change data:** PostgreSQL really ran a statement that starts with `ANALYZE`, and on MariaDB functions called for the plan could write. Explain now takes one statement and never keeps a change.
- **Two-factor authentication** could be skipped with a dot after the host name where hosts can be typed freely. `twofa_required` also works for SQLite presets, and an abandoned code step no longer comes back after another login.
- **Privileges:** "New user" on PostgreSQL gave the rights in the connected database instead of the chosen one, and `_` or `%` in a database name matched other databases on MySQL and MariaDB. Revoking reported success on PostgreSQL and SQL Server although a privilege granted by another account stayed.
- **Read-only SQL Server connections:** a second statement could follow the first without a semicolon in ways the check did not see, for example `SELECT 1DELETE FROM t` or after a no-break space, and change data. The check now reads T-SQL as SQL Server does. SQL Server has no read-only mode of its own, so this check is the only protection there; a database account with read rights only remains the safe choice.
- **Read-only connections:** `NEXT VALUE FOR`, PostgreSQL replication slots, statistics resets, notifications and similar functions for administrators are refused, too.
- **SQLite:** a statement that starts with a byte order mark could bypass the block on `ATTACH` and `VACUUM INTO`. Anyone who could log in to SQLite could so write files outside `sqlite_paths`, for example a PHP file in the web root.
- **Read-only PostgreSQL connections:** function names written as `U&"…"` with escapes were not recognised, so `set_config()` could switch off the read-only mode of the session. Such identifiers are now refused, and more locking and `dblink` functions are blocked.
- **Login rate limit:** a successful login only forgives failed attempts at the same login. Before, anyone with an account of their own could reset the limit between guesses at other accounts. Attempts count before they are checked, so parallel requests cannot exceed the limit; this also applies to two-factor codes.
- Uploaded imports are stored so that other users of the server cannot read them, and temporary import and export files are also deleted when the request is aborted.
- Direct login always asks for the two-factor code (and the `twofa_required` setup); there is no option to skip it. Failed direct logins share the login form's rate limit.
- Login rate limiting no longer puts all IPv4 clients into one bucket behind dual-stack servers (`::ffff:a.b.c.d`).
- Config warning markers live in a private directory (no symlink following in the shared temp directory).
- `bin/setup` writes the config atomically with mode 0640 and does not print generated secrets.
- Copy as SQL (PostgreSQL) writes `E''` strings for values with backslashes.
- The configuration error page shows no details to visitors; they go to the error log and `bin/setup --check`.

### Fixed
- **Editing a query result** wrote to the database selected at that moment instead of the one the query ran in.
- **SQL editor, all or nothing:** errors after the 100th result of a statement were lost and the changes kept; they are now reported and rolled back. "Stop on error" works inside SQL Server batches. Dry runs refuse MySQL and MariaDB statements that cannot be undone, such as `EXECUTE` and changes to the structure inside `IF` or loops, and warn again about tables without transactions.
- **SQL editor:** tabs no longer overwrite each other after a reload or in two windows. "Format" keeps the meaning of the SQL and of text typed meanwhile. PostgreSQL `?` operators, `GO 5`, nested comments and `/*M! … */` work; a script with only comments no longer hangs. Texts computed from long MySQL and MariaDB columns are no longer shown as binary.
- **Nothing typed is lost without a question:** leaving with changes to the structure, a new table or privileges asks first. After an expired session you return to the same page; with unsaved input you log in again in a dialog.
- Back and Forward work again on Browse pages. Long pages no longer scroll the whole application away.
- Logging in in one tab no longer breaks or logs out the others. Passwords and file names that are not UTF-8 work. SSO opens SQLite files correctly and accepts the preset id "0".
- **MySQL and MariaDB copies and dumps:** rows with id 0 keep it, zero dates are accepted, and routines, triggers and events keep their `sql_mode`. Dumped triggers and views belong to the database they are imported into.
- **Dumps:** referenced tables come first; "Add IF NOT EXISTS" works on SQL Server and allows a second import on PostgreSQL and SQLite. SQL Server dumps create the schema, keep disabled triggers and constraints, `SPARSE` columns and columnstore indexes, and name what is missing. PostgreSQL dumps keep index comments and disabled triggers.
- **Import:** a corrected file can be chosen again, the encoding is guessed from the language, the delimiter is found in `.gz` files, and failed statements are not counted as run. A failed compressed export shows the error. Another CSV file selects the table named like it, and the preview follows the NULL marker. Export uses the query as it is in the field.
- **SQLite:** changing a table keeps its constraints, indexes, triggers, comments and `AUTOINCREMENT` counter as written; truncating no longer deletes rows of other tables. On PHP before 8.1 tables show, edit and export decimal numbers with all digits.
- **Structure:** changing a column keeps display width, precision and other type details. A failed change is undone completely; on MySQL and MariaDB LDB shows what stayed. Several related tables can be dropped, emptied or truncated together. In a new table on phones the primary key can be chosen. Staged indexes, foreign keys and positions follow a renamed column, a new foreign key can no longer get the columns of the table chosen before, and links to other schemas or databases open the right table.
- **Routines and triggers:** saving keeps the properties the form does not show, the order of MySQL and MariaDB triggers, PostgreSQL settings such as `work_mem=4MB`, and spaces in `ENUM` values. Defaults are checked by the rules of the server. Binary arguments (SQL Server) and variadic functions (PostgreSQL) can be run, and errors name the line of the body. "Copy as SQL" gives a script that replaces the existing object, and Ctrl+S no longer opens a review behind another dialog.
- **Schema comparison:** an object whose source cannot be read is no longer dropped. Scripts have the right order for linked tables, functions and views, recreate PostgreSQL routines whose result or arguments change, and leave text that looks like the database name alone. Selecting other changes removes the generated script, so an outdated one can no longer be applied.
- **Privileges:** changing table privileges keeps column privileges and SQL Server `DENY` on columns; granting lifts an existing `DENY`; copies keep wildcard databases and list what is not copied; MariaDB roles show only their own privileges; no account stays behind when a grant fails. PostgreSQL sequences can be granted to accounts without any right on them, and anonymous MySQL and MariaDB accounts can be viewed, changed and dropped.
- **PostgreSQL:** searching text arrays, dropping foreign tables, ICU collations for new databases, virtual generated columns, and decimal numbers on PostgreSQL 11 work. Index health no longer takes different indexes for duplicates.
- **SQL Server:** column changes are applied completely or not at all; the grants list shows the target of every permission; with `pdo_dblib`, dates and times and the messages of failed inserts are right. "Hide sleeping" and the mark for long queries work in the process list.
- **Statistics and monitor:** small PostgreSQL tables no longer show 0 rows, rates start anew after a pause, and a growth history belongs to one schema only. Index health no longer suggests dropping a UNIQUE constraint in favour of a clustered index.
- **Row form:** Esc, Back or a link asks before it drops what was typed. Clearing a number or date writes NULL if the column allows it, and types with a time zone accept an offset.
- **Browse:** pending changes cannot be applied twice, and edits made while the preview loads are included. New rows can be removed in tables without a key. A new filter, sort or search starts at the first row. A page you left no longer interrupts the next one.
- **Sidebar:** switching the server removes the rows of the other one at once, and PostgreSQL functions without parameters are opened and dropped correctly next to others of the same name.
- Copying new rows as INSERT leaves out columns with a default, and downloaded TSV files are protected against spreadsheet formulas.
- Database page: "Empty" and "Optimize" leave out selected views; on PostgreSQL, emptying a view could delete the rows of its table. The settings of SQL Server system databases offer no changes.
- Login page: when another tab has logged in meanwhile, reloading opens the page that was asked for, not the server overview.
- SQL Server: structure changes that include a computed column are undone completely when one of them fails.
- **Editing query results:** results are only editable when their rows come from the table the grid writes to. Temporary tables, `USE`, `search_path`, a schema named like the database and, on SQL Server, a selected schema other than the login's default are recognised.
- SQL editor: MariaDB `FOR` loops no longer crash atomic mode and dry run, and on SQL Server "stop on error" also works for a batch that starts with a procedure call.
- SQLite: if a new index fails, the other structure changes made with it are undone too.
- **SQLite:** a login can no longer create a file outside the allowed folders through a dangling symbolic link.
- Two-factor login: records of hosts once entered with a final dot can be reset with `bin/twofa` and are shown and disabled correctly.
- Routine editor: a PostgreSQL trigger with transition tables can be changed to another timing or event (the review warns when they are removed), and SQL Server types with quotes in their name are written correctly.
- Schema compare: functions and views on PostgreSQL that need each other are dropped and created in the right order, and signs such as `#` in quoted names no longer leave the source database in the script.
- SQL dumps made with foreign key checks on replace existing tables on MySQL, MariaDB and SQLite.
- A query result exported as SQL keeps backslashes when the MySQL or MariaDB server uses `NO_BACKSLASH_ESCAPES`.
- MySQL/MariaDB: when renaming a database keeps the old one, its events are disabled in the new one instead of running twice.
- SQLite: renaming a column and dropping its foreign key in one step drops the right key, a column with a default can become a generated column, and an INTEGER PRIMARY KEY changed to another type stays NOT NULL.
- PostgreSQL: the SQL export keeps serial columns that allow NULL. SQL Server: dropping a login that the server refuses no longer removes its database users.
- SQL Server: Ctrl/Cmd+Enter in a script with `GO` runs only the batch at the cursor, also when batches use variables of the same name.
- **Logging in again on the same page:** comparing and applying a schema diff works again, and if two-factor login has to be set up, unsaved input stays. For SQLite the dialog asks for the file and refuses a different one of the same name.
- SQLite: files of the same name in different folders have their own editor tabs.
- CSV import with "Empty the table first" starts only once, empties only the table it asked about, and does not start after the page was left.
- SQL Server: the warning before risky statements also notices a DROP after ALTER TABLE without a semicolon. Clearing a `smalldatetime`, `interval` or SQLite `DATETIME` field writes NULL.
- Table statistics: large partitioned tables on PostgreSQL before version 14 are sampled at random, not from their first rows.
- ER diagram: auto-arrange can be undone, forms survive an error, and tables no longer overlap after an edit with "Keys only" on.
- **Dialogs:** pressing Enter twice saves once; menus and messages appear above an open dialog; the result or error of a change is shown even when its dialog was closed meanwhile.
- **SQL export:** dumps can be imported again completely. Generated columns are left out, binary data is written by column type, views come after the tables and views they use, and triggers come after the data. On PostgreSQL, partitions, enum types, sequences and their values are included; a dump of all tables names in comments what it leaves out.
- **CSV:** binary data, cells starting with `=`, `+`, `-` or `@` and empty text survive export and import. Queries with repeated column names export all columns.
- **Row form:** tables with generated columns can be filled. Duplicating a row keeps fractions of a second, offsets and unusual times.
- **Editing rows:** decimal numbers keep all digits, `BIT` columns of MySQL and MariaDB store the number that was typed, and rows of SQL Server tables with triggers can be edited.
- **Search and filter:** numbers that do not fit a column, arrays, and "contains" on dates or numbers no longer cause errors on PostgreSQL and SQL Server.
- **Structure:** changing a column keeps `ZEROFILL`, `INVISIBLE`, `COMPRESSED`, `SRID` and the column's `CHECK` on MySQL and MariaDB. On SQL Server, identity and computed columns, columns with a default and names with special characters can be changed.
- **Routines:** MySQL and MariaDB routines, triggers and events open exactly as they were written; escapes such as `\n` were decoded before.
- **Schema comparison:** changed PostgreSQL routines with named arguments are found, and so are differences in descending and invisible indexes, column checks, partitioning, deferrable keys and identity kinds.
- **SQL Server:** `BEGIN TRAN … COMMIT` and `DECLARE` work across statements in the SQL editor and in imports.
- Several people behind one address who sign in at the same moment are no longer refused as "too many attempts".
- A double click on "Insert" opens one form. Switching the theme twice quickly shows the chosen one.
- Confirming with Enter that a database is dropped no longer opens the same question again. Enter in the fields for renaming, copying and applying a migration no longer answers the question that follows.
- Text typed right after Ctrl+K lands in the search instead of the field behind it.
- Messages no longer cover buttons at the bottom of the next page, such as "Create table".
- The keyboard focus stays in the page after applying row changes, after dropping a database and moves to the column without a name in a new table.
- The browser's Back button closes an open dialog together with its page. Before, it stayed over the next page and still changed the previous table.
- **Users** shows a clear message instead of an SQL error when the account may not read the list.
- With an invalid configuration, the API answers with JSON as documented instead of an HTML page.
- Browse: an auto-refresh that arrives late no longer discards changes made while it was loading.
- Browse: after a stopped or failed load, filters and search match the rows on screen again; "Next" is off on the last page after "Last page" counted the rows.
- SQL history no longer merges statements that differ only in the case of a text value.
- **Browse: sorting by a column with equal values no longer repeats some rows on several pages and leaves out others** (all engines). On PostgreSQL an edited row also keeps its place.
- **Browse: the end of large tables can be reached.** The total of tables with more than 500,000 rows is an estimate; it was shown as exact, "Last page" could stop too early, and an estimate that was too high could reload the page endlessly.
- SQL suggestions appear when the table list arrives while a name is being typed, and no longer close when the focus leaves the editor only for a moment.
- **SQL Server:** the SQL tab of a table starts with `SELECT TOP 100` instead of `LIMIT`. Tables with the same name in two schemas no longer share the text of that tab.
- With "reduce motion", changing the theme no longer leaves text in the old colours for a moment (Safari).
- The keyboard focus is no longer hidden behind the bar with pending changes (table structure, privileges).
- SQL suggestions: Enter no longer replaces a finished word or a new alias (`FROM users u` became `UNION`); no suggestions inside multi-line strings and comments; aliases of other statements are ignored; tables created in the editor appear at once; switching query tabs quickly no longer mixes up databases; Shift+Tab outdents while the list is open.
- Sidebar: the refresh button no longer leaves expanded databases on placeholders, and reloads keep the tree visible; the closed sidebar drawer on phones can no longer receive keyboard focus.
- **SQL Server:** running a procedure with input arguments works; index health never suggests dropping a clustered index; column profiles of small tables are no longer empty; Stop no longer ends an idle or reused session; column permissions are listed correctly; with pdo_dblib new columns are nullable by default; the demo seed can be applied again safely.
- MySQL / MariaDB: foreign-key dropdowns show the label column of the referenced row and search it.
- Schema diff: a migration that drops or replaces a view whose definition cannot be read no longer fails.
- Sidebar: dropping or emptying something asks first and then always acts on the connection the menu was opened on, also when another connection was opened while the question was shown.
- Schema diff: tables, columns and views with numeric names (`2024`) can be compared; swapping or changing the databases during a comparison discards its late result.
- MySQL / MariaDB: a `CALL` whose result is longer than the row limit no longer breaks the connection; several grants on one database are all shown in the privileges editor; copying a database reports the last error of an object that could not be created.
- **SQL Server:** the table DDL includes comments on computed columns; "New user" offers the matching roles (`db_owner`, `db_datareader`) instead of MySQL grants and no host field.
- Data grid: a rejected edit is undone on its own row, not on the page loaded meanwhile; Shift+Space extends the selection; Shift ranges do not start on the page before; applying changes to a table without a primary key no longer selects every row; "View value" is not offered for DEFAULT.
- Database page: Shift-click selects a range of tables. Opening a table puts the focus on the grid every time and does not take it from the search field.
- Row form: fields with the value 0 or an empty text can be edited.
- SQL editor: opening a history entry also selects its database and loads its suggestions; the side panel docks instead of closing when the window gets wide.
- Import: changing the delimiter, enclosure or encoding maps the file columns again.
- ER diagram: a table keeps its new position when the drag is interrupted; the picked column stays marked after a redraw.
- Privileges: a database that cannot be loaded shows the error and keeps the one before. Monitor: changing the interval or pausing cancels the running request reliably.
- Login: choosing a driver with the arrow keys leaves the preset, like a click.
- Table editor: Enter on an exactly typed type no longer picks the first type; no stray "null" text in the structure and bulk bars; buttons are named correctly for screen readers on phones and in the top bar.
- Boolean options written as strings (`'false'`, `'no'`, `'off'`) are read as false; a preset restriction written as a single string restricts instead of allowing all presets.
- Browse clears the row selection after paging, sorting or filtering; a stopped or failed load keeps the shown page and says so instead of "No rows".
- Statistics: no blank profile after quickly switching tables; value details match the profile shown (sampled or full); no internal error for values near ±1.7e308; very large numbers (BIGINT maxima) display exactly.
- Insights: changes from a short history are labelled "since <date>", dates are local, and 7/30-day changes are no longer duplicated.
- SQL history row counts include every result set of a procedure call; pinned tables also show on PostgreSQL/SQL Server database pages without a schema in the URL.

## [0.1.0] - 2026-10-25

This is the initial public release (beta).

### Added
- **Engines:** MySQL / MariaDB / Percona, PostgreSQL, SQLite and Microsoft SQL Server (`pdo_sqlsrv` or `pdo_dblib`); features that a driver cannot support are hidden.
- **Supported database versions:** every release of 2018 or later (MySQL 8.0.11, MariaDB 10.3, PostgreSQL 11, SQL Server 2019, SQLite 3.22); features are switched on per server version, and older servers can still connect with a warning.
- **Browse & edit:** data grid with sorting, filter builder, search, pagination, foreign-key dropdowns and links; batched edits (cell edits, inserts, deletes) reviewed as SQL and applied in one transaction; "Copy link" to the current view.
- **SQL editor:** syntax highlighting, dialect-aware autocomplete and formatter, multiple statements and result sets, `EXPLAIN`, history, saved queries (JSON export/import), share links, **Stop** for running queries, *Atomic* and *Dry run* transaction modes, risky-SQL confirmation; procedure and trigger bodies with `BEGIN … END` do not need `DELIMITER`.
- **Structure:** create/alter tables with SQL preview, table operations, DDL view; editor for routines, events and triggers (parameters, characteristics, execute with OUT values).
- **Databases:** settings page (charset/collation with optional table conversion, copy, rename, PostgreSQL owner/comment/limit, SQLite pragmas, SQL Server collation, drop); editable ER diagram with routed relation lines; whole-database and per-table search; schema diff with reviewed, applicable migration scripts.
- **Import/export:** streamed import (SQL, CSV in many encodings; plain, gzip, bzip2, zip) and export (SQL, CSV, JSON, XML, Markdown, Excel XML; none, gzip, zip); failed exports end with an explicit marker.
- **Server:** variables, status, processes, live monitor with charts, top/slow queries and tuning hints; users with a privileges editor (global/database/table/column, roles, limits) for MySQL/MariaDB, PostgreSQL and SQL Server.
- **Security:** credentials encrypted in the session (AES-256-GCM), CSRF protection, `HttpOnly; SameSite=Strict` cookies, strict CSP, login rate limiting, preset-only servers by default, read-only connections (enforced server-side), two-factor authentication (TOTP + recovery codes), single sign-on links for control panels. See [SECURITY.md](SECURITY.md).
- **UX:** command palette, keyboard shortcuts, light/dark/system theme, 1600px or full-width layout, mobile-friendly layout, accessibility (WCAG 2.2 AA target, 0 axe violations on core screens), several simultaneous connections, no CDN (works offline).
- **Languages:** 20 languages: English, Deutsch, Español, Français, Italiano, Português (Brasil), Polski, Türkçe, Русский, العربية, עברית, اردو, हिन्दी, বাংলা, Bahasa Indonesia, Tiếng Việt, 日本語, 한국어, 简体中文 and 繁體中文, with right-to-left layout for Arabic, Hebrew and Urdu.
- **Project:** plain PHP 7.4+ backend without runtime Composer dependencies; prebuilt frontend in `public/assets/dist/`; Docker dev stack; release packaging (`bin/package`); CI on PHP 7.4 to 8.4 with integration tests against MariaDB, MySQL, PostgreSQL, SQLite and SQL Server.
