<?php
/**
 * Duhok Forum - database wake / health check
 *
 * Open https://YOUR-SITE/wake.php in the browser (or ping it from an
 * external monitor) when the cloud database is hibernated (LayerBase etc.).
 * A successful TCP connection wakes the database automatically.
 *
 * Returns JSON: {"status":"ok"|"down","driver":"pgsql","attempts":N,"ms":M}
 */

const _df_script = 'wake';
define('_df_path', dirname(__FILE__) . '/');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

@set_time_limit(60);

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
		$dsn = "pgsql:host={$db['host']};port={$db['port']};dbname={$db['name']}";
		if( !empty($db['sslmode']) ){
			$dsn .= ";sslmode={$db['sslmode']}";
		}
	}
	else{
		$dsn = "mysql:host={$db['host']};dbname={$db['name']};port={$db['port']};charset=utf8;";
	}

	// Hibernated DBs wake on connect — retry briefly like the forum does.
	foreach( [0, 2, 4] as $wait ){
		if( $wait > 0 ){ sleep($wait); }
		$attempts++;
		try{
			$pdo = new PDO($dsn, $db['user'], $db['pass'], [
				PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
				PDO::ATTR_TIMEOUT => 10,
			]);
			// cheap round-trip
			$pdo->query('SELECT 1');
			unset($pdo);
			echo json_encode([
				'status' => 'ok',
				'driver' => $isPg ? 'pgsql' : 'mysql',
				'host' => $db['host'],
				'attempts' => $attempts,
				'ms' => (int)round((microtime(true) - $start) * 1000),
				'message' => 'Database is awake.',
			], JSON_UNESCAPED_UNICODE);
			exit;
		}
		catch( Throwable $e ){
			$last = $e->getMessage();
			error_log('[duhok-forum] wake.php attempt ' . $attempts . ': ' . $last);
		}
	}

	http_response_code(503);
	echo json_encode([
		'status' => 'down',
		'driver' => $isPg ? 'pgsql' : 'mysql',
		'host' => $db['host'],
		'attempts' => $attempts,
		'ms' => (int)round((microtime(true) - $start) * 1000),
		'message' => 'Database did not respond. It may be stopped at the provider — press Wake in LayerBase, then retry.',
		// keep it operator-facing, not a full stack trace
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
