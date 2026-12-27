<?php
namespace LLMFriendly;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Versioned dashboard writes. Undo values belong exclusively to the open page. */
final class Settings {
	private Options $options;

	public function __construct( Options $options ) {
		$this->options = $options;
	}

	/** Covers the entire option, independently of publications and the catalog generation. */
	public static function revision(): string {
		return hash( 'sha256', serialize( get_option( Options::OPTION_KEY, null ) ) );
	}

	private static function token( string $operation ): string {
		return hash( 'sha256', get_current_user_id() . ':' . $operation );
	}

	public static function error( string $code, string $field, string $message, int $status = 400 ): array {
		return compact( 'code', 'field', 'message', 'status' );
	}

	public static function incomplete(): array {
		return self::error( 'incomplete', '', __( 'The form was incomplete. Nothing was saved. Reload the settings. If this continues, check the server input limits.', 'llm-friendly' ) );
	}

	public function state( string $operation = '' ): array {
		$stored = get_option( Options::OPTION_KEY, null );
		$applied = $operation !== '' && ( $stored['_llmf_receipt']['id'] ?? null ) === self::token( $operation );
		$options = $this->options->get();
		return array(
			'options'       => $options,
			'revision'      => self::revision(),
			'operation'     => $operation,
			'applied'       => $applied,
			'changed'       => $applied,
			'routesPending' => (bool) get_transient( 'llmf_flush_rewrite_rules' ),
			'cacheStatus'   => ( new Llms( $this->options, false ) )->cache_status_from_options( $options ),
			'message'       => $applied ? __( 'Settings saved.', 'llm-friendly' ) : '',
		);
	}

	private function conflict( string $operation ): array {
		return self::error( 'conflict', '', __( 'Settings changed in another window. Review the saved values before applying your changes again.', 'llm-friendly' ), 409 ) + $this->state( $operation );
	}

	/** PHP can retain the first excess variable while reporting max_input_vars. */
	public static function exceeds_input_limit( array $payload, int $limit ): bool {
		if ( $limit <= 0 ) {
			return false;
		}
		$count = 0;
		array_walk_recursive( $payload, static function () use ( &$count ) {
			$count++;
		} );
		return $count > $limit;
	}

	/** A checked field can be absent. Required text fields and the final marker cannot. */
	public static function full_form_present( array $input ): bool {
		if ( ( $input['_llmf_complete'] ?? null ) !== '2' || ( $input['_llmf_end'] ?? null ) !== '2'
			|| ! is_string( $input['_llmf_revision'] ?? null ) || $input['_llmf_revision'] === '' ) {
			return false;
		}
		foreach ( array( 'base_path', 'content_profile', 'llms_index_mode', 'llms_pinned_ids', 'llms_regen_mode', 'llms_recent_limit', 'sitemap_url',
			'llms_custom_markdown', 'llms_essential_links', 'site_title_override', 'site_description_override', 'site_author_override' ) as $key ) {
			if ( ! isset( $input[ $key ] ) ) {
				return false;
			}
		}
		return true;
	}

