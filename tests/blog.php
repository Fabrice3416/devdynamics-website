<?php
/**
 * Tests du blog — sans base de donnees.
 *
 *     php tests/blog.php
 *
 * Couvre ce qui doit tenir quoi qu'on ecrive dans un article : le HTML et
 * les liens javascript: restent inoffensifs, le code s'affiche a l'identique,
 * et l'heure d'Haiti se convertit dans les deux sens (CDC 18.4, 18.6, 18.10).
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');
set_error_handler(function ($severity, $message, $file, $line) {
    // Un avertissement de PHP (version plus recente, bibliotheque) doit se voir
    throw new ErrorException($message, 0, $severity, $file, $line);
});

$ROOT = dirname(__DIR__);
require_once $ROOT . '/api/utils/Blog.php';

$failures = 0;
$total = 0;
function check($label, $ok, $detail = '') {
    global $failures, $total;
    $total++;
    echo ($ok ? '  ok  ' : ' FAIL ') . $label . ($ok || $detail === '' ? '' : " : {$detail}") . "\n";
    if (!$ok) $failures++;
}
function section($title) { echo "\n== {$title} ==\n"; }

// ---------- Securite du contenu ----------

section('Contenu sûr');

$html = Blog::markdown("<script>alert(1)</script> et <b>gras</b>\n\n<img src=x onerror=alert(1)>");
check('HTML affiché comme du texte', !str_contains($html, '<script') && str_contains($html, '&lt;script&gt;'), $html);
check('balise img écrite à la main neutralisée', !preg_match('/<img[^>]*onerror/i', $html), $html);

foreach (['javascript:alert(1)', 'JaVaScRiPt:alert(1)', ' javascript:alert(1)', 'data:text/html,x', 'vbscript:x', 'tel:123', 'ftp://a.org', '//evil.org/x'] as $url) {
    $html = Blog::markdown("[lien]({$url})");
    check("lien {$url} sans href", !str_contains($html, 'href='), $html);
}
$html = Blog::markdown('<javascript://%0aalert(1)>');
check('lien automatique javascript sans href', !str_contains(strtolower($html), 'href="javascript'), $html);

foreach (['https://exemple.org/?a=1&b=2' => 'https://exemple.org/?a=1&amp;b=2', 'http://exemple.org' => 'http://exemple.org', 'mailto:contact@dev-dynamics.org' => 'mailto:contact@dev-dynamics.org', '/pages/contact.html' => '/pages/contact.html', '#suite' => '#suite'] as $url => $attendu) {
    $html = Blog::markdown("[lien]({$url})");
    check("lien {$url} gardé", str_contains($html, "href=\"{$attendu}\""), $html);
}

$html = Blog::markdown('[x](https://a.org" onmouseover="alert(1))');
check('guillemets dans un lien échappés', !preg_match('/<a[^>]* onmouseover=/', $html), $html);

$html = Blog::markdown('![Une image](uploads/abc123.jpg)');
check('image du site gardée, adresse absolue', str_contains($html, 'src="/uploads/abc123.jpg"') && str_contains($html, 'alt="Une image"'), $html);
$html = Blog::markdown('![Logo](/uploads/abc123.png)');
check('image du site en /uploads gardée', str_contains($html, 'src="/uploads/abc123.png"'), $html);
foreach (['https://evil.org/x.png', 'uploads/../api/.env', 'data:image/png;base64,AAAA', 'javascript:alert(1)'] as $src) {
    $html = Blog::markdown("![Texte de l'image]({$src})");
    check("image {$src} refusée", !str_contains($html, '<img') && str_contains($html, 'Texte de l'), $html);
}

// ---------- Code ----------

section('Blocs de code');

$code = "<?php\necho \"<b>x</b>\" && \$a < 3; // é\n?>";
$html = Blog::markdown("```php\n{$code}\n```");
check('bloc de code avec sa langue', str_contains($html, '<pre><code class="language-php">'), $html);
preg_match('#<code[^>]*>(.*)</code>#s', $html, $m);
check('code restitué à l\'identique', html_entity_decode($m[1] ?? '', ENT_QUOTES, 'UTF-8') === $code . "\n" || html_entity_decode($m[1] ?? '', ENT_QUOTES, 'UTF-8') === $code, $m[1] ?? $html);
check('code jamais interprété', !str_contains($html, '<b>'), $html);
$html = Blog::markdown('```" onclick="x' . "\nx\n```");
check('langue farfelue sans attribut injecté', !preg_match('/<code[^>]* onclick=/', $html), $html);
$html = Blog::markdown('Du `<i>code</i>` en ligne');
check('code en ligne échappé', str_contains($html, '<code>&lt;i&gt;code&lt;/i&gt;</code>'), $html);

// ---------- Mise en forme ----------

section('Mise en forme');

$html = Blog::markdown("# Grand titre\n\n## Titre\n\n### Sous-titre\n\nGrand\n=====");
check('aucun h1 dans le contenu', !str_contains($html, '<h1'), $html);
check('titres gardés', substr_count($html, '<h2>') === 3 && str_contains($html, '<h3>Sous-titre</h3>'), $html);
$html = Blog::markdown("| A | B |\n|---|---|\n| 1 | 2 |");
check('tableau simple', str_contains($html, '<table>') && str_contains($html, '<td>2</td>'), $html);
$html = Blog::markdown("> cité\n\n- un\n- deux\n\n1. premier\n\n**gras** et *italique*\nligne suivante");
check('citation, listes, gras, italique', str_contains($html, '<blockquote>') && str_contains($html, '<ul>') && str_contains($html, '<ol>') && str_contains($html, '<strong>gras</strong>') && str_contains($html, '<em>italique</em>'), $html);
check('un retour à la ligne compte', str_contains($html, '<br />'), $html);

// ---------- Durée de lecture ----------

section('Durée de lecture');

check('texte court : 1 minute', Blog::readingMinutes('Bonjour à tous') === 1);
check('1000 mots : 5 minutes', Blog::readingMinutes(str_repeat('mot ', 1000)) === 5);
check('accents comptés comme des lettres', Blog::readingMinutes(str_repeat('été ', 400)) === 2);

// ---------- Adresses ----------

section('Adresse courte');

check('accents et ponctuation', Blog::slug('Créer son premier site : HTML & CSS !') === 'creer-son-premier-site-html-css');
check('longueur bornée sans tiret final', strlen(Blog::slug(str_repeat('abc ', 60))) <= 120 && substr(Blog::slug(str_repeat('abc ', 60)), -1) !== '-');
check('titre sans lettre : vide', Blog::slug('!!!') === '');

// ---------- Catégories ----------

section('Catégories');

check('espaces et retours à la ligne nettoyés', Blog::validateCategory(['name' => "  Vie \n associative ", 'plural' => '']) === [['name' => 'Vie associative', 'plural' => 'Vie associative'], null]);
check('pluriel gardé', Blog::validateCategory(['name' => 'Événement', 'plural' => 'Événements'])[0]['plural'] === 'Événements');
foreach (['vide' => '', 'sans lettre' => '!!!', 'non textuel' => ['x'], 'trop long' => str_repeat('a', 61)] as $cas => $nom) {
    check("nom {$cas} refusé", Blog::validateCategory(['name' => $nom])[0] === null);
}

// ---------- Heure d'Haïti ----------

section('Heure d\'Haïti');

check('hiver : UTC-5', Blog::toUtc('2026-12-03T14:30') === '2026-12-03 19:30:00', (string) Blog::toUtc('2026-12-03T14:30'));
check('été : UTC-4', Blog::toUtc('2026-07-01T09:00') === '2026-07-01 13:00:00', (string) Blog::toUtc('2026-07-01T09:00'));
check('aller-retour', Blog::localInput('2026-12-03 19:30:00') === '2026-12-03T14:30');
check('date invalide refusée', Blog::toUtc('2026-02-30T10:00') === null && Blog::toUtc('demain') === null && Blog::toUtc('') === null);
check('date en français', Blog::frenchDate('2026-12-03 19:30:00') === '3 décembre 2026');
check('premier du mois', Blog::frenchDate('2027-01-01 15:00:00') === '1er janvier 2027');
check('date et heure', Blog::frenchDateTime('2026-12-03 19:30:00') === '3 décembre 2026 à 14 h 30');
check('minuit UTC reste la veille à Haïti', Blog::frenchDate('2026-12-04 02:00:00') === '3 décembre 2026');

// ---------- Adresse du site ----------

section('Adresse du site');

$_SERVER['HTTP_HOST'] = 'dev-dynamics.org';
check('domaine connu', Blog::siteUrl() === 'https://dev-dynamics.org');
$_SERVER['HTTP_HOST'] = 'www.dev-dynamics.org';
check('www connu', Blog::siteUrl() === 'https://www.dev-dynamics.org');
$_SERVER['HTTP_HOST'] = 'evil.org';
check('Host inconnu ignoré (lien de réinitialisation)', Blog::siteUrl() === 'https://dev-dynamics.org');
$_SERVER['HTTP_HOST'] = 'dev-dynamics.org.evil.org';
check('Host qui imite le domaine ignoré', Blog::siteUrl() === 'https://dev-dynamics.org');
$_SERVER['HTTP_HOST'] = '127.0.0.1:8770';
check('machine locale', Blog::siteUrl() === 'http://127.0.0.1:8770');

echo "\n" . ($failures ? "{$failures} echec(s) sur {$total}\n" : "Tout est bon ({$total} contrôles).\n");
exit($failures ? 1 : 0);
