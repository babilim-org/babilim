<?php
/**
 * Rebuilds a site's `custom/` translation files (.mo, .l10n.php, .json)
 * from the saved override rows, and takes over files that were put there by
 * something else (adopt()), so the rows become the single source of truth.
 *
 * Why: the editor saves to the overrides table; the loading layer only reads
 * files. A rebuild merges the saved rows of all components that share the
 * same kind, text domain and locale. The manifest lock covers those reads
 * and all three output files. Each output is staged beside its final name.
 * A failed rebuild is queued once per kind, domain and locale in DIRTY_OPTION.
 *
 * Core reads a plural entry through its singular key (WP_Translation_File_MO
 * keeps `explode( "\0", $original )[0]` => the NUL-joined forms, and
 * WP_Translation_Controller::translate_plural() looks up `msgid\0plural` and
 * falls back to `msgid`), so `{msgid}\0{msgid_plural}` in the .mo is read back
 * the same as a bare `{msgid}`; the .l10n.php is produced from the .mo by core.
 *
 * Besides the domain-wide files, every string whose component references a
 * script (`#:` lines of its `.po`/`.pot`) is also written to
 * `{domain}-{locale}-{md5}.json`, one small file per script, named the way
 * core's load_script_textdomain() names the file it looks for (md5 of the
 * script's path inside the plugin or theme, `.min.js` read as `.js`). The
 * loader gives a script only its own file, so a site's JS edit shows up even
 * where no Babilim file for that script exists, without handing the whole
 * domain-wide file to every script. Only files this writer made (its
 * generator mark) are ever replaced or removed. When the references could not
 * be read in full, the per-script files are removed (the domain-wide ones are
 * still written, so the scope is not queued: the same component version would
 * fail the same way); a new component version or the next save tries again.
 * retry_dirty() starts no new rebuild once about RETRY_SECONDS have gone by
 * in that call (one cron request may call it more than once), leaves
 * the rest queued and moves a scope that failed again to the back.
 *
 * `custom/` is never recorded in `_manifest.json`.
 *
 * @package Babilim
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Generates shared `custom/` files and adopts foreign files.
 */
final class Babilim_Override_Writer {

	const GENERATOR    = 'Babilim Editor';
	const DIRTY_OPTION = 'babilim_overrides_dirty';

	const SHARED_MIGRATED_OPTION = 'babilim_overrides_shared_migrated';

	const SCRIPTS_MIGRATED_OPTION = 'babilim_overrides_scripts_migrated';

	/** Component version each scope's script files were last queued for (scope key => version). */
	const SCRIPT_VERSIONS_OPTION = 'babilim_overrides_script_versions';

	/** Seconds after which one retry_dirty() call starts no new rebuild (per call, not per request). */
	const RETRY_SECONDS = 15.0;

	/** Extensions of the three files, in the order they are put in place. */
	private const EXTS = array( 'mo', 'l10n.php', 'json' );

	/** @var Babilim_Fs */
	private $fs;

	/** @var Babilim_Overrides */
	private $overrides;

	/** @var Babilim_Manifest */
	private $manifest;

	/** @var callable fn( string $mo_path ): string */
	private $transform;

	/** @var callable fn( string $path ): array */
	private $parse_entries;

	/** @var callable fn( array $scope ): string */
	private $plural_header;

	/** @var callable|null fn( array $scope, string[] $slugs, array $keys ): ?array -- json_key => string[] script paths; null when not read in full. */
	private $script_refs;

	public function __construct( Babilim_Fs $fs, Babilim_Overrides $overrides, Babilim_Manifest $manifest, callable $transform, callable $parse_entries, callable $plural_header, ?callable $script_refs = null ) {
		$this->fs            = $fs;
		$this->overrides     = $overrides;
		$this->manifest      = $manifest;
		$this->transform     = $transform;
		$this->parse_entries = $parse_entries;
		$this->plural_header = $plural_header;
		$this->script_refs   = $script_refs;
	}

