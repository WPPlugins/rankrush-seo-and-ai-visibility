<?php
/**
 * Per-request state a module carries from one hook to the next: a value read
 * before an edit and compared after it, an Application Password noted when
 * WordPress accepted it. One store instead of globals, keyed "<module>.<what>"
 * so modules never share a key.
 *
 *   rankrush_state( 'changes.app' )          read ('' / 0 / array() defaults are the caller's: null when unset)
 *   rankrush_state( 'changes.app', 'Name' )  write, returns the value
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * @param string $key   "<module>.<what>".
 * @param mixed  $value When given, the new value.
 * @return mixed The value, null when it was never set.
 */
function rankrush_state( $key, $value = null ) {
	static $state = array();
	if ( func_num_args() > 1 ) {
		$state[ $key ] = $value;
	}
	return array_key_exists( $key, $state ) ? $state[ $key ] : null;
}
