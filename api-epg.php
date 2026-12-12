<?php
declare(strict_types=1);

define('PTV_APP', true);
require_once __DIR__ . '/bootstrap.php';

ptv_apply_common_headers(['GET']);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    ptv_send_json(['error' => 'Méthode non autorisée. Utilisez GET.'], 405, ['Allow' => 'GET']);
}

/**
 * Convertit une date XMLTV ("YYYYMMDDHHMMSS +0100") en [iso, timestamp].
 *
 * @return array{iso: ?string, ts: ?int}
 */
function ptv_parse_xmltv_date(string $raw): array
{
    $raw = trim($raw);
    if ($raw === '') {
        return ['iso' => null, 'ts' => null];
    }

    if (preg_match('/^(\d{4})(\d{2})(\d{2})(\d{2})(\d{2})(\d{2})(?:\s*([+-]\d{4}))?$/', $raw, $m)) {
        $tz = isset($m[7]) && $m[7] !== ''
            ? substr($m[7], 0, 3) . ':' . substr($m[7], 3, 2)
            : '+00:00';
        $iso = sprintf('%s-%s-%sT%s:%s:%s%s', $m[1], $m[2], $m[3], $m[4], $m[5], $m[6], $tz);
        $ts = strtotime($iso);
        return ['iso' => $iso, 'ts' => $ts !== false ? $ts : null];
    }

    $ts = strtotime($raw);
    return [
        'iso' => $ts !== false ? date('c', $ts) : null,
        'ts'  => $ts !== false ? $ts : null,
    ];
}

/**
 * Convertit un numéro d'épisode XMLTV (notamment xmltv_ns : "10.23." -> S11E24).
 *
 * @return array<string, mixed>|null
 */
function ptv_parse_episode_num(SimpleXMLElement $prog): ?array
{
    if (!isset($prog->{'episode-num'})) {
        return null;
    }

    $raw = trim((string) $prog->{'episode-num'});
    if ($raw === '') {
        return null;
    }

    $system = trim((string) ($prog->{'episode-num'}['system'] ?? ''));
    $result = [
        'system' => $system !== '' ? $system : null,
        'raw'    => $raw,
        'label'  => $raw,
    ];

    if ($system === 'xmltv_ns') {
        $parts = explode('.', $raw);
        $seasonStr = isset($parts[0]) ? explode('/', trim($parts[0]))[0] : '';
        $epStr = isset($parts[1]) ? explode('/', trim($parts[1]))[0] : '';

        $season = ctype_digit($seasonStr) ? ((int) $seasonStr + 1) : null;
        $episode = ctype_digit($epStr) ? ((int) $epStr + 1) : null;

        $result['season'] = $season;
        $result['episode'] = $episode;

        if ($season !== null && $episode !== null) {
            $result['label'] = sprintf('S%02dE%02d', $season, $episode);
        } elseif ($episode !== null) {
            $result['label'] = sprintf('E%02d', $episode);
        } elseif ($season !== null) {
            $result['label'] = sprintf('S%02d', $season);
        }
    }

    return $result;
}

/**
 * Résout le fichier source XMLTV disponible (.xml en priorité, sinon .xml.gz).
 *
 * @return array{path: string, gzip: bool, mtime: int, size: int}
 */
function ptv_resolve_xml_source(): array
{
    $cfg = ptv_config();
    $xmlPath = (string) ($cfg['xmltv_xml_path'] ?? '');
    $gzPath  = (string) ($cfg['xmltv_gz_path'] ?? '');

    if ($xmlPath !== '' && is_file($xmlPath) && is_readable($xmlPath)) {
        return [
            'path'  => $xmlPath,
            'gzip'  => false,
            'mtime' => (int) filemtime($xmlPath),
            'size'  => (int) filesize($xmlPath),
        ];
    }

    if ($gzPath !== '' && is_file($gzPath) && is_readable($gzPath)) {
        return [
            'path'  => $gzPath,
            'gzip'  => true,
            'mtime' => (int) filemtime($gzPath),
            'size'  => (int) filesize($gzPath),
        ];
    }

    ptv_send_json([
        'error' => 'Fichier XMLTV introuvable ou illisible par www-data.',
    ], 503);
}

/**
 * Charge le dataset EPG depuis le cache JSON ou le reconstruit depuis le XML.
 *
 * @return array<string, mixed>
 */
