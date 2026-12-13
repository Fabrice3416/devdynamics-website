<?php
/**
 * Newsletter du blog (CDC v1.5, point 19) — ce que partagent la page
 * publique blog/newsletter.php et les routes d'administration.
 *
 * Double confirmation : une inscription reste en attente jusqu'au clic sur le
 * lien recu par e-mail. Les reponses au visiteur sont identiques que
 * l'adresse soit inscrite ou non : le formulaire ne revele pas qui est abonne.
 */

require_once __DIR__ . '/Blog.php';
require_once __DIR__ . '/Mailer.php';

const NEWSLETTER_CONFIRM_SECONDS = 7 * 24 * 3600;
// Un meme e-mail de confirmation ne repart pas avant ce delai : le formulaire
// ne doit pas servir a inonder la boite de quelqu'un.
const NEWSLETTER_RESEND_SECONDS = 15 * 60;
const NEWSLETTER_FROM_NAME = 'DevDynamics Blog';
const NEWSLETTER_DEFAULT_DAILY_LIMIT = 900;

class Newsletter {
    /** Plafond d'envois sur 24 heures glissantes (CDC 19.5). */
    public static function dailyLimit() {
        $limit = (int) (getenv('NEWSLETTER_DAILY_LIMIT') ?: NEWSLETTER_DEFAULT_DAILY_LIMIT);
        return max(1, $limit);
    }

    public static function usedToday($db) {
        $row = $db->fetchOne(
            "SELECT COUNT(*) AS total FROM newsletter_deliveries WHERE sent_at > ?",
            [gmdate('Y-m-d H:i:s', strtotime(Blog::now() . ' UTC') - 86400)]
        );
        return (int) ($row['total'] ?? 0);
    }

    public static function normalizeEmail($email) {
        $email = is_string($email) ? strtolower(trim($email)) : '';
        return (strlen($email) <= 100 && filter_var($email, FILTER_VALIDATE_EMAIL)) ? $email : null;
    }

    /** Les categories cochees (slugs), parmi celles du blog. */
    public static function picked(array $input, array $categories) {
        $picked = is_array($input['categories'] ?? null) ? $input['categories'] : [];
        return array_values(array_filter(array_keys($categories), fn($slug) => in_array((string) $slug, $picked, true)));
    }

    /** « Actualités, Tutoriels », pour les pages et les e-mails. */
    public static function labels(array $slugs, array $categories) {
        return implode(', ', array_map(fn($slug) => $categories[$slug]['plural'], $slugs)) ?: 'aucune catégorie';
    }

    /** Les choix d'un abonne (slugs), dans l'ordre des categories. */
    public static function choices($db, $subscriberId) {
        return array_column($db->fetchAll(
            "SELECT c.slug FROM newsletter_choices n JOIN blog_categories c ON c.slug = n.category WHERE n.subscriber_id = ? ORDER BY c.id",
            [$subscriberId]
        ), 'slug');
    }

    private static function saveChoices($db, $subscriberId, array $slugs) {
        $db->query("DELETE FROM newsletter_choices WHERE subscriber_id = ?", [$subscriberId]);
        foreach ($slugs as $slug) {
            $db->query("INSERT IGNORE INTO newsletter_choices (subscriber_id, category) VALUES (?, ?)", [$subscriberId, $slug]);
        }
    }

    /**
     * Nouvelle categorie : seuls les abonnes qui recevaient deja tout la
     * recoivent. Qui a decoche une categorie a fait un choix, on n'y touche pas.
     * $before : nombre de categories avant l'ajout.
     */
    public static function extendToNewCategory($db, $slug, $before) {
        $db->query(
            "INSERT IGNORE INTO newsletter_choices (subscriber_id, category)
             SELECT d.subscriber_id, ? FROM (
                 SELECT n.subscriber_id FROM newsletter_choices n
                 JOIN newsletter_subscribers s ON s.id = n.subscriber_id AND s.status IN ('active', 'pending')
                 GROUP BY n.subscriber_id HAVING COUNT(*) = ?
             ) d",
            [$slug, (int) $before]
        );
    }

    public static function link($token, $action = null) {
        return Blog::siteUrl() . '/blog/newsletter.php?' . http_build_query(array_filter(['action' => $action, 't' => $token]));
    }

    private static function newToken() {
        return bin2hex(random_bytes(32));
    }

