<?php
namespace Exprito;

defined( 'ABSPATH' ) || exit;

function site_target(): array {
	$url  = wp_parse_url( home_url( '/' ) );
	$host = strtolower( rtrim( $url['host'] ?? '', '.' ) );

	if ( preg_match( '/[^\x00-\x7f]/', $host ) ) {
		$host = function_exists( 'idn_to_ascii' ) ? idn_to_ascii( $host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46 ) : false;
	}

	return array(
		'host'   => is_string( $host ) && str_contains( $host, '.' ) && filter_var( $host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME ) && ! filter_var( $host, FILTER_VALIDATE_IP ) ? $host : '',
		'scheme' => $url['scheme'] ?? '',
		'port'   => (int) ( $url['port'] ?? 443 ),
	);
}

function registered_domain_name( string $host ): string {
	static $rules;
	$rules ??= require dirname( __DIR__ ) . '/data/icann-suffixes.php';

	$labels = explode( '.', $host );
	$count  = count( $labels );
	if ( $count < 2 ) {
		return '';
	}

	// Use the longest ICANN rule, giving exception rules priority.
	$offset = $count - 1;
	for ( $index = 0; $index < $count; ++$index ) {
		$suffix = implode( '.', array_slice( $labels, $index ) );
		if ( isset( $rules[ '!' . $suffix ] ) ) {
			return $suffix;
		}
		if ( isset( $rules[ $suffix ] ) ) {
			$offset = min( $offset, $index );
		}
		if ( $index > 0 && isset( $rules[ '*.' . $suffix ] ) ) {
			$offset = min( $offset, $index - 1 );
		}
	}

	return $offset > 0 ? implode( '.', array_slice( $labels, $offset - 1 ) ) : '';
}

function check_domain( string $host ): array|\WP_Error {
	$name = registered_domain_name( $host );
	if ( '' === $name ) {
		return new \WP_Error( 'exprito_no_domain', __( 'The site URL does not contain a supported domain name.', 'exprito' ) );
	}

	$deadline = microtime( true ) + 12;
	$services = get_transient( 'exprito_rdap_services' );

	if ( ! is_array( $services ) ) {
		$response = rdap_request( 'https://data.iana.org/rdap/dns.json', $deadline );
		$body     = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body['services'] ?? null ) ) {
			return new \WP_Error( 'exprito_bootstrap', __( 'Could not load the IANA RDAP service directory.', 'exprito' ) );
		}

		$services = $body['services'];
		set_transient( 'exprito_rdap_services', $services, DAY_IN_SECONDS );
	}

	$base = rdap_service( explode( '.', $name ), $services );
	if ( '' === $base ) {
		return new \WP_Error( 'exprito_unsupported_suffix', __( 'No HTTPS RDAP service is available for this domain extension.', 'exprito' ) );
	}

	$response = rdap_request( trailingslashit( $base ) . 'domain/' . $name, $deadline );
	if ( is_wp_error( $response ) ) {
		return $response;
	}

	$code = (int) wp_remote_retrieve_response_code( $response );
	if ( 404 === $code ) {
		return new \WP_Error( 'exprito_no_registration', __( 'No matching registration was found for this site address.', 'exprito' ) );
	}
	if ( 200 !== $code ) {
		return new \WP_Error( 'exprito_registry_error', __( 'The RDAP service could not complete the domain lookup.', 'exprito' ) );
	}

	return parse_domain_response( json_decode( wp_remote_retrieve_body( $response ), true ), $name );
}

function rdap_service( array $labels, array $services ): string {
	// RFC 9224 selects the longest suffix in the registry.
	while ( $labels ) {
		$suffix = implode( '.', $labels );
		foreach ( $services as $service ) {
			if ( ! is_array( $service[0] ?? null ) || ! in_array( $suffix, $service[0], true ) || ! is_array( $service[1] ?? null ) ) {
				continue;
			}

			foreach ( $service[1] as $url ) {
				if ( is_string( $url ) && 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) ) {
					return $url;
				}
			}
		}
		array_shift( $labels );
	}

	return '';
}

function rdap_request( string $url, float $deadline ): array|\WP_Error {
	for ( $redirects = 0; $redirects <= 2; ++$redirects ) {
		$remaining = $deadline - microtime( true );
		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) || $remaining <= 0 ) {
			break;
		}

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => min( 4, $remaining ),
				'redirection'         => 0,
				'limit_response_size' => 1024 * 1024,
				'headers'             => array( 'Accept' => 'application/rdap+json, application/json' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			break;
		}

		if ( ! in_array( (int) wp_remote_retrieve_response_code( $response ), array( 301, 302, 303, 307, 308 ), true ) ) {
			return $response;
		}

		$location = wp_remote_retrieve_header( $response, 'location' );
		if ( ! is_string( $location ) || '' === $location ) {
			break;
		}
		$url = \WP_Http::make_absolute_url( $location, $url );
	}

	return new \WP_Error( 'exprito_rdap_request', __( 'Could not connect to the RDAP service. Try again later.', 'exprito' ) );
}

