<?php
/**
 * Unit tests for WordPressUpdaterLock scoping across single-site, multisite, and multi-network installs.
 *
 * Covers options-table selection, core_updater.lock respect, cache invalidation, token pinning
 * across site switches, unsafe $wpdb->base_prefix fail-closed handling, and retain_lock() signals.
 */

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Tests;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Tests\Support\LockScopeDatabase;
use RAN\WPBranchUpdater\V1\Tests\Support\LockScopeState;
use RAN\WPBranchUpdater\V1\Tests\Support\WordPressStubState;
use RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock;
use ReflectionProperty;
use RuntimeException;

final class UpdaterLockScopeTest extends TestCase {
	private bool $had_wpdb               = false;
	private mixed $prior_wpdb            = null;
	private bool $had_wp_object_cache    = false;
	private mixed $prior_wp_object_cache = null;
	private string $stale                = '';

	#[Before]
	protected function set_up(): void {
		require_once __DIR__ . '/Support/wordpress-lock-scope-stubs.php';

		$this->had_wpdb              = array_key_exists( 'wpdb', $GLOBALS );
		$this->prior_wpdb            = $this->had_wpdb ? $GLOBALS['wpdb'] : null;
		$this->had_wp_object_cache   = array_key_exists( 'wp_object_cache', $GLOBALS );
		$this->prior_wp_object_cache = $this->had_wp_object_cache ? $GLOBALS['wp_object_cache'] : null;

		unset( $GLOBALS['wp_object_cache'] );
		WordPressStubState::reset();
		LockScopeState::reset( false );
		WordPressUpdaterLock::clear_retained_lock();
		$this->stale = ( time() - 7200 ) . '.' . str_repeat( '1', 27 );
	}

	#[After]
	protected function tear_down(): void {
		if ( $this->had_wpdb ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore prior $wpdb global state.
			$GLOBALS['wpdb'] = $this->prior_wpdb;
		} else {
			unset( $GLOBALS['wpdb'] );
		}
		if ( $this->had_wp_object_cache ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore prior $wp_object_cache global state.
			$GLOBALS['wp_object_cache'] = $this->prior_wp_object_cache;
		} else {
			unset( $GLOBALS['wp_object_cache'] );
		}
		WordPressStubState::reset();
		LockScopeState::reset( false );
		WordPressUpdaterLock::clear_retained_lock();
	}

