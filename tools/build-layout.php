<?php
/**
 * Recopie l'en-tete et le pied de page dans les pages du site public.
 *
 *     php tools/build-layout.php          # met les pages a jour
 *     php tools/build-layout.php --check  # dit seulement si une page a derive
 *
 * Pourquoi cet outil existe : le site est en HTML statique, sans etape de
 * construction. Recopies a la main, l'ancien site avait fini avec trois pieds
 * de page differents. Le modele vit dans tools/layout/ et les pages portent des
 * reperes <!-- layout:header --> ... <!-- /layout:header -->.
 */

/**
 * Balises lues par WhatsApp, Facebook et les moteurs de recherche, tirees du
 * titre et de la description de la page : elles ne peuvent pas en deriver.
 */
function bloc_partage($html, $nom) {
    preg_match('#<title>(.*?)</title>#s', $html, $titre);
    preg_match('#<meta name="description" content="([^"]*)"#', $html, $description);
    $adresse = SITE . ($nom === 'index.html' ? '/' : "/pages/{$nom}");
    $lignes = [
        '<meta property="og:site_name" content="DevDynamics">',
        '<meta property="og:locale" content="fr_FR">',
        '<meta property="og:type" content="website">',
        '<meta property="og:title" content="' . str_replace(' | DevDynamics', '', $titre[1]) . '">',
        '<meta property="og:description" content="' . $description[1] . '">',
        '<meta property="og:image" content="' . SITE . '/assets/images/partage.png">',
        '<meta property="og:image:width" content="1200">',
        '<meta property="og:image:height" content="630">',
        '<meta name="twitter:card" content="summary_large_image">',
    ];
    // Ces pages changent avec leur parametre ?p= ou ?f= : une adresse unique les confondrait
    if (!str_contains($html, 'noindex') && $nom !== 'realisation.html') {
        $lignes[] = '<meta property="og:url" content="' . $adresse . '">';
        $lignes[] = '<link rel="canonical" href="' . $adresse . '">';
    }
    return implode('', array_map(fn($ligne) => "  {$ligne}\n", $lignes));
}

const SITE = 'https://dev-dynamics.org';

$racine = dirname(__DIR__);
$verifierSeulement = in_array('--check', $argv, true);

$pages = array_merge([$racine . '/index.html', $racine . '/404.html'], glob($racine . '/pages/*.html') ?: []);
$derives = 0;

foreach ($pages as $page) {
    $avant = file_get_contents($page);
    if (strpos($avant, '<!-- layout:header -->') === false) continue;

    $nom = basename($page);
    // La page 404 s'affiche a n'importe quelle adresse : ses liens partent de la racine
    $racineRelative = $nom === '404.html' ? '/' : (basename(dirname($page)) === 'pages' ? '../' : '');
    $apres = preg_replace_callback(
        '#<!-- layout:share -->.*?<!-- /layout:share -->#s',
        fn() => "<!-- layout:share -->\n" . bloc_partage($avant, $nom) . "  <!-- /layout:share -->",
        $avant
    );

    foreach (['header', 'footer'] as $bloc) {
        $modele = rtrim(file_get_contents(__DIR__ . "/layout/{$bloc}.html"));
        $modele = str_replace('{{root}}', $racineRelative, $modele);
        // La page en cours est marquee pour les lecteurs d'ecran comme pour la vue
        $modele = preg_replace_callback('/ data-nav="([^"]+)"/', function ($m) use ($nom) {
            return $m[1] === $nom ? ' aria-current="page"' : '';
        }, $modele);
        $apres = preg_replace_callback(
            "#<!-- layout:{$bloc} -->.*?<!-- /layout:{$bloc} -->#s",
            fn() => "<!-- layout:{$bloc} -->\n  {$modele}\n  <!-- /layout:{$bloc} -->",
            $apres
        );
    }

    if ($apres !== $avant) {
        $derives++;
        echo ($verifierSeulement ? 'A jour requis : ' : 'Mise a jour : ') . $nom . "\n";
        if (!$verifierSeulement) file_put_contents($page, $apres);
    }
}

echo $derives ? "{$derives} page(s) concernee(s).\n" : "Toutes les pages sont a jour.\n";
exit($verifierSeulement && $derives ? 1 : 0);
