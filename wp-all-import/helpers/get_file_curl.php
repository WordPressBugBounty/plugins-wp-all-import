<?php
// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.NamingConventions.PrefixAllGlobals
if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! function_exists( 'get_file_curl' ) ):

	function get_file_curl( $url, $fullpath, $to_variable = false, $iteration = false ) {
		if ( ! preg_match( '%^(http|ftp)s?://%i', $url ) || pmxi_is_private_ip( $url ) ) {
			return false;
		}

		$response = pmxi_remote_get( $url, array(
			'timeout' => apply_filters( 'pmxi_file_download_timeout', 15 ),
			'headers' => array(
				'User-Agent' => 'WP All Import (version:'.PMXI_VERSION.')',
			),
		) );

		if ( ! is_wp_error( $response ) and ( ! isset( $response['response']['code'] ) or isset( $response['response']['code'] ) and ! in_array( $response['response']['code'], array(
					401,
					403,
					404
				) ) ) ) {
			$rawdata = wp_remote_retrieve_body( $response );

			if ( empty( $rawdata ) ) {
				$result = pmxi_curl_download( $url, $fullpath, $to_variable );
				if ( ! $result and $iteration === false ) {
					$new_url = wp_all_import_translate_uri( $url );

					return ( $new_url !== $url ) ? get_file_curl( $new_url, $fullpath, $to_variable, true ) : $result;
				}

				return $result;
			}else{
				if(preg_match( '%\W(svg)$%i', basename( $fullpath ))){
					$rawdata = wp_all_import_sanitize_svg($rawdata, false);
				}
			}

			// Ensure we don't have a .php extension as it's often blocked on hosts in the uploads folder.
			$fullpath = str_replace( '.php', '.tmp', $fullpath );

			if ( strlen( $rawdata ) !== (int) @file_put_contents( $fullpath, $rawdata ) ) {
				$fp      = @fopen( $fullpath, 'w' );
				$written = false !== $fp ? fwrite( $fp, $rawdata ) : false;
				false !== $fp && fclose( $fp );
				if ( strlen( $rawdata ) !== $written ) {
					@unlink( $fullpath );
					return false;
				}
			}

			if ( preg_match( '%\W(svg)$%i', basename( $fullpath ) ) or preg_match( '%\W(' . wp_all_import_supported_image_extensions() . ')$%i', basename( $fullpath ) ) and ( ! ( $image_info = apply_filters( 'pmxi_getimagesize', @getimagesize( $fullpath ), $fullpath ) ) or ! in_array( $image_info[2], wp_all_import_supported_image_types() ) ) ) {
				$result = pmxi_curl_download( $url, $fullpath, $to_variable );
				if ( ! $result ) {
					@unlink( $fullpath );
				}
				if ( ! $result and $iteration === false ) {
					$new_url = wp_all_import_translate_uri( $url );

					return ( $new_url !== $url ) ? get_file_curl( $new_url, $fullpath, $to_variable, true ) : $result;
				}

				return $result;
			}

			return ( $to_variable ) ? $rawdata : true;
		} else {
			$use_only_wp_http_api = apply_filters( 'wp_all_import_use_only_wp_http_api', false );

			if ( false == $use_only_wp_http_api ) {
				$curl = pmxi_curl_download( $url, $fullpath, $to_variable );

				if ( $curl === false and $iteration === false ) {
					$new_url = wp_all_import_translate_uri( $url );

					return ( $new_url !== $url ) ? get_file_curl( $new_url, $fullpath, $to_variable, true ) : ( is_wp_error( $response ) ? $response : false );
				}

				return ( $curl === false ) ? ( is_wp_error( $response ) ? $response : false ) : $curl;
			}

			return $response;
		}
	}

endif;

