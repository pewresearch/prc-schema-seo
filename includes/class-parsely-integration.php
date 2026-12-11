<?php
/**
 * Parsely_Integration class.
 *
 * Wires PRC SEO data into the official wp-parsely metadata pipeline via filters.
 * JSON-LD vs repeated meta tags follows the Parse.ly plugin settings in WP Admin.
 *
 * On the front page, the static posts page (/publications/), term archives,
 * post type archives, and RLS template singular requests, PRC emits its own parsely-* meta tags from wp_head
 * priority 3 and suppresses wp-parsely's renderer by returning an empty array
 * from the per-request `wp_parsely_metadata` filter. The renderer bails at its
 * `! isset( $metadata['headline'] )` guard, avoiding duplicate
 * <meta name="parsely-*"> output (notably parsely-title) when wp-parsely is
 * configured for `repeated_metas`.
 *
 * @package PRC\Platform\Schema_SEO
 */

declare(strict_types=1);

namespace PRC\Platform\Schema_SEO;

/**
 * Parsely_Integration
 */
class Parsely_Integration {

	/**
	 * Cache group for home/term Parsely output.
	 */
	const CACHE_GROUP = Cache_Keys::PARSELY_GROUP;

	/**
	 * Cache TTL (1 hour).
	 */
	const CACHE_TTL = Cache_Keys::TTL;

	/**
	 * First-party Parse.ly tracking script URL.
	 */
	const TRACKER_URL = 'https://fpa-cdn.pewresearch.org/keys/pewresearch.org/p.js';

	/**
	 * Loader instance.
	 *
	 * @var Loader
	 */
	protected $loader;

	/**
	 * Metadata service.
	 *
	 * @var Metadata
	 */
	protected $seo_metadata;

	/**
	 * Constructor.
	 *
	 * @param Loader $loader Loader instance.
	 */
	public function __construct( $loader ) {
		$this->loader       = $loader;
		$this->seo_metadata = new Metadata( $loader );
		$this->init();
	}

	/**
	 * Initializes hooks for this class.
	 *
	 * @return void
	 */
	public function init(): void {
		$this->loader->add_filter( 'wpvip_parsely_load_mu', $this, 'enable_parsely_mu_on_local' );
		$this->loader->add_filter( 'wp_parsely_managed_options', $this, 'force_https_canonicals' );
		$this->loader->add_filter( 'wp_parsely_metadata', $this, 'filter_wp_parsely_metadata', 10, 3 );
		$this->loader->add_filter( 'wp_parsely_permalink', $this, 'filter_wp_parsely_permalink', 10, 3 );
		$this->loader->add_filter( 'wp_parsely_load_js_tracker', $this, 'filter_wp_parsely_load_js_tracker' );
		$this->loader->add_filter( 'wp_parsely_tracker_url', $this, 'filter_wp_parsely_tracker_url' );

		// PRC owns parsely-* output on the front page, posts page, term archives, and CPT archives.
		// wp-parsely's own renderer is suppressed for these contexts via
		// filter_wp_parsely_metadata() returning an empty array (see notes there).
		$this->loader->add_action( 'wp_head', $this, 'output_term_parsely_tags', 3 );
		$this->loader->add_action( 'wp_head', $this, 'output_home_parsely_tags', 3 );
		$this->loader->add_action( 'wp_head', $this, 'output_posts_page_parsely_tags', 3 );
		$this->loader->add_action( 'wp_head', $this, 'output_post_type_archive_parsely_tags', 3 );

		// Invalidate home / CPT-archive Parse.ly fragments when site identity URLs change.
		$this->loader->add_action( 'update_option_blogname', $this, 'clear_home_cache' );
		$this->loader->add_action( 'update_option_home', $this, 'clear_home_and_archive_caches' );
		$this->loader->add_action( 'update_option_siteurl', $this, 'clear_home_and_archive_caches' );
	}

	/**
	 * Force https Parse.ly canonical URLs site-wide.
	 *
	 * The wp-parsely plugin defaults `force_https_canonicals` to false, which rewrites
	 * non-post `get_current_url()` results from https → http. Pew Research
	 * Center is https-only; manage the option so CPT archives and other
	 * non-post contexts never emit http parsely-link values.
	 *
	 * @param array|false $managed_options Existing managed options.
	 * @return array
	 */
	public function force_https_canonicals( $managed_options ) {
		if ( ! is_array( $managed_options ) ) {
			$managed_options = array();
		}
		$managed_options['force_https_canonicals'] = true;
		return $managed_options;
	}

