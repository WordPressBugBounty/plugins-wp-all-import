<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals
if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! function_exists('wp_all_import_has_executable_name') ) {
	// "file.php.jpg" runs as PHP on some servers, so an executable extension anywhere in the name counts.
	function wp_all_import_has_executable_name( $filename ) {
		$name = wp_all_import_basename( str_replace( '\\', '/', (string) $filename ) );

		if ( '' === $name || '.' === $name[0] || false !== strpos( $name, "\0" ) ) {
			return true;
		}

		$segments = explode( '.', $name );
		array_shift( $segments );
		foreach ( $segments as $segment ) {
			if ( preg_match( '/^(php[0-9]*|phtml?|pht|phar|phps|inc|cgi|pl|py|asp|aspx|jsp|shtml?|htaccess|user\.ini)$/i', trim( $segment ) ) ) {
				return true;
			}
		}

		return false;
	}
}

if ( ! function_exists('wp_all_import_is_safe_upload_filename') ) {
	function wp_all_import_is_safe_upload_filename( $filename ) {
		$name = wp_all_import_basename( str_replace( '\\', '/', (string) $filename ) );

		if ( wp_all_import_has_executable_name( $name ) ) {
			return false;
		}

		$segments = explode( '.', $name );
		array_shift( $segments );
		if ( empty( $segments ) ) {
			return true;
		}

		$ext = strtolower( end( $segments ) );
		if ( in_array( $ext, explode( '|', strtolower( wp_all_import_supported_image_extensions() ) ), true ) ) {
			return true;
		}

		$filetype = wp_check_filetype( $name, null );

		return ! empty( $filetype['ext'] ) && ! empty( $filetype['type'] );
	}
}

if ( ! function_exists('wp_all_import_safe_download_name') ) {
	// A feed's name comes from its URL: keep it only when every extension is plain data, else flatten it to a .tmp name.
	function wp_all_import_safe_download_name( $name ) {
		$name  = (string) $name;
		$parts = explode( '.', $name );
		array_shift( $parts );
		if ( empty( $parts ) ) {
			return $name;
		}

		$allowed = array( 'xml', 'csv', 'txt', 'json', 'sql', 'dat', 'psv', 'tsv', 'xls', 'xlsx', 'gz', 'gzip', 'zip', 'tar', 'tgz', 'tmp' );
		foreach ( $parts as $part ) {
			// WordPress renames feed.xml.gz to feed.xml_.gz, and numbers a name that is taken.
			if ( ! in_array( strtolower( preg_replace( '/_?(-\d+)?$/', '', $part ) ), $allowed, true ) ) {
				return preg_replace( '/[^A-Za-z0-9_-]+/', '_', $name ) . '.tmp';
			}
		}

		return $name;
	}
}

if ( ! function_exists('wp_all_import_files_dir_path') ) {
	function wp_all_import_files_dir_path( $relative ) {
		$uploads = wp_upload_dir();
		$base    = realpath( $uploads['basedir'] . DIRECTORY_SEPARATOR . PMXI_Plugin::FILES_DIRECTORY );
		if ( false === $base || false !== strpos( (string) $relative, "\0" ) ) {
			return false;
		}

		$path = realpath( $base . DIRECTORY_SEPARATOR . ltrim( str_replace( '%20', ' ', (string) $relative ), '/\\' ) );
		if ( false === $path || ! is_file( $path ) || 0 !== strpos( $path, $base . DIRECTORY_SEPARATOR ) ) {
			return false;
		}

		return $path;
	}
}

if ( ! function_exists( 'wp_all_import_is_uploads_file' ) ) {
	/**
	 * Whether a path sent with a request names a file inside the uploads folder, read as wp_all_import_get_absolute_path() reads it.
	 *
	 * @param string $path
	 * @return bool
	 */
	function wp_all_import_is_uploads_file( $path ) {
		$uploads = wp_upload_dir();
		$base    = realpath( $uploads['basedir'] );
		if ( false === $base || '' === (string) $path || false !== strpos( (string) $path, "\0" ) ) {
			return false;
		}

		$file = realpath( wp_all_import_get_absolute_path( (string) $path ) );

		return false !== $file && is_file( $file ) && 0 === strpos( $file, $base . DIRECTORY_SEPARATOR );
	}
}

if ( ! function_exists( 'wp_all_import_is_uploads_download' ) ) {
	/**
	 * Whether the "downloaded" details the wizard sends back name files inside the uploads folder.
	 *
	 * @param string $json
	 * @return bool
	 */
	function wp_all_import_is_uploads_download( $json ) {
		$downloaded = json_decode( (string) $json, true );

		return is_array( $downloaded ) && ! empty( $downloaded['filePath'] ) && is_string( $downloaded['filePath'] ) && wp_all_import_is_uploads_file( $downloaded['filePath'] )
			&& ( empty( $downloaded['csv_path'] ) || is_string( $downloaded['csv_path'] ) && wp_all_import_is_uploads_file( $downloaded['csv_path'] ) );
	}
}
