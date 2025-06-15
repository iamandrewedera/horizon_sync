<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Horizon_Sync_Orders_Sync {
	/**
	 * Default Horizon client ID to use for all orders
	 */
	const HORIZON_CLIENT_ID = '0850';

	public function __construct() {
		add_action( 'woocommerce_thankyou', array( $this, 'sync_order_on_thankyou' ), 10, 1 );
		// add_action( 'horizon_sync_daily_order_sync', array( $this, 'sync_orders' ) );
		add_action( 'horizon_sync_single_order_sync', array( $this, 'sync_single_order' ), 10, 1 );
		add_action( 'admin_init', array( $this, 'handle_manual_order_sync' ) );
	}

	/**
	 * Handle manual order sync via GET request
	 * URL: /wp-admin/admin.php?action=horizon_sync_order&order_id=123&force=1
	 */
	public function handle_manual_order_sync() {
		if ( ! isset( $_GET['action'] ) || 'horizon_sync_order' !== $_GET['action'] ) {
			return;
		}

		// Verify user has permission
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( __( 'You do not have permission to perform this action.', 'horizon-sync' ) );
		}

		// Get order ID
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		if ( ! $order_id ) {
			wp_die( __( 'Invalid order ID.', 'horizon-sync' ) );
		}

		// Verify order exists
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wp_die( __( 'Order not found.', 'horizon-sync' ) );
		}

		// Clear any existing sync ID if force resync is requested
		if ( isset( $_GET['force'] ) && '1' === $_GET['force'] ) {
			$order->delete_meta_data( '_horizon_sync_id' );
			$order->save();
			WDM_Logger::log( "Order Sync: Force resync requested for order #{$order_id}. Cleared existing sync ID." );
		}

		$this->sync_single_order( array( 'order_id' => $order_id ) );

		// Redirect back to order page with success message
		$redirect_url = add_query_arg(
			array(
				'post'                => $order_id,
				'action'              => 'edit',
				'horizon_sync_result' => 'triggered',
			),
			admin_url( 'post.php' )
		);

		wp_safe_redirect( $redirect_url );
		exit;
	}

	public function sync_order_on_thankyou( $order_id ) {
		$batch_args = array( 'order_id' => $order_id );
		as_enqueue_async_action( 'horizon_sync_single_order_sync', array( 'args' => $batch_args ) );
	}

	public function sync_orders() {
		WDM_Logger::log( 'Daily order sync started.' );
		$orders = wc_get_orders(
			array(
				'limit'  => -1,
				'status' => 'processing', // Or any other status you want to sync
			)
		);

		foreach ( $orders as $order ) {
			// Avoid re-syncing orders that are already synced
			if ( ! $order->get_meta( '_horizon_sync_id' ) ) {
				$this->sync_single_order( $order->get_id() );
			}
		}
		WDM_Logger::log( 'Daily order sync finished.' );
	}

	public function sync_single_order( $args ) {
		// WDM_Logger::log( "Order Sync Args: " . print_r( $args, true ) );

		$order_id = $args['order_id'];

		// Lock this order to prevent duplicate processing
		if ( get_transient( 'horizon_syncing_order_' . $order_id ) ) {
			WDM_Logger::log( "Order Sync: Order #{$order_id} is already being synced. Aborting." );
			return;
		}
		set_transient( 'horizon_syncing_order_' . $order_id, true, MINUTE_IN_SECONDS * 5 );

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			WDM_Logger::log( "Order Sync: ERROR - Could not retrieve order object for order ID #{$order_id}." );
			delete_transient( 'horizon_syncing_order_' . $order_id );
			return;
		}

		// Only sync orders with 'processing' status
		if ( 'processing' !== $order->get_status() ) {
			WDM_Logger::log( "Order Sync: Order #{$order_id} status is '{$order->get_status()}', not 'processing'. Skipping." );
			delete_transient( 'horizon_syncing_order_' . $order_id );
			return;
		}

		// Check if the order has already been synced
		if ( $order->get_meta( '_horizon_sync_id' ) ) {
			WDM_Logger::log( "Order Sync: Order #{$order_id} has already been synced. Skipping." );
			delete_transient( 'horizon_syncing_order_' . $order_id ); // Unlock
			return;
		}

		WDM_Logger::log( "Order Sync: Processing order #{$order_id}." );

		// Always use the fixed Horizon client ID
		$horizon_client_id = self::HORIZON_CLIENT_ID;
		// $is_guest_order    = false; // Not needed anymore but kept for reference

		/*
		// OLD CODE: Dynamic client ID lookup/creation
		$user_id           = $order->get_user_id();
		$horizon_client_id = '';
		$is_guest_order    = ! $user_id;

		if ( $user_id ) {
			$horizon_client_id = get_user_meta( $user_id, '_horizon_client_id', true );
			if ( empty( $horizon_client_id ) ) {
				WDM_Logger::log( "Order Sync: Horizon client ID not found for user #{$user_id}. Attempting to create one." );
				$horizon_client_id = $this->create_horizon_customer( $user_id, $order );
			}
		} else {
			// Guest order
			WDM_Logger::log( "Order Sync: Processing guest order #{$order_id}. Attempting to create guest customer." );

			// Check if we already created a horizon client for this guest order
			$horizon_client_id = $order->get_meta( '_horizon_guest_client_id' );
			if ( empty( $horizon_client_id ) ) {
				$horizon_client_id = $this->create_horizon_customer( null, $order );
				if ( $horizon_client_id ) {
					// Store the client ID on the order for future reference
					$order->update_meta_data( '_horizon_guest_client_id', $horizon_client_id );
					$order->save();
				}
			}
		}

		if ( empty( $horizon_client_id ) ) {
			WDM_Logger::log( "Order Sync: ERROR - Could not retrieve or create a Horizon Client ID for order #{$order_id}. Aborting sync." );
			delete_transient( 'horizon_syncing_order_' . $order_id );
			return;
		}
		// END OLD CODE
		*/

		$api            = new Horizon_Sync_API();
		$line_items_xml = '';
		foreach ( $order->get_items() as $item ) {
			if ( ! $item->is_type( 'line_item' ) ) {
				continue;
			}
			$product_id         = $item->get_product_id();
			$product            = wc_get_product( $product_id );
			$product            = $item->get_product();
			$horizon_product_id = get_post_meta( $product->get_id(), '_horizon_product_id', true );

			if ( ! $horizon_product_id ) {
				WDM_Logger::log( "Order Sync: ERROR - Horizon Product ID not found for product SKU {$product->get_sku()} in order #{$order_id}. Skipping line item." );
				continue;
			}

			// Calculate unit price including tax
			$unit_price_with_tax = ( $item->get_total() + $item->get_total_tax() ) / $item->get_quantity();
			$unit_price = ( $item->get_total() / $item->get_quantity() );

			$line_items_xml .= "
                <row>
                    <RN_VEIDS>0</RN_VEIDS>
                    <PK_NOM>{$horizon_product_id}</PK_NOM>
                    <DAUDZ>{$item->get_quantity()}</DAUDZ>
                    <FCENA>{$unit_price}</FCENA>
					<ATLAIDE>0</ATLAIDE>
                </row>";
		}

		// Add shipping fee if available
		$shipping_total = $order->get_shipping_total();
		$shipping_tax   = $order->get_shipping_tax();
		if ( $shipping_total > 0 ) {
			$shipping_method_title   = $order->get_shipping_method();
			$shipping_total_with_tax = $shipping_total + $shipping_tax;
			$line_items_xml         .= "
				<row>
					<RN_VEIDS>2</RN_VEIDS>
					<PK_NOM>6</PK_NOM>
					<KODS>tra</KODS>
					<BAR_KODS>tra</BAR_KODS>
					<KAT_KODS>tra</KAT_KODS>
					<NOSAUK>{$shipping_method_title}</NOSAUK>
					<SUMMA>{$shipping_total}</SUMMA>
				</row>";
		}

		$order_date = $order->get_date_created()->format( 'Y-m-d' );

		$address = $order->get_address( 'shipping' );

		if ( empty( $address['address_1'] ) && empty( $address['city'] ) ) {
			$address = $order->get_address( 'billing' );
		}

		$address_string = implode(
			', ',
			array_filter(
				array(
					$address['address_1'],
					$address['address_2'],
					$address['city'],
					$address['state'],
					$address['postcode'],
					$address['country'],
				)
			)
		);

		$xml_string = "<?xml version=\"1.0\" encoding=\"UTF-8\" standalone=\"no\"?>
        <resource>
            <docType>PIEPRw</docType>
            <entity>
                <PK_KLIENTS>
                    <href>/rest/TDdmCustomer/{$horizon_client_id}</href>
                </PK_KLIENTS>
                <PK_NOL>
                    <href>/rest/TNdmNol/1384</href>
                </PK_NOL>
                <DAT_DOK>{$order_date}</DAT_DOK>
                <PK_VAL>
                    <href>/rest/TsdmValName/3</href>
                </PK_VAL>
                <NUMURS>{$order_id}</NUMURS>
                <LgPiepRows>{$line_items_xml}</LgPiepRows>
				<ADRESE>{$address_string}</ADRESE>
            </entity>
        </resource>";

		$response_json = $api->send_request( 'rest/TLgPiepDBL/', 'POST', $xml_string, 'application/xml;charset=UTF-8' );

		if ( ! is_wp_error( $response_json ) && ! empty( $response_json ) ) {
			if ( isset( $response_json['link']['href'] ) ) {
				$href            = (string) $response_json['link']['href'];
				$horizon_sale_id = basename( $href );
				if ( is_numeric( $horizon_sale_id ) ) {
					$order->update_meta_data( '_horizon_sync_id', $horizon_sale_id );
					$order->add_order_note( 'Order synced with Horizon. Sync ID: ' . $horizon_sale_id );
					// OLD CODE: $customer_type = $is_guest_order ? 'guest' : 'registered';
					// OLD CODE: $order->add_order_note( "Order synced with Horizon ({$customer_type} customer). Sync ID: " . $horizon_sale_id );
					$order->save();
					WDM_Logger::log( "Order #{$order_id} synced successfully. Sync ID: {$horizon_sale_id}" );
				}
			} else {
				WDM_Logger::log( "Order Sync: ERROR - Could not find link->href in JSON response for order #{$order_id}. Response: " . $response_json );
			}
		} else {
			$error_message = is_wp_error( $response_json ) ? $response_json->get_error_message() : 'Empty or invalid response from API.';
			WDM_Logger::log( "Order Sync: ERROR - Failed to sync order #{$order_id}. Reason: " . $error_message );
		}

		delete_transient( 'horizon_syncing_order_' . $order_id );
	}

	/*
	// OLD CODE: Customer creation method - no longer needed as we use fixed client ID
	private function create_horizon_customer( $user_id, $order ) {
		$api = new Horizon_Sync_API();
		// Get the legal/natural person field value from the order
		$legal_or_natural_person = $order->get_meta( 'legal_or_natural_person' );
		$is_legal                = ( 'Legal person' === $legal_or_natural_person );

		$is_guest = is_null( $user_id );

		$doc_type = $is_legal ? 'KKLNw' : 'KKLNw';
		$tips     = $is_legal ? 3 : 6;
		$nosauk   = $is_legal ? $order->get_billing_company() : $order->get_formatted_billing_full_name();

		$kods = $is_guest ? $order->get_id() : $user_id;

		$xml_string = "<?xml version=\"1.0\" encoding=\"UTF-8\" standalone=\"no\"?>
        <resource>
            <docType>{$doc_type}</docType>
            <entity>
                <TIPS>{$tips}</TIPS>
                <VARDS>{$order->get_billing_first_name()}</VARDS>
                <UZVARDS>{$order->get_billing_last_name()}</UZVARDS>
                <NOSAUK>{$nosauk}</NOSAUK>
                <KODS>{$kods}</KODS>
                <MOBTEL>{$order->get_billing_phone()}</MOBTEL>
            </entity>
        </resource>";

		$response_json = $api->send_request( 'rest/TDdmCustomer/', 'POST', $xml_string, 'application/xml;charset=UTF-8' );

		if ( ! is_wp_error( $response_json ) && ! empty( $response_json ) ) {
			if ( isset( $response_json['link']['href'] ) ) {
				$href      = (string) $response_json['link']['href'];
				$client_id = basename( $href );
				if ( is_numeric( $client_id ) ) {
					if ( $is_guest ) {
						WDM_Logger::log( "Order Sync: Successfully created Horizon guest client for order #{$order->get_id()}. Client ID: {$client_id}" );
					} else {
						update_user_meta( $user_id, '_horizon_client_id', $client_id );
						WDM_Logger::log( "Order Sync: Successfully created Horizon client for user #{$user_id}. Client ID: {$client_id}" );
					}
					return $client_id;
				}
			} else {
				WDM_Logger::log( 'Order Sync: ERROR - Could not find link->href in JSON response for ' . ( $is_guest ? "guest order #{$order->get_id()}" : "user #{$user_id}" ) . '. Response: ' . $response_json );
			}
		} else {
			$error_message = is_wp_error( $response_json ) ? $response_json->get_error_message() : 'Empty or invalid response from API.';
			WDM_Logger::log( 'Order Sync: ERROR - Failed to create Horizon client for ' . ( $is_guest ? "guest order #{$order->get_id()}" : "user #{$user_id}" ) . '. Reason: ' . $error_message );
		}

		return false;
	}
	// END OLD CODE
	*/
}
