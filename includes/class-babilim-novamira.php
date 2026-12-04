<?php
/**
 * Exposes the bundled operator manual when Novamira looks up skills.
 *
 * @package Babilim
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Babilim_Novamira {
	/**
	 * @param array<mixed> $sources Sources already registered by other providers.
	 * @return array<mixed>
	 */
	public static function add_source( array $sources ): array {
		return $sources + array(
			'babilim' => array(
				'id'       => 'babilim',
				'priority' => 10,
				'label'    => 'Babilim',
				'loader'   => static function (): array {
					return self::load( BABILIM_DIR . 'skills/babilim.md' );
				},
			),
		);
	}

	/**
	 * @param string $path Local path to the bundled manual.
	 * @return array<int,array{slug:string,name:string,description:string,content:string,read_mode:bool}>
	 */
	public static function load( string $path ): array {
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return array();
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The asset may disappear before the read.
		$content = @file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read a fixed local asset without initializing WP_Filesystem.
		if ( false === $content || '' === trim( $content ) ) {
			return array();
		}
		return array(
			array(
				'slug'        => 'babilim',
				'name'        => 'Manage translations with Babilim',
				'description' => 'Check plugin and theme translations, manage language packs, edit text, and import Loco Translate custom translations.',
				'content'     => $content,
				'read_mode'   => true,
			),
		);
	}
}