	/**
	 * Rewrites the three formats for a kind, text domain and locale.
	 *
	 * @param array $scope Scope.
	 */
	public function regenerate( array $scope ): Babilim_Result {
		if ( ! self::valid( $scope ) ) {
			return Babilim_Result::error( 'invalid_scope', __( 'Unsafe override scope.', 'babilim' ) );
		}
		try {
			$result = $this->manifest->with_lock(
				function () use ( $scope ) {
					return $this->write( $scope );
				}
			);
		} catch ( \Throwable $e ) {
			$result = null;
		}
		if ( $result instanceof Babilim_Result && $result->is_ok() ) {
			// Written (live). When the per-script files could not be derived in full, retrying the same
			// component version would only fail again: a new version queues the scope again
			// (Babilim::queue_scripts_after_version_change()), and so does the next save.
			$this->mark( $scope, false );
			return $result;
		}
		$this->mark( $scope, true );
		return Babilim_Result::error( 'not_written', __( 'The override files could not be written.', 'babilim' ) );
	}

	/**
	 * Runs $fn under the manifest lock this writer's regenerate() takes too
	 * (reentrant, so the rebuild inside $fn does not wait on it): callers
	 * that read rows, decide and write them use it so two requests cannot
	 * interleave.
	 *
	 * @param callable $fn Returns a non-null value.
	 * @return mixed What $fn returned, or null when the lock could not be taken ($fn did not run).
	 */
	public function locked( callable $fn ) {
		return $this->manifest->with_lock( $fn );
	}

	/**
	 * Imports the strings of custom/ files this editor did not write into
	 * the rows (after backing the files up). Nothing is replaced here.
	 *
	 * @param array $scope Scope.
	 * @return int Strings imported.
	 */
	public function adopt( array $scope ): int {
		if ( ! self::valid( $scope ) ) {
			return 0;
		}
		// Read-only first: an ordinary page load takes no lock and writes nothing.
		if ( array() === $this->foreign( $scope ) ) {
			return 0;
		}
		try {
			$n = $this->manifest->with_lock(
				function () use ( $scope ) {
					return $this->take_over( $scope );
				}
			);
		} catch ( \Throwable $e ) {
			return 0;
		}
		return is_int( $n ) ? $n : 0;
	}

	/**
	 * Runs regenerate() again for the files queued for a rebuild, one after
	 * another; once $seconds have gone by in this call (at least one rebuild
	 * per call, a large component takes about a second), no new rebuild is
	 * started. The budget is per call, not per request: one cron request can
	 * call this more than once (remap and maintenance), and the work before
	 * it is not counted. What is not reached stays queued for the next call;
	 * a scope that fails again moves to the back of the queue, so scopes that
	 * keep failing cannot use up every call ahead of the others.
	 *
	 * @param float $seconds Time budget of this call.
	 * @return int Files still queued.
	 */
	public function retry_dirty( float $seconds = self::RETRY_SECONDS ): int {
		$start = microtime( true );
		$left  = 0;
		$stop  = false;
		foreach ( $this->dirty() as $scope ) {
			if ( $stop ) {
				++$left;
				continue;
			}
			if ( ! $this->regenerate( $scope )->is_ok() ) {
				++$left;
				$this->to_back( $scope );
			}
			$stop = microtime( true ) - $start >= $seconds;
		}
		return $left;
	}

	/**
	 * Moves a queued scope to the back of the queue.
	 *
	 * @param array $scope Scope.
	 */
	private function to_back( array $scope ): void {
		$all = $this->dirty();
		$key = self::key( $scope );
		if ( ! isset( $all[ $key ] ) ) {
			return;
		}
		$item = $all[ $key ];
		unset( $all[ $key ] );
		$all[ $key ] = $item;
		update_site_option( self::DIRTY_OPTION, $all );
	}

	/**
	 * Whether this scope's served file is queued for a rebuild.
	 *
	 * @param array $scope Scope.
	 */
	public function is_dirty( array $scope ): bool {
		return isset( $this->dirty()[ self::key( $scope ) ] );
	}

	/** Queues the served file before changing the rows it depends on. */
	public function mark_dirty( array $scope ): bool {
		return self::valid( $scope ) && $this->mark( $scope, true );
	}

