<?php
/**
 * REST_API class for updating and retrieving SEO metadata via REST API.
 *
 * Registers REST API fields for SEO data on enabled post types.
 *
 * @package PRC\Platform\Schema_SEO
 */

namespace PRC\Platform\Schema_SEO;

/**
 * REST_API class for updating and retrieving SEO metadata via REST API.
 *
 * Handles REST API field registration with get/update callbacks for core-data compatibility.
 */
class REST_API {
	/**
	 * The loader instance.
	 *
	 * @var Loader
	 */
	protected $loader;

	/**
	 * Metadata instance.
	 *
	 * @var Metadata
	 */
	protected $seo_metadata;

	/**
	 * Constructor.
	 *
	 * @param Loader $loader The loader instance.
	 */
	public function __construct( $loader ) {
		$this->loader       = $loader;
		$this->seo_metadata = new Metadata( $loader );

		$this->loader->add_action( 'rest_api_init', $this, 'register_rest_fields' );
	}

	/**
	 * Register REST API fields for enabled post types.
	 *
	 * @hook rest_api_init
	 */
	public function register_rest_fields() {
		$post_types = get_post_types( array( 'public' => true ), 'names' );
		foreach ( $post_types as $post_type ) {
			if ( post_type_supports( $post_type, 'prc-schema-seo' ) ) {
				register_rest_field(
					$post_type,
					'prc_seo_data',
					array(
						'get_callback'    => array( $this, 'get_seo_data' ),
						'update_callback' => array( $this, 'update_seo_data' ),
						'schema'          => array_merge(
							$this->get_rest_schema(),
							array(
								'context' => array( 'view', 'edit' ),
							)
						),
					)
				);
			}
		}
	}

	/**
	 * Get SEO data for REST API.
	 *
	 * In `edit` context returns raw stored values (no post-title/content fallbacks).
	 * In `view` context returns values merged with fallbacks for public display,
	 * without the IndexNow and Search Console index status.
	 *
	 * @param array            $object    Post object from REST response.
	 * @param string           $field_name Registered field name.
	 * @param \WP_REST_Request $request   REST request.
	 * @return array SEO data.
	 */
	public function get_seo_data( $object, $field_name, $request ) {
		$post_id = $object['id'];
		$context = $request instanceof \WP_REST_Request ? $request->get_param( 'context' ) : null;
		if ( null === $context || '' === $context ) {
			$context = 'view';
		}

		if ( 'edit' === $context ) {
			$seo_data = $this->seo_metadata->get_raw_seo_data( $post_id );
		} else {
			$seo_data = $this->seo_metadata->get_seo_data( $post_id );
		}

		// Index status is editorial data; view context keeps only the public SEO values.
		if ( 'edit' === $context && current_user_can( 'edit_post', $post_id ) ) {
			$submitted_at                      = get_post_meta( $post_id, '_prc_schema_seo_indexnow_submitted_at', true );
			$seo_data['indexnow_submitted_at'] = $submitted_at ? (int) $submitted_at : null;

			$gsc_data                     = get_post_meta( $post_id, Search_Console::META_KEY, true );
			$seo_data['gsc_index_status'] = is_array( $gsc_data ) && ! empty( $gsc_data ) ? $gsc_data : null;
		}

		return apply_filters( 'prc_schema_seo_rest_prepare', $seo_data, $post_id );
	}