if ( ! function_exists( 'pmxi_remote_get' ) ) {
	function pmxi_remote_get( $url, $args = array() ) {
		if ( ! preg_match( '%^https?://%i', $url ) || pmxi_is_private_ip( $url ) ) {
			return new WP_Error( 'pmxi_url_refused', __( 'The download was refused because its address is private, local or not http(s).', 'wp-all-import' ) );
		}

		$current_url  = $url;
		$pin_connection = function ( $handle ) use ( &$current_url ) {
			pmxi_pin_connection( $handle, $current_url );
		};
		$check_redirect = function ( $location ) use ( &$current_url ) {
			if ( ! pmxi_redirect_is_allowed( $current_url, $location ) ) {
				$exception = class_exists( '\WpOrg\Requests\Exception' ) ? '\WpOrg\Requests\Exception' : 'Requests_Exception';
				throw new $exception( __( 'The download was redirected to a private or local network address, which WP All Import does not download from.', 'wp-all-import' ), 'pmxi_redirect_refused' );
			}
			$current_url = $location;
		};
		add_action( 'http_api_curl', $pin_connection );
		add_action( 'requests-requests.before_redirect', $check_redirect );
		$response = wp_remote_request( $url, array_merge( array( 'method' => 'GET' ), $args ) );
		remove_action( 'http_api_curl', $pin_connection );
		remove_action( 'requests-requests.before_redirect', $check_redirect );

		return $response;
	}
}

if ( ! function_exists( 'pmxi_url_host' ) ) {
	/**
	 * The host cURL would connect to. It drops a trailing dot and an IPv6 zone, and reads international names in their ASCII form.
	 *
	 * @param string $url
	 * @return string Empty when the URL has no readable host
	 */
	function pmxi_url_host( $url ) {
		$host = trim( (string) parse_url( $url, PHP_URL_HOST ), '[]' );
		// cURL percent-decodes a host before it looks it up, so 127.0.0.%31 must be read as 127.0.0.1.
		if ( false !== strpos( $host, '%' ) && false === strpos( $host, ':' ) ) {
			for ( $i = 0; $i < 5 && rawurldecode( $host ) !== $host; $i++ ) {
				$host = rawurldecode( $host );
			}
			if ( preg_match( '~[\x00-\x20\x7f%/\\\\@?#:\[\]]~', $host ) ) {
				return '';
			}
		}
		$host = strtolower( rtrim( $host, '.' ) );
		if ( false !== strpos( $host, ':' ) ) {
			$host = preg_replace( '/%.*$/', '', $host );
			$host = filter_var( $host, FILTER_VALIDATE_IP ) ? $host : '';
		}
		if ( preg_match( '/[^\x00-\x7f]/', $host ) ) {
			$ascii = function_exists( 'idn_to_ascii' ) && defined( 'INTL_IDNA_VARIANT_UTS46' ) ? idn_to_ascii( $host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46 ) : false;
			if ( ! $ascii ) {
				$encoder = class_exists( '\WpOrg\Requests\IdnaEncoder' ) ? '\WpOrg\Requests\IdnaEncoder' : 'Requests_IDNAEncoder';
				try {
					$ascii = class_exists( $encoder ) ? call_user_func( array( $encoder, 'encode' ), $host ) : '';
				} catch ( Exception $e ) {
					$ascii = '';
				}
			}
			$host = rtrim( strtolower( (string) $ascii ), '.' );
		}

		return $host;
	}
}

if ( ! function_exists( 'pmxi_url_with_host' ) ) {
	/**
	 * @param string $url
	 * @param string $host Host name or IP address, without brackets
	 * @return string The URL with its host replaced
	 */
	function pmxi_url_with_host( $url, $host ) {
		$host = false !== strpos( $host, ':' ) ? '[' . $host . ']' : $host;

		return preg_replace( '%^([a-z]+://(?:[^/?#]*@)?)(?:\[[^\]]*\]|[^/?#:]*)%i', '${1}' . $host, $url, 1 );
	}
}

if ( ! function_exists( 'pmxi_url_port' ) ) {
	/**
	 * @param string $url
	 * @return int
	 */
	function pmxi_url_port( $url ) {
		$port   = (int) parse_url( $url, PHP_URL_PORT );
		$scheme = strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) );
		$ports  = array( 'http' => 80, 'https' => 443, 'ftp' => 21, 'ftps' => 990 );

		return $port ? $port : ( isset( $ports[ $scheme ] ) ? $ports[ $scheme ] : 0 );
	}
}

