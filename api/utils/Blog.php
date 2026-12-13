<?php
/**
 * DevDynamics Blog — ce que partagent l'API et les pages PHP du blog.
 *
 * Toutes les dates sont enregistrees en heure universelle (UTC) et
 * presentees a l'heure d'Haiti. Un article est visible quand il est publie
 * et que sa date est atteinte : la comparaison se fait a chaque visite, sans
 * tache planifiee (CDC 18.6).
 */

require_once __DIR__ . '/Slug.php';
require_once __DIR__ . '/../lib/Parsedown/Parsedown.php';

const BLOG_CATEGORY_MAX = 60;
const BLOG_TIMEZONE = 'America/Port-au-Prince';
const BLOG_TITLE_MAX = 200;
const BLOG_SUMMARY_MAX = 300;
const BLOG_CONTENT_MAX = 200000;

/**
 * Markdown en mode sur : le HTML ecrit dans un article s'affiche comme du
 * texte, les liens n'acceptent que http, https, mailto et les adresses du
 * site, et les images ne viennent que des envois du site (CDC 18.4).
 */
class BlogMarkdown extends Parsedown {
    public function __construct() {
        $this->setSafeMode(true);
        $this->setBreaksEnabled(true);
    }

    // Le titre de l'article est le seul h1 de la page
    protected function blockHeader($Line) {
        $Block = parent::blockHeader($Line);
        if (isset($Block['element']['name']) && $Block['element']['name'] === 'h1') {
            $Block['element']['name'] = 'h2';
        }
        return $Block;
    }

    protected function blockSetextHeader($Line, ?array $Block = null) {
        $Block = parent::blockSetextHeader($Line, $Block);
        if (isset($Block['element']['name']) && $Block['element']['name'] === 'h1') {
            $Block['element']['name'] = 'h2';
        }
        return $Block;
    }

    protected function filterUnsafeUrlInAttribute(array $Element, $attribute) {
        $url = trim((string) ($Element['attributes'][$attribute] ?? ''));

        if ($attribute === 'src') {
            if (preg_match('#^/?(uploads/[A-Za-z0-9._-]+)$#', $url, $m)) {
                $Element['attributes']['src'] = '/' . $m[1];
                $Element['attributes']['loading'] = 'lazy';
                return $Element;
            }
            // Une image venue d'ailleurs ne s'affiche pas : il reste son texte
            return ['name' => 'span', 'text' => (string) ($Element['attributes']['alt'] ?? '')];
        }

        if (!preg_match('#^(https?://|mailto:|/(?!/)|\#)#i', $url)) {
            unset($Element['attributes'][$attribute]);
        }
        return $Element;
    }
}

class Blog {
    // Pour les tests : fige l'heure courante
    public static $now = null;

    public static function now() {
        return self::$now ?? gmdate('Y-m-d H:i:s');
    }

    public static function markdown($text) {
        return (new BlogMarkdown())->text((string) $text);
    }

    /** Environ 200 mots par minute, une minute au moins. */
    public static function readingMinutes($text) {
        $words = preg_match_all('/[\p{L}\p{N}]+/u', (string) $text);
        return max(1, (int) round($words / 200));
    }

    public static function slug($title) {
        return text_slug($title, 120);
    }

