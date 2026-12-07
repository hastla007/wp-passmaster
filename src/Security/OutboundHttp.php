<?php
/**
 * Deprecated alias of the outbound guard for admin-configured targets (N03).
 *
 * The checks (HTTPS, public addresses, allow_local for local services, DNS pinning via CURLOPT_RESOLVE,
 * no redirects, timeout and size limits) live in \PassCaptain\OutboundHttp only; this class forwards to
 * \PassCaptain\OutboundHttp::validate_url() and ::fetch() with the same arguments, return shapes and
 * error codes (wpcap_outbound_*) as before. Plugin code no longer uses it; it stays for code outside
 * the plugin that called it and will be removed in a later major release.
 */
namespace PassCaptain\Security;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 * @deprecated 1.8.0 (next release after 1.7.0) Use \PassCaptain\OutboundHttp::validate_url() / ::fetch() (N03).
 */
final class OutboundHttp {
	const MAX_BYTES = \PassCaptain\OutboundHttp::DEFAULT_MAX_BYTES;
	const MAX_TIMEOUT = \PassCaptain\OutboundHttp::FETCH_MAX_TIMEOUT;
	const LOCAL_V4 = \PassCaptain\OutboundHttp::LOCAL_V4;
	const LOCAL_V6 = \PassCaptain\OutboundHttp::LOCAL_V6;
	const BLOCKED_HOST_SUFFIXES = array( 'localhost', '.localhost', '.local', '.internal', '.localdomain', '.home.arpa', '.lan' );

	/** Reports the deprecated use (only with WP_DEBUG, like core). */
	private static function deprecated( $method, $replacement ) {
		if ( function_exists( '_deprecated_function' ) ) {
			_deprecated_function( esc_html( __CLASS__ . '::' . $method ), '1.8.0', esc_html( $replacement ) );
		}
	}

	/** Whether $ip lies in $cidr (same matcher as the proxy list, \PassCaptain\ClientIp). */
	public static function ip_in_cidr( $ip, $cidr ) {
		self::deprecated( __FUNCTION__, '\PassCaptain\ClientIp::in_ranges()' );
		return \PassCaptain\ClientIp::valid_range( (string) $cidr ) && \PassCaptain\ClientIp::in_ranges( (string) $ip, array( (string) $cidr ) );
	}

	/** @see \PassCaptain\OutboundHttp::is_public_ip() */
	public static function is_public_ip( $ip ) {
		self::deprecated( __FUNCTION__, '\PassCaptain\OutboundHttp::is_public_ip()' );
		return \PassCaptain\OutboundHttp::is_public_ip( $ip );
	}

	/** @see \PassCaptain\OutboundHttp::resolve() (IP literals are returned as they are). */
	public static function resolve( $host ) {
		self::deprecated( __FUNCTION__, '\PassCaptain\OutboundHttp::resolve()' );
		$host = strtolower( trim( (string) $host, '[] ' ) );
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) { return array( $host ); }
		return \PassCaptain\OutboundHttp::resolve( $host );
	}

	/**
	 * @see \PassCaptain\OutboundHttp::validate_url()
	 * @return true|\WP_Error
	 */
	public static function validate_url( $url, array $opts = array() ) {
		self::deprecated( __FUNCTION__, '\PassCaptain\OutboundHttp::validate_url()' );
		return \PassCaptain\OutboundHttp::validate_url( $url, $opts );
	}

	/**
	 * @see \PassCaptain\OutboundHttp::pin_entries()
	 * @return string[]
	 */
	public static function pin_entries( array $checked ) {
		self::deprecated( __FUNCTION__, '\PassCaptain\OutboundHttp::pin_entries()' );
		return \PassCaptain\OutboundHttp::pin_entries( $checked );
	}

	/**
	 * @see \PassCaptain\OutboundHttp::fetch() (the method defaults to POST here, as before).
	 * @return array|\WP_Error
	 */
	public static function request( $url, array $args = array(), array $opts = array() ) {
		self::deprecated( __FUNCTION__, '\PassCaptain\OutboundHttp::fetch()' );
		$args['method'] = (string) ( $args['method'] ?? 'POST' );
		return \PassCaptain\OutboundHttp::fetch( $url, $args, $opts );
	}
}
