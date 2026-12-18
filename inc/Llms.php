<?php

namespace LLMFriendly;

use WP_Post;
use WP_Query;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * llms.txt generation, caching, and output.
 */
final class Llms {
	public const PUBLICATION_KEY = 'llmf_root_publication';
	public const LEASE_KEY = 'llmf_root_lease';
	private const LOCK_KEY = 'llmf_llms_regen_lock';
	private const RETRY_KEY = 'llmf_llms_regen_retry';

	/**
	 * WP-Cron hook used to coalesce automatic regeneration.
	 */
	private const SCHEDULED_REGEN_HOOK = 'llmf_regenerate_llms_cache';

	/**
	 * Maximum bytes returned by the admin preview.
	 */
	private const PREVIEW_MAX_LENGTH = 60000;

	/**
	 * @var Options
	 */
	private Options $options;
	private array $root_ids = array();
	private array $root_dependencies = array();

	/**
	 * @param Options $options
	 */
	public function __construct( Options $options, bool $hooks = true ) {
		$this->options = $options;
		if ( ! $hooks ) {
			return;
		}

		add_action( 'save_post', array( $this, 'maybe_regenerate_on_save' ), 20, 3 );
		add_action( 'transition_post_status', array( $this, 'maybe_regenerate_on_status_change' ), 20, 3 );
		add_action( 'delete_post', array( $this, 'maybe_regenerate_on_delete' ), 20, 2 );
		add_action( 'added_post_meta', array( $this, 'maybe_clear_cache_on_description_meta_change' ), 20, 4 );
		add_action( 'updated_post_meta', array( $this, 'maybe_clear_cache_on_description_meta_change' ), 20, 4 );
		add_action( 'deleted_post_meta', array( $this, 'maybe_clear_cache_on_description_meta_change' ), 20, 4 );
		add_action( self::SCHEDULED_REGEN_HOOK, array( $this, 'regenerate_from_schedule' ) );
	}

	/**
	 * Regenerate llms.txt cache if mode is auto and post fits criteria.
	 *
	 * @param int $post_id
	 * @param WP_Post $post
	 * @param bool $update
	 *
	 * @return void
	 */
	public function maybe_regenerate_on_save( int $post_id, WP_Post $post, bool $update ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		$this->maybe_regenerate_for_post( $post );
	}

	/**
	 * Regenerate cache when a published exportable post changes visibility.
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status.
	 * @param WP_Post $post Post object.
	 * @return void
	 */
	public function maybe_regenerate_on_status_change( string $new_status, string $old_status, WP_Post $post ): void {
		if ( $new_status === $old_status ) {
			return;
		}

		if ( $new_status !== 'publish' && $old_status !== 'publish' ) {
			return;
		}

		$this->maybe_regenerate_for_post( $post );
	}

	/**
	 * Regenerate cache when an exportable post is deleted.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post Post object.
	 * @return void
	 */
	public function maybe_regenerate_on_delete( int $post_id, WP_Post $post ): void {
		if ( ! ( $post instanceof WP_Post ) || $post->post_status !== 'publish' ) {
			return;
		}
		if ( $post->post_type === 'wp_block' ) {
			$this->clear_cache();
			return;
		}
		$opt = $this->options->get();
		if ( ! empty( $opt['enabled_llms_txt'] ) && $this->options->is_selected_post_type( (string) $post->post_type, $opt ) ) {
			$this->clear_cache();
		}

		$this->maybe_regenerate_for_post( $post );
	}

	/**
	 * Clear cached llms.txt when metadata used in item descriptions changes directly.
	 *
	 * @param mixed  $meta_id    Meta row ID.
	 * @param int    $post_id    Post ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value Meta value.
	 * @return void
	 */
	public function maybe_clear_cache_on_description_meta_change( $meta_id, int $post_id, string $meta_key, $meta_value = null ): void {
		$description_keys = array(
			Options::META_LLMS_DESCRIPTION,
			'_yoast_wpseo_metadesc',
			'wpseo_metadesc',
		);

		if ( ! in_array( $meta_key, $description_keys, true ) ) {
			return;
		}

		$post = get_post( $post_id );
		if ( ! ( $post instanceof WP_Post ) ) {
			return;
		}

		$this->clear_cache_for_post( $post );
	}

