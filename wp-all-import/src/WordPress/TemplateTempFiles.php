<?php

namespace Wpai\WordPress;

if ( ! defined( 'ABSPATH' ) ) exit;

class TemplateTempFiles {
	const PREFIX = 'xim_id_';
	const MAX_AGE = DAY_IN_SECONDS;
	const BATCH = 5000;
	const LOCK = 'wpai_template_tempfile_sweep_lock';
	const LOCK_TTL = 300;

	/**
	 * Deletes leftover import template files older than a day from the temp dir.
	 *
	 * @return int|false Files removed, or false when another request holds the lock.
	 */
	public static function sweep($limit = self::BATCH, $dir = null) {
		if ( ! self::lock()) {
			return false;
		}

		$removed = 0;
		try {
			// Template files are written to the PHP temp dir, which ignores WP_TEMP_DIR.
			$dir = \trailingslashit($dir === null ? \sys_get_temp_dir() : $dir);
			$cutoff = \time() - self::MAX_AGE;
			// opendir rather than scandir: the directory can hold millions of entries.
			$handle = @\opendir($dir);
			if ($handle) {
				while ($removed < $limit && false !== ($name = \readdir($handle))) {
					if (0 !== \strpos($name, self::PREFIX)) {
						continue;
					}
					$path = $dir . $name;
					$mtime = @\filemtime($path);
					if ($mtime && $mtime < $cutoff && \is_file($path)) {
						\wp_delete_file($path);
						if ( ! \file_exists($path)) {
							$removed++;
						}
					}
				}
				\closedir($handle);
			}
		} finally {
			self::unlock();
		}

		return $removed;
	}

	public static function sweepAfterImport($logger = null) {
		$removed = self::sweep();
		if ($removed && $logger) {
			/* translators: %d: number of files removed */
			\call_user_func($logger, \sprintf(\_n('Removed %d leftover temporary file older than a day.', 'Removed %d leftover temporary files older than a day.', $removed, 'wp-all-import'), $removed));
		}
		return $removed;
	}

	/**
	 * @return int|false
	 */
	public static function sweepAll($seconds = 20, $dir = null) {
		$total = 0;
		$deadline = \microtime(true) + $seconds;
		do {
			$removed = self::sweep(self::BATCH, $dir);
			if (false === $removed) {
				return $total ? $total : false;
			}
			$total += $removed;
		} while ($removed >= self::BATCH && \microtime(true) < $deadline);

		return $total;
	}

	private static function lock() {
		if (\add_option(self::LOCK, \time(), '', 'no')) {
			return true;
		}
		$since = (int) \get_option(self::LOCK);
		if ($since && $since > \time() - self::LOCK_TTL) {
			return false;
		}
		// A request that died mid-sweep left the lock behind.
		\delete_option(self::LOCK);
		return \add_option(self::LOCK, \time(), '', 'no');
	}

	private static function unlock() {
		\delete_option(self::LOCK);
	}
}