if ( ! function_exists( 'pmxi_is_site_host' ) ) {
	/**
	 * Whether a host is this site's own, with or without www, or another site of its network.
	 *
	 * @param string $host
	 * @return bool
	 */
	function pmxi_is_site_host( $host ) {
		$bare = preg_replace( '/^www\./', '', $host );
		foreach ( pmxi_site_urls() as $site_url ) {
			if ( preg_replace( '/^www\./', '', pmxi_url_host( $site_url ) ) === $bare ) {
				return true;
			}
		}

		return is_multisite() && function_exists( 'get_sites' ) && get_sites( array( 'domain__in' => array( $bare, 'www.' . $bare ), 'count' => true ) ) > 0;
	}
}

if ( ! function_exists( 'pmxi_site_urls' ) ) {
	function pmxi_site_urls() {
		$uploads = wp_upload_dir( null, false );

		return array_filter( array( home_url(), site_url(), network_home_url(), isset( $uploads['baseurl'] ) ? $uploads['baseurl'] : '' ) );
	}
}

if ( ! function_exists( 'pmxi_is_site_port' ) ) {
	/**
	 * Ports a same-server URL may use: its scheme's usual one and the ones the site is served on, not whatever else listens there. A local development site may use any.
	 *
	 * @param string $url
	 * @param string $host
	 * @return bool
	 */
	function pmxi_is_site_port( $url, $host ) {
		$home = pmxi_url_host( home_url() );
		if ( preg_match( '/(^|\.)(localhost|test)$/', $home ) || '::1' === $home || 0 === strpos( $home, '127.' ) || ( function_exists( 'wp_get_environment_type' ) && in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) ) {
			return true;
		}

		$scheme = preg_replace( '%:.*$%s', '', $url );
		$ports  = array_merge( array( pmxi_url_port( $scheme . '://' . $host . '/' ) ), array_map( 'pmxi_url_port', pmxi_site_urls() ) );

		return in_array( pmxi_url_port( $url ), array_map( 'intval', (array) apply_filters( 'http_allowed_safe_ports', array_values( array_unique( $ports ) ), $host, $url ) ), true );
	}
}

if ( ! function_exists( 'pmxi_check_host' ) ) {
	/**
	 * Resolves a host once per request. The answer is what the check judged, and what a connection is pinned to.
	 *
	 * @param string $host Host name or IP literal, as pmxi_url_host() gives it
	 * @return array{private: bool, own: bool, addresses: string[]} private: has a private address that is not the server's own; own: has the server's own private address
	 */
	function pmxi_check_host( $host ) {
		static $answers = array();

		if ( ! isset( $answers[ $host ] ) || time() - $answers[ $host ]['time'] > 60 ) {
			$private  = false;
			$is_own   = false;
			$resolved = apply_filters( 'pmxi_resolved_host_addresses', pmxi_resolve_host( $host ), $host );
			foreach ( $resolved as $ip ) {
				if ( pmxi_ip_is_private( $ip ) ) {
					$own     = isset( $own ) ? $own : pmxi_server_address();
					$is_own  = $is_own || $ip === $own;
					$private = $private || $ip !== $own;
				}
			}
			$answers[ $host ] = array( 'private' => $private, 'own' => $is_own, 'addresses' => $resolved, 'time' => time() );
		}

		return $answers[ $host ];
	}
}

if ( ! function_exists( 'pmxi_server_address' ) ) {
	/**
	 * @return string The address this server's name resolves to, or empty when it is a loopback one such as Debian's 127.0.1.1
	 */
	function pmxi_server_address() {
		$name = php_uname( 'n' );
		$ips  = (array) apply_filters( 'pmxi_resolved_host_addresses', array( gethostbyname( $name ) ), $name );
		$own  = (string) reset( $ips );

		return ( 0 === strpos( $own, '127.' ) || '::1' === $own ) ? '' : $own;
	}
}

