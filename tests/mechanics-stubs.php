<?php
/** Extra WordPress test doubles for the catalog; runtime acceptance uses real WP. */
function trailingslashit( $value ) { return rtrim( $value, '/\\' ) . '/'; }
function get_taxonomy( $name ) {
	if ( ! in_array( $name, array( 'category', 'post_tag', 'hidden_tax' ), true ) ) { return null; }
	return (object) array( 'public' => $name !== 'hidden_tax', 'publicly_queryable' => $name !== 'hidden_tax', 'object_type' => array( 'post' ), 'labels' => (object) array( 'name' => $name === 'category' ? 'Categories' : 'Tags' ) );
}
function get_object_taxonomies( $type, $output = 'names' ) {
	$taxonomies = array();
	foreach ( array( 'category', 'post_tag', 'hidden_tax' ) as $name ) {
		$obj = get_taxonomy( $name );
		if ( in_array( $type, $obj->object_type, true ) ) { $taxonomies[ $name ] = $output === 'objects' ? $obj : $name; }
	}
	return $taxonomies;
}
function get_term( $id, $taxonomy = '' ) { return $GLOBALS['llmf_test_terms'][ $taxonomy ][ $id ] ?? null; }
function get_the_terms( $post, $taxonomy ) { return $GLOBALS['llmf_test_post_terms'][ $post->ID ][ $taxonomy ] ?? false; }
function is_wp_error( $value ) { return $value instanceof LLMF_Test_Error; }
class LLMF_Test_Error {}
class LLMF_Test_Wpdb {
	public string $posts = 'wp_posts';
	public string $options = 'wp_options';
	private array $params = array();
	public function prepare( $sql, ...$args ) {
		$this->params = $args;
		return vsprintf( $sql, $args );
	}
	public function get_var( $sql ) { return get_option( $this->params[0], null ); }
	public function query( $sql ) {
		if ( strpos( $sql, 'INSERT INTO wp_options' ) === 0 ) {
			list( $key, $data, $lock, $owner, $generation ) = $this->params;
			if ( isset( $GLOBALS['llmf_test_before_publish'] ) ) {
				$GLOBALS['llmf_test_before_publish']( $key );
			}
			if ( get_option( $lock ) !== $owner || get_option( 'llmf_catalog_generation', '0' ) !== $generation ) { return 0; }
			return update_option( $key, unserialize( $data, array( 'allowed_classes' => false ) ) ) ? 1 : false;
		}
		if ( strpos( $sql, 'INSERT IGNORE' ) !== 0 ) { throw new RuntimeException( 'Unexpected SQL.' ); }
		return (int) add_option( $this->params[0], $this->params[1] );
	}
	public function update( $table, $data, $where ) {
		if ( get_option( $where['option_name'] ) !== $where['option_value'] ) { return 0; }
		return (int) update_option( $where['option_name'], $data['option_value'] );
	}
	public function delete( $table, $where ) {
		if ( get_option( $where['option_name'] ) !== $where['option_value'] ) { return 0; }
		return (int) delete_option( $where['option_name'] );
	}
}
$GLOBALS['wpdb'] = new LLMF_Test_Wpdb();
function delete_option( $key ) {
	if ( ! empty( $GLOBALS['llmf_test_failed_options'][ $key ] ) ) { return false; }
	unset( $GLOBALS['llmf_test_options'][ $key ] );
	return true;
}
function wp_slash( $value ) {
	if ( is_array( $value ) ) { return array_map( 'wp_slash', $value ); }
	return is_string( $value ) ? addslashes( $value ) : $value;
}
function metadata_exists( $type, $id, $key ) { return $type === 'post' && isset( $GLOBALS['llmf_test_meta'][ $id ][ $key ] ); }
function update_post_meta( $id, $key, $value ) {
	if ( ! empty( $GLOBALS['llmf_test_failed_meta']['write'][ $key ] ) ) { return false; }
	$GLOBALS['llmf_test_meta'][ $id ][ $key ] = wp_unslash( $value );
	return true;
}
function delete_post_meta( $id, $key ) {
	if ( ! empty( $GLOBALS['llmf_test_failed_meta']['delete'][ $key ] ) ) { return false; }
	unset( $GLOBALS['llmf_test_meta'][ $id ][ $key ] );
	return true;
}
function wp_safe_remote_get( $url, $args ) {
	$GLOBALS['llmf_test_http'][] = array( 'url' => $url, 'args' => $args );
	if ( isset( $GLOBALS['llmf_test_http_callback'] ) ) { return $GLOBALS['llmf_test_http_callback']( $url, $args ); }
	return new LLMF_Test_Error();
}
function wp_remote_retrieve_response_code( $response ) { return $response['response']['code'] ?? 0; }
function wp_remote_retrieve_body( $response ) { return $response['body'] ?? ''; }
function wp_remote_retrieve_header( $response, $name ) { return $response['headers'][ $name ] ?? ''; }
