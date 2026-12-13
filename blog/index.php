<?php
/**
 * /blog — la liste des articles publies, filtrable par categorie.
 * Produite par le serveur : lisible sans JavaScript et sur une connexion lente.
 */

date_default_timezone_set('UTC');
ini_set('display_errors', '0');

require_once __DIR__ . '/../api/config/database.php';
require_once __DIR__ . '/../api/utils/Blog.php';
require_once __DIR__ . '/../api/utils/BlogLayout.php';

const BLOG_PER_PAGE = 12;

$db = blog_database();

$pageNumber = max(1, (int) ($_GET['page'] ?? 1));

try {
    $categories = Blog::categories($db);
    $type = isset($_GET['type']) && is_string($_GET['type']) && isset($categories[$_GET['type']]) ? $_GET['type'] : null;
    $total = Blog::countVisible($db, ['type' => $type]);
    $posts = Blog::visible($db, ['type' => $type, 'limit' => BLOG_PER_PAGE, 'offset' => ($pageNumber - 1) * BLOG_PER_PAGE]);
} catch (Exception $e) {
    error_log('blog/index : ' . $e->getMessage());
    blog_error_page(503, 'Blog indisponible', 'Le blog ne peut pas être affiché pour le moment. Réessayez dans un instant.');
}
$pages = max(1, (int) ceil($total / BLOG_PER_PAGE));

$query = function ($type, $page = 1) {
    $params = array_filter(['type' => $type, 'page' => $page > 1 ? $page : null]);
    return '/blog/' . ($params ? '?' . http_build_query($params) : '');
};

$title = $type ? $categories[$type]['plural'] . ' | DevDynamics Blog' : 'DevDynamics Blog';
blog_page_start([
    'title' => $title,
    'share_title' => 'DevDynamics Blog',
    'description' => 'Les nouvelles des projets de DevDynamics et des articles techniques, depuis Cap-Haïtien.',
    'canonical' => $query($type, $pageNumber),
    'noindex' => $pageNumber > $pages,
]);
?>
    <div class="page-head">
      <div class="container">
        <nav class="breadcrumb" aria-label="Fil d'Ariane">
          <ol>
            <li><a href="/index.html">Accueil</a></li>
            <li aria-current="page">Blog</li>
          </ol>
        </nav>
        <h1>DevDynamics Blog</h1>
        <p>Les nouvelles de nos projets et des articles techniques pour apprendre pas à pas.</p>
      </div>
    </div>

    <section class="section">
      <div class="container">
        <nav class="filters" aria-label="Catégories">
          <a class="filter<?= $type === null ? ' is-active' : '' ?>" href="/blog/"<?= $type === null ? ' aria-current="page"' : '' ?>>Tout</a>
<?php foreach ($categories as $key => $category): ?>
          <a class="filter<?= $type === $key ? ' is-active' : '' ?>" href="<?= blog_e($query($key)) ?>"<?= $type === $key ? ' aria-current="page"' : '' ?>><?= blog_e($category['plural']) ?></a>
<?php endforeach; ?>
        </nav>

<?php if (!$posts): ?>
        <p class="state-message"><?= $type ? 'Aucun article dans cette catégorie pour le moment.' : 'Aucun article pour le moment. Revenez bientôt.' ?></p>
<?php else: ?>
        <div class="grid">
<?php foreach ($posts as $post): ?>
          <?= blog_card($post) ?>

<?php endforeach; ?>
        </div>
<?php endif; ?>

<?php if ($pages > 1): ?>
        <nav class="pagination" aria-label="Pages">
<?php if ($pageNumber > 1): ?>
          <a class="btn btn-outline" href="<?= blog_e($query($type, $pageNumber - 1)) ?>" rel="prev"><i class="ti ti-arrow-left" aria-hidden="true"></i> Plus récents</a>
<?php endif; ?>
          <span>Page <?= $pageNumber ?> sur <?= $pages ?></span>
<?php if ($pageNumber < $pages): ?>
          <a class="btn btn-outline" href="<?= blog_e($query($type, $pageNumber + 1)) ?>" rel="next">Plus anciens <i class="ti ti-arrow-right" aria-hidden="true"></i></a>
<?php endif; ?>
        </nav>
<?php endif; ?>

        <?= blog_newsletter_form($categories) ?>

        <p class="blog-invite">Une idée d'article, une question sur un tutoriel ? <a href="/pages/contact.html">Écrivez-nous</a>.</p>
      </div>
    </section>
<?php
blog_page_end();
