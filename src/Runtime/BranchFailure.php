<?php

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Runtime;

use InvalidArgumentException;
use RAN\UpdaterSupport\V1\FailureText;
use RuntimeException;
use Throwable;

/**
 * Single typed failure carrying a closed FailureReason, optional Outcome or
 * pre-fence host outcome code, screened detail, ambiguity, and cleanup state.
 */
final class BranchFailure extends RuntimeException {
	public const MAXIMUM_DETAIL_LENGTH = 64;

	public readonly Outcome|string|null $outcome;
	public readonly ?string $detail;

	/** @throws InvalidArgumentException When a string outcome fails /\A[a-z][a-z0-9_]{0,63}\z/D. */
	public function __construct(
		string $message = '',
		public readonly ?FailureReason $reason = null,
		Outcome|string|null $outcome = null,
		?string $detail = null,
		public readonly bool $ambiguous = false,
		public readonly bool $cleanup_failed = false,
		?Throwable $previous = null
	) {
		if ( is_string( $outcome ) ) {
			if ( 1 !== preg_match( '/\A[a-z][a-z0-9_]{0,63}\z/D', $outcome ) ) {
				throw new InvalidArgumentException( 'The branch failure outcome is invalid.' );
			}
			$outcome = Outcome::tryFrom( $outcome ) ?? $outcome;
		}
		$this->outcome = $outcome;
		$this->detail  = null === $detail ? null : self::screen_detail( $detail );
		parent::__construct( $message, 0, $previous );
	}

	/** Carry a closed pre-fence host outcome code through the runner. */
	public static function host_outcome( string $code, ?FailureReason $reason = null, ?string $detail = null, ?Throwable $previous = null ): self {
		return new self( $code, $reason, $code, $detail, false, false, $previous );
	}

	/** Signal an ambiguous lock or durability failure that must escape the runner. */
	public static function ambiguous( FailureReason $reason, string $message = '', ?Throwable $previous = null, bool $cleanup_failed = false ): self {
		return new self( '' !== $message ? $message : $reason->value, $reason, null, null, true, $cleanup_failed, $previous );
	}

	/** Preserve temp-cleanup failure when an ambiguous failure escapes without calling finish(). */
	public function with_cleanup_failed(): self {
		return new self( $this->getMessage(), $this->reason, $this->outcome, $this->detail, $this->ambiguous, true, $this->getPrevious() );
	}

	/**
	 * Find the nearest authoritative BranchFailure in an exception chain.
	 *
	 * Any ambiguous failure in the bounded chain takes precedence over non-ambiguous
	 * outer wrappers (preserving outer-over-inner ambiguous precedence); non-ambiguous
	 * chains prefer a primary reason or outcome over secondary CLEANUP_ALSO_FAILED wrappers.
	 */
	public static function find( Throwable $failure ): ?self {
		$primary = null;
		$cleanup = null;
		for ( $depth = 0; null !== $failure && $depth < 8; ++$depth, $failure = $failure->getPrevious() ) {
			if ( ! $failure instanceof self ) {
				continue;
			}
			if ( $failure->ambiguous ) {
				return $failure;
			}
			if ( null !== $failure->outcome || ( null !== $failure->reason && FailureReason::CLEANUP_ALSO_FAILED !== $failure->reason ) ) {
				$primary ??= $failure;
			} elseif ( FailureReason::CLEANUP_ALSO_FAILED === $failure->reason ) {
				$cleanup ??= $failure;
			}
		}
		return $primary ?? $cleanup;
	}

	/** Screen detail over the full raw string using the ASCII allow-list and FailureText::strict(). */
	public static function screen_detail( string $detail ): ?string {
		if ( 1 !== preg_match( '/\A[A-Za-z0-9 ._-]+\z/D', $detail ) ) {
			return null;
		}
		return FailureText::strict( $detail, self::MAXIMUM_DETAIL_LENGTH );
	}
}