	/**
	 * Regenerate llms.txt when auto mode is enabled and the post is selected.
	 *
	 * @param WP_Post $post Post object.
	 * @return void
	 */
	private function maybe_regenerate_for_post( WP_Post $post ): void {
		$opt = $this->options->get();
		if ( $post->post_type === 'wp_block' ) {
			if ( $post->post_status !== 'publish' || $post->post_password !== '' || $opt['llms_regen_mode'] === 'auto' ) {
				$this->clear_cache();
			}
			return;
		}

		if ( empty( $opt['enabled_llms_txt'] ) ) {
			return;
		}

		if ( ! $this->options->is_selected_post_type( (string) $post->post_type, $opt ) ) {
			return;
		}

		// Privacy changes revoke cached publication even in manual mode.
		if ( ! $this->options->can_export_post( $post, 'llms' ) ) {
			$this->clear_cache();
		}
		if ( (string) $opt['llms_regen_mode'] !== 'auto' ) {
			return;
		}

		$this->schedule_regeneration();
	}

	/**
	 * Clear cached llms.txt when auto mode is enabled and the post is listed.
	 *
	 * @param WP_Post $post Post object.
	 * @return void
	 */
	private function clear_cache_for_post( WP_Post $post ): void {
		$opt = $this->options->get();

		if ( empty( $opt['enabled_llms_txt'] ) || (string) $opt['llms_regen_mode'] !== 'auto' ) {
			return;
		}

		if ( ! $this->options->is_selected_post_type( (string) $post->post_type, $opt ) ) {
			return;
		}

		if ( ! $this->options->can_export_post( $post, 'llms' ) ) {
			return;
		}

		$this->clear_cache();
	}

	/**
	 * Reset cached llms.txt content without changing user settings.
	 *
	 * @return void
	 */
	private function clear_cache(): void {
		delete_option( self::PUBLICATION_KEY );
	}

	public static function locked(): bool {
		// Respect an in-flight regeneration started by the previous plugin version.
		return (bool) get_transient( self::LOCK_KEY ) || Lease::held( self::LEASE_KEY );
	}

	/** WP-Cron already coalesces pending events for this hook. */
	private function schedule_regeneration( int $delay = 5 ): void {
		if ( wp_next_scheduled( self::SCHEDULED_REGEN_HOOK ) ) {
			return;
		}
		if ( ! wp_schedule_single_event( time() + $delay, self::SCHEDULED_REGEN_HOOK ) && $delay === 5 ) {
			$this->regenerate();
		}
	}

	public function regenerate_from_schedule(): void {
		$opt = $this->options->get();
		if ( empty( $opt['enabled_llms_txt'] ) || $opt['llms_regen_mode'] !== 'auto' || $this->regenerate() ) {
			delete_transient( self::RETRY_KEY );
			return;
		}
		$attempt = (int) get_transient( self::RETRY_KEY );
		if ( $attempt < 3 ) {
			set_transient( self::RETRY_KEY, $attempt + 1, 15 * MINUTE_IN_SECONDS );
			$this->schedule_regeneration( 30 * ( 1 << $attempt ) );
		} else {
			delete_transient( self::RETRY_KEY );
		}
	}

	/** Manual requests and cache misses may rebuild in either regeneration mode. */
	public function regenerate( bool $force = false ): bool {
		if ( get_transient( self::LOCK_KEY ) ) {
			return false;
		}
		$lease = Lease::acquire( self::LEASE_KEY, 120 );
		if ( ! $lease ) {
			return false;
		}

		try {
			$generation = ( new Catalog( $this->options, false ) )->generation( false, $stored_generation );
			$snapshot = $this->options->snapshot();
			$settings_hash = $this->settings_hash_from_options( $snapshot->get() );
			$builder = new self( $snapshot, false );
			$content = Content::anonymous( function () use ( $builder ) { return $builder->build_llms_txt(); } );

			// Compare with a fresh view of changes by other workers before publication.
			Options::refresh_worker_cache( array( 'llmf_catalog_generation', Options::OPTION_KEY, self::PUBLICATION_KEY ) );
			$previous = get_option( self::PUBLICATION_KEY, array() );
			$publication = array(
				'content'       => $content,
				'timestamp'     => time(),
				'revision'      => 1 + (int) ( $previous['revision'] ?? 0 ),
				'settings_hash' => $settings_hash,
				'ids'           => $builder->root_ids,
				'dependencies'  => $builder->root_dependencies,
			);
			$publication['digest'] = self::digest( $publication );
			if ( $generation !== ( new Catalog( $this->options, false ) )->generation()
				|| $settings_hash !== $this->settings_hash_from_options( $this->options->get() )
				|| ! $lease->owned() ) {
				return false;
			}
			if ( ! $this->options->update_cache( $publication, $lease, $stored_generation ) ) {
				return false;
			}
			// A scan may have finished while the root was missing or still in manual mode.
			if ( $snapshot->get()['llms_index_mode'] === 'structured'
				&& ( ( $previous['content'] ?? '' ) !== $content || ( $previous['digest'] ?? '' ) !== self::digest( $previous ) )
				&& ! wp_next_scheduled( 'llmf_catalog_scan' ) ) {
				wp_schedule_single_event( time() + 10, 'llmf_catalog_scan' );
			}
			return true;
		} finally {
			$lease->release();
		}
	}

