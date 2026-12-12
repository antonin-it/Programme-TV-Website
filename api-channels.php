<?php
declare(strict_types=1);

define('PTV_APP', true);
require_once __DIR__ . '/bootstrap.php';

ptv_apply_common_headers(['GET', 'POST', 'DELETE']);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$channelsPath = (string) (ptv_config()['channels_json_path'] ?? '');

/**
 * Lit et décode channels.json.
 *
 * @return array<string, array{name: string, priority: array<int, string>}>
 */
function ptv_read_channels_file(string $path): array
{
    if ($path === '' || !is_file($path) || !is_readable($path)) {
        ptv_send_json(['error' => 'Fichier channels.json introuvable ou illisible par www-data.'], 503);
    }

    $raw = @file_get_contents($path);
    if ($raw === false) {
        ptv_send_json(['error' => 'Impossible de lire channels.json.'], 500);
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        ptv_send_json(['error' => 'Contenu JSON invalide dans channels.json.'], 500);
    }

    return $decoded;
}

/**
 * Écrit channels.json de manière sûre (sauvegarde + verrouillage exclusif).
 *
 * @param array<string, mixed> $channels
 */
function ptv_write_channels_file(string $path, array $channels): void
{
    if (!is_writable($path)) {
        ptv_send_json(['error' => 'channels.json n\'est pas accessible en écriture par www-data.'], 500);
    }

    $encoded = json_encode($channels, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($encoded === false) {
        ptv_send_json(['error' => 'Erreur d\'encodage JSON pour channels.json.'], 500);
    }
    $encoded .= "\n";

    // Sauvegarde de la version précédente dans le cache interne
    $cacheDir = ptv_ensure_cache_dir();
    $currentContent = @file_get_contents($path);
    if ($currentContent !== false) {
        @file_put_contents($cacheDir . '/channels.json.bak', $currentContent, LOCK_EX);
    }

    // Si le dossier parent est accessible en écriture, on fait un rename atomique
    $parentDir = dirname($path);
    if (is_writable($parentDir)) {
        $tmpPath = $parentDir . '/.channels.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmpPath, $encoded, LOCK_EX) !== false) {
            // Préserver les permissions du fichier original si possible
            $perms = @fileperms($path);
            if ($perms !== false) {
                @chmod($tmpPath, $perms & 0777);
            }
            if (@rename($tmpPath, $path)) {
                return;
            }
        }
        @unlink($tmpPath);
    }

    // Fallback sécurisé si www-data n'a le droit d'écrire que dans le fichier (pas dans le dossier parent)
    $fp = @fopen($path, 'c+');
    if ($fp === false) {
        ptv_send_json(['error' => 'Impossible d\'ouvrir channels.json en écriture.'], 500);
    }

    try {
        if (!flock($fp, LOCK_EX)) {
            ptv_send_json(['error' => 'Impossible de verrouiller channels.json.'], 503);
        }
        ftruncate($fp, 0);
        rewind($fp);
        $written = fwrite($fp, $encoded);
        fflush($fp);
        flock($fp, LOCK_UN);

        if ($written === false || $written !== strlen($encoded)) {
            ptv_send_json(['error' => 'Écriture incomplète dans channels.json.'], 500);
        }
    } finally {
        fclose($fp);
    }
}

/**
 * Valide l'identifiant d'une chaîne XMLTV (ex: "TF1.fr", "CanalPlus.fr").
 */
function ptv_validate_channel_id(string $id): string
{
    $id = trim($id);
    if (!preg_match('/^[A-Za-z0-9._-]{2,64}$/', $id)) {
        ptv_send_json([
            'error' => 'Identifiant de chaîne invalide. Caractères autorisés : lettres, chiffres, ".", "_", "-" (2 à 64 caractères, ex: "W9.fr").',
        ], 400);
    }
    return $id;
}

// ==============================================================================
// GET : Liste des chaînes configurées + statut du rafraîchissement
// ==============================================================================
if ($method === 'GET') {
    $channels = ptv_read_channels_file($channelsPath);

    $list = [];
    foreach ($channels as $id => $info) {
        $list[] = [
            'id'       => (string) $id,
            'name'     => is_array($info) && isset($info['name']) ? (string) $info['name'] : (string) $id,
            'priority' => is_array($info) && isset($info['priority']) && is_array($info['priority'])
                ? array_values($info['priority'])
                : [],
        ];
    }

    ptv_send_json([
        'channels'          => $list,
        'count'             => count($list),
        'allowed_providers' => ptv_config()['allowed_providers'] ?? [],
        'default_priority'  => ptv_config()['default_priority'] ?? [],
        'refresh_status'    => ptv_get_refresh_status(),
    ], 200, ['Cache-Control' => 'no-store']);
}

