<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once plugin_dir_path( __FILE__ ) . 'tabs/general.php';
require_once plugin_dir_path( __FILE__ ) . 'tabs/credentials.php';

class Horizon_Sync_Admin {

	private $general_tab;
	private $credentials_tab;

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_admin_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
		$this->general_tab     = new Horizon_Sync_General_Tab();
		$this->credentials_tab = new Horizon_Sync_Credentials_Tab();
	}

	public function add_admin_menu() {
		add_menu_page(
			'Horizon Sync Settings',
			'Horizon Sync',
			'manage_options',
			'horizon_sync_settings',
			array( $this, 'render_settings_page' ),
			'dashicons-update-alt',
			56
		);
	}

	public function enqueue_scripts( $hook ) {
		if ( strpos( $hook, 'horizon_sync_settings' ) === false ) {
			return;
		}

		wp_enqueue_script( 'jquery' );

		$inline_js = "
		jQuery(document).ready(function($) {
			function updateSyncStatus() {
				var isProcessing = $('.sync-status.processing').length > 0;
				if (isProcessing) {
					setTimeout(function() {
						location.reload();
					}, 5000);
				}
			}
			updateSyncStatus();
		});
		";

		wp_add_inline_script( 'jquery', $inline_js );
	}

	public function render_settings_page() {
		$tab = isset( $_GET['tab'] ) ? sanitize_text_field( $_GET['tab'] ) : 'general';
		?>
		<div class="wrap">
			<h1>Horizon Sync Settings</h1>
			<nav class="nav-tab-wrapper">
				<a href="?page=horizon_sync_settings&tab=general"
					class="nav-tab <?php echo ( 'general' === $tab ) ? 'nav-tab-active' : ''; ?>">General</a>
				<a href="?page=horizon_sync_settings&tab=credentials"
					class="nav-tab <?php echo ( 'credentials' === $tab ) ? 'nav-tab-active' : ''; ?>">Credentials</a>
			</nav>

			<div class="tab-content">
			<?php
			if ( 'general' === $tab ) {
				$this->general_tab->render_general_tab();
			} else {
				$this->credentials_tab->render_credentials_tab();
			}
			?>
			</div>
		</div>
		<?php
	}
}
