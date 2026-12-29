<?php

/*
 * LDB @VERSION@ installer: one file that contains the whole release.
 *
 * Browser:      upload this file to a folder of your website and open it.
 * Command line: php ldb-installer.php [--dir=ldb]   then: php ldb/bin/setup
 *
 * It installs LDB into a new sub-folder, or upgrades an existing copy and keeps its configuration.
 * In the browser it asks for a code from a file next to it, so only someone with access to the
 * server's files can use it. It deletes itself when it is done.
 *
 * The syntax stays compatible with PHP 5.6, so that old servers get a readable message.
 */

const INSTALLER_VERSION = '@VERSION@';
const INSTALLER_SHA256 = '@SHA256@'; // of the unpacked payload below __halt_compiler()
const INSTALLER_MIN_PHP = '7.4.0';
const INSTALLER_CODE_FILE = 'ldb-installer-code.php';
const INSTALLER_FOLDER_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D';

/** .htaccess files of earlier releases (SHA-256). An upgrade replaces them, because nobody edited them. */
function releasedHtaccess()
{
    return [
        '63c2a67744b9626bc0b13bf47a7d48f6c0f4f0eee5dc88d026dc646d2d86ae38', // 0.1.0 .htaccess
        'dc145701f7b1d1e1ecc89bccb04c70cd282760dbfffbc3052c558ea4786e4456', // 0.1.0 public/.htaccess
    ];
}

class InstallerProblem extends Exception
{
}

error_reporting(E_ALL);
ini_set('display_errors', PHP_SAPI === 'cli' ? '1' : '0');
@set_time_limit(0);

if (PHP_SAPI === 'cli') {
    exit(runCli(array_slice($argv, 1)));
}
runWeb();
exit;

// ------------------------------------------------------------------ requirements and payload

/** @return string[] problems that make LDB unusable */
function missingRequirements()
{
    if (version_compare(PHP_VERSION, INSTALLER_MIN_PHP, '<')) {
        return ['LDB needs PHP 7.4 or newer. This server runs PHP ' . PHP_VERSION . '.'];
    }
    $problems = [];
    foreach (['pdo', 'json', 'openssl', 'mbstring', 'session', 'ctype'] as $extension) {
        if (!extension_loaded($extension)) {
            $problems[] = 'The PHP extension "' . $extension . '" is missing.';
        }
    }
    if (!function_exists('gzuncompress')) {
        $problems[] = 'The PHP extension "zlib" is missing. Without it, install LDB from the zip archive instead.';
    }
    return $problems;
}

/** @return string[] things that work, but not fully */
function requirementNotes()
{
    $drivers = ['pdo_mysql' => 'MySQL and MariaDB', 'pdo_pgsql' => 'PostgreSQL', 'pdo_sqlite' => 'SQLite'];
    $missing = [];
    foreach ($drivers as $extension => $engine) {
        if (!extension_loaded($extension)) {
            $missing[] = $engine . ' (' . $extension . ')';
        }
    }
    if (!extension_loaded('pdo_sqlsrv') && !extension_loaded('pdo_dblib')) {
        $missing[] = 'SQL Server (pdo_sqlsrv or pdo_dblib)';
    }
    $notes = [];
    if ($missing !== []) {
        $notes[] = 'Not available, because the PHP extension is missing: ' . implode(', ', $missing) . '.';
    }
    if (!extension_loaded('zip')) {
        $notes[] = 'Zip files cannot be imported or exported without the PHP extension "zip".';
    }
    return $notes;
}

