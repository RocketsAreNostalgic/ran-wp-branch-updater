<?php
/**
 * Configurable BranchHost test double for standalone and installed deployment proofs.
 *
 * Records lifecycle events, call counts, and terminal outcomes while allowing callers
 * to supply target snapshots, lock runners, and deterministic failures via named arguments.
 */

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Tests\Support;

use Closure;
use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Contract\BranchHost;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\WordPress\WordPressUpdaterLock;
use Throwable;

/**
 * Reusable BranchHost test double with typed phase overrides, event recording, and fault injection.
 */
final class ConfigurableBranchHost implements BranchHost {
	/** @var list<string> */
	public array $events = array();

	public int $lock_calls                = 0;
	public int $fence_calls               = 0;
	public int $finish_calls              = 0;
	public int $verify_calls              = 0;
	public int $adopt_calls               = 0;
	public ?string $adopted_identifier    = null;
	public Outcome|string|null $outcome   = null;
	public ?FailureReason $reason         = null;
	public ?string $detail                = null;
	public bool $cleanup_failed           = false;
	public ?PreparedArchive $last_archive = null;

	private int $policy_calls = 0;

	/** @var Closure(): PreparedArchive */
	private Closure $acquire;

	/**
	 * @param PreparedArchive|(Closure(): PreparedArchive)                                                                                              $archive
	 * @param array{identifier:string,version:string,active:bool,network_active?:bool}|null                                                             $pre_lock
	 * @param array{identifier:string,version:string,active:bool,network_active?:bool}|null                                                             $locked
	 * @param array{identifier:string,version:string,active:bool,network_active?:bool}|null                                                             $installed
	 * @param array{identifier:string,version:string,active:bool,network_active?:bool}|null                                                             $restored
	 * @param (Closure('pre_lock'|'locked'|'installed'|'restored'): (?array{identifier:string,version:string,active:bool,network_active?:bool}))|null   $read_target
	 * @param (Closure(?PreparedArchive): void)|null                                                                                                    $before_lock
	 * @param array<string,Throwable>                                                                                                                   $read_failures
	 */
	public function __construct(
		PreparedArchive|Closure $archive,
		private ?array $pre_lock = array(
			'identifier' => 'demo/demo.php',
			'version'    => '1.0.0',
			'active'     => false,
		),
		private ?array $locked = array(
			'identifier' => 'demo/demo.php',
			'version'    => '1.0.0',
			'active'     => false,
		),
		private ?array $installed = array(
			'identifier' => 'demo/demo.php',
			'version'    => '1.2.3',
			'active'     => false,
		),
		private ?array $restored = array(
			'identifier' => 'demo/demo.php',
			'version'    => '1.0.0',
			'active'     => false,
		),
		private ?Closure $read_target = null,
		private bool $adopt = true,
		private ?WordPressUpdaterLock $lock = null,
		private ?Closure $before_lock = null,
		private ?Throwable $acquire_failure = null,
		private ?Throwable $head_failure = null,
		private ?Throwable $policy_failure = null,
		private ?Throwable $lock_failure = null,
		private ?Throwable $record_failure = null,
		private ?Throwable $fence_failure = null,
		private ?Throwable $finish_failure = null,
		private array $read_failures = array(),
	) {
		$this->acquire = $archive instanceof PreparedArchive
			? static fn (): PreparedArchive => $archive
			: $archive;
	}

	public function acquire_archive(): PreparedArchive {
		$this->events[] = 'host.acquire';
		if ( null !== $this->acquire_failure ) {
			throw $this->acquire_failure;
		}
		$this->last_archive = ( $this->acquire )();
		return $this->last_archive;
	}

	public function verify_current_head(): void {
		++$this->verify_calls;
		$this->events[] = 'host.verify_head';
		if ( null !== $this->head_failure ) {
			throw $this->head_failure;
		}
	}

	public function read_target( string $phase ): ?array {
		$this->events[] = 'host.read:' . $phase;
		if ( isset( $this->read_failures[ $phase ] ) ) {
			throw $this->read_failures[ $phase ];
		}
		if ( null !== $this->read_target ) {
			return ( $this->read_target )( $phase );
		}
		return match ( $phase ) {
			'pre_lock'  => $this->pre_lock,
			'locked'    => $this->locked,
			'installed' => $this->installed,
			'restored'  => $this->restored,
		};
	}

	public function assert_mutation_allowed(): void {
		++$this->policy_calls;
		$this->events[] = 1 === $this->policy_calls ? 'host.policy.initial' : 'host.policy.locked';
		if ( 1 === $this->policy_calls && null !== $this->policy_failure ) {
			throw $this->policy_failure;
		}
	}

	public function adopt_managed( string $identifier ): bool {
		++$this->adopt_calls;
		$this->adopted_identifier = $identifier;
		$this->events[]           = 'host.adopt:' . $identifier;
		return $this->adopt;
	}

	public function with_lock( callable $operation ): mixed {
		++$this->lock_calls;
		$this->events[] = 'host.lock.enter';
		if ( null !== $this->before_lock ) {
			( $this->before_lock )( $this->last_archive );
		}
		if ( null !== $this->lock_failure ) {
			throw $this->lock_failure;
		}
		try {
			return null !== $this->lock ? $this->lock->run( $operation ) : $operation();
		} finally {
			$this->events[] = 'host.lock.exit';
		}
	}

	public function record_resolved_ref( string $ref ): void {
		$this->events[] = 'host.resolved:' . $ref;
		if ( null !== $this->record_failure ) {
			throw $this->record_failure;
		}
	}

	public function mark_mutation_started(): void {
		++$this->fence_calls;
		$this->events[] = 'host.fence';
		if ( null !== $this->fence_failure ) {
			throw $this->fence_failure;
		}
	}

	public function finish( Outcome|string $outcome, ?FailureReason $reason = null, ?string $detail = null, bool $cleanup_failed = false ): void {
		++$this->finish_calls;
		$label                = $outcome instanceof Outcome ? $outcome->value : $outcome;
		$this->events[]       = 'host.finish:' . $label;
		$this->outcome        = $outcome;
		$this->reason         = $reason;
		$this->detail         = $detail;
		$this->cleanup_failed = $cleanup_failed;
		if ( null !== $this->finish_failure ) {
			throw $this->finish_failure;
		}
	}
}
