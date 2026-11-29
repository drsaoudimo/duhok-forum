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
	function connect(){
		if( $this->driver === 'pgsql' ){
			$dsn = "pgsql:host={$this->host};port={$this->port};dbname={$this->name}";
			if( !empty($this->sslmode) ){
				$dsn .= ";sslmode={$this->sslmode}";
			}
			try{
				$this->conn = new PDO( $dsn, $this->user, $this->pass );
			}
			catch( PDOException $e ){
				die ( $this->error( $e->getMessage() . ' [driver=pgsql; loaded PDO drivers: ' . implode(', ', PDO::getAvailableDrivers()) . ']' ) );
			}
			// The legacy code escapes strings with addslashes() (MySQL style).
			// standard_conforming_strings=off makes PostgreSQL honour the
			// same backslash escapes, keeping every legacy query working.
			try{
				$this->conn->query("SET standard_conforming_strings = off");
			}
			catch( PDOException $e ){
			}
			$this->conn->setAttribute( PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC );
			$this->conn->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
			return;
		}
		// Data Source Name (MySQL)
		$dsn = "mysql:host={$this->host};dbname={$this->name};port={$this->port};charset=utf8;";
		try{
			$this->conn = new PDO( $dsn, $this->user, $this->pass );
		}
		catch( PDOException $e ){
			die ( $this->error( $e->getMessage() . ' [driver=mysql; loaded PDO drivers: ' . implode(', ', PDO::getAvailableDrivers()) . ']' ) );
		}
		$this->query("SET NAMES 'utf8'", __FILE__, __LINE__);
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
