<?php

/*//////////////////////////////////////////////////////////
// ######################################################///
// # Duhok Forum 3.0 - MySQL / PostgreSQL (PDO)         # //
// ###################################################### //
// #                                                    # //
// #  PostgreSQL support added 2026 by Mohammed Saud    # //
// #  Copyright © 2026 Mohammed Saud. All Rights Reserved # //
// #----------------------------------------------------# //
// #  Original forum: github.com/dilovanmatini/duhok-forum # //
// ###################################################### //
//////////////////////////////////////////////////////////*/

// denying calling this file without landing files.
defined('_df_script') or exit();

class MySQL extends DBOld{
	var $line = '';
	var $file = '';
	var $display_error = true;
	var $conn = null;
	// Declared for PHP 8.2+ (dynamic properties are deprecated)
	var $DF = null;
	var $host = '';
	var $port = 0;
	var $name = '';
	var $prefix = '';
	var $user = '';
	var $pass = '';
	var $sslmode = '';
	function __construct( $DF ){
		try{
			if( is_object($DF) ){
				$this->DF =& $DF;
				$DF->mysql =& $this;

				$config = $DF->config['database'];

				$this->driver = isset($config['driver']) ? strtolower(trim($config['driver'])) : 'mysql';
				if( $this->driver !== 'pgsql' && $this->driver !== 'postgresql' && $this->driver !== 'postgres' ){
					$this->driver = 'mysql';
				}
				else{
					$this->driver = 'pgsql';
				}
				$this->host = $config['host'];
				$this->port = $config['port'];
				$this->name = $config['name'];
				$this->prefix = $config['prefix'];
				$this->user = $config['user'];
				$this->pass = $config['pass'];
				$this->sslmode = isset($config['sslmode']) ? $config['sslmode'] : '';
			}
			else{
				throw new Exception("DF class is undefined in MySQL");
			}
		}
		catch( Exception $e ){
			die("DM Error: {$e->getMessage}");
		}
	}
	/**
	 * Build the PDO DSN for the active driver.
	 */
	function build_dsn(){
		if( $this->driver === 'pgsql' ){
			$dsn = "pgsql:host={$this->host};port={$this->port};dbname={$this->name}";
			if( !empty($this->sslmode) ){
				$dsn .= ";sslmode={$this->sslmode}";
			}
			return $dsn;
		}
		return "mysql:host={$this->host};dbname={$this->name};port={$this->port};charset=utf8;";
	}

	/**
	 * Friendly maintenance page (no SQL / driver details).
	 * Hibernated DBs (LayerBase etc.) wake on a successful connect —
	 * we retry a few times first, then show this with auto-refresh.
	 */
	function maintenance_page( $attempts = 0 ){
		if( !headers_sent() ){
			header('HTTP/1.1 503 Service Unavailable');
			header('Content-Type: text/html; charset=utf-8');
			header('Retry-After: 30');
		}
		$title = 'الموقع تحت الصيانة';
		$msg = 'قاعدة البيانات تستيقظ الآن، يرجى الانتظار قليلاً ثم إعادة تحميل الصفحة تلقائياً.';
		if( function_exists('df_lang_code') && df_lang_code() === 'fr' ){
			$title = 'Site en maintenance';
			$msg = 'La base de données est en cours de réveil. Veuillez patienter — la page se rechargera automatiquement.';
		}
		echo '<!DOCTYPE html><html dir="' . (function_exists('df_lang_is_rtl') && df_lang_is_rtl() ? 'rtl' : 'ltr') . '"><head>'
			. '<meta charset="utf-8">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
			. '<meta http-equiv="refresh" content="30">'
			. '<title>' . htmlspecialchars($title) . '</title>'
			. '<style>'
			. 'body{margin:0;font-family:Cairo,Tajawal,Tahoma,Arial,sans-serif;background:#e8f6f4;color:#1a2e35;'
			. 'display:flex;align-items:center;justify-content:center;min-height:100vh;}'
			. '.card{background:#fff;max-width:420px;width:92%;padding:32px 24px;border-radius:12px;'
			. 'box-shadow:0 8px 30px rgba(15,118,110,.15);text-align:center;}'
			. '.icon{font-size:48px;margin-bottom:8px;}'
			. 'h1{font-size:22px;color:#0f766e;margin:0 0 12px;}'
			. 'p{font-size:15px;line-height:1.7;color:#445;margin:0 0 16px;}'
			. '.bar{height:6px;background:#ccfbf1;border-radius:3px;overflow:hidden;margin:16px 0;}'
			. '.bar i{display:block;height:100%;width:40%;background:#0f766e;border-radius:3px;'
			. 'animation:slide 1.4s ease-in-out infinite;}'
			. '@keyframes slide{0%{margin-left:-40%}100%{margin-left:100%}}'
			. 'a{color:#0f766e;font-weight:700;}'
			. '</style></head><body><div class="card">'
			. '<div class="icon">&#128268;</div>'
			. '<h1>' . htmlspecialchars($title) . '</h1>'
			. '<div class="bar"><i></i></div>'
			. '<p>' . htmlspecialchars($msg) . '</p>'
			. '<p><a href="">' . (function_exists('df_lang') ? df_lang('menu_home') : 'إعادة المحاولة') . '</a></p>'
			. '</div></body></html>';
		exit;
	}

