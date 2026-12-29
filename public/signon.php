<?php

declare(strict_types=1);

// Direct login for control panels: a panel page POSTs user/password (+ preset …) as a form.
// Off by default (direct_login, direct_login_origins); see docs/sso.md. Never logs the password;
// failures show a generic page.
$root = dirname(__DIR__);
if (is_file($root . '/vendor/autoload.php')) {
    require $root . '/vendor/autoload.php';
} else {
    require $root . '/src/autoload.php';
}

/** @var \Ldb\Config $config */
$config = require $root . '/src/bootstrap.php';

try {
    $request = \Ldb\Http\Request::fromGlobals();
    $response = (new \Ldb\Auth\DirectLoginEndpoint($config))->handle($request);
} catch (\Throwable $e) {
    // Messages of these exceptions never contain the password (it is not passed to them).
    error_log('[ldb] Direct login error: ' . get_class($e) . ': ' . $e->getMessage());
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    http_response_code($e instanceof \Ldb\Http\ApiException ? $e->getHttpStatus() : 500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Sign-on failed.\n";
    exit;
}
$response->send();
