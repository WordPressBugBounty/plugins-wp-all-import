<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals
if ( ! defined( 'ABSPATH' ) ) exit;

if(!function_exists('wp_all_import_sanitize_svg')) {
	// Returns false when the SVG cannot be sanitized, so no caller keeps it unsanitized.
	function wp_all_import_sanitize_svg( $svg, $is_file_path = true ) {
		try {
			$sanitizer = new \Soflyy\WpAllImport\Vendor\enshrined\svgSanitize\Sanitizer();

			if ( $is_file_path ) {
				$svgContents  = file_get_contents( $svg );
				$sanitizedSvg = $svgContents === false ? false : $sanitizer->sanitize( $svgContents );
				if ( ! $sanitizedSvg ) {
					return false;
				}
				file_put_contents( $svg, $sanitizedSvg );
			}else{
				$svg = $sanitizer->sanitize( $svg );
			}
		} catch ( \Throwable $e ) {
			return false;
		}

		return $svg;
	}
}

if ( ! function_exists( 'wp_all_import_sanitize_extracted_svgs' ) ) {
	/**
	 * Sanitizes the SVG files a PclZip extract() wrote, and deletes any that cannot be sanitized.
	 *
	 * @param array|int $extracted The list extract() returned
	 * @return array|int The same list, with deleted files no longer marked ok
	 */
	function wp_all_import_sanitize_extracted_svgs( $extracted ) {
		if ( ! is_array( $extracted ) ) {
			return $extracted;
		}
		foreach ( $extracted as $i => $file ) {
			if ( isset( $file['status'], $file['filename'] ) && 'ok' === $file['status'] && preg_match( '%\.svg$%i', $file['filename'] ) && false === wp_all_import_sanitize_svg( $file['filename'] ) ) {
				wp_delete_file( $file['filename'] );
				$extracted[ $i ]['status'] = 'filtered';
			}
		}

		return $extracted;
	}
}
