<?php
/**
 * Follow-ups of the premium add-on team (30.11.2026) for contract 1.7.0 / actions 1.2.0:
 * wpcap_revoke_ticket() with release_capacity (capacity_released), retry_after in refused scans of
 * wpcap_check_in_code() and in 503 errors, and the version step itself (EXTENSIONS table row 1.7.0).
 * The rate-limit filter wpcap_connector_audit_limit is tested in zz_e17_connector_api.php.
 * Answers match tests/contracts/actions.json. Included from run.php.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

use PassCaptain\Admission\Engine;
use PassCaptain\Admission\Policies;
use PassCaptain\Api\Actions;
use PassCaptain\Orders;
use PassCaptain\Settings;

require_once dirname( __DIR__, 2 ) . '/contracts/shape.php';
require_once WPCAP_PATH . 'src/functions.php';

global $wpdb;
$p = $wpdb->prefix;
$GLOBALS['wpcap_test_user_id'] = 1;
$GLOBALS['wpcap_test_denied_caps'] = array();
wpcap_test_reset_transients();
Settings::update( array( 'require_terms' => 0 ) );
$pf_key = static fn( $s ) => 'pf-' . $s . '-' . substr( md5( uniqid( '', true ) ), 0, 10 );
$pf_err = static fn( $r ) => is_wp_error( $r ) ? $r->get_error_code() : 'ok';
$pf_fx = wpcap_contract_fixture( 'actions' );
$pf_shape = static fn( $name, $r ) => is_array( $r ) && array() === wpcap_contract_violations( $pf_fx['endpoints'][ $name ]['response'] ?? array( 'missing' => 'string' ), $r );
$pf_avail = static function ( $type ) { Orders::flush_availability_cache(); return Orders::availability( $type ); };
// About equal: the expected moment is computed a few milliseconds before or after the scan.
$pf_near = static fn( $actual, $expected ) => is_int( $actual ) && abs( $actual - $expected ) <= 5;

echo "Pro follow-ups: contract 1.7.0, actions 1.2.0 (release_capacity, retry_after)\n";

// ---- The version step
$pf_main = (string) file_get_contents( WPCAP_PATH . 'pass-captain.php' );
$pf_docs = (string) file_get_contents( WPCAP_PATH . 'docs/EXTENSIONS.md' );
preg_match( '/^\| 1\.6\.0 \| [^\n]*$/m', $pf_docs, $pf_row16 );
preg_match( '/^\| 1\.7\.0 \| 1\.7\.0 \| [^\n]*$/m', $pf_docs, $pf_row17 );
check( 'PF: WPCAP_CONTRACT_VERSION is at least 1.7.0 and actions 1.2.0 (constant, Contracts, fixture)', ( 1 === preg_match( "/^define\\( 'WPCAP_CONTRACT_VERSION', '([0-9.]+)' \\);/m", $pf_main, $pf_cv ) && version_compare( $pf_cv[1], '1.7.0', '>=' ) ) && version_compare( Actions::VERSION, '1.2.0', '>=' ) && Actions::VERSION === PassCaptain\Contracts::version( 'actions' ) && Actions::VERSION === ( $pf_fx['version'] ?? '' ) );
$pf_need17 = array( 'wp_pass_captain_settings_saved_v1', '`storage` => `external`', '`tab`', '`wpcap_has_marketing_consent()`', '`wpcap_withdraw_marketing_consent()`', '`wpcap_marketing_consent_changed`', 'release_capacity', 'capacity_released', '`retry_after`', '`wpcap_connector_audit_limit`' );
check( 'PF: the 1.7.0 row of docs/EXTENSIONS.md names the settings additions, the marketing consent, release_capacity, retry_after and the audit limit filter', isset( $pf_row17[0] ) && array() === array_filter( $pf_need17, static fn( $w ) => false === strpos( $pf_row17[0], $w ) ) );
check( 'PF: the 1.6.0 row no longer carries the settings additions; the rule "every addition raises the minor version" is written down', isset( $pf_row16[0] ) && false === strpos( $pf_row16[0], 'settings_saved_v1' ) && false === strpos( $pf_row16[0], 'marketing' ) && false !== strpos( $pf_docs, 'Jede Erweiterung hebt die zweite Stelle' ) );

// ---- revoke_ticket with release_capacity
$pf_type = make_type( 10, 10, 2000 );
$pf_o = Orders::create( array( 'email' => 'pf-buyer@example.com', 'items' => array( array( 'ticket_type_id' => $pf_type, 'quantity' => 3 ) ), 'idempotency_key' => 'pf-' . uniqid( '', true ) ) );
Orders::confirm_manual_payment( $pf_o['order_id'] );
$pf_t = tickets( $pf_o['order_id'] );
$pf_before = $pf_avail( $pf_type );
check( 'PF revoke: release_capacity must be a bool', 'wpcap_action_invalid' === $pf_err( $pf_bad = wpcap_revoke_ticket( $pf_t[0]->public_id, 'Doppelt', array( 'release_capacity' => 1 ) ) ) && 'release_capacity' === ( $pf_bad->get_error_data()['arg'] ?? '' ) && 'valid' === $wpdb->get_var( "SELECT status FROM {$p}wpcap_tickets WHERE ticket_id=" . (int) $pf_t[0]->ticket_id ) );
$pf_keep = wpcap_revoke_ticket( $pf_t[0]->public_id, 'Doppelt gebucht' );
check( 'PF revoke: without release_capacity the seat stays sold (capacity_released false, availability unchanged)', is_array( $pf_keep ) && 'revoked' === $pf_keep['status'] && false === $pf_keep['capacity_released'] && $pf_shape( 'revoke_ticket', $pf_keep ) && $pf_before === $pf_avail( $pf_type ) );
$pf_rk = $pf_key( 'release' );
$pf_rel = wpcap_revoke_ticket( $pf_t[1]->public_id, 'Platz frei', array( 'release_capacity' => true, 'idempotency_key' => $pf_rk ) );
$pf_after = $pf_avail( $pf_type );
$pf_audit = (string) $wpdb->get_var( "SELECT details FROM {$p}wpcap_audit_logs WHERE action='ticket_revoked' AND object_id=" . (int) $pf_t[1]->ticket_id . ' ORDER BY audit_id DESC LIMIT 1' );
check( 'PF revoke: release_capacity = true puts the seat back on sale (availability + 1, capacity_released true, audit capacity_released)', is_array( $pf_rel ) && 'revoked' === $pf_rel['status'] && true === $pf_rel['capacity_released'] && $pf_shape( 'revoke_ticket', $pf_rel ) && $pf_before + 1 === $pf_after && false !== strpos( $pf_audit, '"capacity_released":true' ) );
$pf_rel2 = wpcap_revoke_ticket( $pf_t[1]->public_id, 'Platz frei', array( 'release_capacity' => true, 'idempotency_key' => $pf_rk ) );
$pf_rel3 = wpcap_revoke_ticket( $pf_t[1]->public_id, 'Platz frei', array( 'idempotency_key' => $pf_rk ) );
check( 'PF revoke: the flag belongs to the idempotency fingerprint (same key replays with it, conflicts without it), nothing is released twice', is_array( $pf_rel2 ) && true === $pf_rel2['replayed'] && true === $pf_rel2['capacity_released'] && 'wpcap_action_idempotency_conflict' === $pf_err( $pf_rel3 ) && $pf_after === $pf_avail( $pf_type ) );
check( 'PF revoke: an already revoked ticket is refused, also with release_capacity (no second release)', 'wpcap_ticket_not_valid' === $pf_err( wpcap_revoke_ticket( $pf_t[0]->public_id, 'Nachträglich', array( 'release_capacity' => true ) ) ) && $pf_after === $pf_avail( $pf_type ) );

// ---- retry_after of check_in_code()
/** Paid order of one free ticket on a date in UTC; the ticket gets a known code. */
$pf_setup = static function ( $starts, $ends, array $policy = array() ) use ( $wpdb, $p ) {
	$type = make_type( 50, 20, 0 );
	$occ = (int) $wpdb->get_var( "SELECT occurrence_id FROM {$p}wpcap_ticket_types WHERE ticket_type_id=$type" );
	$event = (int) $wpdb->get_var( "SELECT event_id FROM {$p}wpcap_occurrences WHERE occurrence_id=$occ" );
	wpcap_test_reset_transients();
	$order = Orders::create( array( 'email' => 'pf-scan@example.com', 'items' => array( array( 'ticket_type_id' => $type, 'quantity' => 1 ) ), 'idempotency_key' => 'pf-' . uniqid( '', true ) ) );
	if ( is_wp_error( $order ) ) { echo '  (fixture order failed: ' . $order->get_error_code() . ")\n"; return null; }
	$wpdb->update( "{$p}wpcap_occurrences", array( 'starts_at' => gmdate( 'Y-m-d H:i:s', $starts ), 'ends_at' => gmdate( 'Y-m-d H:i:s', $ends ), 'timezone' => 'UTC' ), array( 'occurrence_id' => $occ ) );
	if ( $policy ) { Policies::save( $type, $policy ); }
	$ticket = tickets( $order['order_id'] )[0];
	$code = bin2hex( random_bytes( 32 ) );
	$wpdb->update( "{$p}wpcap_tickets", array( 'token_hash' => hash( 'sha256', $code ) ), array( 'ticket_id' => (int) $ticket->ticket_id ) );
	return array( 'type' => $type, 'occ' => $occ, 'event' => $event, 'id' => (int) $ticket->ticket_id, 'code' => $code );
};
$pf_scan = static fn( $c ) => wpcap_check_in_code( $c['code'], array( 'event_id' => $c['event'] ) );
$pf_now = static fn() => PassCaptain\Checkin::now();
$pf_found = static fn( $c ) => array( 'occurrence_id' => $c['occ'], 'event_id' => $c['event'] );
// Start of the admission day $date (UTC dates here) at the day cutoff, as the check counts days.
$pf_day_start = static fn( $date, $c ) => (int) strtotime( $date . ' UTC' ) + Engine::day_cutoff_hour( $pf_found( $c ) ) * HOUR_IN_SECONDS;