/** Unpack and verify the release. @return array path => contents */
function payload()
{
    $source = (string) file_get_contents(__FILE__, false, null, __COMPILER_HALT_OFFSET__);
    $data = base64_decode(preg_replace('/\s+/', '', $source), true);
    $data = $data === false ? false : @gzuncompress($data);
    if ($data === false || !hash_equals(INSTALLER_SHA256, hash('sha256', $data))) {
        throw new InstallerProblem('This installer file is damaged. Please download and upload it again.');
    }
    $length = unpack('N', substr($data, 0, 4));
    $offset = 4 + $length[1];
    $files = [];
    foreach (json_decode(substr($data, 4, $length[1]), true) as $entry) {
        $files[$entry[0]] = (string) substr($data, $offset, $entry[1]);
        $offset += $entry[1];
    }
    return $files;
}

// ------------------------------------------------------------------ installing and upgrading

/** Version of the LDB copy in $dir, or null. */
function installedVersion($dir)
{
    $file = $dir . '/src/Version.php';
    $source = is_file($file) ? (string) @file_get_contents($file) : '';
    return strpos($source, 'namespace Ldb;') !== false && preg_match("/const VERSION = '([^']+)'/", $source, $m) ? $m[1] : null;
}

/** LDB copies in the sub-folders of $parent. @return array folder name => version */
function findInstallations($parent)
{
    $found = [];
    foreach ((array) @scandir($parent) as $name) {
        $version = is_string($name) && preg_match(INSTALLER_FOLDER_PATTERN, $name) ? installedVersion($parent . '/' . $name) : null;
        if ($version !== null) {
            $found[$name] = $version;
        }
    }
    return $found;
}

/** Unpack into a temporary folder and rename it, so a failure leaves nothing half-installed. */
function installNew($target)
{
    $files = payload();
    if (file_exists($target)) {
        throw new InstallerProblem('The folder "' . basename($target) . '" already exists. Choose another name.');
    }
    $temporary = dirname($target) . '/.ldb-install-' . bin2hex(random_bytes(6));
    try {
        foreach ($files as $path => $contents) {
            writeFile($temporary . '/' . $path, $contents);
        }
        if (!@rename($temporary, $target)) {
            throw new InstallerProblem('Could not create the folder "' . basename($target) . '".');
        }
    } catch (Exception $e) {
        removeUnpacked($temporary, array_keys($files));
        throw $e;
    }
}

/**
 * Replace the program files in place. Everything that is not part of a release stays: the
 * configuration, two-factor records, own files. Changed .htaccess files stay too, because they
 * may contain access rules of the administrator.
 * @return string[] notes for the administrator
 */
function upgrade($target)
{
    $installed = installedVersion($target);
    if ($installed === null) {
        throw new InstallerProblem('There is no LDB in "' . basename($target) . '".');
    }
    if (version_compare($installed, INSTALLER_VERSION, '>')) {
        throw new InstallerProblem('LDB ' . $installed . ' is installed, which is newer than this installer (' . INSTALLER_VERSION . ').');
    }
    if (file_exists($target . '/.git')) {
        throw new InstallerProblem('This copy is a git clone. Upgrade it with "git pull".');
    }
    $files = payload();
    foreach (array_keys($files) as $path) {
        $existing = $target . '/' . $path;
        while (!file_exists($existing)) {
            $existing = dirname($existing);
        }
        if (!is_writable($existing) || !is_writable(is_dir($existing) ? $existing : dirname($existing))) {
            throw new InstallerProblem('PHP may not change "' . $path . '". Nothing was changed. Correct the file permissions, or run the installer on the command line.');
        }
    }

    $notes = [];
    foreach ($files as $path => $contents) {
        $file = $target . '/' . $path;
        if (basename($path) === '.htaccess' && wasEdited($file, $contents)) {
            writeFile($file . '.new', $contents);
            $notes[] = $path . ' differs from the new version and was kept. The new one is next to it (.htaccess.new); please compare them.';
            continue;
        }
        writeFile($file, $contents);
    }
    foreach (['src', 'public/assets/dist'] as $folder) {
        removeStale($target, $folder, $files);
    }
    if (function_exists('opcache_reset')) {
        @opcache_reset();
    }
    return $notes;
}

