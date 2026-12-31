<?php
/**
 * Standalone WP_Upgrader stand-in for synchronous and fatal-shutdown temp-backup recovery tests.
 *
 * Aliased to WP_Upgrader only inside isolated standalone WordPress executor tests and child probes
 * so installed WordPress proofs continue using real WordPress Core classes.
 */

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Tests\Support;

use WP_Error;

/**
 * Controllable WP_Upgrader stand-in recording temp-backup restore, delete, and maintenance calls.
 */
class FatalUpgraderStub {
	public mixed $result = null;
	/** @var list<array{slug:string,src:string,dir:string}> */
	protected array $temp_backups = array();
	/** @var list<array{slug:string,src:string,dir:string}> */
	protected array $temp_restores   = array();
	public bool $restore_should_fail = false;
	public bool $restore_should_exit = false;
	public bool $delete_should_exit  = false;
	public int $restore_calls        = 0;
	public int $delete_calls         = 0;
	public int $maintenance_clears   = 0;
	public int $maintenance_enables  = 0;
	/** @var list<string> */
	public array $events = array();

	/** @param list<array{slug:string,src:string,dir:string}> $backups */
	public function seed_temp_backups( array $backups ): void {
		$this->temp_backups = $backups;
	}

	/** @param list<array{slug:string,src:string,dir:string}> $restores */
	public function seed_temp_restores( array $restores ): void {
		$this->temp_restores = $restores;
	}

	/** @param array<int,array<string,string>> $temp_backups */
	public function restore_temp_backup( array $temp_backups = array() ): bool|WP_Error {
		++$this->restore_calls;
		$this->events[] = 'restore';
		if ( $this->restore_should_exit ) {
			exit( 1 );
		}
		$targets = array() === $temp_backups ? $this->temp_restores : $temp_backups;
		if ( array() === $targets ) {
			return false;
		}
		if ( $this->restore_should_fail ) {
			return new WP_Error( 'temp_backup_restore_failed', 'simulated failure' );
		}
		return true;
	}

	/** @param array<int,array<string,string>> $temp_backups */
	public function delete_temp_backup( array $temp_backups = array() ): bool|WP_Error {
		unset( $temp_backups );
		++$this->delete_calls;
		$this->events[] = 'delete';
		if ( $this->delete_should_exit ) {
			exit( 1 );
		}
		return true;
	}

	public function maintenance_mode( bool $enable = false ): void {
		if ( ! defined( 'ABSPATH' ) ) {
			return;
		}
		if ( $enable ) {
			++$this->maintenance_enables;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Re-create synthetic fixture maintenance marker.
			file_put_contents( ABSPATH . '.maintenance', '<?php $upgrading = ' . time() . ';' );
			return;
		}
		if ( is_file( ABSPATH . '.maintenance' ) ) {
			++$this->maintenance_clears;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clear synthetic fixture maintenance marker.
			unlink( ABSPATH . '.maintenance' );
		}
	}
}
