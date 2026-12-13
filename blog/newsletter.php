<?php
/**
 * /blog/newsletter.php — inscription, confirmation, choix et desinscription
 * de la newsletter du blog (CDC 19.2 et 19.3). Fonctionne sans JavaScript.
 *
 * Les liens des e-mails menent ici en GET et n'affichent qu'un bouton : le
 * changement se fait en POST. Les messageries et antivirus qui ouvrent les
 * liens a l'avance ne peuvent donc ni confirmer ni desabonner a la place de
 * la personne. Seule exception, voulue : le POST « un clic » des messageries
 * (en-tete List-Unsubscribe-Post), qui desabonne directement.
 */

date_default_timezone_set('UTC');
ini_set('display_errors', '0');

require_once __DIR__ . '/../api/config/database.php';
require_once __DIR__ . '/../api/utils/Newsletter.php';
require_once __DIR__ . '/../api/utils/RateLimit.php';
require_once __DIR__ . '/../api/utils/BlogLayout.php';

const NEWSLETTER_MAX_PER_HOUR = 5;

$db = blog_database();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = (string) ($_POST['action'] ?? $_GET['action'] ?? '');
$token = (string) ($_POST['t'] ?? $_GET['t'] ?? '');

/** Page de resultat : un titre, un message, et le contenu eventuel. */
function newsletter_page($title, $message, $extra = '', $code = 200) {
    http_response_code($code);
    blog_page_start(['title' => "{$title} | DevDynamics Blog", 'noindex' => true]);
    echo '    <div class="page-head"><div class="container">' . "\n";
    echo '      <nav class="breadcrumb" aria-label="Fil d\'Ariane"><ol><li><a href="/index.html">Accueil</a></li><li><a href="/blog/">Blog</a></li><li aria-current="page">Newsletter</li></ol></nav>' . "\n";
    echo '      <h1>' . blog_e($title) . "</h1>\n      <p>" . blog_e($message) . "</p>\n    </div></div>\n";
    echo '    <section class="section"><div class="container reading">' . $extra . "\n";
    echo '      <p><a class="btn btn-outline" href="/blog/">Retour au blog</a></p></div></section>' . "\n";
    blog_page_end();
    exit;
}

function newsletter_button_form($action, $token, $label, $extra = '', $style = 'btn-primary') {
    return '<form class="form newsletter-action" method="post" action="/blog/newsletter.php">'
        . '<input type="hidden" name="action" value="' . blog_e($action) . '">'
        . '<input type="hidden" name="t" value="' . blog_e($token) . '">'
        . $extra
        . '<button type="submit" class="btn ' . $style . '">' . blog_e($label) . '</button></form>';
}

function newsletter_category_choices(array $categories, array $checked) {
    $html = '<fieldset class="field"><legend>Je souhaite recevoir</legend><div class="choices">';
    foreach ($categories as $slug => $category) {
        $html .= '<label><input type="checkbox" name="categories[]" value="' . blog_e($slug) . '"' . (in_array($slug, $checked, true) ? ' checked' : '') . '> ' . blog_e($category['plural']) . '</label>';
    }
    return $html . '</div><p>En gardant tout coché, vous recevrez aussi les catégories à venir.</p></fieldset>';
}

try {
    $categories = Blog::categories($db);
} catch (Exception $e) {
    error_log('newsletter : ' . $e->getMessage());
    newsletter_page('Newsletter indisponible', 'Réessayez dans un instant.', '', 503);
}
$unknown = fn() => newsletter_page('Lien invalide', "Ce lien n'est plus valable. Pour vous abonner à nouveau, utilisez le formulaire du blog.", '', 404);

// ---------- Inscription ----------