function wasEdited($file, $newContents)
{
    if (!is_file($file)) {
        return false;
    }
    $current = (string) file_get_contents($file);
    return $current !== $newContents && !in_array(hash('sha256', $current), releasedHtaccess(), true);
}

function writeFile($file, $contents)
{
    $dir = dirname($file);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new InstallerProblem('Could not create the folder "' . basename($dir) . '". Check the file permissions and the free disk space.');
    }
    $temporary = $file . '.ldb-tmp';
    if (@file_put_contents($temporary, $contents) !== strlen($contents) || !@chmod($temporary, 0644) || !@rename($temporary, $file)) {
        @unlink($temporary);
        throw new InstallerProblem('Could not write "' . basename($file) . '". Check the file permissions and the free disk space.');
    }
}

/** Delete files of an older version from a folder that only contains program files. */
function removeStale($target, $folder, array $files)
{
    $root = $target . '/' . $folder;
    if (!is_dir($root)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        $path = $folder . '/' . str_replace('\\', '/', $iterator->getSubPathname());
        $isProgramFile = preg_match('/\.(php|js|css|svg|woff2)$/', $path) === 1;
        if ($isProgramFile && !isset($files[$path])) {
            @unlink($file->getPathname());
        }
    }
}

/** Remove an unfinished installation: only files this installer wrote, then the empty folders. */
function removeUnpacked($root, array $paths)
{
    $folders = [$root => true];
    foreach ($paths as $path) {
        @unlink($root . '/' . $path);
        for ($dir = dirname($path); $dir !== '.'; $dir = dirname($dir)) {
            $folders[$root . '/' . $dir] = true;
        }
    }
    $folders = array_keys($folders);
    usort($folders, function ($a, $b) {
        return strlen($b) - strlen($a);
    });
    foreach ($folders as $folder) {
        @rmdir($folder);
    }
}

// ------------------------------------------------------------------ command line

function runCli(array $arguments)
{
    $target = getcwd() . '/ldb';
    foreach ($arguments as $argument) {
        if (preg_match('/^--dir=(.+)$/', $argument, $m)) {
            $target = preg_match('~^([/\\\\]|[A-Za-z]:)~', $m[1]) ? $m[1] : getcwd() . '/' . $m[1];
        } else {
            echo 'LDB ' . INSTALLER_VERSION . " installer\n\nUsage: php " . basename(__FILE__) . " [--dir=ldb]\n\n"
                . "Installs LDB into a new folder, or upgrades the LDB in it and keeps its configuration.\n";
            return $argument === '--help' || $argument === '-h' ? 0 : 2;
        }
    }
    $target = rtrim($target, '/\\');
    $problems = missingRequirements();
    if ($problems !== []) {
        fwrite(STDERR, implode("\n", $problems) . "\n");
        return 1;
    }
    try {
        $installed = installedVersion($target);
        $notes = [];
        if ($installed === null) {
            installNew($target);
            echo 'LDB ' . INSTALLER_VERSION . " was installed in $target\n";
        } else {
            $notes = upgrade($target);
            echo "LDB was upgraded from $installed to " . INSTALLER_VERSION . " in $target\n";
        }
    } catch (InstallerProblem $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        return 1;
    }
    foreach (array_merge($notes, requirementNotes()) as $note) {
        echo "Note: $note\n";
    }
    echo "\nNext steps:\n";
    if ($installed === null) {
        echo "  1. Choose your database servers: php $target/bin/setup\n"
            . "  2. Point the web server at $target/public (recommended), or open the folder's address.\n"
            . '  3. Delete ' . basename(__FILE__) . ", if it is on the web server.\n";
    } else {
        echo "  1. Check the configuration: php $target/bin/setup --check\n"
            . '  2. Delete ' . basename(__FILE__) . ", if it is on the web server.\n";
    }
    return 0;
}

// ------------------------------------------------------------------ browser