function ptv_load_epg_data(array $source): array
{
    $cacheDir = ptv_ensure_cache_dir();
    $fingerprint = sha1($source['path'] . '|' . $source['mtime'] . '|' . $source['size']);
    $cacheFile = $cacheDir . '/epg-cache.json';
    $metaFile  = $cacheDir . '/epg-cache.sig';

    if (is_file($cacheFile) && is_file($metaFile)) {
        $cachedSig = trim((string) @file_get_contents($metaFile));
        if ($cachedSig === $fingerprint) {
            $rawCache = @file_get_contents($cacheFile);
            if ($rawCache !== false) {
                $decoded = json_decode($rawCache, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }
    }

    // Lecture du fichier XML (ou décompression gzip)
    $rawContent = @file_get_contents($source['path']);
    if ($rawContent === false) {
        ptv_send_json(['error' => 'Impossible de lire le fichier XMLTV.'], 500);
    }

    if ($source['gzip']) {
        if (!function_exists('gzdecode')) {
            ptv_send_json(['error' => 'Extension PHP zlib manquante pour lire xmltv.xml.gz.'], 500);
        }
        $rawContent = @gzdecode($rawContent);
        if ($rawContent === false) {
            ptv_send_json(['error' => 'Échec de la décompression de xmltv.xml.gz.'], 500);
        }
    }

    // Parsing XML sécurisé (LIBXML_NONET bloque toute entité externe / XXE)
    $prevUseErrors = libxml_use_internal_errors(true);
    $xml = simplexml_load_string($rawContent, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_COMPACT);
    libxml_clear_errors();
    libxml_use_internal_errors($prevUseErrors);

    if ($xml === false) {
        ptv_send_json(['error' => 'Le fichier XMLTV est invalide ou en cours d\'écriture.'], 503);
    }

    $channels = [];
    foreach ($xml->channel as $ch) {
        $id = trim((string) ($ch['id'] ?? ''));
        if ($id === '') {
            continue;
        }
        $displayName = trim((string) ($ch->{'display-name'} ?? $id));
        $icon = isset($ch->icon['src']) ? trim((string) $ch->icon['src']) : null;

        $channels[] = [
            'id'   => $id,
            'name' => $displayName,
            'icon' => $icon !== '' ? $icon : null,
        ];
    }

    $programmes = [];
    foreach ($xml->programme as $prog) {
        $channelId = trim((string) ($prog['channel'] ?? ''));
        $start = ptv_parse_xmltv_date((string) ($prog['start'] ?? ''));
        $stop  = ptv_parse_xmltv_date((string) ($prog['stop'] ?? ''));

        $durationMin = ($start['ts'] !== null && $stop['ts'] !== null && $stop['ts'] >= $start['ts'])
            ? (int) round(($stop['ts'] - $start['ts']) / 60)
            : null;

        $categories = [];
        foreach ($prog->category as $cat) {
            $val = trim((string) $cat);
            if ($val !== '') {
                $categories[] = $val;
            }
        }

        $keywords = [];
        foreach ($prog->keyword as $kw) {
            $val = trim((string) $kw);
            if ($val !== '') {
                $keywords[] = $val;
            }
        }

        $rating = null;
        if (isset($prog->rating)) {
            $rVal = trim((string) ($prog->rating->value ?? ''));
            $rSys = trim((string) ($prog->rating['system'] ?? ''));
            if ($rVal !== '') {
                $rating = [
                    'system' => $rSys !== '' ? $rSys : null,
                    'value'  => $rVal,
                ];
            }
        }

        $title = trim((string) ($prog->title ?? ''));
        $subTitle = isset($prog->{'sub-title'}) ? trim((string) $prog->{'sub-title'}) : null;
        $desc = isset($prog->desc) ? trim((string) $prog->desc) : null;
        $icon = isset($prog->icon['src']) ? trim((string) $prog->icon['src']) : null;

        $programmes[] = [
            'channel'         => $channelId,
            'start'           => $start['iso'],
            'stop'            => $stop['iso'],
            'start_ts'        => $start['ts'],
            'stop_ts'         => $stop['ts'],
            'duration_min'    => $durationMin,
            'title'           => $title,
            'sub_title'       => ($subTitle !== null && $subTitle !== '') ? $subTitle : null,
            'desc'            => ($desc !== null && $desc !== '') ? $desc : null,
            'categories'      => $categories,
            'icon'            => ($icon !== null && $icon !== '') ? $icon : null,
            'episode'         => ptv_parse_episode_num($prog),
            'rating'          => $rating,
            'keywords'        => $keywords,
            'audio_described' => isset($prog->{'audio-described'}),
        ];
    }

    $dataset = [
        'meta' => [
            'generator'     => (string) ($xml['generator-info-name'] ?? 'XML TV Fr'),
            'updated_at'    => date('c', $source['mtime']),
            'updated_ts'    => $source['mtime'],
            'channel_count' => count($channels),
            'programme_count' => count($programmes),
            'fingerprint'   => $fingerprint,
        ],
        'channels'   => $channels,
        'programmes' => $programmes,
    ];

    // Écriture atomique dans le cache
    $encoded = json_encode($dataset, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($encoded !== false) {
        $tmpFile = $cacheDir . '/epg-cache.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmpFile, $encoded, LOCK_EX) !== false) {
            @rename($tmpFile, $cacheFile);
            @file_put_contents($metaFile, $fingerprint, LOCK_EX);
        } else {
            @unlink($tmpFile);
        }
    }

    return $dataset;
}

/**
 * Parse un paramètre temporel (timestamp Unix ou date ISO 8601).
 */
function ptv_parse_query_time(?string $val): ?int
{
    if ($val === null || trim($val) === '') {
        return null;
    }
    $val = trim($val);
    if (ctype_digit($val)) {
        return (int) $val;
    }
    $ts = strtotime($val);
    return $ts !== false ? $ts : null;
}

// ==============================================================================
// Traitement de la requête GET
// ==============================================================================

$source = ptv_resolve_xml_source();
$dataset = ptv_load_epg_data($source);

$onlyChannels = isset($_GET['channels_only']) && $_GET['channels_only'] === '1';
$nowOnly      = isset($_GET['now']) && $_GET['now'] === '1';
$channelParam = isset($_GET['channel']) && is_string($_GET['channel']) ? trim($_GET['channel']) : '';
$dateParam    = isset($_GET['date']) && is_string($_GET['date']) ? trim($_GET['date']) : '';
$fromParam    = isset($_GET['from']) && is_string($_GET['from']) ? $_GET['from'] : null;
$toParam      = isset($_GET['to']) && is_string($_GET['to']) ? $_GET['to'] : null;
$searchParam  = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';

// Gestion du cache HTTP (ETag / 304) hors mode ?now=1
$etag = '"' . sha1($dataset['meta']['fingerprint'] . '|' . ($_SERVER['QUERY_STRING'] ?? '')) . '"';
if (!$nowOnly) {
    $ifNoneMatch = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
    if ($ifNoneMatch === $etag) {
        header('ETag: ' . $etag);
        header('Cache-Control: public, max-age=300');
        http_response_code(304);
        exit;
    }
}

$extraHeaders = $nowOnly
    ? ['Cache-Control' => 'no-store']
    : ['ETag' => $etag, 'Cache-Control' => 'public, max-age=300'];

if ($onlyChannels) {
    ptv_send_json([
        'meta'     => $dataset['meta'],
        'channels' => $dataset['channels'],
    ], 200, $extraHeaders);
}

$programmes = $dataset['programmes'];

// Filtre par chaîne(s) : ?channel=TF1.fr ou ?channel=TF1.fr,M6.fr
if ($channelParam !== '') {
    $wantedChannels = array_values(array_filter(array_map('trim', explode(',', $channelParam))));
    $wantedMap = array_flip($wantedChannels);
    $programmes = array_values(array_filter(
        $programmes,
        static fn(array $p): bool => isset($wantedMap[$p['channel']])
    ));
}

// Filtre "en ce moment" : ?now=1
if ($nowOnly) {
    $nowTs = time();
    $programmes = array_values(array_filter(
        $programmes,
        static fn(array $p): bool => $p['start_ts'] !== null
            && $p['stop_ts'] !== null
            && $p['start_ts'] <= $nowTs
            && $p['stop_ts'] > $nowTs
    ));
}

// Filtre par date (YYYY-MM-DD) : inclut les programmes qui chevauchent la journée
if ($dateParam !== '') {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateParam)) {
        ptv_send_json(['error' => 'Format de date invalide. Attendu : YYYY-MM-DD.'], 400);
    }
    $dayStart = strtotime($dateParam . ' 00:00:00');
    $dayEnd   = strtotime($dateParam . ' 23:59:59');
    if ($dayStart !== false && $dayEnd !== false) {
        $programmes = array_values(array_filter(
            $programmes,
            static fn(array $p): bool => $p['start_ts'] !== null
                && $p['stop_ts'] !== null
                && $p['stop_ts'] > $dayStart
                && $p['start_ts'] <= $dayEnd
        ));
    }
}