	/**
	 * Connect with retries: hibernated cloud databases (LayerBase, Neon…)
	 * wake on the first TCP connection, so a short backoff usually succeeds.
	 * On final failure show a friendly maintenance page — never raw SQL errors.
	 */
	function connect(){
		$dsn = $this->build_dsn();
		// attempts: 4 tries over ~14s (2+4+8) — enough to wake a sleeping DB
		$delays = [0, 2, 4, 8];
		$last_error = '';
		@set_time_limit(60);
		foreach( $delays as $i => $wait ){
			if( $wait > 0 ){
				sleep($wait);
			}
			try{
				$this->conn = new PDO( $dsn, $this->user, $this->pass );
				$last_error = '';
				break;
			}
			catch( PDOException $e ){
				$last_error = $e->getMessage();
				// Log the real error for the operator; never show it to visitors.
				error_log('[duhok-forum] DB connect failed (attempt ' . ($i + 1) . '/' . count($delays) . ', driver=' . $this->driver . '): ' . $last_error);
				$this->conn = null;
			}
		}
		if( !$this->conn ){
			$this->maintenance_page(count($delays));
		}
		if( $this->driver === 'pgsql' ){
			// The legacy code escapes strings with addslashes() (MySQL style).
			// standard_conforming_strings=off makes PostgreSQL honour the
			// same backslash escapes, keeping every legacy query working.
			try{
				$this->conn->query("SET standard_conforming_strings = off");
			}
			catch( PDOException $e ){
			}
		}
		else{
			try{
				$this->conn->exec("SET NAMES 'utf8'");
			}
			catch( PDOException $e ){
			}
		}
		$this->conn->setAttribute( PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC );
		$this->conn->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
	}
	function execute( $text, $params = [], $file = '', $line = '', $display_error = true ){
		$this->set_details( $file, $line, $display_error );
		try{
			$sql = $this->conn->prepare($this->translate($text));
			$sql->execute($params);
			return $sql;
		}
		catch( PDOException $e ){
			$this->error( $e->getMessage(), $file, $line, $display_error );
		}
	}
	function execute_insert( $table, $params, $file = '', $line = '', $display_error = true ){
		if( !is_array($params) ) return;
		$fields = [];
		$values = [];
		$arr = [];
		foreach( $params as $field => $value ){
			if( !empty($field) ){
				$allow = true;
				if( is_array($value) ){
					$allow = ( isset($value[1]) && $value[1] === false ) ? false : true;
					$value = isset($value[0]) ? $value[0] : '';
				}
				if( $allow ){
					$fields[] = $field;
					$values[] = ":{$field}";
					$arr["{$field}"] = ( $value === false ) ? null : $value;
				}
			}
		}
		if( count($fields) == 0 ) return false;

		$this->set_details( $file, $line, $display_error );
		try{
			$sql = $this->conn->prepare($this->translate("INSERT INTO ".$this->prefix."{$table} (".implode(",", $fields).") VALUES (".implode(",", $values).")"));
			$sql->execute( $arr );
			return $sql;
		}
		catch( PDOException $e ){
			$this->error( $e->getMessage(), $file, $line, $display_error );
		}
	}
	function get_lastid(){
		// DBOld::get_lastid() is driver-aware (lastval() on PostgreSQL).
		return parent::get_lastid();
	}
	function get_config( $keyword ){
		try{
			$sql = $this->conn->prepare($this->translate("SELECT value FROM {$this->prefix}config WHERE variable = :keyword"));
			$sql->execute([
				'keyword' => $keyword
			]);
			$result = $sql->fetch(PDO::FETCH_NUM);
			return $result[0];
		}
		catch( PDOException $e ){
			$this->error( $e->getMessage(), __FILE__, __LINE__, $this->display_error );
		}
	}
	function update_config( $keyword, $text, $status = 2 ){
		try{
			$params = [];
			$params['keyword'] = $keyword;
			$params['text'] = $text;

			$status = intval($status);
			$status_text = "";
			if( $status == 0 || $status == 1 ){
				$params['status'] = $status;
				$status_text = ", type = :status";
			}

			$sql = $this->conn->prepare($this->translate("UPDATE {$this->prefix}config SET value = :text {$status_text} WHERE variable = :keyword"));
			$sql->execute($params);
			return $sql;
		}
		catch( PDOException $e ){
			$this->error( $e->getMessage(), __FILE__, __LINE__, $this->display_error );
		}
	}
	function insert_config( $keyword, $text ){
		try{
			$sql = $this->conn->prepare($this->translate("INSERT INTO {$this->prefix}config ( variable, value ) VALUES ( :keyword, :text )"));
			$sql->execute([
                'keyword' => $keyword,
				'text' => $text
			]);
			return $sql;
		}
		catch( PDOException $e ){
			$this->error( $e->getMessage(), __FILE__, __LINE__, $this->display_error );
		}
	}
	function set_details( $file = '', $line = '', $display_error = true ){
		$this->file = $file;
		$this->line = $line;
		$this->display_error = $display_error;
	}
	function error( $error = '', $file = '', $line = '', $display_error = true ){
		$this->DF->error( 'MySQL Error',  $error, $file, $line, $display_error );
	}
	function close(){
		$this->conn = null;
	}
}

?>
