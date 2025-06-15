<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Horizon_Sync_API {
	private $base_url = '/REST_H34773620/';
	private $username;
	private $password;

	public function __construct() {
		$options        = get_option( 'horizon_sync_credentials' );
		$this->username = $options['username'] ?? '';
		$this->password = $options['password'] ?? '';
	}

	public function send_request( $endpoint, $method = 'GET', $body = array(), $content_type = 'application/json' ) {
		if ( empty( $this->username ) || empty( $this->password ) ) {
			WDM_Logger::log( 'Username or Password not set.' );
			return new WP_Error( 'api_error', 'Username or Password not set.' );
		}

		$headers = array(
			'Authorization' => 'Basic ' . base64_encode( $this->username . ':' . $this->password ),
			'Content-Type'  => $content_type,
			'Accept'        => 'application/json',
		);

		$args = array(
			'method'  => $method,
			'headers' => $headers,
			'timeout' => 60,
		);

		if ( ! empty( $body ) ) {
			if ( 'application/json' === $content_type ) {
				$args['body'] = json_encode( $body );
			} else {
				$args['body'] = $body;
			}
		}

		$response = $this->remote_request_with_retry( $this->base_url . $endpoint, $args );

		return $response;
	}

	function remote_request_with_retry( $url, $args = array(), $max_retries = 5, $initial_delay = 5 ) {
		for ( $attempt = 1; $attempt <= $max_retries; $attempt++ ) {
			$response = wp_remote_request( $url, $args );

			if ( is_wp_error( $response ) ) {
				WDM_Logger::log( '[' . $attempt . '] API Request Error: ' . $response->get_error_message() );
				if ( $attempt === $max_retries ) {
					return $response;
				}
			} else {
				$response_code = wp_remote_retrieve_response_code( $response );
				$response_body = wp_remote_retrieve_body( $response );

				if ( $response_code < 200 || $response_code >= 300 ) {
					WDM_Logger::log( 'API Error Response: ' . $response_body );
					if ( $attempt === $max_retries ) {
						return new WP_Error(
							'api_error',
							'API returned non-2xx response',
							array(
								'status'   => $response_code,
								'response' => $response_body,
							)
						);
					}
				} else {
					return json_decode( $response_body, true );
				}
			}

			// Only sleep if we're going to retry
			if ( $attempt < $max_retries ) {
				sleep( $initial_delay * pow( 2, $attempt - 1 ) );
			}
		}

		return new WP_Error( 'api_error', 'All retry attempts failed' );
	}
}
