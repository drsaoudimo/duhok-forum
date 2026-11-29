<?php

/**
 *
 * Duhok Forum 3.0 - AI topic generator (OpenRouter)
 * @copyright 2026 Mohammed Saud - All Rights Reserved.
 * @license GNU General Public License v3
 *
 * Free OpenRouter models are fetched LIVE from
 * https://openrouter.ai/api/v1/models on every generation attempt
 * (cached in config for AI_MODEL_CACHE_MINUTES minutes), filtered to
 * free (":free") endpoints, then the configured or first suitable model
 * is used to write an Arabic forum topic.
 *
 * Environment variables:
 *   OPENROUTER_API_KEY       optional for free keyless models
 *   OPENROUTER_MODEL         optional pin, e.g. "deepseek/deepseek-chat-v3-0324:free"
 *   AI_ENABLED               "1" to enable (default "1")
 *   AI_FORUM_ID              forum id that receives topics (default 1)
 *   AI_CATID                 category id (default: forum's category)
 *   AI_TOPIC_COOLDOWN_HOURS  min hours between auto topics (default 3)
 *   AI_REPLY_COOLDOWN_HOURS  min hours between auto replies (default 12)
 *   AI_MODEL_CACHE_MINUTES   live model-list cache (default 30)
 *   AI_CRON_SECRET           secret for /ai_cron.php webhook
 *   AI_BASE_URL              default https://openrouter.ai/api/v1
 */

defined('_df_script') or exit();

class DFAI{

	/** @var DF */
	var $DF;
	var $enabled = true;
	var $baseUrl = 'https://openrouter.ai/api/v1';
	var $apiKey = '';
	var $model = '';
	var $forumId = 1;
	var $catid = 0;
	var $topicCooldown = 3;
	var $replyCooldown = 12;
	var $cacheMinutes = 30;
	var $cronSecret = '';
	var $lastError = '';

	function __construct($DF){
		$this->DF = $DF;
		$this->enabled = getenv('AI_ENABLED') !== false && getenv('AI_ENABLED') !== ''
			? in_array(strtolower(getenv('AI_ENABLED')), ['1', 'true', 'yes', 'on'], true)
			: true;
		$key = getenv('OPENROUTER_API_KEY');
		$this->apiKey = ($key === false) ? '' : trim($key);
		$mod = getenv('OPENROUTER_MODEL');
		$this->model = ($mod === false) ? '' : trim($mod);
		$fid = getenv('AI_FORUM_ID');
		$this->forumId = ($fid === false || $fid === '') ? 1 : intval($fid);
		$cid = getenv('AI_CATID');
		$this->catid = ($cid === false) ? 0 : intval($cid);
		$tc = getenv('AI_TOPIC_COOLDOWN_HOURS');
		$this->topicCooldown = ($tc === false || $tc === '') ? 3 : max(1, intval($tc));
		$rc = getenv('AI_REPLY_COOLDOWN_HOURS');
		$this->replyCooldown = ($rc === false || $rc === '') ? 12 : max(1, intval($rc));
		$cc = getenv('AI_MODEL_CACHE_MINUTES');
		$this->cacheMinutes = ($cc === false || $cc === '') ? 30 : max(1, intval($cc));
		$cs = getenv('AI_CRON_SECRET');
		$this->cronSecret = ($cs === false) ? '' : trim($cs);
		$base = getenv('AI_BASE_URL');
		if($base !== false && $base !== ''){
			$this->baseUrl = rtrim($base, '/');
		}
	}

	/* ---------------------------------------------------------------- */
	/* Live OpenRouter model list (free tier)                            */
	/* ---------------------------------------------------------------- */