	/** The last operation receipt is an idempotency check, not a list of prior settings. */
	public function save( array $input, string $revision, string $operation, bool $full = false ): array {
		Options::refresh_worker_cache( array( Options::OPTION_KEY ) );
		$old = get_option( Options::OPTION_KEY, null );
		$receipt = array(
			'id'      => self::token( $operation ),
			'request' => hash( 'sha256', serialize( array( $revision, $input ) ) ),
		);
		if ( ( $old['_llmf_receipt']['id'] ?? null ) === $receipt['id'] ) {
			return $old['_llmf_receipt'] === $receipt ? $this->state( $operation ) : $this->conflict( $operation );
		}
		if ( $revision !== self::revision() ) {
			return $this->conflict( $operation );
		}

		$before = $this->options->get();
		$error = $this->validate( $input, $before, $full );
		if ( $error ) {
			return $error;
		}
		// Never revalidate or trim an untouched collection.
		$clean = $this->options->sanitize( $input, false );
		$next = array_replace( $before, array_intersect_key( $clean, $input ) );
		if ( isset( $input['excluded_posts'] ) ) {
			$next['excluded_posts'] = $before['excluded_posts'];
			foreach ( $input['excluded_posts'] as $type => $ids ) {
				// An explicit inverse operation may disable a type and restore the
				// list it had before activation. Ordinary disabled controls are absent.
				$lists = in_array( $type, $next['post_types'], true )
					? $clean['excluded_posts']
					: $this->options->sanitize_excluded_posts( array( $type => $ids ) );
				$missing = array_diff( $ids, $lists[ $type ] ?? array() );
				if ( $missing ) {
					/* translators: %s: List of post IDs. */
					return self::error( 'exclusions', 'excluded_posts', sprintf( __( 'These items can no longer be excluded (%s). Check their status and try again.', 'llm-friendly' ), implode( ', ', $missing ) ) );
				}
				if ( empty( $lists[ $type ] ) ) {
					unset( $next['excluded_posts'][ $type ] );
				} else {
					$next['excluded_posts'][ $type ] = $lists[ $type ];
				}
			}
		}
		if ( isset( $input['catalog_taxonomies'] ) ) {
			if ( $clean['catalog_taxonomies'] !== $input['catalog_taxonomies'] ) {
				return self::error( 'invalid', 'catalog_taxonomies', __( 'A selected catalog topic is no longer available. Review the topics and try again.', 'llm-friendly' ) );
			}
			$next['catalog_taxonomies'] = array_replace( $before['catalog_taxonomies'], $clean['catalog_taxonomies'] );
		}

		if ( $next === $before ) {
			return array( 'applied' => true, 'message' => __( 'Settings saved.', 'llm-friendly' ) ) + $this->state( $operation );
		}

		$next['_llmf_receipt'] = $receipt;
		$result = $this->write( $old, $next );
		Options::refresh_worker_cache( array( Options::OPTION_KEY ) );
		if ( $result === false ) {
			return self::error( 'write', '', __( 'Settings could not be saved. Please try again.', 'llm-friendly' ), 500 );
		}
		// A subsequent write to an unrelated field must not suppress this flush.
		if ( $result === 1 && Options::routes_changed( $before, $next ) ) {
			set_transient( 'llmf_flush_rewrite_rules', 1, 10 * MINUTE_IN_SECONDS );
			if ( is_admin() && function_exists( 'flush_rewrite_rules' ) ) {
				Plugin::instance()->maybe_flush_rewrites( $before );
			}
		}
		$fresh = get_option( Options::OPTION_KEY, null );
		if ( $fresh !== $next ) {
			// A retry racing the original request can encounter its own receipt.
			return ( $fresh['_llmf_receipt'] ?? null ) === $receipt ? $this->state( $operation ) : $this->conflict( $operation );
		}
		return $this->state( $operation );
	}

