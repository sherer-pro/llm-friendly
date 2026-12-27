<?php
namespace LLMFriendly;

use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Owner initiated checks and resumable coverage/topic projection, never a public site scan. */
final class Diagnostics {
	private Options $options;
	private Catalog $catalog;
	private Exporter $exporter;

	public function __construct( Options $options, Catalog $catalog, Exporter $exporter, bool $hooks = true ) {
		$this->options = $options;
		$this->catalog = $catalog;
		$this->exporter = $exporter;
		if ( $hooks ) {
			add_action( 'llmf_catalog_scan', array( $this, 'run_scheduled_batch' ) );
			add_action( 'updated_post_meta', array( $this, 'record_override_source' ), 40, 4 );
			add_action( 'added_post_meta', array( $this, 'record_override_source' ), 40, 4 );
			add_action( 'deleted_post_meta', array( $this, 'record_override_source' ), 40, 4 );
		}
	}

	public function record_override_source( $meta_id, $id, $key, $value = null ): void {
		// The editor verifies all submitted fields before accepting a source fingerprint.
		if ( $key !== Exporter::META_MD_OVERRIDE || ( class_exists( Admin::class, false ) && Admin::is_saving_override( (int) $id ) ) ) {
			return;
		}
		$post = get_post( $id );
		if ( ! $post instanceof WP_Post ) {
			return;
		}
		$override = get_post_meta( $id, $key, true );
		if ( is_string( $override ) && trim( $override ) !== '' ) {
			update_post_meta( $id, Content::META_SOURCE_HASH, Content::fingerprint( $post ) );
		} else {
			delete_post_meta( $id, Content::META_SOURCE_HASH );
		}
	}

	/** Freeze only settings for one read. Publication, posts and filter decisions remain live. */
	private function snapshot(): self {
		$options = $this->options->snapshot();
		return new self( $options, new Catalog( $options, false ), new Exporter( $options ), false );
	}

	public function post_report( WP_Post $post ): array {
		return Content::anonymous( function () use ( $post ) {
			$reader = $this->snapshot();
			$root = ( new Llms( $reader->options, false ) )->published_content();
			return $reader->report( $post, $root );
		} );
	}

	/** Match actual destinations once per published map, including canonical HTML fallbacks. */
	private function destinations( string $root ): array {
		preg_match_all( '/\]\((https?:\/\/[^)\r\n]+)\)/i', $root, $matches );
		return array_fill_keys( $matches[1], true );
	}

	/** Only public items can be identified. A miss must not silently pick a different example. */
	public static function example( Options $options, int $id, bool $strict ): ?WP_Post {
		return Content::anonymous( static function () use ( $options, $id, $strict ) {
			$post = $id > 0 ? get_post( $id ) : null;
			if ( ! $post && ( ! $id || ! $strict ) ) {
				$post = ( new Catalog( $options, false ) )->scan()['posts'][0] ?? null;
			}
			if ( ! $post instanceof WP_Post || $post->post_status !== 'publish' || $post->post_password !== ''
				|| ! $options->is_exportable_post_type( $post->post_type ) || post_password_required( $post ) ) {
				return null;
			}
			return $post;
		} );
	}

	/** The index and the standalone Markdown URL have independent provider decisions. */
	public static function access( Options $options, WP_Post $post ): array {
		return Content::anonymous( static function () use ( $options, $post ) {
			$opt = $options->get();
			$selected = $options->is_selected_post_type( $post->post_type, $opt );
			$index = $selected && $options->can_export_post( $post, 'llms' );
			$markdown = $selected && $options->can_export_post( $post, 'markdown' );
			$reasons = array();
			foreach ( array( 'llms' => $index, 'markdown' => $markdown ) as $context => $allowed ) {
				if ( ! $allowed ) {
					$reasons[ $context ] = array_slice( $options->denial_warnings( $post, $context ), 1 );
				}
			}
			return array(
				'id' => $post->ID,
				'title' => $index || $markdown ? Markdown::item_title( $post ) : '',
				'eligibility' => $index ? 'exportable' : 'not_exportable',
				'indexAccess' => empty( $opt['enabled_llms_txt'] ) ? 'disabled' : ( $index ? 'exportable' : 'not_exportable' ),
				'markdownAccess' => empty( $opt['enabled_markdown'] ) ? 'disabled' : ( $markdown ? 'exportable' : 'not_exportable' ),
				'denialReasons' => $reasons,
			);
		} );
	}