    /**
     * Date saisie a l'heure d'Haiti ("2026-12-03T14:30") vers UTC.
     * Rend null si la saisie est invalide.
     */
    public static function toUtc($local) {
        $local = trim((string) $local);
        foreach (['Y-m-d\TH:i', 'Y-m-d\TH:i:s', 'Y-m-d H:i', 'Y-m-d H:i:s'] as $format) {
            $date = DateTime::createFromFormat('!' . $format, $local, new DateTimeZone(BLOG_TIMEZONE));
            $errors = DateTime::getLastErrors();
            if ($date && (!$errors || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            }
        }
        return null;
    }

    public static function toHaiti($utc) {
        if (!$utc) return null;
        $date = new DateTime($utc, new DateTimeZone('UTC'));
        return $date->setTimezone(new DateTimeZone(BLOG_TIMEZONE));
    }

    /** Pour un champ datetime-local de l'administration. */
    public static function localInput($utc) {
        $date = self::toHaiti($utc);
        return $date ? $date->format('Y-m-d\TH:i') : null;
    }

    public static function frenchDate($utc) {
        $date = self::toHaiti($utc);
        if (!$date) return '';
        $months = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
        $day = (int) $date->format('j');
        return ($day === 1 ? '1er' : $day) . ' ' . $months[(int) $date->format('n') - 1] . ' ' . $date->format('Y');
    }

    public static function frenchDateTime($utc) {
        $date = self::toHaiti($utc);
        return $date ? self::frenchDate($utc) . ' à ' . $date->format('G') . ' h ' . $date->format('i') : '';
    }

    /**
     * Adresse publique du site, pour les liens envoyes par e-mail et les
     * balises de partage. L'en-tete Host n'est repris que s'il est connu :
     * sinon un lien de reinitialisation pourrait pointer vers un autre site.
     */
    public static function siteUrl() {
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        if (preg_match('/^(www\.)?dev-dynamics\.org$/', $host)) {
            return 'https://' . $host;
        }
        if (preg_match('/^(localhost|127\.0\.0\.1)(:\d+)?$/', $host)) {
            return 'http://' . $host;
        }
        return 'https://dev-dynamics.org';
    }

    public static function articleUrl($slug) {
        return '/blog/' . rawurlencode($slug);
    }

    // ---------- Categories ----------

    /**
     * Les categories, dans l'ordre de leur creation : slug => [id, slug, name, plural].
     * Le slug est la valeur de blog_articles.type ; il ne change jamais.
     */
    public static function categories($db) {
        $rows = $db->fetchAll("SELECT id, slug, name, plural FROM blog_categories ORDER BY id");
        return array_column($rows, null, 'slug');
    }

    /** Controle la saisie d'une categorie. Rend [[name, plural], null] ou [null, message]. */
    public static function validateCategory(array $body) {
        $text = fn($value) => is_string($value) ? trim((string) preg_replace('/[\s\p{Cc}]+/u', ' ', $value)) : '';
        $name = $text($body['name'] ?? '');
        $plural = $text($body['plural'] ?? '');
        if ($name === '' || text_slug($name) === '') {
            return [null, 'Donne un nom à la catégorie'];
        }
        if (mb_strlen($name) > BLOG_CATEGORY_MAX || mb_strlen($plural) > BLOG_CATEGORY_MAX) {
            return [null, 'Le nom dépasse ' . BLOG_CATEGORY_MAX . ' caractères'];
        }
        return [['name' => $name, 'plural' => $plural === '' ? $name : $plural], null];
    }

    // ---------- Lecture publique ----------

    const PUBLIC_COLUMNS = "a.id, a.slug, a.title, a.type, a.summary, a.cover_url, a.content, a.publish_at,
        COALESCE(u.full_name, a.author_name) AS author_name,
        p.slug AS project_slug, p.name AS project_name,
        c.name AS category_name, c.plural AS category_plural";

    const PUBLIC_JOINS = "FROM blog_articles a
        LEFT JOIN users u ON u.id = a.author_id
        LEFT JOIN projects p ON p.id = a.project_id AND p.status = 'published'
        LEFT JOIN blog_categories c ON c.slug = a.type";

    /**
     * Articles visibles, du plus recent au plus ancien.
     * Filtres : type, project (adresse courte du projet), limit, offset.
     */
    public static function visible($db, array $filters = []) {
        [$where, $params] = self::visibleWhere($filters);
        $limit = max(1, min(100, (int) ($filters['limit'] ?? 12)));
        $offset = max(0, (int) ($filters['offset'] ?? 0));
        $rows = $db->fetchAll(
            "SELECT " . self::PUBLIC_COLUMNS . " " . self::PUBLIC_JOINS . "
             WHERE {$where}
             ORDER BY a.publish_at DESC, a.id DESC
             LIMIT {$limit} OFFSET {$offset}",
            $params
        );
        return array_map([self::class, 'present'], $rows);
    }

    public static function countVisible($db, array $filters = []) {
        [$where, $params] = self::visibleWhere($filters);
        $row = $db->fetchOne("SELECT COUNT(*) AS total " . self::PUBLIC_JOINS . " WHERE {$where}", $params);
        return (int) ($row['total'] ?? 0);
    }

    public static function findVisible($db, $slug) {
        $row = $db->fetchOne(
            "SELECT " . self::PUBLIC_COLUMNS . " " . self::PUBLIC_JOINS . "
             WHERE a.slug = ? AND a.status = 'published' AND a.publish_at <= ? LIMIT 1",
            [(string) $slug, self::now()]
        );
        return $row ? self::present($row) : null;
    }

    private static function visibleWhere(array $filters) {
        $where = "a.status = 'published' AND a.publish_at <= ?";
        $params = [self::now()];
        if (!empty($filters['type']) && is_string($filters['type'])) {
            $where .= " AND a.type = ?";
            $params[] = $filters['type'];
        }
        if (!empty($filters['project'])) {
            $where .= " AND p.slug = ?";
            $params[] = (string) $filters['project'];
        }
        return [$where, $params];
    }

    /** Ce qu'un visiteur peut lire d'un article : jamais l'etat ni l'auteur technique. */
    public static function present(array $row) {
        return [
            'slug' => $row['slug'],
            'url' => self::articleUrl($row['slug']),
            'title' => $row['title'],
            'type' => $row['type'],
            'type_label' => $row['category_name'] ?? 'Article',
            'type_plural' => $row['category_plural'] ?? 'Articles',
            'summary' => $row['summary'],
            'cover_url' => $row['cover_url'],
            'publish_at' => $row['publish_at'],
            'date_label' => self::frenchDate($row['publish_at']),
            'author_name' => $row['author_name'],
            'reading_minutes' => self::readingMinutes($row['content'] ?? ''),
            'project_slug' => $row['project_slug'] ?? null,
            'project_name' => $row['project_name'] ?? null,
            'content' => $row['content'] ?? '',
        ];
    }
}