function runWeb()
{
    $problems = missingRequirements();
    if (version_compare(PHP_VERSION, INSTALLER_MIN_PHP, '<')) {
        header('Content-Type: text/plain; charset=utf-8', true, 500);
        echo implode("\n", $problems);
        return;
    }
    $nonce = base64_encode(random_bytes(16));
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
    header("Content-Security-Policy: default-src 'none'; style-src 'nonce-$nonce'; script-src 'nonce-$nonce'; "
        . "connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

    if ($problems === [] && !is_writable(__DIR__)) {
        $problems[] = 'PHP may not write to the folder of this installer. Allow it for the installation, '
            . 'or run "php ' . basename(__FILE__) . '" on the command line.';
    }
    if ($problems !== []) {
        page('This server is not ready yet', messages($problems, 'error') . '<p>Solve this and reload the page.</p>', $nonce);
        return;
    }

    try {
        $code = accessCode();
        $given = field('code');
        if ($given === '') {
            page('Install LDB', codeForm(), $nonce);
        } elseif (!hash_equals($code, normalizeCode($given))) {
            http_response_code(403);
            page('Install LDB', codeForm('This code is not correct.'), $nonce);
        } elseif (field('step') === 'install') {
            handleInstall($code, $nonce);
        } else {
            page('Install LDB', optionsForm($code), $nonce);
        }
    } catch (InstallerProblem $e) {
        http_response_code(500);
        page('The installation did not work', messages([$e->getMessage()], 'error'), $nonce);
    } catch (Throwable $e) {
        error_log('[ldb installer] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        http_response_code(500);
        page('The installation did not work', messages(['An unexpected error occurred. The details are in the PHP error log.'], 'error'), $nonce);
    }
}

function handleInstall($code, $nonce)
{
    $choice = field('target');
    $isUpgrade = strncmp($choice, 'upgrade:', 8) === 0;
    $folder = $isUpgrade ? substr($choice, 8) : trim(field('folder'));
    $config = [];
    $errors = [];
    if (!preg_match(INSTALLER_FOLDER_PATTERN, $folder)) {
        $errors['folder'] = 'Use only letters, digits, "-" and "_" for the folder name.';
    } elseif (!$isUpgrade && file_exists(__DIR__ . '/' . $folder)) {
        $errors['folder'] = 'This folder already exists. Choose another name.';
    }
    if (!$isUpgrade) {
        $config = serverConfig($errors) + sqliteConfig($errors);
        if (field('read_only') !== '') {
            $config['read_only'] = true;
        }
    }
    if ($errors !== []) {
        http_response_code(422);
        page('Install LDB', optionsForm($code, $errors), $nonce);
        return;
    }

    $target = __DIR__ . '/' . $folder;
    if ($isUpgrade) {
        $notes = upgrade($target);
    } else {
        installNew($target);
        $notes = writeConfiguration($target, $config);
    }
    $removed = @unlink(__DIR__ . '/' . INSTALLER_CODE_FILE);
    $removed = @unlink(__FILE__) && $removed;
    page($isUpgrade ? 'LDB is up to date' : 'LDB is installed', resultPage($folder, $notes, $removed, $nonce), $nonce);
}

/** @return string[] notes */
function writeConfiguration($target, array $config)
{
    if ($config === []) {
        return [];
    }
    require $target . '/src/autoload.php';
    if (isset($config['sqlite'])) {
        $config += Ldb\Setup\ConfigFile::sqliteOptions($config['sqlite'][0], $config['sqlite'][1]);
        unset($config['sqlite']);
    }
    $php = Ldb\Setup\ConfigFile::render($config, 'the LDB installer');
    return Ldb\Setup\ConfigFile::write($target . '/config/config.php', $php)
        ? [] : ['config/config.php could not be written, so LDB runs with its defaults. See the manual, section 3.'];
}

/** Presets from the form. @param array $errors field name => message */
function serverConfig(array &$errors)
{
    $drivers = driverNames();
    $servers = [];
    foreach (['mysql', 'pgsql'] as $driver) {
        if (field('local_' . $driver) !== '') {
            $servers[] = ['id' => 'local-' . $driver, 'label' => $drivers[$driver] . ' (local)', 'driver' => $driver, 'host' => localHost($driver) ?: 'localhost'];
        }
    }
    $host = trim(field('host'));
    if ($host !== '') {
        $driver = isset($drivers[field('driver')]) ? field('driver') : 'mysql';
        $port = trim(field('port'));
        if (strlen($host) > 255 || preg_match('/[\x00-\x20\x7F;=]/', $host)) {
            $errors['host'] = 'Enter a host name or an IP address, for example db.example.com.';
        }
        if ($port !== '' && (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535)) {
            $errors['port'] = 'Enter a number from 1 to 65535, or leave the field empty.';
        }
        $server = ['id' => 'server', 'label' => $host, 'driver' => $driver, 'host' => $host];
        $servers[] = $port === '' ? $server : $server + ['port' => (int) $port];
    }
    return $servers === [] ? [] : ['servers' => $servers];
}

/** @param array $errors field name => message @return array ['sqlite' => [folder, password]] or [] */
function sqliteConfig(array &$errors)
{
    $folder = trim(field('sqlite_dir'));
    if ($folder === '') {
        return [];
    }
    $real = @realpath($folder);
    if ($real === false || !is_dir($real)) {
        $errors['sqlite_dir'] = 'PHP cannot find this folder. Enter the full path of an existing folder.';
    } elseif (isInside($real, __DIR__) || isInside($real, (string) @realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? '')))) {
        $errors['sqlite_dir'] = 'This folder is part of the website, so anyone could download the databases. Choose one outside of it.';
    } elseif (isInside(__DIR__, $real)) {
        $errors['sqlite_dir'] = 'This folder contains the website. Choose a folder that only contains databases.';
    }
    if (strlen(field('sqlite_password')) < 8) {
        $errors['sqlite_password'] = 'Enter a password with at least 8 characters.';
    }
    return ['sqlite' => [(string) $real, field('sqlite_password')]];
}

