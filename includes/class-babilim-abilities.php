<?php
/**
 * Exposes editor operations through the Abilities API, sharing the
 * editor's argument definitions and capability check with its REST routes.
 *
 * @package Babilim
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Babilim_Abilities {
	public static function register_category(): void {
		wp_register_ability_category(
			'babilim',
			array(
				'label'       => __( 'Babilim', 'babilim' ),
				'description' => __( 'Translations of the plugins and themes on this site.', 'babilim' ),
			)
		);
	}

	public static function register(): void {
		$read = array(
			'category'            => 'babilim',
			'permission_callback' => array( 'Babilim_Editor_Rest', 'allowed' ),
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
				'annotations'  => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
			),
		);
		wp_register_ability(
			'babilim/get-components',
			array(
				'label'            => __( 'List translatable plugins and themes', 'babilim' ),
				'description'      => __( 'Lists the installed plugins and themes with their text domains and the languages of this site.', 'babilim' ),
				'execute_callback' => array( __CLASS__, 'get_components' ),
			) + $read
		);
		wp_register_ability(
			'babilim/find-strings',
			array(
				'label'            => __( 'Find translation strings', 'babilim' ),
				'description'      => /* translators: "it" refers to the site's own translation file, which overrides the underlying translation. On the first save, Babilim takes over that file and the list then matches the translation shown on the site. */ __( 'Lists one page of the strings of one plugin or theme in one language, with each string\'s reference, original text, current translation and status. The result includes this site\'s unpublished drafts. Where this site has a translation file of its own that Babilim has not imported yet, the list shows the translation underneath it; they agree once the first change is saved.', 'babilim' ),
				'execute_callback' => array( __CLASS__, 'find_strings' ),
				'input_schema'     => Babilim_Editor_Schema::object( array( 'kind', 'slug', 'locale' ), array( 'domain', 'search', 'filter', 'source', 'sort', 'page' ) ),
			) + $read
		);
		$write = $read;
		$write['meta']['annotations']['readonly'] = false;
		wp_register_ability(
			'babilim/set-translation',
			array(
				'label'            => __( 'Set a translation', 'babilim' ),
				'description'      => __( 'Saves the translation of one string. Pass one text per plural form. The answer says whether the change is live; when it is not, it gives the reason. A text that fails the checks is refused with the problems found.', 'babilim' ),
				'execute_callback' => array( __CLASS__, 'set_translation' ),
				'input_schema'     => Babilim_Editor_Schema::object( array( 'kind', 'slug', 'locale', 'ref', 'msgstr' ), array( 'domain' ) ),
			) + $write
		);
		$destructive = array_replace_recursive( $write, array( 'meta' => array( 'annotations' => array( 'destructive' => true ) ) ) );
		wp_register_ability(
			'babilim/restore-translation',
			array(
				'label'            => __( 'Restore a translation', 'babilim' ),
				'description'      => __( 'Switches off this site\'s own translation of one string, so the translation underneath is used again. The text that was switched off stays in the string\'s history. The answer says whether the change is live.', 'babilim' ),
				'execute_callback' => array( __CLASS__, 'restore_translation' ),
				'input_schema'     => Babilim_Editor_Schema::object( array( 'kind', 'slug', 'locale', 'ref' ), array( 'domain' ) ),
			) + $destructive
		);
	}

	/** @return array|WP_Error */
	public static function get_components() {
		try {
			return Babilim::instance()->editor()->components();
		} catch ( \Throwable $e ) {
			return new WP_Error( 'babilim_failed', __( 'The editor could not complete that request.', 'babilim' ), array( 'status' => 500 ) );
		}
	}

	/**
	 * @param mixed $input Ability input.
	 * @return array|WP_Error
	 */
	public static function find_strings( $input = null ) {
		return self::scoped(
			$input,
			static function ( Babilim_Editor $editor, array $scope, array $input ): array {
				$query = array();
				foreach ( array( 'filter', 'source', 'sort', 'search' ) as $key ) {
					$query[ $key ] = is_string( $input[ $key ] ?? null ) ? $input[ $key ] : Babilim_Editor_Schema::DEFAULTS[ $key ];
				}
				$query['page'] = array_key_exists( 'page', $input ) ? $input['page'] : Babilim_Editor_Schema::DEFAULTS['page'];
				return $editor->strings( $scope, $query );
			}
		);
	}

	/**
	 * @param mixed $input Ability input.
	 * @return array{live:bool,reason:string}|WP_Error
	 */
	public static function set_translation( $input = null ) {
		$input  = (array) $input;
		$msgstr = $input['msgstr'] ?? null;
		if ( ! is_array( $msgstr ) ) {
			return self::invalid_msgstr();
		}
		foreach ( $msgstr as $form ) {
			if ( ! is_scalar( $form ) ) {
				return self::invalid_msgstr();
			}
		}
		return self::scoped(
			$input,
			static function ( Babilim_Editor $editor, array $scope, array $input ) use ( $msgstr ) {
				$ref = is_string( $input['ref'] ?? null ) ? $input['ref'] : '';
				return self::answer( $editor->save( $scope, $ref, array_values( array_map( 'strval', $msgstr ) ), false ) );
			}
		);
	}

	/**
	 * @param mixed $input Ability input.
	 * @return array{live:bool,reason:string}|WP_Error
	 */
	public static function restore_translation( $input = null ) {
		return self::scoped(
			$input,
			static function ( Babilim_Editor $editor, array $scope, array $input ) {
				$ref = is_string( $input['ref'] ?? null ) ? $input['ref'] : '';
				return self::answer( $editor->restore( $scope, $ref ) );
			}
		);
	}

	/**
	 * Reject scalar translations before core can coerce them to a list.
	 *
	 * @param bool|WP_Error $valid Core validation result.
	 * @param mixed         $input Original ability input.
	 * @param string        $name  Ability name.
	 * @return bool|WP_Error
	 */
	public static function validate_input( $valid, $input, $name ) {
		if ( true !== $valid || 'babilim/set-translation' !== $name ) {
			return $valid;
		}
		$input = (array) $input;
		return array_key_exists( 'msgstr', $input ) && ! is_array( $input['msgstr'] ) ? self::invalid_msgstr() : true;
	}

	private static function invalid_msgstr(): WP_Error {
		return new WP_Error( 'babilim_invalid_msgstr', __( 'The translation must be a list of texts, one per plural form.', 'babilim' ), array( 'status' => 400 ) );
	}

	/** @return array|WP_Error */
	private static function answer( Babilim_Result $r ) {
		$data = $r->data();
		if ( $r->is_ok() ) {
			return $data;
		}
		// Some clients only surface the error message.
		$message = $r->message();
		foreach ( array_unique( array_column( (array) ( $data['problems'] ?? array() ), 'message' ) ) as $problem ) {
			$message .= ' ' . $problem;
		}
		return new WP_Error( 'babilim_' . $r->code(), $message, array( 'status' => 400 ) + $data );
	}

	/**
	 * @param mixed    $input Ability input.
	 * @param callable $fn    Operation on a valid editor scope.
	 * @return array|WP_Error
	 */
	private static function scoped( $input, callable $fn ) {
		try {
			$input  = (array) $input;
			$editor = Babilim::instance()->editor();
			$scope  = $editor->scope(
				is_string( $input['kind'] ?? null ) ? $input['kind'] : '',
				is_string( $input['slug'] ?? null ) ? $input['slug'] : '',
				is_string( $input['domain'] ?? null ) ? $input['domain'] : Babilim_Editor_Schema::DEFAULTS['domain'],
				is_string( $input['locale'] ?? null ) ? $input['locale'] : ''
			);
			if ( null === $scope ) {
				return new WP_Error( 'babilim_unknown_component', __( 'That plugin, theme, text domain or language is not available here.', 'babilim' ), array( 'status' => 404 ) );
			}
			return $fn( $editor, $scope, $input );
		} catch ( \Throwable $e ) {
			return new WP_Error( 'babilim_failed', __( 'The editor could not complete that request.', 'babilim' ), array( 'status' => 500 ) );
		}
	}
}