function parse_domain_response( mixed $body, string $name ): array|\WP_Error {
	if ( 'domain' !== ( $body['objectClassName'] ?? '' ) || ! is_string( $body['ldhName'] ?? null ) || strtolower( rtrim( $body['ldhName'], '.' ) ) !== $name ) {
		return new \WP_Error( 'exprito_invalid_response', __( 'The RDAP service did not return matching domain information.', 'exprito' ) );
	}

	$dates = array();
	foreach ( (array) ( $body['events'] ?? array() ) as $event ) {
		$action = $event['eventAction'] ?? '';
		$value  = $event['eventDate'] ?? '';
		if ( ! in_array( $action, array( 'registrar expiration', 'expiration', 'registration' ), true ) || ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D', $value ) ) {
			continue;
		}
		$timestamp = strtotime( $value );
		if ( false !== $timestamp ) {
			$dates[ $action ] = isset( $dates[ $action ] ) ? min( $dates[ $action ], $timestamp ) : $timestamp;
		}
	}

	$registrar = '';
	foreach ( (array) ( $body['entities'] ?? array() ) as $entity ) {
		if ( ! in_array( 'registrar', (array) ( $entity['roles'] ?? array() ), true ) ) {
			continue;
		}
		foreach ( (array) ( $entity['vcardArray'][1] ?? array() ) as $field ) {
			if ( 'fn' === ( $field[0] ?? '' ) && is_string( $field[3] ?? null ) ) {
				$registrar = sanitize_text_field( $field[3] );
				break 2;
			}
		}
	}

	return array(
		'name'      => $name,
		'expires'   => $dates['registrar expiration'] ?? $dates['expiration'] ?? null,
		'date_type' => isset( $dates['registrar expiration'] ) ? 'registrar' : 'registry',
		'created'   => $dates['registration'] ?? null,
		'registrar' => $registrar,
	);
}

function check_certificate( array $target ): array|\WP_Error {
	$host = $target['host'];
	$port = $target['port'];
	if ( '' === $host || 'https' !== $target['scheme'] || $port < 1 || $port > 65535 ) {
		return new \WP_Error( 'exprito_no_https', __( 'The public site URL must use HTTPS to check its certificate.', 'exprito' ) );
	}
	$url   = certificate_url( $host, $port );
	$http  = new \WP_Http();
	$proxy = new \WP_HTTP_Proxy();
	if ( $http->block_request( $url ) || ( $proxy->is_enabled() && $proxy->send_through_proxy( $url ) ) ) {
		return new \WP_Error( 'exprito_tls_network_policy', __( 'The WordPress HTTP access or proxy configuration prevents a direct certificate check.', 'exprito' ) );
	}

	$stream_tls = function_exists( 'openssl_x509_parse' ) && function_exists( 'stream_socket_client' ) && in_array( 'tls', stream_get_transports(), true );
	$curl_tls   = function_exists( 'curl_setopt_array' ) && function_exists( 'curl_getinfo' ) && defined( 'CURLOPT_CERTINFO' ) && defined( 'CURLINFO_CERTINFO' );
	if ( ! $stream_tls && ! $curl_tls ) {
		return new \WP_Error( 'exprito_no_tls', __( 'This PHP environment cannot read TLS certificates using streams or cURL.', 'exprito' ) );
	}

	$addresses = public_certificate_addresses( $host );
	if ( ! $addresses ) {
		return new \WP_Error( 'exprito_tls_dns', __( 'PHP could not resolve the site hostname to a public IP address.', 'exprito' ) );
	}

	foreach ( $addresses as $address ) {
		if ( $stream_tls ) {
			// Connect to the validated address while verifying the original hostname and SNI.
			$certificate = fetch_certificate( $address, $port, $host, true );
			$verified    = false !== $certificate;
			if ( ! $verified ) {
				$certificate = fetch_certificate( $address, $port, $host, false );
			}
			if ( false !== $certificate ) {
				return parse_certificate( $certificate, $host, $verified );
			}
		}
		if ( $curl_tls ) {
			$result = read_certificate_with_curl( $address, $port, $host );
			if ( null !== $result ) {
				return $result;
			}
		}
	}

	return new \WP_Error( 'exprito_tls_connection', __( 'Could not read a certificate from the public site address. The hosting environment or TLS configuration may limit this check.', 'exprito' ) );
}

function public_certificate_addresses( string $host ): array {
	$addresses = array();
	if ( function_exists( 'dns_get_record' ) ) {
		$records = @dns_get_record( $host, DNS_A | DNS_AAAA );
		foreach ( (array) $records as $record ) {
			$address = $record['ip'] ?? $record['ipv6'] ?? '';
			if ( filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE ) ) {
				$family               = str_contains( $address, ':' ) ? 6 : 4;
				$addresses[ $family ] = $addresses[ $family ] ?? $address;
			}
		}
	}

	if ( ! isset( $addresses[4] ) && function_exists( 'gethostbynamel' ) ) {
		foreach ( (array) gethostbynamel( $host ) as $address ) {
			if ( filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE ) ) {
				$addresses[4] = $address;
				break;
			}
		}
	}

	ksort( $addresses );
	return $addresses;
}

