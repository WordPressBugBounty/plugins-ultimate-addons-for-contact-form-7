<?php
/**
 * Plugin Name: Ultra Addons for Contact Form 7
 * Plugin URI: https://cf7addons.com/
 * Description: 50+ Essential Addons for Contact Form 7 - Conditional Fields, Multi Step Forms, Redirection, Form Templates, Columns, WooCommerce, Mailchimp and more, all in one.
 * Version: 3.5.61
 * Author: Themefic
 * Author URI: https://themefic.com/
 * License: GPL-2.0+
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: ultimate-addons-for-contact-form-7
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* 
 * Class Ultimate_Addon_CF7
 */
class Ultimate_Addons_CF7 {

	/*
	 * Constructor function
	 */
	public function __construct() {
		define( 'UACF7_FILE', __FILE__ );
		define( 'UACF7_URL', plugin_dir_url( __FILE__ ) );
		define( 'UACF7_ADDONS', UACF7_URL . 'addons' );
		define( 'UACF7_PATH', plugin_dir_path( __FILE__ ) );
		define( 'UACF7_VERSION', '3.5.61' );

		/*
		 * ---------------------------------------------------------
		 * Legacy text-domain migration
		 * ---------------------------------------------------------
		 *
		 * Must run while the plugin is loading so its hooks are
		 * registered before WordPress reaches init/admin_init.
		 */
		require_once UACF7_PATH . 'inc/class-uacf7-text-domain-migration.php';

		if ( class_exists( 'UACF7_Text_Domain_Migration' ) ) {
			UACF7_Text_Domain_Migration::init( __FILE__ );
		}

		//Plugin loaded
		add_action( 'init', [ $this, 'uacf7_plugin_loaded' ], 9 );

		if ( defined( 'WPCF7_VERSION' ) && WPCF7_VERSION >= 5.7 ) {
			add_filter( 'wpcf7_autop_or_not', '__return_false' );
		}

		register_activation_hook(__FILE__, array($this,'uacf7_plugin_activation'));

		//enqueue scripts
		add_action( 'admin_enqueue_scripts', [ $this, 'tf_tourfic_admin_denqueue_script' ], 20 );
	}

	/*
	 * Ultimate addons loaded
	 */
	public function uacf7_plugin_loaded() {

		//Enqueue admin scripts
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_scripts' ), 2 );
		add_action( 'wp_enqueue_scripts', array( $this, 'uacf7_frontend_scripts' ) );

		//Require ultimate functions
		require_once( 'inc/functions.php' );


		if ( class_exists( 'WPCF7' ) ) {
			//Init ultimate addons
			$this->uacf7_init();

		} else {
			//Admin notice
			add_action( 'admin_notices', array( $this, 'uacf7_admin_notice' ) );
		}


		// Require the main Option file
		if ( file_exists( UACF7_PATH . 'admin/tf-options/TF_Options.php' ) ) {
			require_once UACF7_PATH . 'admin/tf-options/TF_Options.php';
		}
	}

	function uacf7_plugin_activation() {
		update_option('uacf7_plugin_last_updated', time());
	}

	/*
	 * Admin setting option dequeue 
	 */
	public function tf_tourfic_admin_denqueue_script( $screen ) {
		$UACF7_options_screens = array(
			'toplevel_page_uacf7_settings',
			'uacf7-addons_page_uacf7_addons',
			'toplevel_page_wpcf7',
			'contact_page_wpcf7',
			'contact_page_wpcf7-new',
			'toplevel_page_wpcf7-dashboard',
			'admin_page_uacf7-setup-wizard',
			'uacf7-addons_page_uacf7_license_info',
		);
		$is_cf7_screen = ( is_string( $screen ) && false !== strpos( $screen, 'wpcf7' ) );

		//The tourfic admin js Listings Directory Compatibility
		if ( in_array( $screen, $UACF7_options_screens, true ) || $is_cf7_screen ) {
			wp_dequeue_style( 'tf-admin' );
			wp_deregister_style( 'tf-admin' );
			wp_dequeue_style( 'tf-pro' );
			wp_dequeue_script( 'tf-pro' );
			wp_deregister_script('tf-pro');
		}

	}

	/*
	 * Admin notice: Contact Form 7 is missing or inactive.
	 *
	 * The plugin intentionally has no "Requires Plugins" header: with it,
	 * WordPress blocks activation with a bare error screen. Instead the
	 * plugin activates and this notice offers a one-click Install / Activate
	 * button for Contact Form 7.
	 */
	public function uacf7_admin_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$cf7_file  = 'contact-form-7/wp-contact-form-7.php';
		$installed = array_key_exists( $cf7_file, get_plugins() );
		$url       = '';
		$label     = '';

