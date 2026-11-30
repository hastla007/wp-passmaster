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