	/** A missing or mismatched visibility manifest invalidates the entire document. */
	private static function digest( array $publication ): string {
		unset( $publication['digest'] );
		return hash( 'sha256', serialize( $publication ) );
	}

	/**
	 * Build a read-only admin preview of llms.txt without touching the cache.
	 *
	 * @return array<string,mixed>
	 */
	public function preview(): array {
		$opt     = $this->options->get();
		$enabled = ! empty( $opt['enabled_llms_txt'] );
		$content = $this->generated_content();
		$full    = rtrim( Markdown::normalize_blocks( $content ) ) . ( $content !== '' ? "\n" : '' );
		$preview = $full;
		$truncated = false;

		if ( strlen( $preview ) > self::PREVIEW_MAX_LENGTH ) {
			$preview   = ( function_exists( 'mb_strcut' ) ? mb_strcut( $preview, 0, self::PREVIEW_MAX_LENGTH, 'UTF-8' ) : substr( $preview, 0, self::PREVIEW_MAX_LENGTH ) ) . "\n\n[Preview truncated]\n";
			$truncated = true;
		}

		return array(
			'enabled'     => $enabled,
			'url'         => home_url( '/llms.txt' ),
			'content'     => $preview,
			'contentHash' => $full !== '' ? sha1( $full ) : '',
			'generatedAt' => gmdate( 'c' ),
			'cacheStatus' => $this->cache_status_from_options( $opt ),
			'truncated'   => $truncated,
		);
	}

	/** Full read-only output for analysis; unlike preview(), it is never truncated. */
	public function generated_content(): string {
		$builder = new self( $this->options->snapshot(), false );
		return empty( $builder->options->get()['enabled_llms_txt'] ) ? '' : Content::anonymous( function () use ( $builder ) { return $builder->build_llms_txt(); } );
	}

	/** Read-only view shared by HTTP, the overview and coverage. */
	private function current_publication( array $opt ): ?array {
		$publication = get_option( self::PUBLICATION_KEY, null );
		if ( empty( $opt['enabled_llms_txt'] ) || ! is_array( $publication )
			|| empty( $publication['content'] ) || ! is_string( $publication['content'] )
			|| ! isset( $publication['timestamp'], $publication['revision'], $publication['ids'], $publication['dependencies'] )
			|| ! is_array( $publication['ids'] ) || ! is_array( $publication['dependencies'] )
			|| ( $publication['settings_hash'] ?? null ) !== $this->settings_hash_from_options( $opt )
			|| ( $publication['digest'] ?? null ) !== self::digest( $publication )
			|| ! $this->cached_root_is_public( $publication, new Options( $opt ) ) ) {
			return null;
		}
		return $publication;
	}

	public function published_content(): string {
		$publication = $this->current_publication( $this->options->get() );
		return $publication ? rtrim( Markdown::normalize_blocks( $publication['content'] ) ) . "\n" : '';
	}

	private function cached_root_is_public( array $publication, Options $options ): bool {
		return Content::anonymous( function () use ( $publication, $options ) {
			$catalog = new Catalog( $options, false );
			$ids = $publication['ids'];
			$dependencies = $publication['dependencies'];
			if ( function_exists( '_prime_post_caches' ) ) {
				foreach ( array_chunk( array_unique( array_merge( array_keys( $ids ), $dependencies ) ), Catalog::BATCH_SIZE ) as $batch ) {
					_prime_post_caches( $batch, false, false );
				}
			}
			foreach ( $ids as $id => $entry ) {
				$post = get_post( $id );
				if ( ! $post || ( $entry['kind'] === 'selected' ? ! $catalog->eligible( $post ) : ! $options->can_export_post( $post, 'llms' ) )
					|| $entry['markdown'] !== ( $options->index_markdown_url( $post ) !== '' ) ) {
					return false;
				}
			}
			foreach ( $dependencies as $id ) {
				if ( ! Content::public_reusable( get_post( $id ) ) ) {
					return false;
				}
			}
			return true;
		} );
	}

