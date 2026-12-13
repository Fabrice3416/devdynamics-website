<?php
/**
 * Droits de chaque route de l'API — sans base de donnees.
 *
 *     php tests/droits.php
 *
 * Charge toutes les routes et verifie la protection de chacune. Un redacteur
 * du blog ne doit atteindre que le blog, l'envoi d'images et son propre mot
 * de passe (CDC 18.7 et 18.10). Une route ajoutee sans protection, ou ouverte
 * aux redacteurs par megarde, fait echouer ce test : la liste ci-dessous doit
 * alors etre revue en connaissance de cause.
 */

$ROOT = dirname(__DIR__);

class Response {
    public static function __callStatic($name, $args) { throw new Exception("Response::{$name} au chargement"); }
}
class Router {
    public static $routes = [];
    public static function getInstance() { static $i; return $i ??= new self(); }
    public function __call($method, $args) { self::$routes[strtoupper($method) . ' ' . stripslashes($args[0])] = $args[2] ?? []; }
    public static function getBody() { return []; }
    public static function getQueryParam($k, $d = null) { return $d; }
}
class Database {
    public static function getInstance() { return new self(); }
    public function __call($name, $args) { return []; }
}

require_once $ROOT . '/api/middleware/auth.php';
foreach (glob($ROOT . '/api/routes/*.php') as $file) {
    require_once $file;
}

// Ouvertes a tous : lecture publique et envois des visiteurs
$PUBLIC = [
    'POST /auth/login', 'POST /auth/forgot', 'POST /auth/reset',
    'POST /contact', 'GET /organization',
    'GET /projects', 'GET /projects/:slug',
    'GET /partners',
    'GET /blog/posts', 'POST /audience',
    'POST /attendance',
    'GET /project-testimonials/collect/:slug', 'POST /project-testimonials/collect/:slug',
    'GET /project-testimonials/featured', 'GET /project-testimonials/project/:slug',
    'GET /forms/public/:slug', 'POST /forms/public/:slug/responses',
];
// Ouvertes a tout compte connecte, redacteur compris
$EDITOR = [
    'GET /blog/articles', 'GET /blog/articles/:id', 'POST /blog/articles', 'PUT /blog/articles/:id',
    'POST /blog/articles/:id/submit', 'DELETE /blog/articles/:id', 'POST /blog/preview',
    'GET /blog/categories',
    'POST /uploads',
];
$CONNECTED = ['PUT /auth/password'];

$failures = 0;
$total = 0;
function check($label, $ok, $detail = '') {
    global $failures, $total;
    $total++;
    echo ($ok ? '  ok  ' : ' FAIL ') . $label . ($ok || $detail === '' ? '' : " : {$detail}") . "\n";
    if (!$ok) $failures++;
}

$routes = Router::$routes;
check('les routes sont chargées', count($routes) > 40, (string) count($routes));

foreach ($routes as $route => $middleware) {
    if (in_array($route, $PUBLIC, true)) {
        check("{$route} : publique", $middleware === []);
    } elseif (in_array($route, $EDITOR, true)) {
        check("{$route} : rédacteur ou admin", $middleware === ['editorMiddleware'], json_encode($middleware));
    } elseif (in_array($route, $CONNECTED, true)) {
        check("{$route} : compte connecté", $middleware === ['authMiddleware'], json_encode($middleware));
    } else {
        check("{$route} : admin seulement", $middleware === ['adminMiddleware'], json_encode($middleware));
    }
}

// Les decisions sur un article restent a l'admin
check('publier, renvoyer, masquer : admin seulement', ($routes['PUT /blog/articles/:id/status'] ?? null) === ['adminMiddleware']);
check('newsletter : admin seulement', ($routes['POST /newsletter/articles/:id/send'] ?? null) === ['adminMiddleware'] && ($routes['GET /newsletter'] ?? null) === ['adminMiddleware'] && ($routes['DELETE /newsletter/subscribers/:id'] ?? null) === ['adminMiddleware']);
check('ajouter, renommer, supprimer une catégorie : admin seulement', array_map(fn($r) => $routes[$r] ?? null, ['POST /blog/categories', 'PUT /blog/categories/:id', 'DELETE /blog/categories/:id']) === array_fill(0, 3, ['adminMiddleware']));
check('comptes : admin seulement', ($routes['POST /auth/register'] ?? null) === ['adminMiddleware'] && ($routes['PUT /admin/users/:id/active'] ?? null) === ['adminMiddleware']);

echo "\n" . ($failures ? "{$failures} echec(s) sur {$total}\n" : "Tout est bon ({$total} contrôles).\n");
exit($failures ? 1 : 0);
