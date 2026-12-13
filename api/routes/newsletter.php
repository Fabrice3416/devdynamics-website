<?php
/**
 * Newsletter du blog — administration (CDC v1.5, point 19). Admin seulement.
 *
 * GET    /api/newsletter                    - Chiffres, abonnes, etat des envois
 * DELETE /api/newsletter/subscribers/:id    - Retirer un abonne (demande d'effacement)
 * POST   /api/newsletter/articles/:id/send  - Envoyer un lot de l'article, puis rendre l'avancement
 *
 * L'inscription, la confirmation et la desinscription se font sur la page
 * publique blog/newsletter.php, sans JavaScript.
 *
 * L'envoi avance par lots, un par appel : la page de l'admin rappelle la
 * route tant que l'envoi n'est pas fini. Aucune tache planifiee.
 */

require_once __DIR__ . '/../utils/Newsletter.php';

// Un lot tient en quelques secondes, loin des limites de duree de PHP
const NEWSLETTER_BATCH = 15;

/** Etat d'envoi de l'article, pour l'administration. */
function newsletter_progress($db, array $article, $send) {
    $remaining = (int) $db->fetchOne(
        "SELECT COUNT(*) AS total FROM newsletter_subscribers s
         WHERE s.status = 'active' AND EXISTS (SELECT 1 FROM newsletter_choices c WHERE c.subscriber_id = s.id AND c.category = ?)
           AND NOT EXISTS (SELECT 1 FROM newsletter_deliveries d WHERE d.send_id = ? AND d.subscriber_id = s.id)",
        [$article['type'], $send ? $send['id'] : 0]
    )['total'];
    $counts = ['sent' => 0, 'failed' => 0, 'sending' => 0];
    if ($send) {
        foreach ($db->fetchAll("SELECT status, COUNT(*) AS total FROM newsletter_deliveries WHERE send_id = ? GROUP BY status", [$send['id']]) as $row) {
            $counts[$row['status']] = (int) $row['total'];
        }
    }
    $limit = Newsletter::dailyLimit();
    $used = Newsletter::usedToday($db);
    return [
        'status' => $send ? $send['status'] : 'none',
        'sent' => $counts['sent'],
        'failed' => $counts['failed'] + $counts['sending'],
        'remaining' => $send && $send['status'] === 'done' ? 0 : $remaining,
        'total' => $counts['sent'] + $counts['failed'] + $counts['sending'] + ($send && $send['status'] === 'done' ? 0 : $remaining),
        'finished_label' => $send && $send['finished_at'] ? Blog::frenchDateTime($send['finished_at']) : null,
        'daily_limit' => $limit,
        'remaining_today' => max(0, $limit - $used),
    ];
}

$router = Router::getInstance();
$db = Database::getInstance();

$router->get('\/newsletter', function($params) use ($db) {
    try {
        $subscribers = $db->fetchAll(
            "SELECT id, email, status, confirmed_at, unsubscribed_at, created_at
             FROM newsletter_subscribers ORDER BY status = 'active' DESC, created_at DESC"
        );
        $categories = Blog::categories($db);
        $choices = [];
        foreach ($db->fetchAll("SELECT subscriber_id, category FROM newsletter_choices") as $row) {
            $choices[$row['subscriber_id']][$row['category']] = true;
        }
        $sends = $db->fetchAll(
            "SELECT n.article_id, n.status, n.finished_at,
                    SUM(d.status = 'sent') AS sent, SUM(d.status <> 'sent') AS failed
             FROM newsletter_sends n LEFT JOIN newsletter_deliveries d ON d.send_id = n.id
             GROUP BY n.id"
        );
        $used = Newsletter::usedToday($db);
    } catch (Exception $e) {
        if (preg_match('/blog_categories|newsletter_choices/', $e->getMessage())) {
            Response::error('La newsletter demande le script api/sql/refonte_09_categories.sql', 409);
        }
        if (strpos($e->getMessage(), 'newsletter_') !== false) {
            Response::error('La newsletter demande le script api/sql/refonte_07_newsletter.sql', 409);
        }
        Response::error('Lecture impossible : ' . $e->getMessage(), 500);
    }

    $active = array_filter($subscribers, fn($row) => $row['status'] === 'active');
    Response::success([
        'counts' => [
            'active' => count($active),
            'pending' => count(array_filter($subscribers, fn($row) => $row['status'] === 'pending')),
        ],
        // Combien d'abonnes actifs recoivent chaque categorie
        'categories' => array_values(array_map(fn($category) => [
            'slug' => $category['slug'],
            'plural' => $category['plural'],
            'subscribers' => count(array_filter($active, fn($row) => isset($choices[$row['id']][$category['slug']]))),
        ], $categories)),
        'daily_limit' => Newsletter::dailyLimit(),
        'remaining_today' => max(0, Newsletter::dailyLimit() - $used),
        // Le jeton ne sort jamais : il ouvre la desinscription de l'abonne
        'subscribers' => array_map(fn($row) => [
            'id' => (int) $row['id'],
            'email' => $row['email'],
            'categories' => array_values(array_map(fn($category) => $category['plural'],
                array_filter($categories, fn($category) => isset($choices[$row['id']][$category['slug']])))),
            'status' => $row['status'],
            'since_label' => Blog::frenchDate($row['confirmed_at'] ?: $row['created_at']),
        ], $subscribers),
        'sends' => array_map(fn($row) => [
            'article_id' => (int) $row['article_id'],
            'status' => $row['status'],
            'sent' => (int) $row['sent'],
            'failed' => (int) $row['failed'],
            'finished_label' => $row['finished_at'] ? Blog::frenchDateTime($row['finished_at']) : null,
        ], $sends),
    ]);
}, ['adminMiddleware']);