	/** Collect dependencies once, alongside the exact description used in the map. */
	private function root_description( WP_Post $post ): string {
		if ( $this->options->get()['content_profile'] !== 'enhanced' ) {
			return $this->options->llms_description_for_post( $post );
		}
		$analysis = Content::analyze_source( $post->post_content );
		foreach ( array_keys( $analysis['dependencies'] ) as $id ) {
			if ( Content::public_reusable( get_post( $id ) ) ) {
				$this->root_dependencies[ $id ] = (int) $id;
			}
		}
		return Content::description( $post, $this->options, $analysis )['text'];
	}

	private function track_root_post( WP_Post $post, string $kind, bool $markdown ): void {
		$this->root_ids[ $post->ID ] = array( 'kind' => $kind, 'markdown' => $markdown );
	}

	/** Never fall back to a rejected snapshot, even if a purge or a write fails. */
	private function publication_for_output(): ?array {
		$publication = $this->current_publication( $this->options->get() );
		if ( $publication ) {
			return $publication;
		}
		if ( ! $this->regenerate() ) {
			return null;
		}
		return $this->current_publication( $this->options->get() );
	}

	public function output(): void {
		$opt = $this->options->get();
		if ( empty( $opt['enabled_llms_txt'] ) ) {
			status_header( 404 );
			echo esc_html__( 'Not Found', 'llm-friendly' );
			exit;
		}

		$publication = $this->publication_for_output();
		if ( ! $publication ) {
			Response::send_service_unavailable( 10 );
		}
		$ts = $publication['timestamp'];
		$rev = $publication['revision'];
		$md = rtrim( Markdown::normalize_blocks( $publication['content'] ) ) . "\n";
		$etag = '"' . sha1( $md . '|' . $ts . '|' . $rev ) . '"';
		$hash = sha1( $publication['content'] );
		$settings_hash = $publication['settings_hash'];

		$headers = array(
			'Content-Type: text/markdown; charset=UTF-8',
			'X-Content-Type-Options: nosniff',
		);

		if ( ! empty( $opt['llms_send_noindex'] ) ) {
			$headers[] = 'X-Robots-Tag: noindex';
		}

		if ( apply_filters( 'llmf_debug_headers_enabled', false ) ) {
			if ( $ts > 0 ) {
				$headers['X-LLMF-Build'] = (string) $ts;
			}
			if ( $rev > 0 ) {
				$headers['X-LLMF-Rev'] = (string) $rev;
			}
			if ( $hash !== '' ) {
				$headers['X-LLMF-Hash'] = $hash;
			}
			if ( $settings_hash !== '' ) {
				$headers['X-LLMF-Settings-Hash'] = $settings_hash;
			}
		}

		Response::send_conditional_headers(
			$headers,
			$etag,
			$ts > 0 ? $ts : time(),
			false
		);
		if ( Response::request_method() !== 'HEAD' ) {
			echo $md; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/markdown body is sanitized while being built.
		}
		exit;
	}

	/**
	 * Return a simple cache status label for admin UI.
	 *
	 * @param array<string,mixed> $opt Current options.
	 * @return string Cache status.
	 */
	public function cache_status_from_options( array $opt ): string {
		if ( empty( $opt['enabled_llms_txt'] ) ) {
			return 'disabled';
		}
		if ( ! get_option( self::PUBLICATION_KEY, null ) ) {
			return 'not_cached';
		}
		return $this->current_publication( $opt ) ? 'cached' : 'needs_regeneration';
	}

