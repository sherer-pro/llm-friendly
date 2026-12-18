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
		if ( $key !== Exporter::META_MD_OVERRIDE ) {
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

	private function report( WP_Post $post, string $root ): array {
		$eligible = $this->catalog->eligible( $post );
		$analysis = $this->exporter->analyze( $post );
		$description = $analysis['description'];
		$warnings = $eligible ? $analysis['warnings'] : $this->options->denial_warnings( $post, 'llms' );
		return array(
			'id' => $post->ID, 'title' => get_the_title( $post ),
			'eligibility' => $eligible ? 'exportable' : 'not_exportable',
			'inShortMap' => $eligible && isset( $this->destinations( $root )[ $this->options->index_url( $post ) ] ),
			'descriptionSource' => $description['source'], 'description' => $description['text'],
			'warnings' => array_values( array_unique( array_merge( $description['warnings'], $warnings ) ) ),
			'dependencies' => $eligible ? $analysis['dependencies'] : array(), 'overrideState' => $analysis['overrideState'],
		);
	}

	/** Six fixed, plugin-built requests. No supplied URL, credentials, redirects or TLS bypass. */
	public function check( int $id = 0 ): array {
		return Content::anonymous( function () use ( $id ) { return $this->snapshot()->check_anonymous( $id ); } );
	}

	private function check_anonymous( int $id ): array {
		$opt = $this->options->get();
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post ) {
			$posts = $this->catalog->scan()['posts'];
			$post = $posts[0] ?? null;
		}
		$root = ( new Llms( $this->options, false ) )->published_content();
		$result = array(
			'checkedAt' => gmdate( 'c' ), 'endpoints' => array(),
			'post' => $post ? $this->report( $post, $root ) : null,
			'cache' => array(
				'rootCached' => $root !== '', 'rootMode' => $opt['llms_regen_mode'],
				'rootLocked' => Llms::locked(), 'catalogGeneration' => $this->catalog->generation(),
			),
			'coverage' => $this->read_progress( true, $root ),
		);
		$urls = array();
		if ( ! empty( $opt['enabled_llms_txt'] ) ) {
			$urls['root'] = home_url( '/llms.txt' );
		}
		if ( ! empty( $opt['enabled_markdown'] ) && $post && $result['post']['eligibility'] === 'exportable' && $this->options->can_export_post( $post, 'markdown' ) ) {
			$urls['markdown'] = $this->options->markdown_url_for_post( $post );
		}
		if ( ! empty( $opt['enabled_llms_txt'] ) && $opt['llms_index_mode'] === 'structured' ) {
			$urls['catalog'] = $this->catalog->url();
		}
		foreach ( $urls as $kind => $url ) {
			$result['endpoints'][ $kind ] = array();
			foreach ( array( 'GET', 'HEAD' ) as $method ) {
				$result['endpoints'][ $kind ][ $method ] = $this->probe( $url, $method, $kind );
			}
		}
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
		$valid = $code === 200 && stripos( $type, 'text/markdown' ) === 0 && $format;
		return array( 'status' => strlen( $body ) >= 262144 ? 'unable_to_check' : ( $valid ? 'available' : 'failed' ), 'httpStatus' => $code, 'formatValid' => $format, 'contentType' => $type, 'etag' => (string) wp_remote_retrieve_header( $response, 'etag' ), 'bytes' => strlen( $body ), 'limited' => strlen( $body ) >= 262144 );
	}

	public function progress(): array {
		return $this->read_progress( true );
	}

	private function read_progress( bool $check_root, ?string $root = null ): array {
		$job = get_option( Catalog::JOB_KEY, array() );
		if ( ! is_array( $job ) || empty( $job ) ) {
			return array( 'status' => 'not_started', 'scanned' => 0 );
		}
		$current = ! empty( $job['topicsHash'] ) && ( $job['generation'] ?? '' ) === $this->catalog->generation();
		if ( $current && $check_root && isset( $job['rootHash'] ) ) {
			$root = $root ?? ( new Llms( $this->options, false ) )->published_content();
			$current = hash( 'sha256', $root ) === $job['rootHash'];
		}
		unset( $job['topics'], $job['topicsHash'], $job['rootHash'] );
		$job['status'] = ! $current ? 'stale' : ( ! empty( $job['complete'] ) ? 'complete' : 'running' );
		return $job;
	}

	public function start(): array {
		return $this->run( true );
	}

	public function batch(): array {
		return $this->run( false );
	}

	/** Starting and continuing must share a lease so a running worker cannot overwrite a restart. */
	private function run( bool $restart ): array {
		$lease = Lease::acquire( 'llmf_catalog_scan_lock', 120 );
		if ( ! $lease ) {
			return $this->read_progress( false );
		}
		try {
			// Plugin::init() may have read the status before a previous worker released its lease.
			Options::refresh_worker_cache( array( Catalog::JOB_KEY, Catalog::TOPICS_KEY, Options::OPTION_KEY, Llms::PUBLICATION_KEY ) );
			$reader = $this->snapshot();
			$generation = $reader->catalog->generation( true );
			$job = get_option( Catalog::JOB_KEY, array() );
			$topics = ! $restart && is_array( $job ) ? $reader->catalog->topics( $job ) : null;
			$root = $restart ? '' : ( new Llms( $reader->options, false ) )->published_content();
			$root_hash = hash( 'sha256', $root );
			// A batch must never append to a partial write or count links across two different maps.
			if ( $topics === null || ( $job['rootHash'] ?? $root_hash ) !== $root_hash ) {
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
			if ( ! $restart ) {
				$job['rootHash'] = $root_hash;
				Content::anonymous( function () use ( &$job, &$topics, $reader, $root ) {
					$reader->scan_batch( $job, $topics, $reader->destinations( $root ) );
				} );
				$job['updatedAt'] = gmdate( 'c' );
			}
			$reader->save_batch( $job, $topics, $lease );
			return $reader->read_progress( false );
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
	private function save_batch( array $job, array $topics, Lease $lease ): void {
		if ( ! $lease->owned() || $job['generation'] !== $this->catalog->generation( true, $stored_generation ) ) {
			return;
		}
		$hash = hash( 'sha256', serialize( $topics ) );
		if ( ( $job['topicsHash'] ?? null ) !== $hash ) {
			$projection = array( 'generation' => $job['generation'], 'topics' => $topics );
			if ( ! $lease->publish( Catalog::TOPICS_KEY, $projection, $stored_generation ) ) {
				return;
			}
			if ( ! $lease->owned() || $job['generation'] !== $this->catalog->generation( true ) ) {
				return;
			}
			$job['topicsHash'] = $hash;
		}
		$lease->publish( Catalog::JOB_KEY, $job, $stored_generation );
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
