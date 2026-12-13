<?php
/**
 * DevDynamics Blog (CDC v1.4, point 18)
 *
 * GET    /api/blog/posts               - Articles visibles (public) : type, project, limit
 * GET    /api/blog/articles            - Articles de l'administration : tous pour l'admin,
 *                                        les siens pour un redacteur
 * GET    /api/blog/articles/:id        - Un article, contenu compris
 * POST   /api/blog/articles            - Creer un brouillon
 * PUT    /api/blog/articles/:id        - Modifier
 * POST   /api/blog/articles/:id/submit - Soumettre a l'admin (redacteur)
 * PUT    /api/blog/articles/:id/status - Publier, programmer, renvoyer, masquer, depublier (admin)
 * DELETE /api/blog/articles/:id        - Supprimer
 * GET    /api/blog/categories          - Categories, avec leur nombre d'articles
 * POST   /api/blog/categories          - Ajouter une categorie (admin)
 * PUT    /api/blog/categories/:id      - Renommer (admin)
 * DELETE /api/blog/categories/:id      - Supprimer, si aucun article ne s'y trouve (admin)
 * POST   /api/blog/preview             - Apercu du contenu, converti comme sur le site
 *
 * Un redacteur ne voit que ses articles. Il les modifie tant qu'ils sont en
 * brouillon ou renvoyes ; une fois soumis ou publies, seul l'admin y touche :
 * une modification sans relecture contournerait la validation (CDC 18.5).
 */

require_once __DIR__ . '/../utils/Blog.php';
require_once __DIR__ . '/../utils/Newsletter.php';
require_once __DIR__ . '/../utils/Mailer.php';

const BLOG_EDITABLE_BY_AUTHOR = ['draft', 'returned'];
const BLOG_REVIEW_NOTE_MAX = 2000;

function blog_is_admin() {
    return (getCurrentUser()['role'] ?? '') === 'admin';
}

/**
 * Rend l'etat affiche : un article publie dont la date n'est pas atteinte
 * est « programme ».
 */
function blog_state(array $article) {
    if ($article['status'] === 'published' && $article['publish_at'] > Blog::now()) {
        return 'scheduled';
    }
    return $article['status'];
}

function blog_admin_row(array $row, $withContent = false) {
    $own = (int) $row['author_id'] === (int) getCurrentUser()['id'];
    $state = blog_state($row);
    $item = [
        'id' => (int) $row['id'],
        'slug' => $row['slug'],
        'title' => $row['title'],
        'type' => $row['type'],
        'type_label' => $row['category_name'] ?? $row['type'],
        'summary' => $row['summary'],
        'cover_url' => $row['cover_url'],
        'project_id' => $row['project_id'] === null ? null : (int) $row['project_id'],
        'project_name' => $row['project_name'],
        'author_id' => $row['author_id'] === null ? null : (int) $row['author_id'],
        'author_name' => $row['author_name'],
        'is_own' => $own,
        'status' => $row['status'],
        'state' => $state,
        'publish_at' => $row['publish_at'],
        'publish_at_local' => Blog::localInput($row['publish_at']),
        'publish_label' => $row['publish_at'] ? Blog::frenchDateTime($row['publish_at']) : null,
        'review_note' => $row['review_note'],
        'updated_at' => $row['updated_at'],
        'visible' => $state === 'published',
        'url' => $row['slug'] ? Blog::articleUrl($row['slug']) : null,
        'can_edit' => blog_is_admin() || ($own && in_array($row['status'], BLOG_EDITABLE_BY_AUTHOR, true)),
    ];
    if ($withContent) {
        $item['content'] = $row['content'];
        $item['reading_minutes'] = Blog::readingMinutes($row['content']);
    }
    return $item;
}

const BLOG_ADMIN_SELECT = "SELECT a.*, COALESCE(u.full_name, a.author_name) AS author_name, p.name AS project_name, c.name AS category_name
    FROM blog_articles a
    LEFT JOIN users u ON u.id = a.author_id
    LEFT JOIN projects p ON p.id = a.project_id
    LEFT JOIN blog_categories c ON c.slug = a.type";

/**
 * L'article demande, s'il est accessible a la personne connectee. Un
 * redacteur qui demande l'article d'un autre recoit « introuvable » : la
 * reponse ne doit pas reveler qu'il existe.
 */