	/**
	 * Fetch the LIVE list of free models from OpenRouter.
	 * Result cached in the config table for AI_MODEL_CACHE_MINUTES.
	 * Returns array of [ 'id' => ..., 'name' => ..., 'context' => ... ].
	 */
	function freeModels($forceRefresh = false){
		$cacheKey = 'ai_free_models_json';
		$stampKey = 'ai_free_models_time';
		if(!$forceRefresh){
			$raw = $this->getCnf($cacheKey);
			$ts = intval($this->getCnf($stampKey));
			if($raw !== '' && $ts > 0 && (time() - $ts) < $this->cacheMinutes * 60){
				$decoded = json_decode($raw, true);
				if(is_array($decoded)){
					return $decoded;
				}
			}
		}

		$models = [];
		$resp = $this->httpGet($this->baseUrl . '/models');
		if($resp['code'] === 200){
			$data = json_decode($resp['body'], true);
			if(is_array($data) && isset($data['data']) && is_array($data['data'])){
				foreach($data['data'] as $m){
					$id = isset($m['id']) ? strval($m['id']) : '';
					if($id === ''){
						continue;
					}
					// Free endpoints end with ":free"
					if(substr($id, -5) !== ':free'){
						continue;
					}
					$pricing = isset($m['pricing']) ? $m['pricing'] : [];
					$free = true;
					if(is_array($pricing)){
						foreach(['prompt', 'completion'] as $pk){
							if(isset($pricing[$pk]) && floatval($pricing[$pk]) > 0){
								$free = false;
								break;
							}
						}
					}
					if(!$free){
						continue;
					}
					$models[] = [
						'id' => $id,
						'name' => isset($m['name']) ? strval($m['name']) : $id,
						'context' => isset($m['context_length']) ? intval($m['context_length']) : 0,
					];
				}
			}
		}

		// Stable order: by name then id
		usort($models, function($a, $b){
			return strcasecmp($a['name'], $b['name']) ?: strcmp($a['id'], $b['id']);
		});

		$this->setCnf($cacheKey, json_encode($models, JSON_UNESCAPED_UNICODE));
		$this->setCnf($stampKey, strval(time()));
		return $models;
	}

	/**
	 * Pick the model to use: env pin > config pin > first free model.
	 * Returns model id string or '' when none available.
	 */
	function pickModel(){
		if($this->model !== ''){
			return $this->model;
		}
		$pinned = $this->getCnf('ai_model');
		if($pinned !== ''){
			return $pinned;
		}
		$models = $this->freeModels();
		if(count($models) > 0){
			return $models[0]['id'];
		}
		return '';
	}

	/* ---------------------------------------------------------------- */
	/* Generation                                                        */
	/* ---------------------------------------------------------------- */

	/**
	 * Ask the model for a new Arabic forum topic (JSON in / JSON out).
	 * Returns [ 'ok' => bool, 'subject' => string, 'message' => string,
	 *          'model' => string, 'error' => string ].
	 */
	function generateTopic($forumSubject = '', $siteName = 'دهووووووك'){
		$result = ['ok' => false, 'subject' => '', 'message' => '', 'model' => '', 'error' => ''];
		if(!$this->enabled){
			$result['error'] = 'AI_DISABLED';
			return $result;
		}
		$model = $this->pickModel();
		if($model === ''){
			// One forced refresh before giving up (live list may have changed)
			$models = $this->freeModels(true);
			if(count($models) > 0){
				$model = $models[0]['id'];
			}
		}
		if($model === ''){
			$result['error'] = 'NO_FREE_MODELS';
			return $result;
		}
		$result['model'] = $model;

		$prompt =
			'أنت مشرف في منتدى عربي اسمه "' . $siteName . '". ' .
			($forumSubject !== '' ? 'القسم الحالي: "' . $forumSubject . '". ' : '') .
			'اكتب موضوعاً جديداً وجذاباً مناسبًا للمستخدمين العرب. ' .
			'أعد الناتج بصيغة JSON فقط بدون أي نص آخر بالمفاتيح: ' .
			'{"subject": "عنوان الموضوع (6-10 كلمات)", "message": "نص المقدمة أول مشاركة (3-5 جمل، بدون HTML)"}';

		$payload = [
			'model' => $model,
			'messages' => [
				['role' => 'user', 'content' => $prompt],
			],
			'max_tokens' => 600,
			'temperature' => 0.9,
		];

		$resp = $this->httpPost($this->baseUrl . '/chat/completions', $payload);
		if($resp['code'] !== 200){
			// Free pool can be busy / model retired: refresh list and retry once
			$models = $this->freeModels(true);
			$retry = '';
			foreach($models as $m){
				if($m['id'] !== $model){
					$retry = $m['id'];
					break;
				}
			}
			if($retry === '' && count($models) > 0){
				$retry = $models[0]['id'];
			}
			if($retry !== ''){
				$result['model'] = $retry;
				$payload['model'] = $retry;
				$resp = $this->httpPost($this->baseUrl . '/chat/completions', $payload);
			}
		}
		if($resp['code'] !== 200){
			$result['error'] = 'HTTP_' . $resp['code'] . ' ' . substr($resp['body'], 0, 300);
			return $result;
		}

		$data = json_decode($resp['body'], true);
		$content = '';
		if(is_array($data) && isset($data['choices'][0]['message']['content'])){
			$content = strval($data['choices'][0]['message']['content']);
		}
		if($content === ''){
			$result['error'] = 'EMPTY_COMPLETION';
			return $result;
		}

		$json = $this->extractJson($content);
		if($json === null){
			$result['error'] = 'BAD_JSON: ' . substr($content, 0, 200);
			return $result;
		}
		$subject = isset($json['subject']) ? trim(strval($json['subject'])) : '';
		$message = isset($json['message']) ? trim(strval($json['message'])) : '';
		if($subject === '' || $message === ''){
			$result['error'] = 'MISSING_FIELDS';
			return $result;
		}
		$result['ok'] = true;
		$result['subject'] = mb_substr($subject, 0, 250, 'UTF-8');
		$result['message'] = $message;
		return $result;
	}

