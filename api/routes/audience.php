<?php
/**
 * Mesure d'audience sans cookie
 *
 * POST /api/audience        - Compter une page vue (public)
 * GET  /api/admin/audience  - Pages vues sur 7 et 30 jours (admin)
 *
 * Un compteur par page et par jour, rien sur le visiteur : aucun bandeau de
 * consentement n'est donc necessaire.
 */

require_once __DIR__ . '/../utils/RateLimit.php';
require_once __DIR__ . '/../utils/Blog.php';

const AUDIENCE_PAGES = ['a-propos', 'realisations', 'essor', 'partenaires', 'soutenir', 'contact', 'confidentialite', 'conditions'];
const AUDIENCE_MAX_PER_HOUR = 300;

/**
 * La page comptee, ou null. Seules les pages qui existent comptent : sans
 * cela, n'importe qui pourrait remplir la table d'adresses inventees.
 */
function audience_path($db, $path, $project) {
    if (!is_string($path)) return null;
    if ($path === '/' || $path === '/index.html') return '/';
    if ($path === '/blog' || $path === '/blog/') return '/blog/';
    if (preg_match('#^/pages/([a-z-]+)\.html$#', $path, $m)) {
        if (in_array($m[1], AUDIENCE_PAGES, true)) return $path;
        if ($m[1] === 'realisation' && is_string($project) && preg_match('/^[a-z0-9-]{1,120}$/', $project)
            && $db->fetchOne("SELECT id FROM projects WHERE slug = ? AND status = 'published' LIMIT 1", [$project])) {
            return "/pages/realisation.html?p={$project}";
        }
        return null;
    }
    if (preg_match('#^/blog/([a-z0-9-]{1,140})/?$#', $path, $m) && Blog::findVisible($db, $m[1])) {
        return '/blog/' . $m[1];
    }
    return null;
}

function audience_day($daysAgo = 0) {
    return (new DateTime("-{$daysAgo} days", new DateTimeZone(BLOG_TIMEZONE)))->format('Y-m-d');
}

$router = Router::getInstance();
$db = Database::getInstance();

$router->post('\/audience', function($params) use ($db) {
    $body = Router::getBody();
    // Une panne du compteur ne regarde pas le visiteur
    try {
        $path = audience_path($db, $body['path'] ?? null, $body['project'] ?? null);
        if ($path !== null && !rate_limited($db, 'audience', AUDIENCE_MAX_PER_HOUR, 3600)) {
            $db->query(
                "INSERT INTO audience_days (day, path, views) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE views = views + 1",
                [audience_day(), $path]
            );
        }
    } catch (Exception $e) {
        error_log('audience : ' . $e->getMessage());
    }
    Response::success(null);
});

$router->get('\/admin/audience', function($params) use ($db) {
    try {
        $totals = $db->fetchOne(
            "SELECT COALESCE(SUM(IF(day > ?, views, 0)), 0) AS week, COALESCE(SUM(views), 0) AS month FROM audience_days WHERE day > ?",
            [audience_day(7), audience_day(30)]
        );
        $pages = $db->fetchAll(
            "SELECT path, SUM(views) AS views FROM audience_days WHERE day > ? GROUP BY path ORDER BY views DESC, path LIMIT 10",
            [audience_day(30)]
        );
    } catch (Exception $e) {
        if (strpos($e->getMessage(), 'audience_days') !== false) {
            Response::error("La mesure d'audience demande le script api/sql/refonte_08_audience.sql", 409);
        }
        Response::error('Lecture impossible : ' . $e->getMessage(), 500);
    }
    Response::success([
        'week' => (int) $totals['week'],
        'month' => (int) $totals['month'],
        'pages' => array_map(fn($row) => ['path' => $row['path'], 'views' => (int) $row['views']], $pages),
    ]);
}, ['adminMiddleware']);
