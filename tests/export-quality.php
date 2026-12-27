<?php
/** Isolated export, static analysis and reusable-source regressions. */
use LLMFriendly\Content;
use LLMFriendly\Exporter;
use LLMFriendly\Markdown;
use LLMFriendly\Options;
use LLMFriendly\Response;

( static function (): void {
	$keys = array( 'llmf_test_options', 'llmf_test_posts', 'llmf_test_meta', 'llmf_test_filters', 'llmf_test_parse_blocks_callback', 'llmf_test_render_block', 'llmf_test_user_id' );
	$saved = array_intersect_key( $GLOBALS, array_flip( $keys ) );
	try {
		$GLOBALS['llmf_test_options'] = array();
		$GLOBALS['llmf_test_meta'] = array();
		$GLOBALS['llmf_test_filters'] = array();
		$GLOBALS['llmf_test_user_id'] = 7;
		$post = new WP_Post( array( 'ID' => 9300, 'post_name' => 'sample', 'post_title' => 'Sample' ) );
		$ref = new WP_Post( array( 'ID' => 9301, 'post_type' => 'wp_block' ) );
		$GLOBALS['llmf_test_posts'] = array( 9300 => $post, 9301 => $ref );
		$reference = array( 'blockName' => 'core/block', 'attrs' => array( 'ref' => 9301 ) );
		$paragraph = static function ( string $text ): array {
			return array( 'blockName' => 'core/paragraph', 'innerHTML' => '<p>' . $text . '</p>' );
		};
		$override = '<!-- wp:block {"ref":9301} /-->';
		$fixtures = array(
			$override => array( $reference ),
			'double' => array( $reference, $reference ),
			'two' => array( $paragraph( 'First shared' ), $paragraph( 'Second shared' ) ),
			'quote' => array( array(
				'blockName' => 'core/quote',
				'innerBlocks' => array( $reference, $paragraph( 'Sibling' ) ),
				'innerContent' => array( '<blockquote><p>Before</p>', null, '<p>After</p>', null, '</blockquote>' ),
			) ),
			'dynamic' => array( array( 'blockName' => 'vendor/widget' ), array( 'blockName' => 'core/shortcode', 'innerHTML' => '[widget]' ) ),
			'table' => array( array( 'blockName' => 'core/table', 'innerHTML' => '<table><tr><td rowspan="2">Value</td></tr></table>' ) ),
			'links' => array( $paragraph( '<a href="#details">Details</a> <a href="?q=2">Query</a> <a href="../../guide/">Guide</a>' ),
				array( 'blockName' => 'core/image', 'innerHTML' => '<img src="../../image.png" alt="Example">' ) ),
		);
		$parses = array();
		$GLOBALS['llmf_test_parse_blocks_callback'] = static function ( $text ) use ( &$parses, $fixtures, $paragraph ) {
			$parses[ $text ] = ( $parses[ $text ] ?? 0 ) + 1;
			return $fixtures[ $text ] ?? array( $paragraph( $text ) );
		};
		$renders = 0;
		$render = static function ( $block ) use ( &$render, &$renders ) {
			$renders ++;
			if ( $block['blockName'] === 'core/block' ) {
				throw new RuntimeException( 'A reusable reference reached the renderer without expansion.' );
			}
			if ( $block['blockName'] === 'vendor/widget' ) {
				return '<p>Dynamic public content</p>';
			}
			$html = '';
			$i = 0;
			foreach ( $block['innerContent'] ?? array( $block['innerHTML'] ?? '' ) as $chunk ) {
				$html .= is_string( $chunk ) ? $chunk : $render( $block['innerBlocks'][ $i ++ ] );
			}
			if ( $i !== count( $block['innerBlocks'] ?? array() ) ) {
				throw new RuntimeException( 'The block slot count no longer matches its children.' );
			}
			return $html;
		};
		$GLOBALS['llmf_test_render_block'] = $render;
		assert_true( Markdown::preview_slice( 'ÅЯ👩', 7 ) === 'ÅЯ' && Markdown::preview_slice( 'ÅЯ👩', 8 ) === 'ÅЯ👩', 'A preview ends on a UTF-8 boundary without adding a UI message.' );
		add_filter( 'post_link', static function () { return 'https://example.test/?p=9300'; } );
		foreach ( array( 'legacy', 'enhanced' ) as $profile ) {
			$exporter = new Exporter( ( new Options() )->candidate( array( 'content_profile' => $profile ) ) );
			$publish = static function () use ( $exporter, $post ) {
				return call_private( $exporter, 'public_markdown_for_post', array( $post ) );
			};
			$post->post_content = 'Original summary';
			$ref->post_content = 'Public before';
			$example = "One  \nTwo\n\n~~~~html\n" . $override . "\n~~~\n  spaces   \n~~~~\n\n" . '```' . "txt\n" . $override . "\n" . '```';
			$GLOBALS['llmf_test_meta'][9300][ Exporter::META_MD_OVERRIDE ] = $example;
			$literal = $exporter->inspect( $post );
			assert_contains_text( "# Sample\n\n" . $example . "\n", $literal['markdown'], $profile . ': keep hard breaks, nested fences and literal Gutenberg examples.' );
			assert_true( $literal['dependencies'] === array() && ! isset( $parses[ $example ] ), $profile . ': a fenced reusable reference is never parsed.' );
			$post->post_title = '';
			$untitled = $publish();
			assert_contains_text( '"title": "Item #9300"', $untitled, $profile . ': use the fallback title in the JSON header.' );
			assert_contains_text( '# Item #9300', $untitled, $profile . ': the heading uses the same fallback as the index.' );
			$post->post_title = 'Sample';
			$parse = $GLOBALS['llmf_test_parse_blocks_callback'];
			$GLOBALS['llmf_test_parse_blocks_callback'] = static function ( $text ) use ( $parse, $override, $reference ) {
				if ( strpos( $text, 'One' ) !== 0 ) {
					return $parse( $text );
				}
				assert_occurrences( $override, $text, 1, 'Only the real block reaches the parser.' );
				$raw = explode( $override, $text )[0];
				return array( array( 'blockName' => null, 'innerHTML' => $raw, 'innerContent' => array( $raw ) ), $reference );
			};
			$GLOBALS['llmf_test_meta'][9300][ Exporter::META_MD_OVERRIDE ] = $example . "\n\n" . $override;
			$mixed = $exporter->inspect( $post );
			assert_contains_text( $example . "\n\nPublic before", $mixed['markdown'], $profile . ': convert real blocks alongside manual examples without changing hard breaks.' );
			assert_true( $mixed['dependencies'] === array( 9301 ), $profile . ': the real reusable block remains a tracked dependency.' );
			$ref->post_status = 'private';
			$hidden = $publish();
			assert_contains_text( $example, $hidden, $profile . ': keep the example even if the real block becomes private.' );
			assert_not_contains_text( 'Public before', $hidden, $profile . ': never expand a private block outside the fence.' );
			$ref->post_status = 'publish';
			$GLOBALS['llmf_test_parse_blocks_callback'] = $parse;
			$GLOBALS['llmf_test_meta'][9300][ Exporter::META_MD_OVERRIDE ] = $override;
			$GLOBALS['llmf_test_meta'][9300][ Content::META_SOURCE_HASH ] = hash( 'sha256', 'Original summary|[]' );
			$parses = array();
			$before = $publish();
			assert_contains_text( 'Public before', $before, $profile . ': override can use a public reusable block.' );
			assert_true( count( $parses ) === 3 && max( $parses ) === 1, $profile . ': each source is parsed once on a cache miss.' );
			$ref->post_content = 'Public after';
			$after = $publish();
			assert_contains_text( 'Public after', $after, $profile . ': editing the referenced block refreshes an override.' );
			assert_true( Response::etag_from_string( $after ) !== Response::etag_from_string( $before ), $profile . ': stale validators no longer match.' );
			$ref->post_status = 'private';
			assert_not_contains_text( 'Public after', $publish(), $profile . ': private references cannot survive a warm override cache.' );
			assert_true( $exporter->analyze( $post )['overrideState'] === 'current', $profile . ': only the original source determines manual review status.' );
			$post->post_content = 'Changed summary';
			assert_true( $exporter->analyze( $post )['overrideState'] === 'outdated', $profile . ': changing the original source still requires review.' );
			$post->post_content = 'Original summary';
			$ref->post_status = 'publish';
			$deny = static function ( $allow, $item ) { return $item->ID !== 9301 && $allow; };
			add_filter( 'llmf_can_export_post', $deny, 10, 2 );
			assert_not_contains_text( 'Public after', $publish(), $profile . ': a filter can revoke a previously public override dependency.' );
			unset( $GLOBALS['llmf_test_meta'][9300] );
			$post->post_content = $override;
			assert_not_contains_text( 'Public after', $publish(), $profile . ': a denied reference is omitted on a cold export too.' );
			remove_filter( 'llmf_can_export_post', $deny );
			assert_contains_text( 'Public after', $publish(), $profile . ': restoring access refreshes a warm body.' );

			$post->post_content = 'quote';
			$single = $exporter->inspect( $post )['markdown'];
			assert_contains_text( 'Public after', $single, $profile . ': single-child slots survive.' );
			$ref->post_content = 'two';
			$multiple = $exporter->inspect( $post )['markdown'];
			assert_true( preg_match( '/Before.*First shared.*Second shared.*After.*Sibling/s', $multiple ) === 1, $profile . ': expanded children and adjacent text stay ordered.' );
			$ref->post_password = 'protected';
			$hidden = $exporter->inspect( $post )['markdown'];
			assert_not_contains_text( 'First shared', $hidden, $profile . ': a hidden child leaves no dangling slot.' );
			assert_contains_text( 'Sibling', $hidden, $profile . ': a hidden child does not remove its sibling.' );
			$ref->post_password = '';
			$ref->post_content = $override;
			assert_true( in_array( 'unavailable_reusable_block', $exporter->inspect( $post )['warnings'], true ), $profile . ': cyclic children are removed safely.' );

			$post->post_content = 'double';
			$ref->post_content = 'Shared fact';
			$parses = array();
			$report = $exporter->analyze( $post );
			assert_true( $parses === array( 'double' => 1, 'Shared fact' => 1 ) && $report['dependencies'] === array( 9301 ), $profile . ': repeated references are parsed once per analysis.' );
			if ( $profile === 'enhanced' ) {
				assert_true( $report['description']['source'] === 'content' && $report['description']['text'] === 'Shared fact', 'Analysis reuses the expanded tree for descriptions.' );
				$post->post_content = 'table';
				$renders = 0;
				assert_true( in_array( 'complex_table_html', $exporter->analyze( $post )['warnings'], true ) && ! $renders, 'Complex tables are diagnosed without rendering them.' );
				$post->post_content = 'double';
			}
			assert_occurrences( 'Shared fact', explode( "# Sample\n", $exporter->inspect( $post )['markdown'] )[1], 2, $profile . ': parse reuse does not remove intentional repetitions.' );
			$post->post_content = 'dynamic';
			$renders = 0;
			$report = $exporter->analyze( $post );
			assert_true( ! $renders && in_array( 'unknown_block', $report['warnings'], true ) && in_array( 'unresolved_shortcode', $report['warnings'], true ), $profile . ': diagnostics are static.' );
			assert_contains_text( 'Dynamic public content', $exporter->inspect( $post )['markdown'], $profile . ': preview still renders dynamic blocks.' );
			assert_contains_text( 'Dynamic public content', $publish(), $profile . ': public exports still render dynamic blocks.' );
			$post->post_content = 'links';
			$links = $exporter->inspect( $post )['markdown'];
			foreach ( array( '/?p=9300#details', '/?q=2', '/guide/', '/image.png' ) as $path ) {
				assert_contains_text( '(https://example.test' . $path . ')', $links, $profile . ': relative references retain the canonical origin and correct query.' );
			}
		}
		$warnings = array();
		$dependencies = array();
		$budget = 1;
		$limited = Content::expand( $fixtures['quote'], $warnings, $dependencies, array(), 0, $budget );
		assert_true( in_array( 'block_count_limit', $warnings, true ) && ! in_array( null, $limited[0]['innerContent'], true ), 'Exhausting the traversal budget removes dangling slots.' );
		assert_true( Content::absolute_url( '..', 'https://example.test/a/b/' ) === 'https://example.test/a/', 'A terminal parent segment resolves to a directory.' );
		assert_true( get_current_user_id() === 7, 'Analysis and rendering restore the caller.' );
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
