<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Pre Populate Classs
 */
class UACF7_PDF_GENERATOR {

	/**
	 * One-time download link of this request's PDF ("PDF download" option).
	 * Kept per request instead of in a per-form transient, so concurrent
	 * submissions can never receive each other's link.
	 *
	 * @var string
	 */
	private static $pdf_url = '';

	/**
	 * Temp files written during this submission (PDFs, embedded images).
	 *
	 * @var string[]
	 */
	private static $generated_files = array();

	/**
	 * Temp file that must survive mail_sent because it is behind $pdf_url.
	 *
	 * @var string
	 */
	private static $download_file = '';

	/*
	 * Construct function
	 */
	public function __construct() {

		add_action( 'admin_enqueue_scripts', array( $this, 'wp_enqueue_admin_script' ) );
		add_filter( 'wpcf7_mail_components', array( $this, 'uacf7_wpcf7_mail_components' ), 10, 3 );
		// add_filter( 'wpcf7_load_js', '__return_false' );
		add_action( 'wp_ajax_uacf7_get_generated_pdf', array( $this, 'uacf7_get_generated_pdf' ) );

		add_action('wpcf7_mail_sent', [$this, 'store_pdf_url']);

		// Remove generated files once CF7 has finished sending (or failed to send) all mails.
		add_action( 'wpcf7_mail_sent', array( $this, 'cleanup_generated_files' ), 20 );
		add_action( 'wpcf7_mail_failed', array( $this, 'cleanup_generated_files' ), 20 );

		add_filter( 'uacf7_post_meta_options', array( $this, 'uacf7_post_meta_options_pdf_generator' ), 18, 2 );
		add_filter( 'uacf7_post_meta_import_export', array( $this, 'uacf7_post_meta_import_export_pdf_generator' ), 18, 2 );

		require_once( 'inc/functions.php' );
		require_once( 'inc/class-uacf7-mpdf-safe-http-client.php' );
		require_once( 'inc/class-uacf7-pdf-storage.php' );

	}

	public function store_pdf_url( $contact_form ) {
		$pdf_url = self::$pdf_url;

		if ( $pdf_url ) {

			add_filter( 'wpcf7_feedback_response', function ( $response ) use ( $pdf_url ) {
				if ( isset( $response['status'] ) && $response['status'] === 'mail_sent' ) {
					$response['pdf_url'] = $pdf_url;
				}
				return $response;
			}, 10, 1 );
		}
	}

	/**
	 * Delete the temp files of this submission. On success the file behind
	 * the one-time download link is kept (the download handler or the hourly
	 * sweep removes it); on failure nobody receives the link, so it goes too.
	 */
	public function cleanup_generated_files() {
		$keep = 'wpcf7_mail_sent' === current_action() ? self::$download_file : '';

		foreach ( array_unique( self::$generated_files ) as $path ) {
			if ( $path !== $keep ) {
				UACF7_PDF_Storage::delete_tmp_file( $path );
			}
		}

		self::$generated_files = array();
		if ( '' === $keep ) {
			self::$download_file = '';
			self::$pdf_url       = '';
		}
	}

	/*
	 * Enqueue script Backend
	 */

	public function wp_enqueue_admin_script( $hook ) {

		// Only enqueue on Database page
		if ( $hook !== 'uacf7-addons_page_ultimate-addons-db' ) {
			return;
		}

		wp_enqueue_script(
			'uacf7-pdf-generator-admin',
			UACF7_ADDONS . '/pdf-generator/assets/js/pdf-generator-admin.js',
			array( 'jquery' ),
			'1.0.0',
			true
		);

		$uacf7_pdf_settings = array();
		$uacf7_pdf_settings['codeEditor'] = wp_enqueue_code_editor( array( 'type' => 'text/css' ) );
		$uacf7_pdf_settings['ajaxurl']    = admin_url( 'admin-ajax.php' );
		$uacf7_pdf_settings['nonce']      = wp_create_nonce( 'uacf7-pdf-generator' );

		wp_localize_script( 'uacf7-pdf-generator-admin', 'uacf7_pdf_settings', $uacf7_pdf_settings );
	}


