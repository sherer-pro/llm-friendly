<?php
declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/../' );
}
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}
if ( ! defined( 'LLMF_VERSION' ) ) {
	define( 'LLMF_VERSION', 'test' );
}

$GLOBALS['llmf_test_options'] = array();
$GLOBALS['llmf_test_posts']   = array();
$GLOBALS['llmf_test_meta']    = array();
$GLOBALS['llmf_test_filters'] = array();
$GLOBALS['llmf_test_scheduled_events'] = array();
$GLOBALS['llmf_test_current_user_can'] = true;
$GLOBALS['llmf_test_user_id'] = 0;
$GLOBALS['llmf_test_query_state'] = array(
	'singular'   => false,
	'feed'       => false,
	'preview'    => false,
	'attachment' => false,
	'is_404'     => false,
);
$GLOBALS['llmf_tests_run']    = 0;

if ( ! class_exists( 'WP_Post' ) ) {
	class WP_Post {
		public int $ID = 0;
		public string $post_type = 'post';
		public string $post_status = 'publish';
		public string $post_password = '';
		public string $post_name = '';
		public string $post_title = '';
		public string $post_content = '';
		public string $post_excerpt = '';
		public string $post_modified_gmt = '2026-01-01 00:00:00';
		public string $post_date_gmt = '2026-01-01 00:00:00';
		public int $post_author = 1;
		public int $post_parent = 0;

		public function __construct( array $props = array() ) {
			foreach ( $props as $key => $value ) {
				$this->{$key} = $value;
			}
		}
	}
}

if ( ! class_exists( 'WP_Query' ) ) {
	class WP_Query {
		public array $posts = array();
		public array $args = array();
		public function get( $key ) { return $this->args[ $key ] ?? null; }

		public function __construct( array $args = array() ) {
			$this->args = $args;
			$GLOBALS['llmf_test_queries'][] = $args;
			$post_types = (array) ( $args['post_type'] ?? 'post' );
			$limit     = isset( $args['posts_per_page'] ) ? (int) $args['posts_per_page'] : 10;
			$posts     = array();

			foreach ( $GLOBALS['llmf_test_posts'] as $post ) {
				if ( $post instanceof WP_Post && in_array( $post->post_type, $post_types, true ) && $post->post_status === 'publish' ) {
					if ( isset( $args['post__in'] ) && ! in_array( $post->ID, $args['post__in'], true ) ) { continue; }
					if ( in_array( $post->ID, $args['post__not_in'] ?? array(), true ) ) { continue; }
					if ( isset( $args['has_password'] ) && $args['has_password'] === false && $post->post_password !== '' ) { continue; }
					if ( $post->ID <= ( $args['llmf_catalog_after'] ?? -1 ) ) { continue; }
					if ( isset( $args['post_parent'] ) && $post->post_parent !== $args['post_parent'] ) { continue; }
					if ( isset( $args['s'] ) && stripos( $post->post_title, $args['s'] ) === false ) { continue; }
					if ( isset( $args['tax_query'][0] ) ) {
						$tax = $args['tax_query'][0];
						$terms = array_map( function ( $term ) { return $term->term_id; }, get_the_terms( $post, $tax['taxonomy'] ) ?: array() );
						if ( ! array_intersect( $terms, $tax['terms'] ) ) { continue; }
					}
					$posts[] = $post;
				}
			}

			if ( ( $args['orderby'] ?? '' ) === 'ID' ) { usort( $posts, function ( $a, $b ) { return $a->ID <=> $b->ID; } ); }
			if ( ( $args['orderby'] ?? '' ) === 'post__in' ) { usort( $posts, function ( $a, $b ) use ( $args ) { return array_search( $a->ID, $args['post__in'], true ) <=> array_search( $b->ID, $args['post__in'], true ); } ); }
			if ( is_array( $args['orderby'] ?? null ) && isset( $args['orderby']['modified'] ) ) { usort( $posts, function ( $a, $b ) { return strcmp( $b->post_modified_gmt, $a->post_modified_gmt ) ?: ( $b->ID <=> $a->ID ); } ); }
			apply_filters( 'posts_where', '', $this );
			$this->posts = array_slice( $posts, (int) ( $args['offset'] ?? 0 ), max( 0, $limit ) );
		}
	}
}

if ( ! class_exists( 'LLMF_Test_Json_Response' ) ) {
	class LLMF_Test_Json_Response extends RuntimeException {
		public array $response;
		public int $status;

		public function __construct( array $response, int $status = 200 ) {
			parent::__construct( 'JSON response intercepted.' );
			$this->response = $response;
			$this->status   = $status;
		}
	}
}

