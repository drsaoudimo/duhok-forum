<?php

/**
 *
 * Duhok Forum 3.0 - Configuration
 * @copyright 2026 Mohammed Saud - All Rights Reserved.
 * @license GNU General Public License v3
 *
 * Database settings are read from environment variables when available
 * (Render / Docker), otherwise the local defaults below are used.
 *
 * Supported environment variables:
 *   DATABASE_URL   postgres://user:pass@host:port/dbname?sslmode=require
 *                  (provided automatically by Render Postgres)
 *   DB_DRIVER      mysql | pgsql          (default: mysql, or pgsql when
 *                                          DATABASE_URL is a postgres URL)
 *   DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS, DB_PREFIX, DB_SSLMODE
 *
 * AI (OpenRouter) variables are read by includes/class.df.ai.php:
 *   OPENROUTER_API_KEY, OPENROUTER_MODEL, AI_ENABLED, AI_FORUM_ID,
 *   AI_TOPIC_COOLDOWN_HOURS, AI_REPLY_COOLDOWN_HOURS, AI_CRON_SECRET
 */

// denying calling this file without landing files.
defined('_df_script') or exit();

$df_config = [];

// Database Configuration
$df_config['database'] = [
    'driver' => 'mysql',                        // mysql | pgsql
    'host' => 'localhost',                      // database host name or host IP address
    'name' => 'df_db',                          // database name
    'user' => 'root',                           // database user name
    'pass' => '0000',                           // database user's password
    'prefix' => 'df_',                          // prefix of database's tables
    'port' => 3306,                             // database port
    'sslmode' => ''                             // PostgreSQL only: require | prefer | disable
];

// --- Environment overrides (Render / Docker) ---------------------------
$__db_url = getenv('DATABASE_URL');
if( $__db_url === false || $__db_url === '' ){
    $__db_url = getenv('DB_URL');
}
if( $__db_url !== false && $__db_url !== '' ){
    // postgres://user:pass@host:port/dbname?sslmode=require
    $__parts = parse_url($__db_url);
    if( $__parts !== false && isset($__parts['host']) ){
        $df_config['database']['driver'] = 'pgsql';
        $df_config['database']['host'] = $__parts['host'];
        $df_config['database']['port'] = isset($__parts['port']) ? intval($__parts['port']) : 5432;
        $df_config['database']['name'] = isset($__parts['path']) ? ltrim($__parts['path'], '/') : '';
        $df_config['database']['user'] = isset($__parts['user']) ? urldecode($__parts['user']) : '';
        $df_config['database']['pass'] = isset($__parts['pass']) ? urldecode($__parts['pass']) : '';
        if( isset($__parts['query']) ){
            parse_str($__parts['query'], $__q);
            if( isset($__q['sslmode']) ){
                $df_config['database']['sslmode'] = $__q['sslmode'];
            }
        }
    }
}
foreach([
    'DB_DRIVER' => 'driver',
    'DB_HOST' => 'host',
    'DB_NAME' => 'name',
    'DB_USER' => 'user',
    'DB_PASS' => 'pass',
    'DB_PREFIX' => 'prefix',
    'DB_SSLMODE' => 'sslmode',
] as $__env => $__key){
    $__val = getenv($__env);
    if( $__val !== false && $__val !== '' ){
        $df_config['database'][$__key] = $__val;
    }
}
$__db_port = getenv('DB_PORT');
if( $__db_port !== false && $__db_port !== '' ){
    $df_config['database']['port'] = intval($__db_port);
}
if( $df_config['database']['driver'] === 'pgsql' && empty($df_config['database']['sslmode']) ){
    // Render Postgres requires SSL.
    $df_config['database']['sslmode'] = 'require';
}
unset($__db_url, $__parts, $__q, $__env, $__key, $__val, $__db_port);

// Optional local override written by the installer (includes/config.local.php).
// When present it wins over defaults and environment variables.
if( is_file(__DIR__ . '/config.local.php') ){
    $df_config_local = [];
    require __DIR__ . '/config.local.php';
    if( is_array($df_config_local) ){
        foreach($df_config_local as $__k => $__v){
            if( $__k === 'database' && is_array($__v) ){
                $df_config['database'] = array_merge($df_config['database'], $__v);
            }
            else{
                $df_config[$__k] = $__v;
            }
        }
    }
    unset($df_config_local, $__k, $__v);
}

// Global Configuration
$df_config['global'] = [
    'local' => (getenv('APP_ENV') !== 'production'), // TRUE = localhost, FALSE = online
    'timezone' => getenv('APP_TIMEZONE') ?: 'Africa/Algiers',
    'xcode' => getenv('APP_XCODE') ?: 'saud2026'
];

// Cookie Configuration
$df_config['cookie'] = [
    'prefix' => "df_",
    'expire' => 365,
    'path' => "/",
    'domain' => '',
    'secure' => (getenv('APP_ENV') === 'production'),
    'httponly' => false
];

// Email Configuration
$df_config['mail'] = [
    'folder' => "folders/PHPMailer/",
    'subject' => "Duhok Forum",
    'host' => getenv('MAIL_HOST') ?: "",
    'port' => intval(getenv('MAIL_PORT') ?: 587),
    'smtpauth' => true,
    'smtpautotls' => true,
    'username' => getenv('MAIL_USERNAME') ?: "",
    'password' => getenv('MAIL_PASSWORD') ?: ""
];

// Photos Configuration
$df_config['photos'] = [
    'folder' => 'photo',
    'user_profile' => [
        'allow_size' => ( 10 * 1048576 ),
        'sizes' => [ 200, 48 ],
        'extension' => [ 'png', 'jpg', 'gif' ]
    ],
    'medals' => [
        'allow_size' => ( 5 * 1048576 ),
        'sizes' => [
            'width' => 100,
            'height' => 100
        ],
        'extension' => [ 'gif' ]
    ]
];

?>
