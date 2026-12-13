<?php
/**
 * Gabarit des pages PHP du blog.
 *
 * L'en-tete et le pied de page sont lus dans tools/layout/, le modele que
 * tools/build-layout.php recopie dans les pages HTML : le blog ne peut donc
 * pas deriver du reste du site. Le numero de version des feuilles de style
 * est lu dans index.html, que tools/bump-assets-version.php tient a jour.
 */

function blog_e($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function blog_asset_version() {
    static $version = null;
    if ($version === null) {
        $index = @file_get_contents(dirname(__DIR__, 2) . '/index.html');
        $version = ($index && preg_match('/site\.css\?v=(\d+)/', $index, $m)) ? $m[1] : '1';
    }
    return $version;
}

function blog_layout_part($name) {
    $html = rtrim((string) file_get_contents(dirname(__DIR__, 2) . "/tools/layout/{$name}.html"));
    $html = str_replace('{{root}}', '/', $html);
    // Toutes les pages du blog marquent « Blog » comme page en cours
    return preg_replace_callback('/ data-nav="([^"]+)"/', fn($m) => $m[1] === 'blog' ? ' aria-current="page"' : '', $html);
}

/**
 * $page : title, description, canonical (chemin), image (chemin uploads/...),
 * type (website ou article), published (UTC), noindex.
 */
function blog_page_start(array $page) {
    $site = Blog::siteUrl();
    $v = blog_asset_version();
    $title = $page['title'];
    $description = $page['description'] ?? 'Les nouvelles des projets de DevDynamics et des articles techniques.';
    $image = $site . '/' . ltrim($page['image'] ?? 'assets/images/partage.png', '/');
    $canonical = isset($page['canonical']) ? $site . $page['canonical'] : null;

    header('Content-Type: text/html; charset=utf-8');
    echo "<!DOCTYPE html>\n<html lang=\"fr\">\n<head>\n";
    echo "  <meta charset=\"UTF-8\">\n  <meta name=\"viewport\" content=\"width=device-width, initial-scale=1.0\">\n";
    echo '  <title>' . blog_e($title) . "</title>\n";
    echo '  <meta name="description" content="' . blog_e($description) . "\">\n";
    if (!empty($page['noindex'])) echo "  <meta name=\"robots\" content=\"noindex\">\n";
    if ($canonical) echo '  <link rel="canonical" href="' . blog_e($canonical) . "\">\n";
    echo '  <link rel="alternate" type="application/rss+xml" title="DevDynamics Blog" href="' . blog_e($site) . "/blog/rss.xml\">\n";
    // Ce que WhatsApp et Facebook lisent pour l'apercu d'un lien partage
    echo '  <meta property="og:site_name" content="DevDynamics">' . "\n";
    echo '  <meta property="og:locale" content="fr_FR">' . "\n";
    echo '  <meta property="og:type" content="' . blog_e($page['type'] ?? 'website') . "\">\n";
    echo '  <meta property="og:title" content="' . blog_e($page['share_title'] ?? $title) . "\">\n";
    echo '  <meta property="og:description" content="' . blog_e($description) . "\">\n";
    echo '  <meta property="og:image" content="' . blog_e($image) . "\">\n";
    if ($canonical) echo '  <meta property="og:url" content="' . blog_e($canonical) . "\">\n";
    if (!empty($page['published'])) {
        echo '  <meta property="article:published_time" content="' . blog_e(gmdate('c', strtotime($page['published'] . ' UTC'))) . "\">\n";
    }
    echo '  <meta name="twitter:card" content="summary_large_image">' . "\n";
    echo "  <link rel=\"icon\" type=\"image/png\" href=\"/assets/images/favicon.png\">\n  <link rel=\"apple-touch-icon\" href=\"/assets/images/apple-touch-icon.png\">\n";
    echo "  <link rel=\"stylesheet\" href=\"/css/icons.css?v={$v}\">\n";
    echo "  <link rel=\"stylesheet\" href=\"/css/site.css?v={$v}\">\n";
    echo "  <script>document.documentElement.classList.add('js');</script>\n";
    echo "</head>\n<body>\n  " . blog_layout_part('header') . "\n\n  <main id=\"contenu\">\n";
}

function blog_page_end(array $scripts = []) {
    $v = blog_asset_version();
    echo "  </main>\n\n  " . blog_layout_part('footer') . "\n\n";
    echo "  <script src=\"/js/api.js?v={$v}\"></script>\n  <script src=\"/js/site.js?v={$v}\"></script>\n";
    foreach ($scripts as $script) {
        echo '  <script src="' . blog_e($script) . (str_contains($script, '?') ? '' : "?v={$v}") . "\" defer></script>\n";
    }
    echo "</body>\n</html>\n";
}

/** Page d'erreur complete, avec le bon code HTTP. */
function blog_error_page($code, $title, $message) {
    http_response_code($code);
    blog_page_start(['title' => "{$title} | DevDynamics Blog", 'noindex' => true]);
    echo '    <div class="page-head"><div class="container">' . "\n";
    echo '      <nav class="breadcrumb" aria-label="Fil d\'Ariane"><ol><li><a href="/index.html">Accueil</a></li><li><a href="/blog/">Blog</a></li></ol></nav>' . "\n";
    echo '      <h1>' . blog_e($title) . "</h1>\n      <p>" . blog_e($message) . "</p>\n    </div></div>\n";
    echo '    <section class="section"><div class="container"><a class="btn btn-primary" href="/blog/">Voir tous les articles</a></div></section>' . "\n";
    blog_page_end();
    exit;
}

/** La base, ou une page d'erreur lisible si elle ne repond pas. */
function blog_database() {
    try {
        return Database::getInstance();
    } catch (Exception $e) {
        blog_error_page(503, 'Blog indisponible', 'Le blog ne peut pas être affiché pour le moment. Réessayez dans un instant.');
    }
}

function blog_card(array $post) {
    $cover = $post['cover_url']
        ? '<img class="post-cover" src="/' . blog_e($post['cover_url']) . '" alt="" loading="lazy" width="640" height="336">'
        : '';
    return '<article class="card card-link post-card">' . $cover
        . '<span class="tag">' . blog_e($post['type_label']) . '</span>'
        . '<h3><a class="post-link" href="' . blog_e($post['url']) . '">' . blog_e($post['title']) . '</a></h3>'
        . '<p class="card-meta"><i class="ti ti-calendar" aria-hidden="true"></i> ' . blog_e($post['date_label'])
        . ' <span aria-hidden="true">·</span> ' . (int) $post['reading_minutes'] . ' min de lecture</p>'
        . '<p>' . blog_e($post['summary']) . '</p></article>';
}

/**
 * Formulaire d'inscription a la newsletter (CDC 19.2). Un simple POST vers
 * blog/newsletter.php : il fonctionne sans JavaScript.
 */
function blog_newsletter_form(array $categories) {
    $choices = '';
    foreach ($categories as $slug => $category) {
        $choices .= '
              <label><input type="checkbox" name="categories[]" value="' . blog_e($slug) . '" checked> ' . blog_e($category['plural']) . '</label>';
    }
    return '<aside class="newsletter-box" aria-labelledby="newsletter-title">
          <h2 id="newsletter-title">Recevoir les nouveaux articles</h2>
          <p>Un e-mail à chaque nouvel article, selon vos choix. En gardant tout coché, vous recevrez aussi les catégories à venir. Désinscription en un clic.</p>
          <form class="newsletter-form" method="post" action="/blog/newsletter.php">
            <input type="hidden" name="action" value="subscribe">
            <div class="hp" aria-hidden="true"><label for="newsletter-website">Ne pas remplir</label><input type="text" id="newsletter-website" name="website" tabindex="-1" autocomplete="off"></div>
            <div class="newsletter-row">
              <label class="sr-only" for="newsletter-email">Votre adresse e-mail</label>
              <input type="email" id="newsletter-email" name="email" maxlength="100" placeholder="Votre adresse e-mail" autocomplete="email" required>
              <button type="submit" class="btn btn-primary">S\'abonner</button>
            </div>
            <div class="newsletter-types">' . $choices . '
            </div>
          </form>
        </aside>';
}
