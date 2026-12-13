<?php
/**
 * Authentication Routes
 * POST /api/auth/login - User login
 * POST /api/auth/register - User registration (admin only)
 * PUT  /api/auth/password - Changer son propre mot de passe (connecte)
 * POST /api/auth/forgot   - Recevoir un lien de reinitialisation (public)
 * POST /api/auth/reset    - Choisir un nouveau mot de passe avec ce lien (public)
 */

require_once __DIR__ . '/../utils/RateLimit.php';
require_once __DIR__ . '/../utils/Mailer.php';
require_once __DIR__ . '/../utils/Blog.php';

const PASSWORD_MIN_LENGTH = 10;
const LOGIN_MAX_ATTEMPTS = 20;
const LOGIN_WINDOW_SECONDS = 900;
// Le lien envoye par e-mail ne vaut qu'une heure, et une seule fois (CDC 18.7)
const PASSWORD_RESET_SECONDS = 3600;

function password_problem($password) {
    if (!is_string($password) || mb_strlen($password) < PASSWORD_MIN_LENGTH) {
        return 'Le mot de passe doit compter au moins ' . PASSWORD_MIN_LENGTH . ' caractères';
    }
    if (strlen($password) > 72) {
        // bcrypt ignore ce qui depasse 72 octets : mieux vaut le dire
        return 'Le mot de passe ne doit pas dépasser 72 caractères';
    }
    return null;
}

$router = Router::getInstance();
$db = Database::getInstance();

// Login route
$router->post('\/auth/login', function($params) use ($db) {
    $body = Router::getBody();

    // Validate input
    if (empty($body['email']) || empty($body['password'])) {
        Response::error('Email and password are required', 400);
    }
    // Compte avant la verification : sinon un robot pourrait essayer des mots
    // de passe sans fin et reconnaitre le bon a la reponse.
    if (rate_limited($db, 'login', LOGIN_MAX_ATTEMPTS, LOGIN_WINDOW_SECONDS)) {
        Response::error('Trop d\'essais de connexion. Réessaie dans 15 minutes.', 429);
    }

    try {
        // Find user
        $user = $db->fetchOne(
            "SELECT * FROM users WHERE email = ? LIMIT 1",
            [$body['email']]
        );

        if (!$user) {
            Response::error('Invalid credentials', 401);
        }

        // La colonne s'appelle password_hash : lire $user['password'] renvoyait
        // null, et password_verify(null) echoue toujours. La connexion ne
        // pouvait donc jamais aboutir, quel que soit le mot de passe saisi.
        if (!password_verify($body['password'], $user['password_hash'])) {
            Response::error('Invalid credentials', 401);
        }

        // Un compte desactive ne doit pas obtenir de jeton. Le controle vient
        // apres la verification du mot de passe : sinon la reponse revelerait
        // l'existence d'un compte a qui ne connait pas son mot de passe.
        if (isset($user['is_active']) && (int) $user['is_active'] !== 1) {
            Response::forbidden('Ce compte est desactive. Contacte un administrateur.');
        }

        // Generate JWT token
        $token = JWT::encode([
            'id' => $user['id'],
            'email' => $user['email'],
            'role' => $user['role']
        ]);

        // Return user info and token
        Response::success([
            'token' => $token,
            'user' => [
                'id' => $user['id'],
                'email' => $user['email'],
                'full_name' => $user['full_name'],
                'role' => $user['role']
            ]
        ], 'Login successful');

    } catch (Exception $e) {
        Response::error('Login failed: ' . $e->getMessage(), 500);
    }
});

// Register route (admin only)
$router->post('\/auth/register', function($params) use ($db) {
    $body = Router::getBody();

    // Validate input
    if (empty($body['email']) || empty($body['password']) || empty($body['name'])) {
        Response::error('Nom, e-mail et mot de passe sont obligatoires', 400);
    }
    if (!is_string($body['name']) || mb_strlen(trim($body['name'])) > 255) {
        Response::error('Nom invalide', 400);
    }
    $body['name'] = trim($body['name']);

    // Validate email format
    if (!is_string($body['email']) || strlen($body['email']) > 100 || !filter_var($body['email'], FILTER_VALIDATE_EMAIL)) {
        Response::error('Adresse e-mail invalide', 400);
    }
    if (($problem = password_problem($body['password'])) !== null) {
        Response::error($problem, 400);
    }

    try {
        // Check if user exists
        $existing = $db->fetchOne(
            "SELECT id FROM users WHERE email = ? LIMIT 1",
            [$body['email']]
        );

        if ($existing) {
            Response::error('Un compte existe déjà avec cette adresse', 409);
        }

        // Hash password
        $hashedPassword = password_hash($body['password'], PASSWORD_BCRYPT);

        // Les seuls roles que la colonne accepte sont admin et editor. Par defaut le
        // moins eleve : un role oublie ne doit jamais ouvrir l'administration.
        $role = $body['role'] ?? 'editor';
        if (!in_array($role, ['admin', 'editor'], true)) {
            $role = 'editor';
        }

        $db->query(
            "INSERT INTO users (full_name, email, password_hash, role, created_at)
             VALUES (?, ?, ?, ?, NOW())",
            [$body['name'], $body['email'], $hashedPassword, $role]
        );

        $userId = $db->lastInsertId();

        Response::success([
            'id' => $userId,
            'full_name' => $body['name'],
            'email' => $body['email'],
            'role' => $role
        ], 'User registered successfully', 201);

    } catch (Exception $e) {
        Response::error('Registration failed: ' . $e->getMessage(), 500);
    }
}, ['adminMiddleware']);


