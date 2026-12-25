<?php

declare(strict_types=1);

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- Test-only stand-in for the exact foreign WordPress/Core class contract.
class WP_Theme {
	/** @var array<string,string> */
	public static array $themes = array( 'installed-parent' => '1.0.0' );
	/** @var array<string,bool> */
	public static array $network_allowed = array();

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

	public function is_allowed( string $check = 'both' ): bool {
		if ( 'network' === $check ) {
			return ! empty( self::$network_allowed[ $this->stylesheet ] );
		}
		return true;
	}

	/** @return array<string,bool> */
	public static function get_allowed_on_network(): array {
		return self::$network_allowed;
	}

	/** @param string|list<string> $stylesheets */
	public static function network_enable_theme( string|array $stylesheets ): void {
		foreach ( (array) $stylesheets as $stylesheet ) {
			self::$network_allowed[ $stylesheet ] = true;
		}
	}

	/** @param string|list<string> $stylesheets */
	public static function network_disable_theme( string|array $stylesheets ): void {
		foreach ( (array) $stylesheets as $stylesheet ) {
			unset( self::$network_allowed[ $stylesheet ] );
		}
	}
}