	private function report( WP_Post $post, string $root ): array {
		$access = self::access( $this->options, $post );
		$eligible = $access['eligibility'] === 'exportable';
		$analysis = $eligible || $access['markdownAccess'] === 'exportable' ? $this->exporter->analyze( $post ) : array();
		$description = $analysis['description'] ?? array( 'source' => 'none', 'text' => '', 'warnings' => array() );
		$warnings = $analysis['warnings'] ?? array();
		if ( $access['denialReasons'] ) {
			$warnings[] = 'not_exportable';
			foreach ( $access['denialReasons'] as $reasons ) {
				$warnings = array_merge( $warnings, $reasons );
			}
		}
		return $access + array(
			'inShortMap' => $eligible && isset( $this->destinations( $root )[ $this->options->index_url( $post ) ] ),
			'descriptionSource' => $description['source'], 'description' => $description['text'],
			'warnings' => array_values( array_unique( array_merge( $description['warnings'], $warnings ) ) ),
			'dependencies' => $analysis['dependencies'] ?? array(), 'overrideState' => $analysis['overrideState'] ?? '',
		);
	}

	public function cache_state( ?string $root = null ): array {
		$opt = $this->options->get();
		$root = $root ?? ( new Llms( $this->options, false ) )->published_content();
		return array(
			'rootCached' => $root !== '', 'rootMode' => $opt['llms_regen_mode'],
			'rootLocked' => Llms::locked(), 'catalogGeneration' => $this->catalog->generation(),
			'rootEnabled' => ! empty( $opt['enabled_llms_txt'] ),
		);
	}

	/** Six fixed, plugin-built requests. No supplied URL, credentials, redirects or TLS bypass. */
	public function check( int $id = 0, bool $strict = false ): array {
		return Content::anonymous( function () use ( $id, $strict ) { return $this->snapshot()->check_anonymous( $id, $strict ); } );
	}

	private function check_anonymous( int $id, bool $strict ): array {
		$opt = $this->options->get();
		$post = self::example( $this->options, $id, $strict );
		if ( $strict && $id && ! $post ) {
			return array( 'post' => null, 'endpoints' => array() );
		}
		$llms = new Llms( $this->options, false );
		$result = array(
			'endpoints' => array(), 'skipped' => array(), 'urls' => array(),
			'cacheBefore' => $this->cache_state( $llms->published_content() ),
		);
		$urls = array();
		if ( ! empty( $opt['enabled_llms_txt'] ) ) {
			$urls['root'] = home_url( '/llms.txt' );
		} else {
			$result['skipped']['root'] = 'disabled';
		}
		if ( empty( $opt['enabled_markdown'] ) ) {
			$result['skipped']['markdown'] = 'disabled';
		} elseif ( ! $post ) {
			$result['skipped']['markdown'] = 'no_item';
		} elseif ( $this->options->index_markdown_url( $post ) !== '' ) {
			$urls['markdown'] = $this->options->markdown_url_for_post( $post );
		} else {
			$result['skipped']['markdown'] = 'not_exportable';
		}
		if ( ! empty( $opt['enabled_llms_txt'] ) && $opt['llms_index_mode'] === 'structured' ) {
			$urls['catalog'] = $this->catalog->url();
		} else {
			$result['skipped']['catalog'] = empty( $opt['enabled_llms_txt'] ) ? 'disabled' : 'legacy';
		}
		foreach ( $urls as $kind => $url ) {
			$result['urls'][ $kind ] = Markdown::url_destination( $url, array( 'http', 'https' ), false );
			$result['endpoints'][ $kind ] = array();
			foreach ( array( 'GET', 'HEAD' ) as $method ) {
				$result['endpoints'][ $kind ][ $method ] = $this->probe( $url, $method, $kind );
			}
		}
		// A GET or HEAD can publish a missing or invalid root, even in manual mode.
		Options::refresh_worker_cache( array( Llms::PUBLICATION_KEY, Catalog::JOB_KEY, 'llmf_catalog_generation' ) );
		$root = $llms->published_content();
		$result['cache'] = $this->cache_state( $root );
		$result['coverage'] = $this->read_progress( true, $root );
		$result['post'] = $post ? $this->report( $post, $root ) : null;
		$result['checkedAt'] = gmdate( 'c' );
		return $result;
	}

