<?php
namespace LLMFriendly;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Short, non-autoloaded leases. Only the owner may release or replace its row.
 * Use the unique option_name directly: add_option() can upsert a racing writer.
 * All reads bypass the request-local option cache, including on multisite.
 */
final class Lease {
	private string $name;
	private string $value;

	private function __construct( string $name, int $ttl ) {
		$this->name  = $name;
		$this->value = ( time() + $ttl ) . ':' . bin2hex( random_bytes( 16 ) );
	}

	private static function read( string $name ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
	}

	public static function held( string $name ): bool {
		return (int) self::read( $name ) > time();
	}

	public static function acquire( string $name, int $ttl ): ?self {
		global $wpdb;
		$lease = new self( $name, $ttl );
		$old   = self::read( $name );
		if ( (int) $old > time() ) {
			return null;
		}
		if ( $old !== '' ) {
			$changed = $wpdb->update( $wpdb->options, array( 'option_value' => $lease->value ), array( 'option_name' => $name, 'option_value' => $old ) );
		} else {
			$changed = $wpdb->query( $wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$name, $lease->value
			) );
		}
		return $changed === 1 ? $lease : null;
	}

	public function owned(): bool {
		return (int) $this->value > time() && self::read( $this->name ) === $this->value;
	}

	/**
	 * Fence the write itself. A PHP check followed by update_option() would
	 * allow an expired worker to overwrite its successor after a long pause.
	 * Only these internal non-autoloaded arrays bypass the Settings API.
	 */
	public function publish( string $key, array $data, string $generation ): bool {
		global $wpdb;
		if ( ! in_array( $key, array( Llms::PUBLICATION_KEY, Catalog::JOB_KEY, Catalog::TOPICS_KEY ), true ) || (int) $this->value <= time() ) {
			return false;
		}
		$result = $wpdb->query( $wpdb->prepare(
			"INSERT INTO {$wpdb->options} (option_name, option_value, autoload)
			 SELECT %s, %s, 'no' FROM {$wpdb->options} AS owner
			 LEFT JOIN {$wpdb->options} AS generation ON generation.option_name = 'llmf_catalog_generation'
			 WHERE owner.option_name = %s AND owner.option_value = %s
			 AND COALESCE(generation.option_value, '0') = %s
			 ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = 'no'",
			$key, serialize( $data ), $this->name, $this->value, $generation
		) );
		if ( false === $result ) {
			return false;
		}
		// A restored or older option can still be present in WordPress's alloptions cache.
		Options::refresh_worker_cache( array( $key ) );
		return get_option( $key ) === $data && ( $result > 0 || ( $this->owned() && (string) get_option( 'llmf_catalog_generation', '0' ) === $generation ) );
	}

	public function release(): void {
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => $this->name, 'option_value' => $this->value ) );
	}
}
