<?php
/**
 * Authentication Middleware
 * Verify JWT tokens and user roles
 */

require_once __DIR__ . '/../utils/JWT.php';

/**
 * Verify JWT token middleware
 */
function authMiddleware() {
    $token = JWT::getTokenFromHeader();

    if (!$token) {
        Response::unauthorized('No token provided');
    }

    try {
        $decoded = JWT::decode($token);
    } catch (Exception $e) {
        Response::unauthorized('Invalid or expired token');
    }

    // Le compte est relu a chaque requete : un jeton vaut sept jours, et un
    // compte desactive ou supprime ne doit pas garder l'acces jusque-la. Le
    // role vient aussi de la base, pas du jeton.
    $account = Database::getInstance()->fetchOne(
        "SELECT id, email, full_name, role, is_active FROM users WHERE id = ? LIMIT 1",
        [$decoded['id'] ?? 0]
    );
    if (!$account || (int) $account['is_active'] !== 1) {
        Response::unauthorized('Session invalide');
    }

    // Store user info in global variable for access in routes
    $GLOBALS['user'] = [
        'id' => (int) $account['id'],
        'email' => $account['email'],
        'full_name' => $account['full_name'],
        'role' => $account['role'],
    ];
}

/**
 * Verify admin role middleware
 */
function adminMiddleware() {
    // First authenticate
    authMiddleware();

    // Then check if admin
    if (!isset($GLOBALS['user']) || $GLOBALS['user']['role'] !== 'admin') {
        Response::forbidden('Admin access required');
    }
}

/**
 * Verify admin or editor role middleware
 *
 * La colonne users.role est un enum ('admin','editor') : le role
 * 'instructor' que ce code testait ne pouvait jamais exister.
 */
function editorMiddleware() {
    // First authenticate
    authMiddleware();

    // Then check if admin or editor
    $role = $GLOBALS['user']['role'] ?? '';
    if ($role !== 'admin' && $role !== 'editor') {
        Response::forbidden('Editor or admin access required');
    }
}

/**
 * Get current authenticated user
 */
function getCurrentUser() {
    return $GLOBALS['user'] ?? null;
}

/**
 * Check if current user is admin
 */
function isAdmin() {
    $user = getCurrentUser();
    return $user && $user['role'] === 'admin';
}

/**
 * Check if current user is editor or admin
 */
function isEditor() {
    $user = getCurrentUser();
    return $user && ($user['role'] === 'admin' || $user['role'] === 'editor');
}
