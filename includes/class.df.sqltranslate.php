<?php

/**
 *
 * Duhok Forum 3.0 - PostgreSQL compatibility layer
 * @copyright 2026 Mohammed Saud - All Rights Reserved.
 * @license GNU General Public License v3
 *
 * Translates the legacy MySQL-flavoured SQL used across the forum into
 * PostgreSQL dialect at runtime, so the whole codebase can run on
 * PostgreSQL (e.g. Render Postgres) without rewriting every query.
 *
 * Supported translations:
 *  - backtick identifiers  `col`          -> "col"
 *  - IF(cond, a, b)                       -> CASE WHEN cond THEN a ELSE b END
 *  - IFNULL(a, b)                         -> COALESCE(a, b)
 *  - ISNULL(expr)                         -> (expr IS NULL)
 *  - LIMIT offset, count                  -> LIMIT count OFFSET offset
 *  - col REGEXP 'pat'                     -> col ~ 'pat'
 *  - ORDER BY binary col                  -> ORDER BY col
 *  - REPLACE INTO t (...) VALUES (...)    -> INSERT ... ON CONFLICT DO UPDATE
 *  - SET NAMES 'utf8'                     -> (no-op, handled by PDO)
 *  - SELECT LAST_INSERT_ID()              -> handled in get_lastid()
 *  - SELECT FOUND_ROWS()                  -> handled in found_rows()
 *
 * NOTE: string literals are left untouched by the IF/LIMIT rewriters
 * (they track quotes and parentheses), so Arabic text inside quotes is safe.
 */

class DFSQLTranslate{

	/**
	 * Translate a MySQL statement to PostgreSQL. Returns the SQL string.
	 */
	public static function toPgsql($sql){
		if(!is_string($sql) || trim($sql) === ''){
			return $sql;
		}
		$trim = ltrim($sql);
		// SET NAMES is a MySQL-only statement; PDO pgsql sets UTF-8 itself.
		if(preg_match('/^SET\s+NAMES\b/i', $trim)){
			return 'SELECT 1';
		}
		$sql = self::replaceBackticks($sql);
		$sql = self::replaceReservedIdents($sql);
		$sql = self::replaceIsNull($sql);
		$sql = self::replaceIf($sql);
		$sql = self::replaceIfNull($sql);
		$sql = self::replaceRegexp($sql);
		$sql = self::replaceBinaryOrder($sql);
		$sql = self::replaceLimit($sql);
		$sql = self::replaceReplaceInto($sql);
		return $sql;
	}

	/**
	 * Quote PostgreSQL reserved words used as column identifiers.
	 * The survey table has an `end` column; bare `end` is reserved in PG
	 * (SQLSTATE 42601). Must not touch CASE ... END terminators — those
	 * are never `alias.end` or followed by `=`.
	 */
	private static function replaceReservedIdents($sql){
		// qualified: s.end / table.end  ->  s."end"
		$sql = preg_replace('/\b([A-Za-z_][A-Za-z0-9_]*\.)end\b/i', '$1"end"', $sql);
		// assignment: end = ...  ->  "end" = ...  (UPDATE ... SET end = ...)
		$sql = preg_replace('/\bend(\s*=)/i', '"end"$1', $sql);
		return $sql;
	}

	/* ------------------------------------------------------------------ */
	/* helpers                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Find the position of the closing parenthesis matching the opening
	 * parenthesis at $openPos, honouring single/double quoted strings.
	 * Returns -1 when not found.
	 */
	private static function findClosingParen($sql, $openPos){
		$len = strlen($sql);
		$depth = 0;
		$inSingle = false;
		$inDouble = false;
		for($i = $openPos; $i < $len; $i++){
			$ch = $sql[$i];
			if($inSingle){
				if($ch === "\\"){
					$i++;
				}
				elseif($ch === "'"){
					// '' is an escaped quote in SQL
					if($i + 1 < $len && $sql[$i + 1] === "'"){
						$i++;
					}
					else{
						$inSingle = false;
					}
				}
				continue;
			}
			if($inDouble){
				if($ch === '"'){
					$inDouble = false;
				}
				continue;
			}
			if($ch === "'"){
				$inSingle = true;
			}
			elseif($ch === '"'){
				$inDouble = true;
			}
			elseif($ch === '('){
				$depth++;
			}
			elseif($ch === ')'){
				$depth--;
				if($depth === 0){
					return $i;
				}
			}
		}
		return -1;
	}

	/**
	 * Split the inside of a function call by top-level commas.
	 * Returns array of argument strings (trimmed).
	 */
	private static function splitArgs($inner){
		$args = [];
		$depth = 0;
		$inSingle = false;
		$inDouble = false;
		$start = 0;
		$len = strlen($inner);
		for($i = 0; $i < $len; $i++){
			$ch = $inner[$i];
			if($inSingle){
				if($ch === "\\"){
					$i++;
				}
				elseif($ch === "'"){
					if($i + 1 < $len && $inner[$i + 1] === "'"){
						$i++;
					}
					else{
						$inSingle = false;
					}
				}
				continue;
			}
			if($inDouble){
				if($ch === '"'){
					$inDouble = false;
				}
				continue;
			}
			if($ch === "'"){
				$inSingle = true;
			}
			elseif($ch === '"'){
				$inDouble = true;
			}
			elseif($ch === '('){
				$depth++;
			}
			elseif($ch === ')'){
				$depth--;
			}
			elseif($ch === ',' && $depth === 0){
				$args[] = trim(substr($inner, $start, $i - $start));
				$start = $i + 1;
			}
		}
		$args[] = trim(substr($inner, $start));
		return $args;
	}

