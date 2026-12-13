<?php
/**
 * Tests de la newsletter du blog — sans base de donnees.
 *
 *     php tests/newsletter.php
 *
 * Le parcours complet (inscription, confirmation, envoi par lots, plafond,
 * desinscription) est essaye contre une vraie base par tests/recette.php.
 */

error_reporting(E_ALL);
set_error_handler(function ($severity, $message, $file, $line) {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

$ROOT = dirname(__DIR__);
require_once $ROOT . '/api/utils/Newsletter.php';

$failures = 0;
$total = 0;
function check($label, $ok, $detail = '') {
    global $failures, $total;
    $total++;
    echo ($ok ? '  ok  ' : ' FAIL ') . $label . ($ok || $detail === '' ? '' : " : {$detail}") . "\n";
    if (!$ok) $failures++;
}

$_SERVER['HTTP_HOST'] = 'dev-dynamics.org';

echo "== Adresses\n";
check('minuscules et espaces retirés', Newsletter::normalizeEmail('  Marie@Exemple.ORG ') === 'marie@exemple.org');
check('adresse invalide refusée', Newsletter::normalizeEmail('pas-une-adresse') === null);
check('adresse trop longue refusée', Newsletter::normalizeEmail(str_repeat('a', 95) . '@b.org') === null);
check('valeur non textuelle refusée', Newsletter::normalizeEmail(['a@b.org']) === null);

echo "== Catégories\n";
$categories = ['actualite' => ['plural' => 'Actualités'], 'tutoriel' => ['plural' => 'Tutoriels'], 'evenement' => ['plural' => 'Événements']];
check('plusieurs, dans l\'ordre du blog', Newsletter::picked(['categories' => ['evenement', 'actualite']], $categories) === ['actualite', 'evenement']);
check('catégorie inconnue ignorée', Newsletter::picked(['categories' => ['autre']], $categories) === []);
check('saisie mal formée ignorée', Newsletter::picked(['categories' => 'tutoriel'], $categories) === [] && Newsletter::picked(['categories' => [['tutoriel']]], $categories) === [] && Newsletter::picked([], $categories) === []);
check('libellés', Newsletter::labels(['actualite', 'evenement'], $categories) === 'Actualités, Événements');

echo "== Liens\n";
$token = str_repeat('ab', 32);
check('lien de gestion', Newsletter::link($token) === "https://dev-dynamics.org/blog/newsletter.php?t={$token}");
check('lien de désinscription', Newsletter::link($token, 'unsubscribe') === "https://dev-dynamics.org/blog/newsletter.php?action=unsubscribe&t={$token}");
$_SERVER['HTTP_HOST'] = 'evil.org';
check('Host inconnu : domaine du site', str_starts_with(Newsletter::link($token), 'https://dev-dynamics.org/'));
$_SERVER['HTTP_HOST'] = 'dev-dynamics.org';
$headers = Newsletter::unsubscribeHeaders($token);
check('List-Unsubscribe', $headers['List-Unsubscribe'] === '<' . Newsletter::link($token, 'unsubscribe') . '>');
check('désinscription en un clic (RFC 8058)', $headers['List-Unsubscribe-Post'] === 'List-Unsubscribe=One-Click');

echo "== Jeton\n";
check('jeton mal formé : aucune requête', Newsletter::findByToken(null, "x' OR 1=1 --") === null);
check('jeton trop court', Newsletter::findByToken(null, 'abcd') === null);
check('jeton non textuel', Newsletter::findByToken(null, ['a']) === null);

echo "== E-mail d'un article\n";
$body = Newsletter::articleBody(
    ['title' => 'Créer sa page', 'type' => 'tutoriel', 'category_name' => 'Tutoriel', 'category_plural' => 'Tutoriels', 'summary' => 'Un résumé.', 'slug' => 'creer-sa-page'],
    ['token' => $token]
);
check('titre, catégorie et résumé', str_contains($body, 'Créer sa page') && str_contains($body, '(Tutoriel)') && str_contains($body, 'Un résumé.'));
check('lien vers l\'article', str_contains($body, 'https://dev-dynamics.org/blog/creer-sa-page'));
check('lien de désinscription', str_contains($body, 'Se désabonner : ' . Newsletter::link($token, 'unsubscribe')));
check('rappel de ce que la personne reçoit', str_contains($body, 'abonné(e) à la catégorie « Tutoriels »'));
check('texte simple, sans HTML', !preg_match('/<[a-z]/i', $body));

echo "== Plafond\n";
putenv('NEWSLETTER_DAILY_LIMIT');
check('900 par défaut', Newsletter::dailyLimit() === 900);
putenv('NEWSLETTER_DAILY_LIMIT=250');
check('réglable', Newsletter::dailyLimit() === 250);
putenv('NEWSLETTER_DAILY_LIMIT=-3');
check('jamais nul ni négatif', Newsletter::dailyLimit() === 1);
putenv('NEWSLETTER_DAILY_LIMIT');

echo "\n" . ($failures ? "{$failures} echec(s) sur {$total}\n" : "Tout est bon ({$total} contrôles).\n");
exit($failures ? 1 : 0);