	public function uacf7_post_meta_options_pdf_generator( $value, $post_id ) {

		$fields = array(
				'uacf7_pdf_label' => array(
					'id' => 'uacf7_pdf_label',
					'type' => 'heading',
					'label' => __( 'PDF Generator Settings', 'ultimate-addons-for-contact-form-7' ),
					'subtitle' => sprintf(
						/* translators: %1$s: demo link */
						__( 'Generate a PDF from submissions and send it to admin and the submitter\'s email. See Demo %1$s.', 'ultimate-addons-for-contact-form-7' ),
						'<a href="https://cf7addons.com/preview/contact-form-7-pdf-generator/" target="_blank" rel="noopener">'.esc_html__('Example', 'ultimate-addons-for-contact-form-7').'</a>'
					)
				),
				'pdf_generator_docs' => array(
					'id' => 'pdf_generator_docs',
					'type' => 'notice',
					'style' => 'success',
					'content' => sprintf(
						/* translators: %1$s: documentation link */
						__( 'Confused? Check our Documentation on  %1$s.', 'ultimate-addons-for-contact-form-7' ),
						'<a href="https://cf7addons.com/docs/free-addons/contact-form-7-pdf-generator/" target="_blank" rel="noopener">'.esc_html__('PDF Generator', 'ultimate-addons-for-contact-form-7').'</a>'
					)
				),
				'uacf7_enable_pdf_generator' => array(
					'id' => 'uacf7_enable_pdf_generator',
					'type' => 'switch',
					'label' => __( ' Enable PDF Generator ', 'ultimate-addons-for-contact-form-7' ),
					'label_on' => __( 'Yes', 'ultimate-addons-for-contact-form-7' ),
					'label_off' => __( 'No', 'ultimate-addons-for-contact-form-7' ),
					'default' => false,
					'field_width' => 100,
				),
				'pdf_generator_form_options_heading' => array(
					'id' => 'pdf_generator_form_options_heading',
					'type' => 'heading',
					'label' => __( 'PDF Option ', 'ultimate-addons-for-contact-form-7' ),
				),
				'uacf7_pdf_disable_header_footer' => array(
					'id' => 'uacf7_pdf_disable_header_footer',
					'type' => 'checkbox',
					'label' => __( 'Disable Header and Footer of PDF', 'ultimate-addons-for-contact-form-7' ),
					'options' => array(
						'header' => 'Disable Header',
						'footer' => 'Disable Footer'
					),
					'field_width' => 100,
					'inline' => true
				),

				'uacf7_pdf_name' => array(
					'id' => 'uacf7_pdf_name',
					'type' => 'text',
					'label' => __( 'PDF Name ', 'ultimate-addons-for-contact-form-7' ),
					'subtitle' => __( "For instance, if you enter 'website-submission' as the file name, the resulting PDF will be named 'website-submission.pdf'.", 'ultimate-addons-for-contact-form-7' ),
					'placeholder' => __( 'E.g. website-submission', 'ultimate-addons-for-contact-form-7' ),
					'field_width' => 50,

				),
				'pdf_send_to' => array(
					'id' => 'pdf_send_to',
					'type' => 'select',
					'label' => __( 'PDF Send To ', 'ultimate-addons-for-contact-form-7' ),
					'subtitle' => __( 'Choose whether you want both Mail 1 and Mail 2 users to receive the PDF as an attachment, or just one of them.', 'ultimate-addons-for-contact-form-7' ),
					'options' => array(
						'both' => 'Both',
						'mail-1' => 'Mail 1',
						'mail-2' => 'Mail 2',
					),
					'field_width' => '50'
				),
				'uacf7_customize_pdf_header' => array(
					'id' => 'uacf7_customize_pdf_header',
					'type' => 'heading',
					'label' => __( 'PDF Header Settings', 'ultimate-addons-for-contact-form-7' ),

				),
				// 'uacf7_pdf_generator_mpdf_tags' => array(
				//     'id'        => 'uacf7_pdf_generator_mpdf_tags',
				//     'type'      => 'notice',
				//     'label'     => __( 'm-PDF Tags ', 'ultimate-addons-for-contact-form-7' ),
				//     'class' => 'tf-field-class',
				//     'content' => '
				//     {PAGENO}, {DATE j-m-Y}, {nb}, {nbpg}
				//     ',
				// ),
				'pdf_header_upload_image' => array(
					'id' => 'pdf_header_upload_image',
					'type' => 'image',
					'label' => __( 'Header Image ', 'ultimate-addons-for-contact-form-7' ),

				),

				'pdf_header_color' => array(
					'id' => 'pdf_header_color',
					'type' => 'color',
					'label' => __( 'Header Content Color ', 'ultimate-addons-for-contact-form-7' ),
					'field_width' => 50,
					'class' => 'tf-field-class',
					// 'default' => '#ffffff',
					'multiple' => false,
					'inline' => true,
				),
				'pdf_header_bg_color' => array(
					'id' => 'pdf_header_bg_color',
					'type' => 'color',
					'label' => __( 'Header Background Color ', 'ultimate-addons-for-contact-form-7' ),
					'field_width' => 50,
					'class' => 'tf-field-class',
					// 'default' => '#ffffff',
					'multiple' => false,
					'inline' => true,
				),
				'customize_pdf_header' => array(
					'id' => 'customize_pdf_header',
					'label' => __( 'Header Content', 'ultimate-addons-for-contact-form-7' ),
					'subtitle' => __( 'Some tags you can use - Page numbers & date Tags : {PAGENO}, {DATE j-m-Y}, {nb}, {nbpg}. <br> Use any php <a href="https://www.php.net/manual/en/function.date.php" target="_blank">Date</a> format for date shortcode {DATE format} ', 'ultimate-addons-for-contact-form-7' ),
					'type' => 'editor',

				),
				'uacf7_customize_pdf_body' => array(
					'id' => 'uacf7_customize_pdf_body',
					'type' => 'heading',
					'label' => __( 'PDF Body Settings', 'ultimate-addons-for-contact-form-7' ),
				),

				'pdf_bg_upload_image' => array(
					'id' => 'pdf_bg_upload_image',
					'type' => 'image',
					'label' => __( 'Body Background Image ', 'ultimate-addons-for-contact-form-7' ),
				),
				'pdf_content_color' => array(
					'id' => 'pdf_content_color',
					'type' => 'color',
					'label' => __( 'Body Content Color ', 'ultimate-addons-for-contact-form-7' ),
					'field_width' => 50,
					'class' => 'tf-field-class',
					// 'default' => '#ffffff',
					'multiple' => false,
					'inline' => true,
				),
				'pdf_content_bg_color' => array(
					'id' => 'pdf_content_bg_color',
					'type' => 'color',
					'label' => __( 'Body Background Color ', 'ultimate-addons-for-contact-form-7' ),
					'field_width' => 50,
					'class' => 'tf-field-class',
					// 'default' => '#ffffff',
					'multiple' => false,
					'inline' => true,
				),



				'customize_pdf' => array(
					'id' => 'customize_pdf',
					'label' => __( 'Body Content ', 'ultimate-addons-for-contact-form-7' ),
					'subtitle' => __( 'If you wish to include extra content in the body of the PDF.', 'ultimate-addons-for-contact-form-7' ),
					'type' => 'editor',

				),
				'uacf7_pdf_form_tags' => array(
					'id' => 'uacf7_pdf_form_tags',
					'type' => 'callback',
					'function' => 'uacf7_pdf_form_tags_callback',
					'argument' => $post_id,

				),

				'uacf7_customize_pdf_footer' => array(
					'id' => 'uacf7_customize_pdf_footer',
					'type' => 'heading',
					'label' => __( 'PDF Footer Settings', 'ultimate-addons-for-contact-form-7' ),
				),

				// 'uacf7_pdf_footer_background_image' => array(
				//     'id'        => 'uacf7_pdf_footer_background_image',
				//     'type'      => 'image',
				//     'label'     => __( 'PDF Footer Background Image ', 'ultimate-addons-for-contact-form-7' ),

				// ),


				'pdf_footer_color' => array(
					'id' => 'pdf_footer_color',
					'type' => 'color',
					'label' => __( 'Footer Content Color ', 'ultimate-addons-for-contact-form-7' ),
					'class' => 'tf-field-class',
					// 'default' => '#ffffff',
					'multiple' => false,
					'inline' => true,
					'field_width' => 50,
				),

				'pdf_footer_bg_color' => array(
					'id' => 'pdf_footer_bg_color',
					'type' => 'color',
					'label' => __( 'Footer Background Color ', 'ultimate-addons-for-contact-form-7' ),
					'field_width' => 50,
					'class' => 'tf-field-class',
					// 'default' => '#ffffff',
					'multiple' => false,
					'inline' => true,
				),

				'customize_pdf_footer' => array(
					'id' => 'customize_pdf_footer',
					'label' => __( 'Footer Content', 'ultimate-addons-for-contact-form-7' ),
					'subtitle' => __( 'Some tags you can use - Page numbers & date Tags : {PAGENO}, {DATE j-m-Y}, {nb}, {nbpg}. <br> Use any php <a href="https://www.php.net/manual/en/function.date.php" target="_blank">Date</a> format for date shortcode {DATE format} ', 'ultimate-addons-for-contact-form-7' ),
					'type' => 'editor',

				),
				'uacf7_pdf_custom_css' => array(
					'id' => 'uacf7_pdf_custom_css',
					'type' => 'heading',
					'label' => __( 'Custom CSS for PDF', 'ultimate-addons-for-contact-form-7' ),
				),
				'custom_pdf_css' => array(
					'id' => 'custom_pdf_css',
					'type' => 'code_editor',

				),
			);

		/**
		 * Allow extensions to add/modify Webhook fields.
		 */
		$fields = apply_filters(
			'uacf7_pdf_generator_fields',
			$fields,
			$post_id
		);

		$pdf_generator = apply_filters( 'uacf7_post_meta_options_pdf_generator_pro', $data = array(
			'title' => __( 'PDF Generator', 'ultimate-addons-for-contact-form-7' ),
			'icon' => 'fa-solid fa-file-pdf',
			'checked_field' => 'uacf7_enable_pdf_generator',
			'fields' => $fields
		), $post_id );

		$value['pdf_generator'] = $pdf_generator;
		return $value;
	}



