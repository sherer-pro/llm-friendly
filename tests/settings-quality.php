<?php
/** Settings and index contracts, run with the WordPress doubles in run.php. */
use LLMFriendly\Admin;
use LLMFriendly\Llms;
use LLMFriendly\Options;
use LLMFriendly\Plugin;

( static function () {
	$keys = array(
		'_POST', '_REQUEST', 'llmf_test_options', 'llmf_test_posts', 'llmf_test_filters', 'llmf_test_failed_options',
		'llmf_test_settings_errors', 'llmf_test_queries', 'llmf_test_registered_meta', 'llmf_test_meta',
		'llmf_test_current_user_can', 'llmf_test_option_reads', 'llmf_test_scheduled_events', 'wpdb',
		'llmf_test_user_id', 'llmf_test_parse_blocks_callback', 'llmf_test_parsed_blocks',
	);
	$original = array_intersect_key( $GLOBALS, array_flip( $keys ) );
	$level = ob_get_level();
	try {
		foreach ( $keys as $key ) {
			$GLOBALS[ $key ] = array();
		}
		$GLOBALS['llmf_test_current_user_can'] = true;
		$GLOBALS['llmf_test_user_id'] = 7;
		$GLOBALS['wpdb'] = new LLMF_Test_Wpdb();
		unset( $GLOBALS['llmf_test_parse_blocks_callback'] );
		$options = new Options();
		$llms = new Llms( $options, false );
		$admin = new Admin( $options, $llms );
		$GLOBALS['llmf_test_options'][ Options::OPTION_KEY ] = $options->defaults();
		add_filter( 'sanitize_option_' . Options::OPTION_KEY, array( $admin, 'sanitize_options' ) );
		$save = static function ( array $input ) use ( $admin ) {
			$_POST = array( Options::OPTION_KEY => array( '_llmf_complete' => '1' ) + $input );
			$_REQUEST = array( '_wpnonce' => 'test-nonce' );
			return capture_json_response( array( $admin, 'ajax_save_settings' ) );
		};
		$post = new WP_Post( array( 'ID' => 81, 'post_name' => 'fixture', 'post_title' => 'Hidden fixture title' ) );
		$GLOBALS['llmf_test_posts'][81] = $post;
		$GLOBALS['llmf_test_posts'][82] = new WP_Post( array( 'ID' => 82, 'post_status' => 'draft' ) );
		$form = array( 'enabled_markdown' => '1', 'enabled_llms_txt' => '1', 'post_types' => array( 'post' ) );
		$exclude = array( 'excluded_posts' => array( 'post' => array( '81', '81', '82', '999' ) ) ) + $form;
		$checks = 0;
		add_filter( 'llmf_can_export_post', static function ( $allowed ) use ( &$checks ) {
			++$checks;
			return $allowed;
		} );
		list( $json, $status ) = $save( $exclude );
		assert_true( $status === 200 && $json['success'] && $options->excluded_post_ids( 'post' ) === array( 81 ), 'New exclusions must be public, valid and unique.' );
		assert_true( $checks === 1, 'AJAX and the registered sanitizer validate a new exclusion once.' );
		remove_all_filters( 'llmf_can_export_post' );
		$before = $GLOBALS['llmf_test_options'];
		foreach ( array( array(), array( 'post_types' => array( 'attachment' ) ) ) as $bad ) {
			list( $json, $status ) = $save( $bad );
			assert_true( $status === 400 && ! $json['success'] && ! empty( $json['data']['message'] ), 'AJAX rejects a form without usable post types.' );
			assert_true( $admin->sanitize_options( $_POST[ Options::OPTION_KEY ] ) === $before[ Options::OPTION_KEY ] && ! empty( $GLOBALS['llmf_test_settings_errors'] ), 'The Settings API preserves the previous values and explains an empty selection.' );
			$_REQUEST = array( 'nonce' => 'test-nonce' );
			list( $json, $status ) = capture_json_response( array( $admin, 'ajax_compare_modes' ) );
			assert_true( $status === 400 && ! $json['success'] && $GLOBALS['llmf_test_options'] === $before, 'Invalid full forms cannot alter settings or compare a default type by mistake.' );
		}

		$post->post_status = 'draft';
		$options->update( array( 'site_title_override' => 'Partial update' ) );
		assert_true( $options->excluded_post_ids( 'post' ) === array( 81 ), 'A partial save preserves an unavailable exclusion.' );
		ob_start();
		$admin->field_excluded_posts();
		$html = ob_get_clean();
		assert_contains_text( 'value="81" checked="checked"', $html, 'An unavailable item remains checked in the form.' );
		assert_not_contains_text( $post->post_title, $html, 'The placeholder for an unavailable exclusion does not display its title.' );
		$save( $exclude );
		$post->post_status = 'publish';
		assert_true( ! $options->can_export_post( $post, 'markdown' ) && ! $options->can_export_post( $post, 'llms' ), 'A full save while unavailable keeps both exclusions after republication.' );
		$post->post_status = 'draft';
		$save( $form );
		$post->post_status = 'publish';
		assert_true( $options->can_export_post( $post, 'markdown' ), 'An explicitly removed exclusion stays removed after republication.' );

		$GLOBALS['llmf_test_failed_options'][ Options::OPTION_KEY ] = true;
		list( $json, $status ) = $save( $form );
		assert_true( $status === 200 && $json['success'], 'An identical settings payload is a successful no-op.' );
		list( $json, $status ) = $save( array( 'site_title_override' => 'Not stored' ) + $form );
		assert_true( $status === 500 && ! $json['success'] && $options->get()['site_title_override'] === 'Partial update', 'A failed write leaves existing settings intact and does not report success.' );
		unset( $GLOBALS['llmf_test_failed_options'][ Options::OPTION_KEY ] );
		list( $json, $status ) = $save( array( 'base_path' => 'Docs/API' ) + $form );
		assert_true( $status === 200 && $json['data']['options']['base_path'] === 'docs-api', 'A successful save returns the normalized path.' );

		$GLOBALS['llmf_test_options'][ Options::OPTION_KEY ]['excluded_posts'] = array( 'post' => range( 100, 5099 ) );
		$GLOBALS['llmf_test_option_reads'] = array();
		$snapshot = $options->snapshot();
		assert_true( $snapshot->is_post_excluded( new WP_Post( array( 'ID' => 5099 ) ) ) && ! $snapshot->is_post_excluded( $post ), 'Snapshot indexes cover the entire list.' );
		assert_true( $GLOBALS['llmf_test_option_reads'][ Options::OPTION_KEY ] === 1, 'Membership checks on a snapshot reuse the option read.' );
		$GLOBALS['llmf_test_options'][ Options::OPTION_KEY ]['excluded_posts'] = array( 'post' => array( 81 ) );
		assert_true( ! $snapshot->is_post_excluded( $post ) && $options->snapshot()->is_post_excluded( $post ), 'The next operation gets a fresh exclusion set.' );
		assert_true( $snapshot->index_url( $post ) === 'https://example.test/docs-api/post/fixture.md', 'A selected eligible post links to its Markdown export.' );
		foreach ( array( array( 'enabled_markdown' => 0 ), array( 'post_types' => array( 'page' ) ) ) as $override ) {
			assert_true( $snapshot->candidate( $override )->index_url( $post ) === 'https://example.test/post/fixture/', 'Disabled Markdown and unselected types use the HTML destination.' );
		}
		add_filter( 'llmf_can_export_post', static function ( $allowed, $item, $context ) { return $context !== 'markdown' && $allowed; } );
		assert_true( $snapshot->index_url( $post ) === 'https://example.test/post/fixture/', 'A new filter can deny Markdown on an existing snapshot.' );
		add_filter( 'post_link', static function () { return 'https://test-user@example.test/path'; } );
		assert_true( $snapshot->index_url( $post ) === '', 'An invalid canonical destination cannot replace denied Markdown.' );
		remove_all_filters( 'llmf_can_export_post' );
		remove_all_filters( 'post_link' );
		$GLOBALS['llmf_test_options'][ Options::OPTION_KEY ]['excluded_posts'] = array();

		foreach ( array( 0 => 500, 750 => 750, 9999 => 2000 ) as $filtered => $expected ) {
			add_filter( 'llmf_llms_description_max_length', static function () use ( $filtered ) { return $filtered; } );
			Plugin::instance()->register_editor_meta();
			$schema = $GLOBALS['llmf_test_registered_meta']['post'][ Options::META_LLMS_DESCRIPTION ]['show_in_rest']['schema'];
			ob_start();
			$admin->render_md_override_metabox( $post );
			$html = ob_get_clean();
			assert_true( $schema['maxLength'] === $expected && $schema['context'] === array( 'edit' ), 'REST uses the bounded description limit and retains edit-only visibility.' );
			assert_contains_text( 'maxlength="' . $expected . '"', $html, 'The metabox uses the same bounded description limit.' );
			assert_true( strlen( $options->sanitize_llms_description( str_repeat( 'x', 2100 ) ) ) === $expected, 'The stored description uses the same limit as the editor.' );
			remove_all_filters( 'llmf_llms_description_max_length' );
		}

		foreach ( array( 'legacy', 'structured' ) as $mode ) {
			$options->update( array( 'llms_index_mode' => $mode ) );
			assert_true( $llms->regenerate( true ) && $llms->preview()['cacheStatus'] === 'cached', 'A fresh publication is cached in the preview.' );
			ob_start();
			call_private( $admin, 'render_overview_panel' );
			$html = ob_get_clean();
			assert_contains_text( '>Cached<', $html, 'The overview and preview agree after publication.' );
		}
	} finally {
		while ( ob_get_level() > $level ) {
			ob_end_clean();
		}
		foreach ( $keys as $key ) {
			if ( array_key_exists( $key, $original ) ) {
				$GLOBALS[ $key ] = $original[ $key ];
			} else {
				unset( $GLOBALS[ $key ] );
			}
		}
	}
} )();