	/** Once per network, queues files with saved rows from more than one component. */
	public function mark_shared(): int {
		if ( get_site_option( self::SHARED_MIGRATED_OPTION ) || ! $this->overrides->ready() ) {
			return 0;
		}
		$first  = array();
		$shared = array();
		foreach ( $this->overrides->scopes() as $scope ) {
			if ( ! self::valid( $scope ) ) {
				continue;
			}
			$key = self::key( $scope );
			if ( ! isset( $first[ $key ] ) ) {
				$first[ $key ] = $scope['slug'];
			} elseif ( $first[ $key ] !== $scope['slug'] ) {
				$shared[ $key ] = $scope;
			}
		}
		$marked = 0;
		foreach ( $shared as $scope ) {
			if ( $this->mark_dirty( $scope ) ) {
				++$marked;
			}
		}
		if ( count( $shared ) === $marked ) {
			update_site_option( self::SHARED_MIGRATED_OPTION, '1' );
		}
		return $marked;
	}

	/**
	 * Once per network, queues every scope that has saved rows for a rebuild in
	 * one option write (the upgrade to per-script files). The table and the
	 * queue are shared by a whole network, so one pass covers every site; the
	 * flag is only set when the write went through, so a later run retries.
	 *
	 * @return int Scopes queued.
	 */
	public function mark_all(): int {
		if ( get_site_option( self::SCRIPTS_MIGRATED_OPTION ) || ! $this->overrides->ready() ) {
			return 0;
		}
		$all    = $this->dirty();
		$marked = 0;
		foreach ( $this->overrides->scopes() as $scope ) {
			if ( ! self::valid( $scope ) ) {
				continue;
			}
			$key = self::key( $scope );
			if ( ! isset( $all[ $key ] ) ) {
				$all[ $key ] = array(
					'kind'   => $scope['kind'],
					'slug'   => $scope['slug'],
					'domain' => $scope['domain'],
					'locale' => $scope['locale'],
				);
				++$marked;
			}
		}
		if ( $marked > 0 && ! update_site_option( self::DIRTY_OPTION, $all ) ) {
			return 0;
		}
		update_site_option( self::SCRIPTS_MIGRATED_OPTION, '1' );
		return $marked;
	}

	// -- generation -----------------------------------------------------

	private function write( array $scope ): Babilim_Result {
		if ( null === $this->take_over( $scope ) ) {
			return Babilim_Result::error( 'not_written' );
		}
		$by_slug = $this->file_rows( $scope );
		$entries = $this->entries( $by_slug );
		$final   = $this->targets( $scope );
		$foreign = array();
		$owned   = $this->owned_script_files( $scope, $foreign );

		if ( array() === $entries ) {
			// Any foreign files have already been backed up and imported.
			foreach ( $final as $path ) {
				if ( $this->fs->exists( $path ) && ! $this->fs->delete( $path ) ) {
					return Babilim_Result::error( 'not_written' );
				}
			}
			if ( ! $this->remove_script_files( $owned, array() ) ) {
				return Babilim_Result::error( 'not_written' );
			}
			$this->invalidate( $final );
			return Babilim_Result::ok();
		}

		// Which scripts use which strings; a file this writer did not make is left alone.
		$by_key = array();
		foreach ( $entries as $e ) {
			$by_key[ $e['json_key'] ] = $e;
		}
		$scripts = $this->scripts( $scope, $by_slug, $by_key );
		$partial = null === $scripts;
		$files   = array(); // md5 => json_key => entry.
		foreach ( $scripts ?? array() as $json_key => $paths ) {
			foreach ( $paths as $path ) {
				$files[ md5( $path ) ][ $json_key ] = $by_key[ $json_key ];
			}
		}
		$keep = array();
		foreach ( array_keys( $files ) as $md5 ) {
			if ( isset( $foreign[ $md5 ] ) ) {
				unset( $files[ $md5 ] );
				continue;
			}
			$keep[ (string) $md5 ] = true;
		}

		$tag    = bin2hex( random_bytes( 4 ) );
		$staged = array();
		foreach ( $final as $ext => $path ) {
			$staged[ $ext ] = dirname( $path ) . '/' . $scope['domain'] . '-' . $scope['locale'] . '.tmp-' . $tag . '.' . $ext;
		}
		$script_final = array();
		foreach ( array_keys( $files ) as $md5 ) {
			$script_final[ 'js:' . $md5 ] = $this->script_path( $scope, (string) $md5 );
			$staged[ 'js:' . $md5 ]       = dirname( $final['json'] ) . '/' . $scope['domain'] . '-' . $scope['locale'] . '.tmp-' . $tag . '.' . $md5 . '.json';
		}

		// Use the first slug with saved rows for a stable plural header.
		$header_scope = $scope;
		foreach ( $by_slug as $slug => $rows ) {
			if ( array() !== $rows ) {
				$header_scope['slug'] = (string) $slug;
				break;
			}
		}
		$ok = $this->stage( $header_scope, $entries, $files, $staged );
		if ( $ok ) {
			$ok = $this->publish( $staged, $final + $script_final );
		}
		foreach ( $staged as $path ) {
			$this->fs->delete( $path );
		}
		if ( $ok ) {
			$ok = $this->remove_script_files( $owned, $keep );
		}
		if ( ! $ok ) {
			return Babilim_Result::error( 'not_written' );
		}
		$this->invalidate( $final );
		return Babilim_Result::ok( $partial ? array( 'partial' => true ) : array() );
	}