	/* ---------------------------------------------------------------- */
	/* Insertion into the forum                                          */
	/* ---------------------------------------------------------------- */

	/**
	 * Cooldown check: returns true when enough time passed since last
	 * auto topic (or when none exists yet).
	 */
	function topicCooldownOk(){
		$last = intval($this->getCnf('ai_last_topic_time'));
		if( $last > 0 && (time() - $last) < $this->topicCooldown * 3600 ){
			return false;
		}
		// 15-minute backoff after failed OpenRouter calls so errors never hammer every request
		$lastFail = intval($this->getCnf('ai_last_fail_time'));
		if( $lastFail > 0 && (time() - $lastFail) < 900 ){
			return false;
		}
		return true;
	}

	/**
	 * Zero-DB-cost check (uses preloaded configCache) to see if an async
	 * background call to ai_cron.php should be emitted on this page view.
	 */
	function shouldTriggerAsync(){
		if( !$this->enabled || !$this->topicCooldownOk() ){
			return false;
		}
		$lockTs = intval($this->getCnf('ai_gen_lock'));
		if( $lockTs > 0 && (time() - $lockTs) < 120 ){
			return false;
		}
		return true;
	}

	function makeAutoToken($bucketOffset = 0){
		if( $this->cronSecret === '' ){
			return '';
		}
		$bucket = intval(floor(time() / 300)) + intval($bucketOffset);
		return hash_hmac('sha256', 'df-ai-auto:' . $bucket, $this->cronSecret);
	}

	function verifyAutoToken($token){
		if( $this->cronSecret === '' ){
			return true;
		}
		$token = strval($token);
		if( $token === '' ){
			return false;
		}
		return hash_equals($this->makeAutoToken(0), $token)
			|| hash_equals($this->makeAutoToken(-1), $token);
	}

	/**
	 * Emit a tiny non-blocking JS fetch after window.load so OpenRouter
	 * generation NEVER delays page rendering or holds PHP session locks.
	 */
	function asyncScriptHtml($forumId = 0, $catId = 0){
		if( !$this->shouldTriggerAsync() ){
			return '';
		}
		$qs = 'auto=1';
		if( intval($forumId) > 0 ){
			$qs .= '&f=' . intval($forumId);
		}
		if( intval($catId) > 0 ){
			$qs .= '&c=' . intval($catId);
		}
		$tok = $this->makeAutoToken(0);
		if( $tok !== '' ){
			$qs .= '&auto_token=' . rawurlencode($tok);
		}
		$url = 'ai_cron.php?' . $qs;
		return '<script>window.addEventListener("load",function(){if(window.fetch){setTimeout(function(){fetch('
			. json_encode($url)
			. ',{method:"POST",credentials:"same-origin",keepalive:true}).catch(function(){});},400);}});</script>';
	}