	/**
	 * Replace every occurrence of FUNC(...) with the result of $callback,
	 * scanning left to right and re-scanning the replacement so nested
	 * calls (e.g. IF inside IF) are fully expanded.
	 */
	private static function replaceFunction($sql, $funcName, $callback){
		$pattern = '/\b' . preg_quote($funcName, '/') . '\s*\(/i';
		$guard = 0;
		$scanFrom = 0;
		while($guard++ < 100){
			$tail = substr($sql, $scanFrom);
			if(!preg_match($pattern, $tail, $m, PREG_OFFSET_CAPTURE)){
				break;
			}
			$start = $scanFrom + $m[0][1];
			// Skip matches that sit inside a quoted string literal.
			if(self::isInsideQuote($sql, $start)){
				$scanFrom = $start + strlen($m[0][0]);
				continue;
			}
			$openPos = $start + strlen($m[0][0]) - 1; // position of '('
			$closePos = self::findClosingParen($sql, $openPos);
			if($closePos === -1){
				break;
			}
			$inner = substr($sql, $openPos + 1, $closePos - $openPos - 1);
			$replacement = $callback($inner);
			if($replacement === null){
				break;
			}
			$sql = substr($sql, 0, $start) . $replacement . substr($sql, $closePos + 1);
			// Rescan from the replacement start (replacement may contain nested calls).
			$scanFrom = $start;
		}
		return $sql;
	}

	/**
	 * True when $pos falls inside a single- or double-quoted string literal.
	 */
	private static function isInsideQuote($sql, $pos){
		$inSingle = false;
		$inDouble = false;
		for($i = 0; $i < $pos; $i++){
			$ch = $sql[$i];
			if($inSingle){
				if($ch === "\\"){
					$i++;
				}
				elseif($ch === "'"){
					if($i + 1 < $pos && $sql[$i + 1] === "'"){
						$i++;
					}
					else{
						$inSingle = false;
					}
				}
				continue;
			}
			if($inDouble){
				if($ch === '"'){
					$inDouble = false;
				}
				continue;
			}
			if($ch === "'"){
				$inSingle = true;
			}
			elseif($ch === '"'){
				$inDouble = true;
			}
		}
		return $inSingle || $inDouble;
	}

	/* ------------------------------------------------------------------ */
	/* individual rewriters                                                */
	/* ------------------------------------------------------------------ */

	private static function replaceBackticks($sql){
		// MySQL `identifier` -> PostgreSQL "identifier".
		// Backticks are not used inside string literals in this codebase.
		return str_replace('`', '"', $sql);
	}

	private static function replaceIsNull($sql){
		return self::replaceFunction($sql, 'ISNULL', function($inner){
			$inner = trim($inner);
			if($inner === ''){
				return null;
			}
			return '(' . $inner . ' IS NULL)';
		});
	}

	private static function replaceIf($sql){
		return self::replaceFunction($sql, 'IF', function($inner){
			$args = self::splitArgs($inner);
			if(count($args) !== 3){
				return null;
			}
			return '(CASE WHEN ' . $args[0] . ' THEN ' . $args[1] . ' ELSE ' . $args[2] . ' END)';
		});
	}

	private static function replaceIfNull($sql){
		return self::replaceFunction($sql, 'IFNULL', function($inner){
			$args = self::splitArgs($inner);
			if(count($args) !== 2){
				return null;
			}
			return 'COALESCE(' . $args[0] . ', ' . $args[1] . ')';
		});
	}

	private static function replaceRegexp($sql){
		// col REGEXP 'pattern' -> col ~ 'pattern'  (POSIX regex in PG)
		return preg_replace('/\bREGEXP\b/i', '~', $sql);
	}

	private static function replaceBinaryOrder($sql){
		// ORDER BY binary col -> ORDER BY col (MySQL binary collation hint)
		return preg_replace('/\bbinary\s+(?=[A-Za-z_][\w.]*)/i', '', $sql);
	}

	private static function replaceLimit($sql){
		// LIMIT offset, count -> LIMIT count OFFSET offset
		return preg_replace_callback(
			'/\bLIMIT\s+(\d+)\s*,\s*(\d+)/i',
			function($m){
				return 'LIMIT ' . $m[2] . ' OFFSET ' . $m[1];
			},
			$sql
		);
	}

	private static function replaceReplaceInto($sql){
		// REPLACE INTO tbl (cols) VALUES (vals)
		//   -> INSERT INTO tbl (cols) VALUES (vals)
		//      ON CONFLICT DO UPDATE SET col = EXCLUDED.col, ...
		// Tables using REPLACE in this codebase (useronline, visitors)
		// have a single-column primary key `ip`; use it as conflict target
		// when known, otherwise fall back to ON CONFLICT DO NOTHING.
		if(!preg_match('/^\s*REPLACE\s+INTO\s+([^\s(]+)\s*\((.*?)\)\s*VALUES\s*\(/is', $sql, $m)){
			return $sql;
		}
		$table = trim($m[1]);
		$colsRaw = trim($m[2]);
		$cols = array_map('trim', explode(',', $colsRaw));
		$setParts = [];
		foreach($cols as $col){
			$col = trim($col, " \t\n\r\0\x0B\"");
			if($col !== ''){
				$setParts[] = '"' . $col . '" = EXCLUDED."' . $col . '"';
			}
		}
		$insert = preg_replace('/^\s*REPLACE\s+INTO\s+/i', 'INSERT INTO ', $sql);
		if(in_array('ip', $cols, true) && count($cols) > 1){
			$insert .= ' ON CONFLICT ("ip") DO UPDATE SET ' . implode(', ', $setParts);
		}
		else{
			$insert .= ' ON CONFLICT DO NOTHING';
		}
		return $insert;
	}
}
