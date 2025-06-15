<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Horizon_Sync_Product_Sync {

	const PRODUCT_ENDPOINT = 'rest/TNdmNomSar/query?columns=N.PK_NOM,N.PK_PARENT,N.KODS,KBATL.DAUDZ,CEN.CENA,CEN.AKCIJA';
	const BATCH_SIZE       = 50;

	public function __construct() {
		add_action( 'horizon_sync_process_product_batch', array( $this, 'process_batch' ), 10, 1 );
	}

	public function start_sync() {
		WDM_Logger::log( 'Product sync initiated.' );

		$sync_run_id = time() . '_' . wp_rand( 1000, 9999 );
		update_option( 'horizon_sync_current_run_id', $sync_run_id );
		WDM_Logger::log( "Starting sync run: {$sync_run_id}" );

		$api      = new Horizon_Sync_API();
		$response = $api->send_request( 'rest/TNdmNomSar/query?columns=N.PK_NOM&filter=N.PRIORITY eq 99 and ISNULL(N.PK_PARENT)' ); // We add ISNULL(N.PK_PARENT) to only count parent products for our total.

		if ( is_wp_error( $response ) || ! isset( $response['collection']['metadata']['page']['count'] ) ) {
			WDM_Logger::log( 'Failed to get total product count from Horizon.' );
			return;
		}

		$total_products = (int) $response['collection']['metadata']['page']['count'];

		update_option( 'horizon_sync_product_total', $total_products );
		update_option( 'horizon_sync_product_processed', 0 );
		update_option( 'horizon_sync_product_is_processing', 'yes' );
		update_option( 'horizon_sync_product_stop', 'no' );
		delete_option( 'horizon_sync_product_last_item_href' );

		$batch_args = array( 'last_item_href' => null );

		as_enqueue_async_action( 'horizon_sync_process_product_batch', array( 'args' => $batch_args ) );
	}

	public function process_batch( $args ) {
		$last_item_href = $args['last_item_href'];

		$active_run_id = get_option( 'horizon_sync_product_stop', false );

		if ( ! $active_run_id || 'yes' === $active_run_id ) {
			WDM_Logger::log( 'Product sync was stopped manually.' );
			$this->finish_sync();
			return;
		}

		$api       = new Horizon_Sync_API();
		$endpoint  = self::PRODUCT_ENDPOINT . '&orderby=N.PK_NOM ASC&limit=' . self::BATCH_SIZE;
		$endpoint .= '&filter=N.PRIORITY eq 99 and ISNULL(N.PK_PARENT)'; // Web products only

		if ( ! empty( $last_item_href ) ) {
			$endpoint .= ' and N.PK_NOM gt ' . $last_item_href;
		}

		$response = $api->send_request( $endpoint );

		if ( is_wp_error( $response ) || ! isset( $response['collection']['row'] ) ) {
			WDM_Logger::log( 'Failed to fetch product batch from Horizon.' );
			$this->finish_sync();
			return;
		}

		$products_in_batch = $response['collection']['row'];
		$batch_count       = count( $products_in_batch );

		if ( 0 === $batch_count ) {
			WDM_Logger::log( 'Product sync finished: No more products to process.' );
			$this->finish_sync();
			return;
		}

		foreach ( $products_in_batch as $d ) {
			if ( isset( $d['N']['PK_NOM']['href'] ) ) {
				$stock_qty      = '';
				$stock_response = $api->send_request( 'rest/TNdmNatlSL/query?columns=N.KODS,N.NOSAUK,VOL.DAUDZ&filter=N.Kods eq ' . $d['N']['KODS'] . ' and NOL.KODS eq 003' );

				if ( is_wp_error( $stock_response ) ) {
					WDM_Logger::log( "Product Sync: Failed to get stock for SKU {$d['N']['KODS']}: " . $stock_response->get_error_message() );
				} elseif ( isset( $stock_response['collection']['row'][0]['N']['VOL']['DAUDZ'] ) ) {
					$stock_qty = (int) $stock_response['collection']['row'][0]['N']['VOL']['DAUDZ'];
					// WDM_Logger::log( "Product Sync: Stock for SKU {$d['N']['KODS']}: {$stock_qty}" );
				} else {
					// WDM_Logger::log( "Product Sync: No stock data found for SKU {$d['N']['KODS']}" );
				}

				$price_response = $api->send_request( 'rest/TdmNCenTabSar/query?limit=200&columns=N.PK_NOM,N.KODS,N.NOSAUK,CENA.CENA,CENA.AKCIJA,CENA.PK_CENVEID,CENA.NO_DAT,CENA.LIDZ_DAT,CENA.PRIORITATE,AKCENSTARP,LAST30CEN.CENA,CV.PVN_INCL,CV.KODS,CV.NOSAUK&filter=CV.STATUSS eq 1 AND CENA.N.KODS eq ' . $d['N']['KODS'] );

				$pricing = array(
					'regular_price' => 0,
					'sale_price'    => 0,
				);
				if ( is_wp_error( $price_response ) ) {
					WDM_Logger::log( "Product Sync: Failed to get price for SKU {$d['N']['KODS']}: " . $price_response->get_error_message() );
				} elseif ( isset( $price_response['collection']['metadata']['page']['count'] ) ) {
					$pricing = $this->extract_pricing_from_response( $price_response );
				} else {
					WDM_Logger::log( "Product Sync: No price data found for SKU {$d['N']['KODS']}" );
				}

				$attr = array(
					'price'      => $pricing['regular_price'],
					'sale_price' => $pricing['sale_price'],
					'stock'      => $stock_qty,
				);

				$product_arr = $this->get_product_data_from_rest_api( $d['N']['PK_NOM']['href'], $attr );
				if ( $product_arr ) {
					$this->create_or_update_product( $product_arr );
				}
			} else {
				WDM_Logger::log( "Product Sync: No data found for SKU {$d['N']['KODS']}. Skipping." );
			}
		}

		// Update progress
		$processed_count = (int) get_option( 'horizon_sync_product_processed', 0 ) + $batch_count;
		update_option( 'horizon_sync_product_processed', $processed_count );

		$new_last_item_href = end( $products_in_batch )['N']['PK_NOM']['href'];
		update_option( 'horizon_sync_product_last_item_href', $new_last_item_href );

		$total_products = (int) get_option( 'horizon_sync_product_total', 0 );

		if ( $processed_count >= $total_products ) {
			WDM_Logger::log( "Product sync finished: Processed {$processed_count} of {$total_products} products." );
			$this->finish_sync();
		} else {
			// Schedule next batch
			$batch_args = array( 'last_item_href' => $new_last_item_href );
			as_enqueue_async_action( 'horizon_sync_process_product_batch', array( 'args' => $batch_args ) );
		}
	}

	private function extract_pricing_from_response( $price_response ) {
		$regular_price = 0;
		$sale_price    = 0;
		$today         = date( 'Y-m-d' );

		if ( ! isset( $price_response['collection']['row'] ) ) {
			return array(
				'regular_price' => 0,
				'sale_price'    => 0,
			);
		}

		foreach ( $price_response['collection']['row'] as $row ) {
			if ( ! isset( $row['CENA']['CV']['NOSAUK'] ) || ! isset( $row['CENA']['CENA'] ) ) {
				continue;
			}

			$price_type  = $row['CENA']['CV']['NOSAUK'];
			$price_code  = $row['CENA']['CV']['KODS'] ?? '';
			$price_value = (float) $row['CENA']['CENA'];
			$lidz_dat    = $row['CENA']['LIDZ_DAT'] ?? '';

			// Look for regular price: "Internetveikala cena"
			if ( 'Internetveikala cena' === $price_type ) {
				$regular_price = $price_value;
			}

			// Look for sale price: "Internetveikala akcija" with code "Cena5.In.A"
			if ( 'Internetveikala akcija' === $price_type && 'Cena5.In.A' === $price_code ) {
				// Skip prices that have expired (LIDZ_DAT < today)
				if ( ! empty( $lidz_dat ) && $lidz_dat < $today ) {
					continue;
				}
				$sale_price = $price_value;
			}
		}

		return array(
			'regular_price' => $regular_price,
			'sale_price'    => $sale_price,
		);
	}

	private function get_product_data_from_rest_api( $rest_href, $attr = array() ) {
		$api     = new Horizon_Sync_API();
		$product = $api->send_request( $rest_href );

		if ( is_wp_error( $product ) || ! isset( $product['entity'] ) ) {
			return false;
		}

		$product_xml = $product['entity'];
		$rest_id     = str_replace( '/rest/TNdmNom/', '', $product_xml['PK_NOM']['href'] );

		$product_data = array(
			'rest_id'         => $rest_id,
			'name_lv'         => (string) $product_xml['NOSAUK'],
			'sku'             => (string) $product_xml['KODS'],
			'price'           => $attr['price'] ?? '',
			'sale_price'      => $attr['sale_price'] ?? '',
			'stock'           => $attr['stock'] ?? '',
			'weight'          => (float) ( $product_xml['BRUTO'] ?? '' ),
			'length'          => (float) ( $product_xml['GAR'] ?? '' ),
			'width'           => (float) ( $product_xml['PLAT'] ?? '' ),
			'height'          => (float) ( $product_xml['AUGST'] ?? '' ),
			'attributes'      => array(),
			'parcel_shipping' => 'no',
			// 'brand'           => '', TODO:
		);

		if ( isset( $product_xml['BLIpasibas']['row'] ) ) {
			foreach ( $product_xml['BLIpasibas']['row'] as $property ) {
				if ( isset( $property['NI_KODS'] ) ) {
					switch ( $property['NI_KODS'] ) {
						case 'P':
						case 'Piegade':
							$product_data['parcel_shipping'] = 'PK' === $property['VALUE'] ? 'yes' : 'no';
							break;
						case 'T':
						case 'Tilpums':
							$product_data['attributes']['Volume'] = (string) $property['VALUE'];
							break;
						case 'K':
						case 'Krasa':
							$product_data['attributes']['Color'] = (string) $property['VALUE'];
							break;
					}
				}
			}
		}

		// Handle brand separately using product_brand taxonomy
		/*
		TODO:
		if ( isset( $product_xml['PK_KLIENTS']['href'] ) ) {
			$brand_response = $api->send_request( $product_xml['PK_KLIENTS']['href'] );

			if ( ! is_wp_error( $brand_response ) && ! empty( $brand_response['entity']['NOSAUK'] ) ) {
				$product_data['brand'] = (string) $brand_response['entity']['NOSAUK'];
				// WDM_Logger::log( "Product Sync: Brand {$brand_response['entity']['NOSAUK']} for SKU {$product_data['sku']}." );
			}
		}
		*/

		/*
		* Get child products (variations)
		*/
		$child_endpoint = self::PRODUCT_ENDPOINT . '&filter=N.PK_PARENT eq ' . $rest_id;
		$child_response = $api->send_request( $child_endpoint );

		if ( ! is_wp_error( $child_response ) && ! empty( $child_response['collection']['row'] ) ) {
			$child_products = array();

			// Add the parent product itself as the first variation
			$child_products[] = $product_data;
			foreach ( $child_response['collection']['row'] as $c ) {
				if ( isset( $c['N']['PK_NOM']['href'] ) ) {
					$stock_qty      = '';
					$stock_response = $api->send_request( 'rest/TNdmNatlSL/query?columns=N.KODS,N.NOSAUK,VOL.DAUDZ&filter=N.Kods eq ' . $c['N']['KODS'] . ' and NOL.KODS eq 003' );

					if ( is_wp_error( $stock_response ) ) {
						WDM_Logger::log( "Product Sync: Failed to get stock for SKU {$c['N']['KODS']}: " . $stock_response->get_error_message() );
					} elseif ( isset( $stock_response['collection']['row'][0]['N']['VOL']['DAUDZ'] ) ) {
						$stock_qty = (int) $stock_response['collection']['row'][0]['N']['VOL']['DAUDZ'];
						// WDM_Logger::log( "Product Sync: Stock for SKU {$c['N']['KODS']}: {$stock_qty}" );
					} else {
						// WDM_Logger::log( "Product Sync: No stock data found for SKU {$c['N']['KODS']}" );
					}

					$price_response = $api->send_request( 'rest/TdmNCenTabSar/query?limit=200&columns=N.PK_NOM,N.KODS,N.NOSAUK,CENA.CENA,CENA.AKCIJA,CENA.PK_CENVEID,CENA.NO_DAT,CENA.LIDZ_DAT,CENA.PRIORITATE,AKCENSTARP,LAST30CEN.CENA,CV.PVN_INCL,CV.KODS,CV.NOSAUK&filter=CV.STATUSS eq 1 AND CENA.N.KODS eq ' . $c['N']['KODS'] );

					$pricing = array(
						'regular_price' => 0,
						'sale_price'    => 0,
					);
					if ( is_wp_error( $price_response ) ) {
						WDM_Logger::log( "Product Sync: Failed to get price for SKU {$c['N']['KODS']}: " . $price_response->get_error_message() );
					} elseif ( isset( $price_response['collection']['metadata']['page']['count'] ) ) {
						$pricing = $this->extract_pricing_from_response( $price_response );
					} else {
						WDM_Logger::log( "Product Sync: No price data found for SKU {$c['N']['KODS']}" );
					}

					$c_attr = array(
						'price'      => $pricing['regular_price'],
						'sale_price' => $pricing['sale_price'],
						'stock'      => $stock_qty,
					);

					$child_product_arr = $this->get_product_data_from_rest_api( $c['N']['PK_NOM']['href'], $c_attr );
					if ( $child_product_arr ) {
						// Remove brand from child products since it should only be on parent
						unset( $child_product_arr['brand'] );
						$child_products[] = $child_product_arr;
					}
				}
			}
			$product_data['child_products'] = $child_products;
		}

		return $product_data;
	}

	private function create_or_update_product( $product_data, $is_variation = false ) {
		$has_variations = isset( $product_data['child_products'] ) && ! empty( $product_data['child_products'] );
		$product_type   = $has_variations ? 'variable' : 'simple';

		// Only append '-p' to parent SKU if it's a variable product AND not a variation
		$product_sku = ( $has_variations && ! $is_variation ) ? $product_data['sku'] . '-p' : $product_data['sku'];

		$product_id     = wc_get_product_id_by_sku( $product_sku );
		$is_new_product = ! $product_id;

		// Handle product type changes - check if existing product has different type
		if ( ! $is_new_product ) {
			$existing_product = wc_get_product( $product_id );
			$existing_type    = $existing_product ? $existing_product->get_type() : 'simple';

			// If product type is changing, log it and handle accordingly
			if ( $existing_type !== $product_type ) {
				WDM_Logger::log( "Product Sync: Product type change detected for SKU {$product_sku}. Current: {$existing_type}, New: {$product_type}" );

				// For type changes, we need to be more careful with attribute handling
				if ( $existing_type === 'variable' && $product_type === 'simple' ) {
					// Variable product becoming simple - need to clean up variations
					$this->convert_variable_to_simple( $existing_product );
				} elseif ( $existing_type === 'simple' && $product_type === 'variable' ) {
					// Simple product becoming variable - need to delete and recreate
					wp_delete_post( $product_id, true );
					$product_id     = 0;
					$is_new_product = true;
					WDM_Logger::log( "Product Sync: Deleted simple product to recreate as variable for SKU {$product_sku}" );
				} elseif ( $existing_type === 'variation' && $product_type !== 'variation' ) {
					// Variation becoming main product - delete and recreate
					wp_delete_post( $product_id, true );
					$product_id     = 0;
					$is_new_product = true;
					WDM_Logger::log( "Product Sync: Deleted variation to recreate as {$product_type} product for SKU {$product_sku}" );
				} elseif ( $existing_type !== 'variation' && $product_type === 'variation' ) {
					// This shouldn't happen in normal flow since variations are handled separately
					WDM_Logger::log( "Product Sync: WARNING - Unexpected type change from {$existing_type} to variation for SKU {$product_sku}" );
					wp_delete_post( $product_id, true );
					$product_id     = 0;
					$is_new_product = true;
				}
			}
		}

		$product = $product_id ? wc_get_product( $product_id ) : ( 'variable' === $product_type ? new WC_Product_Variable() : new WC_Product_Simple() );

		$needs_update = false;

		// Only set name/title for new products
		if ( $is_new_product ) {
			$product->set_name( $product_data['name_lv'] );
			$product->set_sku( $product_sku );
			$needs_update = true;
			$type         = 'Created';
		} else {
			$type = 'Updated';
		}

		// ALWAYS check and correct term names, regardless of other changes
		$terms_corrected = $this->check_and_correct_terms( $product_data['attributes'] );
		if ( $terms_corrected ) {
			$needs_update = true;
		}

		if ( 'simple' === $product_type ) {
			// Check if prices need updating
			if ( $this->needs_price_update( $product, $product_data['price'], $product_data['sale_price'] ) ) {
				$this->set_product_prices( $product, $product_data['price'], $product_data['sale_price'] );
				$needs_update = true;
			}

			// Check physical dimensions
			if ( $this->needs_dimension_update( $product, $product_data ) ) {
				$product->set_weight( $product_data['weight'] );
				$product->set_length( $product_data['length'] );
				$product->set_width( $product_data['width'] );
				$product->set_height( $product_data['height'] );
				$needs_update = true;
			}

			// Check stock
			if ( $this->needs_stock_update( $product, $product_data['stock'] ) ) {
				$product->set_stock_quantity( $product_data['stock'] );
				$product->set_manage_stock( true );
				$needs_update = true;
			}

			// Check attributes (this will now always set them due to potential term corrections)
			if ( $this->needs_attributes_update( $product, $product_data['attributes'], false ) || $terms_corrected ) {
				$this->set_product_attributes( $product, $product_data['attributes'], false, false );
				$needs_update = true;
			}
		} elseif ( 'variable' === $product_type ) {
			$parent_attributes = array();
			foreach ( $product_data['child_products'] as $variation_data ) {
				foreach ( $variation_data['attributes'] as $name => $value ) {
					if ( ! isset( $parent_attributes[ $name ] ) ) {
						$parent_attributes[ $name ] = array();
					}
					if ( ! in_array( $value, $parent_attributes[ $name ] ) ) {
						$parent_attributes[ $name ][] = $value;
					}
				}
			}

			// Check for term corrections in parent attributes too
			$parent_terms_corrected = $this->check_and_correct_terms( $parent_attributes );
			if ( $parent_terms_corrected ) {
				$needs_update = true;
			}

			if ( $this->needs_attributes_update( $product, $parent_attributes, true ) || $parent_terms_corrected ) {
				$this->set_product_attributes( $product, $parent_attributes, true, false );
				$needs_update = true;
			}
		}

		// Check other meta fields...
		$current_parcel_shipping = get_post_meta( $product_id, '_no_parcel_shipping', true );
		if ( $current_parcel_shipping !== $product_data['parcel_shipping'] ) {
			$needs_update = true;
		}

		$horizon_meta_product_id = $product_id;
		if ( $has_variations && ! $is_variation ) {
			$original_product_id = wc_get_product_id_by_sku( $product_data['sku'] );
			if ( $original_product_id ) {
				$horizon_meta_product_id = $original_product_id;
			}
		}

		// $current_horizon_id = get_post_meta( $horizon_meta_product_id, '_horizon_product_id', true );
		// if ( $current_horizon_id !== $product_data['rest_id'] ) {
		// $needs_update = true;
		// }

		// Only save if there are actual changes
		if ( $needs_update ) {
			$product_id = $product->save();

			// Handle brand using product_brand taxonomy - only for main products, not variations
			if ( ! empty( $product_data['brand'] ) && ! $is_variation ) {
				$this->set_product_brand( $product_id, $product_data['brand'] );
			}

			// WDM_Logger::log( "Product Sync: {$type} product for SKU {$product_sku}." );
		} else {
			// WDM_Logger::log( "Product Sync: No changes detected for SKU {$product_sku}. Skipping update." );
			$product_id = $product->get_id();
		}

		update_post_meta( $product_id, '_no_parcel_shipping', $product_data['parcel_shipping'] );
		update_post_meta( $horizon_meta_product_id, '_horizon_product_id', $product_data['rest_id'] );

		if ( 'variable' === $product_type ) {
			$this->create_or_update_variations( $product, $product_data['child_products'], $is_new_product );
		}

		$sync_run_id = get_option( 'horizon_sync_current_run_id' );
		update_post_meta( $product_id, '_horizon_sync_last_processed', $sync_run_id );
		update_post_meta( $product_id, '_horizon_sync_last_processed_date', current_time( 'mysql' ) );

		if ( get_post_status( $product_id ) === 'draft' ) {
			wp_update_post(
				array(
					'ID'          => $product_id,
					'post_status' => 'publish',
				)
			);
			WDM_Logger::log( "Product Sync: Restored product {$product_sku} from draft to published." );
		}
	}

	/**
	 * Convert a variable product to simple by removing all variations
	 */
	private function convert_variable_to_simple( $variable_product ) {
		$product_id = $variable_product->get_id();
		WDM_Logger::log( "Product Sync: Converting variable product ID {$product_id} to simple product." );

		// Get all variations
		$variations = $variable_product->get_children();

		// Delete all variations
		foreach ( $variations as $variation_id ) {
			wp_delete_post( $variation_id, true );
			WDM_Logger::log( "Product Sync: Deleted variation ID {$variation_id}" );
		}

		// Change product type to simple
		wp_set_object_terms( $product_id, 'simple', 'product_type' );

		// Clear variation-specific meta
		delete_post_meta( $product_id, '_default_attributes' );

		WDM_Logger::log( "Product Sync: Successfully converted product ID {$product_id} from variable to simple." );
	}

	/**
	 * Check and correct term names for given attributes data
	 * Returns true if any corrections were made
	 */
	private function check_and_correct_terms( $attributes_data ) {
		$corrections_made = false;

		foreach ( $attributes_data as $name => $values ) {
			$attribute_slug = sanitize_title( $name );
			if ( strlen( $attribute_slug ) > 28 ) {
				$attribute_slug = substr( $attribute_slug, 0, 28 );
			}
			$attribute_taxonomy = wc_attribute_taxonomy_name( $attribute_slug );

			if ( ! is_array( $values ) ) {
				$values = array( $values );
			}

			foreach ( $values as $value ) {
				if ( empty( $value ) ) {
					continue;
				}

				// Check if term exists with this value
				$term = get_term_by( 'name', $value, $attribute_taxonomy );

				if ( ! $term ) {
					WDM_Logger::log( "Product Sync: Term name undetected. API value: '{$value}'." );

					$corrections_made = true;
				}
			}
		}

		return $corrections_made;
	}

	private function needs_price_update( $product, $new_regular_price, $new_sale_price ) {
		$current_regular = (float) $product->get_regular_price();
		$current_sale    = (float) $product->get_sale_price();

		$new_regular = (float) $new_regular_price;
		$new_sale    = (float) $new_sale_price;

		return ( $current_regular !== $new_regular ) || ( $current_sale !== $new_sale );
	}

	private function needs_dimension_update( $product, $product_data ) {
		$current_weight = (float) $product->get_weight();
		$current_length = (float) $product->get_length();
		$current_width  = (float) $product->get_width();
		$current_height = (float) $product->get_height();

		$new_weight = (float) $product_data['weight'];
		$new_length = (float) $product_data['length'];
		$new_width  = (float) $product_data['width'];
		$new_height = (float) $product_data['height'];

		return ( $current_weight !== $new_weight ) ||
			( $current_length !== $new_length ) ||
			( $current_width !== $new_width ) ||
			( $current_height !== $new_height );
	}

	private function needs_stock_update( $product, $new_stock ) {
		$current_stock = (int) $product->get_stock_quantity();
		$new_stock     = (int) $new_stock;

		return $current_stock !== $new_stock;
	}

	private function needs_attributes_update( $product, $new_attributes, $is_variable = false ) {
		$current_attributes = $product->get_attributes();

		if ( count( $current_attributes ) !== count( $new_attributes ) ) {
			return true;
		}

		foreach ( $new_attributes as $name => $values ) {
			$attribute_slug = sanitize_title( $name );
			if ( strlen( $attribute_slug ) > 28 ) {
				$attribute_slug = substr( $attribute_slug, 0, 28 );
			}
			$attribute_taxonomy = wc_attribute_taxonomy_name( $attribute_slug );

			$found_current_attribute = null;

			if ( isset( $current_attributes[ $attribute_taxonomy ] ) ) {
				$current_attr = $current_attributes[ $attribute_taxonomy ];
				if ( $current_attr instanceof WC_Product_Attribute ) {
					$found_current_attribute = $current_attr;
				}
			}

			if ( ! $found_current_attribute ) {
				foreach ( $current_attributes as $current_attr_key => $current_attr ) {
					// Ensure it's a WC_Product_Attribute object and not a string
					if ( is_object( $current_attr ) && $current_attr instanceof WC_Product_Attribute ) {
						if ( $current_attr->get_name() === $attribute_taxonomy ) {
							$found_current_attribute = $current_attr;
							break;
						}
					}
				}
			}

			if ( ! $found_current_attribute ) {
				return true; // New attribute
			}

			try {
				$current_options = $found_current_attribute->get_options();
			} catch ( Exception $e ) {
				return true;
			}

			if ( ! is_array( $current_options ) ) {
				$current_options = array();
			}

			if ( ! is_array( $values ) ) {
				$values = array( $values );
			}

			sort( $current_options );
			sort( $values );

			if ( $current_options !== $values ) {
				return true;
			}

			if ( $is_variable ) {
				try {
					if ( $found_current_attribute->get_variation() !== true ) {
						return true;
					}
				} catch ( Exception $e ) {
					return true;
				}
			}
		}

		return false;
	}

	private function create_or_update_variations( $parent_product, $variations_data, $is_new_parent = false ) {
		// WDM_Logger::log( "Product Sync: Starting variation update for product ID {$parent_product->get_id()}." );

		$updated_count = 0;
		$skipped_count = 0;

		foreach ( $variations_data as $variation_data ) {
			$variation_sku   = $variation_data['sku'];
			$parcel_shipping = $variation_data['parcel_shipping'];
			$rest_id         = $variation_data['rest_id'];

			if ( empty( $variation_sku ) ) {
				WDM_Logger::log( "Product Sync: Skipping variation with empty SKU for parent product ID {$parent_product->get_id()}." );
				++$skipped_count;
				continue;
			}

			// First, check if this variation already exists under this parent
			$variation_id = $this->find_variation_by_sku( $parent_product->get_id(), $variation_sku );

			// Check if SKU is used by any other product (globally)
			$existing_product_id = wc_get_product_id_by_sku( $variation_sku );

			if ( $existing_product_id && $existing_product_id !== $variation_id ) {
				// SKU is used by another product that's not this variation
				$existing_product = wc_get_product( $existing_product_id );

				if ( $existing_product ) {
					$existing_parent_id = $existing_product->get_parent_id();
					$current_parent_id  = $parent_product->get_id();

					// If it's a variation of a different parent, we have a conflict
					if ( $existing_product->get_type() === 'variation' && $existing_parent_id !== $current_parent_id ) {
						WDM_Logger::log( "Product Sync: ERROR - SKU '{$variation_sku}' is already used by variation ID {$existing_product_id} of parent product ID {$existing_parent_id}. Skipping variation for parent product ID {$current_parent_id}." );
						++$skipped_count;
						continue;
					} elseif ( $existing_product->get_type() !== 'variation' ) { // If it's a simple/variable product (not a variation), we also have a conflict
						WDM_Logger::log( "Product Sync: ERROR - SKU '{$variation_sku}' is already used by {$existing_product->get_type()} product ID {$existing_product_id}. Skipping variation for parent product ID {$current_parent_id}." );
						++$skipped_count;
						continue;
					}
				}
			}

			/*
			*  DEBUG: Handle duplicate SKU by deleting existing product
			if ( $existing_product_id !== $variation_id ) {
				WDM_Logger::log( "DEBUG: Deleting existing product ID {$existing_product_id} with duplicate SKU '{$variation_sku}'" );

				// Load the product
				$existing_product = wc_get_product( $existing_product_id );

				if ( $existing_product ) {
					// Delete the product permanently
					wp_delete_post( $existing_product_id, true );

					WDM_Logger::log( "DEBUG: Successfully deleted product ID {$existing_product_id} for SKU '{$variation_sku}'" );
				} else {
					WDM_Logger::log( "DEBUG: Failed to load product ID {$existing_product_id} for SKU '{$variation_sku}'" );
				}
			}

			WDM_Logger::log( "DEBUG: Variation ID {$variation_id}" );
			*/

			$is_new_variation = ! $variation_id;
			$variation        = $is_new_variation ? new WC_Product_Variation() : new WC_Product_Variation( $variation_id );
			$action           = $is_new_variation ? 'Creating' : 'Updating';

			$needs_update = false;

			if ( $is_new_variation ) {
				$variation->set_parent_id( $parent_product->get_id() );
				$variation->set_name( $parent_product->get_name() );
				$variation->set_sku( $variation_sku );
				$needs_update = true;
			} else {
				if ( $this->needs_price_update( $variation, $variation_data['price'], $variation_data['sale_price'] ) ) {
					$needs_update = true;
				}

				if ( $this->needs_stock_update( $variation, $variation_data['stock'] ) ) {
					$needs_update = true;
				}

				if ( $this->needs_dimension_update( $variation, $variation_data ) ) {
					$needs_update = true;
				}

				$new_attributes = array();
				foreach ( $variation_data['attributes'] as $name => $value ) {
					if ( ! empty( $value ) ) {
						$taxonomy                    = 'pa_' . wc_sanitize_taxonomy_name( $name );
						$new_attributes[ $taxonomy ] = $value;
					}
				}

				if ( $this->needs_variation_attributes_update( $variation, $new_attributes ) ) {
					$needs_update = true;
				}

				$current_parcel_shipping = get_post_meta( $variation_id, '_no_parcel_shipping', true );
				$current_horizon_id      = get_post_meta( $variation_id, '_horizon_product_id', true );

				if ( $current_parcel_shipping !== $parcel_shipping || $current_horizon_id !== $rest_id ) {
					$needs_update = true;
				}
			}

			if ( $needs_update ) {
				$this->set_product_prices( $variation, $variation_data['price'], $variation_data['sale_price'] );
				$variation->set_stock_quantity( $variation_data['stock'] );
				$variation->set_manage_stock( true );
				$variation->set_weight( $variation_data['weight'] );
				$variation->set_length( $variation_data['length'] );
				$variation->set_width( $variation_data['width'] );
				$variation->set_height( $variation_data['height'] );

				$attributes = array();
				foreach ( $variation_data['attributes'] as $name => $value ) {
					if ( empty( $value ) ) {
						continue;
					}

					$taxonomy = 'pa_' . wc_sanitize_taxonomy_name( $name );

					$term = get_term_by( 'name', $value, $taxonomy );
					if ( ! $term ) {
						// Term doesn't exist, create it
						$term_result = wp_insert_term( $value, $taxonomy );
						if ( is_wp_error( $term_result ) ) {
							WDM_Logger::log( "Product Sync: Failed to create term '{$value}' for taxonomy '{$taxonomy}'. Variation SKU: {$variation_sku}. Error: " . $term_result->get_error_message() );
							continue;
						}
						$term = get_term( $term_result['term_id'], $taxonomy );
					}

					if ( $term && ! is_wp_error( $term ) ) {
						$attributes[ $taxonomy ] = $term->slug;
					} else {
						WDM_Logger::log( "Product Sync: ERROR - Could not retrieve term '{$value}' for taxonomy '{$taxonomy}'. Variation SKU: {$variation_sku}" );
					}
				}
				$variation->set_attributes( $attributes );

				$saved_variation_id = $variation->save();

				if ( $saved_variation_id ) {
					update_post_meta( $saved_variation_id, '_no_parcel_shipping', $parcel_shipping );
					update_post_meta( $saved_variation_id, '_horizon_product_id', $rest_id );
					++$updated_count;
					// WDM_Logger::log( "Product Sync: Successfully {$action} variation ID {$saved_variation_id} with SKU {$variation_sku}." );
				} else {
					WDM_Logger::log( "Product Sync: ERROR - Failed to save variation with SKU {$variation_sku} for parent product ID {$parent_product->get_id()}." );
					++$skipped_count;
				}
			} else {
				++$skipped_count;
				$saved_variation_id = $variation->get_id();
				// WDM_Logger::log( "Product Sync: No changes detected for variation SKU {$variation_sku}. Skipping update." );
			}

			$sync_run_id = get_option( 'horizon_sync_current_run_id' );
			update_post_meta( $saved_variation_id, '_horizon_sync_last_processed', $sync_run_id );
			update_post_meta( $saved_variation_id, '_horizon_sync_last_processed_date', current_time( 'mysql' ) );
		}

		// WDM_Logger::log( "Product Sync: Finished variation update for product ID {$parent_product->get_id()}. Updated: {$updated_count}, Skipped: {$skipped_count}." );
	}

	private function needs_variation_attributes_update( $variation, $new_attributes ) {
		$current_attributes = $variation->get_attributes();

		if ( count( $current_attributes ) !== count( $new_attributes ) ) {
			return true;
		}

		foreach ( $new_attributes as $taxonomy => $value ) {
			if ( ! isset( $current_attributes[ $taxonomy ] ) ) {
				return true;
			}

			$term = get_term_by( 'name', $value, $taxonomy );
			if ( $term && $current_attributes[ $taxonomy ] !== $term->slug ) {
				return true;
			}
		}

		return false;
	}

	private function set_product_brand( $product_id, $brand_name ) {
		if ( empty( $brand_name ) ) {
			return;
		}

		if ( ! taxonomy_exists( 'product_brand' ) ) {
			WDM_Logger::log( "Product Sync: product_brand taxonomy does not exist. Skipping brand assignment for product ID {$product_id}." );
			return;
		}

		$brand_term = get_term_by( 'name', $brand_name, 'product_brand' );

		if ( ! $brand_term ) {
			// Create the brand term if it doesn't exist
			$term_result = wp_insert_term( $brand_name, 'product_brand' );

			if ( is_wp_error( $term_result ) ) {
				WDM_Logger::log( "Product Sync: Failed to create brand term '{$brand_name}': " . $term_result->get_error_message() );
				return;
			}

			$brand_term = get_term( $term_result['term_id'], 'product_brand' );
			WDM_Logger::log( "Product Sync: Created new brand term '{$brand_name}' (ID: {$brand_term->term_id})." );
		}

		if ( $brand_term ) {
			// Assign the brand to the product
			$result = wp_set_object_terms( $product_id, $brand_term->term_id, 'product_brand', false );

			if ( is_wp_error( $result ) ) {
				WDM_Logger::log( "Product Sync: Failed to assign brand '{$brand_name}' to product ID {$product_id}: " . $result->get_error_message() );
			} else {
				WDM_Logger::log( "Product Sync: Successfully assigned brand '{$brand_name}' to product ID {$product_id}." );
			}
		}
	}

	private function set_product_attributes( &$product, $attributes_data, $is_variable = false, $should_save = true ) {
		// WDM_Logger::log( "Product Sync: Setting attributes for product SKU {$product->get_sku()}." );
		$product_attributes = array();

		foreach ( $attributes_data as $name => $values ) {
			if ( ! is_array( $values ) ) {
				$values = array( $values );
			}

			$attribute_slug = sanitize_title( $name );

			if ( strlen( $attribute_slug ) > 28 ) {
				$attribute_slug = substr( $attribute_slug, 0, 28 );
			}

			$attribute_taxonomy = wc_attribute_taxonomy_name( $attribute_slug );
			$attribute_id       = wc_attribute_taxonomy_id_by_name( $name );

			if ( ! taxonomy_exists( $attribute_taxonomy ) ) {
				WDM_Logger::log( "Product Sync: Attribute '{$name}' (Taxonomy: {$attribute_taxonomy}) needs creation." );
				$attribute_id = wc_create_attribute(
					array(
						'name'         => $name,
						'slug'         => $attribute_slug,
						'type'         => 'select',
						'order_by'     => 'menu_order',
						'has_archives' => false,
					)
				);
				if ( is_wp_error( $attribute_id ) ) {
					WDM_Logger::log( "Product Sync: ERROR - Failed to create attribute '{$name}': " . $attribute_id->get_error_message() );
					continue;
				}
				register_taxonomy(
					$attribute_taxonomy,
					'product',
					array(
						'labels'       => array(
							'name' => $name,
						),
						'hierarchical' => false,
						'show_ui'      => true,
						'query_var'    => true,
					)
				);
				WDM_Logger::log( "Product Sync: Created new attribute taxonomy: {$attribute_taxonomy}." );
			}

			$term_names = array();
			foreach ( $values as $ax_value ) {
				// Skip empty attribute values to prevent errors
				if ( empty( $ax_value ) ) {
					continue;
				}

				$term = get_term_by( 'name', $ax_value, $attribute_taxonomy );
				if ( ! $term ) {
					// Term doesn't exist, create it
					$term_result = wp_insert_term( $ax_value, $attribute_taxonomy );
					if ( is_wp_error( $term_result ) ) {
						WDM_Logger::log( "Product Sync: Failed to insert term '{$ax_value}' into taxonomy '{$attribute_taxonomy}': " . $term_result->get_error_message() );
						continue; // Skip this value
					}
					$term = get_term( $term_result['term_id'], $attribute_taxonomy );
					WDM_Logger::log( "Product Sync: Created new term '{$ax_value}' for taxonomy '{$attribute_taxonomy}'" );
				}

				if ( $term ) {
					$term_names[] = $term->name;
				}
			}

			if ( empty( $term_names ) ) {
				WDM_Logger::log( "Product Sync: No valid terms found/created for attribute '{$name}' (Taxonomy: {$attribute_taxonomy})." );
				continue; // Skip if no terms assigned
			}

			$attribute = new WC_Product_Attribute();
			$attribute->set_id( $attribute_id );
			$attribute->set_name( $attribute_taxonomy );
			$attribute->set_options( $term_names );
			$attribute->set_position( 0 );
			$attribute->set_visible( true );
			$attribute->set_variation( $is_variable );

			$product_attributes[] = $attribute;
		}

		$product->set_attributes( $product_attributes );

		if ( $should_save ) {
			$product->save();
		}

		// WDM_Logger::log( "Product Sync: Finished setting attributes for product SKU {$product->get_sku()}." );
	}

	private function set_product_prices( &$product, $regular_price, $sale_price ) {
		$regular_price = (float) $regular_price;
		$sale_price    = (float) $sale_price;

		/*
		// If no regular price, use sale price as regular price
		if ( $regular_price <= 0 && $sale_price > 0 ) {
			$product->set_regular_price( $sale_price );
			$product->set_sale_price( '' );
			return;
		}
		*/

		// If no regular price and no sale price, set both to 0
		if ( $regular_price <= 0 && $sale_price <= 0 ) {
			$product->set_regular_price( '' );
			$product->set_sale_price( '' );
			return;
		}

		// Set regular price
		$product->set_regular_price( $regular_price );

		// Only set sale price if:
		// 1. Sale price exists (> 0)
		// 2. Regular price exists (> 0)
		// 3. Sale price is lower than regular price
		if ( $sale_price > 0 && $regular_price > 0 && $sale_price < $regular_price ) {
			$product->set_sale_price( $sale_price );
		} else {
			$product->set_sale_price( '' );
		}
	}

	private function find_variation_by_sku( $product_id, $sku ) {
		if ( ! $sku ) {
			return 0;
		}
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID
				FROM {$wpdb->posts} as p
				JOIN {$wpdb->postmeta} as pm ON p.ID = pm.post_id
				WHERE p.post_parent = %d
				AND pm.meta_key = '_sku'
				AND pm.meta_value = %s
				AND p.post_type = 'product_variation'",
				$product_id,
				$sku
			)
		);
	}

	public function handle_missing_products() {
		WDM_Logger::log( 'Checking for products missing from API.' );

		$sync_run_id = get_option( 'horizon_sync_current_run_id' );

		if ( empty( $sync_run_id ) ) {
			WDM_Logger::log( 'No sync run ID found. Skipping missing product check.' );
			return;
		}

		// Find all products that have _horizon_product_id (were synced from Horizon)
		// but were NOT processed in this sync run
		$missing_products = get_posts(
			array(
				'post_type'      => array( 'product', 'product_variation' ),
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array(
					// 'relation' => 'AND',
					// array(
					// 'key'     => '_horizon_product_id',
					// 'compare' => 'EXISTS',
					// ),
							array(
								'relation' => 'OR',
								array(
									'key'     => '_horizon_sync_last_processed',
									'value'   => $sync_run_id,
									'compare' => '!=',
								),
								array(
									'key'     => '_horizon_sync_last_processed',
									'compare' => 'NOT EXISTS',
								),
							),
				),
			)
		);

		$drafted_count = 0;
		$deleted_count = 0;

		foreach ( $missing_products as $product_id ) {
			$product = wc_get_product( $product_id );
			if ( ! $product ) {
				continue;
			}

			$product_type = $product->get_type();
			$sku          = $product->get_sku();

			if ( 'variation' === $product_type ) {
				// Delete variations completely
				wp_delete_post( $product_id, true );
				++$deleted_count;
				WDM_Logger::log( "Product Sync: Deleted variation '{$sku}' (ID: {$product_id}) - no longer in API." );
			} else {
				// Set main products to draft
				wp_update_post(
					array(
						'ID'          => $product_id,
						'post_status' => 'draft',
					)
				);

				// Add note about why it was drafted
				$product->add_meta_data( '_horizon_sync_draft_reason', 'Product no longer exists in Horizon API (Priority 99)' );
				$product->add_meta_data( '_horizon_sync_drafted_date', current_time( 'mysql' ) );
				$product->save();

				++$drafted_count;
				WDM_Logger::log( "Product Sync: Drafted {$product_type} product '{$sku}' (ID: {$product_id}) - no longer in API." );
			}
		}

		WDM_Logger::log( "Missing product check complete. {$drafted_count} products drafted, {$deleted_count} variations deleted." );
	}

	public function cancel_sync() {
		WDM_Logger::log( 'Cancelling product sync.' );
		update_option( 'horizon_sync_product_stop', 'yes' );
		as_unschedule_all_actions( 'horizon_sync_process_product_batch' );
		$this->cleanup_options();
	}

	private function finish_sync() {
		WDM_Logger::log( 'Finishing product sync.' );

		// Handle products missing from API before completing
		$this->handle_missing_products();

		update_option( 'horizon_sync_product_last_sync', time() );
		$this->cleanup_options();

		// Clean up the sync run ID
		delete_option( 'horizon_sync_current_run_id' );
	}

	private function cleanup_options() {
		delete_option( 'horizon_sync_product_is_processing' );
		delete_option( 'horizon_sync_product_stop' );
		delete_option( 'horizon_sync_product_total' );
		delete_option( 'horizon_sync_product_processed' );
		delete_option( 'horizon_sync_product_last_item_href' );
	}
}