// Admitted: retry_after is null.
$a = $pf_setup( time() - 1800, time() + DAY_IN_SECONDS );
$pf_ok = $pf_scan( $a );
check( 'PF retry_after: an admission and a final refusal carry retry_after null (field always present)', is_array( $pf_ok ) && 'checked_in' === $pf_ok['result'] && array_key_exists( 'retry_after', $pf_ok ) && null === $pf_ok['retry_after'] && $pf_shape( 'check_in_code', $pf_ok ) && is_array( $pf_again = $pf_scan( $a ) ) && 'already_checked_in' === $pf_again['result'] && null === $pf_again['retry_after'] );

// outside_entry_window: the policy window opens 60 minutes before a start in two days.
$w = $pf_setup( time() + 2 * DAY_IN_SECONDS, time() + 3 * DAY_IN_SECONDS, array( 'policy' => 'single', 'opens_before_minutes' => '60', 'closes_after_minutes' => '0' ) );
$pf_open = (int) strtotime( (string) $wpdb->get_var( "SELECT starts_at FROM {$p}wpcap_occurrences WHERE occurrence_id=" . $w['occ'] ) . ' UTC' ) - 3600;
$pf_early = $pf_scan( $w );
check( 'PF retry_after: outside_entry_window names the seconds until the policy window opens', is_array( $pf_early ) && 'outside_entry_window' === $pf_early['result'] && true === $pf_early['retry_later'] && $pf_near( $pf_early['retry_after'], $pf_open - $pf_now() ) && $pf_shape( 'check_in_code', $pf_early ) );