	/**
	 * @param array                                                                         $scope   Scope.
	 * @param array<int,array{mo_key:string,json_key:string,plural:string,forms:string[]}> $entries entries().
	 * @param array<string,array<string,array>>                                             $files   md5 => json_key => entry, for the per-script files.
	 * @param array<string,string>                                                          $staged  ext (or `js:{md5}`) => staging path.
	 */
	private function stage( array $scope, array $entries, array $files, array $staged ): bool {
		$mo_entries = array();
		$messages   = array();
		foreach ( $entries as $e ) {
			$mo_entries[ $e['mo_key'] ] = count( $e['forms'] ) > 1 || '' !== $e['plural'] ? $e['forms'] : $e['forms'][0];
			$messages[ $e['json_key'] ] = $e['forms'];
		}
		$plural = (string) call_user_func( $this->plural_header, $scope ); // One call: the .mo and the .json header must agree.
		$mo     = Babilim_Mo_Writer::write(
			$mo_entries,
			array(
				'Content-Type' => 'text/plain; charset=UTF-8',
				'Language'     => $scope['locale'],
				'Plural-Forms' => $plural,
				'X-Generator'  => self::GENERATOR,
			)
		);
		$json = $this->jed( $scope, $plural, $messages );
		if ( null === $json || ! $this->fs->put( $staged['mo'], $mo ) ) {
			return false;
		}
		foreach ( $files as $md5 => $by_key ) {
			$part = array();
			foreach ( $by_key as $json_key => $e ) {
				$part[ $json_key ] = $e['forms'];
			}
			$bytes = $this->jed( $scope, $plural, $part );
			if ( null === $bytes || ! $this->fs->put( $staged[ 'js:' . $md5 ], $bytes ) ) {
				return false;
			}
		}
		$php = (string) call_user_func( $this->transform, $staged['mo'] );
		return '' !== $php && $this->fs->put( $staged['l10n.php'], $php ) && $this->fs->put( $staged['json'], $json );
	}

	/**
	 * One Jed file: the header every custom `.json` carries, then the messages.
	 *
	 * @param array                $scope    Scope.
	 * @param string               $plural   Plural-Forms header.
	 * @param array<string,string[]> $messages json_key => forms.
	 */
	private function jed( array $scope, string $plural, array $messages ): ?string {
		$json = wp_json_encode(
			array(
				'generator'   => self::GENERATOR,
				'domain'      => 'messages',
				'locale_data' => array( 'messages' => array( '' => array( 'domain' => 'messages', 'lang' => $scope['locale'], 'plural-forms' => $plural ) ) + $messages ),
			),
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
		);
		return is_string( $json ) ? $json : null;
	}

