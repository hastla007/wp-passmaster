<?php
/**
 * Feedback of the premium add-on team (30.11.2026):
 * - a developer key counts once per HTTP request against its per-minute limit, although WordPress runs
 *   the permission callback of a route more than once per request (dispatch, rest_send_allow_header);
 *   for the core read routes (DeveloperKeys::permission()) and add-on routes (wpcap_api_request_can());
 * - audit/log redaction keeps plain numeric ids such as `api_key_id` readable and still removes secrets.
 * Included from run.php.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

use PassCaptain\DeveloperKeys;
use PassCaptain\RateLimit;

require_once WPCAP_PATH . 'src/functions.php';
require_once dirname( __DIR__ ) . '/lib/fixtures_shared.php';

echo "Pro feedback 30.11.2026: developer key rate limit counted once per request\n";
// The counter window is the calendar minute: start early in a minute so the checks below share one.
if ( (int) gmdate( 's' ) >= 50 ) { sleep( 61 - (int) gmdate( 's' ) ); }

$pfd_ev = q1_event();
q1_user( 30111, array( 'administrator' ) );
$pfd_key = q1_issue_key( 30111, $pfd_ev );
$pfd_bucket = 'developer_key|' . (int) $pfd_key['api_key_id'];
$pfd_hits = static fn() => RateLimit::hits( $pfd_bucket, MINUTE_IN_SECONDS );
$GLOBALS['wpcap_test_filters']['wpcap_developer_key_rate_limit'] = 4;

$pfd_req = q1_key_request( $pfd_key['key'], $pfd_ev );
$pfd_before = $pfd_hits();
$pfd_a = DeveloperKeys::permission( $pfd_req, 'events.read', $pfd_ev );
$pfd_b = DeveloperKeys::permission( $pfd_req, 'events.read', $pfd_ev ); // Second permission check of the same request.
check( 'Pro 30.11.: two permission checks of the same request count once (core route)', true === $pfd_a && true === $pfd_b && $pfd_before + 1 === $pfd_hits() );

$pfd_req2 = q1_key_request( $pfd_key['key'], $pfd_ev );
$pfd_c = wpcap_api_request_can( $pfd_req2, 'events.read' );
$pfd_d = wpcap_api_request_can( $pfd_req2, 'events.read' );
$pfd_e = DeveloperKeys::permission( $pfd_req2, 'slots.read', $pfd_ev ); // Fails on the scope, never counted.
check( 'Pro 30.11.: add-on route (wpcap_api_request_can) also counts once per request, a second request counts again', true === $pfd_c && true === $pfd_d && false === $pfd_e && $pfd_before + 2 === $pfd_hits() );

$pfd_ok = array();
for ( $i = 0; $i < 2; $i++ ) {
	$pfd_r = q1_key_request( $pfd_key['key'], $pfd_ev );
	$pfd_ok[] = DeveloperKeys::permission( $pfd_r, 'events.read', $pfd_ev );
	$pfd_ok[] = DeveloperKeys::permission( $pfd_r, 'events.read', $pfd_ev );
}
$pfd_over = q1_key_request( $pfd_key['key'], $pfd_ev );
$pfd_f = DeveloperKeys::permission( $pfd_over, 'events.read', $pfd_ev );
$pfd_count = $pfd_hits();
$pfd_g = DeveloperKeys::permission( $pfd_over, 'events.read', $pfd_ev );
check( 'Pro 30.11.: a limit of 4 answers exactly 4 requests (each checked twice), the 5th gets 429 on both checks',
	array( true, true, true, true ) === $pfd_ok
	&& is_wp_error( $pfd_f ) && 'wpcap_rate_limited' === $pfd_f->get_error_code() && 429 === $pfd_f->get_error_data()['status']
	&& is_wp_error( $pfd_g ) && 'wpcap_rate_limited' === $pfd_g->get_error_code() && $pfd_count === $pfd_hits() );
$pfd_h = wpcap_api_request_can( q1_key_request( $pfd_key['key'], $pfd_ev ), 'events.read' );
check( 'Pro 30.11.: the add-on helper shares the counter and refuses with 429 once the limit is reached', is_wp_error( $pfd_h ) && 'wpcap_api_rate_limited' === $pfd_h->get_error_code() );
unset( $GLOBALS['wpcap_test_filters']['wpcap_developer_key_rate_limit'] );

echo "Pro feedback 30.11.2026: redaction keeps numeric id fields\n";
$pfd_secret = 'abc123def456.' . str_repeat( 'a1', 32 );
$pfd_in = array(
	'api_key_id' => 42,
	'token_id' => '1234567',
	'api_key' => $pfd_secret,
	'api_key_secret' => 'very-secret-value',
	'access_token' => 'tok_9f8e7d6c5b4a',
	'secret_id' => 'not-a-number',
	'api_key_id_list' => '7',
	'private_key_id' => '9a8b7c6d5e4f',
	'nested' => array( 'api_key_id' => '17', 'refresh_token' => '1234567890' ),
);
$pfd_sec = PassCaptain\Security\Redact::data( $pfd_in );
$pfd_core = PassCaptain\Redact::value( $pfd_in );
foreach ( array( 'Security\\Redact::data' => $pfd_sec, 'Redact::value' => $pfd_core ) as $pfd_name => $pfd_out ) {
	check( "Pro 30.11.: $pfd_name keeps numeric *_id fields (api_key_id, token_id, nested)", 42 === $pfd_out['api_key_id'] && '1234567' === $pfd_out['token_id'] && '17' === $pfd_out['nested']['api_key_id'] );
	check( "Pro 30.11.: $pfd_name still removes api_key, api_key_secret, *_token and non-numeric *_id values",
		'[redacted]' === $pfd_out['api_key'] && '[redacted]' === $pfd_out['api_key_secret'] && '[redacted]' === $pfd_out['access_token']
		&& '[redacted]' === $pfd_out['secret_id'] && '[redacted]' === $pfd_out['api_key_id_list'] && '[redacted]' === $pfd_out['private_key_id']
		&& '[redacted]' === $pfd_out['nested']['refresh_token'] );
}

global $wpdb;
PassCaptain\Audit::record( 'pfd_redact_probe', 'api_key', 42, array( 'api_key_id' => 42, 'api_key' => $pfd_secret ) );
$pfd_details = json_decode( (string) $wpdb->get_var( "SELECT details FROM {$wpdb->prefix}wpcap_audit_logs WHERE action='pfd_redact_probe' ORDER BY audit_id DESC LIMIT 1" ), true );
check( 'Pro 30.11.: audit details show api_key_id and redact the key itself', is_array( $pfd_details ) && 42 === $pfd_details['api_key_id'] && '[redacted]' === $pfd_details['api_key'] && false === strpos( wp_json_encode( $pfd_details ), $pfd_secret ) );
