<?php
/**
 * The strings of one component's text domain and which source currently
 * supplies each translation -- the data behind the editor's string list.
 *
 * What it does: unions every string found in (1) the Babilim build installed
 * for the locale (`.mo`, per-script or legacy `.json`, and the build's `.po` kept in
 * `_versions/`), (2) the WordPress.org language pack in WP_LANG_DIR, and
 * (3) the files the component ships (`*.pot`, `.po`, `.mo`), keyed by
 * Babilim_Translation_Search::ref(). For each string the effective source is
 * the first one, in the loader's order, with a non-empty translation:
 * `babilim`, then `wporg`, then `bundled` -- the bundled file only counts
 * when no language-pack file exists, because core then picks the pack file
 * and never loads the bundled one. Nothing here writes or talks to the
 * service. Paths come only from Babilim_Paths and the inventory's language
 * directories, never from a request.
 *
 * Each entry also carries `references` (the `#:` source locations of a
 * `.po`/`.pot`, relative file names only, at most REF_MAX) and the entries
 * come in the template's order, so the editor can show them as the author
 * wrote them. Why callables: the readers are injected so tests need no real files and no
 * WordPress; read_po() is the real `.po`/`.pot` reader (WordPress core's
 * pomo `PO` class, which the caller must be able to load).
 *
 * @package Babilim
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds the string catalog of one component + text domain + locale.
 */
final class Babilim_String_Catalog {

	/** Most source locations kept per string. */
	private const REF_MAX = 20;

	/**
	 * @var Babilim_Manifest
	 */
	private $manifest;

	/**
	 * @var callable
	 */
	private $parse_entries;

	/**
	 * @var callable
	 */
	private $read_po;

	/**
	 * @var callable
	 */
	private $list_dir;

	/**
	 * @var callable
	 */
	private $read_file;

	/**
	 * @var callable
	 */
	private $language_dirs;

	/** @var callable|null */
	private $string_list;

	/** @var callable|null */
	private $plural_header;

	/** @var array<string,array> The last load() result of this request (one entry: a long run over many scopes holds one catalog), by component version, domain and locale. */
	private $memo = array();

	/**
	 * @param Babilim_Manifest $manifest      Installed-build records.
	 * @param callable         $parse_entries fn( string $path ): array -- a `.mo`/`.l10n.php` as key => msgstr (NUL-joined plural forms), as Babilim::parse_entries().
	 * @param callable         $read_po       fn( string $path ): array -- see read_po().
	 * @param callable         $list_dir      fn( string $dir ): string[] -- bare file names; [] when the directory is missing.
	 * @param callable         $read_file     fn( string $path ): string|false -- file bytes.
	 * @param callable         $language_dirs fn( array $component ): string[] -- the component's own translation directories, i.e. Babilim_Inventory::language_dirs().
	 * @param callable|null    $string_list   fn( array $component ): ?array -- the fetched text list.
	 * @param callable|null    $plural_header fn( string $path ): ?string -- the Plural-Forms header of a file $parse_entries just read; null: read the file for it.
	 */
	public function __construct( Babilim_Manifest $manifest, callable $parse_entries, callable $read_po, callable $list_dir, callable $read_file, callable $language_dirs, ?callable $string_list = null, ?callable $plural_header = null ) {
		$this->manifest      = $manifest;
		$this->parse_entries = $parse_entries;
		$this->read_po       = $read_po;
		$this->list_dir      = $list_dir;
		$this->read_file     = $read_file;
		$this->language_dirs = $language_dirs;
		$this->string_list   = $string_list;
		$this->plural_header = $plural_header;
	}