$router->delete('\/newsletter\/subscribers/:id', function($params) use ($db) {
    $row = $db->fetchOne("SELECT id FROM newsletter_subscribers WHERE id = ? LIMIT 1", [(int) $params['id']]);
    if (!$row) {
        Response::notFound('Abonné introuvable');
    }
    $db->query("DELETE FROM newsletter_subscribers WHERE id = ?", [$row['id']]);
    Response::success(null, 'Abonné retiré');
}, ['adminMiddleware']);

$router->post('\/newsletter\/articles/:id/send', function($params) use ($db) {
    $article = $db->fetchOne("SELECT a.id, a.slug, a.title, a.type, a.summary, a.status, a.publish_at,
                COALESCE(c.name, 'Article') AS category_name, COALESCE(c.plural, 'Articles') AS category_plural
         FROM blog_articles a LEFT JOIN blog_categories c ON c.slug = a.type WHERE a.id = ? LIMIT 1", [(int) $params['id']]);
    if (!$article) {
        Response::notFound('Article introuvable');
    }
    // Seul un article visible sur le site part : le lien de l'e-mail doit marcher
    if ($article['status'] !== 'published' || $article['publish_at'] > Blog::now()) {
        Response::error("L'article doit être visible sur le site avant d'être envoyé", 409);
    }

    $db->query("INSERT IGNORE INTO newsletter_sends (article_id, started_at) VALUES (?, ?)", [$article['id'], Blog::now()]);
    $send = $db->fetchOne("SELECT * FROM newsletter_sends WHERE article_id = ? LIMIT 1", [$article['id']]);
    if ($send['status'] === 'done') {
        Response::success(newsletter_progress($db, $article, $send), 'Cet article a déjà été envoyé');
    }

    $allowed = min(NEWSLETTER_BATCH, Newsletter::dailyLimit() - Newsletter::usedToday($db));
    if ($allowed <= 0) {
        Response::success(['limit_reached' => true] + newsletter_progress($db, $article, $send), "Plafond du jour atteint : l'envoi reprendra demain");
    }

    $recipients = $db->fetchAll(
        "SELECT s.* FROM newsletter_subscribers s
         WHERE s.status = 'active' AND EXISTS (SELECT 1 FROM newsletter_choices c WHERE c.subscriber_id = s.id AND c.category = ?)
           AND NOT EXISTS (SELECT 1 FROM newsletter_deliveries d WHERE d.send_id = ? AND d.subscriber_id = s.id)
         ORDER BY s.id LIMIT {$allowed}",
        [$article['type'], $send['id']]
    );

    if ($recipients) {
        $mail = Mailer::open(NEWSLETTER_FROM_NAME, true);
        if (!$mail) {
            // Rien n'est marque : l'envoi reprendra tel quel une fois la boite reparee
            Response::error("L'envoi est impossible : " . Mailer::$lastError, 503);
        }
        foreach ($recipients as $subscriber) {
            // La ligne est posee avant l'envoi : un second onglet ou une reprise
            // apres coupure ne renvoie jamais au meme abonne.
            $claim = $db->query(
                "INSERT IGNORE INTO newsletter_deliveries (send_id, subscriber_id, status, sent_at) VALUES (?, ?, 'sending', ?)",
                [$send['id'], $subscriber['id'], Blog::now()]
            );
            if ($claim && $claim->rowCount() === 0) continue;

            $sent = Mailer::deliver($mail, $subscriber['email'], $article['title'],
                Newsletter::articleBody($article, $subscriber), Newsletter::unsubscribeHeaders($subscriber['token']));
            $db->query(
                "UPDATE newsletter_deliveries SET status = ? WHERE send_id = ? AND subscriber_id = ?",
                [$sent ? 'sent' : 'failed', $send['id'], $subscriber['id']]
            );
        }
        $mail->smtpClose();
    }

    $progress = newsletter_progress($db, $article, $send);
    if ($progress['remaining'] === 0) {
        $db->query("UPDATE newsletter_sends SET status = 'done', finished_at = ? WHERE id = ?", [Blog::now(), $send['id']]);
        $send = $db->fetchOne("SELECT * FROM newsletter_sends WHERE id = ? LIMIT 1", [$send['id']]);
        $progress = newsletter_progress($db, $article, $send);
    }
    Response::success($progress, $progress['status'] === 'done' ? 'Envoi terminé' : 'Envoi en cours');
}, ['adminMiddleware']);
