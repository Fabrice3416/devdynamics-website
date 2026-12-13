<?php
/**
 * Tests du site public refondu — s'executent sans navigateur ni base de donnees.
 *
 *     php tests/design.php
 *
 * Couvre ce qui s'etait degrade en silence sur l'ancien site : les contrastes,
 * le mode sombre, les emojis, les pieds de page divergents et les liens morts.
 */

$ROOT = dirname(__DIR__);
$failures = 0;
$check = function ($label, $ok, $detail = '') use (&$failures) {
    echo ($ok ? '  ok  ' : ' FAIL ') . $label . ($ok || $detail === '' ? '' : " : {$detail}") . "\n";
    if (!$ok) $failures++;
};

// Pages du nouveau site. A etendre a chaque phase.
$pages = array_map(fn($p) => "{$ROOT}/{$p}", [
    'index.html', 'pages/a-propos.html', 'pages/essor.html', 'pages/soutenir.html',
    'pages/contact.html', 'pages/confidentialite.html', 'pages/realisations.html', 'pages/realisation.html', 'pages/formulaire.html', 'pages/partenaires.html', 'pages/temoignage.html', 'pages/mot-de-passe.html', 'pages/conditions.html', '404.html',
]);
// Liens du menu vers des pages des phases suivantes. A vider avant la bascule.
$aVenir = [];

$css = file_get_contents("{$ROOT}/css/site.css");
$cssAdmin = file_get_contents("{$ROOT}/css/pages/admin.css");

// ---------- Contrastes ----------

function luminance($hex) {
    $c = array_map(function ($v) {
        $v = hexdec($v) / 255;
        return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
    }, str_split(ltrim($hex, '#'), 2));
    return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
}
function ratio($a, $b) {
    [$hi, $lo] = [max(luminance($a), luminance($b)), min(luminance($a), luminance($b))];
    return ($hi + 0.05) / ($lo + 0.05);
}
function tokens($block) {
    preg_match_all('/--([a-z-]+):\s*(#[0-9a-f]{6})/i', $block, $m);
    return array_combine($m[1], $m[2]);
}

preg_match('/^:root \{(.*?)^\}/ms', $css, $clair);
preg_match('/:root\[data-theme="dark"\] \{(.*?)^\}/ms', $css, $sombre);
$light = tokens($clair[1]);
$modes = ['clair' => $light, 'sombre' => array_merge($light, tokens($sombre[1]))];

// texte, fond, seuil
$paires = [
    ['text', 'surface', 4.5], ['text', 'surface-alt', 4.5],
    ['text-muted', 'surface', 4.5], ['text-muted', 'surface-alt', 4.5],
    ['link', 'surface', 4.5], ['link', 'surface-alt', 4.5],
    ['on-primary', 'primary', 4.5], ['on-primary', 'primary-hover', 4.5],
    ['primary-hover', 'on-primary', 4.5],
    ['on-accent', 'accent', 4.5], ['on-accent', 'accent-hover', 4.5],
    ['on-primary-soft', 'primary-soft', 4.5],
    ['footer-text', 'footer-bg', 4.5], ['footer-muted', 'footer-bg', 4.5],
    ['danger', 'surface', 4.5], ['success', 'surface', 4.5],
    ['footer-text', 'sidebar-hover', 4.5],
    ['border', 'surface', 1.2],
    ['on-logo-plate', 'logo-plate', 4.5],
    ['code-text', 'code-bg', 4.5], ['syn-keyword', 'code-bg', 4.5], ['syn-string', 'code-bg', 4.5],
    ['syn-comment', 'code-bg', 4.5], ['syn-number', 'code-bg', 4.5], ['syn-title', 'code-bg', 4.5],
    ['syn-attr', 'code-bg', 4.5], ['text', 'code-bg', 4.5],
];
foreach ($modes as $mode => $t) {
    foreach ($paires as [$fg, $bg, $min]) {
        $r = ratio($t[$fg], $t[$bg]);
        $check("{$mode} : {$fg} sur {$bg}", $r >= $min, sprintf('%.2f:1, minimum %.1f', $r, $min));
    }
}

// Les deux blocs sombres (reglage de l'appareil et attribut) doivent rester identiques
preg_match('/@media \(prefers-color-scheme: dark\) \{\s*:root:not\(\[data-theme="light"\]\) \{(.*?)\}/s', $css, $auto);
$check('mode sombre : les deux definitions concordent', tokens($auto[1]) === tokens($sombre[1]));

// ---------- Couleurs en dur ----------

