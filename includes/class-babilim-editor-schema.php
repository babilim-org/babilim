<?php
/**
 * Shares editor input types and limits across callers so they agree on
 * accepted values. REST-specific argument callbacks stay with the routes.
 *
 * @package Babilim
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Babilim_Editor_Schema {
	const DEFAULTS = array( 'domain' => '', 'filter' => 'all', 'source' => '', 'sort' => 'default', 'search' => '', 'page' => 1 );

	/**
	 * @return array<string, array{type: string, enum?: list<string>, pattern?: string, minItems?: int, maxItems?: int, items?: array{type: string, maxLength: int}, maxLength?: int, minimum?: int, maximum?: int}>
	 */
	public static function props(): array {
		// The final lookahead requires the absolute end of input in both PCRE and ECMAScript.
		return array(
			'kind'   => array( 'type' => 'string', 'enum' => array( 'plugin', 'theme' ) ),
			'slug'   => array( 'type' => 'string', 'pattern' => '^[A-Za-z0-9_-]+(?![\s\S])' ),
			'domain' => array( 'type' => 'string', 'pattern' => '^[A-Za-z0-9_-]*(?![\s\S])' ),
			'locale' => array( 'type' => 'string', 'pattern' => '^[A-Za-z0-9_@-]+(?![\s\S])' ),
			'ref'    => array( 'type' => 'string', 'pattern' => '^[0-9a-f]{64}(?![\s\S])' ),
			'msgstr' => array(
				'type'     => 'array',
				'minItems' => 1,
				'maxItems' => 6,
				'items'    => array( 'type' => 'string', 'maxLength' => 65535 ),
			),
			'filter' => array( 'type' => 'string', 'enum' => Babilim_Editor::FILTERS ),
			'source' => array( 'type' => 'string', 'enum' => array_merge( array( '' ), Babilim_Editor::SOURCES ) ),
			'sort'   => array( 'type' => 'string', 'enum' => Babilim_Editor::SORTS ),
			'search' => array( 'type' => 'string', 'maxLength' => 200 ),
			'page'   => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 999999 ),
		);
	}

	/**
	 * @param string[]                     $required Property names from props().
	 * @param array<key-of<self::DEFAULTS>> $optional Property names with defaults.
	 * @return array{type: string, properties: array<string, array<string, mixed>>, required: string[], additionalProperties: bool}
	 */
	public static function object( array $required, array $optional = array() ): array {
		$props      = self::props();
		$properties = array();
		foreach ( $required as $name ) {
			$properties[ $name ] = $props[ $name ];
		}
		foreach ( $optional as $name ) {
			$properties[ $name ] = $props[ $name ] + array( 'default' => self::DEFAULTS[ $name ] );
		}
		return array(
			'type'                 => 'object',
			'properties'           => $properties,
			'required'             => $required,
			'additionalProperties' => false,
		);
	}
}