// Filtre par plage horaire : ?from=...&to=...
$fromTs = ptv_parse_query_time($fromParam);
$toTs   = ptv_parse_query_time($toParam);
if ($fromTs !== null || $toTs !== null) {
    $programmes = array_values(array_filter(
        $programmes,
        static function (array $p) use ($fromTs, $toTs): bool {
            if ($p['start_ts'] === null || $p['stop_ts'] === null) {
                return false;
            }
            if ($fromTs !== null && $p['stop_ts'] <= $fromTs) {
                return false;
            }
            if ($toTs !== null && $p['start_ts'] >= $toTs) {
                return false;
            }
            return true;
        }
    ));
}

// Recherche texte : ?q=meteo
if ($searchParam !== '') {
    $needle = function_exists('mb_strtolower') ? mb_strtolower($searchParam, 'UTF-8') : strtolower($searchParam);
    $programmes = array_values(array_filter(
        $programmes,
        static function (array $p) use ($needle): bool {
            $haystack = ($p['title'] ?? '') . ' ' . ($p['sub_title'] ?? '') . ' ' . ($p['desc'] ?? '');
            $haystackLower = function_exists('mb_strtolower') ? mb_strtolower($haystack, 'UTF-8') : strtolower($haystack);
            return strpos($haystackLower, $needle) !== false;
        }
    ));
}

$meta = $dataset['meta'];
$meta['returned_programmes'] = count($programmes);

ptv_send_json([
    'meta'       => $meta,
    'channels'   => $dataset['channels'],
    'programmes' => $programmes,
], 200, $extraHeaders);