	private function probe( string $url, string $method, string $kind ): array {
		$home = wp_parse_url( home_url( '/' ) );
		$target = wp_parse_url( $url );
		if ( ! is_array( $home ) || ! is_array( $target ) || isset( $target['user'] ) || isset( $target['pass'] ) || ( $target['scheme'] ?? '' ) !== ( $home['scheme'] ?? '' ) || ( $target['host'] ?? '' ) !== ( $home['host'] ?? '' ) || ( $target['port'] ?? null ) !== ( $home['port'] ?? null ) || strpos( $target['path'] ?? '/', trailingslashit( $home['path'] ?? '/' ) ) !== 0 ) {
			return array( 'status' => 'unable_to_check', 'reason' => __( 'The generated URL is outside this site.', 'llm-friendly' ) );
		}
		$response = wp_safe_remote_get( $url, array( 'method' => $method, 'timeout' => 5, 'redirection' => 0, 'limit_response_size' => 262144, 'sslverify' => true, 'cookies' => array(), 'headers' => array( 'Accept' => 'text/markdown' ) ) );
		if ( is_wp_error( $response ) ) {
			return array( 'status' => 'unable_to_check', 'reason' => __( 'The site could not complete the HTTP check.', 'llm-friendly' ) );
		}
		$code = wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );
		$type = (string) wp_remote_retrieve_header( $response, 'content-type' );
		$format = $method === 'HEAD' || ( $kind === 'markdown' ? (bool) preg_match( '/\A(`{3,})json\n.*?\n\1\n\n# /s', $body ) : strpos( $body, '# ' ) === 0 );
		$valid = $code === 200 && strtolower( trim( explode( ';', $type, 2 )[0] ) ) === 'text/markdown' && $format;
		return array( 'status' => strlen( $body ) >= 262144 ? 'unable_to_check' : ( $valid ? 'available' : 'failed' ), 'httpStatus' => $code, 'formatValid' => $format, 'contentType' => $type, 'etag' => (string) wp_remote_retrieve_header( $response, 'etag' ), 'bytes' => strlen( $body ), 'limited' => strlen( $body ) >= 262144 );
	}

	public function progress(): array {
		return $this->read_progress( true );
	}

	private function read_progress( bool $check_root, ?string $root = null ): array {
		$job = get_option( Catalog::JOB_KEY, array() );
		if ( ! is_array( $job ) || empty( $job ) ) {
			return array( 'status' => 'not_started', 'scanned' => 0, 'scanToken' => 'new' );
		}
		$current = ! empty( $job['topicsHash'] ) && ( $job['generation'] ?? '' ) === $this->catalog->generation();
		if ( $current && $check_root && isset( $job['rootHash'] ) ) {
			$root = $root ?? ( new Llms( $this->options, false ) )->published_content();
			$current = hash( 'sha256', $root ) === $job['rootHash'];
		}
		$job['scanToken'] = hash( 'sha256', serialize( $job ) );
		$job['hasMap'] = isset( $job['rootHash'] ) && $job['rootHash'] !== hash( 'sha256', '' );
		unset( $job['topics'], $job['topicsHash'], $job['retainedHash'], $job['rootHash'] );
		$job['status'] = ! $current ? 'stale' : ( ! empty( $job['complete'] ) ? 'complete' : 'running' );
		return $job;
	}

	public function start(): array {
		return $this->run( true, false );
	}

	public function batch(): array {
		return $this->run( false );
	}

	/** Do not reset work completed in another tab or by WP-Cron since the last status. */
	public function advance( string $operation, string $token ): array {
		return $this->run( $operation === 'restart', true, $operation, $token );
	}

	/** Starting and continuing must share a lease so a running worker cannot overwrite a restart. */
	private function run( bool $restart, bool $advance = true, string $operation = '', string $token = '' ): array {
		$lease = Lease::acquire( 'llmf_catalog_scan_lock', 120 );
		if ( ! $lease ) {
			return $this->progress() + array( 'outcome' => 'busy' );
		}
		try {
			// Plugin::init() may have read the status before a previous worker released its lease.
			Options::refresh_worker_cache( array( Catalog::JOB_KEY, Catalog::TOPICS_KEY, Options::OPTION_KEY, Llms::PUBLICATION_KEY ) );
			$reader = $this->snapshot();
			$generation = $reader->catalog->generation( true );
			$job = get_option( Catalog::JOB_KEY, array() );
			$job = is_array( $job ) ? $job : array();
			$topics = $reader->catalog->topics( $job );
			$root = $advance ? ( new Llms( $reader->options, false ) )->published_content() : '';
			$root_hash = hash( 'sha256', $root );
			if ( $operation !== '' ) {
				$progress = $reader->read_progress( true, $root );
				if ( $topics === null && $progress['status'] !== 'not_started' ) {
					// A partial publication cannot be resumed as if its previous batches were still available.
					$progress['status'] = 'stale';
				}
				$action = array( 'not_started' => 'start', 'running' => 'continue' )[ $progress['status'] ] ?? 'restart';
				if ( $progress['scanToken'] !== $token || ( $operation !== $action && $operation !== 'restart' ) ) {
					return $progress + array( 'outcome' => 'changed' );
				}
			}
			// Keep only verified full topic IDs for this exact generation and publication.
			$retained = null;
			if ( $topics !== null && $advance && ( $job['rootHash'] ?? null ) === $root_hash ) {
				if ( $restart && ! empty( $job['complete'] ) ) {
					$retained = $topics;
				} elseif ( ! empty( $job['retainedHash'] ) ) {
					$retained = $reader->catalog->topics( $job, true );
				}
			}
			// A batch must never append to a partial write or count links across two different maps.
			if ( $restart || $topics === null || ( $job['rootHash'] ?? $root_hash ) !== $root_hash ) {
				$topics = array();
				$job = array(
					'generation' => $generation, 'complete' => false, 'after' => 0, 'startedAt' => gmdate( 'c' ),
					'scanned' => 0, 'exportable' => 0, 'notExportable' => 0, 'inShortMap' => 0,
					'descriptionSources' => array(), 'warnings' => array(), 'overrides' => array(),
				);
			}
			if ( ! empty( $job['complete'] ) ) {
				return $reader->read_progress( false );
			}
			if ( $advance ) {
				$job['rootHash'] = $root_hash;
				Content::anonymous( function () use ( &$job, &$topics, $reader, $root ) {
					$reader->scan_batch( $job, $topics, $reader->destinations( $root ) );
				} );
				$job['updatedAt'] = gmdate( 'c' );
			}
			$saved = $reader->save_batch( $job, $topics, $lease, $retained );
			$progress = $reader->read_progress( false );
			$progress['outcome'] = $saved ? 'advanced' : 'failed';
			return $progress;
		} finally {
			$lease->release();
		}
	}

	private function scan_batch( array &$job, array &$topics, array $destinations ): void {
		$page = $this->catalog->scan( '', (int) $job['after'] );
		$job['scanned'] += $page['scanned'];
		$job['exportable'] += count( $page['posts'] );
		$job['notExportable'] += $page['scanned'] - count( $page['posts'] );
		$taxonomies = array();
		foreach ( $page['posts'] as $post ) {
			$analysis = $this->exporter->analyze( $post );
			$this->count( $job['descriptionSources'], $analysis['description']['source'] );
			$this->count( $job['overrides'], $analysis['overrideState'] );
			foreach ( array_unique( array_merge( $analysis['warnings'], $analysis['description']['warnings'] ) ) as $warning ) {
				$this->count( $job['warnings'], $warning );
			}
			if ( $destinations && isset( $destinations[ $this->options->index_url( $post ) ] ) ) {
				$job['inShortMap'] ++;
			}
			$type = $post->post_type;
			$taxonomies[ $type ] = $taxonomies[ $type ] ?? $this->catalog->taxonomies( $type );
			foreach ( $taxonomies[ $type ] as $taxonomy ) {
				$terms = get_the_terms( $post, $taxonomy );
				foreach ( is_array( $terms ) ? $terms : array() as $term ) {
					$topics[ $type ][ $taxonomy ][ $term->term_id ] = true;
				}
			}
		}
		$job['after'] = $page['next'];
		$job['complete'] = $page['next'] === 0;
	}

	/** Publish progress last. Readers reject a partial write even within the same generation. */
	private function save_batch( array $job, array $topics, Lease $lease, ?array $retained ): bool {
		if ( ! $lease->owned() || $job['generation'] !== $this->catalog->generation( true, $stored_generation ) ) {
			return false;
		}
		$hash = hash( 'sha256', serialize( $topics ) );
		$previous = empty( $job['complete'] ) && $retained !== null ? hash( 'sha256', serialize( $retained ) ) : null;
		if ( ( $job['topicsHash'] ?? null ) !== $hash || ( $job['retainedHash'] ?? null ) !== $previous ) {
			$projection = array( 'generation' => $job['generation'], 'topics' => $topics );
			unset( $job['retainedHash'] );
			if ( $previous !== null ) {
				$job['retainedHash'] = $previous;
				$projection['retainedTopics'] = $retained;
			}
			if ( ! $lease->publish( Catalog::TOPICS_KEY, $projection, $stored_generation ) ) {
				return false;
			}
			if ( ! $lease->owned() || $job['generation'] !== $this->catalog->generation( true ) ) {
				return false;
			}
			$job['topicsHash'] = $hash;
		}
		return $lease->publish( Catalog::JOB_KEY, $job, $stored_generation );
	}

	private function count( array &$counts, string $key ): void {
		$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + 1;
	}

	public function run_scheduled_batch(): void {
		$opt = $this->options->get();
		if ( empty( $opt['enabled_llms_txt'] ) || $opt['llms_index_mode'] !== 'structured' ) {
			return;
		}
		$progress = $this->batch();
		if ( $progress['status'] !== 'complete' && ! wp_next_scheduled( 'llmf_catalog_scan' ) ) {
			wp_schedule_single_event( time() + 10, 'llmf_catalog_scan' );
		}
	}
}
