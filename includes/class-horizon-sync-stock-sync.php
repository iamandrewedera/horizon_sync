<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Horizon_Sync_Stock_Sync {

	const BATCH_SIZE = 100;

	public function __construct() {
		add_action( 'horizon_sync_process_stock_batch', array( $this, 'process_stock_batch' ), 10, 1 );
	}

	public function start_sync() {
		WDM_Logger::log( 'Stock sync initiated.' );

		$api      = new Horizon_Sync_API();
		$response = $api->send_request( 'rest/TNdmNomSar/query?columns=N.PK_NOM&filter=N.PRIORITY eq 99' );

		if ( is_wp_error( $response ) || ! isset( $response['collection']['metadata']['page']['count'] ) ) {
			WDM_Logger::log( 'Failed to get total product count for stock sync from Horizon.' );
			return;
		}

		$total_products = (int) $response['collection']['metadata']['page']['count'];

		update_option( 'horizon_sync_stock_total', $total_products );
		update_option( 'horizon_sync_stock_processed', 0 );
		update_option( 'horizon_sync_stock_is_processing', 'yes' );
		update_option( 'horizon_sync_stock_stop', 'no' );
		delete_option( 'horizon_sync_stock_last_item_href' );

		$batch_args = array( 'last_item_href' => null );

		as_enqueue_async_action( 'horizon_sync_process_stock_batch', array( 'args' => $batch_args ) );
	}

	public function process_stock_batch( $args ) {
		$last_item_href = $args['last_item_href'];

		$active_run_id = get_option( 'horizon_sync_stock_stop', false );

		if ( ! $active_run_id || 'yes' === $active_run_id ) {
			WDM_Logger::log( 'Stock sync was stopped manually.' );
			$this->finish_sync();
			return;
		}

		$api      = new Horizon_Sync_API();
		$endpoint = 'rest/TNdmNomSar/query?columns=N.PK_NOM,N.KODS,KBATL.DAUDZ&orderby=N.PK_NOM ASC&limit=' . self::BATCH_SIZE . '&filter=N.PRIORITY eq 99';

		if ( ! empty( $last_item_href ) ) {
			$endpoint .= ' and N.PK_NOM gt ' . $last_item_href;
		}

		$response = $api->send_request( $endpoint );

		if ( isset( $response['collection']['metadata']['page']['count'] ) && 0 === $response['collection']['metadata']['page']['count'] ) {
			WDM_Logger::log( 'Stock sync finished: No more products to process.' );
			$this->finish_sync();
			return;
		}

		if ( is_wp_error( $response ) || ! isset( $response['collection']['row'] ) ) {
			WDM_Logger::log( 'Failed to fetch stock batch from Horizon. Error: ' . ( is_wp_error( $response ) ? $response->get_error_message() : 'Unknown error ' . print_r( $response, true ) ) );
			$this->finish_sync();
			return;
		}

		$products_in_batch = $response['collection']['row'];
		$batch_count       = count( $products_in_batch );

		if ( 0 === $batch_count ) {
			WDM_Logger::log( 'Stock sync finished: No more products to process.' );
			$this->finish_sync();
			return;
		}

		$updated_count = 0;
		$skipped_count = 0;

		foreach ( $products_in_batch as $product_data ) {
			$sku = $product_data['N']['KODS'] ?? null;

			if ( ! $sku ) {
				WDM_Logger::log( 'Stock Sync: No SKU found. Skipping.' );
				++$skipped_count;
				continue;
			}

			$stock          = 0;
			$stock_response = $api->send_request( 'rest/TNdmNatlSL/query?columns=N.KODS,N.NOSAUK,VOL.DAUDZ&filter=N.Kods eq ' . $sku . ' and NOL.KODS eq 003' );

			if ( is_wp_error( $stock_response ) ) {
				WDM_Logger::log( "Stock Sync: Failed to get stock for SKU {$sku}: " . $stock_response->get_error_message() );
				++$skipped_count;
				continue;
			} elseif ( isset( $stock_response['collection']['row'][0]['N']['VOL']['DAUDZ'] ) ) {
				$stock = (int) $stock_response['collection']['row'][0]['N']['VOL']['DAUDZ'];
			} else {
				// WDM_Logger::log( "Stock Sync: No stock data found for SKU {$sku}" );
				// Continue with stock = 0
			}

			$product_id = wc_get_product_id_by_sku( $sku );
			if ( $product_id ) {
				$product = wc_get_product( $product_id );
				if ( $product ) {
					$stock = floor( $stock );

					// Check if stock actually changed
					$current_stock  = (int) $product->get_stock_quantity();
					$current_status = $product->get_stock_status();
					$new_status     = $stock > 0 ? 'instock' : 'outofstock';

					if ( $current_stock != $stock || $current_status !== $new_status ) {
						$product->set_stock_quantity( $stock );
						$product->set_stock_status( $new_status );
						$product->set_manage_stock( true );
						$product->save();
						++$updated_count;
						WDM_Logger::log( "Stock sync: Updated stock for SKU {$sku} (Product ID: {$product_id}) from {$current_stock} to {$stock}." );
					} else {
						++$skipped_count;
						// WDM_Logger::log( "Stock sync: No change needed for SKU {$sku} (current: {$current_stock}, new: {$stock})." );
					}
				} else {
					WDM_Logger::log( "Stock Sync: Product object not found for SKU {$sku}. Skipping." );
					++$skipped_count;
				}
			} else {
				WDM_Logger::log( "Stock Sync: Product ID not found for SKU {$sku}. Skipping." );
				++$skipped_count;
			}
		}

		WDM_Logger::log( "Stock sync batch completed: {$updated_count} updated, {$skipped_count} skipped/unchanged out of {$batch_count} products." );

		$processed_count  = (int) get_option( 'horizon_sync_stock_processed', 0 );
		$processed_count += $batch_count;
		update_option( 'horizon_sync_stock_processed', $processed_count );

		$new_last_item_href = end( $products_in_batch )['N']['PK_NOM']['href'];
		update_option( 'horizon_sync_stock_last_item_href', $new_last_item_href );

		$total_products = (int) get_option( 'horizon_sync_stock_total', 0 );

		if ( $processed_count >= $total_products ) {
			WDM_Logger::log( 'Stock sync finished: Last batch processed.' );
			$this->finish_sync();
		} else {
			// Schedule next batch
			$batch_args = array( 'last_item_href' => $new_last_item_href );
			as_enqueue_async_action( 'horizon_sync_process_stock_batch', array( 'args' => $batch_args ) );
		}
	}

	public function cancel_sync() {
		WDM_Logger::log( 'Cancelling stock sync.' );
		update_option( 'horizon_sync_stock_stop', 'yes' );
		as_unschedule_all_actions( 'horizon_sync_process_stock_batch' );
		$this->cleanup_options();
	}

	private function finish_sync() {
		WDM_Logger::log( 'Finishing stock sync.' );
		update_option( 'horizon_sync_stock_last_sync', time() );
		$this->cleanup_options();
	}

	private function cleanup_options() {
		delete_option( 'horizon_sync_stock_is_processing' );
		delete_option( 'horizon_sync_stock_stop' );
		delete_option( 'horizon_sync_stock_total' );
		delete_option( 'horizon_sync_stock_processed' );
		delete_option( 'horizon_sync_stock_last_item_href' );
	}
}