	/**
	 * Moves the staged files over the final names; when one fails, the ones
	 * already moved are put back as they were.
	 *
	 * @param array<string,string> $staged key => staging path.
	 * @param array<string,string> $final  key => final path (the three formats first).
	 */
	private function publish( array $staged, array $final ): bool {
		$old = array();
		foreach ( $final as $ext => $path ) {
			$bytes = $this->fs->exists( $path ) ? $this->fs->get( $path ) : null;
			if ( null !== $bytes && ! is_string( $bytes ) ) {
				return false;
			}
			$old[ $ext ] = $bytes;
		}
		$moved = array();
		foreach ( array_keys( $final ) as $ext ) {
			if ( ! $this->fs->rename( $staged[ $ext ], $final[ $ext ] ) ) {
				foreach ( $moved as $done ) {
					null === $old[ $done ] ? $this->fs->delete( $final[ $done ] ) : $this->fs->put( $final[ $done ], $old[ $done ] );
				}
				return false;
			}
			$moved[] = $ext;
		}
		return true;
	}

	/**
	 * The scripts of each wanted string, from the component's template and
	 * translation files.
	 *
	 * @param array                $scope   Scope.
	 * @param array                $by_slug Saved rows grouped by slug.
	 * @param array<string,array> $by_key  json_key => entry.
	 * @return array<string,string[]>|null json_key => script paths; null when they could not be read in full. No callable: no scripts.
	 */
	private function scripts( array $scope, array $by_slug, array $by_key ): ?array {
		if ( null === $this->script_refs ) {
			return array();
		}
		try {
			$slugs = array();
			foreach ( $by_slug as $slug => $rows ) {
				if ( array() !== $rows ) {
					$slugs[] = (string) $slug;
				}
			}
			$found = call_user_func( $this->script_refs, $scope, $slugs, array_fill_keys( array_map( 'strval', array_keys( $by_key ) ), true ) );
		} catch ( \Throwable $e ) {
			return null;
		}
		if ( ! is_array( $found ) ) {
			return null;
		}
		$out = array();
		foreach ( $found as $key => $paths ) {
			if ( isset( $by_key[ $key ] ) && is_array( $paths ) && array() !== $paths ) {
				$out[ (string) $key ] = array_values( array_map( 'strval', $paths ) );
			}
		}
		return $out;
	}

	/**
	 * The per-script files this writer made for the scope: `{domain}-{locale}-{32 hex}.json`
	 * in the custom directory with the generator mark. One directory listing.
	 *
	 * @param array              $scope   Scope.
	 * @param array<string,true> $foreign Filled with the md5 of same-named files without the mark (never touched).
	 * @return array<string,string> md5 => path.
	 */
	private function owned_script_files( array $scope, array &$foreign ): array {
		$dir  = Babilim_Paths::dir( 'custom/' . self::dir_type( $scope ) );
		$base = $scope['domain'] . '-' . $scope['locale'] . '-';
		$out  = array();
		foreach ( $this->fs->list( $dir, $base . '*.json' ) as $name ) {
			$name = (string) $name;
			if ( 1 === preg_match( '/^' . preg_quote( $base, '/' ) . '([0-9a-f]{32})\.json$/D', $name, $m ) ) {
				if ( self::GENERATOR === $this->generator( $dir . '/' . $name ) ) {
					$out[ $m[1] ] = $dir . '/' . $name;
				} else {
					$foreign[ $m[1] ] = true;
				}
			}
		}
		return $out;
	}

	/**
	 * Deletes owned per-script files that are not in $keep.
	 *
	 * @param array<string,string> $owned md5 => path.
	 * @param array<string,true>   $keep  md5 => true.
	 */
	private function remove_script_files( array $owned, array $keep ): bool {
		$ok = true;
		foreach ( $owned as $md5 => $path ) {
			if ( ! isset( $keep[ $md5 ] ) ) {
				if ( $this->fs->exists( $path ) && ! $this->fs->delete( $path ) ) {
					$ok = false;
				}
				Babilim_Installer::invalidate_cache_for_file( $path );
			}
		}
		return $ok;
	}

	private function script_path( array $scope, string $md5 ): string {
		return Babilim_Paths::dir( 'custom/' . self::dir_type( $scope ) ) . '/' . $scope['domain'] . '-' . $scope['locale'] . '-' . $md5 . '.json';
	}

