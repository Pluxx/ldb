# Single sign-on links (control panels)

A hosting or control panel that already knows the database credentials of a user can send the user
directly into LDB, already logged in, without showing the login form. The panel encrypts
the credentials into a short-lived **token** that can be used only once, with a secret that it shares with LDB.
The browser then opens `sso.php` with that token.

```
panel ──(token)──▶ browser ──POST/GET sso.php──▶ LDB: verify → log in → 303 index.php#/c/{conn}/…
```

Panels that cannot create tokens can post the plain credentials instead: see
[Direct login (plain credentials)](#direct-login-plain-credentials) below.

## Enable it

In `config/config.php`:

```php
'sso_secret' => '…',               // at least 32 bytes; php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'
'sso_ttl' => 60,                   // max token lifetime (exp - iat) in seconds, at most 300
'sso_allowed_presets' => [],       // preset ids SSO may target ([] = all presets)
'sso_allow_arbitrary_server' => false, // allow driver/host/port tokens instead of presets
'sso_nonce_dir' => null,           // private dir for used nonces (default: system temp dir)
```

SSO is switched off while `sso_secret` is empty or shorter than 32 bytes. Please read the SSO section in
[SECURITY.md](../SECURITY.md) before you enable it. **Anyone who has the secret can log in to
every server that SSO may target.**

## Opening a link

- **POST (recommended):** an auto-submitting form, or a button, that sends the field `token`
  to `https://ldb.example.com/sso.php` (`application/x-www-form-urlencoded`). The token is
  then not written to browser history, proxy logs or web-server access logs.
- **GET (convenience):** `https://ldb.example.com/sso.php?token=…`. Web servers usually log
  query strings, so the token ends up in access logs. It can be used only once and expires quickly, but
  it still contains the password, encrypted with your secret. Please keep `sso_ttl` short.

On success, LDB adds the connection to the session of the browser, regenerates the session ID
and answers with `303` with a redirect to `index.php#…` (always this application). On failure, it
shows a generic "invalid or expired" page and logs the reason with `error_log()`. Failures are
rate-limited per client IP with `login_max_attempts`/`login_window`, in a counter separate from
the login form. A cross-site link starts a new browser session, because the session cookies are
`SameSite=Strict`.

The new connection goes through **exactly the same checks as the login form**: preset lookup,
driver availability, host validation, the SQLite password and `sqlite_paths`, and forced
read-only from the preset or the global config. A token can add read-only mode but can never
remove it. Logins with two-factor authentication enabled are refused unless `sso_bypass_2fa`
is set (the panel then vouches for the user; see SECURITY.md). Without a `preset`, a token is refused unless `sso_allow_arbitrary_server` is on
(and `only_presets` is off). SQLite tokens also require that option, plus the SQLite password in
`password`.

## Token format (version 1)

```
key   = HKDF-SHA256(ikm = sso_secret (raw bytes), salt = "" (i.e. 32 zero bytes), info = "ldb-sso v1 aes-256-gcm", L = 32)
iv    = 12 random bytes
ct, tag = AES-256-GCM(key, iv, plaintext = UTF-8 JSON claims, aad = 0x01)       (tag: 16 bytes)
token = base64url_nopad( 0x01 || iv || ct || tag )
```

Claims (JSON object):

| claim | type | |
|---|---|---|
| `preset` | string | id of a `servers` preset. **Or** `driver` (`mysql`/`pgsql`/`sqlite`/`sqlsrv`) + `host` (+ `port` int) when `sso_allow_arbitrary_server` is on. A token may not contain both |
| `user`, `password` | string | database credentials. For SQLite, `password` is the SQLite login password |
| `database` | string, optional | default database (SQLite: the file path) |
| `schema` | string, optional | used with `database` for the start page (`db@schema`) |
| `read_only` | bool, optional | connect read-only |
| `label` | string, optional | name shown in the connection switcher |
| `redirect` | string or object, optional | start page: an app route such as `"#/c/{conn}/sql"` (`{conn}` is replaced by the new connection id), or `{"db": "shop", "schema": "public", "table": "orders"}`. Only `#/…` routes made of URL-fragment characters are accepted. Default: `database`, or else the server overview |
| `iat`, `exp` | int (Unix time) | required. `exp - iat` must not exceed `sso_ttl`; `iat` may be up to 30 s in the future (clock skew) |
| `nonce` | string | required, base64url of 16 random bytes (16 to 128 characters `A-Za-z0-9_-`); every token can be used only once |

Tokens are limited to 8192 characters. Unknown claims are ignored.

## Generating links

**From the command line** (reads `sso_secret` from `config/config.php`):

```sh
php bin/sso-link --preset=mariadb --user=shop --database=shop --url=https://ldb.example.com/
printf '%s\n' "$DB_PASSWORD" | php bin/sso-link --preset=pg --user=app --password-stdin --token-only
```

The password is requested interactively (without echo) or read with `--password-stdin`. It is never taken from
an argument. Inside the Docker dev stack, use `docker compose exec app php bin/sso-link …`.

**From PHP inside the LDB code base:** `Ldb\Auth\Sso::createUrl($baseUrl, $claims, $secret)`
or `Sso::createToken($claims, $secret)`. Missing `iat`/`exp`/`nonce` are filled in.

**Standalone PHP (7.1.2 or newer, with ext-openssl)**, for example in a panel:

```php
function ldb_sso_token(array $claims, string $secret): string {
    $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    $claims += ['iat' => time(), 'exp' => time() + 60, 'nonce' => $b64(random_bytes(16))];
    $key = hash_hkdf('sha256', $secret, 32, 'ldb-sso v1 aes-256-gcm', '');
    $iv = random_bytes(12); $tag = '';
    $ct = openssl_encrypt(json_encode($claims), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, "\x01", 16);
    return $b64("\x01" . $iv . $ct . $tag);
}
$token = ldb_sso_token(['preset' => 'mariadb', 'user' => $user, 'password' => $pw, 'database' => $db], $secret);
// <form method="post" action="https://ldb.example.com/sso.php"><input type="hidden" name="token" value="<?= htmlspecialchars($token) ?>"><button>Open phpMyAdmin</button></form>
```

**Python 3** (`pip install cryptography`):

```python
import base64, json, os, time
from cryptography.hazmat.primitives import hashes
from cryptography.hazmat.primitives.kdf.hkdf import HKDF
from cryptography.hazmat.primitives.ciphers.aead import AESGCM

def ldb_sso_token(claims: dict, secret: bytes) -> str:
    b64 = lambda b: base64.urlsafe_b64encode(b).rstrip(b"=").decode()
    now = int(time.time())
    claims = {"iat": now, "exp": now + 60, "nonce": b64(os.urandom(16)), **claims}
    key = HKDF(algorithm=hashes.SHA256(), length=32, salt=None, info=b"ldb-sso v1 aes-256-gcm").derive(secret)
    iv = os.urandom(12)
    ct_and_tag = AESGCM(key).encrypt(iv, json.dumps(claims).encode(), b"\x01")  # returns ct || tag
    return b64(b"\x01" + iv + ct_and_tag)

token = ldb_sso_token({"preset": "mariadb", "user": "shop", "password": "…"}, b"<sso_secret>")
```

## Troubleshooting

The browser only ever shows "invalid or expired". The PHP error log contains the reason, for example
`[ldb] SSO rejected: token expired 4s ago`, `… token issued in the future` (check NTP on
both machines), `… token already used (replay)`, `… preset "x" is not in sso_allowed_presets`,
`… replay protection store unavailable` (the nonce directory must be private: 0700 and owned by
the PHP user), `… login failed (twofa_required): …` (2FA is enabled for that login; see
`sso_bypass_2fa`), or `… login failed (db_error): …`.

## Direct login (plain credentials)

Some panels cannot create tokens, or you do not want a shared secret. Then the panel's page can
post the plain database user and password as an ordinary HTML form to `signon.php`. LDB logs the
user in and opens the app, exactly as if the user had filled in the login form.

```
panel page (allowed origin) ──POST signon.php (user, password, preset …)──▶ LDB: check origin → log in → 303 index.php#/c/{conn}/…
```

### Enable it

In `config/config.php`:

```php
'direct_login' => true,
'direct_login_origins' => ['https://panel.example.com'], // required: the origin(s) of the panel pages
'direct_login_allowed_presets' => ['mariadb'],           // [] = all presets (and free hosts/SQLite as on the login form)
'direct_login_bypass_2fa' => false,                      // true = no 2FA code step; weakens 2FA, see Rules below
```

The same from the environment (handy with Docker; lists are comma-separated):

```sh
LDB_DIRECT_LOGIN=1
LDB_DIRECT_LOGIN_ORIGINS=https://panel.example.com,https://panel2.example.com
LDB_DIRECT_LOGIN_ALLOWED_PRESETS=mariadb
```

Direct login is off by default, and it stays off while `direct_login_origins` has no valid entry
(`php bin/setup --check` warns about that and about invalid entries).
An origin is `scheme://host[:port]` without a path, for example `https://panel.example.com` or
`http://10.0.0.5:8080`. Every entry must match exactly: no wildcards, and
`https://panel.example.com` does not cover `https://www.panel.example.com`. Write
internationalised domain names in their `xn--` form. Please read the direct-login section in
[SECURITY.md](../SECURITY.md) before you enable it.

On nginx, also add a `location = /signon.php` block (see `docs/nginx.conf.example`), because the
example configuration only runs the PHP files it lists.

### The form

The page of the panel must post the form itself. A button that the user clicks is the simplest
way. An auto-submitting form (`form.submit()` from the panel's own script) works as well.

```html
<form method="post" action="https://ldb.example.com/signon.php" target="_blank">
  <input type="hidden" name="preset" value="mariadb">
  <input type="hidden" name="user" value="shop_42">
  <input type="hidden" name="password" value="…">         <!-- HTML-escape every value -->
  <input type="hidden" name="database" value="shop_42">
  <button>Open database tool</button>
</form>
```

`target="_blank"` opens LDB in a new tab. Leave it out to open LDB in the same tab.

| field | | |
|---|---|---|
| `preset` | string | id of a `servers` preset. **Or** `driver` (`mysql`/`pgsql`/`sqlite`/`sqlsrv`) + `host` (+ `port`), only if the login form allows free hosts (`allow_arbitrary_server`, not `only_presets`) and `direct_login_allowed_presets` is empty. Not both |
| `user`, `password` | string | database credentials. For SQLite, `password` is the SQLite login password |
| `database` | string, optional | default database (SQLite: the file path, which must be inside `sqlite_paths`) |
| `schema` | string, optional | used with `database` for the start page (`db@schema`) |
| `read_only` | `1`/`true`/`on`, optional | connect read-only |
| `label` | string, optional | name shown in the connection switcher |
| `redirect` | string, optional | start page as an app route such as `#/c/{conn}/sql`, validated like the SSO `redirect` claim. Default: `database`, or else the server overview |

Every field must be a single value of at most 4096 bytes. Other fields are ignored.

### Rules

- **POST only, as `application/x-www-form-urlencoded`** (the default encoding of an HTML form).
  GET requests, other content types and requests with any query string (`signon.php?…`) are
  refused. Credentials never belong in a URL: URLs end up in browser history and access logs.
  If a request had `password` or `user` in its URL, the log says so (never the value), so you
  know that the password should be changed.
- **Origin check (login CSRF).** The browser's `Origin` header must be one of
  `direct_login_origins`. Only when a browser sends no `Origin` header does LDB use the origin of
  the `Referer` instead. Without either, the request is refused. This is why the form must be
  posted by a page that is served from an allowed origin. A form on any other website, a local
  HTML file, a `data:` URL or a sandboxed iframe (`Origin: null`) does not work. The panel page
  must also not use the referrer policies `no-referrer` or `same-origin` (header, `<meta
  name="referrer">` or `rel="noreferrer"` on the form): browsers then send `Origin: null` and no
  `Referer`, and LDB refuses the request. The browser default (`strict-origin-when-cross-origin`)
  works.
- **Same checks as the login form** (`LoginService`): preset lookup, `only_presets`, free hosts
  only with `allow_arbitrary_server`, host validation, the SQLite password and `sqlite_paths`,
  forced read-only from the preset or the global config. A request can add read-only but never
  remove it. `direct_login_allowed_presets` narrows the presets further. A non-empty list
  also refuses free hosts and SQLite files.
- **Two-factor authentication:** when the login has 2FA enabled, LDB keeps the verified login
  as a pending sign-in and opens the normal code step (`index.php#/login`). After the code, the
  user lands on the server overview. With `direct_login_bypass_2fa` the code step is skipped
  (and so is the `twofa_required` setup). Please note that this is not limited to your panel: the
  `Origin` check only stops other websites in the browser, and a script can send any `Origin`. With
  the option on, anyone who knows a database password can skip the second factor by posting to
  `signon.php` directly. Leave it off where 2FA matters; SSO tokens with `sso_bypass_2fa` do not
  have this gap, because only the panel can create a token.
- **Rate limit:** failures after the origin check (bad fields, wrong password, unknown preset …)
  count per client IP (per /64 for IPv6) with `login_max_attempts` per `login_window`, in the
  same counter as the login form (no extra guesses for an attacker). Requests refused earlier (method, content type,
  query string, origin) are not counted, so that another website cannot use its visitors'
  browsers to lock them out.
- **Errors** show one generic "invalid" page; the reason goes to the PHP error log. The
  password is never logged.

### Sessions, new tabs and iframes

On success LDB adds the connection to the browser's LDB session (a session can hold several
connections), regenerates the session ID and answers `303` to `index.php#…`.

- **Panel on another site** (for example `panel.example.net` and `ldb.example.com`): the
  `SameSite=Strict` session cookies are not sent with a POST from another site, so the request
  starts a **new** LDB session, and an LDB session that the browser already had is replaced. The browser
  still stores the new cookies, because the request is a top-level navigation. The `303`
  follow-up to `index.php` also arrives without cookies, but `index.php` does not need them. The
  app's own API requests are same-origin and carry them. This is the same as for SSO links.
- **Panel on the same site** (for example `panel.example.com` and `db.example.com`): the cookies
  are sent, and the new connection is added to the existing session. If that session already has
  connections and the login needs a 2FA code, the code step opens in "add connection" mode.
- **New tab or same tab** both work (`target="_blank"` or none).
- **Iframe:** LDB refuses to be framed by default (`frame-ancestors 'none'`,
  `X-Frame-Options: DENY`). `'frame_ancestors' => ['https://panel.example.com']` sends
  `Content-Security-Policy: frame-ancestors https://panel.example.com` instead (and no
  `X-Frame-Options`), using the same origin format as `direct_login_origins`. Post the form with
  `target="<iframe name>"`. **This only works when the panel and LDB are on the same site.** In
  a cross-site iframe, browsers neither store nor send `SameSite=Strict` cookies, and many
  browsers block third-party cookies anyway. LDB then cannot keep a session in the frame, and every
  login ends up on the login form again. LDB has no option to relax its cookies to
  `SameSite=None`. For a panel on another site, please open LDB in a new tab.

### SSO token or direct login?

| | SSO token (`sso.php`) | Direct login (`signon.php`) |
|---|---|---|
| Panel needs | the shared `sso_secret` and AES-GCM code | only an HTML form |
| Password in the browser | encrypted inside the token | plain, in the page source of the panel and in the POST body |
| Replay | one-time, expires in seconds | a captured form can be posted again as long as the password is valid |
| Who can start a login | holders of the secret (any credentials, every allowed server) | anyone who knows the DB password (in a browser only from a page of an allowed origin; scripts can send any `Origin`) |
| Origin restriction | none needed (the secret authenticates the panel) | `direct_login_origins` (login-CSRF protection) |
| 2FA-enabled logins | refused unless `sso_bypass_2fa` | normal code step unless `direct_login_bypass_2fa` (then skipped for anyone who knows the password) |
| GET links | possible (not recommended) | never |

Prefer **SSO tokens** when the panel should not show database passwords to the browser, for example when the
panel itself holds the passwords and the users do not know them, or when links are sent outside
the panel. **Direct login** fits panels whose users already know (or may see) their database
password, and where adding the token code is not possible. It is equivalent to typing the
password into the login form, with the panel filling it in.

### Troubleshooting

The reason is in the PHP error log, for example
`[ldb] Direct login rejected: Origin https://other.example is not in direct_login_origins`,
`… no Origin or Referer header`, `… content type must be application/x-www-form-urlencoded`,
`… query-string parameters are not accepted`, `… preset "x" is not in direct_login_allowed_presets`,
`… direct login is disabled (direct_login is off)`, `… rate limited`, or
`… login failed (db_error): …`.