// ==============================================================================
// POST : Ajouter / modifier une chaîne OU déclencher un rafraîchissement
// ==============================================================================
if ($method === 'POST') {
    $body = ptv_read_json_body();
    ptv_require_admin_auth();
    ptv_require_csrf($body);

    $action = isset($body['action']) && is_string($body['action']) ? trim($body['action']) : 'upsert';

    if ($action === 'refresh') {
        $refresh = ptv_trigger_refresh('manual_refresh');
        $status = ($refresh['status'] ?? '') === 'cooldown' ? 429 : 202;
        ptv_send_json([
            'ok'      => (bool) ($refresh['triggered'] ?? false),
            'refresh' => $refresh,
        ], $status, ['Cache-Control' => 'no-store']);
    }

    $id = ptv_validate_channel_id((string) ($body['id'] ?? ''));

    $name = isset($body['name']) && is_string($body['name']) ? trim($body['name']) : '';
    // Supprimer les caractères de contrôle éventuels
    $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';
    $nameLen = function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name);
    if ($name === '' || $nameLen > 80) {
        ptv_send_json(['error' => 'Le nom de la chaîne est requis (1 à 80 caractères).'], 400);
    }

    $allowedProviders = ptv_config()['allowed_providers'] ?? [];
    $defaultPriority  = ptv_config()['default_priority'] ?? ['Telerama', 'Orange', 'MyCanal', 'Bouygues'];

    if (isset($body['priority'])) {
        if (!is_array($body['priority']) || count($body['priority']) === 0) {
            ptv_send_json(['error' => 'Le champ "priority" doit être un tableau non vide de providers.'], 400);
        }
        $priority = [];
        foreach ($body['priority'] as $provider) {
            if (!is_string($provider) || !in_array($provider, $allowedProviders, true)) {
                ptv_send_json([
                    'error'             => 'Provider non autorisé dans "priority".',
                    'allowed_providers' => $allowedProviders,
                ], 400);
            }
            if (!in_array($provider, $priority, true)) {
                $priority[] = $provider;
            }
        }
    } else {
        $priority = $defaultPriority;
    }

    $channels = ptv_read_channels_file($channelsPath);
    $existed = array_key_exists($id, $channels);

    $channels[$id] = [
        'name'     => $name,
        'priority' => $priority,
    ];

    ptv_write_channels_file($channelsPath, $channels);

    $shouldRefresh = !array_key_exists('trigger_refresh', $body) || (bool) $body['trigger_refresh'];
    $refreshResult = $shouldRefresh
        ? ptv_trigger_refresh($existed ? 'channel_updated:' . $id : 'channel_added:' . $id)
        : ['triggered' => false, 'status' => 'skipped'];

    ptv_send_json([
        'ok'      => true,
        'action'  => $existed ? 'updated' : 'created',
        'channel' => [
            'id'       => $id,
            'name'     => $name,
            'priority' => $priority,
        ],
        'total_channels' => count($channels),
        'refresh'        => $refreshResult,
    ], $existed ? 200 : 201, ['Cache-Control' => 'no-store']);
}

// ==============================================================================
// DELETE : Supprimer une chaîne
// ==============================================================================
if ($method === 'DELETE') {
    $body = ptv_read_json_body();
    ptv_require_admin_auth();
    ptv_require_csrf($body);

    $rawId = $body['id'] ?? ($_GET['id'] ?? '');
    $id = ptv_validate_channel_id(is_string($rawId) ? $rawId : '');

    $channels = ptv_read_channels_file($channelsPath);
    if (!array_key_exists($id, $channels)) {
        ptv_send_json(['error' => 'Chaîne introuvable dans channels.json.'], 404);
    }

    if (count($channels) <= 1) {
        ptv_send_json(['error' => 'Impossible de supprimer la dernière chaîne configurée.'], 400);
    }

    unset($channels[$id]);
    ptv_write_channels_file($channelsPath, $channels);

    $shouldRefresh = !array_key_exists('trigger_refresh', $body) || (bool) $body['trigger_refresh'];
    $refreshResult = $shouldRefresh
        ? ptv_trigger_refresh('channel_deleted:' . $id)
        : ['triggered' => false, 'status' => 'skipped'];

    ptv_send_json([
        'ok'             => true,
        'action'         => 'deleted',
        'deleted_id'     => $id,
        'total_channels' => count($channels),
        'refresh'        => $refreshResult,
    ], 200, ['Cache-Control' => 'no-store']);
}

ptv_send_json(['error' => 'Méthode non autorisée.'], 405, ['Allow' => 'GET, POST, DELETE']);
