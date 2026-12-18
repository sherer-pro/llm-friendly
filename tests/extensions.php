<?php
/** Public extension contracts, unsaved snapshots and cache invalidation. */
use LLMFriendly\Admin;
use LLMFriendly\Catalog;
use LLMFriendly\Exporter;
use LLMFriendly\Llms;
use LLMFriendly\Options;

$options = new Options();
$llms = new Llms( $options, false );
$admin = new Admin( $options, $llms );
$first = new WP_Post( array( 'ID' => 80, 'post_name' => 'example', 'post_title' => 'Original', 'post_content' => '<p><a href="/target/">Target</a> <a href="#section">Section</a> <a href="mailto:test@example.test">Contact</a></p>' ) );
$second = new WP_Post( array( 'ID' => 81, 'post_name' => 'example-two', 'post_title' => 'Second' ) );
$GLOBALS['llmf_test_posts'] = array( 80 => $first, 81 => $second );
$GLOBALS['llmf_test_meta'] = array();
$GLOBALS['llmf_test_parse_blocks_callback'] = static function ( $html ) {
	return array( array( 'blockName' => 'core/paragraph', 'innerHTML' => $html, 'innerContent' => array( $html ) ) );
};
$GLOBALS['llmf_test_options'] = array( Options::OPTION_KEY => array( 'llms_essential_links' => 'Directory | /directory/ | Manual' ) );
$original = $GLOBALS['llmf_test_options'];
assert_true( $options->get()['llms_show_language'] === 0 && ! $options->get()['extensions'], 'Existing sites opt into language labels without a migration.' );
assert_true( $options->cache_context( 'llms', $options->get() ) === '', 'A default installation retains the original cache identity.' );
assert_true( ! isset( call_private( $admin, 'settings_nav_items', array() )['llmf-integrations'] ), 'No empty Integrations panel appears without a provider.' );
$legacy = $llms->generated_content();
assert_contains_text( '[Original]', $legacy, 'Unlabelled legacy title is unchanged.' );
$labels = $options->candidate( array( 'llms_show_language' => 1 ) );
assert_contains_text( '[EN-US · Original]', ( new Llms( $labels, false ) )->generated_content(), 'The site language works without a provider.' );
$invalid = static function () { return "en\n[spoofed]"; };
add_filter( 'llmf_post_language', $invalid );
assert_true( $options->post_language( $first, $options->get() ) === 'en-US', 'Invalid language tags fall back to the site language.' );
remove_filter( 'llmf_post_language', $invalid );

$provider = static function ( $sections ) {
	$sections['books'] = array(
		'title' => 'Books & <em>translations</em>',
		'description' => 'Description & details',
		'fields' => array(
			'local' => array( 'type' => 'checkbox', 'label' => 'Local links', 'description' => 'Use local URLs' ),
			'notes' => array( 'type' => 'checkbox', 'label' => 'Notes', 'default' => true ),
			'unsupported' => array( 'type' => 'html', 'label' => '<script>danger</script>' ),
			'invalid][key' => array( 'type' => 'checkbox', 'label' => 'invalid' ),
		),
	);
	$sections['directory'] = array_merge( $sections['books'], array( 'order' => 2, 'title' => 'Directory' ) );
	$sections['bad[id]'] = $sections['books'];
	$sections['empty'] = array( 'title' => 'Empty', 'fields' => array() );
	return $sections;
};
add_filter( 'llmf_settings_sections', $provider );
assert_true( array_keys( Options::settings_sections() ) === array( 'directory', 'books' ), 'Only valid sections remain, sorted by order then id.' );
assert_true( $options->get()['extensions']['books'] === array( 'local' => 0, 'notes' => 1 ), 'Checkbox defaults are typed and unsupported controls are ignored.' );
ob_start();
call_private( $admin, 'render_extensions_panel', array() );
$html = ob_get_clean();
assert_contains_text( 'Books &amp; translations', $html, 'Provider labels render as escaped text.' );
assert_not_contains_text( '<script>', $html, 'Markup is never a registered control.' );
assert_occurrences( 'name="llmf_options[extensions][books][notes]"', $html, 2, 'Each switch has a matching hidden off-value for normal and AJAX submissions.' );
assert_occurrences( 'checked="checked"', $html, 2, 'Both provider defaults appear checked.' );
assert_contains_text( 'llmf-integrations', $html, 'Provider controls use the existing settings layout.' );
assert_true( isset( call_private( $admin, 'settings_nav_items', array() )['llmf-integrations'] ), 'The panel is reachable through navigation.' );
$fields = array( 'books' => array( 'local' => '1', 'notes' => '0', 'unknown' => '1' ), 'unknown' => array( 'bad' => '1' ) );
$payload = array( '_llmf_complete' => 1, 'extensions' => $fields, 'llms_show_language' => 1, 'enabled_markdown' => 1, 'enabled_llms_txt' => 1, 'post_types' => array( 'post' ) );
$candidate = $options->candidate( $payload );
$effective = $candidate->get();
assert_true( $effective['extensions']['books'] === array( 'local' => 1, 'notes' => 0 ) && ! isset( $effective['extensions']['unknown'] ), 'Candidates accept only registered fields and providers.' );
assert_true( $candidate->candidate( array( 'extensions' => array( 'books' => array( 'local' => array( 0 ), 'notes' => 'invalid' ) ) ) )->get()['extensions'] === $effective['extensions'], 'Malformed and missing extension settings preserve previous values.' );
assert_true( $GLOBALS['llmf_test_options'] === $original, 'Loading providers and previewing extension controls never writes options.' );