	/**
	 * Saved rows of every component that serves this file, including the caller.
	 *
	 * @param array $scope Scope.
	 * @return array<string|int,array> Slug => saved rows, sorted by slug as a string.
	 */
	private function file_rows( array $scope ): array {
		$key   = self::key( $scope );
		$slugs = array( $scope['slug'] => $scope );
		foreach ( $this->overrides->file_scopes( $scope['kind'], $scope['domain'], $scope['locale'] ) as $other ) {
			// Match file names exactly even on databases with case-insensitive collations.
			if ( self::key( $other ) === $key ) {
				$slugs[ $other['slug'] ] = $other;
			}
		}
		ksort( $slugs, SORT_STRING );
		foreach ( $slugs as $slug => $component ) {
			$slugs[ $slug ] = $this->overrides->rows( $component );
		}
		return $slugs;
	}

	/**
	 * Takes each string's full set of forms from the most recently saved component.
	 *
	 * @param array $by_slug Saved rows grouped by slug.
	 * @return array<int,array{mo_key:string,json_key:string,plural:string,forms:string[]}>
	 */
	private function entries( array $by_slug ): array {
		$winners = array();
		$out     = array();
		foreach ( $by_slug as $slug => $rows ) {
			$groups = array();
			foreach ( $rows as $row ) {
				if ( ! in_array( $row['status'], array( Babilim_Overrides::STATUS_ACTIVE, Babilim_Overrides::STATUS_REVIEW, Babilim_Overrides::STATUS_ORPHAN ), true ) ) {
					continue;
				}
				$groups[ $row['ref'] ][ (int) $row['plural_index'] ] = $row;
			}
			foreach ( $groups as $ref => $by_index ) {
				ksort( $by_index );
				$first = reset( $by_index );
				$forms = array();
				$at    = '';
				foreach ( $by_index as $row ) {
					$forms[] = (string) $row['msgstr'];
					$at      = max( $at, (string) $row['modified_gmt'] );
				}
				if ( '' === implode( '', $forms ) ) {
					continue;
				}
				if ( isset( $winners[ $ref ] ) ) {
					$winner = $winners[ $ref ];
					if ( $at < $winner['at'] || ( $at === $winner['at'] && strcmp( (string) $slug, $winner['slug'] ) < 0 ) ) {
						continue;
					}
				}
				$winners[ $ref ] = array( 'at' => $at, 'slug' => (string) $slug );
				$ctx             = (string) $first['msgctxt'];
				$plural          = (string) $first['msgid_plural'];
				$prefix          = '' === $ctx ? '' : $ctx . "\x04";
				$out[ $ref ]     = array(
					'mo_key'   => $prefix . $first['msgid'] . ( '' === $plural ? '' : "\0" . $plural ),
					'json_key' => $prefix . $first['msgid'],
					'plural'   => $plural,
					'forms'    => $forms,
				);
			}
		}
		return array_values( $out );
	}

	// -- adoption -------------------------------------------------------

	/** @return array<string|int,string[]> Texts in custom files pending adoption, keyed by context and msgid. */
	public function pending_texts( array $scope ): array {
		return $this->foreign_texts( $this->foreign( $scope ) );
	}

	/**
	 * @param array<string,string> $foreign Custom files pending adoption.
	 * @return array<string|int,string[]>
	 */
	private function foreign_texts( array $foreign ): array {
		$strings = array(); // key => forms (key is `ctx EOT msgid`).
		$source  = isset( $foreign['mo'] ) ? $foreign['mo'] : ( $foreign['l10n.php'] ?? null );
		if ( null !== $source ) {
			foreach ( (array) call_user_func( $this->parse_entries, $source ) as $key => $value ) {
				$forms = is_array( $value ) ? array_values( $value ) : explode( "\0", (string) $value );
				if ( '' !== (string) $key ) {
					$strings[ self::first_part( (string) $key ) ] = $forms;
				}
			}
		}
		if ( isset( $foreign['json'] ) ) {
			$bytes   = $this->fs->get( $foreign['json'] );
			$decoded = is_string( $bytes ) ? json_decode( $bytes, true ) : null;
			$msgs    = is_array( $decoded ) && is_array( $decoded['locale_data']['messages'] ?? null ) ? $decoded['locale_data']['messages'] : array();
			foreach ( $msgs as $key => $forms ) {
				$key = (string) $key;
				if ( '' !== $key && ! isset( $strings[ $key ] ) && is_array( $forms ) && array() !== $forms && array_filter( $forms, 'is_string' ) === $forms ) {
					$strings[ $key ] = array_values( $forms );
				}
			}
		}

		return $strings;
	}