function blog_find_for_user($db, $id) {
    $row = $db->fetchOne(BLOG_ADMIN_SELECT . " WHERE a.id = ? LIMIT 1", [(int) $id]);
    if (!$row || (!blog_is_admin() && (int) $row['author_id'] !== (int) getCurrentUser()['id'])) {
        Response::notFound('Article introuvable');
    }
    return $row;
}

/**
 * Controle la saisie. Rend [valeurs, null] ou [null, message d'erreur].
 * Un brouillon peut rester incomplet ; resume et contenu sont exiges a la
 * soumission et a la publication (blog_missing).
 */
function blog_validate($db, array $body) {
    $text = function ($key) use ($body) {
        $value = $body[$key] ?? '';
        return is_scalar($value) ? trim(str_replace("\r\n", "\n", (string) $value)) : '';
    };

    $title = $text('title');
    if ($title === '') {
        return [null, 'Le titre est obligatoire'];
    }
    if (mb_strlen($title) > BLOG_TITLE_MAX) {
        return [null, 'Le titre dépasse ' . BLOG_TITLE_MAX . ' caractères'];
    }
    $type = $text('type');
    if (!isset(Blog::categories($db)[$type])) {
        return [null, "Cette catégorie n'existe pas : choisis-en une dans la liste"];
    }
    $summary = $text('summary');
    if (mb_strlen($summary) > BLOG_SUMMARY_MAX) {
        return [null, 'Le résumé dépasse ' . BLOG_SUMMARY_MAX . ' caractères'];
    }
    $content = $text('content');
    if (mb_strlen($content) > BLOG_CONTENT_MAX) {
        return [null, 'Le contenu est trop long'];
    }
    // Cette valeur finit dans src et dans les balises de partage
    $cover = $text('cover_url');
    if ($cover !== '' && !preg_match('#^uploads/[A-Za-z0-9._-]+$#', $cover)) {
        return [null, 'Image de couverture invalide'];
    }

    $projectId = null;
    if (($body['project_id'] ?? '') !== '' && ($body['project_id'] ?? null) !== null) {
        $projectId = filter_var($body['project_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($projectId === false || !$db->fetchOne("SELECT id FROM projects WHERE id = ? LIMIT 1", [$projectId])) {
            return [null, 'Projet introuvable'];
        }
    }

    return [[
        'title' => $title,
        'type' => $type,
        'summary' => $summary,
        'content' => $content,
        'cover_url' => $cover === '' ? null : $cover,
        'project_id' => $projectId,
    ], null];
}

function blog_missing(array $article) {
    if (trim((string) $article['summary']) === '') return 'Ajoute un résumé : il apparaît dans la liste et dans l\'aperçu au partage';
    if (trim((string) $article['content']) === '') return 'Le contenu est vide';
    return null;
}

/**
 * Courriel au redacteur. Un echec d'envoi ne bloque jamais l'action (CDC 18.8),
 * et l'admin ne s'ecrit pas a lui-meme.
 */
function blog_notify_author($db, array $article, $subject, array $lines) {
    if (!$article['author_id'] || (int) $article['author_id'] === (int) getCurrentUser()['id']) return;
    $author = $db->fetchOne("SELECT email, full_name, is_active FROM users WHERE id = ? LIMIT 1", [$article['author_id']]);
    if (!$author || (int) $author['is_active'] !== 1) return;
    Mailer::send($subject, implode("\n", array_merge(['Bonjour ' . $author['full_name'] . ',', ''], $lines, [
        '',
        'Administration : ' . Blog::siteUrl() . '/pages/admin-dashboard.html#blog',
    ])), null, '', $author['email']);
}

$router = Router::getInstance();
$db = Database::getInstance();

// ---------- Lecture publique ----------

$router->get('\/blog\/posts', function($params) use ($db) {
    $filters = [
        'type' => Router::getQueryParam('type'),
        'project' => Router::getQueryParam('project'),
        'limit' => Router::getQueryParam('limit', 12),
    ];
    try {
        $posts = Blog::visible($db, $filters);
    } catch (Exception $e) {
        Response::error('Lecture impossible pour le moment', 500);
    }
    // Le contenu complet ne sert pas aux listes
    Response::success(array_map(function ($post) { unset($post['content']); return $post; }, $posts));
});

// ---------- Administration ----------

$router->get('\/blog\/articles', function($params) use ($db) {
    try {
        $rows = blog_is_admin()
            ? $db->fetchAll(BLOG_ADMIN_SELECT . " ORDER BY a.status = 'submitted' DESC, a.updated_at DESC")
            : $db->fetchAll(BLOG_ADMIN_SELECT . " WHERE a.author_id = ? ORDER BY a.updated_at DESC", [getCurrentUser()['id']]);
    } catch (Exception $e) {
        if (strpos($e->getMessage(), 'blog_categories') !== false) {
            Response::error('Le blog demande le script api/sql/refonte_09_categories.sql', 409);
        }
        if (strpos($e->getMessage(), 'blog_articles') !== false) {
            Response::error('Le blog demande le script api/sql/refonte_06_blog.sql', 409);
        }
        Response::error('Lecture impossible : ' . $e->getMessage(), 500);
    }
    Response::success(array_map('blog_admin_row', $rows));
}, ['editorMiddleware']);

$router->get('\/blog\/articles/:id', function($params) use ($db) {
    Response::success(blog_admin_row(blog_find_for_user($db, $params['id']), true));
}, ['editorMiddleware']);

$router->post('\/blog\/articles', function($params) use ($db) {
    [$values, $error] = blog_validate($db, Router::getBody());
    if ($error !== null) {
        Response::error($error, 400);
    }
    $user = getCurrentUser();
    $db->query(
        "INSERT INTO blog_articles (title, type, summary, content, cover_url, project_id, author_id, author_name, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'draft')",
        [$values['title'], $values['type'], $values['summary'], $values['content'], $values['cover_url'], $values['project_id'], $user['id'], $user['full_name']]
    );
    Response::success(['id' => (int) $db->lastInsertId()], 'Brouillon enregistré', 201);
}, ['editorMiddleware']);

$router->put('\/blog\/articles/:id', function($params) use ($db) {
    $article = blog_find_for_user($db, $params['id']);
    if (!blog_admin_row($article)['can_edit']) {
        Response::forbidden("Cet article n'est plus modifiable : demande à l'admin");
    }
    [$values, $error] = blog_validate($db, Router::getBody());
    if ($error !== null) {
        Response::error($error, 400);
    }
    // Un article en ligne ne peut pas perdre son resume ni son contenu
    if (in_array($article['status'], ['published', 'hidden', 'submitted'], true) && ($missing = blog_missing($values)) !== null) {
        Response::error($missing, 400);
    }
    $db->query(
        "UPDATE blog_articles SET title = ?, type = ?, summary = ?, content = ?, cover_url = ?, project_id = ? WHERE id = ?",
        [$values['title'], $values['type'], $values['summary'], $values['content'], $values['cover_url'], $values['project_id'], $article['id']]
    );
    Response::success(null, 'Article enregistré');
}, ['editorMiddleware']);

$router->post('\/blog\/articles/:id/submit', function($params) use ($db) {
    $article = blog_find_for_user($db, $params['id']);
    if (blog_is_admin()) {
        Response::error("L'admin publie directement, sans soumettre", 400);
    }
    if (!in_array($article['status'], BLOG_EDITABLE_BY_AUTHOR, true)) {
        Response::error('Cet article a déjà été soumis', 400);
    }
    if (($missing = blog_missing($article)) !== null) {
        Response::error($missing, 400);
    }
    // La remarque de renvoi reste visible jusqu'a la nouvelle soumission
    $db->query("UPDATE blog_articles SET status = 'submitted', review_note = NULL WHERE id = ?", [$article['id']]);

    Mailer::send(
        'Article soumis : ' . $article['title'],
        implode("\n", [
            getCurrentUser()['full_name'] . ' a soumis un article au DevDynamics Blog.',
            '',
            'Titre : ' . $article['title'],
            'Catégorie : ' . ($article['category_name'] ?? $article['type']),
            '',
            $article['summary'],
            '',
            'À relire dans l\'administration : ' . Blog::siteUrl() . '/pages/admin-dashboard.html#blog',
        ])
    );
    Response::success(null, "Article soumis à l'admin");
}, ['editorMiddleware']);

$router->put('\/blog\/articles/:id/status', function($params) use ($db) {
    $body = Router::getBody();
    $target = $body['status'] ?? '';
    $article = blog_find_for_user($db, $params['id']);
    $from = $article['status'];

    // Ce que l'admin peut faire depuis chaque etat (CDC 18.5)
    $allowed = [
        'published' => ['draft', 'submitted', 'returned', 'published', 'hidden'],
        'returned' => ['submitted'],
        'hidden' => ['published'],
        'draft' => ['published', 'hidden'],
    ];
    if (!isset($allowed[$target])) {
        Response::error('Action inconnue', 400);
    }
    if (!in_array($from, $allowed[$target], true)) {
        Response::error('Action impossible depuis cet état', 409);
    }

    if ($target === 'returned') {
        $note = is_string($body['note'] ?? null) ? trim($body['note']) : '';
        if ($note === '') {
            Response::error('Écris une remarque pour le rédacteur', 400);
        }
        $note = mb_substr($note, 0, BLOG_REVIEW_NOTE_MAX);
        $db->query("UPDATE blog_articles SET status = 'returned', review_note = ? WHERE id = ?", [$note, $article['id']]);
        blog_notify_author($db, $article, 'Ton article est à revoir : ' . $article['title'], [
            "L'admin te renvoie ton article « " . $article['title'] . ' » avec cette remarque :',
            '',
            $note,
            '',
            'Corrige-le, puis soumets-le à nouveau.',
        ]);
        Response::success(null, 'Article renvoyé au rédacteur');
    }

    if ($target === 'published') {
        if (($missing = blog_missing($article)) !== null) {
            Response::error($missing, 400);
        }
        $publishAt = null;
        if (($body['publish_at'] ?? '') !== '' && ($body['publish_at'] ?? null) !== null) {
            $publishAt = Blog::toUtc($body['publish_at']);
            if ($publishAt === null) {
                Response::error('Date de publication invalide', 400);
            }
        } elseif ($article['publish_at'] && in_array($from, ['published', 'hidden'], true)) {
            $publishAt = $article['publish_at'];
        } else {
            $publishAt = Blog::now();
        }

        // L'adresse courte est fixee a la premiere publication, puis ne change plus
        $slug = $article['slug'];
        if (!$slug) {
            $base = Blog::slug($article['title']) ?: 'article';
            for ($attempt = 1; $attempt <= 50 && !$slug; $attempt++) {
                $candidate = $attempt === 1 ? $base : "{$base}-{$attempt}";
                if (!$db->fetchOne("SELECT id FROM blog_articles WHERE slug = ? LIMIT 1", [$candidate])) {
                    $slug = $candidate;
                }
            }
            if (!$slug) {
                Response::error('Trop d\'articles portent déjà ce titre', 409);
            }
        }

        $db->query(
            "UPDATE blog_articles SET status = 'published', publish_at = ?, slug = ?, review_note = NULL WHERE id = ?",
            [$publishAt, $slug, $article['id']]
        );

        $scheduled = $publishAt > Blog::now();
        if ($from !== 'published' && $from !== 'hidden') {
            $url = Blog::siteUrl() . Blog::articleUrl($slug);
            blog_notify_author($db, $article, ($scheduled ? 'Ton article est programmé : ' : 'Ton article est publié : ') . $article['title'], $scheduled
                ? ["Ton article « {$article['title']} » est validé. Il paraîtra le " . Blog::frenchDateTime($publishAt) . ' (heure d\'Haïti), à cette adresse :', '', $url]
                : ["Ton article « {$article['title']} » est en ligne :", '', $url]);
        }
        Response::success(['slug' => $slug, 'scheduled' => $scheduled], $scheduled ? 'Article programmé' : 'Article publié');
    }

    // hidden ou draft : l'adresse courte est gardee pour une prochaine publication
    $db->query("UPDATE blog_articles SET status = ? WHERE id = ?", [$target, $article['id']]);
    Response::success(null, $target === 'hidden' ? 'Article masqué' : 'Article retiré du site');
}, ['adminMiddleware']);

$router->delete('\/blog\/articles/:id', function($params) use ($db) {
    $article = blog_find_for_user($db, $params['id']);
    if (!blog_is_admin() && !in_array($article['status'], BLOG_EDITABLE_BY_AUTHOR, true)) {
        Response::forbidden("Cet article n'est plus modifiable : demande à l'admin");
    }
    $db->query("DELETE FROM blog_articles WHERE id = ?", [$article['id']]);
    Response::success(null, 'Article supprimé');
}, ['editorMiddleware']);

// ---------- Categories ----------

/** Une autre categorie porte-t-elle deja ce nom ? Sans tenir compte des accents ni des majuscules. */
function blog_category_name_taken($db, $name, $exceptId = 0) {
    return (bool) $db->fetchOne("SELECT id FROM blog_categories WHERE name = ? AND id <> ? LIMIT 1", [$name, $exceptId]);
}

function blog_find_category($db, $id) {
    $row = $db->fetchOne("SELECT * FROM blog_categories WHERE id = ? LIMIT 1", [(int) $id]);
    if (!$row) {
        Response::notFound('Catégorie introuvable');
    }
    return $row;
}

$router->get('\/blog\/categories', function($params) use ($db) {
    $rows = $db->fetchAll(
        "SELECT c.id, c.slug, c.name, c.plural, COUNT(a.id) AS articles
         FROM blog_categories c LEFT JOIN blog_articles a ON a.type = c.slug
         GROUP BY c.id, c.slug, c.name, c.plural ORDER BY c.id"
    );
    Response::success(array_map(fn($row) => ['id' => (int) $row['id'], 'articles' => (int) $row['articles']] + $row, $rows));
}, ['editorMiddleware']);

$router->post('\/blog\/categories', function($params) use ($db) {
    [$values, $error] = Blog::validateCategory(Router::getBody());
    if ($error !== null) {
        Response::error($error, 400);
    }
    if (blog_category_name_taken($db, $values['name'])) {
        Response::error('Cette catégorie existe déjà', 409);
    }
    // Une categorie renommee garde son adresse : elle peut donc etre deja prise
    $existing = Blog::categories($db);
    $base = text_slug($values['name'], 45);
    // Un slug tout en chiffres deviendrait un nombre dans les tableaux de PHP
    if (ctype_digit($base)) $base = "categorie-{$base}";
    $slug = $base;
    for ($n = 2; isset($existing[$slug]); $n++) {
        $slug = "{$base}-{$n}";
    }

    $pdo = $db->getConnection();
    $pdo->beginTransaction();
    try {
        $db->query("INSERT INTO blog_categories (slug, name, plural) VALUES (?, ?, ?)", [$slug, $values['name'], $values['plural']]);
        $id = (int) $db->lastInsertId();
        Newsletter::extendToNewCategory($db, $slug, count($existing));
        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        Response::error("La catégorie n'a pas pu être ajoutée", 500);
    }
    Response::success(['id' => $id, 'slug' => $slug], 'Catégorie ajoutée', 201);
}, ['adminMiddleware']);

$router->put('\/blog\/categories/:id', function($params) use ($db) {
    $category = blog_find_category($db, $params['id']);
    [$values, $error] = Blog::validateCategory(Router::getBody());
    if ($error !== null) {
        Response::error($error, 400);
    }
    if (blog_category_name_taken($db, $values['name'], $category['id'])) {
        Response::error('Une autre catégorie porte déjà ce nom', 409);
    }
    // Le slug ne bouge pas : les articles, les abonnes et les liens partages le suivent
    $db->query("UPDATE blog_categories SET name = ?, plural = ? WHERE id = ?", [$values['name'], $values['plural'], $category['id']]);
    Response::success(null, 'Catégorie renommée');
}, ['adminMiddleware']);

$router->delete('\/blog\/categories/:id', function($params) use ($db) {
    $category = blog_find_category($db, $params['id']);
    if (count(Blog::categories($db)) <= 1) {
        Response::error('Le blog a besoin d\'au moins une catégorie', 409);
    }
    // Le controle est dans la requete : un article cree au meme instant ne
    // se retrouve pas sans categorie
    $deleted = $db->query(
        "DELETE FROM blog_categories WHERE id = ? AND NOT EXISTS (SELECT 1 FROM blog_articles WHERE type = ?)",
        [$category['id'], $category['slug']]
    );
    if ($deleted->rowCount() === 0) {
        Response::error('Des articles sont dans cette catégorie : change leur catégorie avant de la supprimer', 409);
    }
    Response::success(null, 'Catégorie supprimée');
}, ['adminMiddleware']);

$router->post('\/blog\/preview', function($params) use ($db) {
    $content = Router::getBody()['content'] ?? '';
    if (!is_string($content) || mb_strlen($content) > BLOG_CONTENT_MAX) {
        Response::error('Contenu invalide', 400);
    }
    Response::success(['html' => Blog::markdown($content), 'reading_minutes' => Blog::readingMinutes($content)]);
}, ['editorMiddleware']);
