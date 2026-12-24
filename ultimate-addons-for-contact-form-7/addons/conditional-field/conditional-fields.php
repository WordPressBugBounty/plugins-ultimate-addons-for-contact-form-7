<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class UACF7_CF {

	private $hidden_fields = array();

	public $invalid_field_key = null;

	/*
	 * Construct function
	 */
	public function __construct() {

		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_cf_admin_script' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_cf_frontend_script' ) );
		add_action( 'wpcf7_init', array( __CLASS__, 'add_shortcodes' ) );
		add_action( 'admin_init', array( $this, 'tag_generator' ) );


		add_filter( 'wpcf7_contact_form_properties', array( $this, 'uacf7_properties' ), 10, 2 );

		add_action( 'wpcf7_form_hidden_fields', array( $this, 'uacf7_form_hidden_fields' ), 10, 1 );

		add_filter( 'wpcf7_posted_data', array( $this, 'remove_hidden_post_data' ) );
		add_filter( 'wpcf7_validate', array( $this, 'skip_validation_for_hidden_fields' ), 20, 2 );
		add_filter( 'wpcf7_acceptance', array( $this, 'skip_hidden_acceptance' ), 20, 2 );
		
		add_action( 'wpcf7_config_validator_validate', array( $this, 'uacf7_config_validator_validate' ) );

		add_action( 'wpcf7_before_send_mail', array( $this, 'uacf7_conditional_mail_properties' ) );

		add_filter( 'uacf7_post_meta_options', array( $this, 'uacf7_post_meta_options_conditional_field' ), 11, 2 );
		add_filter( 'uacf7_pdf_generator_replace_condition_data', array( $this, 'uacf7_condition_replace_pdf' ), 11, 3 );

		// add_filter( 'wpcf7_load_js', '__return_false' );

	}

	public function enqueue_cf_admin_script() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && is_string( $screen->id ) && false !== strpos( $screen->id, 'wpcf7' ) ) {
			wp_enqueue_script( 'uacf7-cf-script', UACF7_ADDONS . '/conditional-field/js/cf-script.js', array( 'jquery' ), UACF7_VERSION, true );
		}
	}

	public function enqueue_cf_frontend_script() {
		wp_enqueue_script( 'uacf7-cf-script', UACF7_ADDONS . '/conditional-field/js/uacf7-cf-script.js', array( 'jquery' ), UACF7_VERSION, true );
		wp_localize_script( 'uacf7-cf-script', 'uacf7_cf_object', $this->get_forms() );
	}

	public function uacf7_post_meta_options_conditional_field( $value, $post_id ) {

		$conditional = apply_filters( 'uacf7_post_meta_options_conditional_field_pro', $data = array(
			'title' => __( 'Conditional Fields', 'ultimate-addons-for-contact-form-7' ),
			'icon' => 'fa-solid fa-fan',
			'checked_field' => 'conditional_repeater',
			'fields' => array(
				'conditional_heading' => array(
					'id'    => 'conditional_heading',
					'type'  => 'heading',
					'label' => __('Conditional Fields Settings','ultimate-addons-for-contact-form-7'),
					'subtitle' => sprintf(
						/* translators: %1$s: Link to the Conditional Fields example/demo. */
						__(
							'Show or hide Contact Form 7 fields based on Conditional Logic. See Demo %1$s.',
							'ultimate-addons-for-contact-form-7'
						),
						'<a href="' . esc_url( 'https://cf7addons.com/preview/contact-form-7-conditional-fields/' ) . '" target="_blank" rel="noopener noreferrer">' .
							esc_html__( 'Example', 'ultimate-addons-for-contact-form-7' ) .
						'</a>'
					),
				),
				'conditional_field_docs' => array(
					'id'    => 'conditional_field_docs',
					'type'  => 'notice',
					'style' => 'success',
					'content' => sprintf(
						/* translators: 1: Link to Conditional Fields documentation, 2: Link to Conditional Fields Pro documentation. */
						__(
							'Confused? Check our Documentation on %1$s and %2$s.',
							'ultimate-addons-for-contact-form-7'
						),
						'<a href="' . esc_url( 'https://cf7addons.com/docs/free-addons/contact-form-7-conditional-fields/' ) . '" target="_blank" rel="noopener noreferrer">' .
							esc_html__( 'Conditional Fields', 'ultimate-addons-for-contact-form-7' ) .
						'</a>',
						'<a href="' . esc_url( 'https://cf7addons.com/docs/pro-addons/contact-form-7-conditional-fields-pro/' ) . '" target="_blank" rel="noopener noreferrer">' .
							esc_html__( 'Conditional Fields (Pro)', 'ultimate-addons-for-contact-form-7' ) .
						'</a>'
					),
				),
				'conditional_form_options_heading' => array(
					'id' => 'conditional_form_options_heading',
					'type' => 'heading',
					'label' => __( 'Conditional Option ', 'ultimate-addons-for-contact-form-7' ),
				),
				'conditional_repeater' => array(
					'id' => 'conditional_repeater',
					'type' => 'repeater',
					'label' => __( 'Setup your Conditional Logic', 'ultimate-addons-for-contact-form-7' ),
					'subtitle' => __( "The process involves selecting a field and determining its visibility (either visible or hidden) based on whether any or all specified conditions are met. These conditions are triggered by the conditional value you establish for another field.", 'ultimate-addons-for-contact-form-7' ),
					'class' => 'tf-field-class',
					'fields' => array(
						'uacf7_cf_group' => array(
							'id' => 'uacf7_cf_group',
							'type' => 'select',
							'label' => __( 'Choose Field', 'ultimate-addons-for-contact-form-7' ),
							'subtitle' => "Wrap a field with this shortcode: [conditional conditional-123][/conditional]. Replace 'conditional-123' with your specific ID.",
							'class' => 'tf-field-class',
							'options' => 'uacf7',
							'query_args' => array(
								'post_id' => $post_id,
								'specific' => 'conditional',
							),
							'field_width' => '100',
						),
						'uacf7_cf_hs' => array(
							'id' => 'uacf7_cf_hs',
							'type' => 'select',
							'label' => __( 'Visibility', 'ultimate-addons-for-contact-form-7' ),
							'subtitle' => "Select whether this field should be visible or hidden when the condition below is met.",
							'class' => 'tf-field-class',
							'options' => array(
								'show' => 'Show',
								'hide' => 'Hide',
							),
							'field_width' => '50',
						),
						'uacf7_cf_condition_for' => array(
							'id' => 'uacf7_cf_condition_for',
							'type' => 'select',
							'label' => __( 'If', 'ultimate-addons-for-contact-form-7' ),
							'subtitle' => "Choose the trigger for the condition: it should activate if 'any' one of the conditions is met or when 'all' conditions.",
							'class' => 'tf-field-class',
							'options' => array(
								'any' => 'Any',
								'all' => 'All',
							),
							'field_width' => '50',

						),
						'uacf7_cf_conditions' => array(
							'id' => 'uacf7_cf_conditions',
							'type' => 'repeater',
							'label' => __( 'Add Condition', 'ultimate-addons-for-contact-form-7' ),
							'class' => 'tf-field-class',
							'fields' => array(

								'uacf7_cf_tn' => array(
									'id' => 'uacf7_cf_tn',
									'type' => 'select',
									'label' => __( 'Conditional Field', 'ultimate-addons-for-contact-form-7' ),
									'class' => 'tf-field-class',
									'options' => 'uacf7',
									'query_args' => array(
										'post_id' => $post_id,
										'exclude_types' => [ 'submit', 'conditional' ],
									),
									'field_width' => '50',
								),
								'uacf7_cf_operator' => array(
									'id' => 'uacf7_cf_operator',
									'type' => 'select',
									'label' => __( 'is', 'ultimate-addons-for-contact-form-7' ),
									'class' => 'tf-field-class',
									'options' => array(
										'equal' => 'equal',
										'not_equal' => 'Not Equal',
										'greater_than' => 'Greater than',
										'less_than' => 'Less than',
										'greater_than_or_equal_to' => 'Greater than or equal to',
										'less_than_or_equal_to' => 'Less than or equal to',
										'starts_with' => 'Starts with',
										'ends_with' => 'Ends With',
										'contains' => 'Contains',
										'does_not_contain' => 'Does not contain'
									),
									'field_width' => '50',
								),
								'uacf7_cf_val' => array(
									'id' => 'uacf7_cf_val',
									'type' => 'text',
									'label' => 'Conditional Value',
									'subtitle' => 'Input the specific value that will trigger the condition.',
									'description' => '',
									'class' => 'tf-field-class',
								)
							),
						)
					),
				)

			),
		), $post_id );
		$value['conditional'] = $conditional;
		return $value;
	}

	/*
	 * Form tag
	 */
	public static function add_shortcodes() {
		if ( function_exists( 'wpcf7_add_form_tag' ) ) {
			wpcf7_add_form_tag( 'conditional', array( __CLASS__, 'custom_conditional_form_tag_handler' ), true );
		}
	}

	public static function custom_conditional_form_tag_handler( $tag ) {
		ob_start();
		$tag = new WPCF7_FormTag( $tag );
		?>
		<div>
			<?php $tag->content; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/*
	 * Generate tag - conditional
	 */
	public function tag_generator() {
		$tag_generator = WPCF7_TagGenerator::get_instance();

		$tag_generator->add(
			'conditional',
			__( 'Conditional Wraper', 'ultimate-addons-for-contact-form-7' ),
			[ $this, 'tg_pane_conditional' ],
			array( 'version' => '2' )
		);
	}

	static function tg_pane_conditional( $contact_form, $options ) {
		$field_types = array(
			'conditional' => array(
				'display_name' => __( 'conditional area', 'ultimate-addons-for-contact-form-7' ),
				'heading' => __( 'Generate a conditional tag to wrap the elements that can be shown conditionally.', 'ultimate-addons-for-contact-form-7' ),
				'description' => __( 'Check "Conditional Fields" tab located under the Addons for CF7 Options for additional settings. Make sure to set those, otherwise the conditions may not work correctly.', 'ultimate-addons-for-contact-form-7' ),
			),
		);

		$tgg = new WPCF7_TagGeneratorGenerator( $options['content'] );
		// $uacf7_field_type = 'conditional';
		?>

		<header class="description-box">
			<h3>
				<?php echo esc_html( $field_types['conditional']['heading'] ); ?>
			</h3>

			<p><?php
			echo wp_kses(
				$field_types['conditional']['description'],
				array(
					'a' => array( 'href' => true ),
					'strong' => array(),
				),
				array( 'http', 'https' )
			);

			?></p>
			<div class="uacf7-doc-notice">
				<?php esc_html_e('Confused? Check our Documentation on', 'ultimate-addons-for-contact-form-7'); ?>
				<a href="https://cf7addons.com/docs/free-addons/contact-form-7-conditional-fields/" target="_blank">
					<?php esc_html_e('Conditional Fields', 'ultimate-addons-for-contact-form-7'); ?>
				</a>.
			</div>
		</header>

		<div class="control-box uacf7-control-box version2">
			<?php

			$tgg->print( 'field_type', array(
				'select_options' => array(
					'conditional' => $field_types['conditional']['display_name'],
				),
			) );

			$tgg->print( 'field_name' );
			?>
		</div>

		<footer class="insert-box">
			<?php
			$tgg->print( 'insert_box_content' );

			$tgg->print( 'mail_tag_tip' );
			?>
		</footer>
		<?php
	}


	public function get_forms() {
		$args = array(
			'post_type' => 'wpcf7_contact_form',
			'posts_per_page' => -1,
		);
		$query = new WP_Query( $args );

		$forms = array();

		if ( $query->have_posts() ) :

			while ( $query->have_posts() ) :
				$query->the_post();

				$post_id = get_the_ID();

				// if($post_id != 128) continue;

				$conditional = uacf7_get_form_option( $post_id, 'conditional' );

				if ( $conditional != false ) {
					$conditional_repeater = $conditional['conditional_repeater'];
					if ( $conditional_repeater != false ) {
						$count = 0;
						$data = [];
						$field_name_map = $this->get_field_name_map( $post_id );
						// beaf_print_r($conditional_repeater);
						foreach ( $conditional_repeater as $item ) {
							$newItem = [ 
								'uacf7_cf_hs' => $item['uacf7_cf_hs'],
								'uacf7_cf_group' => $item['uacf7_cf_group'],
								'uacf7_cf_condition_for' => isset( $item['uacf7_cf_condition_for'] ) ? $item['uacf7_cf_condition_for'] : 'any',
								'uacf7_cf_conditions' => [ 
									'uacf7_cf_tn' => [],
									'uacf7_cf_operator' => [],
									'uacf7_cf_val' => [],
								],
							];

							if ( isset( $item['uacf7_cf_conditions'] ) ) {
								foreach ( $item['uacf7_cf_conditions'] as $condition ) {
									$newItem['uacf7_cf_conditions']['uacf7_cf_tn'][] = $this->normalize_condition_field_name( $condition['uacf7_cf_tn'], $field_name_map );
									$newItem['uacf7_cf_conditions']['uacf7_cf_operator'][] = $condition['uacf7_cf_operator'];
									$newItem['uacf7_cf_conditions']['uacf7_cf_val'][] = $condition['uacf7_cf_val'];
								}
								$data[] = $newItem;
							}


						}
						// uacf7_print_r($data);
						// $data = get_post_meta( get_the_ID(), 'uacf7_conditions', true );
						$forms[ $post_id ] = $data;
					}
				}


			endwhile;
			wp_reset_postdata();
		endif;

		return $forms;
	}

	/**
	 * Map of a form's field names to the input name the browser actually uses:
	 * "name[]" for a non-exclusive checkbox or a multiple select, "name" otherwise.
	 *
	 * Built from basetype so required fields ("checkbox*", "select*") are treated the
	 * same as optional ones.
	 *
	 * @param int $form_id
	 * @return array<string,string> base name => input name
	 */
	private function get_field_name_map( $form_id ) {
		$map = array();

		if ( ! class_exists( 'WPCF7_ContactForm' ) ) {
			return $map;
		}

		$contact_form = WPCF7_ContactForm::get_instance( $form_id );
		if ( ! $contact_form ) {
			return $map;
		}

		foreach ( $contact_form->scan_form_tags() as $tag ) {
			if ( empty( $tag->name ) ) {
				continue;
			}

			$options = is_array( $tag->options ) ? $tag->options : array();

			if ( 'checkbox' === $tag->basetype && ! in_array( 'exclusive', $options, true ) ) {
				$map[ $tag->name ] = $tag->name . '[]';
			} elseif ( 'select' === $tag->basetype && in_array( 'multiple', $options, true ) ) {
				$map[ $tag->name ] = $tag->name . '[]';
			} else {
				$map[ $tag->name ] = $tag->name;
			}
		}

		return $map;
	}

	/**
	 * Correct a saved condition field name to the name used in the form markup.
	 *
	 * Conditions saved while a checkbox was required were stored without "[]"
	 * (e.g. "checkbox-156"), which matches no input on the page (CF7 renders
	 * name="checkbox-156[]"), so the condition never fired.
	 *
	 * @param string $field_name
	 * @param array  $field_name_map
	 * @return string
	 */
	private function normalize_condition_field_name( $field_name, $field_name_map ) {
		if ( ! is_string( $field_name ) || $field_name === '' ) {
			return $field_name;
		}

		$base_name = rtrim( $field_name, '[]' );

		return isset( $field_name_map[ $base_name ] ) ? $field_name_map[ $base_name ] : $field_name;
	}

	public function uacf7_properties( $properties, $cfform ) {

		if ( ! is_admin() || ( defined( 'DOING_AJAX' ) && DOING_AJAX ) ) {

			$form = $properties['form'];

			$form_parts = preg_split( '/(\[\/?conditional(?:\]|\s.*?\]))/', $form, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_DELIM_CAPTURE );

			ob_start();

			$stack = array();

			foreach ( $form_parts as $form_part ) {
				if ( substr( $form_part, 0, 13 ) == '[conditional ' ) {
					$tag_parts = explode( ' ', rtrim( $form_part, ']' ) );

					array_shift( $tag_parts );

					$tag_id = $tag_parts[0];
					$tag_html_type = 'div';

					array_push( $stack, $tag_html_type );

					echo '<div class="uacf7_conditional ' . esc_attr( $tag_id ) . '">';
				} else if ( $form_part == '[/conditional]' ) {
					echo '</' . esc_attr(array_pop( $stack )) . '>';
				} else {
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Preserve the CF7 form markup while rebuilding the conditional-field wrapper.
					echo $form_part;
				}
			}

			$properties['form'] = ob_get_clean();
		}
		return $properties;
	}
	

	function skip_validation_for_hidden_fields( $result, $tags ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- CF7 handles request validation before hidden-field processing.
		if ( isset( $_POST ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- CF7 handles request validation before hidden-field processing.
			$this->set_hidden_fields_arrays( $_POST );
		}

		$invalid_fields = $result->get_invalid_fields();
		$return_result  = new WPCF7_Validation();

		if ( count( $this->hidden_fields ) === 0 || ! is_array( $invalid_fields ) || count( $invalid_fields ) === 0 ) {
			return $result;
		}

		// Normalize hidden field names (strip [] if exists)
		$normalized_hidden_fields = array_map( function( $field ) {
			return rtrim( $field, '[]' );
		}, $this->hidden_fields );

		foreach ( $invalid_fields as $invalid_field_key => $invalid_field_data ) {
			$normalized_key = rtrim( $invalid_field_key, '[]' );

			if ( ! in_array( $normalized_key, $normalized_hidden_fields, true ) ) {
				$matched_tag = null;
				if ( is_array( $tags ) ) {
					foreach ( $tags as $tag ) {
						if ( $tag instanceof WPCF7_FormTag && ( $tag->name === $invalid_field_key || $tag->name === $normalized_key ) ) {
							$matched_tag = $tag;
							break;
						}
					}
				}

				if ( $matched_tag ) {
					$return_result->invalidate( $matched_tag, $invalid_field_data['reason'] );
				} else {
					$return_result->invalidate( $invalid_field_key, $invalid_field_data['reason'] );
				}
			}
		}

		return apply_filters( 'uacf7_validate', $return_result, $tags );
	}
	

	public function uacf7_form_hidden_fields( $hidden_fields ) {

		$current_form = wpcf7_get_current_contact_form();
		$current_form_id = $current_form->id();

		return array_merge( $hidden_fields, array(
			'_uacf7_hidden_conditional_fields' => '',
		) );
	}

	public function remove_hidden_post_data( $posted_data ) {

		$this->set_hidden_fields_arrays( $posted_data );

		if ( is_array( $this->hidden_fields ) && is_array( $posted_data ) ) {
			foreach ( $this->hidden_fields as $field_name ) {
				if ( is_string( $field_name ) ) {
					unset( $posted_data[ $field_name ] );
					unset( $posted_data[ rtrim( $field_name, '[]' ) ] );
				}
			}
		}

		return $posted_data;

	}

	public function set_hidden_fields_arrays( $posted_data = false ) {

		if ( false === $posted_data ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- CF7 handles request validation before hidden-field processing.
			if ( isset( $_POST['_uacf7_hidden_conditional_fields'] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- CF7 handles request validation before hidden-field processing.
				$raw_hidden = wp_unslash( $_POST['_uacf7_hidden_conditional_fields'] );
			} else {
				$submission = WPCF7_Submission::get_instance();

				if ( ! $submission ) {
					return;
				}

				$posted_data = $submission->get_posted_data();
				$raw_hidden  = isset( $posted_data['_uacf7_hidden_conditional_fields'] ) ? $posted_data['_uacf7_hidden_conditional_fields'] : '';
			}
		} elseif ( is_array( $posted_data ) && isset( $posted_data['_uacf7_hidden_conditional_fields'] ) ) {
			$raw_hidden = wp_unslash( $posted_data['_uacf7_hidden_conditional_fields'] );
		} elseif ( isset( $_POST['_uacf7_hidden_conditional_fields'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- CF7 handles request validation before hidden-field processing.
			$raw_hidden = wp_unslash( $_POST['_uacf7_hidden_conditional_fields'] );
		} else {
			$raw_hidden = '';
		}

		if ( is_string( $raw_hidden ) && '' !== $raw_hidden ) {
			$hidden_fields = json_decode( $raw_hidden, true );
		} elseif ( is_array( $raw_hidden ) ) {
			$hidden_fields = $raw_hidden;
		} else {
			$hidden_fields = array();
		}

		$this->hidden_fields = array();
		if ( is_array( $hidden_fields ) && count( $hidden_fields ) > 0 ) {
			foreach ( $hidden_fields as $field ) {
				if ( is_string( $field ) && '' !== $field && ! in_array( $field, $this->hidden_fields, true ) ) {
					$this->hidden_fields[] = $field;
				}
			}
		}

	}

	public function skip_hidden_checkbox_required( $result, $tag ) {
		return $result;
	}

	/* Skip validation for hidden file field */
	public function skip_validation_for_hidden_file_field( $result, $tag, $args = array() ) {
		return $result;
	}

	public function skip_hidden_acceptance( $accepted, $submission ) {
		if ( $accepted ) {
			return $accepted;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- CF7 handles request validation before hidden-field processing.
		if ( isset( $_POST ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- CF7 handles request validation before hidden-field processing.
			$this->set_hidden_fields_arrays( $_POST );
		}

		if ( empty( $this->hidden_fields ) ) {
			return $accepted;
		}

		$normalized_hidden_fields = array_map( function( $field ) {
			return rtrim( $field, '[]' );
		}, $this->hidden_fields );

		$contact_form = $submission->get_contact_form();
		if ( ! $contact_form ) {
			return $accepted;
		}

		$tags = $contact_form->scan_form_tags( array( 'type' => 'acceptance' ) );

		foreach ( $tags as $tag ) {
			if ( empty( $tag->name ) || $tag->has_option( 'optional' ) ) {
				continue;
			}

			// If this acceptance field is hidden, skip it
			if ( in_array( $tag->name, $normalized_hidden_fields, true ) ) {
				continue;
			}

			// This is a visible required acceptance field; check if accepted
			$value  = wpcf7_superglobal_post( $tag->name ) ? 1 : 0;
			$invert = $tag->has_option( 'invert' );

			if ( ( $invert && $value ) || ( ! $invert && ! $value ) ) {
				return false;
			}
		}

		return true;
	}

	public function uacf7_config_validator_validate( WPCF7_ConfigValidator $wpcf7_config_validator ) {

		$cf = $wpcf7_config_validator->contact_form();
		$all_group_tags = $cf->scan_form_tags();

		foreach ( $wpcf7_config_validator->collect_error_messages() as $err_type => $err ) {

			$parts = explode( '.', $err_type );

			$property = $parts[0];

			if ( $property == 'form' )
				continue;

			$sub_prop = $parts[1];
			$prop_val = $cf->prop( $property )[ $sub_prop ];

			if ( strpos( $prop_val, '[/' ) !== false ) {
				$wpcf7_config_validator->remove_error( $err_type, WPCF7_ConfigValidator::error_invalid_mailbox_syntax );
				continue;
			}
		}

		return new WPCF7_ConfigValidator( $wpcf7_config_validator->contact_form() );
	}

	/**
	 * uacf7_conditional_mail_properties Function
	 * @author Sydur Rahman
	 * @since 3.2.1
	 */
	public function uacf7_conditional_mail_properties( $WPCF7_ContactForm ) {
		$wpcf7      = WPCF7_ContactForm::get_current();
		$submission = WPCF7_Submission::get_instance();

		$uacf7_conditions     = uacf7_get_form_option( $wpcf7->id(), 'conditional' );
		$conditional_repeater = isset( $uacf7_conditions['conditional_repeater'] ) ? $uacf7_conditions['conditional_repeater'] : [];

		$posted_data = $submission->get_posted_data();

		$properties  = $submission->get_contact_form()->get_properties();
		$mail_body   = $properties['mail']['body'];
		$mail_body_2 = $properties['mail_2']['body'];

		if ( $submission && is_array( $conditional_repeater ) && ! empty( $conditional_repeater ) ) {
			foreach ( $conditional_repeater as $key => $condition ) {
				$uacf7_cf_hs            = $condition['uacf7_cf_hs'];
				$uacf7_cf_group         = $condition['uacf7_cf_group'];
				$uacf7_cf_conditions_for = $condition['uacf7_cf_condition_for'];
				$uacf7_cf_conditions    = $condition['uacf7_cf_conditions'] ?? [];
				$condition_status       = [];

				foreach ( $uacf7_cf_conditions as $key => $value ) {
					$uacf7_cf_val      = $value['uacf7_cf_val'];
					$uacf7_cf_operator = $value['uacf7_cf_operator'];
					$uacf7_cf_tn       = rtrim( $value['uacf7_cf_tn'], '[]' );

					$posted_value = $posted_data[ $uacf7_cf_tn ] ?? '';

					// Normalize to array for easier checking
					if ( ! is_array( $posted_value ) ) {
						$posted_value = [ $posted_value ];
					}

					// TRUE/FALSE for this condition
					$result = false;

					foreach ( $posted_value as $pv ) {
						switch ( $uacf7_cf_operator ) {
							case 'equal':
								if ( $pv == $uacf7_cf_val ) $result = true;
								break;

							case 'not_equal':
								if ( $pv != $uacf7_cf_val ) $result = true;
								break;

							case 'greater_than':
								if ( is_numeric( $pv ) && $pv > $uacf7_cf_val ) $result = true;
								break;

							case 'less_than':
								if ( is_numeric( $pv ) && $pv < $uacf7_cf_val ) $result = true;
								break;

							case 'greater_than_or_equal_to':
								if ( is_numeric( $pv ) && $pv >= $uacf7_cf_val ) $result = true;
								break;

							case 'less_than_or_equal_to':
								if ( is_numeric( $pv ) && $pv <= $uacf7_cf_val ) $result = true;
								break;

							case 'starts_with':
								if ( strpos( $pv, $uacf7_cf_val ) === 0 ) $result = true;
								break;

							case 'ends_with':
								if ( substr( $pv, -strlen( $uacf7_cf_val ) ) === $uacf7_cf_val ) $result = true;
								break;

							case 'contains':
								if ( strpos( $pv, $uacf7_cf_val ) !== false ) $result = true;
								break;

							case 'does_not_contain':
								if ( strpos( $pv, $uacf7_cf_val ) === false ) $result = true;
								break;
						}

						// Early exit for "any" conditions
						if ( $result && $uacf7_cf_conditions_for === 'any' ) {
							break;
						}
					}

					$condition_status[] = $result ? 'true' : 'false';
				}

				// Handle "all" vs "any"
				if ( $uacf7_cf_conditions_for === 'all' ) {
					$match = ! in_array( 'false', $condition_status, true );
				} else {
					$match = in_array( 'true', $condition_status, true );
				}

				// Apply mail body replacements
				if ( $match && $uacf7_cf_hs === 'show' ) {
					$mail_body   = preg_replace( '/\[' . $uacf7_cf_group . '\]/s', '', $mail_body );
					$mail_body   = preg_replace( '/\[\/' . $uacf7_cf_group . '\]/s', '', $mail_body );
					$mail_body_2 = preg_replace( '/\[' . $uacf7_cf_group . '\]/s', '', $mail_body_2 );
					$mail_body_2 = preg_replace( '/\[\/' . $uacf7_cf_group . '\]/s', '', $mail_body_2 );
				} else if ( $match && $uacf7_cf_hs === 'hide' ) {
					$mail_body   = preg_replace( '/\[' . $uacf7_cf_group . '\].*?\[\/' . $uacf7_cf_group . '\]/s', '', $mail_body );
					$mail_body_2 = preg_replace( '/\[' . $uacf7_cf_group . '\].*?\[\/' . $uacf7_cf_group . '\]/s', '', $mail_body_2 );
				} else if ( ! $match ) {
					// Default: remove group if condition fails
					$mail_body   = preg_replace( '/\[' . $uacf7_cf_group . '\].*?\[\/' . $uacf7_cf_group . '\]/s', '', $mail_body );
					$mail_body_2 = preg_replace( '/\[' . $uacf7_cf_group . '\].*?\[\/' . $uacf7_cf_group . '\]/s', '', $mail_body_2 );
				}
			}

			// Save back
			$properties['mail']['body']   = $mail_body;
			$properties['mail_2']['body'] = $mail_body_2;
			$submission->get_contact_form()->set_properties( $properties );
		}
	}


	public function uacf7_condition_replace_pdf( $pdf_content, $id, $contact_form_data ) {
		$uacf7_conditions = uacf7_get_form_option( $id, 'conditional' );
		$conditional_repeater = isset( $uacf7_conditions['conditional_repeater'] ) ? $uacf7_conditions['conditional_repeater'] : array();

		$submission   = WPCF7_Submission::get_instance();
		$posted_data  = $submission ? $submission->get_posted_data() : (array) $contact_form_data;

		if ( is_array( $conditional_repeater ) && ! empty( $conditional_repeater ) ) {
			foreach ( $conditional_repeater as $condition ) {

				$uacf7_cf_hs            = $condition['uacf7_cf_hs'];
				$uacf7_cf_group         = $condition['uacf7_cf_group'];
				$uacf7_cf_conditions_for = $condition['uacf7_cf_condition_for'];
				$uacf7_cf_conditions    = $condition['uacf7_cf_conditions'] ?? [];
				$condition_status       = [];

				foreach ( $uacf7_cf_conditions as $c ) {
					$uacf7_cf_val      = $c['uacf7_cf_val'];
					$uacf7_cf_operator = $c['uacf7_cf_operator'];
					$uacf7_cf_tn       = rtrim( $c['uacf7_cf_tn'], '[]' );

					// Normalize posted value as array always
					$raw_value   = $posted_data[$uacf7_cf_tn] ?? '';
					$posted_vals = is_array( $raw_value ) ? $raw_value : ( $raw_value !== '' ? [ $raw_value ] : [] );

					// Loop through all posted values
					$matched = false;
					foreach ( $posted_vals as $posted_value ) {
						switch ( $uacf7_cf_operator ) {
							case 'equal':
								if ( $posted_value == $uacf7_cf_val ) $matched = true;
								break;
							case 'not_equal':
								if ( $posted_value != $uacf7_cf_val ) $matched = true;
								break;
							case 'greater_than':
								if ( $posted_value > $uacf7_cf_val ) $matched = true;
								break;
							case 'less_than':
								if ( $posted_value < $uacf7_cf_val ) $matched = true;
								break;
							case 'greater_than_or_equal_to':
								if ( $posted_value >= $uacf7_cf_val ) $matched = true;
								break;
							case 'less_than_or_equal_to':
								if ( $posted_value <= $uacf7_cf_val ) $matched = true;
								break;
							case 'starts_with':
								if ( substr( $posted_value, 0, strlen( $uacf7_cf_val ) ) === $uacf7_cf_val ) $matched = true;
								break;
							case 'ends_with':
								if ( substr( $posted_value, -strlen( $uacf7_cf_val ) ) === $uacf7_cf_val ) $matched = true;
								break;
							case 'contains':
								if ( strpos( $posted_value, $uacf7_cf_val ) !== false ) $matched = true;
								break;
							case 'does_not_contain':
								if ( strpos( $posted_value, $uacf7_cf_val ) === false ) $matched = true;
								break;
						}
						if ( $matched ) break; // no need to check more values
					}

					$condition_status[] = $matched ? 'true' : 'false';
				}

				// Replace content like mail logic
				if ( $uacf7_cf_conditions_for == 'all' && ! in_array( 'false', $condition_status, true ) ) {
					if ( $uacf7_cf_hs == 'show' ) {
						$pdf_content = preg_replace( '/\['.$uacf7_cf_group.'\]/s', '', $pdf_content );
						$pdf_content = preg_replace( '/\[\/'.$uacf7_cf_group.'\]/s', '', $pdf_content );
					}
				}
				elseif ( $uacf7_cf_conditions_for == 'any' && in_array( 'true', $condition_status, true ) ) {
					if ( $uacf7_cf_hs == 'show' ) {
						$pdf_content = preg_replace( '/\['.$uacf7_cf_group.'\]/s', '', $pdf_content );
						$pdf_content = preg_replace( '/\[\/'.$uacf7_cf_group.'\]/s', '', $pdf_content );
					}
				}
				else {
					$pdf_content = preg_replace( '/\['.$uacf7_cf_group.'\].*?\[\/'.$uacf7_cf_group.'\]/s', '', $pdf_content );
				}
			}
		}

		return $pdf_content;
	}




}
new UACF7_CF();