// outside_entry_window: the doors-open time decides (default window off).
$pf_default_window = Settings::get( 'default_entry_window' );
Settings::update( array( 'default_entry_window' => 0 ) );
$d = $pf_setup( time() + 3 * HOUR_IN_SECONDS, time() + 5 * HOUR_IN_SECONDS );
$pf_doors = time() + 1800;
$wpdb->update( "{$p}wpcap_occurrences", array( 'doors_open_at' => gmdate( 'Y-m-d H:i:s', $pf_doors ) ), array( 'occurrence_id' => $d['occ'] ) );
$pf_d = PassCaptain\DoorsOpen::ready() ? $pf_scan( $d ) : null;
check( 'PF retry_after: outside_entry_window before the doors-open time names the seconds until the doors open', ! PassCaptain\DoorsOpen::ready() || ( is_array( $pf_d ) && 'outside_entry_window' === $pf_d['result'] && $pf_near( $pf_d['retry_after'], $pf_doors - $pf_now() ) ) );
Settings::update( array( 'default_entry_window' => $pf_default_window ) );

// outside_entry_window after the window closed: no later chance known, null.
$x = $pf_setup( time() - 3 * HOUR_IN_SECONDS, time() - 2 * HOUR_IN_SECONDS, array( 'policy' => 'single', 'opens_before_minutes' => '60', 'closes_after_minutes' => '0' ) );
$pf_late = $pf_scan( $x );
check( 'PF retry_after: after the window closed retry_after is null', is_array( $pf_late ) && 'outside_entry_window' === $pf_late['result'] && null === $pf_late['retry_after'] );

