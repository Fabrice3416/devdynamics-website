<?php
/**
 * /sitemap.xml — le plan du site pour les moteurs de recherche, produit a
 * chaque demande : pages fixes, realisations publiees et articles visibles.
 * Un article programme n'y entre qu'a son heure (CDC 18.6).
 */

date_default_timezone_set('UTC');
ini_set('display_errors', '0');

require_once __DIR__ . '/api/config/database.php';
require_once __DIR__ . '/api/utils/Blog.php';

$site = Blog::siteUrl();
$urls = [];
foreach (['/', '/pages/a-propos.html', '/pages/realisations.html', '/pages/essor.html', '/pages/partenaires.html',
          '/pages/soutenir.html', '/pages/contact.html', '/pages/confidentialite.html', '/pages/conditions.html', '/blog/'] as $path) {
    $urls[] = [$site . $path, null];
}

try {
    $db = Database::getInstance();
    foreach ($db->fetchAll("SELECT slug FROM projects WHERE status = 'published' AND slug <> 'essor' ORDER BY slug") as $project) {
        $urls[] = [$site . '/pages/realisation.html?p=' . rawurlencode($project['slug']), null];
    }
    foreach (Blog::visible($db, ['limit' => 100]) as $post) {
        $urls[] = [$site . $post['url'], substr($post['publish_at'], 0, 10)];
    }
} catch (Exception $e) {
    // Sans la base, le plan garde au moins les pages fixes
    error_log('sitemap : ' . $e->getMessage());
}

$x = fn($value) => htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
header('Content-Type: application/xml; charset=utf-8');
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
foreach ($urls as [$loc, $lastmod]) {
    echo '  <url><loc>' . $x($loc) . '</loc>' . ($lastmod ? '<lastmod>' . $x($lastmod) . '</lastmod>' : '') . "</url>\n";
}
echo "</urlset>\n";