add_filter( 'llmf_post_language', static function ( $tag, $post, $settings ) { return $post->ID === 80 ? ( $settings['extensions']['books']['local'] ? 'pt_BR' : 'fr' ) : 'de'; }, 10, 3 );
add_filter( 'llmf_markdown_metadata', static function ( $meta, $post, $settings ) {
	$meta['local'] = $settings['extensions']['books']['local'];
	return $meta;
}, 10, 3 );
add_filter( 'llmf_markdown_fallback_html', static function ( $html, $post, $settings ) {
	return $settings['extensions']['books']['local'] ? '<p>Candidate fallback</p>' : '<p>Saved fallback</p>';
}, 10, 3 );
$revision = 1;
$links = array();
add_filter( 'llmf_markdown_link_url', static function ( $url, $post, $settings ) use ( &$links, &$revision ) {
	$links[] = array( $url, $post->ID );
	return $settings['extensions']['books']['local'] ? home_url( '/resolved-' . $revision . '/' ) : $url;
}, 10, 3 );
add_filter( 'llmf_cache_context', static function ( $context, $surface, $post, $settings ) use ( &$revision ) {
	$context['books'] = array( $surface, $post ? $post->ID : 0, $revision );
	return $context;
}, 10, 4 );
$filter = static function ( $allowed, $post, $context, $settings = null ) {
	return $allowed && ( $settings === null || $post->ID !== 81 || $settings['extensions']['books']['local'] );
};
add_filter( 'llmf_can_export_post', $filter, 10, 4 );
assert_true( $candidate->can_export_post( $second, 'llms' ) && ! $options->can_export_post( $second, 'llms' ), 'Eligibility follows the supplied snapshot.' );
assert_true( $options->sanitize_excluded_posts( array( 'post' => array( 81 ) ) ) === array( 'post' => array( 81 ) ), 'Explicit exclusions remain editable independently of derived eligibility.' );
$exporter = new Exporter( $candidate );
assert_contains_text( 'Candidate fallback', $exporter->inspect( $second )['markdown'], 'Fallback HTML uses preview settings.' );
$body = $exporter->inspect( $first )['markdown'];
assert_contains_text( '"language": "pt-BR"', $body, 'Post language tags are normalized for Markdown metadata.' );
assert_contains_text( '"local": 1', $body, 'Metadata receives the unsaved extension value.' );
assert_contains_text( '[Target](https://example.test/resolved-1/)', $body, 'The href filter receives canonical-relative links.' );
assert_true( $links === array( array( 'https://example.test/target/', 80 ) ), 'Fragments and mail links bypass the HTTP filter.' );
assert_contains_text( 'https://example.test/post/example/#section', $body, 'Fragment-only references stay on their original page.' );
assert_contains_text( '"language": "fr"', ( new Exporter( $options ) )->inspect( $first )['markdown'], 'Markdown metadata language is independent from index labels.' );
$html = call_private( $exporter, 'resolved_html_references', array( '<a href="/target/">T</a><img src="/image.jpg">' ) );
assert_contains_text( 'href="https://example.test/resolved-1/"', $html, 'Retained HTML links also use the filter.' );
assert_contains_text( 'src="https://example.test/image.jpg"', $html, 'Image URLs are independent of link transformations.' );
if ( class_exists( 'DOMDocument' ) ) {
	$enhanced = new Exporter( $candidate->candidate( array( 'content_profile' => 'enhanced' ) ) );
	$enhanced->inspect( $first );
	$count = count( $links );
	$table = call_private( $enhanced, 'core_table_to_markdown', array( array( 'innerHTML' => '<table><tr><td><a href="/target/">Target</a></td></tr></table>' ) ) );
	assert_true( count( $links ) === $count + 1 && strpos( $table, 'resolved-1/' ) !== false, 'Simple table hyperlinks are filtered exactly once.' );
}
foreach ( array( '/relative/', 'javascript:example()', 'https://name:password@example.test/', null ) as $unsafe ) {
	$invalid = static function () use ( $unsafe ) { return $unsafe; };
	add_filter( 'llmf_markdown_link_url', $invalid, 20 );
	assert_true( call_private( $exporter, 'link_destination', array( '/target/' ) ) === home_url( '/target/' ), 'Invalid provider URLs preserve the safe original.' );
	remove_filter( 'llmf_markdown_link_url', $invalid, 20 );
}
$template = static function ( $html, $post, $settings ) {
	return $post->ID === 80 && $settings['extensions']['books']['local'] ? '<h2>Public catalog</h2>' : $html;
};
add_filter( 'llmf_markdown_template_html', $template, 10, 3 );
assert_contains_text( 'Public catalog', $exporter->inspect( $first )['markdown'], 'Template provider receives the preview settings for posts with stored content.' );
assert_contains_text( 'Candidate fallback', $exporter->inspect( $second )['markdown'], 'Empty posts continue to use only the fallback provider.' );
assert_true( strpos( ( new Exporter( $options ) )->inspect( $first )['markdown'], 'Public catalog' ) === false, 'An empty result preserves the default converter.' );
$GLOBALS['llmf_test_meta'][80][ Exporter::META_MD_OVERRIDE ] = '[Manual](/target/)';
assert_contains_text( '[Manual](/target/)', $exporter->inspect( $first )['markdown'], 'A manual Markdown body bypasses link conversion.' );
remove_filter( 'llmf_markdown_template_html', $template );
unset( $GLOBALS['llmf_test_meta'][80] );
$_POST = array( Options::OPTION_KEY => $payload, 'post_id' => '80' );
$_REQUEST = array( 'nonce' => 'test-nonce', '_wpnonce' => 'test-nonce' );
list( $compare ) = capture_json_response( array( $admin, 'ajax_compare_modes' ) );
assert_contains_text( 'resolved-1/', $compare['data']['selected']['markdown'], 'AJAX comparison renders unsaved link preferences.' );
assert_contains_text( 'PT-BR · Original', $compare['data']['selected']['root'], 'AJAX comparison renders unsaved language labels.' );
assert_true( $GLOBALS['llmf_test_options'] === $original, 'Comparison never persists candidate fields or generated output.' );
$clean = $admin->sanitize_options( $payload );
list( $result ) = capture_json_response( array( $admin, 'ajax_save_settings' ) );
assert_true( $result['success'] && $clean === $result['data']['options'] && $options->get()['extensions'] === $effective['extensions'], 'Regular and AJAX saves use the same normalized fields.' );
assert_true( $admin->sanitize_options( array( '_llmf_complete' => 1, 'post_types' => array( 'post' ) ) )['llms_show_language'] === 0, 'Full form submissions clear an unchecked language toggle.' );
assert_true( $options->sanitize( array() )['llms_show_language'] === 1, 'Partial settings updates retain the language toggle.' );
$GLOBALS['llmf_test_options']['page_on_front'] = 81;
foreach ( array( 'legacy', 'structured' ) as $mode ) {
	$config = $options->candidate( array( 'llms_index_mode' => $mode, 'llms_pinned_ids' => array( 80 ) ) );
	$root = ( new Llms( $config, false ) )->generated_content();
	assert_contains_text( '[PT-BR · Original]', $root, 'Labels are present on generated items in ' . $mode );
	assert_contains_text( '[DE · Second]', $root, 'Generated Essential labels reflect the page language in ' . $mode );
	assert_contains_text( '[Directory]', $root, 'Manual Essential titles remain unchanged in ' . $mode );
}
$catalog = new Catalog( $config, false );
assert_contains_text( '[PT-BR · Original]', $catalog->document( $catalog->request( array( 'type' => 'post' ) ) ), 'The type catalog labels public links.' );
$generation = $catalog->generation();
assert_true( $llms->regenerate( true ) && $llms->cache_status_from_options( $options->get() ) === 'cached', 'Root generation and admin status share one settings hash.' );
$warm = call_private( $exporter, 'public_markdown_for_post', array( $first ) );
assert_contains_text( 'resolved-1/', $warm, 'Initial cache uses the current provider revision.' );
$revision ++;
assert_true( $llms->cache_status_from_options( $options->get() ) === 'needs_regeneration', 'Root hash includes the provider revision.' );
assert_true( $generation !== $catalog->generation(), 'Cached catalog IDs and jobs change generation with the provider.' );
assert_contains_text( 'resolved-2/', call_private( $exporter, 'public_markdown_for_post', array( $first ) ), 'A provider revision bypasses a warm Markdown cache without editing the source.' );
remove_filter( 'llmf_settings_sections', $provider );
$inactive = $options->sanitize( array( 'extensions' => array( 'books' => array( 'local' => '0' ) ) ) );
assert_true( $inactive['extensions']['books']['local'] === 1, 'Inactive provider data survives other saves and rejects submitted changes.' );
foreach ( array( 'llmf_post_language', 'llmf_markdown_metadata', 'llmf_markdown_fallback_html', 'llmf_markdown_link_url', 'llmf_can_export_post', 'llmf_cache_context' ) as $hook ) {
	remove_all_filters( $hook );
}
assert_true( $options->cache_context( 'markdown', $inactive, $first ) === '', 'Inactive values no longer influence Markdown caches.' );

