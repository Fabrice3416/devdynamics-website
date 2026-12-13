<?php
/**
 * /blog/adresse-de-l-article — un article publie.
 *
 * Page complete produite par le serveur : WhatsApp et Facebook lisent la page
 * sans executer son JavaScript, et l'apercu d'un lien partage vient des
 * balises og: ecrites ici (CDC 18.2). Un article programme reste introuvable
 * jusqu'a son heure (CDC 18.6).
 */

date_default_timezone_set('UTC');
ini_set('display_errors', '0');

require_once __DIR__ . '/../api/config/database.php';
require_once __DIR__ . '/../api/utils/Blog.php';
require_once __DIR__ . '/../api/utils/BlogLayout.php';

$slug = is_string($_GET['slug'] ?? null) ? $_GET['slug'] : '';
if (!preg_match('/^[a-z0-9-]{1,140}$/', $slug)) {
    blog_error_page(404, 'Article introuvable', "Cet article n'existe pas ou n'est plus publié.");
}

$db = blog_database();
try {
    $post = Blog::findVisible($db, $slug);
    $categories = Blog::categories($db);
} catch (Exception $e) {
    error_log('blog/article : ' . $e->getMessage());
    blog_error_page(503, 'Blog indisponible', 'Cet article ne peut pas être affiché pour le moment. Réessayez dans un instant.');
}
if (!$post) {
    blog_error_page(404, 'Article introuvable', "Cet article n'existe pas ou n'est plus publié.");
}

$body = Blog::markdown($post['content']);
$hasCode = str_contains($body, '<pre><code');
$link = Blog::siteUrl() . $post['url'];

blog_page_start([
    'title' => $post['title'] . ' | DevDynamics Blog',
    'share_title' => $post['title'],
    'description' => $post['summary'],
    'canonical' => $post['url'],
    'image' => $post['cover_url'],
    'type' => 'article',
    'published' => $post['publish_at'],
]);
?>
    <article class="article">
      <header class="page-head">
        <div class="container reading">
          <nav class="breadcrumb" aria-label="Fil d'Ariane">
            <ol>
              <li><a href="/index.html">Accueil</a></li>
              <li><a href="/blog/">Blog</a></li>
              <li><a href="/blog/?type=<?= blog_e(rawurlencode($post['type'])) ?>"><?= blog_e($post['type_plural']) ?></a></li>
            </ol>
          </nav>
          <span class="tag"><?= blog_e($post['type_label']) ?></span>
          <h1><?= blog_e($post['title']) ?></h1>
          <p><?= blog_e($post['summary']) ?></p>
          <p class="article-meta">
            <span><i class="ti ti-user" aria-hidden="true"></i> <?= blog_e($post['author_name']) ?></span>
            <span><i class="ti ti-calendar" aria-hidden="true"></i> <time datetime="<?= blog_e(gmdate('c', strtotime($post['publish_at'] . ' UTC'))) ?>"><?= blog_e($post['date_label']) ?></time></span>
            <span><i class="ti ti-clock" aria-hidden="true"></i> <?= (int) $post['reading_minutes'] ?> min de lecture</span>
          </p>
        </div>
      </header>

      <div class="section">
        <div class="container reading">
<?php if ($post['cover_url']): ?>
          <img class="article-cover" src="/<?= blog_e($post['cover_url']) ?>" alt="Illustration de l'article : <?= blog_e($post['title']) ?>">
<?php endif; ?>
          <div class="prose">
<?= $body ?>
          </div>

<?php if ($post['project_slug']): ?>
          <p class="article-project"><i class="ti ti-folders" aria-hidden="true"></i> Cet article se rattache au projet <a href="/pages/realisation.html?p=<?= blog_e(rawurlencode($post['project_slug'])) ?>"><?= blog_e($post['project_name']) ?></a>.</p>
<?php endif; ?>

          <div class="article-share">
            <a class="btn btn-outline" href="https://wa.me/?text=<?= blog_e(rawurlencode($post['title'] . ' ' . $link)) ?>" target="_blank" rel="noopener"><i class="ti ti-brand-whatsapp" aria-hidden="true"></i> Partager sur WhatsApp</a>
            <button type="button" class="btn btn-outline" data-copy-link="<?= blog_e($link) ?>" hidden><i class="ti ti-link" aria-hidden="true"></i> <span>Copier le lien</span></button>
          </div>

          <?= blog_newsletter_form($categories) ?>

          <p class="blog-invite">Une question, une remarque ? <a href="/pages/contact.html">Écrivez-nous</a>. <a href="/blog/">Tous les articles</a></p>
        </div>
      </div>
    </article>
<?php
blog_page_end($hasCode ? ['/js/vendor/highlight.min.js?v=11.9.0', '/js/pages/blog.js'] : ['/js/pages/blog.js']);
