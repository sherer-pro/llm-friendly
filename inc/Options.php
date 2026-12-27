<?php
namespace LLMFriendly;

use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Options storage and sanitization.
 */
final class Options {
	/**
	 * Option key in wp_options.
	 */
	public const OPTION_KEY = 'llmf_options';

	/**
	 * Post meta key used for a one-line llms.txt and Markdown metadata description.
	 */
	public const META_LLMS_DESCRIPTION = '_llmf_llms_description';

	/** @var array|null Settings captured for one preview, response or batch. */
	private ?array $snapshot = null;

	/** @var array<string,array<int,bool>> Membership indexes belong to a single snapshot. */
	private array $excluded_sets = array();

	/** @var array|null Exact payload already validated before the Settings API callback. */
	private ?array $pending_update = null;

	public function __construct( ?array $snapshot = null ) {
		$this->snapshot = $snapshot === null ? null : array_merge( $this->defaults(), $snapshot );
	}

	/** Freeze settings only. Post visibility and export filters are always evaluated live. */
	public function snapshot(): Options {
		return $this->snapshot === null ? new self( $this->get() ) : $this;
	}

	/** Refresh a worker's view without evicting unrelated autoloaded options on every batch. */
	public static function refresh_worker_cache( array $keys ): void {
		if ( ! function_exists( 'wp_cache_delete' ) ) {
			return;
		}
		$autoloaded = wp_cache_get( 'alloptions', 'options' );
		foreach ( $keys as $key ) {
			wp_cache_delete( $key, 'options' );
			if ( isset( $autoloaded[ $key ] ) ) {
				wp_cache_delete( 'alloptions', 'options' );
				$autoloaded = array();
			}
		}
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Maximum length for the custom Markdown block in llms.txt (in characters).
	 */
	public const CUSTOM_MD_MAX_LENGTH = 20000;

	/**
	 * Default maximum length for per-post Markdown overrides (in characters).
	 */
	private const MARKDOWN_OVERRIDE_MAX_LENGTH = 200000;

	/**
	 * Hard upper limit for per-post Markdown overrides after filters.
	 */
	private const MARKDOWN_OVERRIDE_ABSOLUTE_MAX_LENGTH = 500000;

	/**
	 * Default maximum length for per-post llms.txt descriptions (in characters).
	 */
	private const LLMS_DESCRIPTION_MAX_LENGTH = 500;

	/**
	 * Hard upper limit for per-post llms.txt descriptions after filters.
	 */
	private const LLMS_DESCRIPTION_ABSOLUTE_MAX_LENGTH = 2000;

	/**
	 * Default maximum amount of excluded posts stored per post type.
	 */
	private const EXCLUDED_POSTS_MAX_PER_TYPE = 500;

	/**
	 * Hard upper limit for excluded posts per post type after filters.
	 */
	private const EXCLUDED_POSTS_ABSOLUTE_MAX_PER_TYPE = 5000;

	/**
	 * Ensure defaults exist in DB.
	 *
	 * @return void
	 */
	public function ensure_defaults() {
		$saved = get_option( self::OPTION_KEY, null );
		if ( ! is_array( $saved ) ) {
			add_option( self::OPTION_KEY, $this->defaults(), '', false );
		}
	}

	/**
	 * Get merged options.
	 *
	 * @return array<string,mixed>
	 */
	public function get() {
		if ( $this->snapshot !== null ) {
			return $this->snapshot;
		}
		$defaults = $this->defaults();
		$saved    = get_option( self::OPTION_KEY, array() );
		$saved    = is_array( $saved ) ? $saved : array();
		// The receipt belongs to the administration protocol, never to exports or providers.
		unset( $saved['_llmf_receipt'] );
		// Pre-snapshot releases embedded a generated document in user settings.
		// Ignore it on read and let the next normal settings save retire those fields.
		unset( $saved['llms_cache'], $saved['llms_cache_ts'], $saved['llms_cache_rev'], $saved['llms_cache_hash'], $saved['llms_cache_settings_hash'] );
		$opt = array_merge( $defaults, $saved );
		$opt['extensions'] = $this->extension_values( (array) $opt['extensions'] );
		return $opt;
	}

	/**
	 * Providers register plain, translated labels and checkbox defaults.
	 * Registration also runs outside wp-admin (for public output and previews).
	 */
	public static function settings_sections(): array {
		$registered = apply_filters( 'llmf_settings_sections', array() );
		$sections = array();
		foreach ( is_array( $registered ) ? $registered : array() as $id => $section ) {
			if ( ! self::valid_key( $id ) || ! is_array( $section ) || ! is_array( $section['fields'] ?? null ) ) {
				continue;
			}
			$title = self::label( $section['title'] ?? null );
			$fields = array();
			foreach ( $section['fields'] as $name => $field ) {
				if ( ! self::valid_key( $name ) || ! is_array( $field ) || 'checkbox' !== ( $field['type'] ?? '' ) ) {
					continue;
				}
				$label = self::label( $field['label'] ?? null );
				if ( $label !== '' ) {
					$fields[ $name ] = array(
						'type'        => 'checkbox',
						'label'       => $label,
						'description' => self::label( $field['description'] ?? null ),
						'default'     => (int) in_array( $field['default'] ?? false, array( true, 1, '1' ), true ),
					);
				}
			}
			if ( $title !== '' && $fields ) {
				$sections[ $id ] = array(
					'title'       => $title,
					'description' => self::label( $section['description'] ?? null ),
					'order'       => is_int( $section['order'] ?? null ) ? $section['order'] : 100,
					'fields'      => $fields,
				);
			}
		}
		uksort( $sections, static function ( $a, $b ) use ( $sections ) {
			return ( $sections[ $a ]['order'] <=> $sections[ $b ]['order'] ) ?: strcmp( $a, $b );
		} );
		return $sections;
	}

	private static function valid_key( $key ): bool {
		return is_string( $key ) && 1 === preg_match( '/^[a-z][a-z0-9_-]{0,63}$/D', $key );
	}

	private static function label( $label ): string {
		return is_string( $label ) ? sanitize_text_field( $label ) : '';
	}

	/** Merge only known fields. Inactive providers keep their previously saved settings. */
	private function extension_values( array $saved, array $input = array() ): array {
		foreach ( self::settings_sections() as $id => $section ) {
			$previous = $saved[ $id ] ?? array();
			$saved[ $id ] = array();
			foreach ( $section['fields'] as $key => $field ) {
				$value = $input[ $id ][ $key ] ?? null;
				if ( ! in_array( $value, array( '0', '1', 0, 1, false, true ), true ) ) {
					$value = $previous[ $key ] ?? $field['default'];
				}
				$saved[ $id ][ $key ] = (int) in_array( $value, array( '1', 1, true ), true );
			}
		}
		return $saved;
	}

	/** Source URL shared by generated indexes, Markdown metadata and its HTTP Link header. */
	public function canonical_url( WP_Post $post, ?array $settings = null ): string {
		$url = Markdown::url_destination( get_permalink( $post ), array( 'http', 'https' ), false );
		$filtered = apply_filters( 'llmf_post_canonical_url', $url, $post, $settings ?? $this->get() );
		if ( ! is_string( $filtered ) || $filtered === $url || preg_match( '/[<>\x00-\x1F\x7F]/', $filtered ) ) {
			return $url;
		}
		$clean = Markdown::url_destination( $filtered, array( 'http', 'https' ), false );
		return $clean !== '' && wp_parse_url( $clean, PHP_URL_HOST ) ? $clean : $url;
	}

	/** Providers can explain a denial in authenticated previews and diagnostics only. */
	public function denial_warnings( WP_Post $post, string $context ): array {
		$warnings = array( 'not_exportable' );
		$reasons = apply_filters( 'llmf_export_denial_reasons', array(), $post, $context, $this->get() );
		if ( is_array( $reasons ) ) {
			foreach ( $reasons as $reason ) {
				$reason = self::label( $reason );
				if ( $reason !== '' && ! in_array( $reason, $warnings, true ) ) {
					$warnings[] = $reason;
				}
			}
		}
		return $warnings;
	}

	/** Language tags are independent of whether the index displays them. */
	public function post_language( WP_Post $post, array $opt ): string {
		$default = sanitize_text_field( (string) get_bloginfo( 'language' ) );
		$value = apply_filters( 'llmf_post_language', $default, $post, $opt );
		$tag = is_string( $value ) ? str_replace( '_', '-', trim( $value ) ) : '';
		return strlen( $tag ) <= 63 && preg_match( '/^(?:[a-z]{2,8}|[ix](?=-))(?:-[a-z0-9]{1,8})*$/iD', $tag ) ? $tag : $default;
	}

	public function index_title( WP_Post $post, string $title, array $opt ): string {
		$language = ! empty( $opt['llms_show_language'] ) ? $this->post_language( $post, $opt ) : '';
		return $language !== '' ? strtoupper( $language ) . ' · ' . $title : $title;
	}

	/** Only current providers can affect generated output. No callback output is published here. */
	public function cache_context( string $surface, array $opt, ?WP_Post $post = null ): string {
		$context = apply_filters( 'llmf_cache_context', array(), $surface, $post, $opt );
		$extensions = array_intersect_key( $opt['extensions'] ?? array(), self::settings_sections() );
		$values = array();
		if ( $extensions ) {
			$values['extensions'] = $extensions;
		}
		if ( is_array( $context ) && $context ) {
			$values['providers'] = $context;
		}
		if ( $surface !== 'markdown' && ! empty( $opt['llms_show_language'] ) ) {
			$values['labels'] = (string) get_bloginfo( 'language' );
		}
		return $values ? hash( 'sha256', (string) wp_json_encode( $values ) ) : '';
	}

	/**
	 * Update options (sanitized).
	 *
	 * @param array<string,mixed> $input
	 * @return array<string,mixed> Stored settings or an empty array if the update did not persist.
	 */
	public function update( $input ) {
		$clean = $this->sanitize( $input );
		$pending = $this->pending_update;
		$this->pending_update = $clean;
		try {
			// WordPress also returns false for an unchanged option. Verify the actual payload.
			update_option( self::OPTION_KEY, $clean, false );
		} finally {
			$this->pending_update = $pending;
		}
		$stored = get_option( self::OPTION_KEY, null );
		return $stored === $clean ? $stored : array();
	}

	/** Commit one complete, non-autoloaded publication without rewriting settings. */
	public function update_cache( array $fields, ?Lease $lease = null, string $generation = '' ): bool {
		$keys = array( 'content', 'timestamp', 'revision', 'settings_hash', 'ids', 'dependencies', 'digest' );
		if ( ! $lease || array_keys( $fields ) !== $keys ) {
			return false;
		}
		return $lease->publish( Llms::PUBLICATION_KEY, $fields, $generation );
	}

	/**
	 * Sanitize options for Settings API.
	 *
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	public function sanitize( $input, bool $effects = true ) {
		$input = is_array( $input ) ? $input : array();
		if ( $input === $this->pending_update ) {
			return $input;
		}
		$prev  = $this->get();
		foreach ( array( 'site_title_override', 'site_description_override', 'site_author_override', 'sitemap_url', 'llms_custom_markdown', 'llms_essential_links' ) as $key ) {
			if ( isset( $input[ $key ] ) && ! is_scalar( $input[ $key ] ) ) {
				unset( $input[ $key ] );
			}
		}

		$out = $prev;
		$out['extensions'] = $this->extension_values( $prev['extensions'], is_array( $input['extensions'] ?? null ) ? $input['extensions'] : array() );

		foreach ( array( 'enabled_markdown', 'enabled_llms_txt', 'enabled_content_negotiation', 'llms_send_noindex', 'md_send_noindex', 'llms_show_excerpt', 'llms_show_language' ) as $key ) {
			$out[ $key ] = array_key_exists( $key, $input ) ? ( is_scalar( $input[ $key ] ) && ! empty( $input[ $key ] ) ? 1 : 0 ) : $prev[ $key ];
		}
		$out['llms_index_mode'] = isset( $input['llms_index_mode'] ) ? ( $input['llms_index_mode'] === 'structured' ? 'structured' : 'legacy' ) : $prev['llms_index_mode'];
		$out['content_profile'] = isset( $input['content_profile'] ) ? ( $input['content_profile'] === 'enhanced' ? 'enhanced' : 'legacy' ) : $prev['content_profile'];
		$out['llms_pinned_ids'] = array_key_exists( 'llms_pinned_ids', $input ) ? $this->sanitize_pinned_ids( $input['llms_pinned_ids'] ) : $prev['llms_pinned_ids'];
		$out['catalog_taxonomies'] = array_key_exists( 'catalog_taxonomies', $input ) ? $this->sanitize_catalog_taxonomies( $input['catalog_taxonomies'] ) : $prev['catalog_taxonomies'];

		$out['base_path'] = $this->sanitize_base_path( isset( $input['base_path'] ) && is_scalar( $input['base_path'] ) ? (string) $input['base_path'] : $prev['base_path'] );

		$out['post_types'] = $this->sanitize_post_types( isset( $input['post_types'] ) ? $input['post_types'] : $prev['post_types'] );

		$mode = isset( $input['llms_regen_mode'] ) && is_scalar( $input['llms_regen_mode'] ) ? (string) $input['llms_regen_mode'] : (string) $prev['llms_regen_mode'];
		$mode = $mode === 'manual' ? 'manual' : 'auto';
		$out['llms_regen_mode'] = $mode;

		$limit = isset( $input['llms_recent_limit'] ) && is_scalar( $input['llms_recent_limit'] ) ? (int) $input['llms_recent_limit'] : (int) $prev['llms_recent_limit'];
		if ( $limit < 1 ) {
			$limit = 1;
		}
		if ( $limit > 200 ) {
			$limit = 200;
		}
		$out['llms_recent_limit'] = $limit;

		$out['site_title_override']      = isset( $input['site_title_override'] ) ? $this->sanitize_textline( $input['site_title_override'] ) : (string) $prev['site_title_override'];
		$out['site_description_override'] = isset( $input['site_description_override'] ) ? $this->sanitize_textline( $input['site_description_override'] ) : (string) $prev['site_description_override'];
		$out['site_author_override']     = isset( $input['site_author_override'] ) ? $this->sanitize_textline( $input['site_author_override'] ) : (string) $prev['site_author_override'];

		$out['sitemap_url'] = isset( $input['sitemap_url'] ) ? $this->sanitize_sitemap_url( (string) $input['sitemap_url'] ) : (string) $prev['sitemap_url'];

		$out['llms_custom_markdown'] = isset( $input['llms_custom_markdown'] )
			? $this->sanitize_llms_custom_markdown( (string) $input['llms_custom_markdown'] )
			: (string) $prev['llms_custom_markdown'];

		$out['llms_essential_links'] = isset( $input['llms_essential_links'] )
			? $this->sanitize_essential_links( (string) $input['llms_essential_links'] )
			: (string) $prev['llms_essential_links'];

		// An unrelated update must not reconsider a temporarily unavailable exclusion.
		if ( isset( $input['excluded_posts'] ) ) {
			$active = array_fill_keys( $out['post_types'], true );
			// Disabled controls are absent from a browser submission. Disabling a
			// type must not remove its exclusions when the type is enabled again.
			$out['excluded_posts'] = array_intersect_key( $this->sanitize_excluded_posts( $input['excluded_posts'] ), $active )
				+ array_diff_key( (array) $prev['excluded_posts'], $active );
		}

		if ( $effects && self::routes_changed( $prev, $out ) ) {
			// Defer flush to admin_init to avoid repeated flushes during option saves.
			set_transient( 'llmf_flush_rewrite_rules', 1, 10 * MINUTE_IN_SECONDS );
		}

		return $out;
	}

	public static function routes_changed( array $before, array $after ): bool {
		foreach ( array( 'enabled_markdown', 'enabled_llms_txt', 'base_path', 'post_types', 'llms_index_mode' ) as $key ) {
			if ( ( $before[ $key ] ?? null ) !== ( $after[ $key ] ?? null ) ) {
				return true;
			}
		}
		return false;
	}

	/** Validate unsaved fields without writes, jobs, cache invalidation or rewrite flushes. */
	public function candidate( array $input ): Options {
		return new self( $this->sanitize( $input, false ) );
	}

	public function sanitize_pinned_ids( $value ): array {
		$value = is_string( $value ) ? preg_split( '/[\s,]+/', trim( $value ) ) : $value;
		$ids = array();
		foreach ( is_array( $value ) ? $value : array() as $id ) {
			if ( ! is_scalar( $id ) || ! preg_match( '/^[1-9][0-9]*$/D', (string) $id ) ) {
				continue;
			}
			$id = (int) $id;
			if ( $id > 0 && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
			if ( count( $ids ) >= 100 ) {
				break;
			}
		}
		return $ids;
	}

	private function sanitize_catalog_taxonomies( $value ): array {
		$out = array();
		foreach ( is_array( $value ) ? $value : array() as $type => $taxonomies ) {
			$type = sanitize_key( (string) $type );
			foreach ( is_array( $taxonomies ) ? $taxonomies : array() as $taxonomy ) {
				if ( ! is_string( $taxonomy ) ) {
					continue;
				}
				$taxonomy = sanitize_key( $taxonomy );
				$obj = function_exists( 'get_taxonomy' ) ? get_taxonomy( $taxonomy ) : null;
				if ( $obj && ! empty( $obj->public ) && ! empty( $obj->publicly_queryable ) && in_array( $type, (array) $obj->object_type, true ) ) {
					$out[ $type ][] = $taxonomy;
				}
			}
			// An explicit empty selection differs from the category default.
			$out[ $type ] = array_values( array_unique( $out[ $type ] ?? array() ) );
		}
		return $out;
	}

	/**
	 * Default options.
	 *
	 * @return array<string,mixed>
	 */
	public function defaults() {
		return array(
			'llms_index_mode'             => 'legacy',
			'content_profile'             => 'legacy',
			'llms_pinned_ids'             => array(),
			'catalog_taxonomies'          => array(),
			'enabled_markdown'            => 1,
			'enabled_llms_txt'            => 1,
			'enabled_content_negotiation' => 0,
			'base_path'                   => 'llm',
			'post_types'                  => array( 'post' ),
			'llms_send_noindex'=> 1,
			'md_send_noindex'   => 1,
			'llms_regen_mode'  => 'auto',   // auto | manual
			'llms_recent_limit'=> 30,       // per post type
			'site_title_override' => '',
			'site_description_override' => '',
			'site_author_override' => '',
			'sitemap_url'      => '/sitemap.xml',
			'llms_custom_markdown' => '',
			'llms_essential_links' => '',
			'llms_show_excerpt' => 0,
			'llms_show_language' => 0,
			'extensions' => array(),
			'excluded_posts'   => array(),
		);
	}

	/**
	 * Check whether a post type can be exported by the plugin.
	 *
	 * @param string $post_type Post type key.
	 * @return bool True when the post type is public and supported.
	 */
	public function is_exportable_post_type( string $post_type ): bool {
		$post_type = sanitize_key( (string) $post_type );
		if ( $post_type === '' || $post_type === 'attachment' ) {
			return false;
		}

		if ( ! function_exists( 'post_type_exists' ) || ! post_type_exists( $post_type ) ) {
			return false;
		}

		$obj = get_post_type_object( $post_type );

		if ( ! $obj ) {
			return false;
		}

		$eligible = ! empty( $obj->public ) && ( ! empty( $obj->publicly_queryable ) || $post_type === 'page' );

		/**
		 * Filter whether a post type is eligible for public LLM Friendly exports.
		 *
		 * Attachments are always denied before this filter. Use this to opt in
		 * public edge-case post types that intentionally set publicly_queryable
		 * to false but are still safe for Markdown/llms.txt exposure.
		 *
		 * @param bool   $eligible  Default hardened eligibility result.
		 * @param string $post_type Post type key.
		 * @param object $obj       WordPress post type object.
		 */
		return (bool) apply_filters( 'llmf_exportable_post_type', $eligible, $post_type, $obj );
	}

	/**
	 * Check whether a post may be exposed by public plugin outputs.
	 *
	 * @param WP_Post $post    Post object.
	 * @param string  $context Export context passed to llmf_can_export_post.
	 * @return bool True when the post is safe to expose.
	 */
	public function can_export_post( WP_Post $post, string $context ): bool {
		if ( ! $this->is_public_export_candidate( $post ) ) {
			return false;
		}

		if ( $this->is_post_excluded( $post ) ) {
			return false;
		}

		return (bool) apply_filters( 'llmf_can_export_post', true, $post, $context, $this->get() );
	}

	/**
	 * Return exportable public post type objects.
	 *
	 * @return array<string,object> Public post type objects keyed by name.
	 */
	public function exportable_post_types(): array {
		$post_types = get_post_types( array( 'public' => true ), 'objects' );
		if ( ! is_array( $post_types ) ) {
			return array();
		}

		$out = array();
		foreach ( $post_types as $name => $obj ) {
			$key = sanitize_key( (string) $name );
			if ( $this->is_exportable_post_type( $key ) ) {
				$out[ $key ] = $obj;
			}
		}

		return $out;
	}

	/**
	 * Sanitize a list of selected post types.
	 *
	 * @param mixed $raw      Raw post type list.
	 * @param bool  $fallback Allow the legacy default when reading previously stored settings.
	 * @return array<int,string> Exportable post type keys.
	 */
	public function sanitize_post_types( $raw, bool $fallback = true ): array {
		$raw = is_array( $raw ) ? $raw : array();
		$out = array();

		foreach ( $raw as $post_type ) {
			if ( ! is_string( $post_type ) ) {
				continue;
			}
			$post_type = sanitize_key( (string) $post_type );
			if ( $this->is_exportable_post_type( $post_type ) ) {
				$out[] = $post_type;
			}
		}

		$out = array_values( array_unique( $out ) );
		if ( ! $fallback || ! empty( $out ) ) {
			return $out;
		}

		if ( $this->is_exportable_post_type( 'post' ) ) {
			return array( 'post' );
		}

		$available = array_keys( $this->exportable_post_types() );

		return ! empty( $available ) ? array( (string) $available[0] ) : array();
	}

	/**
	 * Return selected exportable post types from an option array.
	 *
	 * @param array<string,mixed>|null $opt Optional options array.
	 * @return array<int,string> Exportable post type keys.
	 */
	public function selected_post_types( ?array $opt = null ): array {
		if ( $opt === null ) {
			$opt = $this->get();
		}

		return isset( $opt['post_types'] ) && is_array( $opt['post_types'] )
			? $this->sanitize_post_types( $opt['post_types'] )
			: array();
	}

	/**
	 * Check whether a post type is selected for plugin exports.
	 *
	 * @param string                   $post_type Post type key.
	 * @param array<string,mixed>|null $opt       Optional options array.
	 * @return bool True when the type is selected and exportable.
	 */
	public function is_selected_post_type( string $post_type, ?array $opt = null ): bool {
		$post_type = sanitize_key( (string) $post_type );
		if ( $post_type === '' ) {
			return false;
		}

		return in_array( $post_type, $this->selected_post_types( $opt ), true );
	}

	/**
	 * Sanitize custom markdown inserted into llms.txt.
	 *
	 * We do NOT attempt to fully parse Markdown here; the goal is to keep it as-is
	 * while normalizing newlines and trimming.
	 *
	 * @param string $value
	 * @return string
	 */
	private function sanitize_llms_custom_markdown( $value ) {
		// Both options.php and our AJAX boundary have already removed WP slashes.
		$clean = $this->sanitize_markdown_block( (string) $value );
		$clean = $this->strip_markdown_headings( $clean );
		$clean = $this->limit_markdown_length( $clean, self::CUSTOM_MD_MAX_LENGTH );

		if ( ! current_user_can( 'unfiltered_html' ) ) {
			$clean = wp_kses_post( $clean );
		}

		return $clean;
	}

	/**
	 * Sanitize curated llms.txt links.
	 *
	 * Accepted line format: Title | URL | Optional notes.
	 *
	 * @param string $value Raw textarea value.
	 * @return string Normalized lines.
	 */
	public function sanitize_essential_links( string $value, ?int &$invalid_line = null, ?int &$normalized_length = null ): string {
		$invalid_line = null;
		$value = Markdown::normalize_newlines( $value );
		$value = preg_replace( '/\x00+/', '', (string) $value );

		$lines = array();
		foreach ( explode( "\n", (string) $value ) as $index => $line ) {
			$line = trim( (string) $line );
			if ( $line === '' ) {
				continue;
			}

			$parts = array_map( 'trim', explode( '|', $line, 3 ) );
			if ( count( $parts ) < 2 ) {
				$invalid_line = $invalid_line ?? ( $index + 1 );
				continue;
			}

			$title = $this->sanitize_textline( $parts[0] );
			$url   = Markdown::url_destination( $parts[1], array( 'http', 'https' ), true );
			$notes = isset( $parts[2] ) ? $this->sanitize_textline( $parts[2] ) : '';

			if ( $title === '' || $url === '' ) {
				$invalid_line = $invalid_line ?? ( $index + 1 );
				continue;
			}

			$lines[] = $title . ' | ' . $url . ( $notes !== '' ? ' | ' . $notes : '' );
		}

		$clean = implode( "\n", $lines );
		if ( func_num_args() >= 3 ) {
			$normalized_length = self::text_length( $clean );
		}

		return $this->limit_markdown_length( $clean, self::CUSTOM_MD_MAX_LENGTH );
	}

	/**
	 * Sanitize per-post Markdown override while preserving Markdown structure.
	 *
	 * @param mixed $value Unslashed meta value.
	 * @return string Sanitized Markdown.
	 */
	public function sanitize_markdown_override( $value ): string {
		$value = is_string( $value ) ? $value : '';
		// The first line can be indented code. Keep spaces and tabs in a nonempty override.
		$value = str_replace( "\0", '', Markdown::normalize_newlines( $value ) );
		$value = trim( $value ) === '' ? '' : trim( $value, "\n" );
		$value = $this->limit_markdown_length( $value, $this->markdown_override_max_length() );

		if ( ! current_user_can( 'unfiltered_html' ) ) {
			$value = wp_kses_post( $value );
		}

		return (string) $value;
	}

	/** Share the effective limit with the editor, including a site's lower cap. */
	public function markdown_override_max_length(): int {
		return $this->bounded_int(
			apply_filters( 'llmf_markdown_override_max_length', self::MARKDOWN_OVERRIDE_MAX_LENGTH ),
			self::MARKDOWN_OVERRIDE_MAX_LENGTH,
			self::MARKDOWN_OVERRIDE_ABSOLUTE_MAX_LENGTH
		);
	}

	/**
	 * Sanitize the per-post one-line llms.txt description.
	 *
	 * @param mixed $value Raw description.
	 * @return string Sanitized description.
	 */
	public function sanitize_llms_description( $value ): string {
		$value = is_string( $value ) ? $value : '';
		$value = $this->sanitize_textline( $value );
		return $this->limit_markdown_length( $value, $this->description_max_length() );
	}

	/** Shared editor, REST schema and server-side description limit. */
	public function description_max_length(): int {
		return $this->bounded_int(
			apply_filters( 'llmf_llms_description_max_length', self::LLMS_DESCRIPTION_MAX_LENGTH ),
			self::LLMS_DESCRIPTION_MAX_LENGTH,
			self::LLMS_DESCRIPTION_ABSOLUTE_MAX_LENGTH
		);
	}

	/**
	 * Sanitize base path used in URLs (no leading/trailing slashes).
	 *
	 * @param string $path
	 * @return string
	 */
	public function sanitize_base_path( $path ) {
		$path = (string) $path;
		$path = trim( $path );
		$path = trim( $path, "/ \t\n\r\0\x0B" );
		$path = preg_replace( '~[^a-zA-Z0-9\-_]~', '-', $path );
		$path = preg_replace( '~-{2,}~', '-', (string) $path );
		$path = strtolower( (string) $path );
		return $path !== '' ? $path : 'llm';
	}

	/**
	 * Compute export path for a post (supports hierarchy).
	 *
	 * @param WP_Post $post
	 * @return string
	 */
	public function post_path( WP_Post $post ) {
		$pt_obj = get_post_type_object( $post->post_type );
		$hier   = $pt_obj && ! empty( $pt_obj->hierarchical );

		if ( $hier ) {
			$uri = get_page_uri( $post );
			$uri = is_string( $uri ) ? $uri : '';
			return ltrim( $uri, '/' );
		}

		return (string) $post->post_name;
	}

	/**
	 * Build the public Markdown export URL for a post.
	 *
	 * @param WP_Post $post Post object.
	 * @return string Markdown URL or empty string.
	 */
	public function markdown_url_for_post( WP_Post $post ): string {
		if ( ! $this->is_exportable_post_type( (string) $post->post_type ) ) {
			return '';
		}

		$opt  = $this->get();
		$base = $this->sanitize_base_path( isset( $opt['base_path'] ) ? (string) $opt['base_path'] : 'llm' );
		$path = $this->post_path( $post );

		if ( $base === '' || $path === '' ) {
			return '';
		}

		return home_url( '/' . $base . '/' . rawurlencode( (string) $post->post_type ) . '/' . $this->rawurlencode_path( $path ) . '.md' );
	}

	/** A permitted post still needs a usable path before it can have a Markdown link. */
	public function index_markdown_url( WP_Post $post ): string {
		$opt = $this->get();
		if ( empty( $opt['enabled_markdown'] ) || ! $this->is_selected_post_type( $post->post_type, $opt ) || ! $this->can_export_post( $post, 'markdown' ) ) {
			return '';
		}
		return Markdown::url_destination( $this->markdown_url_for_post( $post ), array( 'http', 'https' ), false );
	}

	/** Choose a destination after the caller has checked the llms export context. */
	public function index_url( WP_Post $post, ?bool &$uses_markdown = null ): string {
		$url = $this->index_markdown_url( $post );
		$uses_markdown = $url !== '';
		return $uses_markdown ? $url : $this->canonical_url( $post );
	}

	/**
	 * Get site title for llms.txt (override or WP setting).
	 *
	 * @return string
	 */
	public function site_title() {
		$opt = $this->get();
		$t   = trim( (string) $opt['site_title_override'] );
		if ( $t !== '' ) {
			return $t;
		}

		$wp = (string) get_bloginfo( 'name' );
		return trim( $wp );
	}

	/**
	 * Get site description for llms.txt (override or WP setting).
	 *
	 * @return string
	 */
	public function site_description() {
		$opt = $this->get();
		$d   = trim( (string) $opt['site_description_override'] );
		if ( $d !== '' ) {
			return $d;
		}

		$wp = (string) get_bloginfo( 'description' );
		return trim( $wp );
	}

	/**
	 * Get the global Markdown metadata author override.
	 *
	 * @return string
	 */
	public function site_author_override(): string {
		$opt = $this->get();

		return $this->sanitize_textline( isset( $opt['site_author_override'] ) ? $opt['site_author_override'] : '' );
	}

	/**
	 * Get the author name for Markdown metadata.
	 *
	 * @param WP_Post $post Post object.
	 * @return string
	 */
	public function author_name_for_post( WP_Post $post ): string {
		$override = $this->site_author_override();
		if ( $override !== '' ) {
			return $override;
		}

		$author = get_the_author_meta( 'display_name', (int) $post->post_author );

		return $this->sanitize_textline( is_string( $author ) ? $author : '' );
	}

	/**
	 * Get the publisher name for Markdown metadata.
	 *
	 * @return string
	 */
	public function publisher_name(): string {
		return $this->sanitize_textline( $this->site_title() );
	}

	/**
	 * Get the best one-line description for llms.txt and Markdown metadata.
	 *
	 * Priority: explicit LLM description, SEO meta description, explicit excerpt,
	 * then a short content-derived fallback.
	 *
	 * @param WP_Post $post Post object.
	 * @return string
	 */
	public function llms_description_for_post( WP_Post $post ): string {
		if ( $this->get()['content_profile'] === 'enhanced' ) {
			return Content::description( $post, $this )['text'];
		}
		if ( ! ( $post instanceof WP_Post ) ) {
			return '';
		}

		$custom = get_post_meta( $post->ID, self::META_LLMS_DESCRIPTION, true );
		$custom = $this->sanitize_llms_description( is_string( $custom ) ? $custom : '' );
		if ( $custom !== '' ) {
			return $custom;
		}

		$seo = $this->seo_description_for_post( $post );
		if ( $seo !== '' ) {
			return $seo;
		}

		$excerpt = $this->explicit_excerpt_for_post( $post );
		if ( $excerpt !== '' ) {
			return $excerpt;
		}

		$raw     = wp_strip_all_tags( (string) $post->post_content, true );
		$raw     = html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$raw     = $this->sanitize_textline( $raw );
		$summary = wp_trim_words( $raw, 30, '…' );

		return $this->sanitize_llms_description( $summary );
	}

	/**
	 * Normalize and validate sitemap URL/path.
	 *
	 * Accepts absolute URL or site-relative path.
	 *
	 * @param string $value
	 * @return string
	 */
	public function sanitize_sitemap_url( $value ) {
		$value = html_entity_decode( wp_strip_all_tags( (string) $value, true ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( preg_match( '/[\x00-\x1F\x7F]/u', (string) $value ) ) {
			return '/sitemap.xml';
		}
		$value = trim( (string) $value );
		if ( $value === '' ) {
			return '/sitemap.xml';
		}

		if ( preg_match( '~^https?://~i', $value ) ) {
			$url = esc_url_raw( $value, array( 'http', 'https' ) );

			if ( $url === '' ) {
				return '/sitemap.xml';
			}
			$parts = wp_parse_url( $url );
			if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
				return '/sitemap.xml';
			}

			if ( $this->is_same_origin_url( $url ) || apply_filters( 'llmf_allow_external_sitemap_url', false, $url ) ) {
				return $url;
			}

			return '/sitemap.xml';
		}

		if ( preg_match( '~^[a-z][a-z0-9+.-]*:~i', $value ) || strpos( $value, '//' ) === 0 ) {
			return '/sitemap.xml';
		}

		if ( $value[0] !== '/' ) {
			$value = '/' . $value;
		}

		$value = str_replace( array( '<', '>', '"', "'" ), '', $value );
		$value = esc_url_raw( $value );

		// Keep as path; will be expanded via home_url() when output.
		return $value !== '' ? $value : '/sitemap.xml';
	}

	/**
	 * Normalize a configured URL or path to an absolute HTTP(S) URL.
	 *
	 * @param mixed $url Raw URL or site-relative path.
	 * @return string Absolute URL or empty string.
	 */
	public function absolute_http_url( $url ): string {
		$url = Markdown::url_destination( $url, array( 'http', 'https' ), true );
		if ( $url === '' ) {
			return '';
		}

		if ( preg_match( '~^https?://~i', $url ) ) {
			return Markdown::url_destination( $url, array( 'http', 'https' ), false );
		}

		if ( strpos( $url, '/' ) === 0 ) {
			return Markdown::url_destination( home_url( $url ), array( 'http', 'https' ), false );
		}

		return Markdown::url_destination( home_url( '/' . ltrim( $url, '/' ) ), array( 'http', 'https' ), false );
	}

	/**
	 * Sanitize a custom Markdown block for insertion into llms.txt.
	 *
	 * The method normalizes newlines, removes null bytes, and trims whitespace
	 * to prepare safe insertion without breaking Markdown formatting.
	 *
	 * @param string $md Custom Markdown block provided by the user.
	 *
	 * @return string Cleaned Markdown without control bytes and with unified line breaks.
	 */
	private function sanitize_markdown_block( $md ) {
		$md = (string) $md;
		$md = str_replace( array( "\r\n", "\r" ), "\n", $md );
		$md = preg_replace( '/\x00+/', '', $md );
		$md = trim( $md );

		return $md;
	}

	/**
	 * Keep the free-form llms.txt notes area from introducing Markdown headings.
	 *
	 * The llms.txt proposal reserves H2 sections for file lists. Custom headings
	 * before those sections can make the document ambiguous for parsers.
	 *
	 * @param string $markdown User-supplied Markdown block.
	 * @return string Markdown block with heading markers removed outside code fences.
	 */
	private function strip_markdown_headings( string $markdown ): string {
		$markdown = preg_replace_callback(
			'~<h[1-6][^>]*>(.*?)</h[1-6]>~is',
			function ( $m ) {
				return "\n" . $this->sanitize_textline( $m[1] ) . "\n";
			},
			$markdown
		);

		$lines   = explode( "\n", Markdown::normalize_newlines( (string) $markdown ) );
		$out     = array();
		$in_code = false;

		for ( $i = 0; $i < count( $lines ); $i ++ ) {
			$line = (string) $lines[ $i ];
			$trim = trim( $line );

			if ( preg_match( '/^\s{0,3}(```+|~~~+)/', $line ) ) {
				$in_code = ! $in_code;
				$out[]   = $line;
				continue;
			}

			if ( $in_code ) {
				$out[] = $line;
				continue;
			}

			if ( $trim !== '' && isset( $lines[ $i + 1 ] ) && preg_match( '/^\s{0,3}(=+|-+)\s*$/', (string) $lines[ $i + 1 ] ) ) {
				$out[] = $line;
				$i ++;
				continue;
			}

			if ( preg_match( '/^\s{0,3}#{1,6}\s*(.*?)\s*#*\s*$/u', $line, $m ) ) {
				$line = trim( (string) $m[1] );
			}

			$out[] = $line;
		}

		return trim( implode( "\n", $out ) );
	}

	/**
	 * Get SEO plugin description metadata for a post.
	 *
	 * @param WP_Post $post Post object.
	 * @return string
	 */
	private function seo_description_for_post( WP_Post $post ): string {
		$keys = array( '_yoast_wpseo_metadesc', 'wpseo_metadesc' );

		foreach ( $keys as $key ) {
			$value = get_post_meta( $post->ID, $key, true );
			$value = $this->sanitize_llms_description( is_string( $value ) ? $value : '' );
			if ( $value !== '' ) {
				return $value;
			}
		}

		return '';
	}

	/**
	 * Get only the explicit WordPress excerpt for a post.
	 *
	 * @param WP_Post $post Post object.
	 * @return string
	 */
	private function explicit_excerpt_for_post( WP_Post $post ): string {
		if ( trim( (string) $post->post_excerpt ) === '' ) {
			return '';
		}

		$excerpt = get_the_excerpt( $post );

		return $this->sanitize_llms_description( is_string( $excerpt ) ? $excerpt : '' );
	}

	/**
	 * Normalize the exclusion list into a safe structure.
	 *
	 * Stored structure:
	 * [
	 *   'post' => [ 12, 15 ],
	 *   'page' => [ 22 ]
	 * ]
	 *
	 * @param mixed $raw Input data from the settings form.
	 *
	 * @return array<string,array<int,int>> Filtered IDs by post type.
	 */
	public function sanitize_excluded_posts( $raw ): array {
		$result = array();

		if ( ! is_array( $raw ) ) {
			return $result;
		}

		foreach ( $raw as $type => $ids ) {
			$type = sanitize_key( (string) $type );
			if ( $type === '' || ! $this->is_exportable_post_type( $type ) || ! is_array( $ids ) ) {
				continue;
			}

			$max_ids = $this->exclusion_limit( $type );

			$stored = array_fill_keys( $this->excluded_post_ids( $type ), true );
			$unique = array();
			foreach ( $ids as $id ) {
				if ( ( is_int( $id ) || is_string( $id ) ) && filter_var( $id, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) ) ) {
					$unique[ (int) $id ] = true;
				}
			}

			$clean_ids = array();
			foreach ( array_chunk( $unique, 100, true ) as $batch ) {
				$new_ids = array_keys( array_diff_key( $batch, $stored ) );
				if ( $new_ids && function_exists( '_prime_post_caches' ) ) {
					_prime_post_caches( $new_ids, false, false );
				}
				foreach ( $batch as $id => $unused ) {
					// Only new exclusions require current visibility. A stored ID stays until unchecked.
					if ( ! isset( $stored[ $id ] ) ) {
						$post = get_post( $id );
						if ( ! ( $post instanceof WP_Post ) || $post->post_type !== $type || ! $this->is_public_export_candidate( $post )
							|| ! apply_filters( 'llmf_can_export_post', true, $post, 'llms' ) ) {
							continue;
						}
					}
					$clean_ids[] = $id;
					if ( count( $clean_ids ) >= $max_ids ) {
						break 2;
					}
				}
			}

			if ( ! empty( $clean_ids ) ) {
				$result[ $type ] = $clean_ids;
			}
		}

		return $result;
	}

	public function exclusion_limit( string $type ): int {
		return $this->bounded_int(
			apply_filters( 'llmf_max_excluded_posts_per_type', self::EXCLUDED_POSTS_MAX_PER_TYPE, $type ),
			self::EXCLUDED_POSTS_MAX_PER_TYPE,
			self::EXCLUDED_POSTS_ABSOLUTE_MAX_PER_TYPE
		);
	}

	/**
	 * Return list of IDs excluded from export for a given post type.
	 *
	 * @param string $post_type Post type.
	 *
	 * @return array<int,int> List of unique post IDs.
	 */
	public function excluded_post_ids( string $post_type ): array {
		$post_type = sanitize_key( (string) $post_type );
		if ( $post_type === '' ) {
			return array();
		}

		$opt = $this->get();
		$map = isset( $opt['excluded_posts'] ) && is_array( $opt['excluded_posts'] ) ? $opt['excluded_posts'] : array();
		if ( ! isset( $map[ $post_type ] ) || ! is_array( $map[ $post_type ] ) ) {
			return array();
		}

		$out = array();
		foreach ( $map[ $post_type ] as $id ) {
			$id = (int) $id;
			if ( $id > 0 ) {
				$out[] = $id;
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * Check whether a post is excluded from llms.txt and Markdown exports.
	 *
	 * @param WP_Post $post Post object.
	 *
	 * @return bool True if the post is marked as excluded.
	 */
	public function is_post_excluded( WP_Post $post ): bool {
		$type = (string) $post->post_type;
		if ( $this->snapshot !== null ) {
			$this->excluded_sets[ $type ] ??= array_fill_keys( $this->excluded_post_ids( $type ), true );
			return isset( $this->excluded_sets[ $type ][ (int) $post->ID ] );
		}
		return in_array( (int) $post->ID, $this->excluded_post_ids( $type ), true );
	}

	/**
	 * Convert a sitemap setting into an absolute URL.
	 *
	 * @return string
	 */
	public function sitemap_absolute_url() {
		$opt = $this->get();
		$v   = $this->sanitize_sitemap_url( (string) $opt['sitemap_url'] );

		$absolute = $this->absolute_http_url( $v );

		return $absolute !== '' ? $absolute : home_url( '/sitemap.xml' );
	}

	/**
	 * Check whether a post is a public non-password-protected export candidate.
	 *
	 * @param WP_Post $post Post object.
	 * @return bool True when the post passes base export constraints.
	 */
	private function is_public_export_candidate( WP_Post $post ): bool {
		if ( ! $this->is_exportable_post_type( (string) $post->post_type ) ) {
			return false;
		}

		if ( $post->post_status !== 'publish' ) {
			return false;
		}

		return empty( $post->post_password ) && ! post_password_required( $post );
	}

	/** Count Unicode characters consistently with the Markdown limit. */
	public static function text_length( string $value ): int {
		if ( function_exists( 'mb_strlen' ) ) {
			return (int) mb_strlen( $value, 'UTF-8' );
		}
		$count = preg_match_all( '/./us', $value );
		return $count === false ? strlen( $value ) : $count;
	}

	/**
	 * Limit Markdown text length without breaking multibyte strings when possible.
	 *
	 * @param string $value Markdown text.
	 * @param int    $max   Maximum character length.
	 * @return string Limited Markdown text.
	 */
	private function limit_markdown_length( string $value, int $max ): string {
		if ( $max <= 0 || strlen( $value ) <= $max ) {
			return $value;
		}

		if ( function_exists( 'mb_strlen' ) && function_exists( 'mb_substr' ) ) {
			if ( mb_strlen( $value, 'UTF-8' ) > $max ) {
				return mb_substr( $value, 0, $max, 'UTF-8' );
			}

			return $value;
		}

		// The 200,000-character override exceeds PCRE's 65,535 repetition limit.
		$end = 0;
		for ( $i = 0; $i < $max && isset( $value[ $end ] ); $i ++ ) {
			do {
				$end ++;
			} while ( isset( $value[ $end ] ) && ( ord( $value[ $end ] ) & 0xc0 ) === 0x80 );
		}
		return substr( $value, 0, $end );
	}

	/**
	 * Normalize a filtered integer while enforcing a hard upper bound.
	 *
	 * @param mixed  $filtered     Value returned by the filter.
	 * @param int    $default      Default value.
	 * @param int    $absolute_max Hard maximum value.
	 * @return int Bounded positive integer.
	 */
	private function bounded_int( $filtered, int $default, int $absolute_max ): int {
		$value = (int) $filtered;
		if ( $value < 1 ) {
			$value = $default;
		}

		if ( $absolute_max > 0 && $value > $absolute_max ) {
			$value = $absolute_max;
		}

		return $value;
	}

	/**
	 * Check whether an absolute URL points to the current site's origin.
	 *
	 * @param string $url Absolute URL.
	 * @return bool True when scheme, host, and port match home_url().
	 */
	private function is_same_origin_url( string $url ): bool {
		$target = wp_parse_url( $url );
		$home   = wp_parse_url( home_url( '/' ) );

		if ( ! is_array( $target ) || ! is_array( $home ) ) {
			return false;
		}

		$target_scheme = isset( $target['scheme'] ) ? strtolower( (string) $target['scheme'] ) : '';
		$home_scheme   = isset( $home['scheme'] ) ? strtolower( (string) $home['scheme'] ) : '';
		$target_host   = isset( $target['host'] ) ? strtolower( (string) $target['host'] ) : '';
		$home_host     = isset( $home['host'] ) ? strtolower( (string) $home['host'] ) : '';

		if ( $target_scheme === '' || $home_scheme === '' || $target_host === '' || $home_host === '' ) {
			return false;
		}

		$target_port = isset( $target['port'] ) ? (int) $target['port'] : $this->default_port_for_scheme( $target_scheme );
		$home_port   = isset( $home['port'] ) ? (int) $home['port'] : $this->default_port_for_scheme( $home_scheme );

		return $target_scheme === $home_scheme && $target_host === $home_host && $target_port === $home_port;
	}

	/**
	 * Return default port for an URL scheme.
	 *
	 * @param string $scheme URL scheme.
	 * @return int Default port or 0.
	 */
	private function default_port_for_scheme( string $scheme ): int {
		if ( $scheme === 'https' ) {
			return 443;
		}

		if ( $scheme === 'http' ) {
			return 80;
		}

		return 0;
	}

	/**
	 * Rawurlencode each segment of a path while preserving slashes.
	 *
	 * @param string $path Raw path.
	 * @return string Encoded path.
	 */
	private function rawurlencode_path( string $path ): string {
		$path  = ltrim( (string) $path, '/' );
		$parts = explode( '/', $path );
		$out   = array();

		foreach ( $parts as $part ) {
			$out[] = rawurlencode( (string) $part );
		}

		return implode( '/', $out );
	}

	/**
	 * Sanitize one-line text.
	 *
	 * @param mixed $value
	 * @return string
	 */
	private function sanitize_textline( $value ) {
		$s = (string) $value;
		$s = wp_strip_all_tags( $s, true );
		$s = html_entity_decode( $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$s = str_replace( array( "\r\n", "\r", "\n" ), ' ', $s );
		$s = preg_replace( '/\s+/u', ' ', $s );
		return trim( (string) $s );
	}
}
