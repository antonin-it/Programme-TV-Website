<?php
declare(strict_types=1);

if (!defined('PTV_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

/**
 * Configuration des passerelles Programme TV (/var/www/ptv)
 *
 * IMPORTANT :
 * 1. Vérifiez les chemins exacts ci-dessous sur votre serveur
 *    (notamment /var/docker/xmltv/config/channels.json vs /var/docker/xmltvfr/config/channels.json).
 * 2. Générez votre hash de mot de passe admin sur le serveur avec :
 *    php -r 'echo password_hash("VOTRE_MOT_DE_PASSE_FORT", PASSWORD_DEFAULT) . PHP_EOL;'
 *    puis collez-le dans ADMIN_PASSWORD_HASH.
 */
return [
    // Chemin du fichier XML généré par xmltvfr (fallback automatique sur xmltv.xml.gz si absent)
    'xmltv_xml_path' => '/var/docker/xmltvfr/export/xmltv.xml',
    'xmltv_gz_path'  => '/var/docker/xmltvfr/export/xmltv.xml.gz',

    // Chemin du fichier channels.json de xmltvfr (doit être accessible en lecture/écriture par www-data)
    'channels_json_path' => '/var/docker/xmltv/config/channels.json',

    // Dossier de cache local (créé automatiquement, protégé par .htaccess car commence par un point)
    'cache_dir' => __DIR__ . '/.cache',

    // Hash bcrypt/argon2 du mot de passe administrateur pour modifier channels.json et lancer un refresh.
    // Tant que cette valeur est vide, les endpoints d'écriture (POST/DELETE) restent verrouillés (503).
    'admin_password_hash' => '',

    // Origine autorisée pour les requêtes CORS (laisser vide si le front HTML/JS est sur le même domaine)
    'cors_origin' => '',

    // Providers autorisés dans le tableau "priority" de channels.json
    'allowed_providers' => [
        'Telerama',
        'Orange',
        'MyCanal',
        'Bouygues',
        'FranceTV',
        'M6',
        'TF1',
        'Arte',
        'ProgrammeTV',
        'TVHebdo',
        'Tele7Jours',
        'SFR',
        'Free',
    ],

    // Priorité par défaut utilisée si le client JS n'en fournit pas lors de l'ajout d'une chaîne
    'default_priority' => ['Telerama', 'Orange', 'MyCanal', 'Bouygues'],

    // Déclenchement de l'analyse / récupération xmltvfr après modification de channels.json
    'refresh' => [
        // Mode recommandé : 'flag' (écrit un fichier drapeau surveillé par cron ou systemd.path côté hôte)
        // Alternative     : 'command' (exécute une commande shell non-bloquante, ex: sudo -n /usr/local/bin/run-xmltvfr.sh)
        'mode' => 'flag',

        // Chemin du fichier drapeau utilisé en mode 'flag'
        'flag_file' => __DIR__ . '/.cache/refresh.trigger',

        // Commande exécutée en mode 'command' (uniquement si mode === 'command')
        // Exemple : 'sudo -n /usr/local/bin/run-xmltvfr.sh'
        'command' => '',

        // Délai minimum (en secondes) entre deux déclenchements pour éviter le spam
        'cooldown_seconds' => 60,
    ],
];