function isInside($path, $folder)
{
    return $folder !== '' && strpos($path . DIRECTORY_SEPARATOR, rtrim($folder, '/\\') . DIRECTORY_SEPARATOR) === 0;
}

function driverNames()
{
    return ['mysql' => 'MySQL / MariaDB', 'pgsql' => 'PostgreSQL', 'sqlsrv' => 'SQL Server'];
}

/** Host of the database server on this machine: over TCP, else over its socket. Null = none found. */
function localHost($driver)
{
    $connection = @fsockopen('127.0.0.1', $driver === 'mysql' ? 3306 : 5432, $number, $error, 0.3);
    if ($connection !== false) {
        fclose($connection);
        return '127.0.0.1';
    }
    $sockets = $driver === 'mysql'
        ? [(string) ini_get('pdo_mysql.default_socket'), '/run/mysqld/mysqld.sock', '/var/lib/mysql/mysql.sock']
        : ['/run/postgresql/.s.PGSQL.5432', '/tmp/.s.PGSQL.5432'];
    foreach ($sockets as $socket) {
        if ($socket !== '' && @file_exists($socket)) {
            return 'localhost';
        }
    }
    return null;
}

function field($name)
{
    return isset($_POST[$name]) && is_string($_POST[$name]) ? $_POST[$name] : '';
}

/**
 * The code that proves access to the server's files. Without it, the first visitor who finds the
 * installer could set up LDB.
 */