	function replyCooldownOk(){
		$last = intval($this->getCnf('ai_last_reply_time'));
		return $last === 0 || (time() - $last) >= $this->replyCooldown * 3600;
	}

	/**
	 * Create one AI topic in the configured forum. Returns topic id or 0.
	 * The post is authored by the configured AI user (ai_userid config,
	 * falling back to user id 1 - the admin created by the installer).
	 */
	function postTopic(){
		global $mysql;
		if(!$this->enabled || !$this->topicCooldownOk()){
			return 0;
		}
		// Short lock (2 min) so parallel homepage hits don't stack OpenRouter calls
		$lockTs = intval($this->getCnf('ai_gen_lock'));
		if( $lockTs > 0 && (time() - $lockTs) < 120 ){
			return 0;
		}
		$this->setCnf('ai_gen_lock', strval(time()));
		$forumid = $this->forumId;
		$forum = $mysql->queryAssoc("SELECT id, catid, subject FROM {$mysql->prefix}forum WHERE id = " . intval($forumid) . " LIMIT 1");
		if(!$forum){
			$this->setCnf('ai_gen_lock', '0');
			return 0;
		}
		$catid = $this->catid > 0 ? $this->catid : intval($forum['catid']);

		$gen = $this->generateTopic(strval($forum['subject']));
		if(!$gen['ok']){
			$this->lastError = $gen['error'];
			$this->setCnf('ai_gen_lock', '0');
			$this->setCnf('ai_last_fail_time', strval(time()));
			return 0;
		}

		$author = intval($this->getCnf('ai_userid'));
		if($author <= 0){
			$author = 1;
		}
		$time = time();
		// Random redeclare (used by the forum to look the row back up)
		$redeclare = md5(uniqid(strval(mt_rand(1, 999999)), true));

		$subjectEsc = $mysql->escape($gen['subject']);
		$mysql->insert(
			"topic (forumid, catid, redeclare, status, hidden, sticky, moderate, trash, archive, survey, top, link, subject, author, posts, views, lpauthor, lpdate, editby, editdate, editnum, allownotify, viewforusers, date)
			 VALUES (" . intval($forumid) . ", " . intval($catid) . ", '{$redeclare}', 1, 0, 0, 0, 0, 0, 0, 0, 0, '{$subjectEsc}', " . intval($author) . ", 1, 0, " . intval($author) . ", {$time}, 0, 0, 0, '', 0, {$time})"
		);
		// The forum's setpost flow re-selects by redeclare+date; we do the same.
		$row = $mysql->queryAssoc("SELECT id FROM {$mysql->prefix}topic WHERE redeclare = '{$redeclare}' AND date = {$time} LIMIT 1");
		if(!$row){
			// Fallback: last id
			$tid = $mysql->get_lastid();
		}
		else{
			$tid = intval($row['id']);
		}
		if($tid <= 0){
			$this->setCnf('ai_gen_lock', '0');
			return 0;
		}

		$messageEsc = $mysql->escape($gen['message']);
		$mysql->insert(
			"topicmessage (id, forumid, catid, message)
			 VALUES ({$tid}, " . intval($forumid) . ", " . intval($catid) . ", '{$messageEsc}')"
		);

		$this->setCnf('ai_gen_lock', '0');
		$this->setCnf('ai_last_fail_time', '0');
		$this->setCnf('ai_last_topic_time', strval(time()));
		$this->setCnf('ai_last_topic_id', strval($tid));
		$this->setCnf('ai_last_model', $gen['model']);
		return $tid;
	}

	/**
	 * Ensure an AI user exists (name = "ذكاء المنتدى"), return its id.
	 */
	function ensureUser(){
		global $mysql;
		$existing = intval($this->getCnf('ai_userid'));
		if($existing > 0){
			$row = $mysql->queryAssoc("SELECT id FROM {$mysql->prefix}user WHERE id = {$existing} LIMIT 1");
			if($row){
				return $existing;
			}
		}
		$row = $mysql->queryAssoc("SELECT id FROM {$mysql->prefix}user WHERE name = 'ذكاء المنتدى' LIMIT 1");
		if($row){
			$id = intval($row['id']);
			$this->setCnf('ai_userid', strval($id));
			return $id;
		}
		$time = time();
		$pass = md5('df-ai-' . $time . '-' . mt_rand(1, 999999));
		$keycode = md5(uniqid('dfai', true));
		$mysql->insert(
			"user (status, active, name, entername, password, keycode, code, level, date, submonitor)
			 VALUES (1, 1, 'ذكاء المنتدى', 'ai_forum', '{$pass}', '{$keycode}', 'dfi', 1, {$time}, 0)"
		);
		$id = $mysql->get_lastid();
		if($id > 0){
			$mysql->insert("userperm (userid, perm, value) VALUES ({$id}, 'post', '1')");
			$this->setCnf('ai_userid', strval($id));
		}
		return intval($id);
	}

