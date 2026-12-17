<?php
/** Optional, database-free comparison. Wall time is descriptive, not a CI threshold. */
use LLMFriendly\Catalog;
use LLMFriendly\Diagnostics;
use LLMFriendly\Exporter;
use LLMFriendly\Options;

if ( PHP_SAPI !== 'cli' ) {
	exit;
}
define( 'LLMF_TEST_BOOTSTRAP_ONLY', true );
require __DIR__ . '/run.php';

$options = new Options();
$catalog = new Catalog( $options, false );
for ( $id = 1; $id <= 201; $id ++ ) {
	$GLOBALS['llmf_test_posts'][ $id ] = new WP_Post( array(
		'ID' => $id, 'post_name' => 'test-' . $id, 'post_title' => 'Post ' . $id,
		'post_content' => '<p>Some content ' . $id . '.</p>',
	) );
}
$checks = 0;
add_filter( 'llmf_can_export_post', static function ( $allowed ) use ( &$checks ) {
	$checks ++;
	return $allowed;
} );
$reference = null;
echo 'PHP ' . PHP_VERSION . " / WordPress stubs, median of 17 samples, 100 candidates\n";
foreach ( array( 0, 500, 5000 ) as $size ) {
	$settings = array_merge( $options->defaults(), array(
		'llms_index_mode' => 'structured',
		'excluded_posts' => $size ? array( 'post' => range( 1001, 1000 + $size ) ) : array(),
	) );
	update_option( Options::OPTION_KEY, $settings );
	$request = $catalog->request( array( 'type' => 'post' ) );
	$catalog->document( $request );
	foreach ( array( false, true ) as $cached ) {
		$samples = array();
		for ( $i = 0; $i < 17; $i ++ ) {
			$GLOBALS['llmf_test_queries'] = array();
			$GLOBALS['llmf_test_option_reads'] = array();
			$checks = 0;
			$start = hrtime( true );
			$body = $catalog->document( $request, $cached );
			$samples[] = ( hrtime( true ) - $start ) / 1000000;
			$reference = $reference ?? $body;
			assert_true( $reference === $body && strpos( $body, 'llmf_after=100' ) !== false, 'Unexpected document or cursor.' );
		}
		sort( $samples );
		printf( "%d exclusions, %s: %.2f ms, %d WP_Query, %d settings reads, %d policy checks, %s\n",
			$size, $cached ? 'cached IDs' : 'fresh', $samples[8], count( $GLOBALS['llmf_test_queries'] ),
			$GLOBALS['llmf_test_option_reads'][ Options::OPTION_KEY ], $checks, substr( hash( 'sha256', $body ), 0, 12 )
		);
	}
}

$settings['content_profile'] = 'enhanced';
$settings['excluded_posts'] = array();
update_option( Options::OPTION_KEY, $settings );
$diagnostics = new Diagnostics( $options, $catalog, new Exporter( $options ), false );
$diagnostics->start();
$parses = 0;
$GLOBALS['llmf_test_parse_blocks_callback'] = static function ( $text ) use ( &$parses ) {
	$parses ++;
	return array( array( 'blockName' => 'core/paragraph', 'innerHTML' => $text ) );
};
$GLOBALS['llmf_test_queries'] = array();
$GLOBALS['llmf_test_option_reads'] = array();
$progress = $diagnostics->batch();
assert_true( $progress['scanned'] === 100, 'Incomplete scan batch.' );
printf( "Coverage: %d parses, %d WP_Query, %d settings reads\n",
	$parses, count( $GLOBALS['llmf_test_queries'] ), $GLOBALS['llmf_test_option_reads'][ Options::OPTION_KEY ]
);