// ---------- Mots de passe ----------

$router->put('\/auth/password', function($params) use ($db) {
    $body = Router::getBody();
    $user = getCurrentUser();

    $account = $db->fetchOne("SELECT id, password_hash FROM users WHERE id = ? LIMIT 1", [$user['id']]);
    if (!$account || !password_verify((string) ($body['current_password'] ?? ''), $account['password_hash'])) {
        Response::error('Le mot de passe actuel est incorrect', 400);
    }
    if (($problem = password_problem($body['new_password'] ?? null)) !== null) {
        Response::error($problem, 400);
    }

    $db->query("UPDATE users SET password_hash = ? WHERE id = ?", [password_hash($body['new_password'], PASSWORD_BCRYPT), $user['id']]);
    Response::success(null, 'Mot de passe modifié');
}, ['authMiddleware']);

$router->post('\/auth/forgot', function($params) use ($db) {
    $body = Router::getBody();
    // Meme reponse qu'un compte existe ou non : la page ne doit pas servir a
    // deviner quelles adresses ont un compte.
    $answer = "Si un compte correspond à cette adresse, un lien vient d'y être envoyé. Il est valable une heure. Pense à regarder dans les courriers indésirables.";

    if (rate_limited($db, 'forgot', 5, 3600)) {
        Response::error('Trop de demandes. Réessaie dans une heure.', 429);
    }
    $email = is_string($body['email'] ?? null) ? trim($body['email']) : '';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        Response::error('Adresse e-mail invalide', 400);
    }

    $account = $db->fetchOne("SELECT id, email, full_name, is_active FROM users WHERE email = ? LIMIT 1", [$email]);
    if ($account && (int) $account['is_active'] === 1) {
        $token = bin2hex(random_bytes(32));
        // Un seul lien en cours par compte : le dernier demande
        $db->query("DELETE FROM password_resets WHERE user_id = ?", [$account['id']]);
        $db->query(
            "INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?, ?, ?)",
            [$account['id'], hash('sha256', $token), gmdate('Y-m-d H:i:s', time() + PASSWORD_RESET_SECONDS)]
        );

        $link = Blog::siteUrl() . '/pages/mot-de-passe.html?t=' . $token;
        Mailer::send(
            'Réinitialiser ton mot de passe DevDynamics',
            implode("\n", [
                'Bonjour ' . $account['full_name'] . ',',
                '',
                'Une demande de nouveau mot de passe a été faite pour ton compte de l\'administration DevDynamics.',
                'Pour choisir un nouveau mot de passe, ouvre ce lien. Il est valable une heure et ne sert qu\'une fois :',
                '',
                $link,
                '',
                'Si tu n\'as rien demandé, ignore ce message : ton mot de passe ne change pas.',
            ]),
            null, '', $account['email']
        );
    }

    Response::success(null, $answer);
});

$router->post('\/auth/reset', function($params) use ($db) {
    $body = Router::getBody();

    if (rate_limited($db, 'reset', 10, 3600)) {
        Response::error('Trop de tentatives. Réessaie dans une heure.', 429);
    }
    $token = is_string($body['token'] ?? null) ? $body['token'] : '';
    if (($problem = password_problem($body['password'] ?? null)) !== null) {
        Response::error($problem, 400);
    }

    $reset = $token === '' ? null : $db->fetchOne(
        "SELECT r.id, r.user_id FROM password_resets r
         JOIN users u ON u.id = r.user_id AND u.is_active = 1
         WHERE r.token_hash = ? AND r.used_at IS NULL AND r.expires_at > ? LIMIT 1",
        [hash('sha256', $token), gmdate('Y-m-d H:i:s')]
    );
    if (!$reset) {
        Response::error('Ce lien a expiré ou a déjà servi. Demande un nouveau lien.', 400);
    }

    // Le lien est consomme avant le changement : deux envois simultanes du
    // meme lien ne passent pas tous les deux.
    $used = $db->query("UPDATE password_resets SET used_at = ? WHERE id = ? AND used_at IS NULL", [gmdate('Y-m-d H:i:s'), $reset['id']]);
    if ($used && $used->rowCount() === 0) {
        Response::error('Ce lien a expiré ou a déjà servi. Demande un nouveau lien.', 400);
    }
    $db->query("UPDATE users SET password_hash = ? WHERE id = ?", [password_hash($body['password'], PASSWORD_BCRYPT), $reset['user_id']]);
    $db->query("DELETE FROM password_resets WHERE user_id = ? AND used_at IS NULL", [$reset['user_id']]);

    Response::success(null, 'Mot de passe modifié. Tu peux te connecter.');
});
