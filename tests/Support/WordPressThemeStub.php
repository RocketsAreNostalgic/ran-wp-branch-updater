<?php

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- Test-only stand-in for the exact foreign WordPress/Core class contract.
class WP_Theme {
	/** @var array<string,string> */
	public static array $themes = array( 'installed-parent' => '1.0.0' );

	public function __construct( private readonly string $stylesheet = '' ) {}

	public function exists(): bool {
		return array_key_exists( $this->stylesheet, self::$themes );
	}

	public function cache_delete(): void {}

	public function get( string $header ): string|false {
		if ( 'Version' !== $header || ! $this->exists() ) {
			return false;
		}
		return self::$themes[ $this->stylesheet ];
	}
}