		if ( $installed ) {
			$url   = wp_nonce_url( self_admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( $cf7_file ) ), 'activate-plugin_' . $cf7_file );
			$label = __( 'Activate Contact Form 7', 'ultimate-addons-for-contact-form-7' );
		} elseif ( current_user_can( 'install_plugins' ) ) {
			$url   = wp_nonce_url( self_admin_url( 'update.php?action=install-plugin&plugin=contact-form-7' ), 'install-plugin_contact-form-7' );
			$label = __( 'Install Contact Form 7', 'ultimate-addons-for-contact-form-7' );
		}
		?>
		<div class="notice notice-warning uacf7-cf7-required-notice">
			<p>
				<strong><?php esc_html_e( 'Ultra Addons for Contact Form 7 needs Contact Form 7', 'ultimate-addons-for-contact-form-7' ); ?></strong>
			</p>
			<p>
				<?php
				echo esc_html(
					$installed
						? __( 'Contact Form 7 is installed but not active. Activate it to start using all the addons.', 'ultimate-addons-for-contact-form-7' )
						: __( 'All addons work on top of Contact Form 7. Install and activate it to start building your forms.', 'ultimate-addons-for-contact-form-7' )
				);
				?>
			</p>
			<?php if ( '' !== $url ) : ?>
				<p>
					<a class="button button-primary" href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( $label ); ?></a>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/*
	 * Init ultimate addons
	 */
	public function uacf7_init() {
		//Require admin menu
		require_once UACF7_PATH . 'admin/admin-menu.php';

		//Require ultimate addons
		require_once UACF7_PATH . 'addons/addons.php';



		//  Update UACF7 Plugin Version
		if ( UACF7_VERSION != get_option( 'uacf7_version' ) ) {
			update_option( 'uacf7_version', UACF7_VERSION );
		}

	}


	// Enqueue admin scripts
	public function enqueue_admin_scripts( $screen ) {
		global $post_type;

		$tf_options_screens = array(
			'toplevel_page_uacf7_settings',
			'uacf7-addons_page_uacf7_addons',
			'toplevel_page_wpcf7',
			'contact_page_wpcf7',
			'contact_page_wpcf7-new',
			'toplevel_page_wpcf7-dashboard',
			'admin_page_uacf7-setup-wizard',
			'uacf7-addons_page_uacf7_license_info',
		);

		$tf_options_post_type = array( 'uacf7_review' );
		$is_cf7_screen = ( is_string( $screen ) && false !== strpos( $screen, 'wpcf7' ) );

		// Ensure is_plugin_active function is available
		if ( ! function_exists( 'is_plugin_active' ) ) {
			include_once( ABSPATH . 'wp-admin/includes/plugin.php' );
		}

		// Check if the UACF7 pro plugin is active
		$pro_active = is_plugin_active( 'ultimate-addons-for-contact-form-7-pro/ultimate-addons-for-contact-form-7-pro.php' );

		if ( in_array( $screen, $tf_options_screens, true ) || $is_cf7_screen || in_array( $post_type, $tf_options_post_type, true ) ) {
			wp_enqueue_style( 'uacf7-admin-style', UACF7_URL . 'assets/css/admin-style.css', array(), UACF7_VERSION, 'all' );

			// // wp_enqueue_media();
			wp_enqueue_script( 'wp-color-picker' );
			wp_enqueue_style( 'wp-color-picker' );
			wp_enqueue_script( 'uacf7-admin-script', UACF7_URL . 'assets/js/admin-script.js', array( 'jquery' ), UACF7_VERSION, true );
			wp_localize_script(
				'uacf7-admin',
				'uacf7_options',
				array(
					'ajax_url' => admin_url( 'admin-ajax.php' ),
					'nonce' => wp_create_nonce( 'uacf7_options_nonce' ),
				)
			);

			wp_localize_script('uacf7-admin-script', 'uacf7_admin_data', [
				'uacf7_nonce' => wp_create_nonce('uacf7_admin_nonce'),
				'themefic_nonce' => wp_create_nonce('themefic_plugin_nonce'),
			]);

			wp_localize_script(
				'uacf7-admin',
				'uacf7_admin_params',
				array(
					'uacf7_nonce' => wp_create_nonce( 'updates' ),
					'ajax_url' => admin_url( 'admin-ajax.php' ),
					'pro_active' => $pro_active
				)
			);

			wp_localize_script(
				'uacf7-admin-script',
				'uacf7Promo',
				array(
					'ajaxurl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce(
						'uacf7_notice_nonce'
					),
				)
			);
			
			wp_enqueue_style( 'uacf7-notyf', UACF7_URL . 'assets/app/libs/notyf/notyf.min.css', '', UACF7_VERSION );
			wp_enqueue_script( 'uacf7-notyf', UACF7_URL . 'assets/app/libs/notyf/notyf.min.js', array( 'jquery' ), UACF7_VERSION, true );
		}
	}

	// Enqueue admin scripts
	public function uacf7_frontend_scripts() {
		wp_enqueue_style( 'uacf7-frontend-style', UACF7_URL . 'assets/css/uacf7-frontend.css', array(), UACF7_VERSION, 'all' );
		wp_enqueue_style( 'uacf7-form-style', UACF7_URL . 'assets/css/form-style.css', array(), UACF7_VERSION, 'all' );
	}

}

/*
 * Object - Ultimate_Addons_CF7
 */
new Ultimate_Addons_CF7();