function accessCode()
{
    $file = __DIR__ . '/' . INSTALLER_CODE_FILE;
    if (!is_file($file)) {
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < 20; $i++) {
            $code .= ($i > 0 && $i % 5 === 0 ? '-' : '') . $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $handle = @fopen($file, 'x');
        if ($handle !== false) {
            fwrite($handle, "<?php exit; ?>\nCode for the LDB installer: " . $code . "\n");
            fclose($handle);
            // Private where PHP runs as the owner of the website; elsewhere the owner could not read it.
            @chmod($file, fileowner($file) === fileowner(__FILE__) ? 0600 : 0644);
        }
    }
    if (!preg_match('/installer: ([A-Z0-9-]{23})/', (string) @file_get_contents($file), $m)) {
        throw new InstallerProblem('The file ' . INSTALLER_CODE_FILE . ' could not be written or read. Delete it and reload the page.');
    }
    return normalizeCode($m[1]);
}

function normalizeCode($code)
{
    return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));
}

// ------------------------------------------------------------------ HTML

function e($text)
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function messages(array $texts, $type)
{
    $items = '';
    foreach ($texts as $text) {
        $items .= '<li>' . e($text) . '</li>';
    }
    return $items === '' ? '' : '<ul class="' . $type . '"' . ($type === 'error' ? ' role="alert"' : '') . '>' . $items . '</ul>';
}

function codeForm($error = '')
{
    return '<p>This installs LDB ' . e(INSTALLER_VERSION) . ' on this server.</p>'
        . '<p>To make sure that nobody else uses this page, open the file <code>' . e(INSTALLER_CODE_FILE) . '</code> '
        . 'on the server (FTP, SSH or your hosting file manager). It is in the same folder as this installer. Then enter the code from it.</p>'
        . '<form method="post">'
        . textField('code', 'Installer code', '', $error, 'autocomplete="off" autocapitalize="characters" spellcheck="false" required autofocus')
        . '<button>Continue</button></form>';
}

function optionsForm($code, array $errors = [])
{
    $submitted = field('step') === 'install';
    $installed = findInstallations(__DIR__);
    $html = messages(requirementNotes(), 'note');
    if (!isSecureRequest()) {
        $html .= messages(['This page is not encrypted (HTTPS). Database passwords that you type into LDB could be read on the way.'], 'note');
    }
    if ($errors !== []) {
        $html .= messages(['Please check the marked fields.'], 'error');
    }
    $html .= '<form method="post"><input type="hidden" name="step" value="install"><input type="hidden" name="code" value="' . e($code) . '">';

    if ($installed !== []) {
        $html .= '<fieldset><legend>What do you want to do?</legend>';
        $chosen = $submitted ? field('target') : '';
        foreach ($installed as $folder => $version) {
            $value = 'upgrade:' . $folder;
            $chosen = $chosen === '' ? $value : $chosen;
            $label = version_compare($version, INSTALLER_VERSION, '<')
                ? 'Upgrade LDB ' . $version . ' in "' . $folder . '"' : 'Install the files of LDB ' . $version . ' in "' . $folder . '" again';
            $html .= choice('radio', 'target', $value, $label . ' (the configuration is kept)', $chosen === $value);
        }
        $html .= choice('radio', 'target', 'new', 'Install a new copy with the settings below', $chosen === 'new') . '</fieldset>';
    }

    $hasMysql = extension_loaded('pdo_mysql') && localHost('mysql') !== null;
    $hasPgsql = extension_loaded('pdo_pgsql') && localHost('pgsql') !== null;
    $defaultFolder = file_exists(__DIR__ . '/ldb') ? 'ldb-new' : 'ldb';
    $html .= '<fieldset><legend>Folder</legend>'
        . textField('folder', 'Folder name', $submitted ? field('folder') : $defaultFolder, error($errors, 'folder'), 'required', 'It becomes the last part of the address of LDB.')
        . '</fieldset><fieldset><legend>Database servers on the login page</legend>'
        . choice('checkbox', 'local_mysql', '1', 'MySQL / MariaDB on this server', $submitted ? field('local_mysql') !== '' : $hasMysql)
        . choice('checkbox', 'local_pgsql', '1', 'PostgreSQL on this server', $submitted ? field('local_pgsql') !== '' : $hasPgsql)
        . ($hasMysql || $hasPgsql ? '' : '<p>No database server was found on this machine. Enter the host of your database below.</p>')
        . '<h2>Another server</h2>'
        . textField('host', 'Host', field('host'), error($errors, 'host'), 'autocomplete="off"', 'For example db.example.com. Many hosting providers show it next to the database password.')
        . '<p class="field"><label for="driver">Database system</label><select id="driver" name="driver">';
    foreach (driverNames() as $driver => $name) {
        $html .= '<option value="' . $driver . '"' . (field('driver') === $driver ? ' selected' : '') . '>' . e($name) . '</option>';
    }
    $html .= '</select></p>'
        . textField('port', 'Port', field('port'), error($errors, 'port'), 'inputmode="numeric" autocomplete="off"', 'Empty = the usual port.')
        . '</fieldset><fieldset><legend>SQLite files (optional)</legend>'
        . textField('sqlite_dir', 'Folder with the database files', field('sqlite_dir'), error($errors, 'sqlite_dir'), 'autocomplete="off"', 'Full path, outside of the website. Leave it empty if you do not use SQLite.')
        . textField('sqlite_password', 'Password for these files', '', error($errors, 'sqlite_password'), 'type="password" autocomplete="new-password"', 'SQLite has no users, so LDB asks for this password.')
        . '</fieldset><fieldset><legend>Safety</legend>'
        . choice('checkbox', 'read_only', '1', 'Read-only: nobody can change data with LDB', $submitted && field('read_only') !== '')
        . '</fieldset><p>LDB stores no database passwords. You can change everything later in <code>config/config.php</code>.</p>'
        . '<button>Install</button></form>';
    return $html;
}

