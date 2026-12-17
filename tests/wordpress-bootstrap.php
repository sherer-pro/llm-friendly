<?php
/** Only run fixture writers on a local site with this checkout active. */
if ( PHP_SAPI !== 'cli' || getenv( 'LLMF_TEST_ALLOW_WRITES' ) !== '1' || ! getenv( 'LLMF_WP_ROOT' ) ) {
	fwrite( STDERR, "Set LLMF_WP_ROOT and LLMF_TEST_ALLOW_WRITES=1 for a disposable local site.\n" );
	exit( 2 );
}
require rtrim( getenv( 'LLMF_WP_ROOT' ), '/\\' ) . '/wp-load.php';
$local_hosts = array( 'sherer.loc', 'localhost', '127.0.0.1', '::1', '[::1]' );
foreach ( array( home_url(), site_url(), admin_url() ) as $origin ) {
	if ( ! in_array( wp_parse_url( $origin, PHP_URL_HOST ), $local_hosts, true ) ) {
		fwrite( STDERR, "This runner requires local home, site and admin URLs.\n" );
		exit( 2 );
	}
}
if ( ! defined( 'LLMF_FILE' ) || realpath( LLMF_FILE ) !== realpath( __DIR__ . '/../llm-friendly.php' )
	|| ! class_exists( 'LLMFriendly\Catalog' ) || ! class_exists( 'LLMFriendly\UnavailableMarkdown' ) ) {
	fwrite( STDERR, "Activate this checkout of LLM Friendly first.\n" );
	exit( 2 );
}