	/**
	 * Update SEO data via REST API.
	 *
	 * @param mixed  $value  New value.
	 * @param object $object Post object.
	 * @return bool|\WP_Error True on success, WP_Error on failure.
	 */
	public function update_seo_data( $value, $object ) {
		// Check permissions.
		if ( ! current_user_can( 'edit_post', $object->ID ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'You are not allowed to update SEO data for this post.', 'prc-schema-seo' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		// Validate value is array.
		if ( ! is_array( $value ) ) {
			return new \WP_Error(
				'rest_invalid_param',
				__( 'SEO data must be an object.', 'prc-schema-seo' ),
				array( 'status' => 400 )
			);
		}

		unset( $value['indexnow_submitted_at'] );
		unset( $value['gsc_index_status'] );

		$value = $this->prepare_seo_data_for_update( $value, $object->ID );

		// Validate individual fields after stale data is normalized.
		$validation_errors = $this->validate_seo_data( $value );
		if ( ! empty( $validation_errors ) ) {
			return new \WP_Error(
				'rest_invalid_param',
				implode( ' ', $validation_errors ),
				array( 'status' => 400 )
			);
		}

		// Update meta with sanitized data.
		$this->seo_metadata->update_seo_data( $object->ID, $value );

		return true;
	}

	/**
	 * Normalize SEO data before validation and persistence.
	 *
	 * Clears stale primary term mappings and invalid OG image IDs so unrelated
	 * field edits (e.g. clearing descriptions) are not blocked by legacy data.
	 *
	 * @param array $data    SEO data to normalize.
	 * @param int   $post_id Post ID.
	 * @return array Normalized SEO data.
	 */
	private function prepare_seo_data_for_update( array $data, int $post_id ): array {
		if ( isset( $data['primary_terms'] ) && is_array( $data['primary_terms'] ) ) {
			$data['primary_terms'] = Primary_Term::prepare_for_post( $data['primary_terms'], $post_id );
		}

		if ( isset( $data['og_image'] ) && $data['og_image'] ) {
			$attachment_id = absint( $data['og_image'] );
			if ( ! wp_attachment_is_image( $attachment_id ) ) {
				$data['og_image'] = null;
			}
		}

		return $data;
	}

	/**
	 * Validate SEO data.
	 *
	 * @param array $data SEO data to validate.
	 * @return array Array of error messages.
	 */
	private function validate_seo_data( $data ) {
		$errors = array();

		// Title length.
		if ( isset( $data['title'] ) && mb_strlen( $data['title'] ) > 255 ) {
			$errors[] = __( 'Title must be 255 characters or less.', 'prc-schema-seo' );
		}

		// Description length.
		if ( isset( $data['description'] ) && mb_strlen( $data['description'] ) > 500 ) {
			$errors[] = __( 'Description must be 500 characters or less.', 'prc-schema-seo' );
		}

		// OG title length.
		if ( isset( $data['og_title'] ) && mb_strlen( $data['og_title'] ) > 255 ) {
			$errors[] = __( 'Open Graph title must be 255 characters or less.', 'prc-schema-seo' );
		}

		// OG description length.
		if ( isset( $data['og_description'] ) && mb_strlen( $data['og_description'] ) > 500 ) {
			$errors[] = __( 'Open Graph description must be 500 characters or less.', 'prc-schema-seo' );
		}

		// OG image attachment ID.
		if ( isset( $data['og_image'] ) && $data['og_image'] ) {
			$attachment_id = absint( $data['og_image'] );
			if ( ! wp_attachment_is_image( $attachment_id ) ) {
				$errors[] = __( 'Open Graph image must be a valid image attachment.', 'prc-schema-seo' );
			}
		}

		// Schema type.
		if ( isset( $data['schema_type'] ) ) {
			$allowed_types = apply_filters(
				'prc_schema_seo_allowed_schema_types',
				array( 'Article', 'NewsArticle', 'BlogPosting', 'Report', 'WebPage', 'Person', 'Event', 'Course', 'Dataset', 'Quiz' ),
				''
			);
			if ( ! in_array( $data['schema_type'], $allowed_types, true ) ) {
				$errors[] = sprintf(
					/* translators: %s: comma-separated list of allowed schema types */
					__( 'Schema type must be one of: %s.', 'prc-schema-seo' ),
					implode( ', ', $allowed_types )
				);
			}
		}

		// Canonical URL.
		if ( isset( $data['canonical_url'] ) && ! empty( $data['canonical_url'] ) ) {
			$url = esc_url_raw( $data['canonical_url'] );
			if ( empty( $url ) ) {
				$errors[] = __( 'Canonical URL must be a valid URL.', 'prc-schema-seo' );
			}
		}

		// Primary terms mapping validation.
		if ( isset( $data['primary_terms'] ) && is_array( $data['primary_terms'] ) ) {
			$primary_term_errors = Primary_Term::validate( $data['primary_terms'] );
			$errors              = array_merge( $errors, $primary_term_errors );
		}

		return $errors;
	}

	/**
	 * Get REST API schema for SEO data.
	 *
	 * @return array REST schema.
	 */
	private function get_rest_schema() {
		return array(
			'type'        => 'object',
			'description' => __( 'SEO metadata for the post.', 'prc-schema-seo' ),
			'properties'  => array(
				'title'                 => array(
					'type'        => array( 'string', 'null' ),
					'description' => __( 'Custom SEO title.', 'prc-schema-seo' ),
				),
				'description'           => array(
					'type'        => array( 'string', 'null' ),
					'description' => __( 'Meta description.', 'prc-schema-seo' ),
				),
				'og_title'              => array(
					'type'        => array( 'string', 'null' ),
					'description' => __( 'Open Graph title.', 'prc-schema-seo' ),
				),
				'og_description'        => array(
					'type'        => array( 'string', 'null' ),
					'description' => __( 'Open Graph description.', 'prc-schema-seo' ),
				),
				'og_image'              => array(
					'type'        => array( 'integer', 'null' ),
					'description' => __( 'Open Graph image attachment ID.', 'prc-schema-seo' ),
				),
				'schema_type'           => array(
					'type'        => 'string',
					'description' => __( 'Schema.org type.', 'prc-schema-seo' ),
				),
				'noindex'               => array(
					'type'        => 'boolean',
					'description' => __( 'Prevent search engine indexing.', 'prc-schema-seo' ),
				),
				'canonical_url'         => array(
					'type'        => 'string',
					'description' => __( 'Custom canonical URL.', 'prc-schema-seo' ),
					'format'      => 'uri',
				),
				'primary_terms'         => array(
					'type'        => 'object',
					'description' => __( 'Primary term IDs per taxonomy.', 'prc-schema-seo' ),
				),
				'custom_schema'         => array(
					'type'        => 'object',
					'description' => __( 'Additional schema.org properties.', 'prc-schema-seo' ),
				),
				'indexnow_submitted_at' => array(
					'type'        => array( 'integer', 'null' ),
					'description' => __( 'Unix timestamp of last IndexNow submission.', 'prc-schema-seo' ),
					'readOnly'    => true,
					'context'     => array( 'edit' ),
				),
				'gsc_index_status'      => array(
					'type'        => array( 'object', 'null' ),
					'description' => __( 'Google Search Console URL Inspection data.', 'prc-schema-seo' ),
					'readOnly'    => true,
					'context'     => array( 'edit' ),
					'properties'  => array(
						'verdict'              => array( 'type' => 'string' ),
						'coverage_state'       => array( 'type' => 'string' ),
						'robotstxt_state'      => array( 'type' => 'string' ),
						'indexing_state'       => array( 'type' => 'string' ),
						'last_crawl_time'      => array( 'type' => array( 'string', 'null' ) ),
						'page_fetch_state'     => array( 'type' => 'string' ),
						'crawled_as'           => array( 'type' => 'string' ),
						'mobile_verdict'       => array( 'type' => 'string' ),
						'mobile_issues'        => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'rich_results_verdict' => array( 'type' => 'string' ),
						'rich_results_issues'  => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'inspection_link'      => array( 'type' => 'string' ),
						'fetched_at'           => array( 'type' => 'integer' ),
					),
				),
			),
		);
	}
}
