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

/** Conditional writes and fallback POSTs use the same admission rules. */
( static function () {
	$keys = array( '_POST', '_GET', '_REQUEST', 'llmf_test_options', 'llmf_test_posts', 'llmf_test_filters', 'llmf_test_user_id', 'llmf_test_current_user_can', 'wpdb' );
	$original = array_intersect_key( $GLOBALS, array_flip( $keys ) );
	try {
		$GLOBALS['llmf_test_options'] = $GLOBALS['llmf_test_filters'] = $GLOBALS['llmf_test_posts'] = array();
		$GLOBALS['llmf_test_user_id'] = 7;
		$GLOBALS['llmf_test_current_user_can'] = true;
		$db = $GLOBALS['wpdb'] = new class extends LLMF_Test_Wpdb {
			public $before_write = null;
			public bool $fail = false;
			public int $writes = 0;
			private array $row = array();

			public function prepare( $sql, ...$params ) {
				if ( strpos( $sql, 'UPDATE wp_options SET option_value' ) === 0 ) {
					$this->row = $params;
					return $sql;
				}
				return parent::prepare( $sql, ...$params );
			}

			public function query( $sql ) {
				if ( strpos( $sql, 'UPDATE wp_options SET option_value' ) !== 0 ) {
					return parent::query( $sql );
				}
				if ( $this->fail ) {
					return false;
				}
				if ( $this->before_write ) {
					( $this->before_write )();
					$this->before_write = null;
				}
				list( $next, $key, $expected ) = $this->row;
				if ( strpos( $sql, 'option_name = %s AND HEX(option_value) = HEX(%s)' ) === false ) {
					throw new RuntimeException( 'Settings writes must compare the previous row in SQL.' );
				}
				if ( $expected !== serialize( get_option( $key ) ) ) {
					return 0;
				}
				$this->writes++;
				$GLOBALS['llmf_test_options'][ $key ] = unserialize( $next, array( 'allowed_classes' => false ) );
				return 1;
			}
		};
		$options = new Options();
		$admin = new Admin( $options, new Llms( $options, false ) );
		$GLOBALS['llmf_test_options'][ Options::OPTION_KEY ] = $options->defaults();
		$GLOBALS['llmf_test_posts'][91] = new WP_Post( array( 'ID' => 91, 'post_type' => 'page' ) );
		for ( $id = 100; $id <= 600; $id++ ) {
			$GLOBALS['llmf_test_posts'][ $id ] = new WP_Post( array( 'ID' => $id, 'post_title' => 'Picker item' ) );
		}
		// Skip known pins and exclusions before the bounded lookup. IDs disambiguate identical titles.
		$GLOBALS['llmf_test_options'][ Options::OPTION_KEY ]['llms_pinned_ids'] = range( 100, 119 );
		$GLOBALS['llmf_test_options'][ Options::OPTION_KEY ]['excluded_posts'] = array( 'post' => array( 120 ) );
		$search = static function ( string $method, int $page, string $query = 'Picker' ) use ( $admin ) {
			$_REQUEST = $_GET = $_POST = array( 'nonce' => 'test-nonce', 'post_type' => 'post', 'page' => $page, 'q' => $query );
			list( $response, $status ) = capture_json_response( array( $admin, $method ) );
			return $response['data'] + array( 'status' => $status );
		};
		foreach ( array( 'ajax_search_posts', 'ajax_search_pins' ) as $method ) {
			$first = $search( $method, 1 );
			$second = $search( $method, 2 );
			$ids = array_column( $first['items'], 'id' );
			assert_true( count( $ids ) === 20 && $first['more'] && ! in_array( 120, $ids, true ), 'Search returns twenty eligible, distinct items and a continuation.' );
			assert_true( ! array_intersect( $ids, array_column( $second['items'], 'id' ) ), 'Picker pages do not overlap.' );
			assert_true( $search( $method, 1, 'Я' )['status'] === 400, 'Picker counts Unicode characters when enforcing the minimum query length.' );
		}
		assert_true( $ids === range( 121, 140 ), 'Twenty pins do not conceal the next page of selectable posts.' );
		assert_true( ! $search( 'ajax_search_pins', 24 )['more'], 'The final full picker page has no phantom continuation.' );
		$GLOBALS['llmf_test_options'][ Options::OPTION_KEY ] = $options->defaults();
		$revision = static function () { return \LLMFriendly\Settings::revision(); };
		$send = static function ( array $payload ) use ( $admin ) {
			array_walk_recursive( $payload, static function ( &$value ) {
				if ( is_string( $value ) ) {
					$value = addslashes( $value );
				}
			} );
			$_REQUEST = $_POST = $payload + array( '_wpnonce' => wp_create_nonce( 'llmf-options' ) );
			list( $response, $status ) = capture_json_response( array( $admin, 'ajax_save_settings' ) );
			return $response['data'] + array( 'http' => $status, 'success' => $response['success'] );
		};
		$save = static function ( array $patch, string $operation = '', string $base = '' ) use ( $send, $revision ) {
			static $counter = 0;
			return $send( array(
				'llmf_mode' => 'patch', 'llmf_patch' => wp_json_encode( $patch ),
				'llmf_operation' => $operation ?: 'operation-' . ++$counter, 'llmf_revision' => $base ?: $revision(),
			) );
		};
		$full = static function ( array $changes = array() ) use ( $options, $revision ) {
			return $changes + array(
				'_llmf_complete' => '2', '_llmf_revision' => $revision(), '_llmf_end' => '2',
				'llms_pinned_ids' => '', 'catalog_taxonomies' => array( 'post' => array( '', 'category' ) ),
			) + $options->get();
		};
		$submit = static function ( array $fields ) use ( $send ) {
			return $send( array( 'option_page' => 'llmf', Options::OPTION_KEY => $fields ) );
		};

		$base = $revision();
		foreach ( array( 999, 1000, 1001 ) as $size ) {
			$fields = array( 'action' => 'update', 'llmf_options' => array( 'excluded_posts' => array( 'post' => range( 1, $size - 2 ) ), '_llmf_end' => '2' ) );
			assert_true( \LLMFriendly\Settings::exceeds_input_limit( $fields, 1000 ) === ( $size > 1000 ), 'Check scalar leaves including the last field retained by PHP at ' . $size . ' variables.' );
		}
		$patch = array( 'excluded_posts' => array( 'post' => array( 100 ) ) );
		$first = $save( $patch, 'first-write', $base );
		assert_true( $first['success'] && $first['applied'] && $first['changed'] && $first['revision'] !== $base, 'A patch returns an independent revision and its receipt.' );
		assert_true( $first['options'] === $options->get() && ! isset( $first['options']['_llmf_receipt'] ), 'The receipt is not exposed as a setting.' );
		$retry = $save( $patch, 'first-write', $base );
		assert_true( $retry['success'] && $retry['revision'] === $first['revision'] && $db->writes === 1, 'Replaying a committed operation never writes twice.' );
		$receipt = $send( array( 'llmf_mode' => 'status', 'llmf_operation' => 'first-write' ) );
		assert_true( $receipt['applied'] && $receipt['options'] === $first['options'], 'A lost response can be reconciled without a write.' );
		$GLOBALS['llmf_test_user_id'] = 8;
		assert_true( ! $send( array( 'llmf_mode' => 'status', 'llmf_operation' => 'first-write' ) )['applied'], 'Operation receipts are specific to the user.' );
		$GLOBALS['llmf_test_user_id'] = 7;
		assert_true( $save( array( 'base_path' => 'wrong' ), 'first-write', $base )['http'] === 409, 'An operation ID cannot stand for two different writes.' );
		$stale = $save( array( 'site_title_override' => 'Stale' ), 'tab-two-01', $base );
		assert_true( $stale['http'] === 409 && $stale['options']['excluded_posts'] === $patch['excluded_posts'] && $stale['revision'] === $revision(), 'An old tab receives live settings without overwriting a new exclusion.' );
		assert_true( ! $save( $patch )['changed'] && $db->writes === 1, 'A normalized no-op preserves the version.' );
		$db->before_write = static function () {
			$GLOBALS['llmf_test_options'][ Options::OPTION_KEY ]['site_title_override'] = 'Concurrent writer';
		};
		assert_true( $save( array( 'base_path' => 'stale' ) )['http'] === 409 && $options->get()['site_title_override'] === 'Concurrent writer', 'A competing change between validation and SQL is protected.' );
		$db->fail = true;
		assert_true( $save( array( 'base_path' => 'rejected' ) )['http'] === 500 && ! get_transient( 'llmf_flush_rewrite_rules' ), 'Failure never advertises a changed route or mutates the stored value.' );
		$db->fail = false;
		$path = $save( array( 'base_path' => '/Docs/API/' ) );
		assert_true( $path['options']['base_path'] === 'docs-api' && $path['routesPending'] && $options->excluded_post_ids( 'post' ) === array( 100 ), 'A normalized partial save returns the acknowledged path and leaves exclusions alone.' );
		$save( array( 'base_path' => 'llm' ) );
		assert_true( $options->get()['base_path'] === 'llm' && $options->excluded_post_ids( 'post' ) === array( 100 ), 'Restoring a single setting preserves other changes.' );
		$save( array( 'base_path' => 'different' ) );
		assert_true( $save( array( 'base_path' => 'llm' ), 'undo-path-1', $path['revision'] )['http'] === 409 && $options->get()['base_path'] === 'different', 'Undo cannot overwrite a later change in another tab.' );

		assert_true( $save( array( 'post_types' => array() ) )['field'] === 'post_types', 'Empty scope is rejected at the affected control.' );
		assert_true( $save( array( 'post_types' => array( 'post', 'page' ) ) )['code'] === 'incomplete', 'Activation needs an explicit choice of exclusions.' );
		$both = array( 'post_types' => array( 'post', 'page' ), 'excluded_posts' => array( 'page' => array( 91 ) ) );
		assert_true( $save( $both )['success'] && $options->excluded_post_ids( 'page' ) === array( 91 ), 'Type activation and its exclusions commit together.' );
		$save( array( 'post_types' => array( 'post' ) ) );
		assert_true( $options->excluded_post_ids( 'page' ) === array( 91 ), 'Disabling a type preserves its exclusions.' );
		$save( $both );
		assert_true( ! $options->can_export_post( get_post( 91 ), 'markdown' ), 'Returning to the previous scope cannot accidentally expose the excluded page.' );
		$save( array( 'post_types' => array( 'post' ) ) );
		$save( array( 'post_types' => array( 'post', 'page' ), 'excluded_posts' => array( 'page' => array() ) ) );
		$restore = $save( array( 'post_types' => array( 'post' ), 'excluded_posts' => array( 'page' => array( 91 ) ) ) );
		assert_true( $restore['success'] && $options->excluded_post_ids( 'page' ) === array( 91 ) && $options->selected_post_types() === array( 'post' ), 'Undoing activation restores the prior inactive list when the staged selection differed.' );
		$save( $both );
		$undo = $save( array( 'post_types' => array( 'post' ), 'excluded_posts' => array( 'page' => array() ) ) );
		assert_true( $undo['success'] && ! $options->excluded_post_ids( 'page' ) && $options->excluded_post_ids( 'post' ) === array( 100 ), 'An explicit inverse can restore a disabled type to its formerly empty list.' );
		$save( $both );
		$off = $full( array( 'post_types' => array( 'post' ), 'excluded_posts' => array( 'post' => array( 100 ) ) ) );
		assert_true( $submit( $off )['success'] && $options->excluded_post_ids( 'page' ) === array( 91 ), 'A full form without disabled controls retains the inactive list.' );
		$missing = $full();
		unset( $missing['_llmf_end'], $missing['enabled_llms_txt'] );
		$before = get_option( Options::OPTION_KEY );
		assert_true( $submit( $missing )['code'] === 'incomplete' && get_option( Options::OPTION_KEY ) === $before, 'A truncated full form cannot reset later options.' );
		$missing = $full();
		unset( $missing['site_title_override'] );
		assert_true( $submit( $missing )['http'] === 400, 'A missing required form control fails even with the end marker.' );
		$stale = $full();
		$save( array( 'site_title_override' => 'Changed elsewhere' ) );
		assert_true( $submit( $stale )['http'] === 409, 'A full form uses the same version check as a patch.' );

		foreach ( array( 499, 500, 501 ) as $count ) {
			$attempt = $save( array( 'excluded_posts' => array( 'post' => range( 100, 99 + $count ) ) ) );
			assert_true( $attempt['http'] === ( $count > 500 ? 400 : 200 ) && count( $options->excluded_post_ids( 'post' ) ) === min( $count, 500 ), 'The exclusion limit is all or nothing for ' . $count . ' items.' );
		}
		$GLOBALS['llmf_test_posts'][100]->post_status = 'draft';
		assert_true( $save( $patch )['success'] && $options->excluded_post_ids( 'post' ) === array( 100 ), 'An existing unavailable ID remains valid.' );
		$GLOBALS['llmf_test_posts'][100]->post_status = 'publish';
		$GLOBALS['llmf_test_posts'][101]->post_status = 'draft';
		$invalid = $save( array( 'excluded_posts' => array( 'post' => array( 100, 101 ) ) ) );
		assert_true( $invalid['code'] === 'exclusions' && strpos( $invalid['message'], '101' ) !== false && $options->excluded_post_ids( 'post' ) === array( 100 ), 'An unavailable new ID is reported and nothing is saved.' );
		assert_true( $save( array( 'excluded_posts' => array( 'post' => array() ) ) )['success'] && ! $options->excluded_post_ids( 'post' ), 'An explicitly empty list clears only that type.' );
		assert_true( $save( array( 'catalog_taxonomies' => array( 'post' => array() ) ) )['success'] && $options->get()['catalog_taxonomies']['post'] === array(), 'Topic removal differs from an omitted key.' );
		assert_true( $save( array( 'extensions' => array( 'gone' => array( 'enabled' => 1 ) ) ) )['code'] === 'provider', 'Missing providers cannot falsely report success.' );
		$provider = static function ( $sections ) {
			$sections['example'] = array( 'title' => 'Example', 'fields' => array(
				'labels' => array( 'type' => 'checkbox', 'label' => 'Labels' ),
				'links' => array( 'type' => 'checkbox', 'label' => 'Links' ),
			) );
			return $sections;
		};
		add_filter( 'llmf_settings_sections', $provider );
		$save( array( 'extensions' => array( 'example' => array( 'links' => 1 ) ) ) );
		$one = $save( array( 'extensions' => array( 'example' => array( 'labels' => 1 ) ) ) );
		assert_true( $one['options']['extensions']['example'] === array( 'labels' => 1, 'links' => 1 ), 'A partial provider patch retains the other non-default field.' );
		$inverse = array( 'extensions' => array( 'example' => array( 'labels' => 0 ) ) );
		assert_true( $save( $inverse )['options']['extensions']['example'] === array( 'labels' => 0, 'links' => 1 ), 'An inverse provider patch reverts only the changed field.' );
		remove_filter( 'llmf_settings_sections', $provider );
		$attempt = $save( array( 'extensions' => array( 'example' => array( 'links' => 0 ) ) ) );
		assert_true( $attempt['code'] === 'provider' && $options->get()['extensions']['example']['links'] === 1, 'A disconnected provider retains its previous configuration.' );
		add_filter( 'llmf_settings_sections', $provider );
		assert_true( $save( array( 'enabled_markdown' => 'wrong' ) )['field'] === 'enabled_markdown', 'A malformed switch is rejected.' );
		assert_true( $save( array( 'ignored' => 'x' ) )['http'] === 400, 'Unknown patch keys are rejected.' );
		assert_true( $save( array( 'llms_recent_limit' => 201 ) )['http'] === 400, 'The editor cannot silently clamp a numeric setting.' );

		$text = array( 'llms_custom_markdown' => "\\*literal\\*\n\nC:\\Docs\\API", 'llms_essential_links' => 'Example | /path | C:\Docs' );
		assert_true( $save( $text )['options']['llms_custom_markdown'] === $text['llms_custom_markdown'], 'A JSON patch removes exactly one WordPress slash layer.' );
		$save( array( 'llms_custom_markdown' => '' ) );
		$normal = $full( $text );
		$result = $submit( $normal );
		assert_true( $result['success'] && ! array_diff_assoc( $text, $result['options'] ), 'The fallback form preserves escaped Markdown and Essential notes.' );
		assert_true( $options->candidate( $text )->get()['llms_custom_markdown'] === $text['llms_custom_markdown'], 'A comparison preserves the same escaped Markdown.' );
		$bad = $save( array( 'llms_essential_links' => "One | /one\n\nBad line\nTwo | /two" ) );
		assert_true( $bad['http'] === 400 && strpos( $bad['message'], '3' ) !== false && $options->get()['llms_essential_links'] === $text['llms_essential_links'], 'Bad links show the exact line without discarding good input.' );
		$expanded = $save( array( 'llms_essential_links' => str_repeat( 'a', 19997 ) . '|/b' ) );
		assert_true( $expanded['code'] === 'limit' && $options->get()['llms_essential_links'] === $text['llms_essential_links'], 'Canonical spaces cannot silently truncate an Essential URL near its length limit.' );
		$edge = str_repeat( 'ю', 20000 );
		assert_true( $save( array( 'llms_custom_markdown' => $edge ) )['success'] && $save( array( 'llms_custom_markdown' => $edge . 'x' ) )['code'] === 'limit', 'The limit is in Unicode characters.' );
		assert_true( $save( array( 'sitemap_url' => 'https://other.test/map' ) )['field'] === 'sitemap_url', 'A refused sitemap retains the prior value.' );
		add_filter( 'llmf_allow_external_sitemap_url', static function () { return true; } );
		assert_true( $save( array( 'sitemap_url' => 'https://other.test/map' ) )['options']['sitemap_url'] === 'https://other.test/map', 'The sitemap opt-in remains effective.' );
		$GLOBALS['llmf_test_current_user_can'] = false;
		assert_true( $save( array( 'enabled_markdown' => 0 ) )['code'] === 'access', 'Losing the role prevents an undo operation.' );
		$GLOBALS['llmf_test_current_user_can'] = true;
		assert_true( $send( array( 'llmf_mode' => 'status', '_wpnonce' => 'invalid' ) )['code'] === 'session', 'A stale session is distinguishable from lost permissions.' );
	} finally {
		foreach ( $keys as $key ) {
			if ( array_key_exists( $key, $original ) ) {
				$GLOBALS[ $key ] = $original[ $key ];
			} else {
				unset( $GLOBALS[ $key ] );
			}
		}
	}
} )();
