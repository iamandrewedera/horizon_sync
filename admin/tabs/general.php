<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Horizon_Sync_General_Tab {

	public function __construct() {
		add_action( 'admin_post_horizon_sync_manual_product_sync', array( $this, 'handle_manual_product_sync' ) );
		add_action( 'admin_post_horizon_sync_cancel_product_sync', array( $this, 'handle_cancel_product_sync' ) );
		add_action( 'admin_post_horizon_sync_manual_stock_sync', array( $this, 'handle_manual_stock_sync' ) );
		add_action( 'admin_post_horizon_sync_cancel_stock_sync', array( $this, 'handle_cancel_stock_sync' ) );
		// add_action( 'admin_post_horizon_sync_manual_order_sync', array( $this, 'handle_manual_order_sync' ) );
	}

	public function render_general_tab() {
		?>
		<style>
			.card{background:#fff;border:1px solid #ccd0d4;border-radius:4px;margin-top:20px;padding:20px;position:relative;max-width:600px}.last-sync{float:right;font-size:13px;font-weight:400;color:#646970;line-height:1.7}.last-sync code{font-size:12px;background:#f0f0f1;padding:2px 6px;border-radius:3px;vertical-align:middle}.dashicons-clock{color:#646970;font-size:16px;width:16px;height:16px;vertical-align:text-bottom;margin-right:4px}.sync-actions{margin-top:15px;min-height:40px}.sync-actions .description{margin-top:.5rem;display:block;clear:both}.sync-status.processing{display:block;padding:10px 15px;background-color:#f0f0f1;border:1px solid #dcdcde;border-radius:3px;color:#50575e;margin-bottom:5px}.sync-status .spinner{margin:0 8px 0 0;vertical-align:middle;float:left}.sync-status .status-text{vertical-align:middle;font-style:italic;margin-left:5px;display:inline-block}.sync-progress-bar-wrapper{background-color:#ddd;border-radius:5px;margin-top:8px;overflow:hidden;width:100%;height:12px;box-shadow:inset 0 1px 2px rgba(0,0,0,.1)}.sync-progress-bar{background-color:#0073aa;border-radius:5px;height:100%;transition:width .4s ease-in-out;box-shadow:inset 0 -1px 0 rgba(0,0,0,.15)}.sync-actions .button.delete{color:#b32d2e;border-color:#b32d2e;background:#f8f9f9;vertical-align:middle}.sync-actions .button.delete:hover,.sync-actions .button.delete:focus{background:#b32d2e;border-color:#b32d2e;color:#fff}.button:disabled,.button[disabled]{color:#a7aaad!important;border-color:#dcdcde!important;background:#f6f7f7!important;cursor:not-allowed;opacity:.7}.hidden{display:none}
		</style>
		<div class="wrap">
			<?php
			if ( isset( $_GET['sync_started'] ) ) {
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( ucfirst( $_GET['sync_started'] ) ) . ' sync has been started.</p></div>';
			} elseif ( isset( $_GET['sync_cancelled'] ) ) {
				echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html( ucfirst( $_GET['sync_cancelled'] ) ) . ' sync has been cancelled.</p></div>';
			}
			?>
			<h2>Manual Sync</h2>
			<p>Use the buttons below to manually trigger a sync. The sync will be processed in the background.</p>

			<!-- Product Sync Card -->
			<div class="card">
				<?php
				$is_processing       = get_option( 'horizon_sync_product_is_processing', 'no' ) === 'yes';
				$last_sync_timestamp = get_option( 'horizon_sync_product_last_sync' );
				?>
				<h2>
					<?php esc_html_e( 'Product Sync', 'horizon-sync' ); ?>
					<?php if ( $last_sync_timestamp ) : ?>
						<span class="description last-sync">
							<i class="dashicons dashicons-clock"></i>
							<?php printf( esc_html__( 'Last Sync: %s', 'horizon-sync' ), '<code>' . human_time_diff( $last_sync_timestamp ) . ' ago</code>' ); ?>
						</span>
					<?php endif; ?>
				</h2>
				<p><?php esc_html_e( 'Sync products from Horizon.', 'horizon-sync' ); ?></p>
				<div class="sync-actions">
					<?php if ( $is_processing ) : ?>
						<div class="sync-status processing">
							<span class="spinner is-active"></span>
							<?php
							$total      = (int) get_option( 'horizon_sync_product_total', 0 );
							$processed  = (int) get_option( 'horizon_sync_product_processed', 0 );
							$percentage = ( $total > 0 ) ? round( ( $processed / $total ) * 100 ) : 0;
							printf( '<span class="status-text">%s %d / %d (%d%%)</span>', esc_html__( 'Sync running...', 'horizon-sync' ), $processed, $total, $percentage );
							echo '<div class="sync-progress-bar-wrapper"><div class="sync-progress-bar" style="width: ' . max( 0, min( 100, $percentage ) ) . '%;"></div></div>';
							?>
						</div>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top: 10px;">
							<input type="hidden" name="action" value="horizon_sync_cancel_product_sync">
							<?php submit_button( __( 'Cancel Product Sync', 'horizon-sync' ), 'delete small', 'submit-cancel-product-sync', false ); ?>
						</form>
					<?php else : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="horizon_sync_manual_product_sync">
							<?php submit_button( __( 'Sync Products', 'horizon-sync' ), 'primary', 'submit-sync-products', false ); ?>
						</form>
					<?php endif; ?>
				</div>
			</div>

			<!-- Stock Sync Card -->
			<div class="card">
				<?php
				$is_stock_processing       = get_option( 'horizon_sync_stock_is_processing', 'no' ) === 'yes';
				$last_stock_sync_timestamp = get_option( 'horizon_sync_stock_last_sync' );
				?>
				<h2>
					<?php esc_html_e( 'Stock Sync', 'horizon-sync' ); ?>
					<?php if ( $last_stock_sync_timestamp ) : ?>
						<span class="description last-sync">
							<i class="dashicons dashicons-clock"></i>
							<?php printf( esc_html__( 'Last Sync: %s', 'horizon-sync' ), '<code>' . human_time_diff( $last_stock_sync_timestamp ) . ' ago</code>' ); ?>
						</span>
					<?php endif; ?>
				</h2>
				<p><?php esc_html_e( 'Sync stock levels from Horizon.', 'horizon-sync' ); ?></p>
				<div class="sync-actions">
					<?php if ( $is_stock_processing ) : ?>
						<div class="sync-status processing">
							<span class="spinner is-active"></span>
							<?php
							$total      = (int) get_option( 'horizon_sync_stock_total', 0 );
							$processed  = (int) get_option( 'horizon_sync_stock_processed', 0 );
							$percentage = ( $total > 0 ) ? round( ( $processed / $total ) * 100 ) : 0;
							printf( '<span class="status-text">%s %d / %d (%d%%)</span>', esc_html__( 'Sync running...', 'horizon-sync' ), $processed, $total, $percentage );
							echo '<div class="sync-progress-bar-wrapper"><div class="sync-progress-bar" style="width: ' . max( 0, min( 100, $percentage ) ) . '%;"></div></div>';
							?>
						</div>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top: 10px;">
							<input type="hidden" name="action" value="horizon_sync_cancel_stock_sync">
							<?php submit_button( __( 'Cancel Stock Sync', 'horizon-sync' ), 'delete small', 'submit-cancel-stock-sync', false ); ?>
						</form>
					<?php else : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="horizon_sync_manual_stock_sync">
							<?php submit_button( __( 'Sync Stock', 'horizon-sync' ), 'primary', 'submit-sync-stock', false ); ?>
						</form>
					<?php endif; ?>
				</div>
			</div>

			<!-- Order Sync Card -->
			<!-- <div class="card">
				<h2><?php esc_html_e( 'Order Sync', 'horizon-sync' ); ?></h2>
				<p><?php esc_html_e( 'Sync new orders to Horizon. This also runs automatically for every new order.', 'horizon-sync' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="horizon_sync_manual_order_sync">
					<?php submit_button( 'Sync Orders' ); ?>
				</form>
			</div> -->
		</div>
		<?php
	}

	public function handle_manual_product_sync() {
		$product_sync = new Horizon_Sync_Product_Sync();
		$product_sync->start_sync();
		wp_redirect( admin_url( 'admin.php?page=horizon_sync_settings&sync_started=product' ) );
		exit;
	}

	public function handle_cancel_product_sync() {
		$product_sync = new Horizon_Sync_Product_Sync();
		$product_sync->cancel_sync();
		wp_redirect( admin_url( 'admin.php?page=horizon_sync_settings&sync_cancelled=product' ) );
		exit;
	}

	public function handle_manual_stock_sync() {
		$stock_sync = new Horizon_Sync_Stock_Sync();
		$stock_sync->start_sync();
		wp_redirect( admin_url( 'admin.php?page=horizon_sync_settings&sync_started=stock' ) );
		exit;
	}

	public function handle_cancel_stock_sync() {
		$stock_sync = new Horizon_Sync_Stock_Sync();
		$stock_sync->cancel_sync();
		wp_redirect( admin_url( 'admin.php?page=horizon_sync_settings&sync_cancelled=stock' ) );
		exit;
	}

	// public function handle_manual_order_sync() {
	// as_enqueue_async_action( 'horizon_sync_daily_order_sync' );
	// wp_redirect( admin_url( 'admin.php?page=horizon_sync_settings&sync_started=orders' ) );
	// exit;
	// }
}