	/**
	 * Build llms.txt content in llmstxt.org format.
	 *
	 * @return string
	 */
	private function build_llms_txt(): string {
		$this->root_ids = array();
		$this->root_dependencies = array();
		$opt = $this->options->get();
		if ( $opt['llms_index_mode'] === 'structured' ) {
			return $this->build_structured();
		}

		$title = Markdown::plain_text_line( $this->options->site_title() );
		$desc  = Markdown::plain_text_line( $this->options->site_description() );

		if ( $desc === '' ) {
			$desc = __( 'LLM-friendly index of this website.', 'llm-friendly' );
		}

		$home         = Markdown::url_destination( home_url( '/' ), array( 'http', 'https' ), false );
		$rss          = Markdown::url_destination( get_feed_link(), array( 'http', 'https' ), false );
		$sitemap      = Markdown::url_destination( $this->options->sitemap_absolute_url(), array( 'http', 'https' ), false );
		$show_excerpt = ! empty( $opt['llms_show_excerpt'] );

		$limit = isset( $opt['llms_recent_limit'] ) ? (int) $opt['llms_recent_limit'] : 30;
		if ( $limit < 1 ) {
			$limit = 1;
		}

		$post_types = $this->options->selected_post_types( $opt );

		$blocks = array();

		$blocks[] = '# ' . ( $title !== '' ? $title : Markdown::plain_text_line( home_url() ) );
		$blocks[] = '> ' . $desc;

		// Optional custom markdown block (inserted between site meta and the content sections).
		$custom = isset( $opt['llms_custom_markdown'] ) ? (string) $opt['llms_custom_markdown'] : '';
		$custom = trim( $custom );
		if ( $custom !== '' ) {
			$blocks[] = $custom;
		}

		$blocks[] = '## ' . __( 'Main links', 'llm-friendly' );
		$blocks[] = implode(
			"\n",
			array(
				'- [' . $this->md_link_text( __( 'Home', 'llm-friendly' ) ) . '](' . $home . '): ' . Markdown::plain_text_line( __( 'Website home page', 'llm-friendly' ) ),
				'- [' . $this->md_link_text( __( 'Sitemap', 'llm-friendly' ) ) . '](' . $sitemap . '): ' . Markdown::plain_text_line( __( 'XML sitemap', 'llm-friendly' ) ),
				'- [' . $this->md_link_text( __( 'RSS', 'llm-friendly' ) ) . '](' . $rss . '): ' . Markdown::plain_text_line( __( 'Latest updates feed', 'llm-friendly' ) ),
			)
		);

		$essential_links = $this->get_essential_links();
		if ( ! empty( $essential_links ) ) {
			$blocks[] = '## ' . __( 'Essential', 'llm-friendly' );
			$blocks[] = implode( "\n", $essential_links );
		}

		foreach ( $post_types as $pt ) {
			$pt = sanitize_key( (string) $pt );
			if ( $pt === '' ) {
				continue;
			}

			if ( ! $this->options->is_exportable_post_type( $pt ) ) {
				continue;
			}

			$items = $this->get_recent_posts_by_type( $pt, $limit );
			if ( empty( $items ) ) {
				continue;
			}

			$item_blocks = array();
			foreach ( $items as $item ) {
				$title_txt  = isset( $item['title'] ) ? (string) $item['title'] : '';
				$md_url     = isset( $item['md_url'] ) ? (string) $item['md_url'] : '';
				$canonical  = isset( $item['canonical'] ) ? (string) $item['canonical'] : '';
				$modified   = isset( $item['modified'] ) ? (string) $item['modified'] : '';
				$excerpt    = isset( $item['excerpt'] ) ? (string) $item['excerpt'] : '';
				$item_url   = '';

				if ( $md_url !== '' ) {
					$notes        = sprintf(
					/* translators: 1: modified date, 2: canonical url */
						__( 'Updated %1$s. Canonical URL: %2$s', 'llm-friendly' ),
						$modified,
						$canonical
					);
					$item_url = $md_url;
				} else {
					$notes        = sprintf(
					/* translators: 1: modified date */
						__( 'Updated %1$s.', 'llm-friendly' ),
						$modified
					);
					$item_url = $canonical;
				}

				if ( empty( $item_url ) ) {
					continue;
				}

				$notes = Markdown::plain_text_line( $notes );
				if ( $show_excerpt && $excerpt !== '' ) {
					$summary = Markdown::plain_text_line( $excerpt );
					if ( $summary !== '' ) {
						$separator = preg_match( '/[.!?…]$/u', $summary ) ? ' ' : '; ';
						$notes     = $summary . $separator . $notes;
					}
				}

				$item_blocks[] = '- [' . $this->md_link_text( $title_txt ) . '](' . $item_url . '): ' . trim( $notes );
			}

			if ( empty( $item_blocks ) ) {
				continue;
			}

			$blocks[] = '## ' . $this->post_type_label( $pt );
			$blocks[] = implode( "\n", $item_blocks );
		}

		$blocks  = array_values( array_filter( array_map( 'trim', $blocks ), 'strlen' ) );
		$content = implode( "\n\n", $blocks );

		return rtrim( $content, "\n" ) . "\n";
	}