function __( $text, $domain = null ) { return $text; }
function _n( $single, $plural, $number, $domain = null ) { return (int) $number === 1 ? $single : $plural; }
function esc_html__( $text, $domain = null ) { return $text; }
function esc_attr__( $text, $domain = null ) { return $text; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
function esc_attr( $text ) { return esc_html( $text ); }
function esc_url( $url, $protocols = null ) { return esc_attr( $url ); }
function esc_textarea( $text ) { return esc_html( $text ); }
function checked( $checked, $current = true, $echo = true ) { return $checked == $current ? ' checked="checked"' : ''; }
function selected( $selected, $current = true, $echo = true ) { return $selected == $current ? ' selected="selected"' : ''; }
function is_admin() { return false; }
function is_singular() { return ! empty( $GLOBALS['llmf_test_query_state']['singular'] ); }
function is_feed() { return ! empty( $GLOBALS['llmf_test_query_state']['feed'] ); }
function is_preview() { return ! empty( $GLOBALS['llmf_test_query_state']['preview'] ); }
function is_attachment() { return ! empty( $GLOBALS['llmf_test_query_state']['attachment'] ); }
function is_404() { return ! empty( $GLOBALS['llmf_test_query_state']['is_404'] ); }
function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) { return true; }
function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['llmf_test_filters'][ $hook ][] = $callback;
	return true;
}
function remove_filter( $hook, $callback, $priority = 10 ) {
	foreach ( $GLOBALS['llmf_test_filters'][ $hook ] ?? array() as $key => $value ) {
		if ( $value === $callback ) { unset( $GLOBALS['llmf_test_filters'][ $hook ][ $key ] ); }
	}
	return true;
}
function apply_filters( $hook, $value, ...$args ) {
	if ( empty( $GLOBALS['llmf_test_filters'][ $hook ] ) ) {
		return $value;
	}
	foreach ( $GLOBALS['llmf_test_filters'][ $hook ] as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}
function remove_all_filters( $hook = null ) {
	if ( $hook === null ) {
		$GLOBALS['llmf_test_filters'] = array();
		return true;
	}
	unset( $GLOBALS['llmf_test_filters'][ $hook ] );
	return true;
}
function wp_unslash( $value ) {
	if ( is_array( $value ) ) {
		return array_map( 'wp_unslash', $value );
	}

	return is_string( $value ) ? stripslashes( $value ) : $value;
}
function wp_kses_post( $value ) { return (string) $value; }
function wp_kses( $value, $allowed_html = array() ) { return (string) $value; }
function wp_strip_all_tags( $text, $remove_breaks = false ) { return strip_tags( (string) $text ); }
function sanitize_text_field( $value ) { return trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $value ) ) ); }
function sanitize_key( $key ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $key ) ); }
function current_user_can( $capability, ...$args ) { return ! empty( $GLOBALS['llmf_test_current_user_can'] ); }
function get_current_user_id() { return $GLOBALS['llmf_test_user_id']; }
function wp_set_current_user( $id ) { $GLOBALS['llmf_test_user_id'] = (int) $id; }
function register_post_meta( $type, $key, $args ) { $GLOBALS['llmf_test_registered_meta'][ $type ][ $key ] = $args; return true; }
function add_rewrite_rule( $regex, $query, $after = 'bottom' ) {}
function wp_json_encode( $value, $flags = 0, $depth = 512 ) { return json_encode( $value, $flags ); }
function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' ); }
function get_posts( $args ) { return ( new WP_Query( $args ) )->posts; }
function wp_create_nonce( $action = -1 ) { return 'test-nonce'; }
function wp_verify_nonce( $nonce, $action = -1 ) { return $nonce === 'test-nonce'; }
function check_ajax_referer( $action = -1, $query_arg = false, $stop = true ) {
	$key   = $query_arg ? (string) $query_arg : '_ajax_nonce';
	$nonce = isset( $_REQUEST[ $key ] ) ? (string) $_REQUEST[ $key ] : '';

	if ( wp_verify_nonce( $nonce, $action ) ) {
		return 1;
	}

	if ( $stop ) {
		throw new LLMF_Test_Json_Response(
			array(
				'success' => false,
				'data'    => array( 'message' => 'Invalid nonce.' ),
			),
			403
		);
	}

	return false;
}
function wp_send_json_success( $data = null, $status_code = null, $flags = 0 ) {
	throw new LLMF_Test_Json_Response(
		array(
			'success' => true,
			'data'    => $data,
		),
		$status_code ? (int) $status_code : 200
	);
}
function wp_send_json_error( $data = null, $status_code = null, $flags = 0 ) {
	throw new LLMF_Test_Json_Response(
		array(
			'success' => false,
			'data'    => $data,
		),
		$status_code ? (int) $status_code : 200
	);
}
function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $display = true ) {
	$html = '<input type="hidden" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="test-nonce" />';
	if ( $display ) {
		echo $html;
	}
	return $html;
}
function register_setting( $option_group, $option_name, $args = array() ) { return true; }
function add_settings_error( $setting, $code, $message, $type = 'error' ) { $GLOBALS['llmf_test_settings_errors'][] = $message; }
function add_query_arg( $args, $url ) { return $url . '?' . http_build_query( $args ); }
function add_settings_section( $id, $title, $callback, $page ) {
	$GLOBALS['wp_settings_sections'][ $page ][ $id ] = array(
		'id'       => $id,
		'title'    => $title,
		'callback' => $callback,
	);
}
function add_settings_field( $id, $title, $callback, $page, $section = 'default', $args = array() ) {
	$GLOBALS['wp_settings_fields'][ $page ][ $section ][ $id ] = array(
		'id'       => $id,
		'title'    => $title,
		'callback' => $callback,
		'args'     => $args,
	);
}
function settings_fields( $option_group ) {
	echo '<input type="hidden" name="option_page" value="' . esc_attr( $option_group ) . '" />';
	echo '<input type="hidden" name="action" value="update" />';
	wp_nonce_field( $option_group . '-options' );
}
function do_settings_fields( $page, $section ) {
	if ( empty( $GLOBALS['wp_settings_fields'][ $page ][ $section ] ) ) {
		return;
	}
	foreach ( $GLOBALS['wp_settings_fields'][ $page ][ $section ] as $field ) {
		$title = (string) $field['title'];
		if ( ! empty( $field['args']['label_for'] ) ) {
			$title = '<label for="' . esc_attr( (string) $field['args']['label_for'] ) . '">' . $title . '</label>';
		}
		echo '<tr><th scope="row">' . $title . '</th><td>';
		call_user_func( $field['callback'] );
		echo '</td></tr>';
	}
}
function submit_button( $text = null, $type = 'primary', $name = 'submit', $wrap = true, $other_attributes = null ) {
	$attrs = '';
	$id    = $name;
	if ( is_array( $other_attributes ) ) {
		if ( isset( $other_attributes['id'] ) ) {
			$id = (string) $other_attributes['id'];
		}
		foreach ( $other_attributes as $key => $value ) {
			if ( $key === 'id' ) {
				continue;
			}
			$attrs .= ' ' . esc_attr( (string) $key ) . '="' . esc_attr( (string) $value ) . '"';
		}
	}
	$button = '<input type="submit" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" class="button button-' . esc_attr( $type ) . '" value="' . esc_attr( (string) $text ) . '"' . $attrs . ' />';
	echo $wrap ? '<p class="submit">' . $button . '</p>' : $button;
}
function wp_trim_words( $text, $num_words = 55, $more = null ) {
	$words = preg_split( '/\s+/', trim( (string) $text ) );
	if ( ! is_array( $words ) || count( $words ) <= $num_words ) {
		return trim( (string) $text );
	}
	return implode( ' ', array_slice( $words, 0, $num_words ) ) . ( $more === null ? '...' : $more );
}
function esc_url_raw( $url, $protocols = null ) {
	$url = trim( (string) $url );
	if ( $url === '' || preg_match( '/[\r\n]/', $url ) ) {
		return '';
	}
	return $url;
}
function home_url( $path = '' ) {
	return apply_filters( 'home_url', 'https://example.test' . ( $path !== '' && $path[0] === '/' ? $path : '/' . ltrim( (string) $path, '/' ) ), $path );
}
function get_feed_link() { return 'https://example.test/feed/'; }
function get_bloginfo( $show = '' ) {
	if ( $show === 'name' ) {
		return 'Test Site';
	}
	if ( $show === 'description' ) {
		return 'Test description';
	}
	if ( $show === 'language' ) {
		return 'en-US';
	}
	if ( $show === 'version' ) {
		return '6.5';
	}
	return '';
}
function get_option( $key, $default = false ) {
	if ( isset( $GLOBALS['llmf_test_option_reads'] ) ) {
		$GLOBALS['llmf_test_option_reads'][ $key ] = ( $GLOBALS['llmf_test_option_reads'][ $key ] ?? 0 ) + 1;
	}
	return array_key_exists( $key, $GLOBALS['llmf_test_options'] ) ? $GLOBALS['llmf_test_options'][ $key ] : $default;
}
function get_stylesheet() { return get_option( 'stylesheet', 'test-theme' ); }
function get_template() { return get_option( 'template', 'test-theme' ); }
function is_multisite() { return get_option( 'test_multisite', false ); }
function get_site_option( $key, $default = false ) { return get_option( 'site_' . $key, $default ); }
function update_option( $key, $value, $autoload = null ) {
	if ( ! empty( $GLOBALS['llmf_test_failed_options'][ $key ] ) ) { return false; }
	$GLOBALS['llmf_test_options'][ $key ] = apply_filters( 'sanitize_option_' . $key, $value );
	return true;
}
function add_option( $key, $value, $deprecated = '', $autoload = null ) {
	if ( array_key_exists( $key, $GLOBALS['llmf_test_options'] ) ) { return false; }
	$GLOBALS['llmf_test_options'][ $key ] = $value;
	return true;
}
function set_transient( $key, $value, $expiration = 0 ) { $GLOBALS['llmf_test_options'][ 'transient_' . $key ] = $value; return true; }
function get_transient( $key ) { return $GLOBALS['llmf_test_options'][ 'transient_' . $key ] ?? false; }
function delete_transient( $key ) { unset( $GLOBALS['llmf_test_options'][ 'transient_' . $key ] ); return true; }
function wp_next_scheduled( $hook ) { return isset( $GLOBALS['llmf_test_scheduled_events'][ $hook ] ) ? $GLOBALS['llmf_test_scheduled_events'][ $hook ] : false; }
function wp_schedule_single_event( $timestamp, $hook, $args = array() ) { $GLOBALS['llmf_test_scheduled_events'][ $hook ] = (int) $timestamp; return true; }
function post_type_exists( $post_type ) { return in_array( $post_type, array( 'post', 'page', 'attachment', 'private_type', 'public_hidden' ), true ); }
function get_post_type_object( $post_type ) {
	if ( ! post_type_exists( $post_type ) ) {
		return null;
	}
	$obj               = new stdClass();
	$obj->public       = $post_type !== 'private_type';
	$obj->publicly_queryable = ! in_array( $post_type, array( 'page', 'private_type', 'public_hidden' ), true );
	$obj->hierarchical = $post_type === 'page';
	$obj->labels       = (object) array( 'name' => $post_type === 'page' ? 'Pages' : 'Posts' );
	return $obj;
}
function get_post_types( $args = array(), $output = 'names' ) {
	$types = array();
	foreach ( array( 'post', 'page', 'attachment', 'private_type', 'public_hidden' ) as $type ) {
		$obj = get_post_type_object( $type );
		if ( ! $obj ) {
			continue;
		}
		if ( isset( $args['public'] ) && (bool) $args['public'] !== (bool) $obj->public ) {
			continue;
		}
		$types[ $type ] = $output === 'objects' ? $obj : $type;
	}
	return $types;
}
function get_post( $post_id ) { return $post_id instanceof WP_Post ? $post_id : ( $GLOBALS['llmf_test_posts'][ (int) $post_id ] ?? null ); }
function get_the_title( $post = null ) {
	if ( $post instanceof WP_Post ) {
		return apply_filters( 'the_title', $post->post_title, $post->ID );
	}
	$post = get_post( (int) $post );
	return $post instanceof WP_Post ? $post->post_title : '';
}
function get_permalink( $post ) {
	if ( $post instanceof WP_Post ) {
		return apply_filters( 'post_link', 'https://example.test/' . ( $post->post_type === 'page' ? '' : 'post/' ) . $post->post_name . '/', $post );
	}
	return 'https://example.test/';
}
function get_the_date( $format, $post = null ) { return '2026-01-01'; }
function get_the_modified_date( $format, $post = null ) { return '2026-01-02'; }
function get_the_author_meta( $field, $user_id ) { return 'Author Name'; }
function get_page_uri( $post ) { return $post instanceof WP_Post ? $post->post_name : ''; }
function post_password_required( $post = null ) { return false; }
function get_post_meta( $post_id, $key = '', $single = false ) {
	if ( isset( $GLOBALS['llmf_test_meta_reads'] ) ) { $GLOBALS['llmf_test_meta_reads'] ++; }
	$meta = $GLOBALS['llmf_test_meta'][ (int) $post_id ][ $key ] ?? '';
	return $single ? $meta : array( $meta );
}
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function wp_is_post_revision( $post_id ) { return false; }
function wp_is_post_autosave( $post_id ) { return false; }
function parse_blocks( $content ) {
	if ( isset( $GLOBALS['llmf_test_parse_blocks_callback'] ) ) { return $GLOBALS['llmf_test_parse_blocks_callback']( $content ); }
	return $GLOBALS['llmf_test_parsed_blocks'] ?? array();
}
function render_block( $block ) {
	if ( isset( $GLOBALS['llmf_test_render_block'] ) ) {
		return call_user_func( $GLOBALS['llmf_test_render_block'], $block );
	}
	return $block['innerHTML'] ?? '';
}

