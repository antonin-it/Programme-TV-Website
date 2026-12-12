<?php
declare(strict_types=1);

define('PTV_APP', true);
require_once __DIR__ . '/bootstrap.php';

ptv_apply_common_headers(['GET', 'POST']);
ptv_start_session();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$hash = (string) (ptv_config()['admin_password_hash'] ?? '');

if ($method === 'GET') {
    ptv_send_json([
        'authenticated' => ptv_is_admin_authenticated(),
        'configured'    => $hash !== '',
        'csrf_token'    => ptv_get_csrf_token(),
    ], 200, ['Cache-Control' => 'no-store']);
}

if ($method === 'POST') {
    $body = ptv_read_json_body();
    $action = isset($body['action']) && is_string($body['action']) ? trim($body['action']) : 'login';

    if ($action === 'logout') {
        ptv_require_csrf($body);
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params['path'],
                $params['domain'],
                (bool) $params['secure'],
                (bool) $params['httponly']
            );
        }
        session_destroy();

        ptv_send_json([
            'authenticated' => false,
            'message'       => 'Déconnexion réussie.',
        ], 200, ['Cache-Control' => 'no-store']);
    }

    if ($action === 'login') {
        if ($hash === '') {
            ptv_send_json([
                'error' => 'Administration non configurée : définissez admin_password_hash dans config.php.',
            ], 503);
        }

        $password = isset($body['password']) && is_string($body['password']) ? $body['password'] : '';
        if ($password === '' || !password_verify($password, $hash)) {
            usleep(250000); // Ralentit les tentatives par force brute
            ptv_send_json(['error' => 'Mot de passe incorrect.'], 401);
        }

        // Régénération obligatoire de l'ID de session après authentification réussie
        session_regenerate_id(true);
        $_SESSION['ptv_admin_auth'] = true;
        $_SESSION['ptv_auth_at'] = time();
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

        ptv_send_json([
            'authenticated' => true,
            'csrf_token'    => $_SESSION['csrf_token'],
            'message'       => 'Authentification réussie.',
        ], 200, ['Cache-Control' => 'no-store']);
    }

    ptv_send_json(['error' => 'Action non reconnue. Utilisez "login" ou "logout".'], 400);
}

ptv_send_json(['error' => 'Méthode non autorisée.'], 405, ['Allow' => 'GET, POST']);
