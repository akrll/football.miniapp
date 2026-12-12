<?php
declare(strict_types=1);

// Router for the local PHP server; private paths are never served as files.
$root = dirname(__DIR__);
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
$file = realpath($root.$path);
$assets = realpath($root.'/assets');
if ($file !== false && is_file($file) && (
    in_array($path, ['/favicon.ico', '/robots.txt'], true) ||
    ($assets !== false && str_starts_with($file, $assets.DIRECTORY_SEPARATOR) && preg_match('/\.(js|css|png|jpe?g|gif|webp|svg|ico|woff2?|ttf)$/i', $file))
)) {
    return false;
}
require $root.'/index.php';
