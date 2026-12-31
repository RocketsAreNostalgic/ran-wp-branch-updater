<?php
/**
 * Per-table in-memory wpdb test double for WordPressUpdaterLock multisite scope tests.
 *
 * Stores auto_updater.lock and core_updater.lock rows keyed by options table name and
 * records touched table names plus injected query or get_row() failures.
 */

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Tests\Support;

use Throwable;

/**
 * In-memory options-table wpdb double supporting exact-token INSERT/DELETE/SELECT semantics.
 */
class LockScopeDatabase {
	public string $options     = 'wp_options';
	public string $base_prefix = 'wp_';
	public string $last_error  = '';
	/** Table whose next query fails. */
	public ?string $failing_table = null;
	/** Throwable raised by the next get_row() call. */
	public ?Throwable $get_row_failure = null;
	/** @var array<string, string> Lock row value by table. */
	public array $rows = array();
	/** @var array<string, string> Core upgrade lock value by table. */
	public array $core_rows = array();
	/** @var list<string> */
	public array $tables = array();

	public function prepare( string $query, string ...$arguments ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone test double encodes prepared query arguments without WordPress runtime.
		return json_encode( array( strtok( $query, ' ' ), ...$arguments ), JSON_THROW_ON_ERROR );
	}

	public function query( string $sql ): int|false {
		[ $verb, $table, $name, $token ] = $this->decode( $sql );
		if ( 'auto_updater.lock' !== $name || $this->fails( $table ) ) {
			return false;
		}
		if ( 'INSERT' === $verb ) {
			if ( isset( $this->rows[ $table ] ) ) {
				return 0;
			}
			$this->rows[ $table ] = $token;
			return 1;
		}
		if ( ( $this->rows[ $table ] ?? null ) !== $token ) {
			return 0;
		}
		unset( $this->rows[ $table ] );
		return 1;
	}

	public function get_row( string $sql ): ?object {
		if ( null !== $this->get_row_failure ) {
			$failure               = $this->get_row_failure;
			$this->get_row_failure = null;
			throw $failure;
		}
		[ , $table, $name ] = $this->decode( $sql );
		if ( $this->fails( $table ) ) {
			return null;
		}
		$store = 'core_updater.lock' === $name ? $this->core_rows : $this->rows;
		if ( ! isset( $store[ $table ] ) ) {
			return null;
		}
		return (object) array( 'option_value' => $store[ $table ] );
	}

	private function fails( string $table ): bool {
		$this->tables[] = $table;
		if ( $table !== $this->failing_table ) {
			return false;
		}
		$this->failing_table = null;
		$this->last_error    = 'Fixture database failure.';
		return true;
	}

	/** @return array{string, string, string, string} */
	private function decode( string $sql ): array {
		$parts = json_decode( $sql, true, 8, JSON_THROW_ON_ERROR );
		return array( $parts[0], $parts[1], $parts[2], $parts[3] ?? '' );
	}
}