	/**
	 * @param array $scope Scope.
	 * @return int|null Strings imported; null when a file could not be backed up or read.
	 */
	private function take_over( array $scope ): ?int {
		$foreign = $this->foreign( $scope );
		if ( array() === $foreign ) {
			return 0;
		}
		$strings = $this->foreign_texts( $foreign );
		foreach ( $foreign as $ext => $path ) {
			$bytes = $this->fs->get( $path );
			if ( ! is_string( $bytes ) ) {
				return null;
			}
			$backup = $this->backup_path( $scope, $ext, $bytes );
			if ( null === $backup || ( '' !== $backup && ! $this->fs->put( $backup, $bytes ) ) ) {
				return null;
			}
		}

		$have = array();
		foreach ( $this->overrides->rows( $scope ) as $row ) {
			$have[ $row['ref'] ] = true;
		}
		$count = 0;
		$now   = gmdate( 'Y-m-d H:i:s' );
		foreach ( $strings as $key => $forms ) {
			$key   = (string) $key; // An all-digit msgid came back as an int array key.
			$at    = strpos( $key, "\x04" );
			$ctx   = false === $at ? '' : substr( $key, 0, $at );
			$msgid = false === $at ? $key : substr( $key, $at + 1 );
			$ref   = Babilim_Translation_Search::ref( $ctx, $msgid );
			if ( isset( $have[ $ref ] ) || '' === implode( '', $forms ) ) {
				continue;
			}
			foreach ( $forms as $i => $form ) {
				$saved = $this->overrides->put(
					$scope,
					array(
						'ref'          => $ref,
						'plural_index' => $i,
						'msgctxt'      => $ctx,
						'msgid'        => $msgid,
						'msgstr'       => $form,
						'status'       => Babilim_Overrides::STATUS_ACTIVE,
						'origin'       => 'file',
						'modified_gmt' => $now,
					)
				);
				if ( ! $saved ) {
					// Drop the forms already saved so a retry imports the whole string again (a ref that is present is skipped).
					$this->overrides->delete( $scope, $ref );
					return null;
				}
			}
			++$count;
		}
		return $count;
	}

	/**
	 * ext => path of the scope's custom/ files this editor did not write.
	 *
	 * @param array $scope Scope.
	 * @return array<string,string>
	 */
	private function foreign( array $scope ): array {
		$out = array();
		foreach ( $this->targets( $scope ) as $ext => $path ) {
			if ( $this->fs->exists( $path ) && self::GENERATOR !== $this->generator( $path ) ) {
				$out[ $ext ] = $path;
			}
		}
		return $out;
	}

	/**
	 * Where to back up a foreign file: `{domain}-{locale}.{ext}` the first
	 * time, then `{domain}-{locale}.{YmdHis}[-n].{ext}` (UTC), so no backup
	 * is ever overwritten. '' when a backup with these bytes already exists;
	 * null when no free name was found.
	 *
	 * @param array  $scope Scope.
	 * @param string $ext   Extension of the file.
	 * @param string $bytes Its contents.
	 */
	private function backup_path( array $scope, string $ext, string $bytes ): ?string {
		$dir   = Babilim_Paths::dir( 'custom/_backup/' . self::dir_type( $scope ) );
		$base  = $scope['domain'] . '-' . $scope['locale'];
		$first = $dir . '/' . $base . '.' . $ext;
		if ( ! $this->fs->exists( $first ) ) {
			return $first;
		}
		foreach ( $this->fs->list( $dir, $base . '.*' ) as $name ) {
			if ( str_ends_with( $name, '.' . $ext ) && $bytes === $this->fs->get( $dir . '/' . $name ) ) {
				return '';
			}
		}
		$stamp = gmdate( 'YmdHis' );
		for ( $n = 1; $n <= 100; ++$n ) {
			$path = $dir . '/' . $base . '.' . $stamp . ( 1 === $n ? '' : '-' . $n ) . '.' . $ext;
			if ( ! $this->fs->exists( $path ) ) {
				return $path;
			}
		}
		return null;
	}