	/**
	 * Enable VIP's WP Parsely integration on local environments.
	 *
	 * @param bool $load_mu Whether to load the VIP Parse.ly MU integration.
	 * @return bool
	 */
	public function enable_parsely_mu_on_local( $load_mu ) {
		if ( 'local' !== wp_get_environment_type() ) {
			return $load_mu;
		}
		return true;
	}

	/**
	 * Load the Parse.ly tracker only for readers on production.
	 *
	 * Staging and test environments copy the production Parse.ly site ID, so
	 * their traffic would count as production page views. Signed renders
	 * (PDF and screenshot services) see drafts and scheduled posts as
	 * published, so wp-parsely's status check passes before the post is live.
	 *
	 * @param bool $display Whether wp-parsely will enqueue the tracker.
	 * @return bool
	 */
	public function filter_wp_parsely_load_js_tracker( $display ) {
		if ( ! $display ) {
			return $display;
		}
		if ( 'production' !== wp_get_environment_type() ) {
			return false;
		}
		return ! self::is_signed_render();
	}

	/**
	 * Serve the Parse.ly tracker from the first-party Pew Research Center CDN.
	 *
	 * @param string $tracker_url Default tracker URL.
	 * @return string
	 */
	public function filter_wp_parsely_tracker_url( $tracker_url ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		return self::TRACKER_URL;
	}

	/**
	 * Whether a render service, not a reader, made this request.
	 *
	 * @return bool
	 */
	private static function is_signed_render(): bool {
		return function_exists( '\\PRC\\Primitives\\Signed_Fetch\\is_signed_render' )
			&& \PRC\Primitives\Signed_Fetch\is_signed_render();
	}

	/**
	 * Whether Parse.ly may describe this post on the current request.
	 *
	 * Previews, signed renders, and posts whose stored status is not
	 * trackable get no metadata, so Parse.ly never records a draft or
	 * scheduled date as the publish date.
	 *
	 * @param \WP_Post $post Post object.
	 * @return bool
	 */
	private function is_trackable_view( \WP_Post $post ): bool {
		if ( self::is_signed_render() || is_preview() ) {
			return false;
		}

		$statuses = class_exists( '\\Parsely\\Parsely' )
			? \Parsely\Parsely::get_trackable_statuses( $post )
			: array( 'publish' );

		return in_array( get_post_status( (int) $post->ID ), $statuses, true );
	}

	/**
	 * Whether the current request is the singular view of this post.
	 *
	 * @param mixed $post Post passed to `wp_parsely_metadata`.
	 * @return bool
	 */
	private function is_singular_view_of( $post ): bool {
		return $post instanceof \WP_Post
			&& is_singular()
			&& get_queried_object_id() === (int) $post->ID;
	}

