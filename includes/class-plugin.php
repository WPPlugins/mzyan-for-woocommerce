<?php
/**
 * Start-up.
 *
 * @package MzyanForWooCommerce
 */

namespace Mzyan\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Starts the plugin once WooCommerce is there, in a version it supports.
 */
final class Plugin {

	const MIN_WC = '11.2';

	/**
	 * Version whose start-up work is done (autoloaded, so reading it costs no query).
	 */
	const OPTION_VERSION = 'mzyan_wc_version';

	/**
	 * Background job that queues again the orders left waiting.
	 */
	const RESUME_HOOK = 'mzyan_wc_resume';

	const RESUME_BATCH = 100;

	/**
	 * On plugins_loaded.
	 *
	 * @return void
	 */
	public static function boot() {
		if ( ! class_exists( 'WooCommerce' ) || ! defined( 'WC_VERSION' ) || version_compare( WC_VERSION, self::MIN_WC, '<' ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'requirements_notice' ) );
			return;
		}

		add_filter( 'woocommerce_integrations', array( __CLASS__, 'add_integration' ) );
		// After Action Scheduler is ready (it starts on init, priority 1).
		add_action( 'init', array( __CLASS__, 'check_version' ), 20 );
		add_action( self::RESUME_HOOK, array( __CLASS__, 'resume' ) );
		add_action( Admin::BULK_HOOK, array( Admin::class, 'bulk_invoice_job' ) );

		Order_Sync::register();
		Stock_Sync::register();
		Checkout_Fields::register();
		My_Account::register();
		Privacy::register();

