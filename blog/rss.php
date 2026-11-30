<?php
/**
 * /blog/rss.xml — les 20 derniers articles publies. Un article programme
 * n'y entre qu'a son heure.
 */

date_default_timezone_set('UTC');
ini_set('display_errors', '0');

require_once __DIR__ . '/../api/config/database.php';
require_once __DIR__ . '/../api/utils/Blog.php';
require_once __DIR__ . '/../api/utils/BlogLayout.php';

try {
    $posts = Blog::visible(Database::getInstance(), ['limit' => 20]);
} catch (Exception $e) {
    error_log('blog/rss : ' . $e->getMessage());
    http_response_code(503);
    exit;
}

$site = Blog::siteUrl();
$x = fn($value) => htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

header('Content-Type: application/rss+xml; charset=utf-8');
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
?>
<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom">
  <channel>
    <title>DevDynamics Blog</title>
    <link><?= $x($site) ?>/blog/</link>
    <atom:link href="<?= $x($site) ?>/blog/rss.xml" rel="self" type="application/rss+xml"/>
    <description>Les nouvelles des projets de DevDynamics et des articles techniques.</description>
    <language>fr</language>
<?php if ($posts): ?>
    <lastBuildDate><?= $x(gmdate(DATE_RSS, strtotime($posts[0]['publish_at'] . ' UTC'))) ?></lastBuildDate>
<?php endif; ?>
<?php foreach ($posts as $post): ?>
    <item>
      <title><?= $x($post['title']) ?></title>
      <link><?= $x($site . $post['url']) ?></link>
      <guid isPermaLink="true"><?= $x($site . $post['url']) ?></guid>
      <pubDate><?= $x(gmdate(DATE_RSS, strtotime($post['publish_at'] . ' UTC'))) ?></pubDate>
      <category><?= $x($post['type_label']) ?></category>
      <description><?= $x($post['summary']) ?></description>
    </item>
<?php endforeach; ?>
  </channel>
</rss>