	/** Short navigation map; user supplied text and links are preserved in full. */
	private function build_structured(): string {
		$opt = $this->options->get();
		$catalog = new Catalog( $this->options, false );
		$blocks = array( '# ' . Markdown::plain_text_line( $this->options->site_title() ), '> ' . Markdown::plain_text_line( $this->options->site_description() ?: __( 'LLM-friendly index of this website.', 'llm-friendly' ) ) );
		if ( trim( $opt['llms_custom_markdown'] ) !== '' ) {
			$blocks[] = $opt['llms_custom_markdown'];
		}
		$main = array(
			Catalog::link( __( 'Home', 'llm-friendly' ), home_url( '/' ), __( 'Website home page', 'llm-friendly' ) ),
			Catalog::link( __( 'Sitemap', 'llm-friendly' ), $this->options->sitemap_absolute_url(), __( 'XML sitemap', 'llm-friendly' ) ),
			Catalog::link( __( 'RSS', 'llm-friendly' ), get_feed_link(), __( 'Latest updates feed', 'llm-friendly' ) ),
			Catalog::link( __( 'Content catalog', 'llm-friendly' ), $catalog->url(), __( 'All selected public content, with topic indexes and pagination.', 'llm-friendly' ) ),
		);
		$seen = array();
		$dedup = function ( array $lines ) use ( &$seen ): array {
			return array_values( array_filter( $lines, function ( $line ) use ( &$seen ) {
				if ( $line === '' || ! preg_match( '/\]\(([^)]+)\)/', $line, $match ) || isset( $seen[ $match[1] ] ) ) {
					return false;
				}
				$seen[ $match[1] ] = true;
				return true;
			} ) );
		};
		$blocks[] = '## ' . __( 'Main links', 'llm-friendly' );
		$blocks[] = implode( "\n", $dedup( $main ) );
		// Reserve the three automatically generated site pages in legacy Essential.
		$budget = 50 - count( $main ) - 3;
		$essential = $this->get_essential_links();
		foreach ( $essential as $line ) {
			if ( preg_match( '/\]\(([^)]+)\)/', $line, $match ) ) {
				$seen[ $match[1] ] = true;
			}
		}
		$essential = array_merge( $essential, $dedup( array( Catalog::link( __( 'Pinned content', 'llm-friendly' ), $catalog->url( 'essential' ) ) ) ) );
		$budget --;
		$pins = array_slice( $catalog->pinned(), 0, 10 );
		foreach ( $pins as $post ) {
			$url = $this->options->index_url( $post, $markdown );
			$line = $catalog->line( $post, $url, $this->root_description( $post ) );
			$new = $dedup( array( $line ) );
			if ( ! empty( $new ) ) {
				$essential = array_merge( $essential, $new );
				$this->track_root_post( $post, 'selected', $markdown );
				$budget --;
			}
		}
		$blocks[] = '## ' . __( 'Essential', 'llm-friendly' );
		// Keep legacy/manual Essential text. Deduplicate only newly generated entries.
		$blocks[] = implode( "\n", array_filter( $essential ) );
		foreach ( $essential as $line ) {
			if ( preg_match( '/\]\(([^)]+)\)/', $line, $match ) ) {
				$seen[ $match[1] ] = true;
			}
		}
		foreach ( $this->options->selected_post_types( $opt ) as $type ) {
			if ( $budget <= 0 ) {
				break;
			}
			$lines = array( Catalog::link( __( 'All content in this type', 'llm-friendly' ), $catalog->url( $type ) ) );
			$budget --;
			foreach ( $catalog->recent( $type ) as $post ) {
				if ( $budget <= 0 ) {
					break;
				}
				$url = $this->options->index_url( $post, $markdown );
				$line = $catalog->line( $post, $url, $this->root_description( $post ) );
				$new = $dedup( array( $line ) );
				if ( ! empty( $new ) ) {
					$lines[] = $line;
					$this->track_root_post( $post, 'selected', $markdown );
					$budget --;
				}
			}
			$blocks[] = '## ' . $this->post_type_label( $type );
			$blocks[] = implode( "\n", array_filter( $lines ) );
		}
		return rtrim( implode( "\n\n", array_filter( $blocks ) ) ) . "\n";
	}