$regles = preg_replace('/\/\*.*?\*\//s', '', $css);
$regles = preg_replace('/^:root[^{]*\{.*?^\}/ms', '', $regles);
$regles = preg_replace('/@media \(prefers-color-scheme: dark\) \{\s*:root:not\(\[data-theme="light"\]\) \{.*?\}\s*\}/s', '', $regles);
preg_match_all('/#[0-9a-f]{3,8}\b(?![^{]*\{)|\b(?:white|black)\b(?![^{]*\{)|rgba?\(/i', $regles, $durs);
$check('aucune couleur en dur hors des variables', !$durs[0], implode(', ', array_unique($durs[0])));
preg_match_all('/#[0-9a-f]{3,8}\b(?![^{]*\{)|\b(?:white|black)\b(?![^{]*\{)|rgba?\(/i', preg_replace('/\/\*.*?\*\//s', '', $cssAdmin), $dursAdmin);
$check('admin : aucune couleur en dur', !$dursAdmin[0], implode(', ', array_unique($dursAdmin[0])));

// ---------- Pages ----------

$emoji = '/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE0F}\x{2B50}\x{2705}\x{2B06}]/u';
foreach (array_merge($pages, ["{$ROOT}/pages/admin-dashboard.html", "{$ROOT}/pages/admin-login.html", "{$ROOT}/pages/presence.html", "{$ROOT}/css/pages/admin.css", "{$ROOT}/js/pages/admin-dashboard.js", "{$ROOT}/js/pages/admin-login.js", "{$ROOT}/js/utils.js", "{$ROOT}/js/api.js", "{$ROOT}/css/site.css", "{$ROOT}/js/site.js", "{$ROOT}/js/pages/realisations.js", "{$ROOT}/js/pages/admin-projects.js", "{$ROOT}/js/pages/formulaire.js", "{$ROOT}/js/pages/admin-forms.js", "{$ROOT}/js/pages/vitrine.js", "{$ROOT}/js/pages/admin-modules.js", "{$ROOT}/js/pages/admin-blog.js", "{$ROOT}/js/pages/blog.js", "{$ROOT}/js/pages/mot-de-passe.js", "{$ROOT}/blog/index.php", "{$ROOT}/blog/article.php", "{$ROOT}/api/utils/BlogLayout.php", "{$ROOT}/api/routes/blog.php", "{$ROOT}/api/routes/newsletter.php", "{$ROOT}/api/utils/Newsletter.php", "{$ROOT}/blog/newsletter.php", "{$ROOT}/js/pages/admin-newsletter.js"]) as $fichier) {
    $check('aucun emoji : ' . basename($fichier), !preg_match($emoji, file_get_contents($fichier)));
}

foreach ($pages as $page) {
    $nom = basename($page);
    $html = file_get_contents($page);
    $check("{$nom} : une seule balise h1", substr_count($html, '<h1') === 1);
    $check("{$nom} : viewport et description", str_contains($html, 'name="viewport"') && str_contains($html, 'name="description"'));
    $check("{$nom} : icones servies par le site", preg_match('#css/icons\.css\?v=\d+#', $html) && !str_contains($html, 'cdn.jsdelivr.net'));
    $check("{$nom} : aucune mention retiree", !preg_match('/sponsor|programmes?\b|\bcours\b|K[eè]sKl[eè]|Bous[oò]l|Koul[eè]|500 [ée]tudiants/iu', strip_tags($html)));

    preg_match_all('/(?:href|src)="([^"#]+)"/', $html, $liens);
    foreach (array_unique($liens[1]) as $lien) {
        if (preg_match('#^(https?:|mailto:|tel:)#', $lien)) continue;
        $chemin = preg_replace('/\?.*$/', '', $lien);
        if (in_array(basename($chemin), $aVenir, true)) continue;
        // Un dossier (blog/) sert son index.php
        $cible = ($chemin[0] === '/' ? $ROOT : dirname($page)) . '/' . ltrim($chemin, '/') . (str_ends_with($chemin, '/') ? 'index.php' : '');
        $check("{$nom} : lien {$chemin}", is_file($cible));
    }
}

