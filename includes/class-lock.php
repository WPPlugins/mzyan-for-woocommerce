<?php
/**
 * Locks, so that two background jobs never work on the same order at once.
 *
 * @package MzyanForWooCommerce
 */

namespace Mzyan\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * A named lock held by the database: MySQL and MariaDB's GET_LOCK, which is atomic and released by the database
 * itself if PHP stops halfway. Where it is not available, an option row inserted atomically, which expires.
 */
final class Lock {

	const TTL = 600;

	/**
	 * Takes a lock without waiting.
	 *
	 * @param string $name Lock name (letters, digits, dashes).
	 * @return array{type: string, name: string}|null Null when someone else holds it.
	 */
	public static function acquire( $name ) {
		global $wpdb;

		$name = preg_replace( '/[^a-z0-9\-]/', '', strtolower( (string) $name ) );
		// GET_LOCK names are shared by every database of the server: keyed with the site's secret keys, the same for
		// all its processes, so that another site on a shared server cannot guess them and hold them.
		$db_name = substr( 'mzwc-' . hash_hmac( 'md5', $wpdb->prefix . DB_NAME, wp_salt() ) . '-' . $name, 0, 64 );

		if ( method_exists( $wpdb, 'send_reads_to_masters' ) ) {
			// Replicated databases (HyperDB, LudicrousDB): a lock, and what is read under it, come from the primary.
			$wpdb->send_reads_to_masters();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A lock must be asked of the database itself, never of a cache.
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $db_name ) );

		if ( '1' === (string) $got ) {
			return array(
				'type' => 'db',
				'name' => $db_name,
			);
		}

		if ( '0' === (string) $got ) {
			return null;
		}

		// GET_LOCK unavailable (another database engine): an option row, inserted only if absent.
		$option = 'mzyan_wc_lock_' . $name;
		$now    = time();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Expired locks are removed in the database, where the next insert checks.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value < %d", $option, $now ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- INSERT IGNORE is atomic, add_option() is not.
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %d, 'off')", $option, $now + self::TTL ) );

		if ( 1 !== (int) $inserted ) {
			return null;
		}

		return array(
			'type' => 'option',
			'name' => $option,
		);
	}

	/**
	 * Releases a lock.
	 *
	 * @param array{type: string, name: string}|null $lock Lock from acquire().
	 * @return void
	 */
	public static function release( $lock ) {
		global $wpdb;

		if ( ! is_array( $lock ) ) {
			return;
		}

		if ( 'db' === $lock['type'] ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See acquire().
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock['name'] ) );
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- See acquire().
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s", $lock['name'] ) );
	}
}
