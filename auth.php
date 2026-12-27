<?php
// Gatekeeper (multi-user edition): every request except /login.php,
// /auth.php and /account.php is rewritten here by .htaccess.
//
// Public whitelist (guests may load the workbench shell + PWA assets):
//   index.html, manifest.json, sw.js, icon-192.png, icon-512.png, icon.svg,
//   airports.json (public airport code data for the lookup tool)
// Everything else (portfolio.html, portfolio.json, data/*, trex images, ...)
// is private: only an admin account session, or the legacy remember-login
// cookie during transition, may access it.
require __DIR__ . '/auth-lib.php';
require __DIR__ . '/account-lib.php';

$file = isset($_GET['file']) ? (string)$_GET['file'] : '';
$file = ltrim(str_replace('\\', '/', $file), '/');
if ($file === '') {
    $file = 'index.html';
}

// Never serve scripts or server config as files (account-lib.php included).
$lower = strtolower($file);
if (substr($lower, -4) === '.php' || basename($lower) === '.htaccess' || strpos($file, '..') !== false) {
    http_response_code(404);
    exit;
}

$publicFiles = array(
    'index.html' => true,
    'manifest.json' => true,
    'sw.js' => true,
    'icon-192.png' => true,
    'icon-512.png' => true,
    'icon.svg' => true,
    'airports.json' => true,
    'apple-touch-icon.png' => true,
);
$isPublic = isset($publicFiles[$lower]);

if (!$isPublic && !wb_is_admin_session() && !auth_is_logged_in()) {
    $isPage = (substr($lower, -5) === '.html');
    if ($isPage) {
        header('Location: /');
        exit;
    }
    http_response_code(401);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo '{"error":"login required"}';
    exit;
}

$root = realpath(__DIR__);
$path = realpath(__DIR__ . '/' . $file);
if ($root === false || $path === false || strpos($path, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($path)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Not found';
    exit;
}

$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
$mimes = array(
    'html' => 'text/html; charset=utf-8',
    'json' => 'application/json; charset=utf-8',
    'js' => 'application/javascript; charset=utf-8',
    'css' => 'text/css; charset=utf-8',
    'png' => 'image/png',
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'gif' => 'image/gif',
    'svg' => 'image/svg+xml',
    'ico' => 'image/x-icon',
    'webp' => 'image/webp',
    'txt' => 'text/plain; charset=utf-8',
);
header('Content-Type: ' . (isset($mimes[$ext]) ? $mimes[$ext] : 'application/octet-stream'));
header('X-Content-Type-Options: nosniff');
if ($lower === 'airports.json') {
    header('Cache-Control: public, max-age=86400');
} elseif ($lower === 'sw.js' || $ext === 'html' || $ext === 'json') {
    header('Cache-Control: no-store');
} elseif ($isPublic) {
    header('Cache-Control: public, max-age=86400');
} else {
    header('Cache-Control: private, max-age=86400');
}
header('Content-Length: ' . filesize($path));
readfile($path);
