<?php
/**
 * Duhok Forum - database wake / latency diagnostic
 *
 * Open https://YOUR-SITE/wake.php in the browser to wake a hibernated
 * cloud database AND measure separate TCP+TLS connect time vs single-query
 * network round-trip time (ping_ms).
 */

const _df_script = 'wake';
define('_df_path', dirname(__FILE__) . '/');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

@set_time_limit(45);

$start = microtime(true);
$attempts = 0;
$last = '';

try{
	require_once _df_path . 'includes/config.php';
	if( !is_array($df_config) || !isset($df_config['database']) ){
		throw new Exception('config missing');
	}
	$db = $df_config['database'];
	$driver = isset($db['driver']) ? strtolower($db['driver']) : 'mysql';
	$isPg = in_array($driver, ['pgsql', 'postgresql', 'postgres'], true);

	if( $isPg ){
		$dsn = "pgsql:host={$db['host']};port={$db['port']};dbname={$db['name']};connect_timeout=6";
		if( !empty($db['sslmode']) ){
			$dsn .= ";sslmode={$db['sslmode']}";
		}
	}
	else{
		$dsn = "mysql:host={$db['host']};dbname={$db['name']};port={$db['port']};charset=utf8;";
	}

	foreach( [0, 1, 2] as $wait ){
		if( $wait > 0 ){ sleep($wait); }
		$attempts++;
		try{
			$tConn = microtime(true);
			$pdo = new PDO($dsn, $db['user'], $db['pass'], [
				PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
				PDO::ATTR_EMULATE_PREPARES => true,
				PDO::ATTR_TIMEOUT => 6,
			]);
			$connectMs = (int)round((microtime(true) - $tConn) * 1000);

			$tPing = microtime(true);
			$pdo->query('SELECT 1');
			$pingMs = (int)round((microtime(true) - $tPing) * 1000);
			unset($pdo);

			echo json_encode([
				'status' => 'ok',
				'driver' => $isPg ? 'pgsql' : 'mysql',
				'host' => $db['host'],
				'attempts' => $attempts,
				'connect_ms' => $connectMs,
				'ping_ms' => $pingMs,
				'ms' => (int)round((microtime(true) - $start) * 1000),
				'message' => 'Database is awake.',
			], JSON_UNESCAPED_UNICODE);
			exit;
		}
		catch( Throwable $e ){
			$last = $e->getMessage();
			error_log('[duhok-forum] wake.php attempt ' . $attempts . ': ' . $last);
			if( stripos($last, 'password authentication failed') !== false
				|| stripos($last, 'SQLSTATE[28P01]') !== false
				|| stripos($last, 'SQLSTATE[28000]') !== false
				|| stripos($last, 'Access denied') !== false ){
				break;
			}
		}
	}

	http_response_code(503);
	echo json_encode([
		'status' => 'down',
		'driver' => $isPg ? 'pgsql' : 'mysql',
		'host' => $db['host'],
		'attempts' => $attempts,
		'ms' => (int)round((microtime(true) - $start) * 1000),
		'message' => 'Database did not respond or rejected credentials.',
		'error' => mb_substr($last, 0, 300),
	], JSON_UNESCAPED_UNICODE);
}
catch( Throwable $e ){
	http_response_code(503);
	echo json_encode([
		'status' => 'down',
		'attempts' => $attempts,
		'ms' => (int)round((microtime(true) - $start) * 1000),
		'message' => 'Configuration or connection problem.',
		'error' => mb_substr($e->getMessage(), 0, 300),
	], JSON_UNESCAPED_UNICODE);
}
