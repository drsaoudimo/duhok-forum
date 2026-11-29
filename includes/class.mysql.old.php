<?php

/**
 *
 * Duhok Forum 3.0 - PostgreSQL / MySQL compatibility layer
 * @copyright 2026 Mohammed Saud - All Rights Reserved.
 * @license GNU General Public License v3
 *
 * The forum was originally written for MySQL. When the configured driver
 * is PostgreSQL, every statement is passed through DFSQLTranslate so the
 * legacy MySQL-flavoured SQL keeps working unchanged.
 */

class DBOld{
	var $driver = 'mysql';
	var $lastFoundRows = 0;
	var $lastInsertId = 0;

	/**
	 * Translate SQL to the active dialect (no-op for MySQL).
	 */
	function translate( $text ){
		if( $this->driver === 'pgsql' && is_string($text) ){
			return DFSQLTranslate::toPgsql($text);
		}
		return $text;
	}

	/**
	 * Remember how many rows the last SELECT returned (FOUND_ROWS emulation).
	 */
	function rememberRowCount( $sql ){
		try{
			if( is_object($sql) ){
				$this->lastFoundRows = $sql->rowCount();
			}
		}
		catch( Exception $e ){
		}
	}

	/**
	 * Escape a string for inclusion in a SQL literal (legacy addslashes
	 * behaviour, honoured by PostgreSQL via standard_conforming_strings=off).
	 */
	function escape( $text ){
		return addslashes( strval($text) );
	}

	function query( $text, $file, $line, $display_error = true ){
		$this->set_details( $file, $line, $display_error );
		try{
			$sql = $this->conn->query($this->translate($text));
			$this->rememberRowCount($sql);
			return $sql;
		}
		catch( PDOException $e ){
			$this->error( $e->getMessage(), $file, $line, $display_error );
		}
	}
	function queryArray( $text, $file = '', $line = '', $display_error = true ){
		$this->set_details( $file, $line, $display_error );
		try{
			$sql = $this->conn->query($this->translate($text));
			$this->rememberRowCount($sql);
			$result = $sql->fetch(PDO::FETCH_BOTH);
			return $result;
		}
		catch( PDOException $e ){
			$this->error( $e->getMessage(), $file, $line, $display_error );
		}
	}
	function queryAssoc( $text, $file = '', $line = '', $display_error = true ){
		$this->set_details( $file, $line, $display_error );
		try{
			$sql = $this->conn->query($this->translate($text));
			$this->rememberRowCount($sql);
			$result = $sql->fetch();
			return $result;
		}
		catch( PDOException $e ){
			$this->error( $e->getMessage(), $file, $line, $display_error );
		}
	}
	function queryRow( $text, $file = '', $line = '', $display_error = true ){
		$this->set_details( $file, $line, $display_error );
		try{
			$sql = $this->conn->query($this->translate($text));
			$this->rememberRowCount($sql);
			$result = $sql->fetch(PDO::FETCH_NUM);
			return $result;
		}
		catch( PDOException $e ){
			$this->error( $e->getMessage(), $file, $line, $display_error );
		}
	}
	function insert( $text, $file = '', $line = '', $display_error = true ){
		$this->set_details( $file, $line, $display_error );
		try{
			return $this->conn->query($this->translate("INSERT INTO ".$this->prefix."{$text}"));
		}
		catch( PDOException $e ){
			$this->error( $e->getMessage(), $file, $line, $display_error );
		}
	}
	function update( $text, $file = '', $line = '', $display_error = true ){
		$this->set_details( $file, $line, $display_error );
		try{
			return $this->conn->query($this->translate("UPDATE ".$this->prefix."{$text}"));
		}
		catch( PDOException $e ){
			$this->error( $e->getMessage(), $file, $line, $display_error );
		}
	}
	function delete( $text, $file = '', $line = '', $display_error = true ){
		$this->set_details( $file, $line, $display_error );
		try{
			return $this->conn->query($this->translate("DELETE FROM ".$this->prefix."{$text}"));
		}
		catch( PDOException $e ){
			$this->error( $e->getMessage(), $file, $line, $display_error );
		}
	}
	function numRows( $sql ){
		try{
			return $sql->rowCount();
		}
		catch( PDOException $e ){
			$this->error( $e->getMessage(), $this->file, $this->line, $this->display_error );
		}
	}
	function fetchRow( $sql ){
		try{
			return $sql->fetch(PDO::FETCH_NUM);
		}
		catch( PDOException $e ){
			$this->error( $e->getMessage(), $this->file, $this->line, $this->display_error );
		}
	}
	function fetchAssoc( $sql ){
		try{
			return $sql->fetch();
		}
		catch( PDOException $e ){
			$this->error( $e->getMessage(), $this->file, $this->line, $this->display_error );
		}
	}
	function fetchArray( $sql ){
		try{
			return $sql->fetch(PDO::FETCH_BOTH);
		}
		catch( PDOException $e ){
			$this->error( $e->getMessage(), $this->file, $this->line, $this->display_error );
		}
	}
	function get( $table, $field, $id, $where = 'id', $other = '' ){
		$result = $this->execute("SELECT {$field} FROM ".prefix."{$table} WHERE {$where} = :id {$other}", [
			'id' => $id
		], __FILE__, __LINE__)->fetch(PDO::FETCH_NUM);
		return $result[0];
	}
	function get_lastid(){
		if( $this->driver === 'pgsql' ){
			// PostgreSQL: lastInsertId() uses lastval() under the hood.
			try{
				$id = $this->conn->lastInsertId();
				if( $id !== false && $id !== '' ){
					$this->lastInsertId = intval($id);
					return $this->lastInsertId;
				}
			}
			catch( Exception $e ){
			}
			$result = $this->queryRow("SELECT lastval()", $this->file, $this->line);
			$this->lastInsertId = intval($result[0]);
			return $this->lastInsertId;
		}
		$result = $this->queryRow("SELECT LAST_INSERT_ID()", $this->file, $this->line);
		$this->lastInsertId = intval( $result[0] );
		return $this->lastInsertId;
	}
	function get_id( $text, $file = '', $line = '', $display_error = true ){
		$this->set_details( $file, $line, $display_error );
		$result = $this->queryRow("SELECT id FROM {$this->prefix}{$text} LIMIT 1", $file, $line );
		return intval($result[0]);
	}
	function get_by_id( $fields, $table, $id, $file = '', $line = '', $display_error = true ){
		$this->set_details( $file, $line, $display_error );
		if( !is_array($fields) ){
			$fields = array($fields);
		}
		$result = $this->queryAssoc("SELECT ".implode(", ", $fields)." FROM {$this->prefix}{$table} WHERE id = {$id}", $file, $line );
		return $result;
	}
	function found_rows(){
		if( $this->driver === 'pgsql' ){
			// Emulated from the row count of the previous SELECT.
			return intval($this->lastFoundRows);
		}
		$result = $this->queryRow("SELECT FOUND_ROWS()", __FILE__, __LINE__);
		return intval( $result[0] );
	}
}
?>