// outside_entry_window: daily entry hours (day_from) of the policy, later today.
if ( (int) gmdate( 'G' ) <= 20 ) {
	$pf_from = gmdate( 'H:00', time() + 2 * HOUR_IN_SECONDS );
	$h = $pf_setup( time() - 1800, time() + 2 * DAY_IN_SECONDS, array( 'policy' => 'single', 'day_from' => $pf_from ) );
	$pf_hours = $pf_scan( $h );
	check( 'PF retry_after: before the daily entry hours it names the seconds until day_from', is_array( $pf_hours ) && 'outside_entry_window' === $pf_hours['result'] && $pf_near( $pf_hours['retry_after'], (int) strtotime( gmdate( 'Y-m-d ', time() + 2 * HOUR_IN_SECONDS ) . $pf_from . ':00 UTC' ) - $pf_now() ) );
}

// daily_limit_reached: until the next admission day.
$y = $pf_setup( time() - 1800, time() + 3 * DAY_IN_SECONDS, array( 'policy' => 'daily' ) );
$pf_first = $pf_scan( $y );
$pf_second = $pf_scan( $y );
$pf_today = Engine::service_date( $pf_now(), 'UTC', $pf_found( $y ) );
check( 'PF retry_after: daily_limit_reached names the seconds until the next admission day starts', is_array( $pf_first ) && 'checked_in' === $pf_first['result'] && is_array( $pf_second ) && 'daily_limit_reached' === $pf_second['result'] && true === $pf_second['retry_later'] && $pf_near( $pf_second['retry_after'], $pf_day_start( gmdate( 'Y-m-d', (int) strtotime( $pf_today . ' +1 day UTC' ) ), $y ) - $pf_now() ) );