// Apercu au partage, adresse de reference et appel a l'action
foreach ($pages as $page) {
    $nom = basename($page);
    $html = file_get_contents($page);
    if (in_array($nom, ['404.html', 'mot-de-passe.html'], true)) continue;
    $check("{$nom} : aperçu au partage", str_contains($html, 'property="og:title"') && str_contains($html, 'assets/images/partage.png"'));
    if (!str_contains($html, 'noindex') && $nom !== 'realisation.html') {
        $check("{$nom} : adresse de référence", substr_count($html, 'rel="canonical"') === 1);
        $check("{$nom} : figure au plan du site", $nom === 'index.html' || str_contains(file_get_contents("{$ROOT}/sitemap.php"), "/pages/{$nom}"));
    }
}
foreach (['index', 'a-propos', 'realisations', 'realisation', 'essor', 'partenaires', 'contact', 'soutenir'] as $nom) {
    $html = file_get_contents($nom === 'index' ? "{$ROOT}/index.html" : "{$ROOT}/pages/{$nom}.html");
    preg_match('#<main.*</main>#s', $html, $main);
    $check("{$nom} : un appel à l'action", str_contains($main[0], 'class="btn'));
}
[$largeur, $hauteur] = getimagesize("{$ROOT}/assets/images/partage.png");
$check('image de partage en 1200 x 630', $largeur === 1200 && $hauteur === 630);
$check('favicon léger', filesize("{$ROOT}/favicon.ico") < 10000 && filesize("{$ROOT}/assets/images/favicon.png") < 10000);
foreach (glob("{$ROOT}/{index.html,404.html,pages/*.html,js/pages/*.js,blog/*.php,api/utils/BlogLayout.php}", GLOB_BRACE) as $fichier) {
    $code = preg_replace('/<\?=.*?\?>/s', '', file_get_contents($fichier));
    preg_match_all('/<img\b[^>]*>/', $code, $images);
    $sans = array_filter($images[0], fn($img) => !str_contains($img, 'alt='));
    $check(basename($fichier) . ' : images avec texte alternatif', !$sans, implode(' ', $sans));
}

// La police ne contient que les icones utilisees : une nouvelle demande tools/build-icons.py
$iconsCss = file_get_contents("{$ROOT}/css/icons.css");
$manquantes = [];
foreach (glob("{$ROOT}/{*.html,pages/*.html,js/*.js,js/pages/*.js,blog/*.php,api/utils/BlogLayout.php,tools/layout/*.html}", GLOB_BRACE) as $fichier) {
    preg_match_all('/\bti-[a-z0-9-]+/', file_get_contents($fichier), $icones);
    foreach ($icones[0] as $icone) {
        if (!str_contains($iconsCss, ".{$icone}:before")) $manquantes[$icone] = basename($fichier);
    }
}
$check('toutes les icones utilisees sont dans la police', !$manquantes, json_encode($manquantes));
$check('police d\'icones legere', filesize("{$ROOT}/assets/fonts/icones.woff2") < 40000);

foreach (['formulaire', 'temoignage'] as $page) {
    $check("{$page}.html : non indexee", str_contains(file_get_contents("{$ROOT}/pages/{$page}.html"), 'noindex'));
}

// Les redirections des anciennes adresses visent des pages qui existent, jamais une page gardee
$htaccess = file_get_contents("{$ROOT}/.htaccess");
$check('page 404 du site branchée', str_contains($htaccess, 'ErrorDocument 404 /404.html'));
$check('HTTPS mémorisé par le navigateur', str_contains($htaccess, 'Strict-Transport-Security'));
preg_match_all('#RedirectMatch 301 \S+ /(\S+)#', $htaccess, $cibles);
foreach (array_unique($cibles[1]) as $cible) {
    $check("redirection vers {$cible}", is_file("{$ROOT}/{$cible}" . (str_ends_with($cible, '/') ? 'index.php' : '')));
}
preg_match_all('#RedirectMatch 301 \^/pages/\(?([a-z|-]+)\)?\\\\.html#', $htaccess, $anciennes);
foreach (explode('|', implode('|', $anciennes[1])) as $ancienne) {
    $check("ancienne adresse bien retirée : {$ancienne}", !is_file("{$ROOT}/pages/{$ancienne}.html"));
}
$check('toutes les anciennes adresses sont lues', count(explode('|', implode('|', $anciennes[1]))) === 21);

foreach (['tests', 'tools', 'api/lib', 'api/routes', 'api/utils', 'api/middleware', 'api/config'] as $interne) {
    $check("{$interne}/ fermé au web", str_contains((string) @file_get_contents("{$ROOT}/{$interne}/.htaccess"), 'Require all denied'));
}

exec('php ' . escapeshellarg("{$ROOT}/tools/build-layout.php") . ' --check', $sortie, $code);
$check('en-tete et pied de page a jour dans toutes les pages', $code === 0, implode(' ', $sortie));

echo $failures ? "\n{$failures} echec(s)\n" : "\nTout est bon.\n";
exit($failures ? 1 : 0);