	/* ---------------------------------------------------------------- */
	/* HTTP helpers (curl, with stream fallback)                         */
	/* ---------------------------------------------------------------- */

	function httpGet($url){
		return $this->httpRequest($url, 'GET', null);
	}

	function httpPost($url, array $payload){
		return $this->httpRequest($url, 'POST', json_encode($payload, JSON_UNESCAPED_UNICODE));
	}

	function httpRequest($url, $method = 'GET', $body = null){
		$headers = [
			'Content-Type: application/json',
			'Accept: application/json',
			'User-Agent: DuhokForum/3.0 (+https://github.com/drsaoudimo/duhok-forum)',
		];
		if($this->apiKey !== ''){
			$headers[] = 'Authorization: Bearer ' . $this->apiKey;
		}
		// Optional OpenRouter attribution headers (recommended by OpenRouter)
		$headers[] = 'HTTP-Referer: https://duhok-forum.onrender.com';
		$headers[] = 'X-Title: Duhok Forum';

		if(function_exists('curl_init')){
			$ch = curl_init($url);
			curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
			curl_setopt($ch, CURLOPT_TIMEOUT, 20);
			curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 6);
			curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
			curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
			if($method === 'POST' && $body !== null){
				curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
			}
			// OpenRouter sometimes needs TLS SNI defaults
			curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
			curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
			$out = curl_exec($ch);
			$code = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
			$err = curl_error($ch);
			curl_close($ch);
			if($out === false){
				return ['code' => 0, 'body' => 'CURL_ERROR: ' . $err];
			}
			return ['code' => $code, 'body' => strval($out)];
		}

		// Fallback: PHP streams
		$opts = [
			'http' => [
				'method' => $method,
				'header' => implode("\r\n", $headers),
				'timeout' => 20,
				'ignore_errors' => true,
			],
		];
		if($method === 'POST' && $body !== null){
			$opts['http']['content'] = $body;
		}
		$out = @file_get_contents($url, false, stream_context_create($opts));
		if($out === false){
			return ['code' => 0, 'body' => 'STREAM_ERROR'];
		}
		$code = 0;
		foreach($http_response_header ?? [] as $h){
			if(preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)){
				$code = intval($m[1]);
			}
		}
		return ['code' => $code, 'body' => strval($out)];
	}

	/* ---------------------------------------------------------------- */
	/* Small helpers                                                     */
	/* ---------------------------------------------------------------- */

	function extractJson($text){
		// Prefer the first {...} block
		$start = strpos($text, '{');
		$end = strrpos($text, '}');
		if($start === false || $end === false || $end <= $start){
			return null;
		}
		$slice = substr($text, $start, $end - $start + 1);
		$decoded = json_decode($slice, true);
		if(is_array($decoded)){
			return $decoded;
		}
		// Retry with unicode escaping fixes common in LLM output
		$fixed = preg_replace('/,\s*([}\]])/', '$1', $slice);
		$decoded = json_decode($fixed, true);
		return is_array($decoded) ? $decoded : null;
	}

	function getCnf($var){
		global $mysql;
		try{
			$v = $mysql->get_config($var);
			return ($v === null || $v === false) ? '' : strval($v);
		}
		catch(Exception $e){
			return '';
		}
	}

	function setCnf($var, $val){
		global $mysql;
		try{
			$existing = $mysql->get_config($var);
			if($existing === null || $existing === false){
				$mysql->insert_config($var, $val);
			}
			else{
				$mysql->update_config($var, $val);
			}
		}
		catch(Exception $e){
			// Config table may not exist yet (pre-install)
		}
	}
}