	public function test_single_site_acquire_verify_release_reclaim_and_core_lock_guards(): void {
		LockScopeState::reset( false );
		$database          = $this->make_database( true );
		$database->options = 'custom_options';
		$this->use_database( $database );

		$lock  = new WordPressUpdaterLock();
		$token = $lock->acquire();
		self::assertSame( array( 'custom_options' => $token ), $database->rows );
		self::assertSame( $token, $lock->current_token() );
		self::assertTrue( $lock->verify( $token ) );
		self::assertFalse( $lock->verify( $this->stale ) );

		$database->failing_table = 'custom_options';
		$failure                 = $this->capture_failure( static fn () => $lock->verify( $token ) );
		self::assertNotNull( $failure );
		self::assertSame( array( true, FailureReason::LOCK_STORAGE ), array( $failure->ambiguous, $failure->reason ) );

		$database->last_error      = '';
		$verify_cause              = new RuntimeException( 'Fixture verify query failure.' );
		$database->get_row_failure = $verify_cause;
		$failure                   = $this->capture_failure( static fn () => $lock->verify( $token ) );
		self::assertNotNull( $failure );
		self::assertSame( array( true, FailureReason::LOCK_STORAGE, $verify_cause ), array( $failure->ambiguous, $failure->reason, $failure->getPrevious() ) );

		self::assertSame( self::cached_keys( 1 ), LockScopeState::$deleted );
		self::assertFalse( $lock->release( $this->stale ) );
		self::assertSame( $token, $lock->current_token() );
		self::assertTrue( $lock->release( $token ) );
		self::assertSame( array(), $database->rows );
		self::assertFalse( $lock->verify( $token ) );

		$database->rows['custom_options'] = $this->stale;
		$reclaimed                        = $lock->acquire();
		self::assertNotSame( $this->stale, $reclaimed );
		self::assertTrue( $lock->release( $reclaimed ) );
		self::assertSame( array( 'custom_options' ), array_values( array_unique( $database->tables ) ) );

		$database->core_rows['custom_options'] = (string) time();
		$live_core                             = $this->capture_failure( static fn () => $lock->acquire() );
		self::assertNotNull( $live_core );
		self::assertSame( array( false, FailureReason::CORE_LOCK_HELD, array() ), array( $live_core->ambiguous, $live_core->reason, $database->rows ) );

		$database->core_rows['custom_options'] = 'corrupt-core-lock';
		$corrupt_core                          = $this->capture_failure( static fn () => $lock->acquire() );
		self::assertNotNull( $corrupt_core );
		self::assertSame( array( false, FailureReason::CORE_LOCK_INVALID, array( 'custom_options' => 'corrupt-core-lock' ) ), array( $corrupt_core->ambiguous, $corrupt_core->reason, $database->core_rows ) );

		$expired_core                          = (string) ( time() - WordPressUpdaterLock::CORE_TIMEOUT );
		$database->core_rows['custom_options'] = $expired_core;
		$after_expired                         = $lock->acquire();
		self::assertTrue( $lock->release( $after_expired ) );
		self::assertSame( array( 'custom_options' => $expired_core ), $database->core_rows );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_site_switch_fallback_clears_main_site_cache_with_and_without_wp_cache_switch_to_blog(): void {
		self::assertFalse( function_exists( 'wp_cache_switch_to_blog' ) );
		LockScopeState::reset( true, 2, array( 1 => 5 ) );
		$this->use_database( $this->make_database( true ) );
		$lock = new WordPressUpdaterLock();

		foreach ( array( 'missing function', 'WordPress 7.0 compatibility function' ) as $label ) {
			LockScopeState::enter( 2 );
			$token = $lock->acquire();
			self::assertSame( self::cached_keys( 5 ), LockScopeState::$deleted, $label );
			self::assertSame( array( 2, 2 ), array( LockScopeState::$blog_id, LockScopeState::$cache_blog_id ), $label );
			self::assertTrue( $lock->release( $token ), $label );
			if ( ! function_exists( 'wp_cache_switch_to_blog' ) ) {
				require_once __DIR__ . '/Support/wordpress-cache-switch-stub.php';
				self::assertTrue( function_exists( 'wp_cache_switch_to_blog' ) );
			}
		}
	}

	/** @param array<int, int> $main_sites */
	#[DataProvider( 'multisite_scope_cases' )]
	public function test_multisite_and_multi_network_share_main_network_main_site_row( array $main_sites, int $main_site, string $table ): void {
		$this->enable_cache_switch();

		foreach ( array( true, false ) as $with_blog_prefix ) {
			$database = $this->make_database( $with_blog_prefix );
			$case     = $table . ' (prefix=' . ( $with_blog_prefix ? 'method' : 'base' ) . ')';
			LockScopeState::reset( true, 2, $main_sites );
			$database->options = 'wp_2_options';
			$this->use_database( $database );

			$owner = new WordPressUpdaterLock();
			$other = new WordPressUpdaterLock();
			$token = $owner->acquire();
			self::assertSame( array( $table => $token ), $database->rows, $case );
			self::assertSame( array( self::cached_keys( $main_site ), 2 ), array( LockScopeState::$deleted, LockScopeState::$cache_blog_id ), $case );

			LockScopeState::enter( 3 );
			$database->options = 'wp_3_options';
			$held              = $this->capture_failure( static fn () => $other->acquire() );
			self::assertNotNull( $held, $case );
			self::assertSame( array( false, FailureReason::LOCK_HELD ), array( $held->ambiguous, $held->reason ), $case );
			self::assertSame( array( $token, array() ), array( $other->current_token(), LockScopeState::$deleted ), $case );
			self::assertTrue( $owner->release( $token ), $case );
			self::assertSame( array(), $database->rows, $case );

			$native                   = (string) time();
			$database->rows[ $table ] = $native;
			$native_held              = $this->capture_failure( static fn () => $other->acquire() );
			self::assertNotNull( $native_held, $case );
			self::assertSame( array( FailureReason::LOCK_HELD, $native ), array( $native_held->reason, $other->current_token() ), $case );

			$database->rows[ $table ] = $this->stale;
			self::assertSame( array( null, array( $table => $this->stale ) ), array( $other->current_token(), $database->rows ), $case );
			self::assertTrue( $other->release( $other->acquire() ), $case );

			LockScopeState::enter( $main_site );
			$database->options = $table;
			self::assertTrue( $owner->release( $owner->acquire() ), $case );
			self::assertSame( array_merge( self::cached_keys( $main_site ), self::cached_keys( $main_site ) ), LockScopeState::$deleted, $case );
			self::assertSame( array( $table ), array_values( array_unique( $database->tables ) ), $case );
		}
	}

	/** @return array<string,array{0:array<int,int>,1:int,2:string}> */
	public static function multisite_scope_cases(): array {
		return array(
			'main_site_1'           => array( array( 1 => 1 ), 1, 'wp_options' ),
			'main_site_5'           => array( array( 1 => 5 ), 5, 'wp_5_options' ),
			'main_site_5_network_2' => array(
				array(
					1 => 5,
					2 => 3,
				),
				5,
				'wp_5_options',
			),
		);
	}

	public function test_acquired_token_pins_scope_across_site_and_network_switches(): void {
		$this->enable_cache_switch();

		$database = $this->setup_switched_network();
		$foreign  = $database->rows;
		$this->use_database( $database );
		$lock  = new WordPressUpdaterLock();
		$token = $lock->acquire();
		$this->switch_network( $database );
		self::assertSame( $token, $lock->current_token() );
		self::assertTrue( $lock->release( $token ) );
		self::assertSame( $foreign, $database->rows );
		self::assertSame( array( self::cached_keys( 5 ), 3 ), array( LockScopeState::$deleted, LockScopeState::$cache_blog_id ) );
		self::assertSame( $foreign['wp_7_options'], $lock->current_token() );

		$database = $this->setup_switched_network();
		$foreign  = $database->rows;
		$this->use_database( $database );
		$result = $lock->run(
			function () use ( $database ): int {
				$this->switch_network( $database );
				return 42;
			}
		);
		self::assertSame( array( 42, $foreign ), array( $result, $database->rows ) );

		$database    = $this->setup_switched_network();
		$replacement = time() . '.' . str_repeat( '2', 27 );
		$this->use_database( $database );
		$lost = $this->capture_failure(
			fn () => $lock->run(
				function () use ( $database, $replacement ): void {
					$this->switch_network( $database );
					$database->rows['wp_5_options'] = $replacement;
				}
			)
		);
		self::assertNotNull( $lost );
		self::assertSame( array( true, FailureReason::LOCK_RELEASE ), array( $lost->ambiguous, $lost->reason ) );
		self::assertSame( array( $replacement, $foreign, array() ), array( $database->rows['wp_5_options'], self::other_rows( $database ), LockScopeState::$deleted ) );

		$database = $this->setup_switched_network();
		$this->use_database( $database );
		$token = $lock->acquire();
		$this->switch_network( $database );
		$database->failing_table = 'wp_5_options';
		$release_err             = $this->capture_failure( static fn () => $lock->release( $token ) );
		self::assertNotNull( $release_err );
		self::assertSame( array( true, FailureReason::LOCK_STORAGE ), array( $release_err->ambiguous, $release_err->reason ) );
		self::assertSame( array( $token, $foreign ), array( $database->rows['wp_5_options'], self::other_rows( $database ) ) );
		self::assertTrue( $lock->release( $token ) );
		self::assertSame( $foreign, $database->rows );

		$database = $this->setup_switched_network();
		$this->use_database( $database );
		$abandoned = new WordPressUpdaterLock();
		$abandoned->acquire();
		unset( $database->rows['wp_5_options'] );
		$this->switch_network( $database );
		self::assertSame( $foreign['wp_7_options'], $abandoned->current_token() );
	}

	public function test_cache_and_cache_switch_failures_report_ambiguous_lock_storage_and_restore_scope(): void {
		$this->enable_cache_switch();

		foreach ( array( 'cache_failure', 'switch_failure' ) as $kind ) {
			$database = $this->setup_switched_network();
			$foreign  = $database->rows;
			$this->use_database( $database );
			$lock  = new WordPressUpdaterLock();
			$cause = new RuntimeException( 'Fixture cache failure.' );
			$token = $lock->acquire();

			$this->arm_cache_failure( $kind, $cause );
			$release_err = $this->capture_failure( static fn () => $lock->release( $token ) );
			self::assertNotNull( $release_err, $kind );
			self::assertSame( array( true, FailureReason::LOCK_STORAGE, $cause ), array( $release_err->ambiguous, $release_err->reason, $release_err->getPrevious() ), $kind );
			self::assertSame( array( 2, $foreign ), array( LockScopeState::$cache_blog_id, $database->rows ), $kind );

			$this->arm_cache_failure( $kind, $cause );
			$acquire_err = $this->capture_failure( static fn () => $lock->acquire() );
			self::assertNotNull( $acquire_err, $kind );
			self::assertSame( array( true, FailureReason::LOCK_STORAGE, 2 ), array( $acquire_err->ambiguous, $acquire_err->reason, LockScopeState::$cache_blog_id ), $kind );
		}
	}

	public function test_stale_takeover_stays_in_read_table_and_preserves_retry_and_first_token_scopes(): void {
		$this->enable_cache_switch();
		$stale = $this->stale;

		$database                       = $this->setup_switched_network();
		$database->rows['wp_5_options'] = $stale;
		$database->rows['wp_7_options'] = $stale;
		$this->use_database( $database );
		$override = new class() extends WordPressUpdaterLock {
			public function release( string $token ): bool {
				LockScopeState::$main_network = 2;
				return parent::release( $token );
			}
		};
		$token    = $override->acquire();
		self::assertSame( array( $token, $stale ), array( $database->rows['wp_5_options'], $database->rows['wp_7_options'] ) );

		$database                       = $this->setup_switched_network();
		$foreign                        = self::other_rows( $database );
		$database->rows['wp_5_options'] = $stale;
		$this->use_database( $database );
		$failing_override = new class( $database ) extends WordPressUpdaterLock {
			public function __construct( private LockScopeDatabase $database ) {}

			public function release( string $token ): bool {
				if ( 1 === LockScopeState::$main_network ) {
					$this->database->failing_table = 'wp_5_options';
				}
				return parent::release( $token );
			}
		};
		$this->hold_stale_scope( $failing_override );
		$takeover_err = $this->capture_failure( static fn () => $failing_override->acquire() );
		self::assertNotNull( $takeover_err );
		self::assertSame( array( true, FailureReason::LOCK_STORAGE ), array( $takeover_err->ambiguous, $takeover_err->reason ) );
		$this->switch_network( $database );
		self::assertTrue( $failing_override->release( $stale ) );
		self::assertSame( $foreign, $database->rows );

		$database                       = $this->setup_switched_network();
		$database->rows['wp_5_options'] = $stale;
		$database->rows['wp_7_options'] = $stale;
		$this->use_database( $database );
		$lock = new WordPressUpdaterLock();
		$this->hold_stale_scope( $lock );
		$this->switch_network( $database );
		$replaced = $lock->acquire();
		self::assertSame( array( $replaced, $stale ), array( $database->rows['wp_7_options'], $database->rows['wp_5_options'] ) );
		self::assertSame( self::cached_keys( 7 ), array_values( array_unique( LockScopeState::$deleted ) ) );
		self::assertTrue( $lock->release( $stale ) );
	}

	public function test_unresolved_main_site_or_unsafe_prefix_fails_closed_before_touching_tables(): void {
		$this->enable_cache_switch();
		$bad_prefix              = $this->make_database( true );
		$bad_prefix->base_prefix = 'wp_`; DROP';
		$bad_base                = $this->make_database( false );
		$bad_base->base_prefix   = "wp_\n";
		$no_prefix               = new class() {
			public string $options    = 'wp_options';
			public string $last_error = '';
		};

		foreach ( array(
			'unavailable database'    => array( null, 1, array( 1 => 1 ), null ),
			'invalid site prefix'     => array( $bad_prefix, 1, array( 1 => 1 ), null ),
			'invalid base prefix'     => array( $bad_base, 1, array( 1 => 1 ), null ),
			'missing prefix'          => array( $no_prefix, 1, array( 1 => 1 ), null ),
			'unresolved main site'    => array( $this->make_database( true ), 1, array( 1 => 0 ), null ),
			'unresolved main network' => array( $this->make_database( true ), 0, array( 0 => 3 ), null ),
			'throwing network lookup' => array( $this->make_database( true ), 1, array( 1 => 1 ), new RuntimeException( 'Fixture network failure.' ) ),
		) as $label => [ $database, $main_network, $main_sites, $network_failure ] ) {
			LockScopeState::reset( true, 2, $main_sites );
			LockScopeState::$main_network    = $main_network;
			LockScopeState::$network_failure = $network_failure;
			$this->use_database( $database );

			$lock       = new WordPressUpdaterLock();
			$live_token = time() . '.' . str_repeat( '9', 27 );
			foreach ( array(
				static fn () => $lock->acquire(),
				static fn () => $lock->current_token(),
				static fn () => $lock->verify( $live_token ),
				fn () => $lock->release( $this->stale ),
			) as $operation ) {
				$failure = $this->capture_failure( $operation );
				self::assertNotNull( $failure, $label );
				self::assertSame( array( true, FailureReason::LOCK_STORAGE ), array( $failure->ambiguous, $failure->reason ), $label );
			}
			if ( $database instanceof LockScopeDatabase ) {
				self::assertSame( array(), $database->tables, $label );
			}
		}
	}

	public function test_retain_lock_signals_and_nested_run_refusal_preservation(): void {
		LockScopeState::reset( false );
		$retain_db = $this->make_database( true );
		$this->use_database( $retain_db );

		WordPressUpdaterLock::clear_retained_lock();
		self::assertFalse( WordPressUpdaterLock::take_retained_lock() );
		WordPressUpdaterLock::retain_lock();
		self::assertTrue( WordPressUpdaterLock::take_retained_lock() );
		self::assertFalse( WordPressUpdaterLock::take_retained_lock() );
		WordPressUpdaterLock::retain_lock();
		WordPressUpdaterLock::clear_retained_lock();
		self::assertFalse( WordPressUpdaterLock::take_retained_lock() );

		$outer_lock = new WordPressUpdaterLock();
		$nested_ref = false;
		$outer_lock->run(
			static function () use ( $outer_lock, &$nested_ref ): void {
				WordPressUpdaterLock::retain_lock();
				try {
					$outer_lock->run( static fn (): int => 1 );
				} catch ( BranchFailure $err ) {
					$nested_ref = FailureReason::LOCK_HELD === $err->reason;
				}
			}
		);
		self::assertTrue( $nested_ref );
		self::assertArrayHasKey( 'wp_options', $retain_db->rows );
	}

	private function enable_cache_switch(): void {
		require_once __DIR__ . '/Support/wordpress-cache-switch-stub.php';
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test fixture models WordPress $wp_object_cache global.
		$GLOBALS['wp_object_cache'] = new class() {
			public function switch_to_blog( int $blog_id ): void {
				LockScopeState::$cache_blog_id = $blog_id;
				$failure                       = LockScopeState::$switch_failure;
				if ( null !== $failure ) {
					LockScopeState::$switch_failure = null;
					throw $failure;
				}
			}
		};
	}

	private function use_database( ?object $database ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test fixture models WordPress $wpdb global.
		$GLOBALS['wpdb'] = $database;
	}

	private function make_database( bool $with_blog_prefix ): LockScopeDatabase {
		if ( ! $with_blog_prefix ) {
			return new LockScopeDatabase();
		}
		return new class() extends LockScopeDatabase {
			public function get_blog_prefix( int $blog_id ): string {
				return $this->base_prefix . ( 1 === $blog_id ? '' : $blog_id . '_' );
			}
		};
	}

	private function setup_switched_network(): LockScopeDatabase {
		LockScopeState::reset(
			true,
			2,
			array(
				1 => 5,
				2 => 7,
			)
		);
		$database                       = $this->make_database( true );
		$database->options              = 'wp_2_options';
		$database->rows['wp_3_options'] = 'site-3-row';
		$database->rows['wp_7_options'] = (string) time();
		return $database;
	}

	private function switch_network( LockScopeDatabase $database ): void {
		LockScopeState::$main_network = 2;
		LockScopeState::enter( 3 );
		$database->options = 'wp_3_options';
	}

	private function arm_cache_failure( string $kind, RuntimeException $cause ): void {
		if ( 'cache_failure' === $kind ) {
			LockScopeState::$cache_failure = $cause;
		} else {
			LockScopeState::$switch_failure = $cause;
		}
	}

	private function hold_stale_scope( WordPressUpdaterLock $holder ): void {
		( new ReflectionProperty( WordPressUpdaterLock::class, 'acquired_scopes' ) )->setValue(
			$holder,
			array(
				$this->stale => array(
					'table'   => 'wp_5_options',
					'site_id' => 5,
				),
			)
		);
	}

	/** @param callable(): mixed $operation */
	private function capture_failure( callable $operation ): ?BranchFailure {
		try {
			$operation();
		} catch ( BranchFailure $failure ) {
			return $failure;
		}
		return null;
	}

	/** @return list<string> */
	private static function cached_keys( int $blog_id ): array {
		return array( $blog_id . ':options:auto_updater.lock', $blog_id . ':options:notoptions' );
	}

	/** @return array<string, string> */
	private static function other_rows( LockScopeDatabase $database ): array {
		return array_diff_key( $database->rows, array( 'wp_5_options' => true ) );
	}
}
