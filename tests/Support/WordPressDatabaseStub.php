<?php
/**
 * Scripted queue wpdb double for WordPress lock contention and crash-recovery tests.
 *
 * Returns scripted INSERT/DELETE counts and auto_updater.lock / core_updater.lock row values
 * while recording executed SQL statements for post-run assertions.
 */

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Tests\Support;

use Throwable;

/**
 * Queue-driven wpdb double used by FailureReasonsWordPressTest and its isolated child probes.
 */
final class WordPressDatabaseStub {
	public string $options             = 'wp_options';
	public string $last_error          = '';
	public ?Throwable $query_failure   = null;
	public ?Throwable $get_row_failure = null;
	public ?Throwable $prepare_failure = null;
	/** @var list<int|false> */
	public array $inserts = array();
	/** @var list<int|false> */
	public array $deletes = array();
	/** @var list<string|null> */
	public array $stored = array();
	/** @var list<string|null> */
	public array $core_stored = array();
	/** @var list<string> */
	public array $queries = array();

	public function delete_query_count(): int {
		return count( array_filter( $this->queries, static fn ( string $sql ): bool => str_starts_with( $sql, 'DELETE ' ) ) );
	}

	public function prepare( string $query, mixed ...$arguments ): string {
		if ( null !== $this->prepare_failure ) {
			$failure               = $this->prepare_failure;
			$this->prepare_failure = null;
			throw $failure;
		}
		return $query . ' ' . implode( ' ', array_map( 'strval', $arguments ) );
	}

	public function query( string $sql ): int|false {
		$this->queries[] = $sql;
		if ( null !== $this->query_failure ) {
			$failure             = $this->query_failure;
			$this->query_failure = null;
			throw $failure;
		}
		return ( str_starts_with( $sql, 'INSERT' ) ? array_shift( $this->inserts ) : array_shift( $this->deletes ) ) ?? false;
	}

	public function get_row( string $sql ): ?object {
		$this->queries[] = $sql;
		if ( null !== $this->get_row_failure ) {
			$failure               = $this->get_row_failure;
			$this->get_row_failure = null;
			throw $failure;
		}
		$value = str_contains( $sql, 'core_updater.lock' ) ? array_shift( $this->core_stored ) : array_shift( $this->stored );
		return null === $value ? null : (object) array( 'option_value' => $value );
	}
}
