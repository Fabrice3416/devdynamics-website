<?php
// Routeur de php -S pour tests/recette.php : reproduit les renvois de
// api/.htaccess et les reecritures du blog du .htaccess racine.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$root = dirname(__DIR__);

if (strpos($path, '/api/') === 0) {
    $_SERVER['SCRIPT_NAME'] = '/api/index.php';
    require $root . '/api/index.php';
    return true;
}
if ($path === '/blog' || $path === '/blog/') {
    require $root . '/blog/index.php';
    return true;
}
if ($path === '/blog/rss.xml') {
    require $root . '/blog/rss.php';
    return true;
}
if ($path === '/sitemap.xml') {
    require $root . '/sitemap.php';
    return true;
}
if (preg_match('#^/blog/([a-z0-9-]+)/?$#', $path, $m)) {
    $_GET['slug'] = $m[1];
    require $root . '/blog/article.php';
    return true;
}
return false;
