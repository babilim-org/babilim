<?php
/**
 * The closed set of values an error report may carry.
 *
 * The lists mirror the pinned contract's error catalog, and a unit test
 * compares them with the pinned copy so the two cannot drift apart. A
 * report whose code, action or origin is not listed here is never
 * recorded or sent.
 *
 * @package Babilim
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Catalog membership and install failure classification, independent of WordPress.
 */
final class Babilim_Error_Catalog {

	public const ERROR_CODES = array( 'download_failed', 'verify_failed', 'install_failed', 'upload_failed', 'load_failed' );

	public const ACTIONS = array( 'sync', 'download', 'install', 'rollback', 'upload', 'load', 'rebuild_index' );

	private const DOWNLOAD_FAILURE_ORIGINS = array(
		'download.http_request_failed',
		'download.http_request_not_executed',
		'download.unexpected_response',
		'download.invalid_response',
		'download.invalid_destination',
		'download.write_failed',
		'download.expired',
		'download.not_found',
		'download.wporg_unavailable',
		'download.internal_error',
	);

	private const VERIFICATION_FAILURE_ORIGINS = array(
		'installer.missing_package_manifest',
		'installer.invalid_package_manifest',
		'installer.package_manifest_mismatch',
		'installer.invalid_manifest_shape',
		'installer.invalid_build_id',
		'installer.invalid_kind',
		'installer.invalid_domain',
		'installer.invalid_locale',
		'installer.invalid_slug',
		'installer.invalid_text_domain',
		'installer.kind_mismatch',
		'installer.domain_mismatch',
		'installer.text_domain_mismatch',
		'installer.missing_text_domain_mo',
		'installer.missing_expected_file',
		'installer.sha256_mismatch',
		'installer.no_main_files',
		'installer.entries_mismatch',
		'installer.default_entries_mismatch',
		'installer.no_servable_main_files',
	);

	private const INSTALL_FAILURE_ORIGINS = array(
		'installer.staging_write_failed',
		'installer.backup_failed',
		'installer.rename_failed',
		'installer.rollback_copy_failed',
		'installer.hash_failed',
		'installer.manifest_write_failed',
		'installer.manifest_unavailable',
		'installer.text_domain_in_use',
		'installer.unzip_failed',
		'installer.l10n_entries_mismatch',
	);

	public const ORIGIN_IDS = array(
		'site.sync',
		'site.verify_installed',
		'installer.stage',
		'installer.commit',
		'upload.part',
		'upload.complete',
		'loader.translation_file',
		'loader.script_translations',
		'default_index.rebuild',
		...self::DOWNLOAD_FAILURE_ORIGINS,
		...self::VERIFICATION_FAILURE_ORIGINS,
		...self::INSTALL_FAILURE_ORIGINS,
	);

	/**
	 * Classifies a download or install result without reporting unrecognized values.
	 *
	 * @param string $code Result or WP_Error code.
	 * @return array{0:string,1:string,2:string} Error code, action, and origin ID.
	 */
	public static function install_failure( string $code ): array {
		$code            = (string) preg_replace( '/^babilim_/', '', $code );
		$download_origin = 'download.' . $code;
		if ( in_array( $download_origin, self::DOWNLOAD_FAILURE_ORIGINS, true ) ) {
			return array( 'download_failed', 'download', $download_origin );
		}
		$installer_origin = 'installer.' . $code;
		if ( in_array( $installer_origin, self::VERIFICATION_FAILURE_ORIGINS, true ) ) {
			return array( 'verify_failed', 'install', $installer_origin );
		}
		return array( 'install_failed', 'install', in_array( $installer_origin, self::INSTALL_FAILURE_ORIGINS, true ) ? $installer_origin : 'installer.commit' );
	}

	/**
	 * Whether all three values are listed in the catalog.
	 *
	 * @param string $error_code Error code.
	 * @param string $action     Action being performed.
	 * @param string $origin_id  Where in the plugin it happened.
	 * @return bool
	 */
	public static function is_valid( string $error_code, string $action, string $origin_id ): bool {
		return in_array( $error_code, self::ERROR_CODES, true )
			&& in_array( $action, self::ACTIONS, true )
			&& in_array( $origin_id, self::ORIGIN_IDS, true );
	}
}