	/**
	 * Guard the row in the UPDATE itself. update_option() has only option_name in
	 * its WHERE clause, so a check in the Settings API callback alone would race.
	 * Keep the core option filters and successful-write events used by Catalog.
	 *
	 * @return int|false One affected row, zero for a conflict, false on failure.
	 */
	private function write( $old, array $next ) {
		global $wpdb;
		$key = Options::OPTION_KEY;
		$filtered = apply_filters( 'pre_update_option_' . $key, $next, $old, $key );
		if ( apply_filters( 'pre_update_option', $filtered, $key, $old ) !== $next ) {
			return false;
		}
		if ( function_exists( 'do_action' ) ) {
			do_action( 'update_option', $key, $old, $next );
		}
		if ( $old === null ) {
			$sql = $wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$key, serialize( $next )
			);
		} else {
			// Avoid case-insensitive comparison on the site's default collation.
			$sql = $wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s, autoload = 'no' WHERE option_name = %s AND HEX(option_value) = HEX(%s)",
				serialize( $next ), $key, serialize( $old )
			);
		}
		$written = $wpdb->query( $sql );
		if ( $written === 1 ) {
			Options::refresh_worker_cache( array( $key ) );
			if ( function_exists( 'do_action' ) ) {
				do_action( 'update_option_' . $key, $old, $next, $key );
				do_action( 'updated_option', $key, $old, $next );
			}
		}
		return $written;
	}

	/** Reject lossy input before any writes, cache invalidation or route changes. */
	private function validate( array &$input, array $before, bool $full ): array {
		$defaults = $this->options->defaults();
		if ( ! $input || array_diff_key( $input, $defaults ) ) {
			return self::incomplete();
		}
		$enums = array(
			'content_profile' => array( 'legacy', 'enhanced' ),
			'llms_index_mode' => array( 'legacy', 'structured' ),
			'llms_regen_mode' => array( 'auto', 'manual' ),
		);
		foreach ( $input as $key => $value ) {
			if ( $key === 'llms_recent_limit' ) {
				if ( ( ! is_int( $value ) && ! is_string( $value ) ) || ! filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1, 'max_range' => 200 ) ) ) ) {
					return self::error( 'invalid', $key, __( 'Enter a whole number from 1 to 200.', 'llm-friendly' ) );
				}
			} elseif ( $key === 'llms_pinned_ids' ) {
				$ids = is_string( $value ) ? ( $value === '' ? array() : explode( ',', $value ) ) : $value;
				if ( ! $this->valid_ids( $ids ) || count( $ids ) > 100 ) {
					return self::error( 'invalid', $key, __( 'Choose up to 100 different items to pin.', 'llm-friendly' ) );
				}
			} elseif ( ( is_int( $defaults[ $key ] ) && ! in_array( $value, array( 0, 1, '0', '1' ), true ) )
				|| ( is_string( $defaults[ $key ] ) && ! is_string( $value ) )
				|| ( is_array( $defaults[ $key ] ) && ! is_array( $value ) )
				|| ( isset( $enums[ $key ] ) && ! in_array( $value, $enums[ $key ], true ) ) ) {
				return self::error( 'invalid', $key, __( 'Check the value of this setting and try again.', 'llm-friendly' ) );
			}
		}

		$types = $input['post_types'] ?? $before['post_types'];
		if ( isset( $input['post_types'] ) && ( ! $types || $types !== $this->options->sanitize_post_types( $types, false ) ) ) {
			return self::error( 'invalid', 'post_types', __( 'Select at least one post type to export.', 'llm-friendly' ) );
		}
		if ( $full ) {
			// The full form intentionally omits unchecked exclusion checkboxes.
			foreach ( $types as $type ) {
				if ( ! isset( $input['excluded_posts'][ $type ] ) ) {
					$input['excluded_posts'][ $type ] = array();
				}
			}
			$input['excluded_posts'] = array_intersect_key( $input['excluded_posts'], array_fill_keys( $types, true ) );
		}
		foreach ( array_diff( $types, $before['post_types'] ) as $type ) {
			if ( ! isset( $input['excluded_posts'][ $type ] ) ) {
				return self::error( 'incomplete', 'excluded_posts', __( 'Review exclusions before enabling this content type.', 'llm-friendly' ) );
			}
		}
		if ( isset( $input['excluded_posts'] ) ) {
			foreach ( $input['excluded_posts'] as $type => $ids ) {
				if ( ! $this->valid_ids( $ids ) || ! is_string( $type ) || ! $this->options->is_exportable_post_type( $type )
					|| ( ! in_array( $type, $types, true ) && ! in_array( $type, $before['post_types'], true ) ) ) {
					return self::error( 'invalid', 'excluded_posts', __( 'Review the selected exclusions and try again.', 'llm-friendly' ) );
				}
				$limit = $this->options->exclusion_limit( $type );
				if ( count( $ids ) > $limit ) {
					/* translators: %d: Maximum exclusions for this content type. */
					return self::error( 'limit', 'excluded_posts', sprintf( __( 'You can exclude up to %d items of this type. Remove extra items before trying again.', 'llm-friendly' ), $limit ) );
				}
			}
		}

		foreach ( $input['catalog_taxonomies'] ?? array() as $type => $names ) {
			if ( ! is_string( $type ) || ! $this->options->is_exportable_post_type( $type ) || ! is_array( $names ) ) {
				return self::incomplete();
			}
			if ( $full && ( $names[0] ?? null ) === '' ) {
				array_shift( $names );
				$input['catalog_taxonomies'][ $type ] = $names;
			}
		}
		$sections = Options::settings_sections();
		foreach ( $input['extensions'] ?? array() as $id => $values ) {
			if ( ! is_array( $values ) || ! $values || ! isset( $sections[ $id ] ) || array_diff_key( $values, $sections[ $id ]['fields'] ) ) {
				return self::error( 'provider', 'extensions', __( 'This integration or one of its settings is no longer available. Reload the settings to check the active integrations.', 'llm-friendly' ) );
			}
			foreach ( $values as $value ) {
				if ( ! in_array( $value, array( 0, 1, '0', '1' ), true ) ) {
					return self::error( 'invalid', 'extensions', __( 'Check the value of this setting and try again.', 'llm-friendly' ) );
				}
			}
		}

		if ( isset( $input['sitemap_url'] ) ) {
			$url = (string) $input['sitemap_url'];
			if ( $this->options->sanitize_sitemap_url( $url ) === '/sitemap.xml' && ! in_array( trim( $url ), array( '', '/sitemap.xml', 'sitemap.xml' ), true ) ) {
				return self::error( 'invalid', 'sitemap_url', __( 'Enter a sitemap URL on this site or a path such as /sitemap.xml.', 'llm-friendly' ) );
			}
		}
		foreach ( array( 'llms_custom_markdown', 'llms_essential_links' ) as $key ) {
			if ( ! isset( $input[ $key ] ) ) {
				continue;
			}
			$value = Markdown::normalize_newlines( $input[ $key ] );
			$length = Options::text_length( $value );
			if ( $key === 'llms_essential_links' && $length <= Options::CUSTOM_MD_MAX_LENGTH ) {
				$this->options->sanitize_essential_links( $value, $line, $normalized_length );
				if ( $line !== null ) {
					/* translators: %d: Line number in the Essential links field. */
					return self::error( 'invalid', $key, sprintf( __( 'Check line %d. Use Title | URL | Notes with an HTTP(S) URL or a site-relative path. Notes are optional.', 'llm-friendly' ), $line ) );
				}
				// Canonical separators and escaped URLs can expand the submitted text.
				$length = max( $length, $normalized_length );
			}
			if ( $length > Options::CUSTOM_MD_MAX_LENGTH ) {
				/* translators: 1: Character limit. 2: Excess characters. */
				return self::error( 'limit', $key, sprintf( __( 'The limit is %1$d characters. Shorten the text by %2$d before trying again.', 'llm-friendly' ), Options::CUSTOM_MD_MAX_LENGTH, $length - Options::CUSTOM_MD_MAX_LENGTH ) );
			}
		}
		return array();
	}

	private function valid_ids( $ids ): bool {
		if ( ! is_array( $ids ) || $ids !== array_values( $ids ) ) {
			return false;
		}
		$seen = array();
		foreach ( $ids as $id ) {
			if ( ( ! is_int( $id ) && ! is_string( $id ) ) || (int) $id <= 0 || (string) (int) $id !== (string) $id || isset( $seen[ $id ] ) ) {
				return false;
			}
			$seen[ $id ] = true;
		}
		return true;
	}
}