function resultPage($folder, array $notes, $removed, $nonce)
{
    $url = rawurlencode($folder) . '/';
    if (!$removed) {
        $notes[] = 'The installer could not delete itself. Please delete ' . basename(__FILE__) . ' and ' . INSTALLER_CODE_FILE . ' now.';
    }
    return messages($notes, 'note')
        . '<p>' . ($removed ? 'The installer has deleted itself. ' : '') . 'Log in with the user name and password of your database.</p>'
        . '<p><a class="button" href="' . e($url) . '">Open LDB</a></p>'
        . '<ul class="error" role="alert" id="exposed" hidden><li>This web server ignores the <code>.htaccess</code> files of LDB, so internal files can be opened from outside. '
        . 'Point the web server at the folder <code>' . e($folder) . '/public</code> or add the rules from <code>docs/nginx.conf.example</code>.</li></ul>'
        . '<script nonce="' . e($nonce) . '">fetch(' . json_encode($url . 'composer.json') . ').then(function(r){'
        . 'if(r.ok)document.getElementById("exposed").hidden=false}).catch(function(){})</script>';
}

function isSecureRequest()
{
    $https = isset($_SERVER['HTTPS']) ? strtolower($_SERVER['HTTPS']) : '';
    $forwarded = isset($_SERVER['HTTP_X_FORWARDED_PROTO']) ? strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) : '';
    $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
    return ($https !== '' && $https !== 'off') || $forwarded === 'https' || preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/', $host) === 1;
}

function error(array $errors, $name)
{
    return isset($errors[$name]) ? $errors[$name] : '';
}