if ( ! function_exists( 'pmxi_is_private_ip' ) ) {
	function pmxi_is_private_ip( $url ) {
		$host = pmxi_url_host( $url );

		if ( '' === $host ) {
			// cURL connects for some URLs that parse_url() cannot read, such as http:///127.0.0.1/.
			return (bool) preg_match( '%^(http|ftp)s?:%i', $url );
		}

		$checked = pmxi_check_host( $host );
		if ( ! $checked['private'] && ! $checked['own'] ) {
			return false;
		}

		// A name that is not the site's own must resolve to the server's own address only.
		$is_site = pmxi_is_site_host( $host );
		if ( ( ! $checked['private'] || $is_site ) && pmxi_is_site_port( $url, $host ) ) {
			return false;
		}

		// WordPress hooks this filter to allow the site's own name on every port.
		$core_filters = $is_site ? array( array( 'allowed_http_request_hosts', 10 ), array( 'ms_allowed_http_request_hosts', 20 ) ) : array();
		foreach ( $core_filters as $i => $filter ) {
			if ( ! remove_filter( 'http_request_host_is_external', $filter[0], $filter[1] ) ) {
				unset( $core_filters[ $i ] );
			}
		}
		$is_allowed = apply_filters( 'http_request_host_is_external', false, $host, $url );
		foreach ( $core_filters as $filter ) {
			add_filter( 'http_request_host_is_external', $filter[0], $filter[1], 2 );
		}

		return ! $is_allowed;
	}
}

if ( ! function_exists( 'pmxi_resolve_host' ) ) {
	/**
	 * @param string $host Host name or IP literal, without brackets
	 * @return string[] Every IPv4 and IPv6 address it resolves to
	 */
	function pmxi_resolve_host( $host ) {
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return array( $host );
		}
		$shorthand = pmxi_ipv4_shorthand( $host );
		if ( null !== $shorthand ) {
			return array( $shorthand );
		}
		// cURL connects these to loopback without a lookup.
		if ( preg_match( '/(^|\.)localhost$/', $host ) ) {
			return array( '127.0.0.1' );
		}

		if ( function_exists( 'gethostbynamel' ) ) {
			$ips = @gethostbynamel( $host );
		} else {
			$ip  = @gethostbyname( $host );
			$ips = $ip !== $host ? array( $ip ) : false;
		}
		$ips = is_array( $ips ) ? $ips : array();

		// An AAAA query skips /etc/hosts and can stall without DNS, so a host with IPv4 addresses is checked, and downloaded, over IPv4 only.
		if ( $ips ) {
			$GLOBALS['pmxi_hosts_checked_on_ipv4'][ strtolower( $host ) ] = true;
		} elseif ( function_exists( 'dns_get_record' ) ) {
			foreach ( (array) @dns_get_record( $host, DNS_AAAA ) as $record ) {
				if ( ! empty( $record['ipv6'] ) ) {
					$ips[] = $record['ipv6'];
				}
			}
		}

		return $ips;
	}
}

if ( ! function_exists( 'pmxi_ip_is_private' ) ) {
	/**
	 * Private, loopback, link-local and reserved addresses, IPv4 and IPv6.
	 *
	 * @param string $ip
	 * @return bool
	 */
	function pmxi_ip_is_private( $ip ) {
		$bytes = @inet_pton( $ip );
		if ( false === $bytes ) {
			return false;
		}
		// PHP 7.4 reads an IPv6 address carrying an IPv4 one (::ffff:a.b.c.d, ::ffff:0:a.b.c.d, ::a.b.c.d) as public whatever the IPv4 inside it.
		$prefix = substr( $bytes, 0, 12 );
		if ( 16 === strlen( $bytes ) && in_array( $prefix, array( str_repeat( "\0", 12 ), str_repeat( "\0", 10 ) . "\xff\xff", str_repeat( "\0", 8 ) . "\xff\xff\0\0" ), true ) && str_repeat( "\0", 16 ) !== $bytes && str_repeat( "\0", 15 ) . "\1" !== $bytes ) {
			$bytes = substr( $bytes, 12 );
			$ip    = inet_ntop( $bytes );
		} elseif ( 16 === strlen( $bytes ) ) {
			foreach ( pmxi_ipv6_embedded_ipv4( $bytes ) as $embedded ) {
				if ( pmxi_ip_is_private( $embedded ) ) {
					return true;
				}
			}
		}

		// 100.64.0.0/10, carrier-grade NAT; PHP counts it as public.
		if ( 4 === strlen( $bytes ) && 100 === ord( $bytes[0] ) && 64 === ( ord( $bytes[1] ) & 0xc0 ) ) {
			return true;
		}

		return false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}
}