	// Generate PDF and export form ultimate db
	public function uacf7_get_generated_pdf() {
		if ( ! isset( $_POST ) || empty( $_POST ) ) {
			return;
		}

		// Capability check
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Unauthorized', 403 );
		}

		$ajax_nonce = isset( $_POST['ajax_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['ajax_nonce'] ) ) : '';
		if ( empty( $ajax_nonce ) || ! wp_verify_nonce( $ajax_nonce, 'uacf7-pdf-generator' ) ) {

			wp_send_json_error( 'Security check failed', 403 );
		}

		$form_id = ! empty( $_POST['form_id'] ) ? sanitize_text_field( wp_unslash( $_POST['form_id'] ) ) : '';
		$data_id = ! empty( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		require UACF7_PATH . 'third-party/vendor/autoload.php';

		// Pdf get Meta Option
		$pdf = uacf7_get_form_option( $form_id, 'pdf_generator' );

		$enable_pdf = isset( $pdf['uacf7_enable_pdf_generator'] ) ? $pdf['uacf7_enable_pdf_generator'] : 0;
		if ( $enable_pdf != true ) {
			die;
		}

		$upload_dir = wp_upload_dir();
		$dir = $upload_dir['basedir'];
		$url = $upload_dir['baseurl'];
		global $wpdb;
		$uacf7_db = $wpdb;
		$data = $uacf7_db->get_row( $uacf7_db->prepare( "SELECT * FROM " . $uacf7_db->prefix . "uacf7_form WHERE id = %s AND form_id = %s", $data_id, $form_id ) );

		$uacf7_pdf_name          = ! empty( $pdf['uacf7_pdf_name'] ) ? $pdf['uacf7_pdf_name'] : get_the_title( $form_id );
		$disable_header          = ! empty( $pdf['uacf7_pdf_disable_header_footer'] ) && in_array( 'header', $pdf['uacf7_pdf_disable_header_footer'] ) ? true : false;
		$disable_footer          = ! empty( $pdf['uacf7_pdf_disable_header_footer'] ) && in_array( 'footer', $pdf['uacf7_pdf_disable_header_footer'] ) ? true : false;
		$customize_pdf           = ! empty( $pdf['customize_pdf'] ) ? $pdf['customize_pdf'] : '';
		$pdf_bg_upload_image     = ! empty( $pdf['pdf_bg_upload_image'] ) ? $pdf['pdf_bg_upload_image'] : '';
		$customize_pdf_header    = ! empty( $pdf['customize_pdf_header'] ) ? $pdf['customize_pdf_header'] : '';
		$pdf_header_upload_image = ! empty( $pdf['pdf_header_upload_image'] ) ? $pdf['pdf_header_upload_image'] : '';
		$pdf_header_img_height   = ! empty( $pdf['pdf_header_img_height'] ) ? $pdf['pdf_header_img_height'] : '';
		$pdf_header_img_width    = ! empty( $pdf['pdf_header_img_width'] ) ? $pdf['pdf_header_img_width'] : '';
		$pdf_header_img_aline    = ! empty( $pdf['pdf_header_img_aline'] ) ? $pdf['pdf_header_img_aline'] : '';
		$customize_pdf_footer    = ! empty( $pdf['customize_pdf_footer'] ) ? $pdf['customize_pdf_footer'] : '';
		$custom_pdf_css          = ! empty( $pdf['custom_pdf_css'] ) ? $pdf['custom_pdf_css'] : '';
		$pdf_content_color       = ! empty( $pdf['pdf_content_color'] ) ? $pdf['pdf_content_color'] : '000';
		$pdf_content_bg_color    = ! empty( $pdf['pdf_content_bg_color'] ) ? $pdf['pdf_content_bg_color'] : '';
		$pdf_header_color        = ! empty( $pdf['pdf_header_color'] ) ? $pdf['pdf_header_color'] : '#fff';
		$pdf_header_bg_color     = ! empty( $pdf['pdf_header_bg_color'] ) ? $pdf['pdf_header_bg_color'] : '#382673';
		$pdf_footer_color        = ! empty( $pdf['pdf_footer_color'] ) ? $pdf['pdf_footer_color'] : '#fff';
		$pdf_footer_bg_color     = ! empty( $pdf['pdf_footer_bg_color'] ) ? $pdf['pdf_footer_bg_color'] : '#5D5676';
		$pdf_bg_upload_image     = ! empty( $pdf_bg_upload_image ) ? 'background-image: url("' . esc_attr( $pdf_bg_upload_image ) . '");' : '';
		$pdf_header_upload_image = ! empty( $pdf_header_upload_image ) ? '<img src="' . esc_attr( $pdf_header_upload_image ) . '" style="height: 60; max-width: 100%; ">' : '';

		$mpdf = $this->create_mpdf_instance();


		// PDF Style
		$pdf_style = ' <style>
            body {
                 ' . $pdf_bg_upload_image . '
                background-repeat:no-repeat;
                background-image-resize: 6; 
				background-color: #F8F7FD;
            }
            .pdf-header{
                height: 60px;   
                background-color: ' . esc_attr( $pdf_header_bg_color ) . ';
                color : ' . esc_attr( $pdf_header_color ) . '; 
				padding: 10px 25px;
            }
			.pdf-header p{
				margin: 0;
			}
            .pdf-footer{ 
                background-color: ' . esc_attr( $pdf_footer_bg_color ) . ';
                color : ' . esc_attr( $pdf_footer_color ) . '; 
				padding: 10px 25px;
            }
            .pdf-content{ 
			 ' . $pdf_bg_upload_image . '
                background-repeat:no-repeat;
                background-image-resize: 6; 
				background-color: #F8F7FD;
                background-color: ' . esc_attr( $pdf_content_bg_color ) . ';
                color : ' . esc_attr( $pdf_content_color ) . ';
                padding: 20px;
                height: 100%;
            }
            .pdf-content table{  
				width: 100%; 
				border-collapse: collapse; 
				border: 1px dashed rgb(227, 227, 227) ;
				background-color: #F8F7FD;
				padding: 10px 15px;
				margin-top: 15px;
				border-radius: 10px !important;
			}
			.pdf-content tr {
				padding: 10px;
				margin-lef: 10px;
				margin-right: 10px;
			}
			
			.pdf-content tr td{ 
				padding-left: 15px;
				text-align: left;
				border-bottom: 1px solid #F0EEF6;
				display: flex;
				justify-content: flex-start;
				align-items: center;
			} 
			pdf-content tr td:first-child{
				min-width: 25%;
			}
			.pdf-content tr:last-child td{
				border-bottom: 0;
			}
            .header-logo{
				text-align: ' . esc_attr( $pdf_header_img_aline ) . '; 
				width: 20%;
				float: left;
			}
			.header-content{ 
				float: right;
				width: 80%;
				text-align: right;
			}
            ' . $custom_pdf_css . '
        </style>';

		// PDF Header checked( 'on', $disable_header );
		if ( $disable_header != true ) {
			$mpdf->SetHTMLHeader( '
            <div class="pdf-header"  >
                    <div class="header-logo">
                        ' . $pdf_header_upload_image . '
                    </div>    
                    <div class="header-content">
                    ' .  $customize_pdf_header . '
                    </div>
            </div>
            ' );
		}


		// PDF Footer
		if ( $disable_footer != true ) {
			$mpdf->SetHTMLFooter( '<div class="pdf-footer">' . $customize_pdf_footer . '</div>' );
		}

		$replace_key = [];
		$repeaters = [];
		$repeater_value = [];
		$replace_value = [];
		$uploaded_files = [];

		// Call UACF7_DATABASE Class
		$uacf7_DB = null;
		$ContactForm = WPCF7_ContactForm::get_instance( $form_id );
		$form_fields = $ContactForm->scan_form_tags();

		$encryptionKey = function_exists( 'uacf7_get_signature_encryption_key' ) ? uacf7_get_signature_encryption_key() : 'AES-256-CBC';
		$uacf7_signature_tag = [];
		$uacf7_file_tag = [];

		if ( class_exists( 'UACF7_DATABASE' ) ) {
			$uacf7_DB = new UACF7_DATABASE();
		}

		// Get and store all uacf7_signature tags 
		foreach ( $form_fields as $field ) {
			if ( $field->type == 'uacf7_signature*' || $field->type == 'uacf7_signature' ) {
				$uacf7_signature_tag[] = $field->name;
			}
		}

		// Get and store all CF7 File tags 
		foreach ( $form_fields as $field ) {
			if ( $field->type == 'file*' || $field->type == 'file' ) {
				$uacf7_file_tag[] = $field->name;
			}
		}

		$form_value = json_decode( $data->form_value );
		foreach ( $form_value as $key => $value ) {
			// Repeater value gate
			if ( strpos( $key, '__' ) !== false ) {
				$name_parts = explode( '__', $key );
				if ( is_array( $name_parts ) ) {
					$repeater_value[ $name_parts[0] ][ $name_parts[1] ] = $name_parts[0];
				}
			}

			if ( strpos( $key, "_count" ) !== false ) {
				$repeaters[] = str_replace( '_count', '', $key );
			}

			// Signature Image Decrypt form Database Addon
			if ( in_array( $key, $uacf7_signature_tag ) && $uacf7_DB != null ) {
				$pathInfo = pathinfo( $value );
				$extension = strtolower( isset( $pathInfo['extension'] ) ? $pathInfo['extension'] : '' );

				$decryptedData = $uacf7_DB->decrypt_and_display( $dir . $value, $encryptionKey );

				if ( ! empty( $decryptedData ) ) {
					$base64_sig = 'data:image/png;base64,' . base64_encode( $decryptedData );
					if ( ! empty( $customize_pdf ) && preg_match( '/<img[^>]*src=[\'"]\s*\[' . preg_quote( $key, '/' ) . '\]\s*[\'"][^>]*>/i', $customize_pdf ) ) {
						$value = $base64_sig;
					} else {
						$value = '<img src="' . $base64_sig . '" style="max-width:200px;height:auto;" />';
					}
				}
			}

			//File tags URL set in the value
			if ( in_array( $key, $uacf7_file_tag ) ) {
				$value = $url . $value;
			}

			$replace_key[] = '[' . $key . ']';
			if ( is_array( $value ) ) {
				$data = '';
				$count_value = count( $value );
				for ( $x = 0; $x < $count_value; $x++ ) {
					if ( $x == 0 ) {
						$data .= $value[ $x ];
					} else {
						$data .= ', ' . $value[ $x ];
					}

				}
				$value = $data;
			}
			if ( ! in_array( $key, $uacf7_signature_tag ) && is_string( $value ) ) {
				$value = $this->sanitize_pdf_template_value( $value );
			}
			$replace_value[] = $value;
		}
		// Repeater value
		if ( ! empty( $repeaters ) && is_array( $repeaters ) ) {
			$repeater_data = apply_filters( 'uacf7_pdf_generator_replace_data', $repeater_value, $repeaters, $customize_pdf );
			if ( ! empty( $repeater_data['replace_re_value'] ) && is_array( $repeater_data['replace_re_value'] ) ) {
				foreach ( $repeater_data['replace_re_value'] as $r_idx => $r_val ) {
					if ( is_string( $r_val ) ) {
						$repeater_data['replace_re_value'][ $r_idx ] = $this->sanitize_pdf_template_value( $r_val );
					}
				}
			}
			$customize_pdf = str_replace( $repeater_data['replace_re_key'], $repeater_data['replace_re_value'], $customize_pdf );
		}


		$pdf_content = str_replace( $replace_key, $replace_value, $customize_pdf );
		$pdf_content = apply_filters( 'uacf7_pdf_generator_replace_condition_data', $pdf_content, $form_id, $form_value );
		$pdf_content = $this->sanitize_pdf_content_urls( $pdf_content );

		$mpdf->SetTitle( $uacf7_pdf_name );

		$mpdf->WriteHTML( $pdf_style, \Mpdf\HTMLParserMode::HEADER_CSS );

		// PDF Footer Content
		$mpdf->WriteHTML( '<div class="pdf-content">' . nl2br( $this->makeLinksClickable($pdf_content) ) . '   </div>' );

		// Write to private temp storage (random folder) and hand out a one-time,
		// admin-only download link instead of a public, predictable file URL.
		$safe_pdf_name = sanitize_file_name( $uacf7_pdf_name );
		if ( empty( $safe_pdf_name ) ) {
			$safe_pdf_name = 'submission-' . time();
		}
		$pdf_dir = UACF7_PDF_Storage::new_tmp_path( $safe_pdf_name . '.pdf' );
		if ( empty( $pdf_dir ) ) {
			wp_send_json( array( 'status' => 'error', 'message' => __( 'Could not create the PDF file.', 'ultimate-addons-for-contact-form-7' ) ) );
		}

		$mpdf->Output( $pdf_dir, 'F' ); // Dwonload

		$pdf_url = UACF7_PDF_Storage::create_download_link( $pdf_dir, $safe_pdf_name . '.pdf', 'manage_options' );
		if ( empty( $pdf_url ) ) {
			UACF7_PDF_Storage::delete_tmp_file( $pdf_dir );
			wp_send_json( array( 'status' => 'error', 'message' => __( 'Could not create the PDF file.', 'ultimate-addons-for-contact-form-7' ) ) );
		}

		wp_send_json(
			array(
				'status' => 'success',
				'url' => $pdf_url
			)
		);

		die();
	}

	function uacf7_wpcf7_mail_components( $components, $form = null, $mail = null ) {


		$wpcf7 = WPCF7_ContactForm::get_current();

		// Pdf get Meta Option
		$pdf = uacf7_get_form_option( $wpcf7->id(), 'pdf_generator' );

		$enable_pdf = isset( $pdf['uacf7_enable_pdf_generator'] ) ? $pdf['uacf7_enable_pdf_generator'] : 0;
        $enable_pdf_download = isset( $pdf['uacf7_enable_pdf_form_download'] ) ? $pdf['uacf7_enable_pdf_form_download'] : 0;

		$pdf_send_to = isset( $pdf['pdf_send_to'] ) ? $pdf['pdf_send_to'] : '';
		if ( ( $pdf_send_to == 'mail-1' && $mail->name() == 'mail_2' ) || ( $pdf_send_to == 'mail-2' && $mail->name() == 'mail' ) ) {
			return $components;
		}
		if ( $enable_pdf == true ) {
			$submission = WPCF7_Submission::get_instance();
			$contact_form_data = $submission->get_posted_data();
			$files = $submission->uploaded_files();

			require UACF7_PATH . 'third-party/vendor/autoload.php';
			$upload_dir = wp_upload_dir();
			$time_now = time();
			$dir = $upload_dir['basedir'];
			$upload_dir = wp_upload_dir();
			$url = $upload_dir['baseurl'];
			$uploaded_files = [];

			global $wp_filesystem;
			if ( empty( $wp_filesystem ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
				WP_Filesystem();
			}

			foreach ( array_keys( $files ) as $file_key ) {
				$uploaded_files[] = $file_key;
			}

			// Scan form tags to detect signature fields
			$uacf7_signature_tags = [];
			foreach ( $wpcf7->scan_form_tags() as $form_tag ) {
				if ( $form_tag->type === 'uacf7_signature' || $form_tag->type === 'uacf7_signature*' ) {
					$uacf7_signature_tags[] = $form_tag->name;
				}
			}

			//  
			$uacf7_pdf_name = ! empty( $pdf['uacf7_pdf_name'] ) ? $pdf['uacf7_pdf_name'] : sanitize_text_field( get_the_title( $wpcf7->id() ) );
			$disable_header = ! empty( $pdf['uacf7_pdf_disable_header_footer'] ) && in_array( 'header', $pdf['uacf7_pdf_disable_header_footer'] ) ? true : false;
			$disable_footer = ! empty( $pdf['uacf7_pdf_disable_header_footer'] ) && in_array( 'footer', $pdf['uacf7_pdf_disable_header_footer'] ) ? true : false;
			$customize_pdf = ! empty( $pdf['customize_pdf'] ) ? $pdf['customize_pdf'] : '';
			$pdf_bg_upload_image = ! empty( $pdf['pdf_bg_upload_image'] ) ? $pdf['pdf_bg_upload_image'] : '';
			$customize_pdf_header = ! empty( $pdf['customize_pdf_header'] ) ? $pdf['customize_pdf_header'] : '';
			$pdf_header_upload_image = ! empty( $pdf['pdf_header_upload_image'] ) ? $pdf['pdf_header_upload_image'] : '';
			$pdf_header_img_height = ! empty( $pdf['pdf_header_img_height'] ) ? $pdf['pdf_header_img_height'] : '';
			$pdf_header_img_width = ! empty( $pdf['pdf_header_img_width'] ) ? $pdf['pdf_header_img_width'] : '';
			$pdf_header_img_aline = ! empty( $pdf['pdf_header_img_aline'] ) ? $pdf['pdf_header_img_aline'] : '';
			$customize_pdf_footer = ! empty( $pdf['customize_pdf_footer'] ) ? $pdf['customize_pdf_footer'] : '';
			$custom_pdf_css = ! empty( $pdf['custom_pdf_css'] ) ? $pdf['custom_pdf_css'] : '';
			$pdf_content_color = ! empty( $pdf['pdf_content_color'] ) ? $pdf['pdf_content_color'] : '#000';
			$pdf_content_bg_color = ! empty( $pdf['pdf_content_bg_color'] ) ? $pdf['pdf_content_bg_color'] : '';
			$pdf_header_color = ! empty( $pdf['pdf_header_color'] ) ? $pdf['pdf_header_color'] : '#fff';
			$pdf_header_bg_color = ! empty( $pdf['pdf_header_bg_color'] ) ? $pdf['pdf_header_bg_color'] : '#382673';
			$pdf_footer_color = ! empty( $pdf['pdf_footer_color'] ) ? $pdf['pdf_footer_color'] : '#fff';
			$pdf_footer_bg_color = ! empty( $pdf['pdf_footer_bg_color'] ) ? $pdf['pdf_footer_bg_color'] : '#5D5676';
			$pdf_bg_upload_image = ! empty( $pdf_bg_upload_image ) ? 'background-image: url("' . esc_attr( $pdf_bg_upload_image ) . '");' : '';
			$pdf_header_upload_image = ! empty( $pdf_header_upload_image ) ? '<img src="' . esc_attr( $pdf_header_upload_image ) . '" style="height: 60; max-width: 100%; ">' : '';
		
			$mpdf = $this->create_mpdf_instance();
			$replace_key = [];

			// PDF Style
			$pdf_style = ' <style>
                body {
                    ' . $pdf_bg_upload_image . '
                    background-repeat:no-repeat;
                    background-image-resize: 6; 
					background-color: #F8F7FD;
                }
                .pdf-header{
                    height: 60px;   
                    background-color: ' . esc_attr( $pdf_header_bg_color ) . ';
                    color : ' . esc_attr( $pdf_header_color ) . '; 
					padding: 10px 25px;
                }
				.pdf-header p{
					margin: 0;
				}
                .pdf-footer{ 
                    background-color: ' . esc_attr( $pdf_footer_bg_color ) . ';
                    color : ' . esc_attr( $pdf_footer_color ) . '; 
					padding: 10px 25px;
                }
                .pdf-content{ 
				 ' . $pdf_bg_upload_image . '
					background-repeat:no-repeat;
					background-image-resize: 6; 
					background-color: #F8F7FD;
                    background-color: ' . esc_attr( $pdf_content_bg_color ) . ';
                    color : ' . esc_attr( $pdf_content_color ) . ';
                    padding: 20px;
                    height: 100%;
                }
                .pdf-content table{  
                    width: 100%; 
                    border-collapse: collapse; 
                    border: 1px dashed rgb(227, 227, 227) ;
					background-color: #F8F7FD;
					padding: 10px 15px;
					margin-top: 15px;
					border-radius: 10px !important;
                }
				.pdf-content tr {
					padding: 10px;
					margin-lef: 10px;
					margin-right: 10px;
				}
				
                .pdf-content tr td{ 
                    padding-left: 15px;
                    text-align: left;
					border-bottom: 1px solid #F0EEF6;
					display: table-cell !important;  
    				vertical-align: middle !important;
                } 
				pdf-content tr td:first-child{
					min-width: 25%;
				}
				.pdf-content tr:last-child td{
					border-bottom: 0;
				}
                .header-logo{
                    text-align: ' . esc_attr( $pdf_header_img_aline ) . '; 
                    width: 20%;
					float: left;
                }
                .header-content{ 
					float: right;
                    width: 80%;
					text-align: right;
                }
                ' . $custom_pdf_css . '
            </style>';
			$replace_value = [];
			// PDF Header
			if ( $disable_header != true ) {
				$mpdf->SetHTMLHeader( '
                <div class="pdf-header"  >
                        <div class="header-logo"  >
                            ' . $pdf_header_upload_image . '
                        </div>    
                        <div class="header-content">
                        ' . $customize_pdf_header . '
                        </div>
                </div>
                ' );
			}

			// PDF Footer
			if ( $disable_footer != true ) {
				$mpdf->SetHTMLFooter( '<div class="pdf-footer">' . $customize_pdf_footer . '</div>' );
			}

			$repeater_value = [];
			foreach ( $contact_form_data as $key => $value ) {
				if ( ! in_array( $key, $uploaded_files ) ) {
					$replace_key[] = '[' . $key . ']';

					// Repeater value gate
					if ( strpos( $key, '__' ) !== false ) {
						$name_parts = explode( '__', $key );
						if ( is_array( $name_parts ) ) {
							$repeater_value[ $name_parts[0] ][ $name_parts[1] ] = $name_parts[0];
						}
					}

					if ( is_array( $value ) ) {

						$data = '';
						$count_value = count( $value );
						for ( $x = 0; $x < $count_value; $x++ ) {
							if ( $x == 0 ) {
								$data .= $value[ $x ];
							} else {
								$data .= ', ' . $value[ $x ];
							}

						}
						$value = $data;
					}
					if ( is_string( $value ) ) {
						$value = $this->sanitize_pdf_template_value( $value );
					}
					$replace_value[] = $value;
				}

			}

			foreach ( $files as $file_key => $file ) {

				if ( ! empty( $file ) ) {

					// Handle signature files securely: do NOT copy plaintext image to public uploads directory
					if ( in_array( $file_key, $uacf7_signature_tags, true ) ) {
						$sig_file = is_array( $file ) ? reset( $file ) : $file;
						if ( is_string( $sig_file ) && file_exists( $sig_file ) && is_readable( $sig_file ) ) {
							$sig_bytes = @file_get_contents( $sig_file );
							if ( ! empty( $sig_bytes ) ) {
								$base64_sig = 'data:image/png;base64,' . base64_encode( $sig_bytes );
								$replace_key[] = '[' . $file_key . ']';
								if ( ! empty( $customize_pdf ) && preg_match( '/<img[^>]*src=[\'"]\s*\[' . preg_quote( $file_key, '/' ) . '\]\s*[\'"][^>]*>/i', $customize_pdf ) ) {
									$replace_value[] = $base64_sig;
								} else {
									$replace_value[] = '<img src="' . $base64_sig . '" style="max-width:200px;height:auto;" />';
								}
							}
						}
						continue;
					}

					if ( in_array( $file_key, $uploaded_files ) ) {

						$file = is_array( $file ) ? reset( $file ) : $file;
						
						if ( ! uacf7_is_safe_uploaded_file( $file ) ) {
							continue;
						}
						
						if (
							! is_string( $file ) ||
							! file_exists( $file ) ||
							! is_readable( $file )
						) {
							continue;
						}

						$filename = wp_basename( $file );

						/*
						* Sanitize the filename before making the security decision.
						*/
						$safe_filename = sanitize_file_name( $filename );

						if ( empty( $safe_filename ) ) {
							continue;
						}

						/*
						* Validate the final filename that will actually be written.
						*/
						$file_type = wp_check_filetype(
							$safe_filename,
							array(
								'jpg|jpeg|jpe' => 'image/jpeg',
								'png'          => 'image/png',
								'gif'          => 'image/gif',
								'webp'         => 'image/webp',
								'pdf'          => 'application/pdf',
								'txt'          => 'text/plain',
								'doc'          => 'application/msword',
								'docx'         => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
							)
						);

						if ( empty( $file_type['ext'] ) || empty( $file_type['type'] ) ) {
							continue;
						}

						$ext = strtolower( $file_type['ext'] );

						$image_types = [ 'jpg', 'jpeg', 'png', 'gif', 'webp' ];
						$is_image    = in_array( $ext, $image_types, true );

						/*
						 * Images are only needed while mPDF renders them: copy them to private
						 * temp storage (deleted after the mail is sent). Other files are linked
						 * from inside the PDF, so they are kept, but under an unguessable random
						 * folder instead of a predictable time()-key-name path.
						 */
						$destination_path = $is_image
							? UACF7_PDF_Storage::new_tmp_path( $safe_filename )
							: UACF7_PDF_Storage::new_attachment_path( $safe_filename );

						if ( empty( $destination_path ) ) {
							continue;
						}

						// Prefer WordPress filesystem methods for managed uploads; PHP copy() is kept only as a fallback
						// when WP_Filesystem is unavailable for direct temp or remote paths.
						if ( ! function_exists( 'WP_Filesystem' ) ) {
							require_once ABSPATH . 'wp-admin/includes/file.php';
						}

						$copy_success = false;

						if ( WP_Filesystem() ) {
							global $wp_filesystem;
							if ( $wp_filesystem instanceof WP_Filesystem_Base ) {
								$copy_success = $wp_filesystem->copy( $file, $destination_path, true, FS_CHMOD_FILE );
							}
						}

						if ( ! $copy_success && file_exists( $file ) ) {
							$copy_success = copy( $file, $destination_path );
						}

						if ( ! $copy_success ) {
							// Do not leave the empty random folder behind.
							$destination_folder = dirname( $destination_path );
							if ( file_exists( $destination_folder . '/index.php' ) ) {
								wp_delete_file( $destination_folder . '/index.php' );
							}
							@rmdir( $destination_folder );
							continue;
						}

						if ( $is_image ) {
							self::$generated_files[] = $destination_path;
						}

						// Local uploads URL: the safe mPDF HTTP client resolves it straight from disk,
						// so the image renders even though the temp folder denies web access.
						$file_url  = UACF7_PDF_Storage::path_to_url( $destination_path );
						$file_path = $destination_path;

						$replace_key[] = '[' . $file_key . ']';

						if ( $is_image ) {

							// Show image preview in PDF
							$replace_value[] = '<img src="' . esc_url( $file_url ) . '" style="max-width:200px;height:auto;" />';

						} else {

							// File info
							$filename = basename( $file_url );
							$filesize = file_exists( $file_path ) ? size_format( filesize( $file_path ) ) : '';

							$replace_value[] = '
							<div style="margin-bottom:10px;">
								<strong>' . esc_html( $filename ) . '</strong>' .
								( $filesize ? ' <span style="font-size:11px;color:#666;">(' . esc_html( $filesize ) . ')</span>' : '' ) .
								'<br>
								<a href="' . esc_url( $file_url ) . '" 
								style="
									display:inline-block;
									margin-top:4px;
									padding:6px 12px;
									background:#382673;
									color:#fff;
									text-decoration:none;
									border-radius:4px;
									font-size:11px;
								">
									Download File
								</a>
							</div>';
						}
					}
				}
			}

			// Repeater value
			$uacf7_repeaters = isset( $contact_form_data['_uacf7_repeaters'] ) ? $contact_form_data['_uacf7_repeaters'] : '';
			$uacf7_repeaters = is_array( $uacf7_repeaters ) ? reset( $uacf7_repeaters ) : $uacf7_repeaters;
			$uacf7_repeaters = is_string( $uacf7_repeaters ) ? sanitize_text_field( $uacf7_repeaters ) : '';
			if ( ! empty( $uacf7_repeaters ) ) {
				$repeaters = json_decode( $uacf7_repeaters );

				if ( is_array( $repeaters ) || is_object( $repeaters ) ) {
					$repeater_data = apply_filters( 'uacf7_pdf_generator_replace_data', $repeater_value, $repeaters, $customize_pdf );
					if ( ! empty( $repeater_data['replace_re_value'] ) && is_array( $repeater_data['replace_re_value'] ) ) {
						foreach ( $repeater_data['replace_re_value'] as $r_idx => $r_val ) {
							if ( is_string( $r_val ) ) {
								$repeater_data['replace_re_value'][ $r_idx ] = $this->sanitize_pdf_template_value( $r_val );
							}
						}
					}
					$customize_pdf = str_replace( $repeater_data['replace_re_key'], $repeater_data['replace_re_value'], $customize_pdf );
				}
			}

			$pdf_content = str_replace( $replace_key, $replace_value, $customize_pdf );
			// Replace extranal data using this content;

			$pdf_content = apply_filters( 'uacf7_pdf_generator_replace_condition_data', $pdf_content, $wpcf7->id(), $contact_form_data );
			$pdf_content = $this->sanitize_pdf_content_urls( $pdf_content );

			// Replace PDF Name
			$uacf7_pdf_name = str_replace( $replace_key, $replace_value, $uacf7_pdf_name );

			$mpdf->SetTitle( $uacf7_pdf_name );

			$mpdf->WriteHTML( $pdf_style, \Mpdf\HTMLParserMode::HEADER_CSS );
			
			// PDF Footer Content
			$mpdf->WriteHTML( '<div class="pdf-content">' . nl2br( $pdf_content) . '   </div>' );

			$safe_pdf_name = sanitize_file_name( $uacf7_pdf_name );
			if ( empty( $safe_pdf_name ) ) {
				$safe_pdf_name = 'submission-' . time();
			}
			// Private temp storage: {pdf-tmp}/{random32}/{pdf-name}.pdf. The random folder makes
			// the path unguessable; the readable file name is kept for the mail attachment.
			$pdf_dir = UACF7_PDF_Storage::new_tmp_path( $safe_pdf_name . '.pdf' );
			if ( empty( $pdf_dir ) ) {
				return $components;
			}

			$mpdf->Output( $pdf_dir, 'F' );

			// Deleted in cleanup_generated_files() after the mail is sent or has failed.
			self::$generated_files[] = $pdf_dir;

			if ( $enable_pdf_download && '' === self::$pdf_url ) {
				// One-time download link for this submitter only (served by UACF7_PDF_Storage::handle_download()).
				$download_url = UACF7_PDF_Storage::create_download_link( $pdf_dir, $safe_pdf_name . '.pdf' );
				if ( $download_url ) {
					self::$pdf_url       = $download_url;
					self::$download_file = $pdf_dir;
				}
			}

			$components['attachments'][] = $pdf_dir;
		}
		return $components;

	}

	/**
	 * Create and configure an mPDF instance with a safe SSRF-protected HTTP client.
	 *
	 * @param array $config
	 * @return \Mpdf\Mpdf
	 */
	public function create_mpdf_instance( $config = [] ) {
		if ( ! class_exists( '\Mpdf\Mpdf' ) && defined( 'UACF7_PATH' ) && file_exists( UACF7_PATH . 'third-party/vendor/autoload.php' ) ) {
			require_once UACF7_PATH . 'third-party/vendor/autoload.php';
		}

		$default_config = [
			'fontdata'                   => [
				'dejavuserifcond' => [
					'R' => 'DejaVuSansCondensed.ttf',
				],
			],
			'mode'                       => 'utf-8',
			'default_font'               => 'dejavusanscond',
			'margin_header'              => 0,
			'margin_footer'              => 0,
			'format'                     => 'A4',
			'margin_left'                => 0,
			'margin_right'               => 0,
			'margin_top'                 => 25,
			'curlAllowUnsafeSslRequests' => false,
		];

		$merged_config = array_merge( $default_config, $config );

		$safe_http_client = new UACF7_Mpdf_Safe_Http_Client();
		$container        = new \Mpdf\Container\SimpleContainer( [
			'httpClient' => $safe_http_client,
		] );

		return new \Mpdf\Mpdf( $merged_config, $container );
	}

	/**
	 * Neutralize any unsafe/SSRF image sources or CSS URLs in rendered HTML before passing to mPDF.
	 *
	 * @param string $html
	 * @return string
	 */
	public function sanitize_pdf_content_urls( $html ) {
		if ( ! is_string( $html ) || empty( $html ) || ! class_exists( 'UACF7_Mpdf_Safe_Http_Client' ) ) {
			return $html;
		}

		// Sanitize src attributes in tags: <img src="..."/>
		$html = preg_replace_callback( '/(<(?:img|image|source)\s+[^>]*src\s*=\s*["\'])(https?:\/\/[^"\']+)(["\'][^>]*>)/i', function( $matches ) {
			$url      = $matches[2];
			$is_local = UACF7_Mpdf_Safe_Http_Client::url_to_local_path( $url );
			$is_safe  = UACF7_Mpdf_Safe_Http_Client::is_safe_url( $url );
			if ( ! $is_local && ! $is_safe ) {
				return $matches[1] . '' . $matches[3];
			}
			return $matches[0];
		}, $html );

		// Sanitize CSS url(...)
		$html = preg_replace_callback( '/(url\s*\(\s*["\']?)(https?:\/\/[^"\'\)\s]+)(["\']?\s*\))/i', function( $matches ) {
			$url      = $matches[2];
			$is_local = UACF7_Mpdf_Safe_Http_Client::url_to_local_path( $url );
			$is_safe  = UACF7_Mpdf_Safe_Http_Client::is_safe_url( $url );
			if ( ! $is_local && ! $is_safe ) {
				return $matches[1] . '' . $matches[3];
			}
			return $matches[0];
		}, $html );

		return $html;
	}

	/**
	 * Sanitize user-submitted form values before PDF template replacement.
	 * Neutralizes mPDF control markers, dangerous stream wrappers, and HTML/SVG markup.
	 *
	 * @param mixed $value
	 * @return string
	 */
	public function sanitize_pdf_template_value( $value ) {
		if ( ! is_string( $value ) ) {
			return $value;
		}

		// 1. Strip mPDF internal object markers
		$clean_val = str_replace( array( "\xbb\xa4\xac", "\xc2\xbb\xc2\xa4\xc2\xac", '»¤¬' ), '', $value );
		$clean_val = preg_replace( '/\bobjattr\s*=/i', '', $clean_val );

		// 2. Strip dangerous stream wrappers and protocols (defense-in-depth against file read/SSRF)
		$clean_val = preg_replace( '#(?::/)?(?:php|file|phar|data|expect|ftp|gopher|dict|ldap)://#i', '', $clean_val );

		// 3. Neutralize SSRF targets if the submitted value is a URL pointing to private/loopback/metadata IP
		$trimmed = trim( $clean_val );
		if ( preg_match( '#^https?://#i', $trimmed ) ) {
			if ( class_exists( 'UACF7_Mpdf_Safe_Http_Client' ) ) {
				$is_local = UACF7_Mpdf_Safe_Http_Client::url_to_local_path( $trimmed );
				$is_safe  = UACF7_Mpdf_Safe_Http_Client::is_safe_url( $trimmed );
				if ( ! $is_local && ! $is_safe ) {
					$clean_val = '';
				}
			}
		}

		// 4. Entity-encode HTML tags (Neutralizes <svg>, <image>, and arbitrary tags)
		return esc_html( $clean_val );
	}

	public function makeLinksClickable($text) {
		$pattern = '/(https?:\/\/[^\s]+)/';
		
		return preg_replace($pattern, '<a href="$1">$1</a>', $text);
	}


	// Import Export 
	public function uacf7_post_meta_import_export_pdf_generator( $imported_data, $form_id ) {
		if ( isset( $imported_data['pdf_generator'] ) && function_exists( 'uacf7_import_export_file_upload' ) ) {
			$imported_data['pdf_generator']['pdf_bg_upload_image'] = uacf7_import_export_file_upload( $imported_data['pdf_generator']['pdf_bg_upload_image'] );
		}
		if ( isset( $imported_data['pdf_generator'] ) && function_exists( 'uacf7_import_export_file_upload' ) ) {
			$imported_data['pdf_generator']['pdf_header_upload_image'] = uacf7_import_export_file_upload( $imported_data['pdf_generator']['pdf_header_upload_image'] );
		}
		return $imported_data;
	}


}

new UACF7_PDF_GENERATOR();
