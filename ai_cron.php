<?php

/**
 *
 * Duhok Forum 3.0 - AI topic cron endpoint
 * @copyright 2026 Mohammed Saud - All Rights Reserved.
 * @license GNU General Public License v3
 *
 * Generates an AI topic when the cooldown has elapsed. Callable:
 *   - by an external cron (Render cron job / cron-job.org) hitting
 *     https://<app>/ai_cron.php?key=<AI_CRON_SECRET>
 *   - automatically from index.php on forum visits (same cooldown logic)
 *
 * Returns JSON: { "ok": bool, "topic_id": int, "model": str, "error": str }
 */

const _df_script = 'ai_cron';
const _df_filename = 'ai_cron.php';
define('_df_path', dirname(__FILE__)."/");

require_once _df_path . 'globals.php';

// Release the PHP session file lock immediately so background AI generation
// never blocks the visitor's next click in another tab/link.
@session_write_close();
ignore_user_abort(true);
@set_time_limit(35);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if(!isset($DF->AI) || !is_object($DF->AI)){
	echo json_encode(['ok' => false, 'error' => 'AI_UNAVAILABLE'], JSON_UNESCAPED_UNICODE);
	exit;
}

/** @var DFAI $ai */
$ai = $DF->AI;

$secret = getenv('AI_CRON_SECRET');
$given = isset($_GET['key']) ? strval($_GET['key']) : '';
$autoToken = isset($_GET['auto_token']) ? strval($_GET['auto_token']) : '';
if($secret !== false && $secret !== '' && !hash_equals($secret, $given) && !$ai->verifyAutoToken($autoToken)){
	http_response_code(403);
	echo json_encode(['ok' => false, 'error' => 'BAD_KEY'], JSON_UNESCAPED_UNICODE);
	exit;
}

if(isset($_GET['f']) && intval($_GET['f']) > 0){
	$ai->forumId = intval($_GET['f']);
}
if(isset($_GET['c']) && intval($_GET['c']) > 0){
	$ai->catid = intval($_GET['c']);
}

if(!$ai->topicCooldownOk()){
	echo json_encode([
		'ok' => false,
		'error' => 'COOLDOWN',
		'next_in_seconds' => max(0, $ai->topicCooldown * 3600 - (time() - intval($ai->getCnf('ai_last_topic_time')))),
	], JSON_UNESCAPED_UNICODE);
	exit;
}

$ai->ensureUser();
$tid = $ai->postTopic();
if($tid > 0){
	echo json_encode([
		'ok' => true,
		'topic_id' => $tid,
		'model' => $ai->getCnf('ai_last_model'),
	], JSON_UNESCAPED_UNICODE);
	exit;
}

echo json_encode([
	'ok' => false,
	'error' => $ai->lastError !== '' ? $ai->lastError : 'GENERATION_FAILED',
], JSON_UNESCAPED_UNICODE);