$canonical = static function ( $url, $post, $settings ) {
	return $post->ID === 80 && ! empty( $settings['llms_show_language'] ) ? 'https://example.test/primary/' : $url;
};
add_filter( 'llmf_post_canonical_url', $canonical, 10, 3 );
$opt = $options->candidate( array( 'llms_show_language' => 1 ) );
$exp = new Exporter( $opt );
$cat = new Catalog( $opt, false );
assert_contains_text( '"url": "https://example.test/primary/"', $exp->inspect( $first )['markdown'], 'Canonical URL in the metadata uses effective settings.' );
assert_contains_text( '<https://example.test/primary/>; rel="canonical"', implode( "\n", call_private( $exp, 'markdown_headers_for_post', array( $first ) ) ), 'HTTP canonical matches Markdown.' );
assert_contains_text( 'https://example.test/primary/', $cat->line( $first ), 'Canonical URL is shared with the structured catalog.' );
assert_contains_text( 'https://example.test/primary/', ( new Llms( $opt, false ) )->generated_content(), 'Canonical URL is shared with the legacy root.' );
assert_contains_text( 'https://example.test/post/example/#section', $exp->inspect( $first )['markdown'], 'Relative links resolve against the source even with a canonical override.' );
remove_filter( 'llmf_post_canonical_url', $canonical );
foreach ( array( '/relative/', "https://bad.test/\nX-Header: test", 'https://example.test/>; rel="canonical"', 'https://user@example.test/', 'javascript:alert(1)', array() ) as $bad ) {
	$invalid_canonical = static function () use ( $bad ) { return $bad; };
	add_filter( 'llmf_post_canonical_url', $invalid_canonical );
	assert_true( get_permalink( $first ) === $opt->canonical_url( $first ), 'Malformed or unsafe canonical falls back to the source URL.' );
	remove_filter( 'llmf_post_canonical_url', $invalid_canonical );
}