    /**
     * Inscription. Ecrit en base et envoie l'e-mail de confirmation (ou, a un
     * abonne deja actif, le lien pour modifier ses choix). Ne rend rien : la
     * reponse au visiteur est toujours la meme.
     */
    public static function subscribe($db, $email, array $picked) {
        $now = Blog::now();
        $categories = Blog::categories($db);
        // Les inscriptions jamais confirmees s'effacent apres 7 jours (CDC 19.2)
        $db->query("DELETE FROM newsletter_subscribers WHERE status = 'pending' AND confirm_expires_at < ?", [$now]);

        $row = $db->fetchOne("SELECT * FROM newsletter_subscribers WHERE email = ? LIMIT 1", [$email]);
        $recent = $row && $row['confirm_sent_at']
            && strtotime($row['confirm_sent_at'] . ' UTC') > strtotime($now . ' UTC') - NEWSLETTER_RESEND_SECONDS;

        if ($row && $row['status'] === 'active') {
            // Deja abonne : ses choix ne changent que par le lien de ses e-mails
            if ($recent) return;
            $db->query("UPDATE newsletter_subscribers SET confirm_sent_at = ? WHERE id = ?", [$now, $row['id']]);
            self::sendOne($email, 'Votre abonnement au DevDynamics Blog', implode("\n", [
                'Bonjour,',
                '',
                'Une inscription à la newsletter du DevDynamics Blog vient d\'être demandée pour cette adresse, qui est déjà abonnée.',
                'Vous recevez : ' . self::labels(self::choices($db, $row['id']), $categories) . '.',
                '',
                'Pour modifier vos choix ou vous désabonner :',
                self::link($row['token']),
                '',
                'Si vous n\'avez rien demandé, ignorez ce message.',
            ]), $row['token']);
            return;
        }
        if ($recent) return;

        $token = self::newToken();
        $expires = gmdate('Y-m-d H:i:s', strtotime($now . ' UTC') + NEWSLETTER_CONFIRM_SECONDS);
        $values = [$token, $now, $expires];
        if ($row) {
            $db->query(
                "UPDATE newsletter_subscribers SET token = ?, confirm_sent_at = ?, confirm_expires_at = ?,
                 status = 'pending', confirmed_at = NULL, unsubscribed_at = NULL WHERE id = ?",
                array_merge($values, [$row['id']])
            );
            $subscriberId = $row['id'];
        } else {
            $db->query(
                "INSERT INTO newsletter_subscribers (token, confirm_sent_at, confirm_expires_at, email, status)
                 VALUES (?, ?, ?, ?, 'pending')",
                array_merge($values, [$email])
            );
            $subscriberId = $db->lastInsertId();
        }
        self::saveChoices($db, $subscriberId, $picked);

        self::sendOne($email, 'Confirmez votre abonnement au DevDynamics Blog', implode("\n", [
            'Bonjour,',
            '',
            'Une inscription à la newsletter du DevDynamics Blog a été demandée pour cette adresse.',
            'Vous recevrez : ' . self::labels($picked, $categories) . '.',
            'Pour la confirmer, ouvrez ce lien. Il est valable 7 jours :',
            '',
            self::link($token, 'confirm'),
            '',
            'Si vous n\'avez rien demandé, ignorez ce message : vous ne recevrez rien.',
        ]), null);
    }

    private static function sendOne($email, $subject, $body, $token) {
        $mail = Mailer::open(NEWSLETTER_FROM_NAME);
        if (!$mail) return false;
        $sent = Mailer::deliver($mail, $email, $subject, $body, $token ? self::unsubscribeHeaders($token) : []);
        $mail->smtpClose();
        return $sent;
    }

    public static function findByToken($db, $token) {
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) return null;
        return $db->fetchOne("SELECT * FROM newsletter_subscribers WHERE token = ? LIMIT 1", [$token]) ?: null;
    }

    /** Rend true si l'abonnement est (desormais) actif. */
    public static function confirm($db, $token) {
        $row = self::findByToken($db, $token);
        if (!$row) return false;
        if ($row['status'] === 'active') return true;
        if ($row['status'] !== 'pending' || $row['confirm_expires_at'] < Blog::now()) return false;
        $db->query(
            "UPDATE newsletter_subscribers SET status = 'active', confirmed_at = ?, confirm_expires_at = NULL WHERE id = ?",
            [Blog::now(), $row['id']]
        );
        return true;
    }

    public static function unsubscribe($db, $token) {
        $row = self::findByToken($db, $token);
        if (!$row) return false;
        if ($row['status'] !== 'unsubscribed') {
            $db->query("UPDATE newsletter_subscribers SET status = 'unsubscribed', unsubscribed_at = ? WHERE id = ?", [Blog::now(), $row['id']]);
        }
        return true;
    }

    public static function updateChoices($db, $token, array $picked) {
        $row = self::findByToken($db, $token);
        if (!$row || $row['status'] !== 'active' || !$picked) return false;
        self::saveChoices($db, $row['id'], $picked);
        return true;
    }

    // ---------- E-mail d'un article ----------

    /** En-tetes de desinscription en un clic (RFC 8058), affiches par Gmail et les autres. */
    public static function unsubscribeHeaders($token) {
        return [
            'List-Unsubscribe' => '<' . self::link($token, 'unsubscribe') . '>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ];
    }

    /** Texte simple (CDC 19.4) : titre, categorie, resume, lien,
     * desinscription. $article porte category_name et category_plural. */
    public static function articleBody(array $article, array $subscriber) {
        return implode("\n", [
            'Nouvel article sur le DevDynamics Blog (' . $article['category_name'] . ')',
            '',
            $article['title'],
            '',
            $article['summary'],
            '',
            'Lire l\'article :',
            Blog::siteUrl() . Blog::articleUrl($article['slug']),
            '',
            '--',
            'Vous recevez cet e-mail car vous êtes abonné(e) à la catégorie « ' . $article['category_plural'] . ' » du DevDynamics Blog.',
            'Modifier vos choix : ' . self::link($subscriber['token']),
            'Se désabonner : ' . self::link($subscriber['token'], 'unsubscribe'),
        ]);
    }
}