if ( ! function_exists( 'pmxi_ipv6_embedded_ipv4' ) ) {
	/**
	 * IPv4 addresses that an IPv6 address carries and that translation or tunneling reaches: 6to4, NAT64, Teredo and ISATAP.
	 *
	 * @param string $bytes A packed 16-byte IPv6 address
	 * @return string[] Dotted IPv4 addresses
	 */
	function pmxi_ipv6_embedded_ipv4( $bytes ) {
		$found = array();
		if ( "\x20\x02" === substr( $bytes, 0, 2 ) ) {
			$found[] = substr( $bytes, 2, 4 );
		}
		if ( "\0\x64\xff\x9b" . str_repeat( "\0", 8 ) === substr( $bytes, 0, 12 ) ) {
			$found[] = substr( $bytes, 12, 4 );
		}
		if ( "\0\x64\xff\x9b\0\x01" === substr( $bytes, 0, 6 ) ) {
			$found[] = substr( $bytes, 6, 2 ) . substr( $bytes, 9, 2 );
		}
		if ( "\x20\x01\0\0" === substr( $bytes, 0, 4 ) ) {
			$found[] = substr( $bytes, 4, 4 );
			$found[] = substr( $bytes, 12, 4 ) ^ "\xff\xff\xff\xff";
		}
		if ( in_array( substr( $bytes, 8, 4 ), array( "\0\0\x5e\xfe", "\x02\0\x5e\xfe" ), true ) ) {
			$found[] = substr( $bytes, 12, 4 );
		}

		return array_map( 'inet_ntop', $found );
	}
}

if ( ! function_exists( 'pmxi_ipv4_shorthand' ) ) {
	/**
	 * cURL reads hosts like 0, 0x7f.1 or 2130706433 as IPv4 addresses, which DNS does not resolve.
	 *
	 * @param string $host
	 * @return string|null Dotted IPv4 address, or null when the host is not such a shorthand
	 */
	function pmxi_ipv4_shorthand( $host ) {
		if ( ! preg_match( '/^(?:0x[0-9a-f]*|[0-9]+)(?:\.(?:0x[0-9a-f]*|[0-9]+)){0,3}$/i', $host ) ) {
			return null;
		}
		$parts = array();
		foreach ( explode( '.', $host ) as $part ) {
			if ( 0 === stripos( $part, '0x' ) ) {
				$parts[] = hexdec( substr( $part, 2 ) === '' ? '0' : substr( $part, 2 ) );
			} elseif ( strlen( $part ) > 1 && '0' === $part[0] ) {
				$parts[] = preg_match( '/^[0-7]+$/', $part ) ? octdec( $part ) : null;
			} else {
				$parts[] = (float) $part;
			}
		}
		if ( in_array( null, $parts, true ) ) {
			return null;
		}
		$last  = array_pop( $parts );
		$max   = array( 4294967295, 16777215, 65535, 255 );
		if ( $last > $max[ count( $parts ) ] ) {
			return null;
		}
		$value = $last;
		foreach ( $parts as $i => $part ) {
			if ( $part > 255 ) {
				return null;
			}
			$value += $part * pow( 256, 3 - $i );
		}

		return long2ip( (int) $value );
	}
}

if ( ! function_exists( 'pmxi_redirect_is_allowed' ) ) {
	/**
	 * A redirect may stay on the host and port it came from; any other gets the same private-address check as the starting URL.
	 *
	 * @param string $from_url
	 * @param string $to_url
	 *
	 * @return bool
	 */
	function pmxi_redirect_is_allowed( $from_url, $to_url ) {
		$to_host = pmxi_url_host( $to_url );
		if ( '' === $to_host || ! preg_match( '%^https?$%i', (string) parse_url( $to_url, PHP_URL_SCHEME ) ) ) {
			return false;
		}

		if ( pmxi_url_host( $from_url ) === $to_host && pmxi_url_port( $from_url ) === pmxi_url_port( $to_url ) ) {
			return true;
		}

		return ! pmxi_is_private_ip( $to_url );
	}
}