if ($method === 'POST' && $action === 'subscribe') {
    // Champ piege : un robot le remplit, une personne ne le voit pas
    if (!empty($_POST['website'])) {
        newsletter_page('Vérifiez votre boîte e-mail', 'Un lien de confirmation vous a été envoyé.');
    }
    $email = Newsletter::normalizeEmail($_POST['email'] ?? '');
    $picked = Newsletter::picked($_POST, $categories);
    if (!$email) {
        newsletter_page('Adresse invalide', "Cette adresse e-mail n'est pas valide. Revenez en arrière pour la corriger.", '', 400);
    }
    if (!$picked) {
        newsletter_page('Aucun choix', 'Cochez au moins une catégorie d\'articles.', '', 400);
    }
    if (rate_limited($db, 'newsletter', NEWSLETTER_MAX_PER_HOUR, 3600)) {
        newsletter_page('Trop de demandes', 'Réessayez dans une heure.', '', 429);
    }
    try {
        Newsletter::subscribe($db, $email, $picked);
    } catch (Exception $e) {
        error_log('newsletter subscribe : ' . $e->getMessage());
        newsletter_page('Inscription impossible', "L'inscription n'a pas pu être enregistrée. Réessayez dans un instant.", '', 503);
    }
    newsletter_page('Vérifiez votre boîte e-mail',
        "Si cette adresse n'était pas encore abonnée, un lien de confirmation vient d'y être envoyé. Il est valable 7 jours. Pensez à regarder dans les courriers indésirables.");
}

// ---------- Liens des e-mails ----------

$subscriber = Newsletter::findByToken($db, $token);
if (!$subscriber) {
    $unknown();
}
$current = Newsletter::choices($db, $subscriber['id']);

if ($action === 'confirm') {
    if ($method === 'POST') {
        if (!Newsletter::confirm($db, $token)) {
            newsletter_page('Lien expiré', 'Ce lien de confirmation a expiré. Inscrivez-vous à nouveau depuis le blog.', '', 410);
        }
        newsletter_page('Abonnement confirmé', 'Merci. Vous recevrez par e-mail les nouveaux articles du DevDynamics Blog : ' . Newsletter::labels($current, $categories) . '.');
    }
    if ($subscriber['status'] === 'active') {
        newsletter_page('Abonnement déjà confirmé', 'Votre abonnement est actif.');
    }
    newsletter_page('Confirmer votre abonnement', 'Un dernier clic pour recevoir les nouveaux articles du DevDynamics Blog : ' . Newsletter::labels($current, $categories) . '.',
        newsletter_button_form('confirm', $token, 'Confirmer mon abonnement'));
}

if ($action === 'unsubscribe') {
    if ($method === 'POST') {
        Newsletter::unsubscribe($db, $token);
        // Desinscription « un clic » d'une messagerie : pas de page a afficher
        if (($_POST['List-Unsubscribe'] ?? '') === 'One-Click') {
            http_response_code(200);
            exit;
        }
        newsletter_page('Vous êtes désabonné(e)', 'Vous ne recevrez plus d\'e-mails du DevDynamics Blog. Vous pouvez vous réabonner à tout moment depuis le blog.');
    }
    if ($subscriber['status'] === 'unsubscribed') {
        newsletter_page('Déjà désabonné(e)', 'Cette adresse ne reçoit plus d\'e-mails du DevDynamics Blog.');
    }
    newsletter_page('Se désabonner', 'Vous ne recevrez plus d\'e-mails du DevDynamics Blog.',
        newsletter_button_form('unsubscribe', $token, 'Me désabonner'));
}

if ($action === 'preferences' && $method === 'POST') {
    $picked = Newsletter::picked($_POST, $categories);
    if (!$picked) {
        newsletter_page('Aucun choix', 'Cochez au moins une catégorie, ou désabonnez-vous.',
            newsletter_button_form('unsubscribe', $token, 'Me désabonner'), 400);
    }
    if (!Newsletter::updateChoices($db, $token, $picked)) {
        $unknown();
    }
    newsletter_page('Choix enregistrés', 'Vous recevrez désormais : ' . Newsletter::labels($picked, $categories) . '.');
}

// Sans action : gerer son abonnement
if ($subscriber['status'] !== 'active') {
    newsletter_page('Abonnement inactif', "Cette adresse n'est pas abonnée. Pour vous abonner, utilisez le formulaire du blog.");
}
newsletter_page('Votre abonnement', 'Choisissez ce que vous recevez du DevDynamics Blog.',
    newsletter_button_form('preferences', $token, 'Enregistrer mes choix', newsletter_category_choices($categories, $current))
    . '<p class="newsletter-leave">Vous ne souhaitez plus rien recevoir ?</p>'
    . newsletter_button_form('unsubscribe', $token, 'Me désabonner', '', 'btn-outline'));
