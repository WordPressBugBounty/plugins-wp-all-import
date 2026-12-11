<?php
// phpcs:disable WordPress.WP.AlternativeFunctions,WordPress.NamingConventions.PrefixAllGlobals
if ( ! defined( 'ABSPATH' ) ) exit;
if ( ! function_exists('wp_all_import_get_gz')){

	function wp_all_import_get_gz($filename, $use_include_path = 0, $targetDir = false, $headers = false) {					

		$type = 'csv';
        if (!empty($headers['Content-Type']) && preg_match('%(csv|xml|json|sql|txt|xls|xlsx)$%i', $headers['Content-Type'])) {
            $type = $headers['Content-Type'];
        }

		$uploads = wp_upload_dir();	
		$targetDir = ( ! $targetDir ) ? wp_all_import_secure_file($uploads['basedir'] . DIRECTORY_SEPARATOR . PMXI_Plugin::UPLOADS_DIRECTORY ) : $targetDir;

		$tmpname = wp_unique_filename($targetDir, (strlen(basename($filename)) < 30) ? basename($filename) : time() );	
		$localPath = $targetDir  .'/'. wp_all_import_safe_download_name(urldecode(sanitize_file_name($tmpname)));

		$fp = @fopen($localPath, 'w');			
	    $file = preg_match('%^(https?|ftps?)://%i', $filename) ? false : @gzopen($filename, 'rb', $use_include_path);

	    if ($file) {
	        $first_chunk = true;
	        while (!gzeof($file)) {
	            $chunk = gzread($file, 1024);
	            if ($first_chunk and strpos($chunk, "<?") !== false and strpos($chunk, "</") !== false) {
	                $type = 'xml';
                    $first_chunk = false;
                    $chunk = substr($chunk, strpos($chunk, "<?"));
	            } // if it's a 1st chunk, then chunk <? symbols to detect XML file
	            @fwrite($fp, $chunk);
	        }
	        gzclose($file);
	    } 
	    else{

	    	$localGZpath = $targetDir  .'/'. wp_unique_filename($targetDir, basename($localPath));
			$request = get_file_curl($filename, $localGZpath, false, true);				

			if ( ! is_wp_error($request) ){

				$file = @gzopen($localGZpath, 'rb', $use_include_path);

				if ($file) {
			        $first_chunk = true;
			        while (!gzeof($file)) {
			            $chunk = gzread($file, 1024);			            
			            if ($first_chunk and strpos($chunk, "<?") !== false and strpos($chunk, "</") !== false) {
			                $type = 'xml';
                            $first_chunk = false;
                            $chunk = substr($chunk, strpos($chunk, "<?"));
			            } // if it's a 1st chunk, then chunk <? symbols to detect XML file
			            @fwrite($fp, $chunk);
			        }
			        gzclose($file);
			    } 

			    @unlink($localGZpath);

			}
			else {
				@fclose($fp);
				@unlink($localPath);
				@unlink($localGZpath);
				return $request;
			}

	    }
	    @fclose($fp);	    	    	    

	    if (strpos($headers['Content-Disposition'], 'tar.gz') !== false && class_exists('PharData'))
		{
			rename($localPath, $localPath . '.tar');
			wp_all_import_extract_tar($localPath . '.tar', $targetDir);
			@unlink($localPath . '.tar');

			$scanned_files = @scandir($targetDir);
			if (!empty($scanned_files) and is_array($scanned_files)){
			   	$files = array_diff($scanned_files, array('.','..'));
			    if (!empty($files)){
				    foreach ($files as $file) {
				    	if (preg_match('%\W(csv|xml|json|sql|txt|xls|xlsx)$%i', basename($file)))
				    	{
				    		$localPath = $targetDir . DIRECTORY_SEPARATOR . $file;
				    		break;
				    	}
				    }
				}
			}
		}

	    if (preg_match('%\W(gz)$%i', basename($localPath))){		    	
		    if (@rename($localPath, str_replace('.gz', '.' . $type, $localPath)))
		    	$localPath = str_replace('.gz', '.' . $type, $localPath);
		}
		else{
			if (@rename($localPath, $localPath . '.' . $type))
		    	$localPath = $localPath . '.' . $type;
		}
	   
	    return array('type' => $type, 'localPath' => $localPath);
	}
}

if ( ! function_exists('wp_all_import_extract_tar')){

	// Writes only allowed data and image files; PharData::extractTo() would write every entry, .php included.
	function wp_all_import_extract_tar($tarPath, $targetDir) {
		$written = array();
		try {
			$phar = new PharData($tarPath);
		} catch (Exception $e) {
			return $written;
		}

		$allowed = array_map('strtolower', (array) wp_all_import_get_allowed_zip_extensions());
		$data    = wp_all_import_get_data_file_extensions();
		$root    = 'phar://' . wp_normalize_path((string) realpath($tarPath)) . '/';

		foreach (new RecursiveIteratorIterator($phar) as $entry) {
			if ( ! $entry->isFile() ) {
				continue;
			}
			$name = wp_normalize_path($entry->getPathname());
			$name = (0 === strpos($name, $root)) ? substr($name, strlen($root)) : $entry->getFilename();

			$parts = array();
			foreach (explode('/', $name) as $part) {
				if ('' === $part || '.' === $part) {
					continue;
				}
				if ('..' === $part || '.' === $part[0] || false !== strpos($part, "\0")) {
					continue 2;
				}
				$parts[] = $part;
			}
			if (empty($parts)) {
				continue;
			}

			// Checked before sanitizing, which would turn "x.php.xml" into "x.php_.xml".
			$entryName = array_pop($parts);
			if ( wp_all_import_has_executable_name($entryName) ) {
				continue;
			}
			$fileName = sanitize_file_name($entryName);
			$ext      = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
			if ( ! in_array($ext, $allowed, true) || wp_all_import_has_executable_name($fileName) ) {
				continue;
			}
			// WordPress refuses .xml, .json and .sql uploads, so only non-data entries go through its type check.
			if ( ! in_array($ext, $data, true) && ! wp_all_import_is_safe_upload_filename($fileName) ) {
				continue;
			}

			$dir = rtrim($targetDir, '/\\');
			foreach ($parts as $part) {
				$dir .= '/' . sanitize_file_name($part);
			}
			if ( ! wp_mkdir_p($dir) ) {
				continue;
			}

			$contents = @file_get_contents($entry->getPathname());
			if (false !== $contents && 'svg' === strtolower(pathinfo($fileName, PATHINFO_EXTENSION))) {
				$contents = wp_all_import_sanitize_svg($contents, false);
			}
			if (false !== $contents && false !== @file_put_contents($dir . '/' . $fileName, $contents)) {
				$written[] = $dir . '/' . $fileName;
			}
		}

		return $written;
	}
}