		if ( is_admin() ) {
			Admin::register();
		}
	}

	/**
	 * Registers the settings screen.
	 *
	 * @param array<int, string> $integrations Integration classes.
	 * @return array<int, string>
	 */
	public static function add_integration( $integrations ) {
		$integrations[] = Integration::class;

		return $integrations;
	}

	/**
	 * Says why the plugin is not running: on the Plugins screen and WooCommerce's screens only.
	 *
	 * @return void
	 */
	public static function requirements_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$here   = $screen && ( 'plugins' === $screen->id || ( function_exists( 'wc_get_screen_ids' ) && in_array( $screen->id, wc_get_screen_ids(), true ) ) );
		if ( ! $here ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %s: minimum WooCommerce version. */
					__( 'Mzyan for WooCommerce needs WooCommerce %s or later, installed and active.', 'mzyan-for-woocommerce' ),
					self::MIN_WC
				)
			)
		);
	}

	/**
	 * First request after an activation or an update (the activation hook does not run on updates): the orders left
	 * waiting are queued again, in the background.
	 *
	 * @return void
	 */
	public static function check_version() {
		if ( MZYAN_WC_VERSION === get_option( self::OPTION_VERSION ) || ! self::scheduler_ready() ) {
			return;
		}

		if ( Account::is_connected() ) {
			self::schedule_resume();
		}

		update_option( self::OPTION_VERSION, MZYAN_WC_VERSION, true );
	}

	/**
	 * Whether Action Scheduler can take jobs now.
	 *
	 * @return bool
	 */
	public static function scheduler_ready() {
		return function_exists( 'as_enqueue_async_action' ) && class_exists( 'ActionScheduler' ) && \ActionScheduler::is_initialized();
	}

	/**
	 * Queues (once) the background job that queues again the orders left waiting: after an activation or an update,
	 * a new connection, a key accepted again, a site confirmed as the live one.
	 *
	 * @return void
	 */
	public static function schedule_resume() {
		if ( self::scheduler_ready() ) {
			as_enqueue_async_action( self::RESUME_HOOK, array(), Order_Sync::GROUP, true );
		}
	}

	/**
	 * Queues again the orders waiting to be sent (queued, or to try again without a planned retry), 100 at a time, from
	 * the last batch to the first: orders that leave the list meanwhile (their job ran) only move later ones into
	 * batches already done.
	 *
	 * @param int $page Batch to do; 0 to start from the last one.
	 * @return void
	 */
	public static function resume( $page = 0 ) {
		if ( ! Account::is_connected() || Account::site_moved() || '' !== Account::auth_problem() ) {
			return; // Fixing what stops the syncs schedules this job again.
		}

		$page = (int) $page;
		// The short form of a meta query: the classic order storage ignores a 'meta_query' given to wc_get_orders().
		$query = array(
			'type'         => 'shop_order',
			'limit'        => self::RESUME_BATCH,
			'page'         => max( 1, $page ),
			'paginate'     => true,
			'return'       => 'ids',
			'orderby'      => 'ID',
			'order'        => 'ASC',
			'meta_key'     => Order_State::META_STATE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Background job, rare.
			'meta_value'   => array( Order_State::QUEUED, Order_State::RETRY ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Background job, rare.
			'meta_compare' => 'IN',
		);

		$found = wc_get_orders( $query );

		if ( $page < 1 ) {
			// First run: start from the last batch.
			$page = is_object( $found ) && isset( $found->max_num_pages ) ? max( 1, (int) $found->max_num_pages ) : 1;
			if ( $page > 1 ) {
				$query['page'] = $page;
				$found         = wc_get_orders( $query );
			}
		}

		$ids = is_object( $found ) && isset( $found->orders ) ? (array) $found->orders : array();
		foreach ( $ids as $order_id ) {
			// An order to try again whose retry is still planned keeps it: queued anew, its attempts would start from
			// zero at every new connection (every 6 hours), and a lasting failure would never stop.
			$order = wc_get_order( (int) $order_id );
			if ( $order instanceof \WC_Order && Order_State::RETRY === Order_State::get( $order )['state'] && as_has_scheduled_action( Order_Sync::HOOK, array( 'order_id' => (int) $order_id ), Order_Sync::GROUP ) ) {
				continue;
			}
			Order_Sync::queue( (int) $order_id );
		}

		if ( $page > 1 && self::scheduler_ready() ) {
			as_enqueue_async_action( self::RESUME_HOOK, array( 'page' => $page - 1 ), Order_Sync::GROUP, true );
		}
	}

	/**
	 * On activation (of this site, or of every site of the network): nothing is sent anywhere. The next request
	 * queues again, in the background, the orders that a deactivation left waiting.
	 *
	 * @param bool $network_wide Activated for the whole network.
	 * @return void
	 */
	public static function activate( $network_wide = false ) {
		self::each_site(
			(bool) $network_wide,
			static function () {
				delete_option( self::OPTION_VERSION );
			}
		);
	}

	/**
	 * On deactivation (of this site, or of every site of the network): the plugin's background jobs are removed;
	 * data is kept.
	 *
	 * @param bool $network_wide Deactivated for the whole network.
	 * @return void
	 */
	public static function deactivate( $network_wide = false ) {
		$network_wide = (bool) $network_wide;
		self::each_site(
			$network_wide,
			static function () use ( $network_wide ) {
				// A site that also activated the plugin itself keeps it running after a network deactivation. For the
				// deactivation of one site, WordPress runs this hook before updating its list: the test is network only.
				if ( $network_wide && in_array( plugin_basename( MZYAN_WC_FILE ), (array) get_option( 'active_plugins', array() ), true ) ) {
					return;
				}

				// Only where Action Scheduler's tables exist (WooCommerce may never have run on a site of the network).
				if ( function_exists( 'as_unschedule_all_actions' ) && get_option( 'schema-ActionScheduler_StoreSchema' ) ) {
					as_unschedule_all_actions( '', array(), Order_Sync::GROUP );
				}
			}
		);
	}

	/**
	 * Runs some work on this site, or on every site of the network, 100 sites at a time.
	 *
	 * @param bool     $network_wide Every site of the network.
	 * @param callable $work         Work.
	 * @return void
	 */
	private static function each_site( $network_wide, callable $work ) {
		if ( ! $network_wide || ! is_multisite() ) {
			$work();
			return;
		}

		$offset = 0;
		do {
			$sites = get_sites(
				array(
					'fields'     => 'ids',
					'number'     => 100,
					'offset'     => $offset,
					'network_id' => get_current_network_id(),
				)
			);
			foreach ( $sites as $site_id ) {
				switch_to_blog( (int) $site_id );
				$work();
				restore_current_blog();
			}
			$offset += 100;
			$more    = 100 === count( $sites );
		} while ( $more );
	}
}
