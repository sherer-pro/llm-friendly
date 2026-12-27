<?php
/** Metabox field integrity, review lifecycle and feedback in both post editors. */
use LLMFriendly\Admin;
use LLMFriendly\Content;
use LLMFriendly\Exporter;
use LLMFriendly\Llms;
use LLMFriendly\Options;
use LLMFriendly\Plugin;

( static function (): void {
	$keys = array(
		'llmf_test_options', 'llmf_test_posts', 'llmf_test_meta', 'llmf_test_filters', 'llmf_test_failed_meta',
		'llmf_test_current_user_can', 'llmf_test_parse_blocks_callback', 'llmf_test_parsed_blocks', 'llmf_test_registered_meta', '_POST', '_GET',
	);
	$saved = array_intersect_key( $GLOBALS, array_flip( $keys ) );
	try {
		foreach ( $keys as $key ) {
			unset( $GLOBALS[ $key ] );
		}
		$GLOBALS['llmf_test_current_user_can'] = true;
		$options = new Options();
		$settings = $options->defaults();
		update_option( Options::OPTION_KEY, $settings );
		$admin = new Admin( $options, new Llms( $options, false ) );
		$id = 9370;
		$post = new WP_Post( array( 'ID' => $id, 'post_name' => 'review', 'post_content' => 'First source' ) );
		$GLOBALS['llmf_test_posts'][ $id ] = $post;
		$md = Exporter::META_MD_OVERRIDE;
		$desc = Options::META_LLMS_DESCRIPTION;
		$hash = Content::META_SOURCE_HASH;
		$state = static function () use ( $admin, $post ) {
			return call_private( $admin, 'editor_state', array( $post ) );
		};
		$submit = static function ( array $fields ) use ( $admin, $post ) {
			remove_all_filters( 'redirect_post_location' );
			$_POST = wp_slash( $fields + array( 'llmf_md_override_nonce' => 'test-nonce', 'post_ID' => $post->ID ) );
			return $admin->save_md_override_metabox( $post->ID, $post );
		};

		ob_start();
		$admin->render_md_override_metabox( $post );
		$html = ob_get_clean();
		foreach ( array( 'llmf-markdown', 'llmf-llms-description' ) as $field ) {
			assert_contains_text( '<label for="' . $field . '">', $html, 'The metabox has a visible label.' );
			assert_contains_text( $field . '-count ' . $field . '-error', $html, 'Each counter and error describe the corresponding field.' );
		}
		assert_contains_text( 'role="status" aria-atomic="true"', $html, 'Review feedback uses a live region.' );
		assert_true( $state()['review'] === '' && $state()['url'] !== '', 'An automatic published post can be opened, but not reviewed.' );
		foreach ( array( 'draft', 'private', 'future' ) as $status ) {
			$post->post_status = $status;
			assert_true( $state()['url'] === '' && strpos( $state()['channels'], 'public post' ) !== false, 'No preview link for ' . $status . ' posts.' );
		}
		$post->post_status = 'publish';
		$post->post_password = 'fixture';
		assert_true( $state()['url'] === '', 'A password prevents a public link.' );
		$post->post_password = '';
		foreach ( array(
			array( 'excluded_posts', array( 'post' => array( $id ) ), 'excluded' ),
			array( 'enabled_llms_txt', 0, 'not eligible' ),
			array( 'llms_show_excerpt', 0, 'Descriptions are disabled' ),
			array( 'llms_show_excerpt', 1, 'Recent entries' ),
			array( 'llms_index_mode', 'structured', 'catalog' ),
		) as list( $key, $value, $label ) ) {
			update_option( Options::OPTION_KEY, array( $key => $value ) + $settings );
			assert_contains_text( $label, $state()['channels'], 'The editor explains the selected publication channels.' );
		}
		update_option( Options::OPTION_KEY, $settings );

		$draft = array( 'llmf_md_content_override' => "    C:\\work  \n\\*literal\\*", 'llmf_llms_description' => 'Заметки 👩' );
		assert_true( $submit( $draft ) === array() && Content::override_state( $post ) === 'current', 'A verified manual write records its source.' );
		$initial = $state();
		assert_true( $initial['review'] === '', 'Do not offer redundant confirmation once the source is current.' );
		assert_true( $initial['markdown'] === $draft['llmf_md_content_override'] && $initial['description'] === $draft['llmf_llms_description'], 'Preserve backslashes, hard breaks and Unicode.' );
		$post->post_content = 'Second source';
		$GLOBALS['llmf_test_failed_meta']['write'] = array( $md => true, $desc => true, $hash => true );
		assert_true( $submit( $draft ) === array() && Content::override_state( $post ) === 'outdated', 'A source-only edit neither rewrites nor reviews the previous version.' );
		unset( $GLOBALS['llmf_test_failed_meta'] );
		$review = $draft + array( 'llmf_confirm_override' => $state()['review'] );
		assert_true( $review['llmf_confirm_override'] !== '', 'An outdated body can be reviewed against its new source.' );
		assert_true( $submit( $review ) === array() && Content::override_state( $post ) === 'current', 'A deliberate review of the latest pair succeeds.' );
		$post->post_content = 'Third source';
		assert_true( isset( $submit( $review )['markdown'] ) && Content::override_state( $post ) === 'outdated', 'A second save cannot reuse a review after another edit.' );
		$saved_meta = $GLOBALS['llmf_test_meta'][ $id ];

		$change = array( 'llmf_md_content_override' => 'Replacement', 'llmf_llms_description' => 'New summary' );
		$clear = array( 'llmf_md_content_override' => '', 'llmf_llms_description' => '' );
		foreach ( array( 'write' => $change, 'delete' => $clear ) as $op => $fields ) {
			foreach ( array( $md => 'markdown', $hash => 'markdown', $desc => 'description' ) as $key => $field ) {
				$GLOBALS['llmf_test_meta'][ $id ] = $saved_meta;
				$GLOBALS['llmf_test_failed_meta'][ $op ][ $key ] = true;
				$errors = $submit( $fields );
				assert_true( isset( $errors[ $field ] ) && Content::override_state( $post ) !== 'current', $op . ' failure identifies ' . $key . ' without a false review.' );
				if ( $key !== $hash || $op === 'delete' ) {
					assert_true( get_post_meta( $id, $md, true ) === $initial['markdown'], 'Do not overwrite a previous body if a prerequisite failed.' );
				}
				unset( $GLOBALS['llmf_test_failed_meta'] );
				$retry = $fields;
				if ( $key === $hash && $op === 'write' ) {
					$retry['llmf_confirm_override'] = $state()['review'];
				}
				assert_true( ! $submit( $retry ) && Content::override_state( $post ) === ( $op === 'write' ? 'current' : 'automatic' ), 'A failed field can be retried.' );
			}
		}
		foreach ( array( $md, $hash, $desc ) as $key ) {
			assert_true( ! metadata_exists( 'post', $id, $key ), 'A successful clear removes ' . $key . '.' );
		}

		add_filter( 'llmf_markdown_override_max_length', static function () { return 3; } );
		add_filter( 'llmf_llms_description_max_length', static function () { return 3; } );
		Plugin::instance()->register_editor_meta();
		$schema = $GLOBALS['llmf_test_registered_meta']['post'][ $md ]['show_in_rest']['schema'];
		assert_true( $schema['maxLength'] === 3 && $schema['context'] === array( 'edit' ), 'REST rejects long Markdown before sanitization, only in the authorized edit context.' );
		$exact = array( 'llmf_md_content_override' => 'Я❤️', 'llmf_llms_description' => 'Ю👩я' );
		assert_true( $submit( $exact ) === array() && $state()['markdown'] === 'Я❤️' && $state()['description'] === 'Ю👩я', 'Both limits count Unicode code points at the boundary.' );
		$old_version = $state()['version'];
		$_GET['meta-box-loader'] = '1';
		$failed = $submit( array( 'llmf_md_content_override' => 'Я❤️!', 'llmf_llms_description' => 'Ю👩я!', 'llmf_editor_feedback' => '1' ) );
		assert_true( isset( $failed['markdown'], $failed['description'] ) && $old_version === $state()['version'], 'No truncation or partial updates when a field is too long.' );
		list( $json ) = capture_json_response( static function () use ( $id ) {
			apply_filters( 'redirect_post_location', '/test', $id );
		} );
		assert_true( $json['data']['errors'] === $failed && $json['data']['editor']['version'] === $old_version, 'Gutenberg receives the errors and the actual saved version in the metabox response.' );
		unset( $_GET['meta-box-loader'] );
		remove_all_filters( 'llmf_markdown_override_max_length' );
		remove_all_filters( 'llmf_llms_description_max_length' );
		$long = str_repeat( 'Я', $options->markdown_override_max_length() - 1 ) . '👩';
		assert_true( $options->sanitize_markdown_override( $long . '!' ) === $long, 'Limits above the PCRE quantifier maximum preserve complete characters, even without mbstring.' );
		$submit( $change );
		$stale = $submit( $exact + array( 'llmf_editor_version' => $old_version ) );
		assert_true( isset( $stale['general'] ) && $state()['markdown'] === 'Replacement', 'A second tab cannot restore an older manual version.' );
		assert_true( $submit( array() ) === null && $submit( $draft + array( 'post_ID' => $id + 1 ) ) === null, 'Unrelated post saves leave the metabox alone.' );
		$bad = $submit( $draft + array( 'llmf_md_override_nonce' => 'expired' ) );
		assert_true( isset( $bad['general'] ) && $state()['markdown'] === 'Replacement', 'An expired editor cannot overwrite the fields.' );
		$GLOBALS['llmf_test_current_user_can'] = false;
		assert_true( isset( $submit( $draft )['general'] ) && $state()['markdown'] === 'Replacement', 'Editor permission remains mandatory.' );
		$GLOBALS['llmf_test_current_user_can'] = true;
		update_option( Options::OPTION_KEY, array( 'post_types' => array( 'page' ) ) + $settings );
		$blocked = $submit( $draft );
		assert_true( isset( $blocked['general'] ) && $blocked !== $bad && $state()['url'] === '' && $state()['markdown'] === 'Replacement', 'Removing a type rejects the pending edit with a distinct explanation.' );
	} finally {
		foreach ( $keys as $key ) {
			unset( $GLOBALS[ $key ] );
		}
		foreach ( $saved as $key => $value ) {
			$GLOBALS[ $key ] = $value;
		}
	}
} )();
