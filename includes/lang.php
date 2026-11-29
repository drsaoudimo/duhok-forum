<?php
/**
 * Duhok Forum 3.0 - UI language (Arabic / French)
 * @copyright 2026 Mohammed Saud - All Rights Reserved.
 *
 * Usage: df_lang('menu_home')  — returns the string for the active language.
 * Selection: cookie df_lang = ar|fr (switcher in the header).
 */

function df_lang_code(){
	static $code = null;
	if( $code !== null ){
		return $code;
	}
	// ?lang=fr | ?lang=ar switches and saves cookie
	if( isset($_GET['lang']) ){
		$g = strtolower(trim($_GET['lang']));
		if( $g === 'fr' || $g === 'ar' ){
			df_lang_set($g);
		}
	}
	$c = isset($_COOKIE['df_lang']) ? strtolower(trim($_COOKIE['df_lang'])) : '';
	if( $c !== 'fr' && $c !== 'ar' ){
		// Prefer browser language on first visit
		$al = isset($_SERVER['HTTP_ACCEPT_LANGUAGE']) ? strtolower($_SERVER['HTTP_ACCEPT_LANGUAGE']) : '';
		$c = (strpos($al, 'fr') === 0) ? 'fr' : 'ar';
	}
	$code = ($c === 'fr') ? 'fr' : 'ar';
	return $code;
}

function df_lang_is_rtl(){
	return df_lang_code() === 'ar';
}

function df_lang_set( $code ){
	$code = ($code === 'fr') ? 'fr' : 'ar';
	@setcookie('df_lang', $code, time() + 86400 * 365, '/');
	$_COOKIE['df_lang'] = $code;
}

function df_lang_strings(){
	static $strings = null;
	if( $strings !== null ){
		return $strings;
	}
	$code = df_lang_code();
	$file = __DIR__ . '/lang/' . $code . '.php';
	$strings = is_file($file) ? (require $file) : [];
	return $strings;
}

function df_lang( $key, $fallback = '' ){
	$s = df_lang_strings();
	if( isset($s[$key]) ){
		return $s[$key];
	}
	return ($fallback !== '') ? $fallback : $key;
}
