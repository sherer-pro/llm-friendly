<?php
/** Isolated query, publication and resumable coverage regressions. */
use LLMFriendly\Catalog;
use LLMFriendly\Diagnostics;
use LLMFriendly\Exporter;
use LLMFriendly\Lease;
use LLMFriendly\Llms;
use LLMFriendly\Options;

( static function (): void {
	$keys = array(
		'llmf_test_options', 'llmf_test_posts', 'llmf_test_filters', 'llmf_test_meta', 'llmf_test_queries',
		'llmf_test_user_id', 'llmf_test_terms', 'llmf_test_post_terms', 'llmf_test_scheduled_events',
		'llmf_test_parse_blocks_callback', 'llmf_test_render_block', 'llmf_test_failed_options',
		'llmf_test_option_reads', 'llmf_test_http', 'llmf_test_http_callback', 'wpdb',
	);
	$saved = array_intersect_key( $GLOBALS, array_flip( $keys ) );
	try {
		foreach ( $keys as $key ) {
			$GLOBALS[ $key ] = array();
		}
		unset( $GLOBALS['llmf_test_http_callback'], $GLOBALS['llmf_test_parse_blocks_callback'] );
		$GLOBALS['wpdb'] = new LLMF_Test_Wpdb();
		$GLOBALS['llmf_test_user_id'] = 7;
		$options = new Options();
		update_option( Options::OPTION_KEY, array_merge( $options->defaults(), array(
			'llms_index_mode' => 'structured', 'content_profile' => 'enhanced', 'llms_regen_mode' => 'manual',
		) ) );
		$catalog = new Catalog( $options, false );
		$root = $catalog->document( $catalog->request( array() ), false );
		assert_not_contains_text( '](' . $catalog->url() . ')', $root, 'The catalog does not link to itself.' );
		$pins = $catalog->document( $catalog->request( array( 'type' => 'essential' ) ), false );
		assert_contains_text( 'No public items are pinned.', $pins, 'An empty pinned list has an explanation.' );
		assert_contains_text( '](' . $catalog->url() . ')', $pins, 'A public subpage links to the catalog root.' );
		$empty = $catalog->document( $catalog->request( array( 'type' => 'post' ) ), false );
		assert_contains_text( 'No public items on this page.', $empty, 'A final empty page says it has no public items.' );
		assert_not_contains_text( '[Next page]', $empty, 'The final empty page does not invent a continuation.' );
		$rows = array();
		for ( $id = 1; $id <= Catalog::BATCH_SIZE + 1; $id ++ ) {
			$rows[ $id ] = new WP_Post( array( 'ID' => $id, 'post_name' => 'page-' . $id ) );
		}
		$GLOBALS['llmf_test_posts'] = $rows;
		add_filter( 'llmf_can_export_post', static function ( $ok, $item ) { return $ok && $item->ID > Catalog::BATCH_SIZE; }, 10, 2 );
		$first = $catalog->document( $catalog->request( array( 'type' => 'post' ) ), false );
		assert_contains_text( 'Continue to the next page.', $first, 'An empty filtered page explains the continuation.' );
		assert_contains_text( '[Next page](' . $catalog->url( 'post', '', 0, Catalog::BATCH_SIZE ) . ')', $first, 'Continuation advances by the last candidate.' );
		$more = $catalog->document( $catalog->request( array( 'type' => 'post', 'after' => Catalog::BATCH_SIZE ) ), false );
		assert_contains_text( '[Item #' . ( Catalog::BATCH_SIZE + 1 ) . '](', $more, 'The next page shows the permitted untitled post.' );
		remove_all_filters( 'llmf_can_export_post' );
		$GLOBALS['llmf_test_posts'] = array();
		$GLOBALS['llmf_test_queries'] = array();
		$diagnostics = new Diagnostics( $options, $catalog, new Exporter( $options ), false );
		$llms = new Llms( $options, false );
		$parses = array();
		$GLOBALS['llmf_test_parse_blocks_callback'] = static function ( $text ) use ( &$parses ) {
			$parses[ $text ] = ( $parses[ $text ] ?? 0 ) + 1;
			return array( array( 'blockName' => 'vendor/dynamic', 'innerHTML' => $text ) );
		};
		$GLOBALS['llmf_test_render_block'] = static function () {
			throw new RuntimeException( 'Diagnostic scans must not render dynamic blocks.' );
		};
		for ( $id = 1; $id <= 101; $id ++ ) {
			$GLOBALS['llmf_test_posts'][ $id ] = new WP_Post( array(
				'ID' => $id, 'post_name' => 'sample-' . $id, 'post_title' => 'Sample ' . $id, 'post_content' => 'Text ' . $id,
			) );
		}
		$denied = array( 1, 100 );
		add_filter( 'llmf_can_export_post', static function ( $allowed, $post, $context ) use ( &$denied ) {
			if ( $context === 'markdown' ) {
				return $allowed && $post->ID !== 4;
			}
			return $allowed && ! in_array( $post->ID, $denied, true );
		}, 10, 3 );
		$request = $catalog->request( array( 'type' => 'post' ) );
		$GLOBALS['llmf_test_option_reads'] = array();
		$cold = $catalog->document( $request );
		assert_true( count( $GLOBALS['llmf_test_queries'] ) === 1, 'A cold catalog page reuses the bounded scan.' );
		assert_true( $GLOBALS['llmf_test_option_reads'][ Options::OPTION_KEY ] === 1, 'The full catalog page uses one options snapshot.' );
		assert_contains_text( 'llmf_after=100', $cold, 'A rejected last candidate still advances the cursor.' );
		assert_not_contains_text( '[Sample 1]', $cold, 'Fresh eligibility is checked before rendering.' );
		assert_contains_text( '[Sample 4](https://example.test/post/sample-4/)', $cold, 'A Markdown denial links to public HTML.' );
		$denied = array( 2 );
		$GLOBALS['llmf_test_posts'][3]->post_password = 'protected';
		$GLOBALS['llmf_test_queries'] = array();
		$warm = $catalog->document( $request );
		assert_true( count( $GLOBALS['llmf_test_queries'] ) === 1 && isset( $GLOBALS['llmf_test_queries'][0]['post__in'] ), 'A warm page reloads only the cached candidate IDs.' );
		assert_contains_text( '[Sample 1]', $warm, 'A changed filter may restore a previously rejected candidate.' );
		assert_not_contains_text( '[Sample 2]', $warm, 'A live filter denial applies to a warm page.' );
		assert_not_contains_text( '[Sample 3]', $warm, 'A newly protected candidate disappears from a warm page.' );
		assert_contains_text( 'llmf_after=100', $warm, 'A changed filter does not move the cached cursor.' );
		$GLOBALS['llmf_test_queries'] = array();
		$last = $catalog->document( $catalog->request( array( 'type' => 'post', 'after' => 100 ) ) );
		assert_true( count( $GLOBALS['llmf_test_queries'] ) === 1 && strpos( $last, '[Sample 101]' ) !== false, 'Cursor pages use the fresh scan without a second query.' );

		$posts = $GLOBALS['llmf_test_posts'];
		$GLOBALS['llmf_test_posts'] = array( 4 => $posts[4] );
		assert_true( $llms->regenerate( true ), 'The manual map is published before testing coverage.' );
		$GLOBALS['llmf_test_posts'][5] = $posts[5];
		$catalog->invalidate( 5, $posts[5] );
		$report = $diagnostics->check( 4 );
		assert_true( $report['cache']['rootCached'] && $report['post']['inShortMap'], 'Diagnostics finds the published HTML fallback.' );
		assert_true( ! isset( $report['endpoints']['markdown'] ), 'A denied Markdown endpoint is not probed.' );
		assert_true( ! $diagnostics->post_report( $posts[5] )['inShortMap'], 'An unpublished addition is absent from the manual map.' );

		$topic = (object) array( 'term_id' => 15, 'name' => 'Published topic' );
		$GLOBALS['llmf_test_terms']['category'][15] = $topic;
		$GLOBALS['llmf_test_post_terms'][4]['category'] = array( $topic );
		$topic_request = $catalog->request( array( 'type' => 'post', 'taxonomy' => 'category' ) );
		$diagnostics->start();
		$parses = array();
		$GLOBALS['llmf_test_queries'] = array();
		$GLOBALS['llmf_test_option_reads'] = array();
		$progress = $diagnostics->batch();
		assert_true( $progress['status'] === 'complete' && $progress['exportable'] === 2 && $progress['inShortMap'] === 1, 'Coverage reflects the published map, not a regenerated preview.' );
		assert_true( $GLOBALS['llmf_test_option_reads'][ Options::OPTION_KEY ] === 1, 'Coverage and the published root use one options snapshot.' );
		assert_true( $parses === array( 'Text 4' => 1, 'Text 5' => 1 ), 'A coverage batch parses each source once.' );
		assert_true( count( $GLOBALS['llmf_test_queries'] ) === 1 && ! empty( $progress['warnings']['unknown_block'] ), 'Scanning does not rebuild the root or run the block renderer.' );
		$job = get_option( Catalog::JOB_KEY );
		assert_true( ! isset( $job['topics'] ) && isset( get_option( Catalog::TOPICS_KEY )['topics']['post']['category'][15] ), 'Topic IDs are stored separately from progress.' );
		$GLOBALS['llmf_test_option_reads'] = array();
		$diagnostics->progress();
		assert_true( empty( $GLOBALS['llmf_test_option_reads'][ Catalog::TOPICS_KEY ] ), 'A status read never loads the topic projection.' );
		assert_contains_text( 'Published topic', $catalog->document( $topic_request ), 'A complete matching projection is public.' );

		$lease = Lease::acquire( 'llmf_catalog_scan_lock', 120 );
		$diagnostics->start();
		assert_true( $lease && $lease->owned() && get_option( Catalog::JOB_KEY ) === $job, 'A restart respects the active worker lease.' );
		$lease->release();
		$projection = get_option( Catalog::TOPICS_KEY );
		$projection['topics']['post']['category'][16] = true;
		update_option( Catalog::TOPICS_KEY, $projection );
		unset( $GLOBALS['llmf_test_scheduled_events']['llmf_catalog_scan'] );
		assert_not_contains_text( 'Published topic', $catalog->document( $topic_request ), 'A mismatched projection cannot be published, even within the same generation.' );
		assert_true( (bool) wp_next_scheduled( 'llmf_catalog_scan' ), 'A missing or mismatched projection requests repair.' );
		$diagnostics->batch();
		assert_contains_text( 'Published topic', $catalog->document( $topic_request ), 'The worker recovers a broken projection.' );
		foreach ( array( Catalog::TOPICS_KEY, Catalog::JOB_KEY ) as $failed ) {
			$diagnostics->start();
			$GLOBALS['llmf_test_failed_options'][ $failed ] = true;
			$partial = $diagnostics->batch();
			assert_true( $partial['status'] === 'running' && $partial['scanned'] === 0, 'Progress does not advance on a failed write of ' . $failed );
			assert_not_contains_text( 'Published topic', $catalog->document( $topic_request ), 'A failed write leaves no partial topic index.' );
			unset( $GLOBALS['llmf_test_failed_options'][ $failed ] );
			$retry = $diagnostics->batch();
			assert_true( $retry['status'] === 'complete' && $retry['scanned'] === 2, 'Retry recovers without double counting.' );
		}
		$diagnostics->start();
		$edit = static function ( $allowed, $post, $context ) use ( $catalog ) {
			if ( $context === 'llms' && $post->ID === 5 ) {
				$catalog->invalidate( $post->ID, $post );
			}
			return $allowed;
		};
		add_filter( 'llmf_can_export_post', $edit, 10, 3 );
		$stale = $diagnostics->batch();
		remove_filter( 'llmf_can_export_post', $edit );
		assert_true( $stale['status'] === 'stale' && $stale['scanned'] === 0, 'An edit during analysis blocks publication of the old generation.' );
		assert_true( $diagnostics->batch()['status'] === 'complete', 'The next worker resumes against the new generation.' );
		assert_true( get_current_user_id() === 7, 'Catalog and coverage restore the caller.' );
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