if ( ! function_exists( 'pmxi_hold_to_ipv4' ) ) {
	/**
	 * Only a host's IPv4 addresses are checked when it has any, so cURL must not connect to it over IPv6.
	 *
	 * @param resource|\CurlHandle $handle
	 * @param string               $url
	 */
	function pmxi_hold_to_ipv4( $handle, $url ) {
		$host = pmxi_url_host( $url );
		if ( '' !== $host && ! empty( $GLOBALS['pmxi_hosts_checked_on_ipv4'][ $host ] ) && defined( 'CURLOPT_IPRESOLVE' ) ) {
			curl_setopt( $handle, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4 );
		}
	}
}

if ( ! function_exists( 'pmxi_pin_connection' ) ) {
	/**
	 * Connects to the addresses the private-address check resolved instead of looking the host up again, which closes the DNS rebinding window.
	 *
	 * @param resource|\CurlHandle $handle
	 * @param string               $url
	 */
	function pmxi_pin_connection( $handle, $url ) {
		pmxi_hold_to_ipv4( $handle, $url );

		$host     = pmxi_url_host( $url );
		$url_host = (string) parse_url( $url, PHP_URL_HOST );
		if ( '' !== $host && ( preg_match( '/[^\x00-\x7f]/', $url_host ) || ( false !== strpos( $url_host, '%' ) && false === strpos( $url_host, ':' ) ) ) ) {
			// The converted or decoded name, so that cURL cannot convert it to a different one.
			curl_setopt( $handle, CURLOPT_URL, pmxi_url_with_host( $url, $host ) );
		}
		if ( '' === $host || ! defined( 'CURLOPT_RESOLVE' ) || filter_var( $host, FILTER_VALIDATE_IP ) || null !== pmxi_ipv4_shorthand( $host ) ) {
			return;
		}

		$checked = pmxi_check_host( $host );
		$port    = pmxi_url_port( $url );
		if ( empty( $checked['addresses'] ) || ! $port ) {
			return;
		}

		$addresses = array();
		foreach ( $checked['addresses'] as $ip ) {
			$addresses[] = false !== strpos( $ip, ':' ) ? '[' . $ip . ']' : $ip;
		}
		// cURL looks up a trailing dot as part of the name.
		$entries = array();
		foreach ( array( $host, $host . '.' ) as $name ) {
			$entries[] = $name . ':' . $port . ':' . implode( ',', $addresses );
		}
		curl_setopt( $handle, CURLOPT_RESOLVE, $entries );
	}
}

if ( ! function_exists( 'pmxi_open_url' ) ) {
	/**
	 * Opens an http(s) URL with PHP's own client, for servers that turn cURL away. Each hop is checked, and connects to an address that was checked.
	 *
	 * @param string $url
	 * @param int    $timeout
	 * @param array  $headers Set to the response headers of every hop, such as Content-Type; repeated ones as an array
	 *
	 * @return resource|false
	 */
	function pmxi_open_url( $url, $timeout = 5, &$headers = array() ) {
		$headers = array();
		for ( $redirects = 0; $redirects <= 20; $redirects++ ) {
			if ( ! preg_match( '%^https?://%i', $url ) || pmxi_is_private_ip( $url ) ) {
				return false;
			}

			$host    = pmxi_url_host( $url );
			$checked = pmxi_check_host( $host );
			$name    = false !== strpos( $host, ':' ) ? '[' . $host . ']' : $host;
			$port    = (int) parse_url( $url, PHP_URL_PORT );
			$context = stream_context_create( array(
				'http' => array(
					'timeout'         => $timeout,
					'follow_location' => 0,
					'header'          => 'Host: ' . $name . ( $port ? ':' . $port : '' ),
				),
				'ssl'  => array( 'peer_name' => $host ),
			) );

			$stream = false;
			foreach ( $checked['addresses'] as $ip ) {
				$stream = @fopen( pmxi_url_with_host( $url, $ip ), 'rb', false, $context );
				if ( $stream ) {
					break;
				}
			}
			if ( ! $stream ) {
				return false;
			}

			$meta     = stream_get_meta_data( $stream );
			$status   = 0;
			$location = '';
			foreach ( (array) $meta['wrapper_data'] as $line ) {
				if ( preg_match( '%^HTTP/\S+\s+(\d+)%i', $line, $match ) ) {
					$status = (int) $match[1];
				} elseif ( preg_match( '%^([^:]+):\s*(.*)$%', $line, $match ) ) {
					$headers  = array_merge_recursive( $headers, array( ucwords( strtolower( $match[1] ), '-' ) => $match[2] ) );
					$location = 0 === strcasecmp( $match[1], 'Location' ) ? $match[2] : $location;
				}
			}
			if ( $status < 300 || $status >= 400 ) {
				return $stream;
			}

			fclose( $stream );
			$location = '' === $location ? '' : WP_Http::make_absolute_url( $location, $url );
			if ( '' === $location || ! pmxi_redirect_is_allowed( $url, $location ) ) {
				return false;
			}
			$url = $location;
		}

		return false;
	}
}

