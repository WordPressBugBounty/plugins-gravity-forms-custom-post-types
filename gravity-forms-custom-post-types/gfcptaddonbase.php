<?php

if ( ! class_exists( 'GFCPTAddonBase' ) ) {

	/*
	 * Base class for the GFCPT Addon. All common code is in here and differences per version are overrided
	 */

	class GFCPTAddonBase {

		protected $_has_tag_inputs = false;
		protected $_included_js;
		protected $_tag_inputs = array();
		protected $_tag_map = array();
		protected $_tag_terms = array();


		/*
		 * Main initilize method for wiring up all the hooks
		 */
		public function init() {
			//alter the way forms are rendered by inserting taxomony dropdowns,radios and checkboxes
			add_filter( 'gform_pre_render', array( &$this, 'setup_form' ) );

			//alter the way forms are rendered by the admin too!
			add_filter( 'gform_admin_pre_render', array( &$this, 'setup_form' ) );

			//alter the form for submission - this is mainly for checkboxes
			add_filter( 'gform_pre_submission_filter', array( &$this, 'setup_form' ) );

			add_filter( 'gform_form_post_get_meta', array( $this, 'setup_form_on_export' ) );

			//set the post type when saving a post
			add_filter( "gform_post_data", array( &$this, 'set_post_values' ), 10, 2 );

			if ( class_exists( 'gform_update_post' ) ) {
				remove_filter( 'gform_after_submission', array(
					'gform_update_post',
					'delete_custom_taxonomy_save'
				), 1, 2 );
			}

			//intercept the form save and save any taxonomy links if needed
			add_action( 'gform_after_create_post', array( $this, 'save_taxonomies' ), 10, 3 );

			//enqueue scripts to the page
			add_action( 'gform_enqueue_scripts', array( $this, 'enqueue_form_scripts' ), 10, 2 );
			add_action( 'gform_register_init_scripts', array( $this, 'register_init_scripts' ), 10, 2 );

			add_filter( "gform_preview_styles", array( &$this, 'preview_print_styles' ), 10, 2 );

			add_filter( 'gform_entry_field_value', array( $this, 'display_term_name_on_entry_detail' ), 10, 4 );
			add_filter( 'gform_entries_field_value', array( $this, 'display_term_name_on_entry_list' ), 10, 4 );
			add_filter( 'gform_export_field_value', array( $this, 'display_term_name_on_export' ), 10, 4 );

			add_filter( 'gform_entry_field_value', array( $this, 'display_post_title_on_entry_detail' ), 10, 4 );
			add_filter( 'gform_entries_field_value', array( $this, 'display_post_title_on_entry_list' ), 10, 4 );
			add_filter( 'gform_export_field_value', array( $this, 'display_post_title_on_export' ), 10, 4 );


		}

		/*
		 * Setup the form with any taxonomies etc
		 */
		function setup_form( $form ) {

			if ( empty( $form['fields'] ) ) {
				return $form;
			}

			//loop thru all fields
			foreach ( $form['fields'] as &$field ) {

				//see if the field is using a taxonomy
				$taxonomy = $this->get_field_taxonomy( $field );

				if ( $taxonomy ) {
					$this->setup_taxonomy_field( $field, $taxonomy );
					continue;
				}

				//if its a select then check if we have set a post type
				if ( $field['type'] == 'select' ) {

					$post_type = $this->get_field_post_type( $field );

					if ( $post_type ) {
						$this->setup_post_type_field( $field, $post_type );
						continue;
					}

				}
			}

			return $form;
		}

		function setup_form_on_export( $form ) {

			if ( in_array( rgpost( 'action' ), array( 'rg_select_export_form', 'gf_process_export' ) ) ) {
				$form = $this->setup_form( $form );
			}

			return $form;
		}

		function register_init_scripts( $form ) {

			$inputs     = array();
			$taxonomies = array();

			foreach ( $form['fields'] as $field ) {

				if ( ! $this->has_tax_enhanced_ui( $field ) ) {
					continue;
				}

				$inputs[] = array(
					'input'    => sprintf( '#input_%d_%d', $form['id'], $field->id ),
					'taxonomy' => $field->saveToTaxonomy
				);

				if ( ! array_key_exists( $field->saveToTaxonomy, $taxonomies ) ) {
					$taxonomies[ $field->saveToTaxonomy ] = get_terms( $field->saveToTaxonomy, 'orderby=name&hide_empty=0&fields=names' );
				}

			}

			if ( empty( $inputs ) ) {
				return;
			}

			$script = '
				if( typeof gfcpt_tag_inputs == "undefined" ) { window.gfcpt_tag_inputs = { "tag_inputs" : [] }; }
				if( typeof gfcpt_tag_taxonomies == "undefined" ) { window.gfcpt_tag_taxonomies = {}; }
				var gfcptCurrentInputs = ' . json_encode( $inputs ) . ';
				for ( input in gfcptCurrentInputs ) {
				    if( gfcptCurrentInputs.hasOwnProperty( input ) ) {
						gfcpt_tag_inputs.tag_inputs.push( gfcptCurrentInputs[ input ] );
				    }
				}
				var gfcptCurrentTaxonomies = ' . json_encode( $taxonomies ) . ';
				for ( taxonomy in gfcptCurrentTaxonomies ) {
				    if( gfcptCurrentTaxonomies.hasOwnProperty( taxonomy ) ) {
						gfcpt_tag_taxonomies[ taxonomy ] = gfcptCurrentTaxonomies[ taxonomy ];
				    }
				}
				init_tagit_script();
				';


			GFFormDisplay::add_init_script( $form['id'], 'gfcpt_tagit', GFFormDisplay::ON_PAGE_RENDER, $script );

		}

		function enqueue_form_scripts( $form ) {

			if ( ! $this->has_tax_enhanced_ui( $form ) ) {
				return;
			}

			wp_register_style( 'gfcpt_jquery_ui_theme', plugins_url( 'css/custom/jquery-ui-1.8.16.custom.css', __FILE__ ) );
			wp_enqueue_style( 'gfcpt_jquery_ui_theme' );

			wp_register_style( 'gfcpt_tagit_css', plugins_url( 'css/jquery.tagit.css', __FILE__ ) );
			wp_enqueue_style( 'gfcpt_tagit_css' );

			wp_enqueue_script( 'jquery-ui-core' );
			wp_enqueue_script( 'jquery-ui-widget' );
			wp_enqueue_script( 'jquery-ui-autocomplete' );

			wp_register_script( 'gfcpt_tagit_js', plugins_url( 'js/tag-it.js', __FILE__ ), array( 'jquery-ui-widget' ) );
			wp_enqueue_script( 'gfcpt_tagit_js' );

			wp_register_script( 'gfcpt_tagit_init_js', plugins_url( 'js/tag-it.init.js', __FILE__ ), array( 'gfcpt_tagit_js' ), false, true );
			wp_enqueue_script( 'gfcpt_tagit_init_js' );

		}

		function has_tax_enhanced_ui( $form_or_field ) {

			if ( is_a( $form_or_field, 'GF_Field' ) ) {
				if ( $form_or_field->get_input_type() == 'text' && $form_or_field->saveToTaxonomy && $form_or_field->taxonomyEnhanced ) {
					return true;
				}
			} else if ( is_array( rgar( $form_or_field, 'fields' ) ) ) {
				foreach ( $form_or_field['fields'] as $field ) {
					if ( $this->has_tax_enhanced_ui( $field ) ) {
						return true;
					}
				}
			}

			return false;
		}


		function preview_print_styles( $styles, $form ) {
			return array_merge( $styles, array( 'gfcpt_jquery_ui_theme', 'gfcpt_tagit_css' ) );
		}

		/*
		 * Set the post values (if neccessary)
		 */
		function set_post_values( $post_data, $form ) {

			//check if the form saves a post
			if ( $this->is_form_a_post_form( $form ) ) {
				$target_post_type = $this->get_form_post_type( $form );

				if ( $target_post_type ) {
					$post_data["post_type"] = $target_post_type;
				}

				//then check if we have set a parent
				$parent_post_id = $this->get_form_parent_post_id( $form );

				if ( $parent_post_id > 0 ) {
					$post_data["post_parent"] = $parent_post_id;
				}
			}

			return $post_data;

		}

		/*
		 * Checks if a form includes a 'post field'
		 */
		function is_form_a_post_form( $form ) {
			foreach ( $form["fields"] as $field ) {
				if ( in_array( $field["type"],
					array(
						"post_category",
						"post_title",
						"post_content",
						"post_excerpt",
						"post_tags",
						"post_custom_fields",
						"post_image"
					) ) ) {
					return true;
				}
			}

			return false;
		}

		/*
		 * override this to get the post type for a form
		 */
		function get_form_post_type( $form ) {
			return null;
		}

		/*
		 * override this to get the taxonomy for a field
		 */
		function get_field_taxonomy( $field ) {
			return null;
		}

		/*
		 * override this to get the post type for a field
		 */
		function get_field_post_type( $field ) {
			return null;
		}

		/*
		 * override this to get the parent Id for a form
		 */
		function get_form_parent_post_id( $form ) {
			return 0;
		}

		/**
		 * Resolve a submitted parent post ID to a post this field actually offered.
		 *
		 * The value arrives straight from the request. Gravity Forms only protects a choice field from tampering
		 * while state validation applies, and GF_Field::is_state_validation_supported() turns that off whenever the
		 * field allows dynamic population or has validateState disabled. On such a form an unauthenticated submitter
		 * could otherwise set the new post's parent to any post ID on the site, including private and draft posts.
		 *
		 * The allowed set is rebuilt on the server from the field's own choices, so it honours every gfcpt_* filter
		 * that shaped the rendered options.
		 *
		 * @param mixed    $parent_id The submitted parent post ID.
		 * @param GF_Field $field     The field the value was submitted for.
		 *
		 * @return int The validated post ID, or 0 when the value was not one of the field's choices.
		 */
		public function validate_parent_post_id( $parent_id, $field ) {

			if ( ! is_scalar( $parent_id ) ) {
				return 0;
			}

			// Only a canonical post ID is considered: absint() would read "-10" and "10 OR 1=1" as 10.
			$parent_id = trim( (string) $parent_id );

			if ( $parent_id === '' || ! ctype_digit( $parent_id ) ) {
				return 0;
			}

			$parent_id = (int) $parent_id;

			if ( ! $parent_id ) {
				return 0;
			}

			$post_type = $this->get_field_post_type( $field );

			if ( ! $post_type ) {
				return 0;
			}

			$choices = rgar( $field, 'choices' );

			// setup_form() populates choices on gform_pre_submission_filter; rebuild them if anything skipped that.
			if ( ! is_array( $choices ) || empty( $choices ) ) {
				$choices = $this->load_post_type_choices( $post_type, '', $field );
			}

			foreach ( $choices as $choice ) {
				if ( (int) rgar( $choice, 'value' ) === $parent_id ) {
					return $parent_id;
				}
			}

			return 0;
		}

		function get_taxonomies( $form_id, $args = array() ) {

			$args = wp_parse_args( $args, array(
				'public'   => true,
				'_builtin' => false
			) );

			$args       = gf_apply_filters( 'gfcpt_tax_args', array( $form_id ), $args, $form_id );
			$taxonomies = get_taxonomies( $args, 'objects' );

			return $taxonomies;
		}

		function get_post_types( $form_id, $args = array() ) {

			$args = wp_parse_args( $args, array(
				'public' => true
			) );

			$args       = gf_apply_filters( 'gfcpt_post_type_args', array( $form_id ), $args, $form_id );
			$post_types = get_post_types( $args, 'objects' );

			return $post_types;
		}

	/*
	 * setup a field if it is linked to a post type
	 */
	function setup_post_type_field( &$field, $post_type ) {
		$first_choice             = isset( $field['choices'][0]['text'] ) ? $field['choices'][0]['text'] : '';
		$field['choices']         = $this->load_post_type_choices( $post_type, $first_choice, $field );
		$field->enableChoiceValue = true;
	}

		function load_post_type_choices( $post_type, $first_choice, $field ) {
			$choices = array();
			$posts   = $this->load_posts_hierarchical( $post_type, $field->formId, $field->id );
			if ( $first_choice === '' || $first_choice === 'First Choice' ) {
				// if no default option is specified, dynamically create based on post type name
				$post_type_obj = get_post_type_object( $post_type );
				$choices[]     = array(
					'text'  => "-- select a {$post_type_obj->labels->singular_name} --",
					'value' => ''
				);
			} else {
				$choices[] = array( 'text' => $first_choice, 'value' => '' );
			}

			foreach ( $posts as $post ) {
				$choices[] = array( 'value' => $post->ID, 'text' => $post->post_title );
			}

			return $choices;
		}

		/*
		 * Get a hierarchical list of posts
		 */
		function load_posts_hierarchical( $post_type, $form_id, $field_id ) {
			$args  = gf_apply_filters( 'gfcpt_get_posts_args', array( $form_id, $field_id ), array(
				'post_type'   => $post_type,
				'numberposts' => - 1,
				'orderby'     => $post_type == 'page' ? 'menu_order' : 'title',
				'order'       => $post_type == 'page' ? null : 'ASC',
				'post_status' => 'publish'
			) );
			$posts = get_posts( $args );

			return $this->walk_posts( $posts );
		}

		/*
		 * Helper function to recursively 'walk' the posts
		 */
		function walk_posts( $input_array, $parent_id = 0, &$out_array = array(), $level = 0 ) {
			foreach ( $input_array as $item ) {
				if ( $item->post_parent == $parent_id ) {
					$item->post_title = str_repeat( '--', $level ) . $item->post_title;
					$out_array[]      = $item;
					$this->walk_posts( $input_array, $item->ID, $out_array, $level + 1 );
				}
			}

			return $out_array;
		}

		/*
		 * setup a field if it is linked to a taxonomy
		 */
		function setup_taxonomy_field( &$field, $taxonomy ) {

			// Setting up $field['choices'] on non choice based fields breaks default value selection
			// after GF 2.5.5.4. See HS#25737
			if  ( ! rgar( $field, 'choices' ) ) {
				return;
			}

			// Choices check is not sufficient in cases where choices were accidentally saved to non-choice fields.
			if ( ! in_array( $field->get_input_type(), array( 'select', 'multiselect', 'radio', 'checkbox' ), true ) ) {
				// This clears any choices stored on non-choice based fields due to an earlier bug in GF+CPT. See HS#25737
				$field['choices'] = '';
				return;
			}

			$first_choice             = rgars( $field, 'choices/0/text' );
			$field['choices']         = $this->load_taxonomy_choices( $taxonomy, $field['type'], $first_choice, $field );
			$field->enableChoiceValue = true;

			//now check if we are dealing with a checkbox list and do some extra magic
			if ( $field['type'] == 'checkbox' ) {

				$inputs = array();

				$counter = 0;
				//recreate the inputs so they are captured correctly on form submission
				foreach ( $field['choices'] as $choice ) {

					//thanks to Peter Schuster for the help on this fix
					$counter ++;
					if ( $counter % 10 == 0 ) {
						$counter ++;
					}

					$id       = $field['id'] . '.' . $counter;
					$inputs[] = array( 'label' => $choice['text'], 'id' => $id );
				}

				$field['inputs'] = $inputs;

			}
		}

		/*
		 * Load any taxonomy terms
		 */
		function load_taxonomy_choices( $taxonomy, $type, $first_choice, $field ) {
			$choices = array();

			if ( in_array( $field->get_input_type(), gf_apply_filters( array(
				'gfcpt_hierarchical_display',
				$field->formId,
				$field->fieldId
			), array( 'select', 'multiselect' ) ) ) ) {

				$terms = $this->load_taxonomy_hierarchical( $taxonomy, $field );

				if ( $field->get_input_type() == 'select' ) {
					if ( $first_choice !== '' && $first_choice !== 'First Choice' && empty( $field->placeholder ) ) {
						// if no default option is specified, dynamically create based on taxonomy name
						$taxonomy  = get_taxonomy( $taxonomy );
						$choices[] = array(
							'text'  => "-- select a {$taxonomy->labels->singular_name} --",
							'value' => ''
						);
					}
				}

			} else {
				$args = gf_apply_filters( 'gfcpt_taxonomy_args', array( $field->formId, $field->id ), array(
					'taxonomy'   => $taxonomy,
					'orderby'    => 'name',
					'hide_empty' => 0
				), $field );

				$terms = get_terms( $args );
			}

			if ( ! isset( $terms->errors ) ) {
				foreach ( $terms as $term ) {
					$choices[] = array( 'value' => $term->term_id, 'text' => $term->name );
				}
			}

			return $choices;
		}

		/*
		 * Get a hierarchical list of taxonomies
		 */
		function load_taxonomy_hierarchical( $taxonomy, $field ) {

			$args = gf_apply_filters( 'gfcpt_taxonomy_args', array( $field->formId, $field->id ), array(
				'taxonomy'     => $taxonomy,
				'orderby'      => 'name',
				'hierarchical' => 1,
				'hide_empty'   => 0
			), $field );

			$terms = get_categories( $args );

			if ( array_key_exists( "errors", $terms ) ) {
				return $terms;
			} else {
				$parent = isset( $args['parent'] ) ? $args['parent'] : 0;

				return $this->walk_terms( $terms, $parent );
			}

		}

		/*
		 * Helper function to recursively 'walk' the taxonomy terms
		 */
		function walk_terms( $input_array, $parent_id = 0, &$out_array = array(), $level = 0 ) {
			foreach ( $input_array as $item ) {
				if ( $item->parent == $parent_id ) {
					$item->name  = str_repeat( '--', $level ) . $item->name;
					$out_array[] = $item;
					$this->walk_terms( $input_array, $item->term_id, $out_array, $level + 1 );
				}
			}

			return $out_array;
		}

		/*
		 * Loop through all fields and save any linked taxonomies
		 */
		function save_taxonomies( $post_id, $entry, $form ) {

			// Check if the submission contains a WordPress post
			if ( isset ( $entry['post_id'] ) ) {

				$this->delete_custom_taxonomies( $entry, $form );

				foreach ( $form['fields'] as &$field ) {

					$taxonomy = $this->get_field_taxonomy( $field );

					if ( ! $taxonomy ) {
						continue;
					}

					$this->save_taxonomy_field( $field, $entry, $taxonomy );
				}
			}
		}

		/**
		 * Remove Custom Taxonomies
		 *
		 * @return    void
		 * @author  ekaj
		 */
		public function delete_custom_taxonomies( $entry, $form ) {
			// Check if the submission contains a WordPress post
			if ( ! empty( $entry['post_id'] ) ) {
				foreach ( $form['fields'] as &$field ) {
					$taxonomy = rgar( $field, 'populateTaxonomy' );

					if ( $taxonomy ) {
						wp_set_object_terms( $entry['post_id'], null, $taxonomy );
					}
				}
			}
		}

		/*
		 * Save linked taxonomies for a sinle field
		 */
		function save_taxonomy_field( &$field, $entry, $taxonomy ) {

			$terms = array();

			switch ( $field->get_input_type() ) {
				case 'multiselect':

					$value = $entry[ $field->id ];
					$terms = json_decode( $value );

					if ( ! is_array( $terms ) ) {
						$terms = explode( ',', $value );
					}

					$terms = array_map( 'intval', $terms );

					break;

				case 'checkbox':

					foreach ( $field['inputs'] as $input ) {
						$term = (int) $entry[ (string) $input['id'] ];
						if ( $term ) {
							$terms[] = $term;
						}
					}

					break;
				case 'text':
					$terms = $this->sanitize_submitted_terms( rgar( $entry, (string) $field->id ), $field );
					break;
				default:
					$terms = (int) $entry[ $field->id ];
			}

			if ( ! empty ( $terms ) ) {
				$append_terms = (bool) apply_filters( 'gfcpt_append_terms', true, $field, $entry, $taxonomy );
				$append_terms = (bool) apply_filters( sprintf( 'gfcpt_append_terms_%d', $field->formId ), $append_terms, $field, $entry, $taxonomy );
				$append_terms = (bool) apply_filters( sprintf( 'gfcpt_append_terms_%d_%d', $field->formId, $field->id ), $append_terms, $field, $entry, $taxonomy );
				wp_set_object_terms( $entry['post_id'], $terms, $taxonomy, $append_terms );
			}

		}

		/**
		 * Turn a submitted comma-separated tag value into the terms that may be created from it.
		 *
		 * This value comes from a public submission and wp_set_object_terms() creates any term that does not exist
		 * yet, so the list is trimmed, de-duplicated and bounded rather than passed through as submitted.
		 *
		 * @param mixed    $value The submitted field value.
		 * @param GF_Field $field The field the value was submitted for.
		 *
		 * @return array The term names to save.
		 */
		public function sanitize_submitted_terms( $value, $field ) {

			if ( ! is_string( $value ) || $value === '' ) {
				return array();
			}

			$form_id = (int) rgar( $field, 'formId' );
			$field_id = rgar( $field, 'id' );

			// WordPress stores term names in a 200 character column; anything longer is truncated rather than dropped.
			$max_terms  = (int) gf_apply_filters( array( 'gfcpt_max_terms', $form_id, $field_id ), 50, $field );
			$max_length = (int) gf_apply_filters( array( 'gfcpt_max_term_length', $form_id, $field_id ), 200, $field );

			$terms = array();

			foreach ( explode( ',', $value ) as $term ) {

				$term = trim( $term );

				if ( $term === '' ) {
					continue;
				}

				if ( $max_length > 0 && function_exists( 'mb_substr' ) ) {
					$term = mb_substr( $term, 0, $max_length );
				} elseif ( $max_length > 0 ) {
					$term = substr( $term, 0, $max_length );
				}

				$terms[] = $term;

				if ( $max_terms > 0 && count( $terms ) >= $max_terms ) {
					break;
				}
			}

			return array_values( array_unique( $terms ) );
		}

		/**
		 * @param mixed    $term_id The term ID stored in the entry.
		 * @param GF_Field $field   The field the value belongs to.
		 * @param bool     $escape  Whether to escape the term name for HTML output. Pass false when the caller
		 *                          escapes (GF's get_value_entry_detail()) or outputs to a non-HTML format (export).
		 *
		 * @return mixed The term name, or the value unchanged when this field is not populated by a taxonomy.
		 */
		function get_term_name( $term_id, $field, $escape = true ) {

			$return = $term_id;

			if ( $field->populateTaxonomy && ! empty( $term_id ) ) {
				$term = get_term( (int) $term_id, $field->populateTaxonomy );
				// get_term() returns null for a term that no longer exists; reading ->name on it is fatal on PHP 8.
				if ( $term && ! is_wp_error( $term ) ) {
					// GF escapes the entry value before gform_entry[ies]_field_value and echoes the filtered result
					// raw, so a substituted name must be escaped here or it reaches the admin unescaped.
					$return = $escape ? esc_html( $term->name ) : $term->name;
				}
			}

			return $return;
		}

		/**
		 * @param $value
		 * @param \GF_Field $field
		 * @param $entry
		 * @param $form
		 *
		 * @return mixed|string
		 */
		function display_term_name_on_entry_detail( $value, $field, $entry, $form, $escape = true ) {

			if ( $field->populateTaxonomy && in_array( $field->get_input_type(), array( 'checkbox', 'multiselect' ) ) ) {
				$values = GFFormsModel::get_lead_field_value( $entry, $field );
				if ( $field->get_input_type() === 'multiselect' ) {
					$values = json_decode( $values );
				}
				if ( ! is_array( $values ) ) {
					return $value;
				}
				foreach ( $values as &$_value ) {
					// get_value_entry_detail() escapes each item itself; escaping here would double-encode.
					$_value = $this->get_term_name( $_value, $field, false );
				}
				return $field->get_value_entry_detail( $values );
			}

			return $this->get_term_name( $value, $field, $escape );
		}

		function display_term_name_on_entry_list( $value, $form_id, $field_id, $entry = null, $escape = true ) {

			if ( is_numeric( $field_id ) ) {
				$form  = GFAPI::get_form( $form_id );
				$value = $this->display_term_name_on_entry_detail( $value, GFAPI::get_field( $form, $field_id ), $entry, $form, $escape );
			}

			return $value;
		}

		function display_term_name_on_export( $value, $form_id, $field_id, $entry = null ) {
			// Exports are not HTML; escaping here would write entities into the CSV.
			return $this->display_term_name_on_entry_list( $value, $form_id, $field_id, $entry, false );
		}

		/**
		 * @param mixed    $post_id The post ID stored in the entry.
		 * @param GF_Field $field   The field the value belongs to.
		 * @param bool     $escape  Whether to escape the post title for HTML output. Pass false when the value is
		 *                          headed somewhere that is not HTML, such as an export.
		 *
		 * @return mixed The post title, or the value unchanged when this field is not populated by a post type.
		 */
		function get_post_title( $post_id, $field, $escape = true ) {

			if ( $field && $field->populatePostType && ! empty( $post_id ) ) {
				$post = get_post( $post_id );

				if ( ! $post ) {
					return $post_id;
				}

				// A post title submitted by an unauthenticated visitor only passes through kses, which still allows
				// anchors and other markup, and GF echoes this filter's result into the admin unescaped.
				return $escape ? esc_html( $post->post_title ) : $post->post_title;
			}

			return $post_id;
		}

		function display_post_title_on_entry_detail( $value, $field, $entry, $form, $escape = true ) {
			return $this->get_post_title( $value, $field, $escape );
		}

		function display_post_title_on_entry_list( $value, $form_id, $field_id, $entry = null, $escape = true ) {

			if ( is_numeric( $field_id ) ) {
				$field = GFFormsModel::get_field( GFAPI::get_form( $form_id ), $field_id );
				$value = $this->get_post_title( $value, $field, $escape );
			}

			return $value;
		}

		function display_post_title_on_export( $value, $form_id, $field_id, $entry = null ) {
			// Exports are not HTML; escaping here would write entities into the CSV.
			return $this->display_post_title_on_entry_list( $value, $form_id, $field_id, $entry, false );
		}

	}
}
