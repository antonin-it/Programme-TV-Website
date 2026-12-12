<?php
declare(strict_types=1);

if (!defined('PTV_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

// Ne jamais afficher d'erreurs PHP brutes dans les réponses JSON
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

/** @var array<string, mixed> $PTV_CONFIG */
$PTV_CONFIG = require __DIR__ . '/config.php';

/**
 * Retourne la configuration globale.
 *
 * @return array<string, mixed>
 */
function ptv_config(): array
{
    global $PTV_CONFIG;
    return $PTV_CONFIG;
}

/**
 * S'assure que le dossier de cache existe avec des permissions restrictives.
 */
function ptv_ensure_cache_dir(): string
{
    $dir = (string) ptv_config()['cache_dir'];
    if (!is_dir($dir)) {
        if (!@mkdir($dir, 0750, true) && !is_dir($dir)) {
            ptv_send_json(['error' => 'Impossible de créer le dossier de cache interne.'], 500);
        }
    }
    return $dir;
}

/**
 * Démarre une session PHP sécurisée.
 */
function ptv_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $isHttps = (
        (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443)
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
    );

    session_name('PTVSESSID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    session_start();
}

/**
 * Applique les en-têtes communs (sécurité + CORS optionnel).
 */
function ptv_apply_common_headers(array $allowedMethods = ['GET']): void
{
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');

    $corsOrigin = (string) (ptv_config()['cors_origin'] ?? '');
    if ($corsOrigin !== '') {
        header('Access-Control-Allow-Origin: ' . $corsOrigin);
        header('Access-Control-Allow-Credentials: true');
        header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token');
        header('Access-Control-Allow-Methods: ' . implode(', ', $allowedMethods) . ', OPTIONS');
        header('Vary: Origin');
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

/**
 * Envoie une réponse JSON propre et termine le script.
 *
 * @param array<string, mixed> $payload
 */
function ptv_send_json(array $payload, int $status = 200, array $extraHeaders = []): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    foreach ($extraHeaders as $name => $value) {
        header($name . ': ' . $value);
    }

    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        http_response_code(500);
        echo '{"error":"Erreur d\'encodage JSON."}';
        exit;
    }

    echo $json;
    exit;
}

/**
 * Lit et décode le corps JSON d'une requête (taille limitée à 64 Ko).
 *
 * @return array<string, mixed>
 */
function ptv_read_json_body(int $maxBytes = 65536): array
{
    $raw = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
    if ($raw === false || $raw === '') {
        return [];
    }
    if (strlen($raw) > $maxBytes) {
        ptv_send_json(['error' => 'Corps de requête trop volumineux.'], 413);
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        ptv_send_json(['error' => 'JSON invalide dans le corps de la requête.'], 400);
    }

    return $decoded;
}

/**
 * Retourne (ou génère) le jeton CSRF de la session courante.
 */
function ptv_get_csrf_token(): string
{
    ptv_start_session();
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Valide le jeton CSRF envoyé via le header X-CSRF-Token (ou champ _csrf).
 */
function ptv_require_csrf(?array $body = null): void
{
    ptv_start_session();
    $expected = $_SESSION['csrf_token'] ?? '';
    $provided = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($body['_csrf'] ?? '');

    if (!is_string($expected) || $expected === '' || !is_string($provided) || !hash_equals($expected, $provided)) {
        ptv_send_json(['error' => 'Jeton CSRF invalide ou manquant.'], 403);
    }
}

/**
 * Vérifie que la session administrateur est active.
 */
function ptv_is_admin_authenticated(): bool
{
    ptv_start_session();
    return !empty($_SESSION['ptv_admin_auth']) && $_SESSION['ptv_admin_auth'] === true;
}

/**
 * Exige une session administrateur active (et un hash configuré).
 */
function ptv_require_admin_auth(): void
{
    $hash = (string) (ptv_config()['admin_password_hash'] ?? '');
    if ($hash === '') {
        ptv_send_json([
            'error' => 'Administration non configurée : définissez admin_password_hash dans config.php.',
        ], 503);
    }

    if (!ptv_is_admin_authenticated()) {
        ptv_send_json(['error' => 'Authentification administrateur requise.'], 401);
    }
}

/**
 * Retourne l'état actuel du déclenchement d'analyse/récupération.
 *
 * @return array<string, mixed>
 */
function ptv_get_refresh_status(): array
{
    $cfg = ptv_config()['refresh'] ?? [];
    $mode = (string) ($cfg['mode'] ?? 'flag');
    $flagFile = (string) ($cfg['flag_file'] ?? (__DIR__ . '/.cache/refresh.trigger'));
    $lockFile = ptv_ensure_cache_dir() . '/refresh.last';

    $lastTriggered = is_file($lockFile) ? (int) filemtime($lockFile) : null;
    $pending = ($mode === 'flag' && is_file($flagFile));

    return [
        'mode'           => $mode,
        'pending'        => $pending,
        'last_triggered' => $lastTriggered ? date('c', $lastTriggered) : null,
    ];
}

/**
 * Déclenche une analyse/récupération du conteneur xmltvfr (avec anti-spam cooldown).
 *
 * @return array<string, mixed>
 */
function ptv_trigger_refresh(string $reason = 'channels_updated'): array
{
    $cfg = ptv_config()['refresh'] ?? [];
    $mode = (string) ($cfg['mode'] ?? 'flag');
    $cooldown = max(5, (int) ($cfg['cooldown_seconds'] ?? 60));
    $cacheDir = ptv_ensure_cache_dir();
    $lastFile = $cacheDir . '/refresh.last';

    $now = time();
    if (is_file($lastFile)) {
        $elapsed = $now - (int) filemtime($lastFile);
        if ($elapsed < $cooldown) {
            return [
                'triggered'     => false,
                'status'        => 'cooldown',
                'retry_after_s' => $cooldown - $elapsed,
                'message'       => 'Une analyse a déjà été demandée récemment.',
            ];
        }
    }

    if ($mode === 'flag') {
        $flagFile = (string) ($cfg['flag_file'] ?? ($cacheDir . '/refresh.trigger'));
        $flagDir = dirname($flagFile);
        if (!is_dir($flagDir)) {
            @mkdir($flagDir, 0750, true);
        }

        $payload = json_encode([
            'requested_at' => date('c', $now),
            'reason'       => $reason,
        ], JSON_UNESCAPED_SLASHES);

        if (@file_put_contents($flagFile, $payload . PHP_EOL, LOCK_EX) === false) {
            return [
                'triggered' => false,
                'status'    => 'error',
                'message'   => 'Impossible d\'écrire le fichier drapeau de rafraîchissement.',
            ];
        }

        @touch($lastFile, $now);

        return [
            'triggered' => true,
            'status'    => 'queued',
            'mode'      => 'flag',
            'message'   => 'Analyse xmltvfr mise en file d\'attente.',
        ];
    }

    if ($mode === 'command') {
        $cmd = trim((string) ($cfg['command'] ?? ''));
        if ($cmd === '') {
            return [
                'triggered' => false,
                'status'    => 'not_configured',
                'message'   => 'Aucune commande de rafraîchissement configurée dans config.php.',
            ];
        }

        if (!function_exists('exec')) {
            return [
                'triggered' => false,
                'status'    => 'disabled',
                'message'   => 'La fonction PHP exec() est désactivée sur ce serveur.',
            ];
        }

        // Lancement détaché en arrière-plan (ne bloque pas la requête HTTP)
        $logFile = $cacheDir . '/refresh.log';
        $bgCmd = sprintf('%s >> %s 2>&1 &', $cmd, escapeshellarg($logFile));
        @exec($bgCmd);
        @touch($lastFile, $now);

        return [
            'triggered' => true,
            'status'    => 'started',
            'mode'      => 'command',
            'message'   => 'Analyse xmltvfr lancée en arrière-plan.',
        ];
    }

    return [
        'triggered' => false,
        'status'    => 'invalid_mode',
        'message'   => 'Mode de rafraîchissement inconnu dans config.php.',
    ];
}