	/**
	 * Get recent posts for a given post type.
	 *
	 * @param string $post_type
	 * @param int $limit
	 *
	 * @return array<int,array<string,string>>
	 */
	private function get_recent_posts_by_type( $post_type, $limit ): array {
		$post_type = sanitize_key( (string) $post_type );
		if ( ! $this->options->is_exportable_post_type( $post_type ) ) {
			return array();
		}

		$limit = min( 200, max( 0, (int) $limit ) );
		$items = array();
		$opt = $this->options->get();
		$show_excerpt = ! empty( $opt['llms_show_excerpt'] );
		// Keep the legacy candidate window, but never load thousands of posts at once.
		$window = $limit + count( $this->options->excluded_post_ids( $post_type ) );
		for ( $offset = 0; $offset < $window && count( $items ) < $limit; $offset += $size ) {
			$size = min( Catalog::BATCH_SIZE, $window - $offset );
			$query = new WP_Query( array(
				'post_type'              => $post_type,
				'post_status'            => 'publish',
				'posts_per_page'         => $size,
				'offset'                 => $offset,
				'orderby'                => array( 'date' => 'DESC', 'ID' => 'DESC' ),
				'no_found_rows'          => true,
				'ignore_sticky_posts'    => true,
				'update_post_meta_cache' => $show_excerpt,
				'update_post_term_cache' => false,
			) );
			foreach ( $query->posts as $post ) {
				if ( ! ( $post instanceof WP_Post ) || ! $this->options->can_export_post( $post, 'llms' ) ) {
					continue;
				}
				$url = $this->options->index_url( $post, $markdown );
				if ( $url === '' ) {
					continue;
				}
				$items[] = array(
					'title'     => $this->options->index_title( $post, Markdown::plain_text_line( get_the_title( $post ) ), $opt ),
					'md_url'    => $markdown ? $url : '',
					'canonical' => $markdown ? $this->options->canonical_url( $post, $opt ) : $url,
					'modified'  => Markdown::plain_text_line( get_the_modified_date( 'Y-m-d', $post ) ),
					'excerpt'   => $show_excerpt ? Markdown::plain_text_line( $this->root_description( $post ) ) : '',
				);
				$this->track_root_post( $post, 'selected', $markdown );
				if ( count( $items ) >= $limit ) {
					break;
				}
			}
			if ( count( $query->posts ) < $size ) {
				break;
			}
		}
		return $items;
	}

	/**
	 * Get post type plural label.
	 *
	 * @param string $post_type
	 *
	 * @return string
	 */
	private function post_type_label( $post_type ) {
		$obj = get_post_type_object( $post_type );
		if ( $obj && isset( $obj->labels ) && isset( $obj->labels->name ) && is_string( $obj->labels->name ) && $obj->labels->name !== '' ) {
			return Markdown::plain_text_line( $obj->labels->name );
		}

		return Markdown::plain_text_line( $post_type );
	}

	/**
	 * Build a curated list of important site resources for llms.txt.
	 *
	 * @return array<int,string> Markdown list items.
	 */
	private function get_essential_links(): array {
		$items = array();
		$seen  = array();
		$opt   = $this->options->get();

		$special_pages = array(
			__( 'Front page content', 'llm-friendly' ) => (int) get_option( 'page_on_front', 0 ),
			__( 'Posts page', 'llm-friendly' )         => (int) get_option( 'page_for_posts', 0 ),
			__( 'Privacy policy', 'llm-friendly' )     => (int) get_option( 'wp_page_for_privacy_policy', 0 ),
		);

		foreach ( $special_pages as $label => $post_id ) {
			if ( $post_id <= 0 || isset( $seen[ $post_id ] ) ) {
				continue;
			}

			$post = get_post( $post_id );
			if ( ! ( $post instanceof WP_Post ) || ! $this->options->can_export_post( $post, 'llms' ) ) {
				continue;
			}

			$seen[ $post_id ] = true;
			$title            = Markdown::plain_text_line( get_the_title( $post ) );
			if ( $title === '' ) {
				$title = Markdown::plain_text_line( $label );
			}

			$title = $this->options->index_title( $post, $title, $opt );
			$canonical = $this->options->canonical_url( $post, $opt );
			$url = $this->options->index_url( $post, $markdown );
			$notes = Markdown::plain_text_line( $label );
			if ( $markdown ) {
				$notes = sprintf(
					/* translators: 1: label for the special page, 2: canonical URL */
					__( '%1$s. Canonical URL: %2$s', 'llm-friendly' ),
					$label,
					$canonical
				);
			}

			if ( $url !== '' ) {
				$this->track_root_post( $post, 'site_page', $markdown );
				$items[] = array(
					'title' => $title,
					'url'   => $url,
					'notes' => Markdown::plain_text_line( $notes ),
				);
			}
		}

		$custom = isset( $opt['llms_essential_links'] ) ? (string) $opt['llms_essential_links'] : '';
		foreach ( explode( "\n", Markdown::normalize_newlines( $custom ) ) as $line ) {
			$parts = array_map( 'trim', explode( '|', (string) $line, 3 ) );
			if ( count( $parts ) < 2 ) {
				continue;
			}

			$title = Markdown::plain_text_line( $parts[0] );
			$url   = $this->options->absolute_http_url( $parts[1] );
			$notes = isset( $parts[2] ) ? Markdown::plain_text_line( $parts[2] ) : '';

			if ( $title !== '' && $url !== '' ) {
				$items[] = array(
					'title' => $title,
					'url'   => $url,
					'notes' => $notes,
				);
			}
		}

		/**
		 * Filter the curated links emitted in the llms.txt Essential section.
		 *
		 * Each item is an array with title, url, and notes keys.
		 *
		 * @param array<int,array{title:string,url:string,notes:string}> $items Essential link items.
		 * @param array<string,mixed>                                    $opt   Plugin options.
		 */
		$filtered = apply_filters( 'llmf_llms_essential_links', $items, $opt );
		$items    = is_array( $filtered ) ? $filtered : $items;

		$out = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$title = isset( $item['title'] ) ? Markdown::link_text( $item['title'] ) : '';
			$url   = isset( $item['url'] ) ? Markdown::url_destination( $item['url'], array( 'http', 'https' ), false ) : '';
			$notes = isset( $item['notes'] ) ? Markdown::plain_text_line( $item['notes'] ) : '';

			if ( $title === '' || $url === '' ) {
				continue;
			}

			$out[] = '- [' . $title . '](' . $url . ')' . ( $notes !== '' ? ': ' . $notes : '' );
		}