// not_valid_today: a multi-day ticket valid only the day after tomorrow.
$v = $pf_setup( time() - 1800, time() + 5 * DAY_IN_SECONDS );
$pf_valid = gmdate( 'Y-m-d', (int) strtotime( Engine::service_date( $pf_now(), 'UTC', $pf_found( $v ) ) . ' +2 days UTC' ) );
Policies::save( $v['type'], array( 'policy' => 'multi_day', 'valid_dates' => $pf_valid ) );
$pf_nvt = $pf_scan( $v );
check( 'PF retry_after: not_valid_today names the seconds until the next valid day starts', is_array( $pf_nvt ) && 'not_valid_today' === $pf_nvt['result'] && $pf_near( $pf_nvt['retry_after'], $pf_day_start( $pf_valid, $v ) - $pf_now() ) );
// …and null when no later day is valid.
$v2 = $pf_setup( time() - 1800, time() + 5 * DAY_IN_SECONDS );
Policies::save( $v2['type'], array( 'policy' => 'multi_day', 'valid_dates' => gmdate( 'Y-m-d', (int) strtotime( Engine::service_date( $pf_now(), 'UTC', $pf_found( $v2 ) ) . ' -1 day UTC' ) ) ) );
$pf_nvt2 = $pf_scan( $v2 );
check( 'PF retry_after: not_valid_today without a later valid day is null', is_array( $pf_nvt2 ) && 'not_valid_today' === $pf_nvt2['result'] && null === $pf_nvt2['retry_after'] );
check( 'PF final: not_valid_today without a later valid day is permanent (retry_later false, contract 1.13.0)', is_array( $pf_nvt2 ) && false === $pf_nvt2['retry_later'] && in_array( 'not_valid_today', Actions::SCAN_RESULTS_MAY_BE_FINAL, true ) );
check( 'PF final: not_valid_today with a later valid day stays retry_later true', is_array( $pf_nvt ) && true === $pf_nvt['retry_later'] );
// daily_limit_reached on the last valid day: a multi-day ticket valid only today.
$v3 = $pf_setup( time() - 1800, time() + 5 * DAY_IN_SECONDS );
Policies::save( $v3['type'], array( 'policy' => 'multi_day', 'valid_dates' => Engine::service_date( $pf_now(), 'UTC', $pf_found( $v3 ) ) ) );
$pf_last1 = $pf_scan( $v3 );
$pf_last2 = $pf_scan( $v3 );
check( 'PF final: daily_limit_reached on the last valid day is permanent (retry_later false, retry_after null)', is_array( $pf_last1 ) && 'checked_in' === $pf_last1['result'] && is_array( $pf_last2 ) && 'daily_limit_reached' === $pf_last2['result'] && false === $pf_last2['retry_later'] && null === $pf_last2['retry_after'] );

// already_inside: a short default.
$r = $pf_setup( time() - 1800, time() + DAY_IN_SECONDS, array( 'policy' => 'reentry' ) );
$pf_in = $pf_scan( $r );
$pf_inside = $pf_scan( $r );
check( 'PF retry_after: already_inside names the default of ' . Actions::RETRY_AFTER_INSIDE . ' seconds', is_array( $pf_in ) && 'checked_in' === $pf_in['result'] && is_array( $pf_inside ) && 'already_inside' === $pf_inside['result'] && Actions::RETRY_AFTER_INSIDE === $pf_inside['retry_after'] );

// Temporary failures (503) say when to retry.
$pf_unavailable = ( new ReflectionMethod( Actions::class, 'unavailable' ) )->invoke( null );
$pf_service = ( new ReflectionMethod( Actions::class, 'service' ) )->invoke( null, new WP_Error( 'wpcap_db_busy', 'busy', array( 'status' => 503 ) ) );
$pf_conflict = ( new ReflectionMethod( Actions::class, 'service' ) )->invoke( null, new WP_Error( 'wpcap_ticket_not_valid', 'x', array( 'status' => 409 ) ) );
check( 'PF retry_after: wpcap_action_unavailable and passed-through 503 errors carry retryable and retry_after (' . Actions::RETRY_AFTER_UNAVAILABLE . ' s); other errors do not', 503 === $pf_unavailable->get_error_data()['status'] && Actions::RETRY_AFTER_UNAVAILABLE === ( $pf_unavailable->get_error_data()['retry_after'] ?? null ) && true === ( $pf_service->get_error_data()['retryable'] ?? null ) && Actions::RETRY_AFTER_UNAVAILABLE === ( $pf_service->get_error_data()['retry_after'] ?? null ) && ! isset( $pf_conflict->get_error_data()['retry_after'] ) );
$pf_docs_c = (string) file_get_contents( WPCAP_PATH . 'docs/CONTRACTS.md' );
check( 'PF: docs/CONTRACTS.md documents retry_after per result code and release_capacity', false !== strpos( $pf_docs_c, '### retry_after: wann ein neuer Versuch lohnt' ) && array() === array_filter( array_keys( array_filter( Actions::SCAN_RESULTS, static fn( $k ) => 'later' === $k ) ), static fn( $code ) => 1 !== preg_match( '/^\| `' . $code . '` \| [^\n]*$/m', substr( $pf_docs_c, (int) strpos( $pf_docs_c, '### retry_after' ) ) ) ) && false !== strpos( $pf_docs_c, "`\$args['release_capacity'] = true`" ) );
