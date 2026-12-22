<?php
/**
 * Removes the plugin's data when it is deleted from the Plugins screen (on every site of a network).
 *
 * Settings, the API key, temporary data and the background jobs are always removed. The links between orders and their
 * Mzyan invoices, and the ICE given by customers, are removed only if the merchant chose so in the settings: they are
 * part of the shop's accounting trail. The invoices themselves stay in Mzyan.
 *
 * On a network, the user accounts, and so the customers' ICE and client links stored with them, are shared by all the
 * sites: they are removed only if every site that used the plugin chose to remove all data.
 *
 * @package MzyanForWooCommerce
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Cleans the current site.
 *
 * @return string 'all' if the site's merchant chose to remove all data, 'kept' if the site used the plugin and keeps
 *                its data, '' if the plugin was never set up on the site.
 */
$mzyan_wc_clean_site = static function () {
	global $wpdb;

	$settings = get_option( 'woocommerce_mzyan_settings', false );
	$all_data = is_array( $settings ) && isset( $settings['delete_data_on_uninstall'] ) && 'yes' === $settings['delete_data_on_uninstall'];
	$used     = false !== $settings;
	foreach ( array( 'mzyan_wc_api_key', 'mzyan_wc_connection', 'mzyan_wc_connected_since' ) as $option ) {
		$used = $used || false !== get_option( $option, false );
	}

	$options = array( 'woocommerce_mzyan_settings', 'mzyan_wc_api_key', 'mzyan_wc_connection', 'mzyan_wc_meta', 'mzyan_wc_site_key', 'mzyan_wc_shared_client', 'mzyan_wc_connected_since', 'mzyan_wc_stock_status', 'mzyan_wc_stock_pass', 'mzyan_wc_version' );
	foreach ( $options as $option ) {
		delete_option( $option );
	}

	// Transients with a fixed name (also kept in a persistent object cache, which the query below does not reach).
	delete_transient( 'mzyan_wc_api_pause' );
	delete_transient( 'mzyan_wc_error_count' );

	// Whatever is left under the plugin's prefix: the fallback locks (mzyan_wc_lock_*), the transients whose names end
	// with an id (mzyan_wc_dl_*), and their expiry times.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup at uninstall; no WordPress API deletes options by prefix.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( 'mzyan_wc_' ) . '%',
			$wpdb->esc_like( '_transient_mzyan_wc_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_mzyan_wc_' ) . '%'
		)
	);

	// Only where Action Scheduler's tables exist (WooCommerce may never have run on a site of the network).
	if ( function_exists( 'as_unschedule_all_actions' ) && get_option( 'schema-ActionScheduler_StoreSchema' ) ) {
		as_unschedule_all_actions( '', array(), 'mzyan-for-woocommerce' );
	}

	if ( ! $all_data ) {
		return $used ? 'kept' : '';
	}

	// Products, and orders stored as posts (classic storage). delete_metadata() also clears their cache.
	foreach ( array( '_mzyan_wc_article', '_mzyan_wc_invoice', '_mzyan_wc_state', '_mzyan_wc_request', '_billing_mzyan_ice', '_wc_other/mzyan/ice' ) as $key ) {
		delete_metadata( 'post', 0, $key, '', true );
	}

	// Orders in WooCommerce's order tables (HPOS). WooCommerce may be inactive while the plugin is deleted, so its order
	// API cannot be relied on here.
	$table = $wpdb->prefix . 'wc_orders_meta';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup at uninstall; checks whether the HPOS table exists.
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup at uninstall, no WordPress API for this table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key IN (%s, %s, %s, %s, %s)', $table, '_mzyan_wc_invoice', '_mzyan_wc_state', '_mzyan_wc_request', '_billing_mzyan_ice', '_wc_other/mzyan/ice' ) );

		// The orders cached by WooCommerce (with a persistent object cache) still hold the deleted meta data.
		foreach ( array( 'orders', 'orders_data', 'orders_meta' ) as $group ) {
			if ( wp_cache_supports( 'flush_group' ) ) {
				wp_cache_flush_group( $group );
			} else {
				// WooCommerce keys a cache group by a prefix: without it, the group's entries are no longer found.
				wp_cache_delete( 'wc_' . $group . '_cache_prefix', $group );
			}
		}
	}

	return 'all';
};

if ( is_multisite() ) {
	$mzyan_wc_choices = array();
	$mzyan_wc_offset  = 0;
	do {
		$mzyan_wc_sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 100,
				'offset' => $mzyan_wc_offset,
			)
		);
		foreach ( $mzyan_wc_sites as $mzyan_wc_site ) {
			switch_to_blog( (int) $mzyan_wc_site );
			$mzyan_wc_choices[] = $mzyan_wc_clean_site();
			restore_current_blog();
		}
		$mzyan_wc_offset += 100;
		$mzyan_wc_more    = 100 === count( $mzyan_wc_sites );
	} while ( $mzyan_wc_more );

	// Accounts are shared by the sites of a network: one site's choice must not remove what another site keeps.
	$mzyan_wc_all_data = in_array( 'all', $mzyan_wc_choices, true ) && ! in_array( 'kept', $mzyan_wc_choices, true );
} else {
	$mzyan_wc_all_data = 'all' === $mzyan_wc_clean_site();
}

if ( $mzyan_wc_all_data ) {
	foreach ( array( '_mzyan_wc_client', 'billing_mzyan_ice', '_wc_other/mzyan/ice' ) as $mzyan_wc_key ) {
		delete_metadata( 'user', 0, $mzyan_wc_key, '', true );
	}
}