		return $out;
	}

	/**
	 * Build a stable hash for settings that affect cached llms.txt output.
	 *
	 * @param array<string,mixed> $settings Plugin options.
	 * @return string Settings hash.
	 */
	private function settings_hash_from_options( array $settings ): string {
		$subset = array(
			'root_visibility_format'     => '2',
			'index_format'               => Catalog::FORMAT,
			'content_format'             => Content::FORMAT,
			'llms_index_mode'            => $settings['llms_index_mode'] ?? 'legacy',
			'content_profile'            => $settings['content_profile'] ?? 'legacy',
			'llms_pinned_ids'            => $settings['llms_pinned_ids'] ?? array(),
			'catalog_taxonomies'         => $settings['catalog_taxonomies'] ?? array(),
			'enabled_markdown'          => ! empty( $settings['enabled_markdown'] ) ? 1 : 0,
			'enabled_llms_txt'          => ! empty( $settings['enabled_llms_txt'] ) ? 1 : 0,
			'base_path'                 => isset( $settings['base_path'] ) ? (string) $settings['base_path'] : '',
			'post_types'                => $this->options->selected_post_types( $settings ),
			'llms_recent_limit'         => isset( $settings['llms_recent_limit'] ) ? (int) $settings['llms_recent_limit'] : 0,
			'site_title_override'       => isset( $settings['site_title_override'] ) ? (string) $settings['site_title_override'] : '',
			'site_description_override' => isset( $settings['site_description_override'] ) ? (string) $settings['site_description_override'] : '',
			'sitemap_url'               => isset( $settings['sitemap_url'] ) ? (string) $settings['sitemap_url'] : '',
			'llms_custom_markdown'      => isset( $settings['llms_custom_markdown'] ) ? (string) $settings['llms_custom_markdown'] : '',
			'llms_essential_links'      => isset( $settings['llms_essential_links'] ) ? (string) $settings['llms_essential_links'] : '',
			'llms_show_excerpt'         => ! empty( $settings['llms_show_excerpt'] ) ? 1 : 0,
			'excluded_posts'            => isset( $settings['excluded_posts'] ) && is_array( $settings['excluded_posts'] ) ? $settings['excluded_posts'] : array(),
		);

		$context = $this->options->cache_context( 'llms', $settings );
		if ( $context !== '' ) {
			$subset['context'] = $context;
		}

		$encoded = wp_json_encode( $subset );
		if ( is_string( $encoded ) && $encoded !== '' ) {
			return sha1( $encoded );
		}

		return sha1( serialize( $subset ) );
	}

	/**
	 * Escape minimal Markdown for link text.
	 *
	 * @param string $s
	 *
	 * @return string
	 */
	private function md_link_text( $s ): string {
		return Markdown::link_text( $s );
	}
}
