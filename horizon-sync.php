<?php
/**
 * Plugin Name: Horizon Sync
 * Description: Horizon integration with WooCommerce
 * Author: Mash
 * Version: 1.0.0
 * Text Domain: horizon-sync
 */

defined( 'ABSPATH' ) || exit;

define( 'HORIZON_SYNC_BASE_PATH', plugin_dir_path( __FILE__ ) );
define( 'HORIZON_SYNC_VERSION', '1.0.0' );

/**
 * Simple logger class.
 */
if ( ! class_exists( 'WDM_Logger' ) ) {
	class WDM_Logger {
		private static $log_file;

		public static function init() {
			$log_dir = WP_CONTENT_DIR . '/logs';
			if ( ! file_exists( $log_dir ) ) {
				wp_mkdir_p( $log_dir );
			}
			self::$log_file = $log_dir . '/horizon_sync.log';
		}

		public static function log( $message, $level = 'INFO' ) {
			if ( ! self::$log_file ) {
				self::init();
			}

			if ( is_array( $message ) || is_object( $message ) ) {
				$message = print_r( $message, true );
			}

			$timestamp = current_time( 'mysql' );
			$log_entry = sprintf( "[%s] %s: %s\n", $timestamp, strtoupper( $level ), $message );

			if ( is_writable( dirname( self::$log_file ) ) ) {
				file_put_contents( self::$log_file, $log_entry, FILE_APPEND );
			}
		}
	}
}

/**
 * Main plugin class.
 */
class Horizon_Sync_Main {
	private static $instance = null;
	private $product_sync    = null;
	private $stock_sync      = null;
	private $orders_sync     = null;

	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function __construct() {
		WDM_Logger::init();

		register_activation_hook( __FILE__, array( $this, 'activate' ) );
		register_deactivation_hook( __FILE__, array( $this, 'deactivate' ) );

		// Initialize plugin on plugins_loaded
		add_action( 'plugins_loaded', array( $this, 'init' ), 20 );

		// Fallback for schedule setup
		add_action( 'admin_init', array( $this, 'maybe_setup_schedules' ) );

		add_filter( 'woocommerce_tax_round', 'custom_tax_round_up', 10, 2 );
		function custom_tax_round_up( $value ) {
			return round( $value, 3, PHP_ROUND_HALF_UP );
		}
	}

	public function init() {
		// Check dependencies
		if ( ! $this->check_dependencies() ) {
			return;
		}

		// Load files
		$this->load_files();

		// Initialize components and register hooks
		$this->init_components();
		$this->register_scheduled_actions();
	}

	private function check_dependencies() {
		$missing = array();

		if ( ! class_exists( 'WooCommerce' ) ) {
			$missing[] = 'WooCommerce';
		}

		if ( ! class_exists( 'ActionScheduler' ) ) {
			$missing[] = 'Action Scheduler';
		}

		if ( ! empty( $missing ) ) {
			add_action(
				'admin_notices',
				function () use ( $missing ) {
					echo '<div class="notice notice-error"><p>';
					printf(
						esc_html__( 'Horizon Sync requires: %s', 'horizon-sync' ),
						implode( ', ', $missing )
					);
					echo '</p></div>';
				}
			);
			return false;
		}

		return true;
	}

	private function load_files() {
		$files = array(
			'admin/class-horizon-sync-admin.php',
			'includes/class-horizon-sync-api.php',
			'includes/class-horizon-sync-product-sync.php',
			'includes/class-horizon-sync-stock-sync.php',
			'includes/class-horizon-sync-orders-sync.php',
		);

		foreach ( $files as $file ) {
			$path = HORIZON_SYNC_BASE_PATH . $file;
			if ( file_exists( $path ) ) {
				require_once $path;
			} else {
				WDM_Logger::log( "Missing file: {$file}", 'ERROR' );
			}
		}
	}

	private function init_components() {
		if ( class_exists( 'Horizon_Sync_Admin' ) ) {
			new Horizon_Sync_Admin();
		}

		if ( class_exists( 'Horizon_Sync_Product_Sync' ) ) {
			$this->product_sync = new Horizon_Sync_Product_Sync();
		}

		if ( class_exists( 'Horizon_Sync_Stock_Sync' ) ) {
			$this->stock_sync = new Horizon_Sync_Stock_Sync();
		}

		if ( class_exists( 'Horizon_Sync_Orders_Sync' ) ) {
			$this->orders_sync = new Horizon_Sync_Orders_Sync();
		}
	}

	private function register_scheduled_actions() {
		// Product sync daily, Stock sync hourly
		if ( isset( $this->product_sync ) ) {
			add_action( 'horizon_sync_daily_product_sync', array( $this->product_sync, 'start_sync' ) );
		}

		if ( isset( $this->stock_sync ) ) {
			add_action( 'horizon_sync_hourly_stock_sync', array( $this->stock_sync, 'start_sync' ) );
		}
	}

	public function activate() {
		WDM_Logger::log( 'Horizon Sync activation started.' );

		// Set flag if Action Scheduler isn't ready
		if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
			update_option( 'horizon_sync_needs_schedule_setup', true );
			WDM_Logger::log( 'Action Scheduler not ready. Schedules will be set up later.' );
			return;
		}

		$this->setup_schedules();
		WDM_Logger::log( 'Horizon Sync activated successfully.' );
	}

	private function setup_schedules() {
		// Clear existing schedules
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'horizon_sync_daily_product_sync' );
			as_unschedule_all_actions( 'horizon_sync_hourly_stock_sync' );
		}

		// Schedule daily product sync at midnight
		if ( ! as_next_scheduled_action( 'horizon_sync_daily_product_sync' ) ) {
			$daily_id = as_schedule_recurring_action(
				strtotime( 'tomorrow midnight' ),
				DAY_IN_SECONDS,
				'horizon_sync_daily_product_sync',
				array(),
				'horizon-sync'
			);
			WDM_Logger::log( "Daily product sync scheduled: {$daily_id}" );
		}

		// Schedule hourly stock sync
		if ( ! as_next_scheduled_action( 'horizon_sync_hourly_stock_sync' ) ) {
			$hourly_id = as_schedule_recurring_action(
				time() + HOUR_IN_SECONDS,
				HOUR_IN_SECONDS,
				'horizon_sync_hourly_stock_sync',
				array(),
				'horizon-sync'
			);
			WDM_Logger::log( "Hourly stock sync scheduled: {$hourly_id}" );
		}

		delete_option( 'horizon_sync_needs_schedule_setup' );
	}

	public function maybe_setup_schedules() {
		if ( get_option( 'horizon_sync_needs_schedule_setup' ) && function_exists( 'as_schedule_recurring_action' ) ) {
			$this->setup_schedules();
		}
	}

	public function deactivate() {
		WDM_Logger::log( 'Horizon Sync deactivation started.' );

		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'horizon_sync_daily_product_sync' );
			as_unschedule_all_actions( 'horizon_sync_hourly_stock_sync' );
			as_unschedule_all_actions( 'horizon_sync_process_product_batch' );
			as_unschedule_all_actions( 'horizon_sync_process_stock_batch' );
			as_unschedule_all_actions( 'horizon_sync_single_order_sync' );
		}

		WDM_Logger::log( 'Horizon Sync deactivated successfully.' );
	}
}

// Initialize the plugin
Horizon_Sync_Main::instance();
