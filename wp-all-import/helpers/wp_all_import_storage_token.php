<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals
if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! function_exists( 'wp_all_import_storage_token' ) ) {
	function wp_all_import_storage_token() {
		static $resume_checked = false;

		$token = get_option( 'wp_all_import_storage_token' );
		if ( ! is_string( $token ) || strlen( $token ) < 32 ) {
			return wp_all_import_create_storage_token();
		}

		if ( ! $resume_checked ) {
			$resume_checked = true;
			wp_all_import_resume_log_move( $token );
		}

		return $token;
	}
}

if ( ! function_exists( 'wp_all_import_create_storage_token' ) ) {
	function wp_all_import_create_storage_token() {
		global $wpdb;

		$new = wp_generate_password( 64, false, false );
		// Not add_option(): its ON DUPLICATE KEY UPDATE would replace a token another request has already used.
		$created = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('wp_all_import_storage_token', %s, 'yes')", $new ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'wp_all_import_storage_token', 'options' );
		$token = (string) $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'wp_all_import_storage_token'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared

		if ( 1 === (int) $created && $token === $new ) {
			wp_all_import_run_log_move( $token );
		}

		return $token;
	}
}

if ( ! function_exists( 'wp_all_import_run_log_move' ) ) {
	function wp_all_import_run_log_move( $token ) {
		update_option( 'wp_all_import_log_move_started', time(), true );
		wp_all_import_move_salted_folders( $token );
		delete_option( 'wp_all_import_log_move_started' );
	}
}

if ( ! function_exists( 'wp_all_import_resume_log_move' ) ) {
	function wp_all_import_resume_log_move( $token ) {
		$started = (int) get_option( 'wp_all_import_log_move_started' );
		// A move still marked as started after ten minutes was cut off by a timeout or a crash.
		if ( $started && $started < time() - 600 ) {
			wp_all_import_run_log_move( $token );
		}
	}
}

if ( ! function_exists( 'wp_all_import_move_salted_folders' ) ) {
	function wp_all_import_move_salted_folders( $new_secret, $basedir = null ) {
		global $wpdb;

		if ( null === $basedir ) {
			$uploads = wp_upload_dir();
			$basedir = $uploads['basedir'];
		}
		$history = array_flip( (array) $wpdb->get_col( 'SELECT id FROM ' . PMXI_Plugin::getInstance()->getTablePrefix() . 'history' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
		$moved   = 0;

		$logs = $basedir . DIRECTORY_SEPARATOR . PMXI_Plugin::LOGS_DIRECTORY;
		foreach ( (array) glob( $logs . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR ) as $dir ) {
			if ( ! wp_all_import_isValidMd5( basename( $dir ) ) ) {
				continue;
			}
			$moved_here = 0;
			foreach ( (array) glob( $dir . DIRECTORY_SEPARATOR . '*' ) as $file ) {
				if ( ! preg_match( '/^(\d+)\./', basename( $file ), $m ) || ! isset( $history[ $m[1] ] ) || ! is_file( $file ) ) {
					continue;
				}
				$target = $logs . DIRECTORY_SEPARATOR . md5( $m[1] . $new_secret );
				if ( $target === $dir ) {
					continue;
				}
				wp_mkdir_p( $target );
				if ( ! file_exists( $target . DIRECTORY_SEPARATOR . 'index.php' ) ) {
					@touch( $target . DIRECTORY_SEPARATOR . 'index.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch,WordPress.PHP.NoSilencedErrors.Discouraged
				}
				if ( ! file_exists( $target . DIRECTORY_SEPARATOR . basename( $file ) ) && @rename( $file, $target . DIRECTORY_SEPARATOR . basename( $file ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename,WordPress.PHP.NoSilencedErrors.Discouraged
					$moved++;
					$moved_here++;
				}
			}
			// Only folders this move emptied: an empty one may have just been created for a log being written.
			if ( $moved_here && ! array_diff( (array) scandir( $dir ), array( '.', '..', 'index.php' ) ) ) {
				wp_all_import_rmdir( $dir );
			}
		}

		return $moved;
	}
}