	/**
	 * The part of a core entry key before a NUL (core keeps only the singular).
	 *
	 * @param string $key Key.
	 */
	private static function first_part( string $key ): string {
		return explode( "\0", $key )[0];
	}

	// -- helpers --------------------------------------------------------

	/**
	 * The X-Generator of one file; '' when it has none or cannot be read.
	 *
	 * @param string $path File.
	 */
	private function generator( string $path ): string {
		$bytes = $this->fs->get( $path );
		if ( ! is_string( $bytes ) ) {
			return '';
		}
		if ( str_ends_with( $path, '.json' ) ) {
			$decoded = json_decode( $bytes, true );
			return is_array( $decoded ) && is_string( $decoded['generator'] ?? null ) ? trim( $decoded['generator'] ) : '';
		}
		return Babilim_Translation_Header::generator(
			$path,
			static function ( string $p, int $offset, int $length ) use ( $bytes ): string {
				return substr( $bytes, $offset, $length );
			}
		);
	}

	/**
	 * ext => final path of a scope's three files.
	 *
	 * @param array $scope Scope.
	 * @return array<string,string>
	 */
	private function targets( array $scope ): array {
		$out = array();
		foreach ( self::EXTS as $ext ) {
			$out[ $ext ] = Babilim_Paths::file( 'custom/' . self::dir_type( $scope ), $scope['domain'], $scope['locale'], $ext );
		}
		return $out;
	}

	private static function dir_type( array $scope ): string {
		return 'theme' === $scope['kind'] ? 'themes' : 'plugins';
	}

	private static function valid( array $scope ): bool {
		return in_array( $scope['kind'] ?? null, array( 'plugin', 'theme' ), true )
			&& is_string( $scope['domain'] ?? null ) && Babilim_Paths::is_safe_name( $scope['domain'] )
			&& is_string( $scope['locale'] ?? null ) && Babilim_Paths::is_safe_locale( $scope['locale'] )
			&& is_string( $scope['slug'] ?? null );
	}

	private static function key( array $scope ): string {
		return $scope['kind'] . '/' . $scope['domain'] . '/' . $scope['locale'];
	}

	/**
	 * Cache invalidation after files were put in place or removed.
	 *
	 * @param array<string,string> $final ext => final path.
	 */
	private function invalidate( array $final ): void {
		Babilim_Installer::invalidate_cache_for_dir( dirname( $final['mo'] ) );
		foreach ( $final as $path ) {
			Babilim_Installer::invalidate_cache_for_file( $path );
		}
	}

	/**
	 * @return array<string,array> key => scope.
	 */
	private function dirty(): array {
		$stored = get_site_option( self::DIRTY_OPTION, array() );
		$out    = array();
		foreach ( is_array( $stored ) ? $stored : array() as $scope ) {
			if ( is_array( $scope ) && self::valid( $scope ) ) {
				$out[ self::key( $scope ) ] = $scope;
			}
		}
		return $out;
	}

	private function mark( array $scope, bool $dirty ): bool {
		$all = $this->dirty();
		$key = self::key( $scope );
		if ( $dirty ) {
			if ( isset( $all[ $key ] ) ) {
				return true;
			}
			$all[ $key ] = array(
				'kind'   => $scope['kind'],
				'slug'   => $scope['slug'],
				'domain' => $scope['domain'],
				'locale' => $scope['locale'],
			);
		} elseif ( isset( $all[ $key ] ) ) {
			unset( $all[ $key ] );
		} else {
			return true;
		}
		if ( array() === $all ) {
			return delete_site_option( self::DIRTY_OPTION );
		}
		return update_site_option( self::DIRTY_OPTION, $all );
	}
}
