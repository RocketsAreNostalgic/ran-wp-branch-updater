<?php

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\WordPress;

use InvalidArgumentException;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;

/** Bounded result of asking WordPress Core to install or update one package. */
final readonly class CorePackageExecutionResult {
	private ?string $detail;

	private function __construct( private ?FailureReason $failure, ?string $detail = null ) {
		$this->detail = null === $detail ? null : BranchFailure::screen_detail( $detail );
	}

	public static function succeeded(): self {
		return new self( null );
	}

	/**
	 * @param ?string $detail Optional untrusted display text; screened before recording.
	 * @throws InvalidArgumentException When $failure is not a core execution FailureReason.
	 */
	public static function failed( FailureReason $failure, ?string $detail = null ): self {
		if ( ! str_starts_with( $failure->value, 'core_' ) && FailureReason::FILESYSTEM_UNSUPPORTED !== $failure ) {
			throw new InvalidArgumentException( 'Core execution failure must use a core FailureReason.' );
		}
		return new self( $failure, $detail );
	}

	/** @phpstan-assert-if-false FailureReason $this->get_failure() */
	public function is_successful(): bool {
		return null === $this->failure;
	}

	public function get_failure(): ?FailureReason {
		return $this->failure;
	}

	public function get_detail(): ?string {
		return $this->detail;
	}
}