/** Text field with label, hint and error message. $attributes is trusted HTML. */
function textField($name, $label, $value, $error, $attributes = '', $hint = '')
{
    $describedBy = trim(($hint !== '' ? $name . '-hint ' : '') . ($error !== '' ? $name . '-error' : ''));
    return '<p class="field"><label for="' . $name . '">' . e($label) . '</label>'
        . '<input id="' . $name . '" name="' . $name . '" value="' . e($value) . '" ' . $attributes
        . ($describedBy !== '' ? ' aria-describedby="' . $describedBy . '"' : '') . ($error !== '' ? ' aria-invalid="true"' : '') . '>'
        . ($hint !== '' ? '<span class="hint" id="' . $name . '-hint">' . e($hint) . '</span>' : '')
        . ($error !== '' ? '<strong class="invalid" id="' . $name . '-error">' . e($error) . '</strong>' : '') . '</p>';
}

function choice($type, $name, $value, $label, $checked)
{
    return '<label class="choice"><input type="' . $type . '" name="' . $name . '" value="' . e($value) . '"' . ($checked ? ' checked' : '') . '> <span>' . e($label) . '</span></label>';
}

function page($title, $body, $nonce)
{
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="color-scheme" content="light dark"><title>' . e($title) . ' – LDB</title><style nonce="' . e($nonce) . '">'
        . ':root{color-scheme:light dark;--bg:#f4f5f7;--card:#fff;--text:#14171c;--soft:#59616e;--edge:#e0e3e8;--line:#7d8592;--accent:#1b1f27;--on:#fff;--danger:#c1121f;--danger-soft:#fdeceb;--info-soft:#e7f0fb}'
        . '@media(prefers-color-scheme:dark){:root{--bg:#101216;--card:#181b20;--text:#eceef1;--soft:#9da5b1;--edge:#2c3038;--line:#7f8896;--accent:#eceef1;--on:#14171c;--danger:#ff9a9a;--danger-soft:#3b1d20;--info-soft:#18293f}}'
        . '*{box-sizing:border-box}[hidden]{display:none!important}body{font:16px/1.5 system-ui,sans-serif;margin:0;padding:6vh 16px;background:var(--bg);color:var(--text)}'
        . 'main{max-width:38rem;margin:0 auto;padding:1.5rem;background:var(--card);border:1px solid var(--edge);border-radius:10px}'
        . 'h1{font-size:1.5rem;margin:0 0 1rem}h2{font-size:1rem;margin:1rem 0 .5rem}fieldset{border:0;border-top:1px solid var(--edge);margin:1.5rem 0 0;padding:1rem 0 0}'
        . 'legend{font-weight:600;font-size:1.125rem;padding:0 .5rem 0 0}.field{margin:0 0 1rem}.field label{display:block;font-weight:600}'
        . 'input:not([type=radio],[type=checkbox]),select{width:100%;min-height:2.75rem;padding:.5rem;font:inherit;color:inherit;background:var(--card);border:1px solid var(--line);border-radius:7px}'
        . '[aria-invalid]{border-color:var(--danger)!important;box-shadow:0 0 0 1px var(--danger)}.hint,.invalid{display:block;font-size:.875rem;color:var(--soft)}.invalid{color:var(--danger)}'
        . '.choice{display:flex;gap:.5rem;align-items:flex-start;padding:.375rem 0}.choice input{width:1.25rem;height:1.25rem;margin:.125rem 0;flex:none;accent-color:var(--accent)}'
        . 'button,.button{display:inline-block;min-height:2.75rem;padding:.625rem 1.25rem;font:inherit;font-weight:600;color:var(--on);background:var(--accent);border:0;border-radius:7px;text-decoration:none;cursor:pointer}'
        . ':focus-visible{outline:2px solid var(--text);outline-offset:2px}input:not([type=radio],[type=checkbox]):focus-visible,select:focus-visible{outline-offset:-1px}code{overflow-wrap:anywhere}'
        . '.note,.error{margin:0 0 1rem;padding:.75rem 1rem .75rem 2rem;border-radius:10px;background:var(--info-soft)}.error{background:var(--danger-soft);color:var(--danger)}</style></head><body><main><h1>'
        . e($title) . '</h1>' . $body . '</main></body></html>';
}

__halt_compiler();