	/**
	 * Reads one `.po`/`.pot` with core's pomo `PO` class. The header block is
	 * returned as the entry with an empty msgid (as in the file itself).
	 *
	 * @param string $path Absolute path.
	 * Empty when the file is unreadable or pomo is not loaded.
	 *
	 * @return list<array{msgctxt:string,msgid:string,msgid_plural:string,msgstr:string[],comments:string[],references:string[],flags:string[]}>
	 */
	public static function read_po( string $path ): array {
		try {
			if ( ! class_exists( 'PO', false ) && defined( 'WPINC' ) && is_file( ABSPATH . WPINC . '/pomo/po.php' ) ) {
				require_once ABSPATH . WPINC . '/pomo/po.php';
			}
			if ( ! class_exists( 'PO', false ) ) {
				return array();
			}
			// Keep normalized rows directly in the parser's keyed map. Core still
			// handles syntax, headers and duplicate keys, but entries are projected
			// as they arrive so their objects are not kept for a second full pass.
			$project = static function ( Translation_Entry $entry ): array {
				$comments = array();
				foreach ( array( $entry->extracted_comments, $entry->translator_comments ) as $comment ) {
					$comment = trim( (string) $comment );
					if ( '' !== $comment ) {
						$comments[] = $comment;
					}
				}
				$forms = (array) $entry->translations;
				ksort( $forms, SORT_NUMERIC );
				return array(
					'msgctxt'      => (string) $entry->context,
					'msgid'        => (string) $entry->singular,
					'msgid_plural' => $entry->is_plural ? (string) $entry->plural : '',
					'msgstr'       => array_map( 'strval', $forms ),
					'comments'     => $comments,
					'references'   => self::references( $entry->references ),
					'flags'        => array_map( 'trim', (array) $entry->flags ),
				);
			};
			$po = new class( $project ) extends PO {
				/** @var Closure */
				private $project;

				public function __construct( Closure $project ) {
					$this->project = $project;
				}

				/** @return array<array|Translation_Entry> Projected rows or entries inserted by core. */
				public function imported_entries(): array {
					return $this->entries;
				}

				public function add_entry( $entry ) {
					if ( is_array( $entry ) ) {
						$entry = new Translation_Entry( $entry );
					}
					$key = $entry->key();
					if ( false === $key ) {
						return false;
					}
					$this->entries[ $key ] = ( $this->project )( $entry );
					return true;
				}
			};
			if ( true !== $po->import_from_file( $path ) ) {
				return array();
			}
			/** @var list<array{msgctxt:string,msgid:string,msgid_plural:string,msgstr:string[],comments:string[],references:string[],flags:string[]}> $rows */
			$rows = array();
			if ( array() !== $po->headers ) {
				$block = '';
				foreach ( $po->headers as $name => $value ) {
					$block .= $name . ': ' . $value . "\n";
				}
				$rows[] = array(
					'msgctxt'      => '',
					'msgid'        => '',
					'msgid_plural' => '',
					'msgstr'       => array( $block ),
					'comments'     => array(),
					'references'   => array(),
					'flags'        => array(),
				);
			}
			// Core may populate entries through a different insertion method.
			foreach ( $po->imported_entries() as $entry ) {
				$rows[] = $entry instanceof Translation_Entry ? $project( $entry ) : $entry;
			}
			return $rows;
		} catch ( \Throwable $e ) {
			return array();
		}
	}