	/**
	 * Map PRC SEO and platform data onto wp-parsely's metadata array.
	 *
	 * On contexts where PRC emits its own parsely-* tags (front page, posts
	 * page, term archives, post type archives, RLS template post type), this returns an
	 * empty array. That causes wp-parsely's Metadata_Renderer::render_metadata_on_head()
	 * to bail at its `! isset( $metadata['headline'] )` guard, suppressing
	 * duplicate <meta name="parsely-*"> output regardless of whether the
	 * site is configured for `json_ld` or `repeated_metas`.
	 *
	 * Note: wp-parsely evaluates `wp_parsely_should_insert_metadata` exactly
	 * once at plugin init (in Metadata_Renderer::run()) — before `wp` has
	 * fired and before conditional tags work. Gating per-request via
	 * `wp_parsely_metadata` is the only reliable suppression path.
	 *
	 * @param array    $metadata        Parsely metadata.
	 * @param \WP_Post $post            Post object.
	 * @param array    $parsely_options Plugin options.
	 * @return array
	 */
	public function filter_wp_parsely_metadata( $metadata, $post, $parsely_options ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( ! is_array( $metadata ) ) {
			return $metadata;
		}

		// Suppress wp-parsely's render on contexts where PRC emits its own tags.
		if ( did_action( 'wp' ) ) {
			if ( is_front_page() || is_category() || is_tag() || is_tax() || is_post_type_archive() ) {
				return array();
			}
			if ( self::get_posts_page_id() > 0 ) {
				return array();
			}
			if ( is_singular() && defined( 'PRC_RLS_TEMPLATE_POST_TYPE' ) ) {
				$queried = get_queried_object();
				if ( $queried instanceof \WP_Post && PRC_RLS_TEMPLATE_POST_TYPE === $queried->post_type ) {
					return array();
				}
			}
			// On listings (posts page, author, date, search) `$post` is the first
			// post in the loop, not the page. Keep wp-parsely's page metadata.
			if ( ! $this->is_singular_view_of( $post ) ) {
				return $metadata;
			}
		}

		if ( ! $post instanceof \WP_Post ) {
			return $metadata;
		}

		if ( ! $this->is_trackable_view( $post ) ) {
			return array();
		}

		$post_id   = (int) $post->ID;
		$post_type = $post->post_type;

		if ( ! post_type_supports( $post_type, 'prc-schema-seo' ) ) {
			return $metadata;
		}
		if ( defined( 'PRC_RLS_TEMPLATE_POST_TYPE' ) && PRC_RLS_TEMPLATE_POST_TYPE === $post_type ) {
			return array();
		}

		if ( Cache_Keys::caching_enabled() ) {
			$cached = Cache_Keys::get( Cache_Keys::parsely_post( $post_id ), Cache_Keys::PARSELY_GROUP );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		// Post title, not the SEO title. Leave wp-parsely's own headline when the post has no title.
		$headline = $this->get_parsely_headline( $post );
		if ( '' !== $headline ) {
			$metadata['headline'] = $headline;
		}

		$data = $this->seo_metadata->get_seo_data( $post_id );

		$data_resolved = $this->seo_metadata->resolve_for_display( $data, $post_id );
		$canonical     = ! empty( $data_resolved['canonical_url'] ) ? $data_resolved['canonical_url'] : get_permalink( $post_id );
		$canonical     = apply_filters( 'prc_schema_seo_canonical_url', $canonical, $post_id, $data_resolved );
		if ( is_string( $canonical ) && '' !== $canonical ) {
			$metadata['url'] = set_url_scheme( $canonical, 'https' );
		}

		if ( post_type_supports( $post_type, 'thumbnail' ) ) {
			$url = get_the_post_thumbnail_url( $post_id, 'medium' );
			if ( is_string( $url ) && '' !== $url ) {
				$metadata['thumbnailUrl'] = $url;
			}
		}

		$keywords = $this->get_parsely_tag_tokens( $post_id );
		if ( ! empty( $keywords ) ) {
			$metadata['keywords'] = $keywords;
		}

		$section = $this->get_parsely_section( $post_id );
		if ( '' !== $section ) {
			$metadata['articleSection'] = $section;
		}

		$author_names = $this->get_parsely_author_names( $post_id );
		if ( ! empty( $author_names ) ) {
			$author_objects = array();
			foreach ( $author_names as $name ) {
				if ( is_string( $name ) && '' !== $name ) {
					$author_objects[] = array(
						'@type' => 'Person',
						'name'  => $name,
					);
				}
			}
			if ( ! empty( $author_objects ) ) {
				$metadata['author']  = $author_objects;
				$metadata['creator'] = array_map(
					static function ( $a ) {
						return $a['name'];
					},
					$author_objects
				);
			}
		}

		$pub_date = get_the_date( 'c', $post_id );
		if ( is_string( $pub_date ) && '' !== $pub_date ) {
			$metadata['datePublished'] = $pub_date;
			$metadata['dateCreated']   = $pub_date;
		}
		$mod_date = get_the_modified_date( 'c', $post_id );
		if ( is_string( $mod_date ) && '' !== $mod_date ) {
			$metadata['dateModified'] = $mod_date;
		}

		if ( Cache_Keys::caching_enabled() ) {
			Cache_Keys::set( Cache_Keys::parsely_post( $post_id ), $metadata, Cache_Keys::PARSELY_GROUP, self::CACHE_TTL );
		}

		return $metadata;
	}

	/**
	 * Plain-text WordPress post title for the Parse.ly headline.
	 *
	 * Uses the stored `post_title` directly: no `the_title` filters (which add
	 * "Private:" / "Protected:" prefixes and texturize quotes) and no SEO title.
	 * Tags are stripped and entities decoded because wp-parsely escapes on output
	 * (JSON-LD or `esc_attr`); stored titles carry `&amp;`-style entities that
	 * would otherwise be double-encoded.
	 *
	 * @param \WP_Post $post Post object.
	 * @return string Plain-text title, or an empty string when the post has none.
	 */
	private function get_parsely_headline( \WP_Post $post ): string {
		$title = wp_strip_all_tags( (string) $post->post_title );
		$title = html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$title = preg_replace( '/\s+/u', ' ', $title );
		return trim( (string) $title );
	}

	/**
	 * PRC canonical URL for Parse.ly link meta.
	 *
	 * @param string $permalink     Permalink.
	 * @param string $parsely_type  Parsely type.
	 * @param int    $post_id       Post ID.
	 * @return string
	 */
	public function filter_wp_parsely_permalink( $permalink, $parsely_type, $post_id ) {
		if ( 'post' !== $parsely_type || $post_id <= 0 ) {
			return $permalink;
		}
		$post_type = get_post_type( $post_id );
		if ( ! $post_type || ! post_type_supports( $post_type, 'prc-schema-seo' ) ) {
			return $permalink;
		}
		if ( defined( 'PRC_RLS_TEMPLATE_POST_TYPE' ) && PRC_RLS_TEMPLATE_POST_TYPE === $post_type ) {
			return $permalink;
		}

		$data      = $this->seo_metadata->get_seo_data( $post_id );
		$data      = $this->seo_metadata->resolve_for_display( $data, $post_id );
		$canonical = ! empty( $data['canonical_url'] ) ? $data['canonical_url'] : get_permalink( $post_id );
		$canonical = apply_filters( 'prc_schema_seo_canonical_url', $canonical, $post_id, $data );

		if ( is_string( $canonical ) && '' !== $canonical ) {
			return set_url_scheme( $canonical, 'https' );
		}

		return is_string( $permalink ) ? set_url_scheme( $permalink, 'https' ) : $permalink;
	}

	/**
	 * Output Parsely meta tags for term archive pages.
	 *
	 * @return void
	 */
	public function output_term_parsely_tags() {
		if ( is_singular() || is_front_page() ) {
			return;
		}
		if ( ! ( is_category() || is_tag() || is_tax() ) ) {
			return;
		}
		$term = get_queried_object();
		if ( ! $term || empty( $term->term_id ) ) {
			return;
		}

		$html = $this->warm_term_cache( (int) $term->term_id, $term->taxonomy );
		if ( '' === $html ) {
			return;
		}

		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in build_parsely_html.
	}

	/**
	 * Output Parsely meta tags for the front page (including static front page).
	 *
	 * @return void
	 */
	public function output_home_parsely_tags() {
		if ( ! is_front_page() ) {
			return;
		}

		$cache_key = Cache_Keys::parsely_home();
		if ( Cache_Keys::caching_enabled() ) {
			$cached = wp_cache_get( $cache_key, self::CACHE_GROUP );
			if ( false !== $cached ) {
				echo $cached; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Pre-escaped HTML.
				return;
			}
		}

		$tags = array(
			'parsely-title' => get_bloginfo( 'name' ),
			'parsely-link'  => set_url_scheme( (string) get_bloginfo( 'url' ), 'https' ),
			'parsely-type'  => 'index',
		);
		$html = $this->build_parsely_html( $tags );
		if ( Cache_Keys::caching_enabled() ) {
			wp_cache_set( $cache_key, $html, self::CACHE_GROUP, self::CACHE_TTL );
		}
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in build_parsely_html.
	}

	/**
	 * ID of the static posts page (e.g. /publications/) when it is the current view.
	 *
	 * @return int Page ID, or 0 when the request is not the posts page.
	 */
	private static function get_posts_page_id(): int {
		if ( ! is_home() || is_front_page() ) {
			return 0;
		}
		return (int) get_option( 'page_for_posts' );
	}

	/**
	 * Output Parsely meta tags for the static posts page (e.g. /publications/).
	 *
	 * The link is the page permalink, so paginated and faceted views of the
	 * listing (`/page/2/`, `?ep_filter_*`) all count toward one Parse.ly page.
	 *
	 * @return void
	 */
	public function output_posts_page_parsely_tags() {
		$page_id = self::get_posts_page_id();
		$page    = $page_id > 0 ? get_post( $page_id ) : null;
		if ( ! $page instanceof \WP_Post ) {
			return;
		}

		$link = get_permalink( $page );
		$tags = array(
			'parsely-title' => $this->get_parsely_headline( $page ),
			'parsely-link'  => is_string( $link ) ? set_url_scheme( $link, 'https' ) : '',
			'parsely-type'  => 'index',
		);

		echo $this->build_parsely_html( $tags ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in build_parsely_html.
	}

	/**
	 * Output Parsely meta tags for post type archives (e.g. /datasets/).
	 *
	 * The wp-parsely Category_Builder uses the post type slug as headline and
	 * `get_current_url()` for the link; with the plugin default
	 * `force_https_canonicals=false` that becomes an http:// URL. PRC owns
	 * this context so the label and https archive link are correct.
	 *
	 * @return void
	 */
	public function output_post_type_archive_parsely_tags() {
		if ( is_singular() || is_front_page() ) {
			return;
		}
		if ( ! is_post_type_archive() ) {
			return;
		}

		/**
		 * Filters whether prc-schema-seo outputs the post type archive Parse.ly tags.
		 *
		 * Return false when a plugin emits its own `parsely-*` tags for archive
		 * views that serve many distinct routes under one post type.
		 *
		 * @param bool $output Whether to output the archive tags. Default true.
		 */
		if ( ! apply_filters( 'prc_schema_seo_output_post_type_archive_parsely_tags', true ) ) {
			return;
		}

		$post_type = get_query_var( 'post_type' );
		$post_type = is_array( $post_type ) ? reset( $post_type ) : $post_type;
		if ( ! is_string( $post_type ) || '' === $post_type ) {
			return;
		}

		// RLS routes resolve as post type archives but own their own Parse.ly
		// tags via prc-religious-landscape-study (SEO::add_parsely_tags).
		if ( defined( 'PRC_RLS_TEMPLATE_POST_TYPE' ) && PRC_RLS_TEMPLATE_POST_TYPE === $post_type ) {
			return;
		}

		$html = $this->warm_post_type_archive_cache( $post_type );
		if ( '' === $html ) {
			return;
		}

		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in build_parsely_html.
	}

	/**
	 * Build (and optionally cache) Parse.ly meta tags for a post type archive.
	 *
	 * @param string $post_type Post type slug.
	 * @return string Parsely meta tags HTML.
	 */
	public function warm_post_type_archive_cache( string $post_type ): string {
		$post_type_obj = get_post_type_object( $post_type );
		if ( ! $post_type_obj ) {
			return '';
		}

		$cache_key = Cache_Keys::parsely_post_type_archive( $post_type );
		if ( Cache_Keys::caching_enabled() ) {
			$cached = wp_cache_get( $cache_key, self::CACHE_GROUP );
			if ( false !== $cached ) {
				return $cached;
			}
		}

		$title = ! empty( $post_type_obj->labels->name )
			? (string) $post_type_obj->labels->name
			: $post_type;
		$link  = get_post_type_archive_link( $post_type );
		if ( ! is_string( $link ) || '' === $link ) {
			$link = home_url( '/' );
		}
		$link = set_url_scheme( $link, 'https' );

		$tags = array(
			'parsely-title' => $title,
			'parsely-link'  => $link,
			'parsely-type'  => 'index',
		);
		$html = $this->build_parsely_html( $tags );
		if ( Cache_Keys::caching_enabled() ) {
			wp_cache_set( $cache_key, $html, self::CACHE_GROUP, self::CACHE_TTL );
		}

		return $html;
	}

	/**
	 * Warm Parsely meta tags cache for a term archive (CLI migration).
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy slug.
	 * @return string Parsely meta tags HTML.
	 */
	public function warm_term_cache( int $term_id, string $taxonomy ): string {
		$term = get_term( $term_id, $taxonomy );
		if ( ! $term || is_wp_error( $term ) ) {
			return '';
		}

		$cache_key = Cache_Keys::parsely_term( $term_id );
		if ( Cache_Keys::caching_enabled() ) {
			$cached = wp_cache_get( $cache_key, self::CACHE_GROUP );
			if ( false !== $cached ) {
				return $cached;
			}
		}

		$title = $term->name;
		$link  = get_term_link( $term );
		if ( is_wp_error( $link ) ) {
			$link = '';
		} elseif ( is_string( $link ) && '' !== $link ) {
			$link = set_url_scheme( $link, 'https' );
		}

		$tags = array(
			'parsely-title' => $title,
			'parsely-link'  => $link,
			'parsely-type'  => 'page',
		);
		$html = $this->build_parsely_html( $tags );
		if ( Cache_Keys::caching_enabled() ) {
			wp_cache_set( $cache_key, $html, self::CACHE_GROUP, self::CACHE_TTL );
		}

		return $html;
	}

	/**
	 * Clear cached Parse.ly tags for the front page.
	 *
	 * @return void
	 */
	public function clear_home_cache(): void {
		wp_cache_delete( Cache_Keys::parsely_home(), self::CACHE_GROUP );
	}

	/**
	 * Clear home Parse.ly cache and public post type archive fragments.
	 *
	 * Fired when `home` / `siteurl` change so archive parsely-link values
	 * pick up the new origin on the next request.
	 *
	 * @return void
	 */
	public function clear_home_and_archive_caches(): void {
		$this->clear_home_cache();
		$post_types = get_post_types(
			array(
				'public'      => true,
				'has_archive' => true,
			),
			'names'
		);
		foreach ( $post_types as $post_type ) {
			if ( is_string( $post_type ) ) {
				self::clear_post_type_archive_cache( $post_type );
			}
		}
	}

	/**
	 * Clear cached Parse.ly tags for a term archive.
	 *
	 * @param int $term_id Term ID.
	 * @return void
	 */
	public static function clear_term_cache( int $term_id ): void {
		wp_cache_delete( Cache_Keys::parsely_term( $term_id ), self::CACHE_GROUP );
	}

	/**
	 * Clear cached Parse.ly tags for a post type archive.
	 *
	 * @param string $post_type Post type slug.
	 * @return void
	 */
	public static function clear_post_type_archive_cache( string $post_type ): void {
		wp_cache_delete( Cache_Keys::parsely_post_type_archive( $post_type ), self::CACHE_GROUP );
	}

	/**
	 * Get parsely-section (primary category name) for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private function get_parsely_section( int $post_id ): string {
		$is_child  = has_post_parent( $post_id );
		$parent_id = $is_child ? (int) get_post_field( 'post_parent', $post_id ) : $post_id;
		$name      = Primary_Term::get_name( $parent_id, 'category', false );
		return is_string( $name ) ? $name : '';
	}

	/**
	 * Parsely tag tokens (category/format/team/collection slugs and meta markers) for metadata keywords.
	 *
	 * @param int $post_id Post ID.
	 * @return string[] Non-empty, 0-indexed list.
	 */
	private function get_parsely_tag_tokens( int $post_id ): array {
		$is_child  = has_post_parent( $post_id );
		$parent_id = $is_child ? (int) get_post_field( 'post_parent', $post_id ) : $post_id;

		$category_tags      = wp_get_post_terms( $parent_id, 'category' );
		$research_team_tags = wp_get_post_terms( $parent_id, 'research-teams' );
		$format_tags        = wp_get_post_terms( $parent_id, 'formats' );

		$meta_tags = array( $post_id . '__post' );
		if ( $is_child ) {
			$meta_tags[] = $parent_id . '__parent';
		}

		$report_package_is_chapter = function_exists( '\\PRC\\Platform\\Report_Package\\is_chapter_part_of_report_package' )
			&& \PRC\Platform\Report_Package\is_chapter_part_of_report_package( $post_id );
		$report_package_is_report  = function_exists( '\\PRC\\Platform\\Report_Package\\is_report_package' )
			&& \PRC\Platform\Report_Package\is_report_package( $post_id );
		if ( $report_package_is_chapter || $report_package_is_report ) {
			$meta_tags[] = $parent_id . '__report';
		}

		$category_tags = ( is_array( $category_tags ) && ! empty( $category_tags ) && isset( $category_tags[0]->slug ) )
			? array_map(
				function ( $category ) {
					return isset( $category->slug ) ? 'category__' . $category->slug : null;
				},
				$category_tags
			)
			: array();

		$research_team_tags = ( is_array( $research_team_tags ) && ! empty( $research_team_tags ) && isset( $research_team_tags[0]->slug ) )
			? array_map(
				function ( $research_team ) {
					return isset( $research_team->slug ) ? 'team__' . $research_team->slug : null;
				},
				$research_team_tags
			)
			: array();

		$format_tags = ( is_array( $format_tags ) && ! empty( $format_tags ) && isset( $format_tags[0]->slug ) )
			? array_map(
				function ( $format ) {
					return isset( $format->slug ) ? 'format__' . $format->slug : null;
				},
				$format_tags
			)
			: array();

		// The collection taxonomy belongs to prc-collections and may not be registered.
		$collection_tags = array();
		if ( taxonomy_exists( 'collection' ) ) {
			$collection_terms = wp_get_post_terms( $parent_id, 'collection' );
			if ( is_array( $collection_terms ) ) {
				foreach ( $collection_terms as $collection_term ) {
					if ( isset( $collection_term->slug ) ) {
						$collection_tags[] = 'collection__' . $collection_term->slug;
					}
				}
			}
		}

		$all = array_merge( $category_tags, $format_tags, $research_team_tags, $collection_tags, $meta_tags );
		$all = array_filter( $all );
		return array_values( $all );
	}

	/**
	 * Author names for Parsely (bylines, meta, or post author).
	 *
	 * @param int $post_id Post ID.
	 * @return string[]
	 */
	private function get_parsely_author_names( int $post_id ): array {
		$is_child  = has_post_parent( $post_id );
		$parent_id = $is_child ? (int) get_post_field( 'post_parent', $post_id ) : $post_id;

		if ( class_exists( '\PRC\Platform\Staff_Bylines\Bylines' ) ) {
			$bylines_instance = new \PRC\Platform\Staff_Bylines\Bylines( $parent_id );
			$bylines          = $bylines_instance->get();
			if ( ! empty( $bylines ) && ! is_wp_error( $bylines ) ) {
				$names = array();
				foreach ( $bylines as $byline ) {
					if ( ! empty( $byline['name'] ) ) {
						$names[] = $byline['name'];
					}
				}
				if ( ! empty( $names ) ) {
					return $names;
				}
			}
		}

		$bylines_data = get_post_meta( $parent_id, 'bylines', true );
		if ( ! empty( $bylines_data ) && is_array( $bylines_data ) ) {
			$names = array();
			foreach ( $bylines_data as $item ) {
				if ( ! empty( $item['termId'] ) ) {
					$term = get_term( (int) $item['termId'], 'bylines' );
					if ( $term && ! is_wp_error( $term ) && ! empty( $term->name ) ) {
						$names[] = $term->name;
					}
				}
			}
			if ( ! empty( $names ) ) {
				return $names;
			}
		}

		$author_id = get_post_field( 'post_author', $parent_id );
		if ( $author_id ) {
			$name = get_the_author_meta( 'display_name', $author_id );
			if ( $name ) {
				return array( $name );
			}
		}
		return array();
	}

	/**
	 * Build HTML for Parsely meta tags (home and term archives only).
	 *
	 * @param array<string, string|array<int, string>> $tags Tag name => value or list of values.
	 * @return string HTML string.
	 */
	private function build_parsely_html( array $tags ): string {
		$lines = array();
		foreach ( $tags as $name => $value ) {
			if ( empty( $value ) ) {
				continue;
			}
			if ( is_array( $value ) ) {
				foreach ( $value as $single ) {
					if ( '' !== $single ) {
						$lines[] = sprintf( '<meta name="%s" content="%s" />', esc_attr( $name ), esc_attr( $single ) );
					}
				}
				continue;
			}
			$lines[] = sprintf( '<meta name="%s" content="%s" />', esc_attr( $name ), esc_attr( $value ) );
		}
		if ( empty( $lines ) ) {
			return '';
		}
		return PHP_EOL . implode( PHP_EOL, $lines ) . PHP_EOL;
	}
}
