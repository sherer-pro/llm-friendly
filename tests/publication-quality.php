<?php
/** Publication, retry and bounded legacy query regressions. */
use LLMFriendly\Catalog;
use LLMFriendly\Diagnostics;
use LLMFriendly\Exporter;
use LLMFriendly\Lease;
use LLMFriendly\Llms;
use LLMFriendly\Options;
use LLMFriendly\Plugin;

( static function (): void {
	$keys = array(
		'llmf_test_options', 'llmf_test_posts', 'llmf_test_filters', 'llmf_test_meta', 'llmf_test_queries',
		'llmf_test_scheduled_events', 'llmf_test_failed_options', 'llmf_test_before_publish',
		'llmf_test_option_reads', 'llmf_test_meta_reads', 'llmf_test_registered_meta',
		'llmf_test_parse_blocks_callback', 'llmf_test_post_terms',
	);
	$saved = array_intersect_key( $GLOBALS, array_flip( $keys ) );
	try {
		foreach ( $keys as $key ) {
			unset( $GLOBALS[ $key ] );
		}
		$options = new Options();
		$llms = new Llms( $options, false );
		$post = new WP_Post( array( 'ID' => 42, 'post_name' => 'featured', 'post_title' => 'Featured post' ) );
		$GLOBALS['llmf_test_posts'] = array( 42 => $post );
		$deny = static function ( $allowed, $item, $context ) {
			return $allowed && $context !== 'markdown';
		};

		foreach ( array( 'legacy', 'structured' ) as $mode ) {
			$settings = array_merge( $options->defaults(), array( 'llms_index_mode' => $mode, 'llms_regen_mode' => 'manual' ) );
			update_option( Options::OPTION_KEY, $settings );
			$post->post_title = ' <i></i> ';
			assert_contains_text( '[Item #42](', $llms->generated_content(), $mode . ' links use a nonempty label even for markup-only titles.' );
			$post->post_title = 'Featured post';
			assert_true( $llms->regenerate( true ), 'Publish a fresh ' . $mode . ' root.' );
			assert_contains_text( '/featured.md', $llms->published_content(), 'The post initially links to Markdown.' );
			add_filter( 'llmf_can_export_post', $deny, 10, 3 );
			assert_true( $llms->published_content() === '', 'A Markdown denial invalidates even a manual root.' );
			$root = call_private( $llms, 'publication_for_output' );
			assert_contains_text( '/post/featured/', $root['content'], 'A public HTML destination remains usable.' );
			assert_not_contains_text( '/featured.md', $root['content'], 'Do not publish a denied Markdown link.' );
			remove_filter( 'llmf_can_export_post', $deny );
			$post->post_name = '';
			assert_true( $llms->regenerate() && $llms->published_content() !== '', 'An empty Markdown path can use a canonical fallback.' );
			$post->post_name = 'featured';
			assert_true( $llms->regenerate(), 'Rebuild with the restored path.' );
			$previous = get_option( Llms::PUBLICATION_KEY );
			$post->post_status = 'private';
			$GLOBALS['llmf_test_failed_options'][ Llms::PUBLICATION_KEY ] = true;
			$llms->maybe_regenerate_on_status_change( 'private', 'publish', $post );
			assert_true( get_option( Llms::PUBLICATION_KEY ) === $previous, 'The fixture simulates a failed purge.' );
			assert_true( call_private( $llms, 'publication_for_output' ) === null, 'A failed replacement never serves the withdrawn post.' );
			unset( $GLOBALS['llmf_test_failed_options'][ Llms::PUBLICATION_KEY ] );
			$safe = call_private( $llms, 'publication_for_output' );
			assert_not_contains_text( '/featured.md', $safe['content'], 'Publication resumes without the private post.' );
			$post->post_status = 'publish';
			$previous['ids'] = array();
			update_option( Llms::PUBLICATION_KEY, $previous );
			assert_true( $llms->published_content() === '', 'A detached manifest fails the integrity check.' );
		}
		$diagnostics = new Diagnostics( $options, new Catalog( $options, false ), new Exporter( $options ), false );
		$diagnostics->start();
		assert_true( $diagnostics->batch()['inShortMap'] === 0, 'No published map means no coverage.' );
		unset( $GLOBALS['llmf_test_scheduled_events']['llmf_catalog_scan'] );
		assert_true( $llms->regenerate() && wp_next_scheduled( 'llmf_catalog_scan' ) !== false, 'Publication requests a coverage refresh.' );
		assert_true( $diagnostics->progress()['status'] === 'stale' && $diagnostics->batch()['inShortMap'] === 1, 'Publishing a manual map invalidates previous coverage.' );

		$previous = get_option( Llms::PUBLICATION_KEY );
		$GLOBALS['llmf_test_before_publish'] = static function () {
			update_option( 'llmf_catalog_generation', 'changed-before-write' );
		};
		assert_true( ! $llms->regenerate() && $previous === get_option( Llms::PUBLICATION_KEY ), 'The publication write itself checks the generation.' );
		$successor = ( time() + 120 ) . ':successor';
		$GLOBALS['llmf_test_before_publish'] = static function () use ( $successor ) {
			update_option( Llms::LEASE_KEY, $successor );
		};
		assert_true( ! $llms->regenerate() && $previous === get_option( Llms::PUBLICATION_KEY ), 'An expired worker cannot publish after a takeover.' );
		assert_true( $successor === get_option( Llms::LEASE_KEY ), 'Release cannot remove the successor lock.' );
		unset( $GLOBALS['llmf_test_before_publish'] );
		update_option( Llms::LEASE_KEY, '1:expired' );
		$lease = Lease::acquire( Llms::LEASE_KEY, 120 );
		assert_true( $lease && $lease->owned(), 'A worker can replace an expired owner.' );
		$hook = 'llmf_regenerate_llms_cache';
		$settings['llms_regen_mode'] = 'auto';
		update_option( Options::OPTION_KEY, $settings );
		foreach ( array( 30, 60, 120, 0 ) as $delay ) {
			unset( $GLOBALS['llmf_test_scheduled_events'][ $hook ] );
			$before = time();
			$llms->regenerate_from_schedule();
			$due = wp_next_scheduled( $hook );
			assert_true( $delay ? $due >= $before + $delay && $due <= time() + $delay : $due === false, 'Bounded retry after contention, delay ' . $delay );
		}
		$lease->release();
		foreach ( array( array( 'llms_regen_mode' => 'manual' ), array( 'enabled_llms_txt' => 0 ) ) as $changes ) {
			update_option( Options::OPTION_KEY, array_merge( $settings, $changes ) );
			$llms->regenerate_from_schedule();
			assert_true( get_option( Llms::PUBLICATION_KEY ) === $previous, 'An obsolete scheduled event cannot regenerate.' );
		}
		update_option( Options::OPTION_KEY, $settings );
		$llms->regenerate_from_schedule();
		assert_true( get_option( Llms::PUBLICATION_KEY )['revision'] === $previous['revision'] + 1, 'A later automatic regeneration can succeed.' );

		$GLOBALS['llmf_test_posts'] = array();
		for ( $id = 1; $id <= 230; $id ++ ) {
			$GLOBALS['llmf_test_posts'][ $id ] = new WP_Post( array( 'ID' => $id, 'post_name' => 'recent-' . $id, 'post_title' => 'Recent ' . $id ) );
		}
		$settings = $options->defaults();
		$settings['excluded_posts'] = array( 'post' => range( 1, 200 ) );
		update_option( Options::OPTION_KEY, $settings );
		$GLOBALS['llmf_test_queries'] = array();
		$GLOBALS['llmf_test_meta_reads'] = 0;
		$body = $llms->generated_content();
		assert_occurrences( '/llm/post/recent-', $body, 30, 'Excluded first pages do not truncate the recent section.' );
		assert_true( array_column( $GLOBALS['llmf_test_queries'], 'posts_per_page' ) === array( 100, 100, 30 ), 'Legacy query sizes respect the candidate window.' );
		assert_true( $GLOBALS['llmf_test_meta_reads'] === 0, 'Hidden legacy descriptions never read editor metadata.' );
		$GLOBALS['llmf_test_option_reads'] = array();
		Plugin::instance()->init();
		assert_true( ! isset( $GLOBALS['llmf_test_option_reads'][ Catalog::JOB_KEY ] ), 'Legacy init skips coverage progress.' );
	} finally {
		foreach ( $keys as $key ) {
			if ( array_key_exists( $key, $saved ) ) {
				$GLOBALS[ $key ] = $saved[ $key ];
			} else {
				unset( $GLOBALS[ $key ] );
			}
		}
	}
} )();
