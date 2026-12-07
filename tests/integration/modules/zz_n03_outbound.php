<?php
/**
 * N03: one outbound guard. PassCaptain\OutboundHttp does all checks for every caller; the former
 * Security\OutboundHttp is a deprecated wrapper around OutboundHttp::validate_url()/fetch().
 * Callers of both former classes keep refusing private/loopback/metadata targets and keep pinning
 * the connection (CURLOPT_RESOLVE); for every caller the stricter rule of the two classes applies.
 * DNS is stubbed through `wpcap_outbound_resolve`, the transport through the HTTP stub.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

use PassCaptain\Fiscalization\ProviderHttp as N3Fiscal;
use PassCaptain\OutboundHttp;
use PassCaptain\Security\OutboundHttp as N3Legacy;

$n3_code = static function ( $r ) { return is_wp_error( $r ) ? $r->get_error_code() : 'ok'; };
$n3_dns = static function ( $host, $ips ) { $GLOBALS['wpcap_test_dns'][ $host ] = $ips; };
$n3_pin = static function ( $host ) { return (array) ( ( http_requests( $host )[0]['args'] ?? array() )[ OutboundHttp::PIN_ARG ] ?? array() ); };
$n3_root = dirname( __DIR__, 3 );

echo "N03: one implementation\n";
$n3_legacy_src = (string) file_get_contents( $n3_root . '/src/Security/OutboundHttp.php' );
$n3_methods = array_map( static fn( $m ) => $m->getName(), ( new ReflectionClass( N3Legacy::class ) )->getMethods( ReflectionMethod::IS_PRIVATE ) );
check( 'N03: Security\\OutboundHttp is a thin deprecated wrapper (no own checks, no own transport)', array( 'deprecated' ) === $n3_methods && false === strpos( $n3_legacy_src, 'wp_remote_request' ) && false === strpos( $n3_legacy_src, 'wp_safe_remote_request' ) && false === strpos( $n3_legacy_src, 'is_local' ) && false !== strpos( $n3_legacy_src, '@deprecated' ) );
$n3_users = array();
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $n3_root . '/src' ) ) as $n3_file ) {
	if ( '.php' !== substr( (string) $n3_file, -4 ) || 'src/Security/OutboundHttp.php' === str_replace( $n3_root . '/', '', (string) $n3_file ) ) { continue; }
	$n3_text = (string) file_get_contents( (string) $n3_file );
	if ( preg_match( '/Security\\\\OutboundHttp::|use\s+PassCaptain\\\\Security\\\\OutboundHttp\s*;/', $n3_text ) ) { $n3_users[] = basename( (string) $n3_file ); }
}
check( 'N03: no plugin code calls Security\\OutboundHttp any more' . ( $n3_users ? ' – ' . implode( ', ', $n3_users ) : '' ), ! $n3_users );

echo "N03: former PassCaptain\\OutboundHttp callers (provider calls, webhooks, SMS gateway)\n";
$n3_dns( 'n3-private.example', array( '10.0.0.7' ) );
$n3_dns( 'n3-loop.example', array( '127.0.0.1' ) );
$n3_dns( 'n3-pub.example', array( '93.184.216.34', '2606:4700:4700::1111' ) );
http_reset();
check( 'N03 core: private and loopback targets are refused, nothing is sent', 'wpcap_http_host_blocked' === $n3_code( OutboundHttp::request( 'https://n3-private.example/x' ) ) && 'wpcap_http_host_blocked' === $n3_code( OutboundHttp::request( 'https://n3-loop.example/x' ) ) && 'wpcap_http_host_blocked' === $n3_code( OutboundHttp::request( 'https://127.0.0.1/x' ) ) && array() === http_requests( 'n3-' ) );
check( 'N03 core: allow_local is not a provider policy by accident – without it, http and private stay refused', 'wpcap_http_insecure' === $n3_code( OutboundHttp::check( 'http://n3-private.example/' ) ) && 'wpcap_http_host_blocked' === $n3_code( OutboundHttp::check( 'https://n3-private.example/' ) ) );
http_push( '{}', 200, 'n3-pub.example' );
check( 'N03 core: a public target is pinned to the checked IPv4 address', ! is_wp_error( OutboundHttp::request( 'https://n3-pub.example/x' ) ) && array( 'n3-pub.example:443:93.184.216.34' ) === $n3_pin( 'n3-pub.example' ) );
// Stricter rules taken over from the former Security\OutboundHttp.
check( 'N03 core: *.lan names and host names with underscores or control characters are refused now', 'wpcap_http_host_blocked' === $n3_code( OutboundHttp::check( 'https://nas.lan/' ) ) && 'wpcap_http_url_invalid' === $n3_code( OutboundHttp::check( 'https://bad_host.example/' ) ) && 'wpcap_http_url_invalid' === $n3_code( OutboundHttp::check( "https://n3-pub.example/\x01" ) ) );
http_reset();
$n3_hook = \PassCaptain\Webhooks\Dispatcher::create_subscription( 'https://n3-private.example/in', array( 'order.paid' ) );
check( 'N03 webhooks: a URL resolving to a private address is refused when it is saved', is_wp_error( $n3_hook ) && 'wpcap_webhook_url' === $n3_hook->get_error_code() );
$n3_sms = \PassCaptain\Modules\Sms::save( array( 'provider' => 'http', 'http_endpoint' => 'https://n3-loop.example/send' ) );
check( 'N03 SMS: an HTTP gateway resolving to loopback cannot be saved', 'wpcap_sms_endpoint' === $n3_code( $n3_sms ) && 'Interne, private oder Metadaten-Adressen sind als Ziel nicht erlaubt.' === $n3_sms->get_error_message() );

echo "N03: former Security\\OutboundHttp callers (fiscal services, connectors, Site Health)\n";
http_reset();
check( 'N03 fiscal: private and loopback endpoints are refused, nothing is sent', 'provider_endpoint_invalid' === $n3_code( N3Fiscal::request( 'https://n3-private.example/sign', 'POST' ) ) && 'provider_endpoint_invalid' === $n3_code( N3Fiscal::request( 'https://n3-loop.example/sign', 'POST' ) ) && array() === http_requests( 'n3-' ) );
http_push( array( 'ok' => true ), 200, 'n3-pub.example' );
$n3_r = N3Fiscal::request( 'https://n3-pub.example/sign', 'POST', array(), array( 'a' => 1 ), 60 );
$n3_req = http_requests( 'n3-pub.example' )[0] ?? array( 'args' => array() );
check( 'N03 fiscal: public endpoint is pinned, no redirects, TLS verified, timeout at most 15 s', ! is_wp_error( $n3_r ) && array( 'n3-pub.example:443:93.184.216.34' ) === $n3_pin( 'n3-pub.example' ) && 0 === $n3_req['args']['redirection'] && true === $n3_req['args']['sslverify'] && $n3_req['args']['timeout'] <= 15 );
// A site exception origin (filter wpcap_outbound_http_exceptions) never opens admin-configured targets.
$n3_exc = static function () { return array( 'http://192.168.10.5:5618' ); };
add_filter( 'wpcap_outbound_http_exceptions', $n3_exc, 10, 2 );
http_reset();
check( 'N03 fiscal: the site exception filter does not bypass the local-service opt-in', 'provider_endpoint_invalid' === $n3_code( N3Fiscal::request( 'http://192.168.10.5:5618/state', 'GET' ) ) && array() === http_requests( '192.168.10.5' ) && 'wpcap_outbound_https_required' === $n3_code( OutboundHttp::validate_url( 'http://192.168.10.5:5618/state' ) ) );
remove_filter( 'wpcap_outbound_http_exceptions', $n3_exc, 10 );
// Local fiscal service only after the opt-in; plain http only when every address is local.
$n3_local = static function () { return true; };
add_filter( 'wpcap_fiscal_allow_local_service', $n3_local );
$n3_dns( 'n3-efr.example', array( '192.168.10.5' ) );
$n3_dns( 'n3-mixed.example', array( '93.184.216.34', '192.168.10.6' ) );
$n3_dns( 'n3-meta.example', array( '169.254.169.254' ) );
http_reset();
http_push( array( 'ok' => true ), 200, 'n3-efr.example' );
$n3_r = N3Fiscal::request( 'http://n3-efr.example:5618/state', 'GET' );
$n3_req = http_requests( 'n3-efr.example' )[0] ?? array( 'args' => array() );
check( 'N03 fiscal (local opt-in): local http service is pinned with http allowed for that request only', ! is_wp_error( $n3_r ) && array( 'n3-efr.example:5618:192.168.10.5' ) === $n3_pin( 'n3-efr.example' ) && ! empty( $n3_req['args'][ OutboundHttp::PIN_ARG . '_http' ] ) && false === $n3_req['args']['reject_unsafe_urls'] );
check( 'N03 fiscal (local opt-in): metadata, link-local and mixed public/private hosts over http stay refused', 'provider_endpoint_invalid' === $n3_code( N3Fiscal::request( 'http://n3-meta.example/x', 'GET' ) ) && 'provider_endpoint_invalid' === $n3_code( N3Fiscal::request( 'http://169.254.169.254/latest', 'GET' ) ) && 'provider_endpoint_invalid' === $n3_code( N3Fiscal::request( 'http://n3-mixed.example/x', 'GET' ) ) && 'provider_endpoint_invalid' === $n3_code( N3Fiscal::request( 'http://[64:ff9b::c0a8:a05]/x', 'GET' ) ) && 1 === count( http_requests( 'n3-' ) ) );
remove_filter( 'wpcap_fiscal_allow_local_service', $n3_local );
http_reset();
$n3_c = \PassCaptain\Integrations\HttpJson\Endpoints::save( array( 'name' => 'N03', 'url' => 'https://n3-loop.example/hook', 'events' => array( 'order_paid' ) ) );
check( 'N03 connectors: a loopback target cannot be saved (code unchanged)', 'wpcap_outbound_private_target' === $n3_code( $n3_c ) );
// Site Health self-probe (allow_local): TLS verification may only be relaxed for a target that is local.
$n3_rest = (string) wp_parse_url( rest_url( 'pass-captain/v1/events' ), PHP_URL_HOST );
$n3_ssl = static function () { return false; };
add_filter( 'https_local_ssl_verify', $n3_ssl );
$n3_dns( $n3_rest, array( '93.184.216.34' ) );
http_reset();
http_push( '[]', 200, $n3_rest );
$n3_probe = \PassCaptain\Operations\SiteHealth::rest_probe( true );
$n3_req = http_requests( $n3_rest )[0] ?? array( 'args' => array() );
check( 'N03 Site Health: public site address – pinned, TLS verification stays on', 200 === $n3_probe['code'] && array( $n3_rest . ':443:93.184.216.34' ) === $n3_pin( $n3_rest ) && true === $n3_req['args']['sslverify'] );
$n3_dns( $n3_rest, array( '127.0.0.1' ) );
http_reset();
http_push( '[]', 200, $n3_rest );
$n3_probe = \PassCaptain\Operations\SiteHealth::rest_probe( true );
$n3_req = http_requests( $n3_rest )[0] ?? array( 'args' => array() );
check( 'N03 Site Health: loopback site address – pinned to loopback, core\'s local TLS setting applies', 200 === $n3_probe['code'] && array( $n3_rest . ':443:127.0.0.1' ) === $n3_pin( $n3_rest ) && false === $n3_req['args']['sslverify'] );
remove_filter( 'https_local_ssl_verify', $n3_ssl );
$n3_dns( $n3_rest, array( '169.254.169.254' ) );
http_reset();
$n3_probe = \PassCaptain\Operations\SiteHealth::rest_probe( true );
check( 'N03 Site Health: a metadata address is refused even with allow_local', 0 === $n3_probe['code'] && '' !== $n3_probe['error'] && array() === http_requests( $n3_rest ) );
unset( $GLOBALS['wpcap_test_dns'][ $n3_rest ] );
delete_transient( \PassCaptain\Operations\SiteHealth::REST_PROBE_TRANSIENT );

echo "N03: the deprecated wrapper behaves like before\n";
http_reset();
check( 'N03 wrapper: validate_url() refuses private, loopback, metadata and http targets with the old codes', 'wpcap_outbound_private_target' === $n3_code( N3Legacy::validate_url( 'https://n3-private.example/' ) ) && 'wpcap_outbound_private_target' === $n3_code( N3Legacy::validate_url( 'https://127.0.0.1/' ) ) && 'wpcap_outbound_private_target' === $n3_code( N3Legacy::validate_url( 'https://169.254.169.254/' ) ) && 'wpcap_outbound_https_required' === $n3_code( N3Legacy::validate_url( 'http://n3-pub.example/' ) ) && 'wpcap_outbound_url_credentials' === $n3_code( N3Legacy::validate_url( 'https://u:p@n3-pub.example/' ) ) && true === N3Legacy::validate_url( 'https://n3-pub.example/' ) );
check( 'N03 wrapper: request() to a private target is refused without a request', 'wpcap_outbound_private_target' === $n3_code( N3Legacy::request( 'https://n3-loop.example/x', array( 'body' => '{}' ) ) ) && array() === http_requests( 'n3-' ) );
http_push( '{"a":1}', 200, 'n3-pub.example' );
$n3_r = N3Legacy::request( 'https://n3-pub.example/x', array( 'body' => '{}', 'timeout' => 99 ), array( 'json' => true ) );
$n3_req = http_requests( 'n3-pub.example' )[0] ?? array( 'args' => array(), 'method' => '' );
check( 'N03 wrapper: request() is pinned, POST by default, timeout capped at 15 s, old result shape', is_array( $n3_r ) && 200 === $n3_r['code'] && array( 'a' => 1 ) === $n3_r['data'] && 'POST' === $n3_req['method'] && 15 === $n3_req['args']['timeout'] && array( 'n3-pub.example:443:93.184.216.34' ) === $n3_pin( 'n3-pub.example' ) );
http_reset();
http_push( 'moved', 302, 'n3-pub.example' );
$n3_r = N3Legacy::request( 'https://n3-pub.example/r' );
check( 'N03 wrapper: redirects are not followed (code and response_code unchanged)', 'wpcap_outbound_redirect' === $n3_code( $n3_r ) && 302 === ( $n3_r->get_error_data()['response_code'] ?? 0 ) && 1 === count( http_requests( 'n3-pub.example' ) ) );
check( 'N03 wrapper: helpers forward to the one implementation', N3Legacy::is_public_ip( '8.8.8.8' ) && ! N3Legacy::is_public_ip( '168.63.129.16' ) && N3Legacy::ip_in_cidr( '::ffff:10.1.2.3', '10.0.0.0/8' ) && array( '93.184.216.34' ) === N3Legacy::resolve( '93.184.216.34' ) && OutboundHttp::pin_entries( array( 'host' => 'a.example', 'port' => 443, 'ips' => array( '2606:4700:4700::1111', '93.184.216.34' ) ) ) === N3Legacy::pin_entries( array( 'host' => 'a.example', 'port' => 443, 'ips' => array( '2606:4700:4700::1111', '93.184.216.34' ), 'literal' => false ) ) );

unset( $GLOBALS['wpcap_test_dns']['n3-private.example'], $GLOBALS['wpcap_test_dns']['n3-loop.example'], $GLOBALS['wpcap_test_dns']['n3-pub.example'], $GLOBALS['wpcap_test_dns']['n3-efr.example'], $GLOBALS['wpcap_test_dns']['n3-mixed.example'], $GLOBALS['wpcap_test_dns']['n3-meta.example'] );
http_reset();