require_once __DIR__ . '/mechanics-stubs.php';
require_once __DIR__ . '/../inc/Markdown.php';
require_once __DIR__ . '/../inc/Options.php';
require_once __DIR__ . '/../inc/Response.php';
require_once __DIR__ . '/../inc/Content.php';
require_once __DIR__ . '/../inc/Lease.php';
require_once __DIR__ . '/../inc/Catalog.php';
require_once __DIR__ . '/../inc/Exporter.php';
require_once __DIR__ . '/../inc/Llms.php';
require_once __DIR__ . '/../inc/Rewrites.php';
require_once __DIR__ . '/../inc/Diagnostics.php';
require_once __DIR__ . '/../inc/Settings.php';
require_once __DIR__ . '/../inc/Admin.php';
require_once __DIR__ . '/../inc/UnavailableMarkdown.php';
require_once __DIR__ . '/../inc/Plugin.php';

use LLMFriendly\Admin;
use LLMFriendly\Exporter;
use LLMFriendly\Llms;
use LLMFriendly\Markdown;
use LLMFriendly\Options;
use LLMFriendly\Plugin;

function assert_true( bool $condition, string $message ): void {
	$GLOBALS['llmf_tests_run'] ++;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function assert_contains_text( string $needle, string $haystack, string $message ): void {
	assert_true( strpos( $haystack, $needle ) !== false, $message . ' Missing: ' . $needle );
}

function assert_not_contains_text( string $needle, string $haystack, string $message ): void {
	assert_true( strpos( $haystack, $needle ) === false, $message . ' Unexpected: ' . $needle );
}

function assert_occurrences( string $needle, string $haystack, int $expected, string $message ): void {
	assert_true( substr_count( $haystack, $needle ) === $expected, $message . ' Expected ' . $expected . ' occurrences of: ' . $needle );
}

function call_private( object $object, string $method, array $args = array() ) {
	$ref = new ReflectionMethod( $object, $method );
	$ref->setAccessible( true );
	return $ref->invokeArgs( $object, $args );
}

function capture_json_response( callable $callback ): array {
	try {
		$callback();
	} catch ( LLMF_Test_Json_Response $response ) {
		return array( $response->response, $response->status );
	}

	throw new RuntimeException( 'Expected a JSON response.' );
}

if ( defined( 'LLMF_TEST_BOOTSTRAP_ONLY' ) && LLMF_TEST_BOOTSTRAP_ONLY ) {
	return;
}

$options = new Options();
$GLOBALS['llmf_test_options'][ Options::OPTION_KEY ] = $options->defaults();
$GLOBALS['llmf_test_options']['page_on_front'] = 10;
$GLOBALS['llmf_test_options']['page_for_posts'] = 11;
$GLOBALS['llmf_test_options']['wp_page_for_privacy_policy'] = 12;
$GLOBALS['llmf_test_posts'][10] = new WP_Post( array( 'ID' => 10, 'post_type' => 'page', 'post_name' => 'front', 'post_title' => 'Front Page' ) );
$GLOBALS['llmf_test_posts'][11] = new WP_Post( array( 'ID' => 11, 'post_type' => 'page', 'post_name' => 'blog', 'post_title' => 'Blog' ) );
$GLOBALS['llmf_test_posts'][12] = new WP_Post( array( 'ID' => 12, 'post_type' => 'page', 'post_name' => 'privacy', 'post_title' => 'Privacy' ) );

assert_true( Markdown::url_destination( 'javascript:alert(1)' ) === '', 'Unsafe URL protocols are rejected.' );
assert_true( Markdown::link_text( 'A [B]' ) === 'A \[B\]', 'Markdown link labels are escaped.' );
assert_true( Markdown::url_destination( '//evil.test/x' ) === '', 'Protocol-relative URLs are rejected.' );
assert_true( Markdown::url_destination( "https://example.test/a\r\nX-Test: bad" ) === '', 'URLs with control characters are rejected.' );
assert_true( $options->sanitize_sitemap_url( 'https://evil.test/sitemap.xml' ) === '/sitemap.xml', 'External sitemap URLs are rejected by default.' );
assert_true( $options->sanitize_sitemap_url( '//evil.test/sitemap.xml' ) === '/sitemap.xml', 'Protocol-relative sitemap URLs are rejected.' );
assert_true( $options->sanitize_sitemap_url( "/sitemap.xml\r\nBad: yes" ) === '/sitemap.xml', 'Sitemap URLs with control characters fall back to default.' );
assert_true( $options->absolute_http_url( '/docs' ) === 'https://example.test/docs', 'Site-relative URLs are normalized to absolute HTTP URLs.' );
assert_true( $options->sanitize_sitemap_url( 'https://test-user:test-only@example.test/sitemap.xml' ) === '/sitemap.xml', 'Sitemap URLs cannot publish credentials.' );
assert_true( Markdown::url_destination( 'https://test-user:test-only@example.test/docs' ) === '', 'Shared URL formatting rejects userinfo.' );
add_filter( 'llmf_allow_external_sitemap_url', function () { return true; } );
assert_true( $options->sanitize_sitemap_url( 'https://test-user:test-only@external.test/sitemap.xml' ) === '/sitemap.xml', 'External sitemap opt-in cannot permit userinfo.' );
assert_true( $options->sanitize_sitemap_url( 'https://external.test/sitemap.xml' ) === 'https://external.test/sitemap.xml', 'External sitemap opt-in still permits a safe URL.' );
remove_all_filters( 'llmf_allow_external_sitemap_url' );

assert_true( $options->is_exportable_post_type( 'post' ), 'Public queryable posts are exportable.' );
assert_true( $options->is_exportable_post_type( 'page' ), 'Built-in pages are exportable even though they are not publicly queryable.' );
assert_true( ! $options->is_exportable_post_type( 'attachment' ), 'Attachments are never exportable.' );
assert_true( ! $options->is_exportable_post_type( 'private_type' ), 'Non-public post types are not exportable.' );
assert_true( ! $options->is_exportable_post_type( 'public_hidden' ), 'Public but non-queryable post types are not exportable by default.' );
add_filter(
	'llmf_exportable_post_type',
	function ( $eligible, $post_type, $obj ) {
		return $post_type === 'public_hidden' ? true : $eligible;
	}
);
assert_true( $options->is_exportable_post_type( 'public_hidden' ), 'The exportable post type filter can opt in public edge-case types.' );
remove_all_filters( 'llmf_exportable_post_type' );

$clean = $options->sanitize(
	array(
		'enabled_markdown'            => 1,
		'enabled_llms_txt'            => 1,
		'enabled_content_negotiation' => 1,
		'md_send_noindex'             => 1,
		'post_types'                  => array( 'post', 'page' ),
		'llms_custom_markdown'        => "# Bad Heading\n\nSetext heading\n---\n\nHelpful note\n\n```\n# kept in code\n```",
		'llms_essential_links'        => "Docs | /docs | Key documentation\nBad | javascript:alert(1)",
		'llms_recent_limit'           => 5,
		'sitemap_url'                 => '/sitemap.xml',
	)
);

assert_true( $options->defaults()['enabled_content_negotiation'] === 0, 'Content negotiation is disabled by default.' );
assert_true( $clean['enabled_content_negotiation'] === 1, 'Content negotiation is sanitized as a boolean option.' );

assert_not_contains_text( '# Bad Heading', $clean['llms_custom_markdown'], 'Custom llms.txt Markdown cannot keep ATX headings.' );
assert_not_contains_text( "Setext heading\n---", $clean['llms_custom_markdown'], 'Custom llms.txt Markdown cannot keep setext headings.' );
assert_contains_text( 'Bad Heading', $clean['llms_custom_markdown'], 'Custom heading text is preserved as plain text.' );
assert_contains_text( '# kept in code', $clean['llms_custom_markdown'], 'Headings inside code fences are preserved.' );
assert_contains_text( 'Docs | /docs | Key documentation', $clean['llms_essential_links'], 'Valid essential link is preserved.' );
assert_not_contains_text( 'javascript:', $clean['llms_essential_links'], 'Unsafe essential link is rejected.' );

add_filter(
	'llmf_llms_description_max_length',
	function ( $value ) {
		return 0;
	}
);
assert_true( strlen( $options->sanitize_llms_description( str_repeat( 'a', 600 ) ) ) === 500, 'Invalid description length filter falls back to the default.' );
remove_all_filters( 'llmf_llms_description_max_length' );

add_filter(
	'llmf_llms_description_max_length',
	function ( $value ) {
		return 100000;
	}
);
assert_true( strlen( $options->sanitize_llms_description( str_repeat( 'b', 2500 ) ) ) === 2000, 'Excessive description length filter is capped.' );
remove_all_filters( 'llmf_llms_description_max_length' );

add_filter(
	'llmf_markdown_override_max_length',
	function ( $value ) {
		return 3;
	}
);
assert_true( $options->sanitize_markdown_override( 'abcdef' ) === 'abc', 'Markdown override length filters still allow lower site-specific caps.' );
remove_all_filters( 'llmf_markdown_override_max_length' );

$GLOBALS['llmf_test_options'][ Options::OPTION_KEY ] = array_merge( $options->defaults(), $clean );

$llms = new Llms( $options );

$GLOBALS['wp_settings_sections'] = array();
$GLOBALS['wp_settings_fields']   = array();
$admin = new Admin( $options, $llms );
$admin->admin_init();
ob_start();
$admin->render_page();
$admin_html = (string) ob_get_clean();
assert_contains_text( 'class="wrap llmf-settings-page"', $admin_html, 'Settings page uses the scoped layout wrapper.' );
assert_contains_text( 'class="llmf-settings-shell"', $admin_html, 'Settings page renders the modern app shell.' );
assert_contains_text( 'class="llmf-settings-nav"', $admin_html, 'Settings page renders section navigation.' );
assert_contains_text( 'class="llmf-select-section"', $admin_html, 'Narrow layouts offer direct navigation.' );
assert_contains_text( 'id="llmf-overview"', $admin_html, 'Settings page renders the overview panel.' );
assert_contains_text( 'id="llmf-markdown"', $admin_html, 'Settings page renders the Markdown exports panel.' );
assert_contains_text( 'id="llmf-scope"', $admin_html, 'Settings page renders the content scope panel.' );
assert_contains_text( 'id="llmf-exclusions"', $admin_html, 'Exclusions are rendered as a panel.' );
assert_contains_text( 'id="llmf-llms"', $admin_html, 'llms.txt settings are rendered as a panel.' );
assert_contains_text( 'id="llmf-maintenance"', $admin_html, 'Maintenance actions are rendered as a separate panel.' );
assert_not_contains_text( 'form-table', $admin_html, 'Modern settings page does not render the table-first form layout.' );
assert_contains_text( 'for="llmf-base-path"', $admin_html, 'Settings API label_for is wired for the base path field.' );
assert_contains_text( 'id="llmf-base-path"', $admin_html, 'Base path field has a stable id.' );
assert_contains_text( 'aria-describedby="llmf-base-path-description"', $admin_html, 'Base path field references its description.' );
assert_contains_text( 'class="llmf-field llmf-field--full"', $admin_html, 'Self-labeled switch fields span the full panel width.' );
assert_contains_text( 'aria-describedby="llmf-enabled-markdown-description"', $admin_html, 'Switch fields keep accessible description references.' );
assert_contains_text( 'class="description llmf-switch-field__description" id="llmf-enabled-markdown-description"', $admin_html, 'Switch descriptions render inside the switch copy column.' );
assert_contains_text( 'name="llmf_options[enabled_content_negotiation]"', $admin_html, 'Content negotiation has a stable settings control.' );
assert_contains_text( 'Vary: Accept', $admin_html, 'Content negotiation warns administrators about cache variation.' );
assert_contains_text( 'ChatGPT-User: user-requested access', $admin_html, 'Crawler guidance covers user-requested ChatGPT access.' );
assert_not_contains_text( 'User-agent: ChatGPT-User', $admin_html, 'ChatGPT-User guidance does not suggest a robots.txt rule.' );
assert_contains_text( 'llms.txt and Markdown exports do not grant usage rights.', $admin_html, 'Crawler guidance separates discovery from usage rights.' );
assert_contains_text( 'name="llmf_options[base_path]"', $admin_html, 'Existing option name is preserved for base path.' );
assert_contains_text( 'name="llmf_options[post_types][]"', $admin_html, 'Existing option name is preserved for post types.' );
assert_contains_text( 'name="llmf_options[llms_regen_mode]"', $admin_html, 'Existing option name is preserved for regeneration mode.' );
assert_contains_text( 'class="llmf-segmented"', $admin_html, 'Regeneration mode uses a segmented native radio control.' );
assert_contains_text( 'class="llmf-post-type-grid"', $admin_html, 'Post types are rendered as selectable cards.' );
assert_contains_text( 'value="page"', $admin_html, 'Built-in pages are available in the content scope picker.' );
assert_contains_text( 'id="llmf-search-post-results"', $admin_html, 'Exclusion search has a controlled results region.' );
assert_contains_text( 'role="searchbox" aria-controls="llmf-search-post-results"', $admin_html, 'Exclusion search controls a group of real buttons.' );
assert_not_contains_text( 'aria-autocomplete="list"', $admin_html, 'Search does not promise a listbox while offering buttons.' );
assert_contains_text( 'role="status" aria-live="polite"', $admin_html, 'Exclusion search status is announced to screen readers.' );
assert_contains_text( 'data-llmf-state role="status"', $admin_html, 'Exclusions share a live status with automatic saves.' );
assert_contains_text( 'class="button button-secondary llmf-excluded-posts__clear"', $admin_html, 'Exclusion cards include clear-this-type controls.' );
assert_contains_text( 'id="llmf-preview"', $admin_html, 'Generated llms.txt preview is rendered.' );
assert_contains_text( 'data-llmf-preview-load', $admin_html, 'Preview has a load/refresh control.' );
assert_contains_text( 'data-llmf-preview-copy disabled="disabled"', $admin_html, 'Preview copy button starts disabled.' );
assert_contains_text( 'data-llmf-preview-dirty hidden', $admin_html, 'Preview warns when form changes are unsaved.' );
assert_contains_text( 'data-llmf-save-bar hidden', $admin_html, 'Save status is activated by JS.' );
assert_contains_text( 'data-llmf-undo hidden', $admin_html, 'Page-scoped undo starts unavailable.' );
assert_occurrences( 'name="llmf_save_settings"', $admin_html, 1, 'One fallback submit remains outside the automatic workflow.' );
assert_occurrences( 'name="llmf_options[_llmf_revision]"', $admin_html, 1, 'The form sends the exact version it displayed.' );
assert_true( strpos( $admin_html, 'name="llmf_options[_llmf_end]"' ) > strpos( $admin_html, 'name="llmf_options[site_author_override]"' ), 'Completeness marker follows the last metadata fields.' );
assert_contains_text( 'name="llmf_regenerate_nonce"', $admin_html, 'Maintenance form uses a unique nonce field name.' );
assert_contains_text( 'id="llmf-regenerate-submit"', $admin_html, 'Maintenance submit button has a unique id.' );
assert_not_contains_text( 'id="submit"', $admin_html, 'Settings page does not emit duplicate submit ids.' );
assert_occurrences( 'id="_wpnonce"', $admin_html, 1, 'Only the settings form uses the default WordPress nonce id.' );

$preview_publication = array( 'content' => 'cached-before-preview', 'settings_hash' => 'stale-settings-hash' );
update_option( Llms::PUBLICATION_KEY, $preview_publication, false );
$before_preview = $GLOBALS['llmf_test_options'];
$preview        = $llms->preview();
$after_preview  = $GLOBALS['llmf_test_options'];
assert_true( $after_preview === $before_preview, 'Llms preview does not update cached option fields.' );
assert_true( isset( $preview['enabled'] ) && $preview['enabled'] === true, 'Llms preview reports enabled state.' );
assert_true( isset( $preview['url'] ) && $preview['url'] === 'https://example.test/llms.txt', 'Llms preview returns the public URL.' );
assert_contains_text( '# Test Site', (string) $preview['content'], 'Llms preview returns generated content.' );
assert_true( isset( $preview['contentHash'] ) && (string) $preview['contentHash'] !== '', 'Llms preview returns a content hash.' );
assert_true( isset( $preview['cacheStatus'] ) && $preview['cacheStatus'] === 'needs_regeneration', 'Llms preview detects stale cache state.' );
assert_true( isset( $preview['truncated'] ) && $preview['truncated'] === false, 'Llms preview reports truncation state.' );

$_REQUEST = array( 'nonce' => 'bad-nonce' );
list( $json, $status ) = capture_json_response(
	function () use ( $admin ) {
		$admin->ajax_preview_llms();
	}
);
assert_true( $status === 403 && $json['success'] === false, 'Preview AJAX rejects invalid nonces.' );

$GLOBALS['llmf_test_current_user_can'] = false;
$_REQUEST = array( 'nonce' => 'test-nonce' );
list( $json, $status ) = capture_json_response(
	function () use ( $admin ) {
		$admin->ajax_preview_llms();
	}
);
$GLOBALS['llmf_test_current_user_can'] = true;
assert_true( $status === 403 && $json['success'] === false, 'Preview AJAX rejects insufficient capabilities.' );

$_REQUEST = array( 'nonce' => 'test-nonce' );
list( $json, $status ) = capture_json_response(
	function () use ( $admin ) {
		$admin->ajax_preview_llms();
	}
);
$_REQUEST = array();
assert_true( $status === 200 && $json['success'] === true, 'Preview AJAX returns a successful JSON response.' );
assert_true( isset( $json['data']['enabled'], $json['data']['url'], $json['data']['content'], $json['data']['contentHash'], $json['data']['generatedAt'], $json['data']['cacheStatus'], $json['data']['truncated'] ), 'Preview AJAX success shape is stable.' );

$_POST    = array( Options::OPTION_KEY => array( 'base_path' => 'async' ) );
$_REQUEST = array( '_wpnonce' => 'bad-nonce' );
list( $json, $status ) = capture_json_response(
	function () use ( $admin ) {
		$admin->ajax_save_settings();
	}
);
assert_true( $status === 403 && $json['success'] === false, 'Save AJAX rejects invalid nonces.' );

$GLOBALS['llmf_test_current_user_can'] = false;
$_POST    = array( Options::OPTION_KEY => array( 'base_path' => 'async' ) );
$_REQUEST = array( '_wpnonce' => 'test-nonce' );
list( $json, $status ) = capture_json_response(
	function () use ( $admin ) {
		$admin->ajax_save_settings();
	}
);
$GLOBALS['llmf_test_current_user_can'] = true;
assert_true( $status === 403 && $json['success'] === false, 'Save AJAX rejects insufficient capabilities.' );

$GLOBALS['llmf_test_options'][ Options::OPTION_KEY ] = $options->defaults();
unset( $GLOBALS['llmf_test_options']['transient_llmf_flush_rewrite_rules'] );
$_POST = array(
	Options::OPTION_KEY => array(
		'enabled_llms_txt'            => '1',
		'enabled_content_negotiation' => '1',
		'base_path'                   => ' /Async Docs/ ',
		'post_types'                  => array( 'page', 'attachment', 'post', 'page' ),
		'llms_send_noindex'           => '1',
		'md_send_noindex'             => '1',
		'llms_regen_mode'             => 'manual',
		'llms_recent_limit'           => '500',
		'sitemap_url'                 => 'https://evil.test/sitemap.xml',
		'llms_custom_markdown'        => '# Saved heading',
		'llms_essential_links'        => 'Docs | /docs | Notes',
		'llms_show_excerpt'           => '1',
		'excluded_posts'              => array(
			'page'       => array( '10', '10', '999' ),
			'attachment' => array( '10' ),
		),
	),
);
$_REQUEST = array( '_wpnonce' => 'test-nonce' );
list( $json, $status ) = capture_json_response(
	function () use ( $admin ) {
		$admin->ajax_save_settings();
	}
);
$_POST    = array();
$_REQUEST = array();
$saved    = get_option( Options::OPTION_KEY, array() );
assert_true( $status === 200 && $json['success'] === true, 'Save AJAX returns a successful JSON response.' );
assert_true( isset( $json['data']['message'], $json['data']['options'] ) && is_array( $json['data']['options'] ), 'Save AJAX success shape is stable.' );
assert_true( isset( $saved['base_path'] ) && $saved['base_path'] === 'async-docs', 'Save AJAX applies base path sanitization.' );
assert_true( isset( $saved['enabled_markdown'] ) && $saved['enabled_markdown'] === 0, 'Save AJAX stores unchecked booleans as disabled.' );
assert_true( isset( $saved['enabled_llms_txt'] ) && $saved['enabled_llms_txt'] === 1, 'Save AJAX stores checked booleans as enabled.' );
assert_true( isset( $saved['enabled_content_negotiation'] ) && $saved['enabled_content_negotiation'] === 1, 'Save AJAX stores content negotiation as enabled.' );
assert_true( isset( $saved['post_types'] ) && $saved['post_types'] === array( 'page', 'post' ), 'Save AJAX sanitizes selected post types.' );
assert_true( isset( $saved['excluded_posts']['page'] ) && $saved['excluded_posts']['page'] === array( 10 ), 'Save AJAX sanitizes exclusions.' );
assert_true( isset( $saved['llms_recent_limit'] ) && $saved['llms_recent_limit'] === 200, 'Save AJAX reuses numeric bounds sanitization.' );
assert_true( isset( $saved['sitemap_url'] ) && $saved['sitemap_url'] === '/sitemap.xml', 'Save AJAX reuses sitemap sanitization.' );
assert_true( (bool) get_transient( 'llmf_flush_rewrite_rules' ), 'Save AJAX sets rewrite flush transient for endpoint changes.' );

$GLOBALS['llmf_test_options'][ Options::OPTION_KEY ] = $options->defaults();
unset( $GLOBALS['llmf_test_options']['transient_llmf_flush_rewrite_rules'] );
$negotiation_only_input = $options->defaults();
$negotiation_only_input['enabled_content_negotiation'] = 1;
$negotiation_only_clean = $options->sanitize( $negotiation_only_input );
assert_true( $negotiation_only_clean['enabled_content_negotiation'] === 1, 'Content negotiation can change independently from endpoint URLs.' );
assert_true( ! get_transient( 'llmf_flush_rewrite_rules' ), 'Content negotiation changes do not flush rewrite rules.' );

$GLOBALS['llmf_test_options'][ Options::OPTION_KEY ] = array_merge( $options->defaults(), $clean );
$GLOBALS['llmf_test_options'][ Options::OPTION_KEY ]['llms_show_excerpt'] = 1;
$GLOBALS['llmf_test_posts'][20] = new WP_Post( array( 'ID' => 20, 'post_type' => 'post', 'post_name' => 'latest', 'post_title' => 'Latest Post' ) );
$GLOBALS['llmf_test_meta'][20][ Options::META_LLMS_DESCRIPTION ] = "Useful summary\nfor agents";

$txt  = call_private( $llms, 'build_llms_txt' );
assert_true( $txt === file_get_contents( __DIR__ . '/fixtures/legacy-llms.txt' ), 'Legacy root matches the captured 0.2.1 body byte for byte.' );
assert_true( strpos( $txt, '# Test Site' ) === 0, 'llms.txt starts with an H1 site title.' );
assert_true( strpos( $txt, '> Test description' ) !== false, 'llms.txt includes site description blockquote.' );
assert_true( strpos( $txt, '## Main links' ) < strpos( $txt, '## Essential' ), 'Essential section follows Main links.' );
assert_true( strpos( $txt, '## Essential' ) < strpos( $txt, '## Posts' ), 'Recent post type sections follow Essential.' );
assert_contains_text( '- [Docs](https://example.test/docs): Key documentation', $txt, 'Configured essential links are emitted as absolute URLs.' );
assert_contains_text( '- [Latest Post](https://example.test/llm/post/latest.md): Useful summary for agents; Updated 2026-01-02. Canonical URL: https://example.test/post/latest/', $txt, 'Recent items keep summaries and metadata on one linked line.' );
assert_not_contains_text( "\n  \n", $txt, 'Recent item summaries do not use continuation paragraphs.' );
assert_not_contains_text( '(no published items found)', $txt, 'llms.txt does not emit non-link placeholders.' );
foreach ( preg_split( '/\R/', $txt ) as $line ) {
	if ( strpos( $line, '- ' ) === 0 ) {
		assert_true( strpos( $line, '- [' ) === 0, 'Every llms.txt list item starts with a Markdown link.' );
	}
}

$llms_options_backup = $GLOBALS['llmf_test_options'][ Options::OPTION_KEY ];
$posts_backup        = $GLOBALS['llmf_test_posts'];
$GLOBALS['llmf_test_options'][ Options::OPTION_KEY ]['post_types'] = array( 'post' );
unset( $GLOBALS['llmf_test_posts'][20] );
$empty_txt = call_private( $llms, 'build_llms_txt' );
assert_not_contains_text( '## Posts', $empty_txt, 'Post type sections without exportable links are omitted.' );
$GLOBALS['llmf_test_options'][ Options::OPTION_KEY ] = $llms_options_backup;
$GLOBALS['llmf_test_posts'] = $posts_backup;

$exporter = new Exporter( $options );
$post     = new WP_Post( array( 'ID' => 21, 'post_type' => 'post', 'post_name' => 'example-post', 'post_title' => 'Example Post' ) );
$headers  = call_private( $exporter, 'markdown_headers_for_post', array( $post ) );
$headers_text = implode( "\n", $headers );
assert_contains_text( 'Link: <https://example.test/post/example-post/>; rel="canonical"', $headers_text, 'Markdown export sends a canonical Link header.' );
assert_contains_text( '<https://example.test/llms.txt>; rel="describedby"; type="text/markdown"', $headers_text, 'Markdown export links to the covering llms.txt file.' );
assert_occurrences( 'Link:', $headers_text, 1, 'Canonical and describedby relations share one Link header.' );
assert_contains_text( 'X-Robots-Tag: noindex', $headers_text, 'Markdown export sends noindex by default.' );
assert_not_contains_text( 'nofollow', $headers_text, 'Markdown export does not send nofollow.' );

$fenced_meta_md = call_private(
	$exporter,
	'post_to_markdown',
	array(
		new WP_Post( array( 'ID' => 22, 'post_type' => 'post', 'post_name' => 'fenced', 'post_title' => 'Fence ``` Title' ) ),
		'',
		array(
			'title'       => 'Fence ``` Title',
			'description' => 'Description containing ``` inside JSON.',
		),
	)
);
assert_contains_text( "````json\n", $fenced_meta_md, 'Metadata JSON fence expands when metadata contains triple backticks.' );
assert_true( $fenced_meta_md === file_get_contents( __DIR__ . '/fixtures/legacy-markdown.md' ), 'Legacy metadata Markdown matches the captured 0.2.1 body.' );
assert_contains_text( "\n````\n\n# Fence ``` Title", $fenced_meta_md, 'Expanded metadata fence closes before the Markdown H1.' );

$blocks = array(
	array(
		'blockName' => 'core/paragraph',
		'innerHTML' => '<p>Use <code>foo `bar`</code> and <a href="https://example.test/a (b)">a link</a>.</p>',
	),
	array(
		'blockName' => 'core/code',
		'attrs'     => array( 'content' => "echo \"```\";\n" ),
	),
	array(
		'blockName'   => 'core/buttons',
		'innerBlocks' => array(
			array(
				'blockName' => 'core/button',
				'innerHTML' => '<div class="wp-block-button"><a href="https://example.test/download">Download</a></div>',
			),
		),
	),
	array(
		'blockName' => 'core/file',
		'innerHTML' => '<div class="wp-block-file"><a href="https://example.test/file.pdf">Spec PDF</a><a href="https://example.test/file.pdf" download>Download</a></div>',
	),
	array(
		'blockName' => 'core/embed',
		'attrs'     => array( 'url' => 'https://youtu.be/example', 'providerNameSlug' => 'youtube' ),
	),
	array(
		'blockName' => 'core/details',
		'innerHTML' => '<details><summary>More info</summary><p>Hidden but useful.</p></details>',
	),
);

$md = call_private( $exporter, 'blocks_to_markdown', array( $blocks ) );
assert_true( $md === file_get_contents( __DIR__ . '/fixtures/legacy-blocks.md' ), 'Legacy block conversion matches the captured 0.2.1 body.' );
assert_contains_text( '`` foo `bar` ``', $md, 'Inline code with backticks uses a wider code span.' );
assert_contains_text( "````\necho \"```\";\n````", $md, 'Code fences expand when content contains triple backticks.' );
assert_contains_text( '[Download](https://example.test/download)', $md, 'Button URLs are preserved.' );
assert_contains_text( '[Spec PDF](https://example.test/file.pdf)', $md, 'File URLs are preserved.' );
assert_contains_text( '[Embed: youtube](https://youtu.be/example)', $md, 'Embed source URLs are preserved.' );
assert_contains_text( '**More info**', $md, 'Details summary is preserved.' );

$draft = new WP_Post( array( 'ID' => 30, 'post_type' => 'post', 'post_status' => 'draft' ) );
$locked = new WP_Post( array( 'ID' => 31, 'post_type' => 'post', 'post_password' => 'secret' ) );
$attachment = new WP_Post( array( 'ID' => 32, 'post_type' => 'attachment', 'post_name' => 'file' ) );
$private_type = new WP_Post( array( 'ID' => 33, 'post_type' => 'private_type', 'post_name' => 'hidden' ) );
$public_hidden = new WP_Post( array( 'ID' => 34, 'post_type' => 'public_hidden', 'post_name' => 'hidden-public' ) );
$excluded = new WP_Post( array( 'ID' => 35, 'post_type' => 'post', 'post_name' => 'excluded', 'post_title' => 'Excluded' ) );
$GLOBALS['llmf_test_posts'][35] = $excluded;
$saved_options = $GLOBALS['llmf_test_options'][ Options::OPTION_KEY ];
$GLOBALS['llmf_test_options'][ Options::OPTION_KEY ] = array_merge(
	$saved_options,
	array(
		'excluded_posts' => array(
			'post' => array( 35 ),
		),
	)
);
assert_true( ! $options->can_export_post( $draft, 'markdown' ), 'Draft posts are not exportable.' );
assert_true( ! $options->can_export_post( $locked, 'markdown' ), 'Password-protected posts are not exportable.' );
assert_true( ! $options->can_export_post( $attachment, 'markdown' ), 'Attachments are not exportable.' );
assert_true( ! $options->can_export_post( $private_type, 'markdown' ), 'Non-public post types are not exportable.' );
assert_true( ! $options->can_export_post( $public_hidden, 'markdown' ), 'Public but non-queryable post types are not exportable by default.' );
assert_true( ! $options->can_export_post( $excluded, 'markdown' ), 'Excluded posts are not exportable.' );
$GLOBALS['llmf_test_options'][ Options::OPTION_KEY ] = $saved_options;

$plugin = Plugin::instance();
$eligible_post = $post;
$GLOBALS['llmf_test_query_state'] = array(
	'singular'   => true,
	'feed'       => false,
	'preview'    => false,
	'attachment' => false,
	'is_404'     => false,
);
$GLOBALS['post'] = $eligible_post;
$_SERVER['REQUEST_METHOD'] = 'GET';

$negotiation_options = array_merge(
	$options->defaults(),
	array(
		'enabled_markdown'            => 1,
		'enabled_llms_txt'            => 1,
		'enabled_content_negotiation' => 0,
		'post_types'                  => array( 'post' ),
	)
);
$GLOBALS['llmf_test_options'][ Options::OPTION_KEY ] = $negotiation_options;
$_SERVER['HTTP_ACCEPT'] = 'text/markdown';
assert_true( ! call_private( $plugin, 'should_negotiate_markdown_request' ), 'Content negotiation remains inactive by default.' );
$disabled_headers = $plugin->filter_response_headers( array( 'Vary' => 'Origin' ) );
assert_true( $disabled_headers['Vary'] === 'Origin', 'Disabled content negotiation does not alter Vary.' );

$negotiation_options['enabled_content_negotiation'] = 1;
$GLOBALS['llmf_test_options'][ Options::OPTION_KEY ] = $negotiation_options;
assert_true( call_private( $plugin, 'should_negotiate_markdown_request' ), 'Explicit text/markdown requests negotiate eligible singular posts.' );

$negotiation_options['enabled_markdown'] = 0;
$GLOBALS['llmf_test_options'][ Options::OPTION_KEY ] = $negotiation_options;
assert_true( ! call_private( $plugin, 'should_negotiate_markdown_request' ), 'Content negotiation cannot bypass disabled Markdown exports.' );
$negotiation_options['enabled_markdown'] = 1;
$GLOBALS['llmf_test_options'][ Options::OPTION_KEY ] = $negotiation_options;

$_SERVER['HTTP_ACCEPT'] = '*/*';
assert_true( ! call_private( $plugin, 'request_accepts_markdown' ), 'A wildcard Accept header does not opt into Markdown.' );
$_SERVER['HTTP_ACCEPT'] = 'text/html, application/xhtml+xml';
assert_true( ! call_private( $plugin, 'request_accepts_markdown' ), 'A normal HTML Accept header keeps the HTML representation.' );
$_SERVER['HTTP_ACCEPT'] = 'text/html, text/markdown; q=0';
assert_true( ! call_private( $plugin, 'request_accepts_markdown' ), 'A zero-quality Markdown range is rejected.' );
$_SERVER['HTTP_ACCEPT'] = 'text/markdown; q=invalid, text/markdown; q=0.5';
assert_true( call_private( $plugin, 'request_accepts_markdown' ), 'A later valid Markdown range survives an earlier invalid quality value.' );

foreach ( array( "text/mark\rdown", "text/mark\ndown", "text/html,\r\ntext/markdown", array( 'text/markdown' ) ) as $invalid_accept ) {
	$_SERVER['HTTP_ACCEPT'] = $invalid_accept;
	assert_true( ! call_private( $plugin, 'request_accepts_markdown' ), 'Accept rejects line breaks and non-string values.' );
}

$_SERVER['HTTP_ACCEPT'] = 'text/markdown';
$_SERVER['REQUEST_METHOD'] = 'HEAD';
assert_true( call_private( $plugin, 'should_negotiate_markdown_request' ), 'HEAD requests can negotiate the same Markdown headers without a body.' );
$_SERVER['REQUEST_METHOD'] = 'POST';
assert_true( ! call_private( $plugin, 'should_negotiate_markdown_request' ), 'Non-read requests never negotiate Markdown.' );
$_SERVER['REQUEST_METHOD'] = 'GET';

$GLOBALS['llmf_test_query_state']['preview'] = true;
assert_true( ! call_private( $plugin, 'should_negotiate_markdown_request' ), 'Preview requests never negotiate public Markdown.' );
$GLOBALS['llmf_test_query_state']['preview'] = false;
$GLOBALS['post'] = $draft;
assert_true( ! call_private( $plugin, 'should_negotiate_markdown_request' ), 'Draft posts cannot be exposed by content negotiation.' );
$GLOBALS['post'] = $locked;
assert_true( ! call_private( $plugin, 'should_negotiate_markdown_request' ), 'Password-protected posts cannot be exposed by content negotiation.' );
$GLOBALS['post'] = $attachment;
assert_true( ! call_private( $plugin, 'should_negotiate_markdown_request' ), 'Attachments cannot be exposed by content negotiation.' );
$negotiation_options['excluded_posts'] = array( 'post' => array( $eligible_post->ID ) );
$GLOBALS['llmf_test_options'][ Options::OPTION_KEY ] = $negotiation_options;
$GLOBALS['post'] = $eligible_post;
assert_true( ! call_private( $plugin, 'should_negotiate_markdown_request' ), 'Excluded posts cannot be exposed by content negotiation.' );
$negotiation_options['excluded_posts'] = array();
$GLOBALS['llmf_test_options'][ Options::OPTION_KEY ] = $negotiation_options;
$GLOBALS['post'] = $eligible_post;

$headers = $plugin->filter_response_headers( array() );
assert_true( isset( $headers['Vary'] ) && $headers['Vary'] === 'Accept', 'Content negotiation adds a new Vary header when needed.' );
$headers = $plugin->filter_response_headers( array( 'Vary' => 'Origin' ) );
assert_true( isset( $headers['Vary'] ) && $headers['Vary'] === 'Origin, Accept', 'Content negotiation merges Accept into an existing Vary header.' );
$headers = $plugin->filter_response_headers( $headers );
assert_true( $headers['Vary'] === 'Origin, Accept', 'Content negotiation does not duplicate Accept in Vary.' );
$headers = $plugin->filter_response_headers( array( 'vary' => '*' ) );
assert_true( $headers['vary'] === '*', 'A wildcard Vary header is preserved.' );

ob_start();
$plugin->output_discovery_links();
$discovery_html = (string) ob_get_clean();
assert_contains_text( 'rel="describedby" type="text/markdown" href="https://example.test/llms.txt"', $discovery_html, 'Frontend discovery links point to llms.txt.' );
assert_true(
	$discovery_html === "\n<link rel=\"describedby\" type=\"text/markdown\" href=\"https://example.test/llms.txt\" />\n<link rel=\"alternate\" type=\"text/markdown\" href=\"https://example.test/llm/post/example-post.md\" />\n",
	'Eligible singular pages advertise both discovery links in order with stable markup.'
);

$GLOBALS['llmf_test_query_state']['singular'] = false;
ob_start();
$plugin->output_discovery_links();
$site_discovery_html = (string) ob_get_clean();
assert_contains_text( 'rel="describedby"', $site_discovery_html, 'Non-singular frontend pages still advertise the site llms.txt file.' );
assert_not_contains_text( 'rel="alternate"', $site_discovery_html, 'Non-singular pages do not advertise a per-post Markdown alternate.' );

$GLOBALS['llmf_test_query_state']['is_404'] = true;
ob_start();
$plugin->output_discovery_links();
$not_found_discovery_html = (string) ob_get_clean();
assert_true( $not_found_discovery_html === '', '404 pages do not emit discovery links.' );
$GLOBALS['llmf_test_query_state']['is_404'] = false;
$GLOBALS['llmf_test_query_state']['singular'] = true;
unset( $_SERVER['HTTP_ACCEPT'], $_SERVER['REQUEST_METHOD'] );
$GLOBALS['llmf_test_options'][ Options::OPTION_KEY ] = $saved_options;

$GLOBALS['llmf_test_scheduled_events'] = array();
$auto_post = new WP_Post( array( 'ID' => 36, 'post_type' => 'post', 'post_name' => 'auto', 'post_title' => 'Auto' ) );
$llms->maybe_regenerate_on_save( 36, $auto_post, true );
assert_true( isset( $GLOBALS['llmf_test_scheduled_events']['llmf_regenerate_llms_cache'] ), 'Automatic regeneration is scheduled instead of rebuilt immediately.' );
$scheduled_at = $GLOBALS['llmf_test_scheduled_events']['llmf_regenerate_llms_cache'];
$llms->maybe_regenerate_on_save( 36, $auto_post, true );
assert_true( $GLOBALS['llmf_test_scheduled_events']['llmf_regenerate_llms_cache'] === $scheduled_at, 'Repeated automatic regeneration requests are coalesced.' );
$llms->regenerate_from_schedule();
$after_schedule = get_option( Llms::PUBLICATION_KEY, array() );
assert_true( isset( $after_schedule['content'] ) && trim( (string) $after_schedule['content'] ) !== '', 'Scheduled regeneration writes llms.txt cache.' );
assert_true( isset( $after_schedule['settings_hash'] ) && (string) $after_schedule['settings_hash'] !== '', 'Scheduled regeneration writes settings hash.' );

$locked_options = get_option( Llms::PUBLICATION_KEY, array() );
$locked_options['content'] = 'locked-cache';
$locked_options['settings_hash'] = 'locked-hash';
update_option( Llms::PUBLICATION_KEY, $locked_options, false );
set_transient( 'llmf_llms_regen_lock', 1, 10 );
$llms->regenerate( true );
$after_locked_regen = get_option( Llms::PUBLICATION_KEY, array() );
assert_true( $after_locked_regen['content'] === 'locked-cache', 'Manual regeneration respects an active regeneration lock.' );
assert_true( (bool) get_transient( 'llmf_llms_regen_lock' ), 'Manual regeneration does not delete an active regeneration lock it did not acquire.' );
delete_transient( 'llmf_llms_regen_lock' );

$stale_options = get_option( Llms::PUBLICATION_KEY, array() );
$stale_options['settings_hash'] = 'stale';
update_option( Llms::PUBLICATION_KEY, $stale_options, false );
$llms->regenerate( false );
$after_stale_regen = get_option( Llms::PUBLICATION_KEY, array() );
$expected_hash = call_private( $llms, 'settings_hash_from_options', array( $options->get() ) );
assert_true( $after_stale_regen['settings_hash'] === $expected_hash, 'Regeneration stores the current settings hash.' );

// Settings API sanitization must not discard trusted internal cache writes.
add_filter( 'sanitize_option_' . Options::OPTION_KEY, array( $admin, 'sanitize_options' ) );
$settings_before_cache_write = get_option( Options::OPTION_KEY );
$previous_revision = get_option( Llms::PUBLICATION_KEY )['revision'];
assert_true( $llms->regenerate( true ), 'Internal regeneration succeeds with the Settings API sanitizer installed.' );
$cache_after_write = get_option( Options::OPTION_KEY );
assert_true( get_option( Llms::PUBLICATION_KEY )['revision'] > $previous_revision, 'Administrative regeneration advances the cache revision.' );
$options->update_cache( array( 'enabled_markdown' => 0 ) );
assert_true( get_option( Options::OPTION_KEY )['enabled_markdown'] === $settings_before_cache_write['enabled_markdown'], 'The internal cache writer cannot change user settings.' );
foreach ( $settings_before_cache_write as $key => $value ) {
	if ( strpos( $key, 'llms_cache' ) !== 0 ) {
		assert_true( $cache_after_write[ $key ] === $value, 'Cache writes preserve user setting ' . $key . '.' );
	}
}
$forged_input = $options->get();
$forged_input['llms_cache'] = 'forged-cache';
$options->update( $forged_input );
assert_true( ! isset( get_option( Options::OPTION_KEY )['llms_cache'] ) && get_option( Llms::PUBLICATION_KEY )['content'] !== 'forged-cache', 'Ordinary settings input cannot inject cache contents after an internal write.' );
set_transient( 'llmf_llms_regen_lock', 1, 10 );
assert_true( ! $llms->regenerate( true ), 'A held lock reports unsuccessful regeneration.' );
delete_transient( 'llmf_llms_regen_lock' );

foreach ( array( 'auto', 'manual' ) as $mode ) {
	foreach ( array( 'private', 'draft', 'trash', 'password', 'delete' ) as $change ) {
		$fixture = new WP_Post( array( 'ID' => 50, 'post_type' => 'post', 'post_name' => 'privacy-change', 'post_title' => 'Privacy change' ) );
		$GLOBALS['llmf_test_options'][ Options::OPTION_KEY ] = array_merge( $options->defaults(), array( 'llms_regen_mode' => $mode ) );
		update_option( Llms::PUBLICATION_KEY, array( 'content' => 'previous-public-content' ) );
		if ( $change === 'password' ) {
			$fixture->post_password = 'test-only';
			$llms->maybe_regenerate_on_save( 50, $fixture, true );
		} elseif ( $change === 'delete' ) {
			$llms->maybe_regenerate_on_delete( 50, $fixture );
		} else {
			$fixture->post_status = $change;
			$llms->maybe_regenerate_on_status_change( $change, 'publish', $fixture );
		}
		assert_true( get_option( Llms::PUBLICATION_KEY ) === false, 'Privacy change ' . $change . ' immediately invalidates cache in ' . $mode . ' mode.' );
	}
}
remove_all_filters( 'sanitize_option_' . Options::OPTION_KEY );

$GLOBALS['llmf_test_options'][ Options::OPTION_KEY ] = $options->defaults();
$plugin->register_editor_meta();
foreach ( array( Exporter::META_MD_OVERRIDE, Options::META_LLMS_DESCRIPTION ) as $key ) {
	assert_true( $GLOBALS['llmf_test_registered_meta']['post'][ $key ]['show_in_rest']['schema']['context'] === array( 'edit' ), 'Editor meta ' . $key . ' is excluded from public REST contexts.' );
}

define( 'COOKIEHASH', 'llmf-test' );
$_COOKIE['wp-postpass_' . COOKIEHASH] = 'test-only-cookie';
$GLOBALS['llmf_test_user_id'] = 7;
$GLOBALS['llmf_test_parsed_blocks'] = array( array( 'blockName' => 'llmf/test-dynamic', 'innerHTML' => '' ) );
$original_post = new WP_Post( array( 'ID' => 50 ) );
$GLOBALS['post'] = $original_post;
$GLOBALS['llmf_test_render_block'] = function () {
	$text = get_current_user_id() || isset( $_COOKIE['wp-postpass_' . COOKIEHASH] ) ? 'private-rendered-content' : 'public-rendered-content';
	return '<p>' . $text . ' for ' . $GLOBALS['post']->ID . '</p>';
};
$dynamic_post = new WP_Post( array( 'ID' => 51, 'post_name' => 'dynamic', 'post_title' => 'Dynamic' ) );
$public_md = call_private( $exporter, 'public_markdown_for_post', array( $dynamic_post ) );
assert_contains_text( 'public-rendered-content', $public_md, 'Shared Markdown is rendered with anonymous capabilities and no post password cookie.' );
assert_not_contains_text( 'private-rendered-content', $public_md, 'Privileged dynamic content cannot enter the public cache.' );
assert_true( get_current_user_id() === 7 && $_COOKIE['wp-postpass_' . COOKIEHASH] === 'test-only-cookie', 'Public rendering restores the caller and password cookie.' );
$GLOBALS['llmf_test_user_id'] = 0;
$cached_public_md = call_private( $exporter, 'public_markdown_for_post', array( $dynamic_post ) );
assert_true( $cached_public_md === $public_md, 'Anonymous readers receive the same public representation after privileged cache warming.' );
assert_contains_text( 'public-rendered-content for 51', $public_md, 'The renderer receives the source post.' );
$second_post = new WP_Post( array( 'ID' => 54, 'post_name' => 'another-dynamic' ) );
assert_contains_text( 'public-rendered-content for 54', $exporter->inspect( $second_post )['markdown'], 'The next export renders with its own source post.' );
assert_true( $GLOBALS['post'] === $original_post, 'Public responses and previews restore the caller post.' );

$GLOBALS['llmf_test_user_id'] = 7;
$GLOBALS['llmf_test_render_block'] = function () {
	$GLOBALS['post'] = null;
	throw new RuntimeException( 'Synthetic render failure.' );
};
try {
	call_private( $exporter, 'public_markdown_for_post', array( new WP_Post( array( 'ID' => 52, 'post_title' => 'Failure' ) ) ) );
	assert_true( false, 'The synthetic render failure must be propagated.' );
} catch ( RuntimeException $error ) {
	assert_true( get_current_user_id() === 7 && $_COOKIE['wp-postpass_' . COOKIEHASH] === 'test-only-cookie', 'Public context is restored even when dynamic rendering throws.' );
	assert_true( $GLOBALS['post'] === $original_post, 'The caller post is restored when rendering throws.' );
}
unset( $GLOBALS['post'], $GLOBALS['llmf_test_render_block'], $GLOBALS['llmf_test_parsed_blocks'], $_COOKIE['wp-postpass_' . COOKIEHASH] );

$GLOBALS['llmf_test_parsed_blocks'] = array( array( 'blockName' => 'llmf/test-dynamic', 'innerHTML' => '' ) );
$GLOBALS['llmf_test_render_block'] = function () {
	$_COOKIE['wp-postpass_' . COOKIEHASH] = 'synthetic-render-cookie';
	throw new RuntimeException( 'Synthetic render failure.' );
};
try {
	call_private( $exporter, 'public_markdown_for_post', array( new WP_Post( array( 'ID' => 53, 'post_title' => 'Failure without cookie' ) ) ) );
	assert_true( false, 'The synthetic render failure must be propagated.' );
} catch ( RuntimeException $error ) {
	assert_true( get_current_user_id() === 7 && ! isset( $_COOKIE['wp-postpass_' . COOKIEHASH] ), 'Public context restores cookie absence when a failing render callback creates a cookie.' );
}
unset( $GLOBALS['llmf_test_render_block'], $GLOBALS['llmf_test_parsed_blocks'] );

$fallback_post = new WP_Post( array( 'ID' => 55, 'post_type' => 'page', 'post_name' => 'catalog' ) );
$fallback_html = '<p>Public catalog item</p>';
$fallback_filter = function ( $html, $post ) use ( $fallback_post, &$fallback_html ) {
	return $post === $fallback_post && get_current_user_id() === 0 ? $fallback_html : $html;
};
add_filter( 'llmf_markdown_fallback_html', $fallback_filter, 10, 2 );
$catalog_md = call_private( $exporter, 'public_markdown_for_post', array( $fallback_post ) );
assert_contains_text( 'Public catalog item', $catalog_md, 'The empty source accepts an anonymous HTML fragment.' );
assert_true( $catalog_md === call_private( $exporter, 'public_markdown_for_post', array( $fallback_post ) ), 'The fallback fragment is stable on a repeat export.' );
$fallback_html = '<p>Updated catalog</p>';
$updated_md = call_private( $exporter, 'public_markdown_for_post', array( $fallback_post ) );
assert_not_contains_text( 'Public catalog item', $updated_md, 'A removed catalog item cannot survive a warm body cache.' );
assert_contains_text( 'Updated catalog', $updated_md, 'Provider updates reach the public response without editing the page.' );
$GLOBALS['llmf_test_meta'][55][ Exporter::META_MD_OVERRIDE ] = 'Manual Markdown';
$override_md = $exporter->inspect( $fallback_post )['markdown'];
assert_not_contains_text( 'Updated catalog', $override_md, 'Catalog providers do not replace a manual override.' );
assert_contains_text( 'Manual Markdown', $override_md, 'Manual Markdown remains the active source.' );
remove_filter( 'llmf_markdown_fallback_html', $fallback_filter );
unset( $GLOBALS['llmf_test_meta'][55] );

require __DIR__ . '/mechanics.php';
require __DIR__ . '/unavailable-markdown.php';
$markdown_conversion_cases = require __DIR__ . '/markdown-conversion.php';
require __DIR__ . '/export-quality.php';
require __DIR__ . '/editor-quality.php';
require __DIR__ . '/settings-quality.php';
require __DIR__ . '/catalog-quality.php';
require __DIR__ . '/publication-quality.php';
require __DIR__ . '/extensions.php';
echo 'OK: ' . (int) $GLOBALS['llmf_tests_run'] . " assertions\n";