$denied = $opt->candidate( array( 'excluded_posts' => array( 'post' => array( 80 ) ) ) );
add_filter( 'llmf_export_denial_reasons', static function ( $reasons, $post, $context, $settings ) {
	return array( '<b>Policy</b>', 'Policy', array(), $context );
}, 10, 4 );
$denied_exporter = new Exporter( $denied );
assert_true( $denied_exporter->inspect( $first )['warnings'] === array( 'not_exportable', 'Policy', 'markdown' ), 'Denial details are plain text and cannot replace the default warning.' );
$diagnostics = new LLMFriendly\Diagnostics( $denied, new Catalog( $denied, false ), $denied_exporter, false );
assert_contains_text( 'Policy', implode( ' ', $diagnostics->post_report( $first )['warnings'] ), 'Per-post diagnostics explain omissions.' );
assert_true( null === call_private( $denied_exporter, 'public_markdown_for_post', array( $first ) ), 'Denial diagnostics do not create a public response.' );
remove_all_filters( 'llmf_export_denial_reasons' );

$dynamic = array( 'blockName' => 'demo/question', 'innerHTML' => '<p>Renderer fallback</p>' );
$figure = '<figure><button><picture><img src="https://example.test/image.png" alt="Flow"></picture></button><figcaption>Overview</figcaption><details><summary>Expand</summary><p>Step one</p><p>Step two</p></details></figure>';
$blocks = array(
	$dynamic,
	array( 'blockName' => 'demo/figure', 'innerHTML' => $figure ),
	array( 'blockName' => 'demo/widget', 'innerHTML' => '<section>Visible<script type="application/json">{"privateState":42}</script><style>.secret {}</style></section>' ),
);
$GLOBALS['llmf_test_parse_blocks_callback'] = static function () use ( &$blocks ) { return $blocks; };
$converter = static function ( $md, $block, $post, $settings ) {
	return 'demo/question' === $block['blockName'] ? '**Question ' . $post->ID . '** ' . $settings['content_profile'] : $md;
};
add_filter( 'llmf_markdown_block', $converter, 10, 4 );
foreach ( array( 'legacy', 'enhanced' ) as $profile ) {
	$rendered = ( new Exporter( $opt->candidate( array( 'content_profile' => $profile ) ) ) )->inspect( $first )['markdown'];
	assert_contains_text( '**Question 80** ' . $profile, $rendered, 'Dynamic block overrides receive the source post and profile.' );
	assert_not_contains_text( 'Renderer fallback', $rendered, 'A handled block is not rendered twice.' );
	assert_contains_text( 'Visible', $rendered, 'Non-script content is retained.' );
	assert_not_contains_text( 'privateState', $rendered, 'JSON scripts stay out of rendered Markdown.' );
	assert_not_contains_text( '.secret', $rendered, 'Styles stay out of rendered Markdown.' );
	if ( class_exists( 'DOMDocument' ) ) {
		assert_contains_text( '![Flow](https://example.test/image.png)', $rendered, 'Responsive figure image survives.' );
		assert_contains_text( 'Overview', $rendered, 'Figure caption survives.' );
		assert_contains_text( "Step one\n\nStep two", $rendered, 'Long figure description is converted.' );
		assert_not_contains_text( 'Expand', $rendered, 'Disclosure controls stay out of the figure description.' );
	}
}
if ( class_exists( 'DOMDocument' ) ) {
	$figure = str_replace( array( '</figcaption><details>', '</details></figure>' ), array( '<details class="description">', '</details></figcaption></figure>' ), $figure );
	$blocks = array( array( 'blockName' => 'demo/figure', 'innerHTML' => $figure ) );
	$nested = $exp->inspect( $first )['markdown'];
	assert_occurrences( 'Step one', $nested, 1, 'A disclosure inside a caption is converted only once.' );
	assert_not_contains_text( 'Expand', $nested, 'The caption does not contain nested controls.' );
	assert_contains_text( 'Overview', $nested, 'The caption is kept alongside the nested description.' );
}
$GLOBALS['llmf_test_meta'][80][ Exporter::META_MD_OVERRIDE ] = 'Manual content';
assert_not_contains_text( 'Question 80', $exp->inspect( $first )['markdown'], 'Manual Markdown takes precedence over registered converters.' );
unset( $GLOBALS['llmf_test_meta'][80] );
remove_filter( 'llmf_markdown_block', $converter );
$blocks = array( array( 'blockName' => 'core/group', 'innerBlocks' => array( $dynamic ), 'innerHTML' => '<p>Renderer fallback</p>' ) );
add_filter( 'llmf_markdown_block', static function ( $markdown, $block ) {
	return $block['blockName'] === 'demo/question' ? '' : $markdown;
}, 10, 2 );
assert_not_contains_text( 'Renderer fallback', $exp->inspect( $first )['markdown'], 'An intentionally empty child does not trigger a group renderer fallback.' );
remove_all_filters( 'llmf_markdown_block' );
unset( $GLOBALS['llmf_test_parse_blocks_callback'] );
