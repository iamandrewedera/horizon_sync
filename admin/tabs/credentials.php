<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Horizon_Sync_Credentials_Tab {

	public function __construct() {
		add_action( 'admin_init', array( $this, 'register_settings' ) );
	}

	public function register_settings() {
		register_setting( 'horizon_sync_credentials', 'horizon_sync_credentials' );

		add_settings_section(
			'horizon_sync_credentials_section',
			'API Credentials',
			function () {
				echo '<p>Enter your Horizon API credentials below.</p>';
			},
			'horizon_sync_credentials'
		);

		add_settings_field(
			'horizon_sync_username',
			'Username',
			array( $this, 'render_username_field' ),
			'horizon_sync_credentials',
			'horizon_sync_credentials_section'
		);

		add_settings_field(
			'horizon_sync_password',
			'Password',
			array( $this, 'render_password_field' ),
			'horizon_sync_credentials',
			'horizon_sync_credentials_section'
		);
	}

	public function render_username_field() {
		$options = get_option( 'horizon_sync_credentials' );
		echo "<input type='text' class='regular-text' name='horizon_sync_credentials[username]' value='" . esc_attr( $options['username'] ?? '' ) . "'>";
	}

	public function render_password_field() {
		$options = get_option( 'horizon_sync_credentials' );
		echo "<input type='password' class='regular-text' name='horizon_sync_credentials[password]' value='" . esc_attr( $options['password'] ?? '' ) . "'>";
	}

	public function render_credentials_tab() {
		?>
		<form action="options.php" method="post">
			<?php
			settings_fields( 'horizon_sync_credentials' );
			do_settings_sections( 'horizon_sync_credentials' );
			submit_button();
			?>
		</form>
		<?php
	}
}