function certificate_url( string $host, int $port ): string {
	return 'https://' . $host . ( 443 === $port ? '' : ':' . $port ) . '/';
}

function read_certificate_with_curl( string $address, int $port, string $host ): ?array {
	$url       = certificate_url( $host, $port );
	$address   = str_contains( $address, ':' ) ? '[' . $address . ']' : $address;
	$request   = new \stdClass();
	$handle    = null;
	$configure = static function ( $curl, array $args, string $request_url ) use ( $address, $port, $host, $url, $request, &$handle ): void {
		if ( $url !== $request_url || $request !== ( $args['exprito_certificate_request'] ?? null ) ) {
			return;
		}

		// Only annotate this request's handle. WordPress performs the transfer.
		if ( ! curl_setopt_array( // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- Configure the WordPress HTTP API handle via http_api_curl.
			$curl,
			array(
				CURLOPT_CERTINFO => true,
				CURLOPT_RESOLVE  => array( $host . ':' . $port . ':' . $address ),
				CURLOPT_PROXY    => '',
			)
		) ) {
			throw new \RuntimeException( 'Could not configure certificate capture.' );
		}
		$handle = $curl;
	};

	add_action( 'http_api_curl', $configure, 10, 3 );
	try {
		$response = wp_safe_remote_head(
			$url,
			array(
				'timeout'                     => 4,
				'redirection'                 => 0,
				'sslverify'                   => true,
				'exprito_certificate_request' => $request,
			)
		);
		if ( is_wp_error( $response ) || null === $handle ) {
			return null;
		}
		$info = curl_getinfo( $handle, CURLINFO_CERTINFO )[0] ?? array(); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- Read certificate metadata from the completed WordPress HTTP API transfer.
	} catch ( \RuntimeException $exception ) {
		return null;
	} finally {
		remove_action( 'http_api_curl', $configure, 10 );
	}

	if ( is_string( $info['Cert'] ?? null ) && function_exists( 'openssl_x509_read' ) && function_exists( 'openssl_x509_parse' ) ) {
		$certificate = openssl_x509_read( $info['Cert'] );
		if ( false !== $certificate ) {
			$result = parse_certificate( $certificate, $host, true );
			if ( is_array( $result ) ) {
				return $result;
			}
		}
	}

	$start   = isset( $info['Start date'] ) ? strtotime( $info['Start date'] ) : false;
	$expires = isset( $info['Expire date'] ) ? strtotime( $info['Expire date'] ) : false;
	if ( false === $start || false === $expires ) {
		return null;
	}
	return certificate_data( $host, $start, $expires, $info['Issuer'] ?? '', $info['X509v3 Subject Alternative Name'] ?? '', true );
}

function fetch_certificate( string $address, int $port, string $host, bool $verify ): \OpenSSLCertificate|false {
	$context = stream_context_create(
		array(
			'ssl' => array(
				'capture_peer_cert' => true,
				'peer_name'         => $host,
				'SNI_enabled'       => true,
				'verify_peer'       => $verify,
				'verify_peer_name'  => $verify,
				'cafile'            => ABSPATH . WPINC . '/certificates/ca-bundle.crt',
			),
		)
	);
	$address = str_contains( $address, ':' ) ? '[' . $address . ']' : $address;
	$socket  = @stream_socket_client( 'tls://' . $address . ':' . $port, $code, $message, 2.5, STREAM_CLIENT_CONNECT, $context );
	if ( false === $socket ) {
		return false;
	}

	$certificate = stream_context_get_options( $socket )['ssl']['peer_certificate'] ?? false;
	fclose( $socket ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- TLS socket, not a filesystem handle.

	return $certificate instanceof \OpenSSLCertificate ? $certificate : false;
}

function parse_certificate( \OpenSSLCertificate $certificate, string $host, bool $verified ): array|\WP_Error {
	$info = openssl_x509_parse( $certificate );
	if ( ! is_array( $info ) || ! isset( $info['validTo_time_t'], $info['validFrom_time_t'] ) ) {
		return new \WP_Error( 'exprito_invalid_tls_dates', __( 'The certificate did not contain readable validity dates.', 'exprito' ) );
	}

	$issuer = $info['issuer']['CN'] ?? $info['issuer']['O'] ?? '';
	return certificate_data( $host, $info['validFrom_time_t'], $info['validTo_time_t'], is_string( $issuer ) ? $issuer : '', $info['extensions']['subjectAltName'] ?? '', $verified );
}

function certificate_data( string $host, int $starts, int $expires, string $issuer, string $alternatives, bool $verified ): array {
	$names = array();
	foreach ( explode( ',', $alternatives ) as $entry ) {
		$entry = trim( $entry );
		if ( str_starts_with( $entry, 'DNS:' ) ) {
			$names[] = sanitize_text_field( substr( $entry, 4 ) );
		}
	}

	return array(
		'name'     => $host,
		'expires'  => $expires,
		'starts'   => $starts,
		'issuer'   => sanitize_text_field( $issuer ),
		'names'    => array_slice( array_unique( $names ), 0, 100 ),
		'verified' => $verified,
	);
}