if ( ! function_exists( 'pmxi_stream_download' ) ) {
	/**
	 * Second try for a file that get_file_curl() could not download, with the same address checks.
	 *
	 * @param string $url
	 * @param string $fullpath
	 * @param int    $timeout
	 *
	 * @return bool
	 */
	function pmxi_stream_download( $url, $fullpath, $timeout = 5 ) {
		$stream = pmxi_open_url( $url, $timeout );
		if ( ! $stream ) {
			return false;
		}

		$bytes = @file_put_contents( $fullpath, $stream );
		fclose( $stream );
		if ( ! $bytes || ( preg_match( '%\W(svg)$%i', basename( $fullpath ) ) && false === wp_all_import_sanitize_svg( $fullpath ) ) ) {
			@unlink( $fullpath );
			return false;
		}

		return true;
	}
}

if ( ! function_exists( 'pmxi_curl_download' ) ) {

	function pmxi_curl_download( $url, $fullpath, $to_variable ) {
		if ( ! function_exists( 'curl_version' ) ) {
			return false;
		}

		if ( pmxi_is_private_ip( $url ) ) {
			return false;
		}

		$finalUrl = $url;
		for ( $redirects = 0; ; $redirects++ ) {
			$ch = curl_init( $finalUrl );
			pmxi_pin_connection( $ch, $finalUrl );
			curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
			curl_setopt( $ch, CURLOPT_FOLLOWLOCATION, false );
			curl_setopt( $ch, CURLOPT_HEADER, true );
			curl_setopt( $ch, CURLOPT_NOBODY, true );
			curl_setopt( $ch, CURLOPT_HTTPHEADER, array( 'User-Agent: '. 'WP All Import (version:' . PMXI_VERSION . ')' ));
			curl_setopt( $ch, CURLOPT_TIMEOUT, apply_filters( 'pmxi_file_download_timeout', 15 ));

			curl_exec( $ch );
			$location = curl_getinfo( $ch, CURLINFO_REDIRECT_URL );
			if ( PHP_VERSION_ID < 80000 ) {
				curl_close( $ch );
			}

			if ( empty( $location ) ) {
				break;
			}

			if ( $redirects >= 20 || ! pmxi_redirect_is_allowed( $finalUrl, $location ) ) {
				return false;
			}
			$finalUrl = $location;
		}

		$ch = curl_init( $finalUrl );
		pmxi_pin_connection( $ch, $finalUrl );
		curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
		curl_setopt( $ch, CURLOPT_CONNECTTIMEOUT, apply_filters( 'pmxi_file_download_timeout', 15 ) );
		curl_setopt( $ch, CURLOPT_HTTPHEADER, array( 'User-Agent: ' . 'WP All Import (version:' . PMXI_VERSION . ')' ));
		$rawdata = curl_exec( $ch );
		$result  = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		if ( PHP_VERSION_ID < 80000 ) {
			curl_close( $ch );
		}

		if ( empty( $rawdata ) ) {
			return false;
		}

		if(preg_match( '%\W(svg)$%i', basename( $fullpath ))){
			$rawdata = wp_all_import_sanitize_svg($rawdata, false);
			if( empty( $rawdata )){
				return false;
			}
		}

		$fp      = @fopen( $fullpath, 'w' );
		$written = false !== $fp ? fwrite( $fp, $rawdata ) : false;
		false !== $fp && fclose( $fp );

		// A finished FTP transfer answers 226 or 250.
		$is_complete = $result == 200 || ( preg_match( '%^ftps?://%i', $finalUrl ) && in_array( (int) $result, array( 226, 250 ), true ) );

		if ( ! $is_complete || strlen( $rawdata ) !== $written || preg_match( '%\\.(' . wp_all_import_supported_image_extensions() . ')$%i', basename( $fullpath ) ) && ( ! ( $image_info = apply_filters( 'pmxi_getimagesize', @getimagesize( $fullpath ), $fullpath ) ) || ! in_array( $image_info[2], wp_all_import_supported_image_types() ) ) ) {
			@unlink( $fullpath );
			return false;
		}

		return ( $to_variable ) ? $rawdata : true;
	}
}