	/**
	 * The `#:` locations worth showing: a relative file name with an optional
	 * line number, nothing that points outside the component (no leading
	 * slash, no `..`).
	 *
	 * @param mixed $list Translation_Entry::$references.
	 * @return string[]
	 */
	private static function references( $list ): array {
		$out = array();
		foreach ( (array) $list as $ref ) {
			if ( 1 === preg_match( '#^(?!/)(?!.*\.\.)[A-Za-z0-9_./@+-]{1,200}(?::\d{1,7})?$#D', (string) $ref ) ) {
				$out[] = (string) $ref;
				if ( count( $out ) >= self::REF_MAX ) {
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * @param array  $component Component from Babilim_Inventory::components().
	 * @param string $domain    Text domain (the component's own or one of its extra domains).
	 * @param string $locale    Locale code.
	 * @return array{entries:array<string,array>,plural_forms:string,current:bool,sources:string[],list_unavailable:bool}
	 */
	public function load( array $component, string $domain, string $locale ): array {
		$key = implode( "\0", array( (string) ( $component['kind'] ?? '' ), (string) ( $component['slug'] ?? '' ), (string) ( $component['version'] ?? '' ), $domain, $locale ) );
		if ( ! isset( $this->memo[ $key ] ) ) {
			$this->memo = array( $key => $this->read( $component, $domain, $locale ) );
		}
		return $this->memo[ $key ];
	}

	/** Drops the memo: call when a layer or the fetched text list changed within the request. */
	public function forget(): void {
		$this->memo = array();
	}

	private function read( array $component, string $domain, string $locale ): array {
		$empty = array(
			'entries'      => array(),
			'plural_forms' => Babilim_Plural_Forms::header( $locale ),
			'current'      => false,
			'sources'      => array(),
			'list_unavailable' => false,
		);

		$kind = (string) ( $component['kind'] ?? '' );
		$slug = (string) ( $component['slug'] ?? '' );
		if ( ! in_array( $kind, array( 'plugin', 'theme' ), true ) || ! Babilim_Paths::is_safe_name( $slug )
			|| ! Babilim_Paths::is_safe_name( $domain ) || ! Babilim_Paths::is_safe_locale( $locale ) ) {
			return $empty;
		}

		$dir_type = 'theme' === $kind ? 'themes' : 'plugins';
		$record   = null;
		try {
			$record = $this->manifest->installed( $kind, $slug, $locale );
		} catch ( \Throwable $e ) {
			$record = null;
		}
		$build_id = is_array( $record ) ? (string) ( $record['build_id'] ?? '' ) : '';

		$layers   = array();
		$bundled  = array();
		$has_pack = false;
		$name     = $domain . '-' . $locale;

		// 1. Babilim's own build.
		$babilim_dir = Babilim_Paths::dir( $dir_type );
		$listing     = $this->names( $babilim_dir );
		$json        = '/^' . preg_quote( $name, '/' ) . '-[0-9a-f]{32}\.json$/D';
		foreach ( array( 'mo', 'json' ) as $ext ) {
			if ( in_array( $name . '.' . $ext, $listing, true ) ) {
				$layers[] = array( 'babilim', $babilim_dir . '/' . $name . '.' . $ext, $ext );
			}
		}
		foreach ( $listing as $file ) {
			if ( 1 === preg_match( $json, $file ) ) {
				$layers[] = array( 'babilim', $babilim_dir . '/' . $file, 'json' );
			}
		}
		if ( '' !== $build_id ) {
			$history = Babilim_Paths::version_dir( $dir_type, $slug, $locale, $build_id );
			if ( Babilim_Paths::is_allowed( $history, false ) && in_array( $name . '.po', $this->names( $history ), true ) ) {
				$layers[] = array( 'babilim', $history . '/' . $name . '.po', 'po' );
			}
		}

		// 2. The WordPress.org language pack.
		if ( defined( 'WP_LANG_DIR' ) ) {
			$pack_dir = rtrim( (string) WP_LANG_DIR, '/' ) . '/' . $dir_type;
			$listing  = $this->names( $pack_dir );
			foreach ( array( 'l10n.php', 'mo', 'po' ) as $ext ) {
				if ( in_array( $name . '.' . $ext, $listing, true ) ) {
					// Only .mo/.l10n.php are loaded by core; a .po lists strings only.
					$has_pack = $has_pack || 'po' !== $ext;
					$layers[] = array( 'wporg', $pack_dir . '/' . $name . '.' . $ext, 'l10n.php' === $ext ? 'php' : $ext );
				}
			}
			foreach ( $listing as $file ) {
				if ( 1 === preg_match( $json, $file ) ) {
					$layers[] = array( 'wporg', $pack_dir . '/' . $file, 'json' );
				}
			}
		}

		// 3. What the component ships.
		$own    = (string) ( $component['text_domain'] ?? '' ) === $domain;
		$extras = array_map( 'strval', (array) ( $component['extra_domains'] ?? array() ) );
		foreach ( (array) call_user_func( $this->language_dirs, $component ) as $dir ) {
			$dir     = rtrim( (string) $dir, '/' );
			$listing = $this->names( $dir );
			foreach ( $listing as $file ) {
				if ( ! str_ends_with( $file, '.pot' ) ) {
					continue;
				}
				$base = substr( $file, 0, -4 );
				if ( $own ? ! in_array( $base, $extras, true ) : $base === $domain ) {
					$bundled[] = array( 'bundled', $dir . '/' . $file, 'pot' );
				}
			}
			// The .mo first: core loads it, never the .po, so its header is the one in force.
			$files = array( $name . '.mo' => 'mo', $name . '.po' => 'po' );
			if ( 'theme' === $kind && $own ) {
				$files += array( $locale . '.mo' => 'mo', $locale . '.po' => 'po' );
			}
			foreach ( $files as $file => $type ) {
				if ( in_array( $file, $listing, true ) ) {
					$bundled[] = array( 'bundled', $dir . '/' . $file, $type );
				}
			}
		}
		return $this->merge( array_merge( $layers, $bundled ), $has_pack, $build_id, array() !== $bundled, $record, $component, $domain, $empty );
	}

	/** Yields one parsed layer at a time so the merge only holds one input. */
	private function layers( array $files, bool $has_pack, array $component, string $domain ): Generator {
		foreach ( $files as $file ) {
			list( $source, $path, $type ) = $file;
			$counts = 'po' !== $type && 'pot' !== $type && ( ! $has_pack || 'bundled' !== $source );
			yield array( 'source' => $source, 'type' => $type, 'counts' => $counts, 'rows' => $this->rows( $path, $type ) );
		}
		$list = null === $this->string_list ? null : call_user_func( $this->string_list, $component );
		if ( null !== $list ) {
			if ( $list['unavailable'] || $domain !== $list['text_domain'] || array() === $list['strings'] ) {
				return true;
			}
			yield array( 'source' => 'none', 'type' => 'list', 'counts' => false, 'rows' => $list['strings'] );
		}
		return false;
	}

	/**
	 * Exhaust both generators: the row iterator returns the plural header and
	 * the layer iterator returns whether the text list was unavailable.
	 *
	 * @param array[]    $files    In priority order.
	 * @param bool       $has_pack Whether core will use the pack instead of bundled translations.
	 * @param string     $build_id Installed Babilim build id.
	 * @param bool       $shipped  Whether the component ships any template or translation file.
	 * @param array|null $record   Manifest record.
	 * @param array      $component Component.
	 * @param string     $domain Text domain.
	 * @param array      $empty    Result for no sources.
	 * @return array
	 */
	private function merge( array $files, bool $has_pack, string $build_id, bool $shipped, ?array $record, array $component, string $domain, array $empty ): array {
		$meta       = array();
		$sources    = array();
		$plural     = null;
		$own_refs   = array();
		$order      = array( 'bundled/pot' => array(), 'bundled/po' => array(), 'babilim/po' => array(), 'wporg/po' => array() );

		$layers = $this->layers( $files, $has_pack, $component, $domain );
		foreach ( $layers as $layer ) {
			$sources[ $layer['source'] ] = true;

			$order_key = $layer['source'] . '/' . $layer['type'];
			foreach ( $layer['rows'] as $row ) {
				$ctx = $row['msgctxt'] ?? '';
				$ref = Babilim_Translation_Search::ref( $ctx, $row['msgid'] );
				if ( isset( $order[ $order_key ] ) ) {
					$order[ $order_key ][ $ref ] = true;
				}
				if ( ! isset( $meta[ $ref ] ) ) {
					$meta[ $ref ] = array(
						'ref'          => $ref,
						'msgctxt'      => $ctx,
						'msgid'        => $row['msgid'],
						'msgid_plural' => '',
						'comments'     => array(),
						'references'   => array(),
						'source'       => 'none',
						'msgstr'       => array(),
						'build_id'     => '',
					);
				}
				if ( '' === $meta[ $ref ]['msgid_plural'] ) {
					$meta[ $ref ]['msgid_plural'] = $row['msgid_plural'] ?? '';
				}
				if ( array() === $meta[ $ref ]['comments'] ) {
					$meta[ $ref ]['comments'] = $row['comments'] ?? array();
				}
				if ( ! empty( $row['references'] ) ) {
					if ( 'bundled' === $layer['source'] ) {
						if ( ! isset( $own_refs[ $ref ] ) ) {
							$meta[ $ref ]['references'] = $row['references'];
							$own_refs[ $ref ] = true;
						}
					} elseif ( array() === $meta[ $ref ]['references'] ) {
						$meta[ $ref ]['references'] = $row['references'];
					}
				}
				if ( $layer['counts'] && 'none' === $meta[ $ref ]['source'] && '' !== implode( '', $row['msgstr'] ) ) {
					$meta[ $ref ]['source']   = $layer['source'];
					$meta[ $ref ]['msgstr']   = $row['msgstr'];
					$meta[ $ref ]['build_id'] = 'babilim' === $layer['source'] ? $build_id : '';
				}
			}
			if ( null === $plural && $layer['rows'] instanceof Generator ) {
				$plural = $layer['rows']->getReturn();
			}
			unset( $layer, $row );
		}
		$empty['list_unavailable'] = $layers->getReturn();

		// The template's order: what the author shipped first, then the translation files; strings only in a compiled file follow.
		$sorted = array();
		foreach ( $order as $refs ) {
			foreach ( $refs as $ref => $unused ) {
				$sorted[ $ref ] = $meta[ $ref ];
			}
		}

		if ( array() === $sources ) {
			return $empty;
		}

		$version = (string) ( $component['version'] ?? '' );
		return array(
			'entries'      => $sorted + $meta,
			'plural_forms' => $plural ?? $empty['plural_forms'],
			'current'      => $shipped || isset( $sources['none'] ) || ( null !== $record && '' !== $version && (string) ( $record['component_version'] ?? '' ) === $version ),
			'list_unavailable' => $empty['list_unavailable'],
			'sources'      => array_values(
				array_filter(
					array( 'babilim', 'wporg', 'bundled', 'none' ),
					static function ( string $s ) use ( $sources ): bool {
						return isset( $sources[ $s ] );
					}
				)
			),
		);
	}

	/**
	 * Normalizes one row at a time. Returns the Plural-Forms header after iteration.
	 * The caller must exhaust the generator before requesting its return value.
	 *
	 * @param string $path   Absolute path.
	 * @param string $type   'mo'|'php'|'json'|'po'|'pot'. A `.po`/`.pot` lists strings, comments and plural source forms but never supplies the effective translation (core loads only `.mo`/`.l10n.php`; a `.po` can be fuzzy or stale), and a `.pot` has no header of its own.
	 * @return Generator<int,array,mixed,?string>
	 */
	private function rows( string $path, string $type ): Generator {
		$header = null;

		if ( 'mo' === $type || 'php' === $type ) {
			foreach ( (array) call_user_func( $this->parse_entries, $path ) as $key => $value ) {
				$key = (string) $key;
				if ( '' === $key ) {
					continue;
				}
				$at    = strpos( $key, "\x04" );
				$msgid = explode( "\0", false === $at ? $key : substr( $key, $at + 1 ) )[0];
				yield self::row( false === $at ? '' : substr( $key, 0, $at ), $msgid, '', self::forms( $value ), array() );
			}
			if ( 'mo' === $type ) {
				$known = null === $this->plural_header ? null : call_user_func( $this->plural_header, $path );
				if ( null === $known ) {
					$bytes  = call_user_func( $this->read_file, $path );
					$header = is_string( $bytes ) ? Babilim_Mo_Writer::read_header( $bytes, 'Plural-Forms' ) : null;
				} else {
					$header = '' === $known ? null : $known;
				}
			}
		} elseif ( 'json' === $type ) {
			$bytes   = call_user_func( $this->read_file, $path );
			$decoded = is_string( $bytes ) ? json_decode( $bytes, true ) : null;
			$data    = is_array( $decoded ) && is_array( $decoded['locale_data'] ?? null ) ? $decoded['locale_data'] : array();
			$msgs    = is_array( $data['messages'] ?? null ) ? $data['messages'] : ( is_array( reset( $data ) ) ? reset( $data ) : array() );
			foreach ( $msgs as $key => $forms ) {
				$key = (string) $key;
				if ( '' === $key ) {
					$h      = is_array( $forms ) ? (string) ( $forms['plural-forms'] ?? $forms['plural_forms'] ?? '' ) : '';
					$header = '' === $h ? null : $h;
					continue;
				}
				$at     = strpos( $key, "\x04" );
				yield self::row( false === $at ? '' : substr( $key, 0, $at ), false === $at ? $key : substr( $key, $at + 1 ), '', self::forms( $forms ), array() );
			}
		} else {
			foreach ( (array) call_user_func( $this->read_po, $path ) as $row ) {
				if ( '' === (string) ( $row['msgid'] ?? '' ) ) {
					if ( 'pot' !== $type && 1 === preg_match( '/^Plural-Forms:[ \t]*(.+)$/mi', implode( '', self::forms( $row['msgstr'] ?? array() ) ), $m ) ) {
						$header = trim( $m[1] );
					}
					continue;
				}
				yield self::row( (string) ( $row['msgctxt'] ?? '' ), (string) $row['msgid'], (string) ( $row['msgid_plural'] ?? '' ), array(), self::row_text( (array) ( $row['comments'] ?? array() ) ), self::row_text( (array) ( $row['references'] ?? array() ) ) );
			}
		}

		// Only a rule core can read: the same pattern as WP_Translation_File::get_plural_expression_from_header() (a placeholder such as `nplurals=INTEGER; plural=EXPRESSION;` fails it too).
		if ( null !== $header && 1 !== preg_match( '/^\s*nplurals\s*=\s*(\d+)\s*;\s+plural\s*=\s*(.+)$/', $header ) ) {
			$header = null;
		}

		return $header;
	}

	/** Reuse the real PO reader's string arrays when merging source metadata. */
	private static function row_text( array $values ): array {
		foreach ( $values as $key => $value ) {
			if ( ! is_string( $value ) ) {
				$values[ $key ] = (string) $value;
			}
		}
		return $values;
	}

	/**
	 * @param string   $msgctxt      Context.
	 * @param string   $msgid        Singular.
	 * @param string   $msgid_plural Plural source form.
	 * @param string[] $msgstr       Translated forms.
	 * @param string[] $comments     Comments.
	 * @param string[] $references   Source locations.
	 * @return array
	 */
	private static function row( string $msgctxt, string $msgid, string $msgid_plural, array $msgstr, array $comments, array $references = array() ): array {
		return array(
			'references'   => $references,
			'msgctxt'      => $msgctxt,
			'msgid'        => $msgid,
			'msgid_plural' => $msgid_plural,
			'msgstr'       => $msgstr,
			'comments'     => $comments,
		);
	}

	/**
	 * A msgstr value (NUL-joined string, or a list of them) as a list of forms.
	 *
	 * @param mixed $value Value from a parser.
	 * @return string[]
	 */
	private static function forms( $value ): array {
		$forms = array();
		foreach ( is_array( $value ) ? $value : array( $value ) as $item ) {
			foreach ( explode( "\0", (string) $item ) as $form ) {
				$forms[] = $form;
			}
		}
		return $forms;
	}

	/**
	 * @param string $dir Directory.
	 * @return string[] Bare file names.
	 */
	private function names( string $dir ): array {
		return array_map( 'strval', (array) call_user_func( $this->list_dir, $dir ) );
	}
}