if ( ! function_exists( 'curl_exec_follow' ) ):

	function curl_exec_follow( $ch, &$maxredirect = null ) {

		$mr = $maxredirect === null ? 5 : intval( $maxredirect );

		if ( ini_get( 'open_basedir' ) == '' && ini_get( 'safe_mode' == 'Off' ) ) {

			curl_setopt( $ch, CURLOPT_FOLLOWLOCATION, $mr > 0 );
			curl_setopt( $ch, CURLOPT_MAXREDIRS, $mr );
			curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
			curl_setopt( $ch, CURLOPT_SSL_VERIFYPEER, false );

		} else {

			curl_setopt( $ch, CURLOPT_FOLLOWLOCATION, false );

			if ( $mr > 0 ) {
				$original_url = curl_getinfo( $ch, CURLINFO_EFFECTIVE_URL );
				$newurl       = $original_url;

				$url_data = parse_url( $newurl );

				if ( ! empty( $url_data['user'] ) and ! empty( $url_data['pass'] ) ) {
					curl_setopt( $ch, CURLOPT_HTTPAUTH, CURLAUTH_ANY );
					curl_setopt( $ch, CURLOPT_USERPWD, $url_data['user'] . ":" . $url_data['pass'] );
					$newurl = $url_data['scheme'] . '://' . $url_data['host'];
					if ( ! empty( $url_data['port'] ) ) {
						$newurl .= ':' . $url_data['port'];
					}
					$newurl .= $url_data['path'];
					if ( ! empty( $url_data['query'] ) ) {
						$newurl .= '?' . $url_data['query'];
					}
				}

				$rch = curl_copy_handle( $ch );

				curl_setopt( $rch, CURLOPT_HEADER, true );
				curl_setopt( $rch, CURLOPT_NOBODY, true );
				curl_setopt( $rch, CURLOPT_FORBID_REUSE, false );

				do {
					curl_setopt( $rch, CURLOPT_URL, $newurl );
					$header = curl_exec( $rch );
					if ( curl_errno( $rch ) ) {
						$code = 0;
					} else {
						$code = curl_getinfo( $rch, CURLINFO_HTTP_CODE );
						if ( $code == 301 || $code == 302 ) {
							preg_match( '/Location:(.*?)\n/', $header, $matches );
							$newurl = trim( array_pop( $matches ) );

							// if no scheme is present then the new url is a
							// relative path and thus needs some extra care
							if ( ! preg_match( "/^https?:/i", $newurl ) ) {
								$newurl = $original_url . $newurl;
							}
						} else {
							$code = 0;
						}
					}
				} while ( $code && -- $mr );

				if ( PHP_VERSION_ID < 80000 ) {
					curl_close( $rch );
				}

				if ( ! $mr ) {
					if ( $maxredirect !== null ) {
						$maxredirect = 0;
					}

					return false;
				}
				curl_setopt( $ch, CURLOPT_URL, $newurl );
			}
		}

		return curl_exec( $ch );
	}

endif;