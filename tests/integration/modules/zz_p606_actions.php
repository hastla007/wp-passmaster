<?php
/**
 * P6-06: public successors of the core internals the premium add-on called – the actions of contract
 * actions 1.1.0 (wpcap_reissue_ticket(), wpcap_undo_checkin(), wpcap_check_in_code()), the reads
 * wpcap_get_payment_instructions() and wpcap_get_order_limits() and order_reference in the order state.
 * Results and audit entries carry no codes and no personal data; answers match tests/contracts/actions.json.
 * Included from run.php.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

use PassCaptain\Admission\Policies;
use PassCaptain\Orders;

require_once dirname( __DIR__, 2 ) . '/contracts/shape.php';
require_once WPCAP_PATH . 'src/functions.php';

global $wpdb;
$p = $wpdb->prefix;
$GLOBALS['wpcap_test_user_id'] = 1;
$GLOBALS['wpcap_test_denied_caps'] = array();
wpcap_test_reset_transients();
PassCaptain\Settings::update( array( 'require_terms' => 0 ) );
$p606_hooks_before = $GLOBALS['wpcap_test_hooks'];
$p606_key = static fn( $s ) => 'p606-' . $s . '-' . substr( md5( uniqid( '', true ) ), 0, 10 );
$p606_err = static fn( $r ) => is_wp_error( $r ) ? $r->get_error_code() : 'ok';
$p606_status = static fn( $r ) => is_wp_error( $r ) ? (int) ( $r->get_error_data()['status'] ?? 0 ) : 200;
$p606_fx = wpcap_contract_fixture( 'actions' );
$p606_shape = static fn( $name, $r ) => is_array( $r ) && array() === wpcap_contract_violations( $p606_fx['endpoints'][ $name ]['response'] ?? array( 'missing' => 'string' ), $r );

/** Paid order of $qty tickets on a date that began half an hour ago; every ticket gets a known code. */
$p606_setup = static function ( $qty, $price = 0 ) use ( $wpdb, $p ) {
	$type = make_type( 50, 20, $price );
	$occ = (int) $wpdb->get_var( "SELECT occurrence_id FROM {$p}wpcap_ticket_types WHERE ticket_type_id=$type" );
	$event = (int) $wpdb->get_var( "SELECT event_id FROM {$p}wpcap_occurrences WHERE occurrence_id=$occ" );
	wpcap_test_reset_transients();
	$order = Orders::create( array( 'email' => 'p606-buyer@example.com', 'items' => array( array( 'ticket_type_id' => $type, 'quantity' => $qty ) ), 'idempotency_key' => 'p606-' . uniqid( '', true ) ) );
	if ( is_wp_error( $order ) ) { echo '  (fixture order failed: ' . $order->get_error_code() . ")\n"; return null; }
	if ( $price > 0 ) { Orders::confirm_manual_payment( $order['order_id'] ); }
	// The date begins only after the sale (a started date is not on sale any more).
	$wpdb->update( "{$p}wpcap_occurrences", array( 'starts_at' => gmdate( 'Y-m-d H:i:s', time() - 1800 ), 'ends_at' => gmdate( 'Y-m-d H:i:s', time() + 86400 ), 'timezone' => 'UTC' ), array( 'occurrence_id' => $occ ) );
	$codes = array();
	foreach ( tickets( $order['order_id'] ) as $t ) {
		$code = bin2hex( random_bytes( 32 ) );
		$wpdb->update( "{$p}wpcap_tickets", array( 'token_hash' => hash( 'sha256', $code ) ), array( 'ticket_id' => (int) $t->ticket_id ) );
		$codes[] = array( 'id' => (int) $t->ticket_id, 'public' => (string) $t->public_id, 'code' => $code );
	}
	return array( 'type' => $type, 'occ' => $occ, 'event' => $event, 'order_id' => (int) $order['order_id'], 'tickets' => $codes );
};
$p606_tstatus = static fn( $id ) => (string) $wpdb->get_var( "SELECT status FROM {$p}wpcap_tickets WHERE ticket_id=" . (int) $id );

echo "P6-06: public actions and reads for add-ons (contract 1.6.0, actions 1.1.0)\n";
check( 'P6-06: actions 1.1.0 (or later) lists reissue_ticket, undo_checkin, check_in_code with their capabilities', version_compare( PassCaptain\Api\Actions::VERSION, '1.1.0', '>=' ) && 'wpcap_manage_orders' === ( PassCaptain\Api\Actions::ACTIONS['reissue_ticket'] ?? '' ) && 'wpcap_checkin' === ( PassCaptain\Api\Actions::ACTIONS['undo_checkin'] ?? '' ) && 'wpcap_checkin' === ( PassCaptain\Api\Actions::ACTIONS['check_in_code'] ?? '' ) );
$p606_fns = array( 'wpcap_reissue_ticket', 'wpcap_undo_checkin', 'wpcap_check_in_code', 'wpcap_get_payment_instructions', 'wpcap_get_order_limits' );
check( 'P6-06: the five functions exist and are public since contract 1.6.0', array() === array_filter( $p606_fns, static fn( $f ) => ! function_exists( $f ) || '1.6.0' !== ( PassCaptain\PublicApi::FUNCTIONS[ $f ] ?? '' ) ) && 1 === preg_match( "/^define\( 'WPCAP_CONTRACT_VERSION', '([^']+)' \);/m", (string) file_get_contents( WPCAP_PATH . 'pass-captain.php' ), $p606_cv ) && version_compare( $p606_cv[1], '1.6.0', '>=' ) );

// ---- check_in_code
$c = $p606_setup( 3 );
$GLOBALS['wpcap_test_denied_caps'] = array( 'wpcap_checkin' );
$p606_r = wpcap_check_in_code( $c['tickets'][0]['code'], array( 'event_id' => $c['event'] ) );
$GLOBALS['wpcap_test_denied_caps'] = array();
check( 'P6-06 check_in_code: without wpcap_checkin nothing happens (403)', 'wpcap_action_forbidden' === $p606_err( $p606_r ) && 'valid' === $p606_tstatus( $c['tickets'][0]['id'] ) );
check( 'P6-06 check_in_code: event_id is required, a code must be a string', 'wpcap_action_invalid' === $p606_err( wpcap_check_in_code( $c['tickets'][0]['code'], array() ) ) && 'event_id' === wpcap_check_in_code( $c['tickets'][0]['code'] )->get_error_data()['arg'] && 'wpcap_action_invalid' === $p606_err( wpcap_check_in_code( array( 'x' ), array( 'event_id' => $c['event'] ) ) ) );
$p606_unknown = wpcap_check_in_code( bin2hex( random_bytes( 32 ) ), array( 'event_id' => $c['event'] ) );
check( 'P6-06 check_in_code: an unknown code is not found (404) without details', 'wpcap_action_not_found' === $p606_err( $p606_unknown ) && 404 === $p606_status( $p606_unknown ) && array( 'status' ) === array_keys( $p606_unknown->get_error_data() ) );
$p606_wrong = wpcap_check_in_code( $c['tickets'][0]['code'], array( 'event_id' => $c['event'] + 999 ) );
$p606_wrong_occ = wpcap_check_in_code( $c['tickets'][0]['code'], array( 'event_id' => $c['event'], 'occurrence_id' => $c['occ'] + 999 ) );
check( 'P6-06 check_in_code: a code of another event or date is refused (wpcap_action_wrong_event, 409), nothing is admitted', 'wpcap_action_wrong_event' === $p606_err( $p606_wrong ) && 409 === $p606_status( $p606_wrong ) && 'wpcap_action_wrong_event' === $p606_err( $p606_wrong_occ ) && 'valid' === $p606_tstatus( $c['tickets'][0]['id'] ) );
$GLOBALS['wpcap_test_denied_caps'] = array( 'manage_options' );
$p606_noaccess = wpcap_check_in_code( $c['tickets'][0]['code'], array( 'event_id' => $c['event'] ) );
$GLOBALS['wpcap_test_denied_caps'] = array();
check( 'P6-06 check_in_code: without check-in access to the date the scan is refused (403)', 'wpcap_action_forbidden' === $p606_err( $p606_noaccess ) && 403 === $p606_status( $p606_noaccess ) && 'valid' === $p606_tstatus( $c['tickets'][0]['id'] ) );
$p606_ck = $p606_key( 'checkin' );
$p606_in = wpcap_check_in_code( $c['tickets'][0]['code'], array( 'event_id' => $c['event'], 'occurrence_id' => $c['occ'], 'idempotency_key' => $p606_ck ) );
$p606_in2 = wpcap_check_in_code( $c['tickets'][0]['code'], array( 'event_id' => $c['event'], 'occurrence_id' => $c['occ'], 'idempotency_key' => $p606_ck ) );
$p606_logs = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_checkins WHERE ticket_id=" . (int) $c['tickets'][0]['id'] );
check( 'P6-06 check_in_code: a valid code is admitted through the regular check-in (source api)', is_array( $p606_in ) && 'checked_in' === $p606_in['status'] && 'checked_in' === $p606_in['result'] && $c['tickets'][0]['public'] === $p606_in['ticket_id'] && false === $p606_in['replayed'] && $p606_shape( 'check_in_code', $p606_in ) && 'checked_in' === $p606_tstatus( $c['tickets'][0]['id'] ) && 'api' === $wpdb->get_var( "SELECT source FROM {$p}wpcap_checkins WHERE ticket_id=" . (int) $c['tickets'][0]['id'] . " AND result='checked_in'" ) );
check( 'P6-06 check_in_code: the result names ticket type, date, event and ticket type label, start (ISO 8601), no re-entry, a message – no holder', is_array( $p606_in ) && $c['type'] === $p606_in['ticket_type_id'] && $c['occ'] === $p606_in['occurrence_id'] && $c['event'] === $p606_in['event_id'] && 'Konzert' === $p606_in['event'] && 'Standard' === $p606_in['ticket'] && 1 === preg_match( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $p606_in['starts_at'] ) && false === $p606_in['reentry'] && false === $p606_in['retry_later'] && '' !== $p606_in['message'] && ! isset( $p606_in['attendee_name'] ) );
check( 'P6-06 check_in_code: the same key replays the result without a second scan', is_array( $p606_in2 ) && true === $p606_in2['replayed'] && 'checked_in' === $p606_in2['status'] && 1 === $p606_logs );
$p606_again = wpcap_check_in_code( $c['tickets'][0]['code'], array( 'event_id' => $c['event'] ) );
check( 'P6-06 check_in_code: a second scan is an answer (status already, result already_checked_in), not an error', is_array( $p606_again ) && 'already' === $p606_again['status'] && 'already_checked_in' === $p606_again['result'] && $p606_shape( 'check_in_code', $p606_again ) );
$wpdb->update( "{$p}wpcap_tickets", array( 'status' => 'revoked' ), array( 'ticket_id' => $c['tickets'][2]['id'] ) );
$p606_refused = wpcap_check_in_code( $c['tickets'][2]['code'], array( 'event_id' => $c['event'] ) );
check( 'P6-06 check_in_code: a refused scan names its reason as a code of the fixed list, final, with a message', is_array( $p606_refused ) && 'refused' === $p606_refused['status'] && 'revoked' === $p606_refused['result'] && false === $p606_refused['retry_later'] && '' !== $p606_refused['message'] && $p606_shape( 'check_in_code', $p606_refused ) && isset( PassCaptain\Api\Actions::SCAN_RESULTS[ $p606_again['result'] ] ) );
// A scan before the entry window opens may succeed later (retry_later).
$w = $p606_setup( 1 );
$wpdb->update( "{$p}wpcap_occurrences", array( 'starts_at' => gmdate( 'Y-m-d H:i:s', time() + 2 * DAY_IN_SECONDS ), 'ends_at' => gmdate( 'Y-m-d H:i:s', time() + 3 * DAY_IN_SECONDS ) ), array( 'occurrence_id' => $w['occ'] ) );
Policies::save( $w['type'], array( 'policy' => 'single', 'opens_before_minutes' => '60', 'closes_after_minutes' => '0' ) );
$p606_early = wpcap_check_in_code( $w['tickets'][0]['code'], array( 'event_id' => $w['event'] ) );
check( 'P6-06 check_in_code: too early is refused with retry_later (outside_entry_window), nothing admitted', is_array( $p606_early ) && 'refused' === $p606_early['status'] && 'outside_entry_window' === $p606_early['result'] && true === $p606_early['retry_later'] && 'later' === PassCaptain\Api\Actions::SCAN_RESULTS['outside_entry_window'] && 'valid' === $p606_tstatus( $w['tickets'][0]['id'] ) );
// Help code: one call counts once against the help-code rate limit; the audit says via help_code, source api.
$h = $p606_setup( 1 );
$p606_help = PassCaptain\HelpCode::for_ticket( $h['tickets'][0]['id'], $h['tickets'][0]['code'] );
PassCaptain\HelpCode::flush();
$p606_bucket = 'help-code|user|' . get_current_user_id();
$p606_hits = PassCaptain\RateLimit::hits( $p606_bucket, PassCaptain\HelpCode::limits()['window'] );
$p606_hin = '' !== $p606_help ? wpcap_check_in_code( $p606_help, array( 'event_id' => $h['event'] ) ) : null;
check( 'P6-06 check_in_code: a help code admits and counts exactly once against the help-code rate limit', is_array( $p606_hin ) && 'checked_in' === $p606_hin['status'] && $p606_hits + 1 === PassCaptain\RateLimit::hits( $p606_bucket, PassCaptain\HelpCode::limits()['window'] ) && 'checked_in' === $p606_tstatus( $h['tickets'][0]['id'] ) );
$p606_haudit = (string) $wpdb->get_var( "SELECT details FROM {$p}wpcap_audit_logs WHERE action='ticket_checked_in' AND object_id=" . (int) $h['tickets'][0]['id'] . ' ORDER BY audit_id DESC LIMIT 1' );
check( 'P6-06 check_in_code: the admission by help code is audited as source api, via help_code (not manual)', false !== strpos( $p606_haudit, '"source":"api"' ) && false !== strpos( $p606_haudit, '"via":"help_code"' ) );
PassCaptain\HelpCode::flush();

// ---- undo_checkin: single entry
check( 'P6-06 undo_checkin: the reason is required', 'wpcap_action_invalid' === $p606_err( wpcap_undo_checkin( $c['tickets'][0]['public'], array( 'reason' => '  ' ) ) ) && 'reason' === wpcap_undo_checkin( $c['tickets'][0]['public'] )->get_error_data()['arg'] );
check( 'P6-06 undo_checkin: an unknown ticket is not found (404)', 'wpcap_action_not_found' === $p606_err( wpcap_undo_checkin( str_repeat( 'b', 32 ), array( 'reason' => 'Fehlscan' ) ) ) );
$GLOBALS['wpcap_test_denied_caps'] = array( 'manage_options' );
$p606_u_forbidden = wpcap_undo_checkin( $c['tickets'][0]['public'], array( 'reason' => 'Fehlscan' ) );
$GLOBALS['wpcap_test_denied_caps'] = array();
check( 'P6-06 undo_checkin: without check-in access to the date the undo is refused (403), the ticket stays checked in', 'wpcap_action_forbidden' === $p606_err( $p606_u_forbidden ) && 403 === $p606_status( $p606_u_forbidden ) && 'checked_in' === $p606_tstatus( $c['tickets'][0]['id'] ) );
check( 'P6-06 undo_checkin: another expected date is refused (wpcap_action_wrong_event)', 'wpcap_action_wrong_event' === $p606_err( wpcap_undo_checkin( $c['tickets'][0]['public'], array( 'reason' => 'Fehlscan', 'occurrence_id' => $c['occ'] + 999 ) ) ) );
$GLOBALS['wpcap_test_denied_caps'] = array( 'wpcap_undo_checkin', 'manage_options' );
$wpdb->insert( "{$p}wpcap_event_staff", array( 'event_id' => $c['event'], 'user_id' => 1, 'capability' => 'wpcap_checkin' ) );
$p606_u_nocap = wpcap_undo_checkin( $c['tickets'][0]['public'], array( 'reason' => 'Fehlscan' ) );
$wpdb->delete( "{$p}wpcap_event_staff", array( 'event_id' => $c['event'], 'user_id' => 1, 'capability' => 'wpcap_checkin' ) );
$GLOBALS['wpcap_test_denied_caps'] = array();
check( 'P6-06 undo_checkin: without wpcap_undo_checkin its own 403 (wpcap_action_undo_forbidden, reason capability), not the access refusal', 'wpcap_action_undo_forbidden' === $p606_err( $p606_u_nocap ) && 'capability' === ( $p606_u_nocap->get_error_data()['reason'] ?? '' ) && 403 === $p606_status( $p606_u_nocap ) && 'checked_in' === $p606_tstatus( $c['tickets'][0]['id'] ) );
$p606_uk = $p606_key( 'undo' );
$p606_u = wpcap_undo_checkin( $c['tickets'][0]['public'], array( 'reason' => 'Fehlscan', 'occurrence_id' => $c['occ'], 'idempotency_key' => $p606_uk ) );
$p606_u2 = wpcap_undo_checkin( (int) $c['tickets'][0]['id'], array( 'reason' => 'Fehlscan', 'occurrence_id' => $c['occ'], 'idempotency_key' => $p606_uk ) );
check( 'P6-06 undo_checkin: a single-entry ticket becomes valid again (admin service, audit checkin_undone with source api)', is_array( $p606_u ) && 'undone' === $p606_u['status'] && 'valid' === $p606_u['ticket_status'] && 0 === $p606_u['remaining_entries'] && false === $p606_u['admitted'] && $p606_shape( 'undo_checkin', $p606_u ) && 'valid' === $p606_tstatus( $c['tickets'][0]['id'] ) && false !== strpos( (string) $wpdb->get_var( "SELECT details FROM {$p}wpcap_audit_logs WHERE action='checkin_undone' AND object_id=" . (int) $c['tickets'][0]['id'] . ' ORDER BY audit_id DESC LIMIT 1' ), '"source":"api"' ) );
check( 'P6-06 undo_checkin: the same key replays without a second undo', is_array( $p606_u2 ) && true === $p606_u2['replayed'] && 1 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_checkins WHERE result='undone' AND ticket_id=" . (int) $c['tickets'][0]['id'] ) );
check( 'P6-06 undo_checkin: a ticket that is not checked in is refused (409)', 'wpcap_ticket_not_checked_in' === $p606_err( wpcap_undo_checkin( $c['tickets'][1]['public'], array( 'reason' => 'Fehlscan' ) ) ) );
$p606_back = wpcap_check_in_code( $c['tickets'][0]['code'], array( 'event_id' => $c['event'] ) );
check( 'P6-06 undo_checkin: after the undo the code admits again', is_array( $p606_back ) && 'checked_in' === $p606_back['status'] );

// ---- undo_checkin: repeatable policy (engine)
$m = $p606_setup( 1 );
Policies::save( $m['type'], array( 'policy' => 'multi_entry', 'max_entries' => 3 ) );
$p606_m1 = wpcap_check_in_code( $m['tickets'][0]['code'], array( 'event_id' => $m['event'] ) );
$p606_m2 = wpcap_check_in_code( $m['tickets'][0]['code'], array( 'event_id' => $m['event'] ) );
check( 'P6-06 check_in_code: a multi-entry ticket is admitted twice and stays valid', is_array( $p606_m1 ) && is_array( $p606_m2 ) && 'checked_in' === $p606_m2['status'] && 'valid' === $p606_tstatus( $m['tickets'][0]['id'] ) && 2 === PassCaptain\Admission\Engine::entry_count( $m['tickets'][0]['id'] ) );
$p606_mu = wpcap_undo_checkin( $m['tickets'][0]['public'], array( 'reason' => 'Doppelt gescannt' ) );
check( 'P6-06 undo_checkin: a repeatable policy loses its latest entry (engine), the ticket stays valid', is_array( $p606_mu ) && 'undone' === $p606_mu['status'] && 'valid' === $p606_mu['ticket_status'] && 1 === $p606_mu['remaining_entries'] && true === $p606_mu['admitted'] && 1 === PassCaptain\Admission\Engine::entry_count( $m['tickets'][0]['id'] ) && $p606_shape( 'undo_checkin', $p606_mu ) );

// ---- reissue_ticket
$r = $p606_setup( 2, 1500 );
$GLOBALS['wpcap_test_denied_caps'] = array( 'wpcap_manage_orders' );
$p606_rf = wpcap_reissue_ticket( $r['tickets'][0]['public'] );
$GLOBALS['wpcap_test_denied_caps'] = array();
$p606_hash0 = (string) $wpdb->get_var( "SELECT token_hash FROM {$p}wpcap_tickets WHERE ticket_id=" . (int) $r['tickets'][0]['id'] );
check( 'P6-06 reissue_ticket: without wpcap_manage_orders nothing happens (403)', 'wpcap_action_forbidden' === $p606_err( $p606_rf ) && hash( 'sha256', $r['tickets'][0]['code'] ) === $p606_hash0 );
check( 'P6-06 reissue_ticket: send_mail must be a bool', 'wpcap_action_invalid' === $p606_err( wpcap_reissue_ticket( $r['tickets'][0]['public'], array( 'send_mail' => 'no' ) ) ) );
$GLOBALS['p606_rotated'] = array();
add_action( 'wpcap_ticket_code_rotated', static function ( $id, $token ) { $GLOBALS['p606_rotated'][ (int) $id ] = (string) $token; }, 10, 2 );
$p606_mails = count( $GLOBALS['wpcap_test_mails'] );
$p606_rk = $p606_key( 'reissue' );
$p606_re = wpcap_reissue_ticket( $r['tickets'][0]['public'], array( 'reason' => 'Ticket verloren', 'idempotency_key' => $p606_rk ) );
$p606_mails_after = count( $GLOBALS['wpcap_test_mails'] );
$p606_re2 = wpcap_reissue_ticket( (int) $r['tickets'][0]['id'], array( 'reason' => 'Ticket verloren', 'idempotency_key' => $p606_rk ) );
$p606_new = (string) ( $GLOBALS['p606_rotated'][ $r['tickets'][0]['id'] ] ?? '' );
check( 'P6-06 reissue_ticket: a new code, mailed to the holder by default like the admin action', is_array( $p606_re ) && 'reissued' === $p606_re['status'] && true === $p606_re['mailed'] && $r['tickets'][0]['public'] === $p606_re['ticket_id'] && $p606_shape( 'reissue_ticket', $p606_re ) && $p606_mails_after === $p606_mails + 1 && '' !== $p606_new && hash( 'sha256', $p606_new ) === $wpdb->get_var( "SELECT token_hash FROM {$p}wpcap_tickets WHERE ticket_id=" . (int) $r['tickets'][0]['id'] ) );
check( 'P6-06 reissue_ticket: the same key replays without a second code or mail', is_array( $p606_re2 ) && true === $p606_re2['replayed'] && count( $GLOBALS['wpcap_test_mails'] ) === $p606_mails_after && 1 === count( $GLOBALS['p606_rotated'] ) );
$p606_old = wpcap_check_in_code( $r['tickets'][0]['code'], array( 'event_id' => $r['event'] ) );
$p606_newin = wpcap_check_in_code( $p606_new, array( 'event_id' => $r['event'] ) );
check( 'P6-06 reissue_ticket: the old code is refused (result replaced, final, same ticket), the new code admits', is_array( $p606_old ) && 'refused' === $p606_old['status'] && 'replaced' === $p606_old['result'] && false === $p606_old['retry_later'] && $r['tickets'][0]['public'] === $p606_old['ticket_id'] && $p606_shape( 'check_in_code', $p606_old ) && is_array( $p606_newin ) && 'checked_in' === $p606_newin['status'] );
$p606_quiet = wpcap_reissue_ticket( $r['tickets'][1]['public'], array( 'send_mail' => false ) );
check( 'P6-06 reissue_ticket: send_mail false sends nothing', is_array( $p606_quiet ) && false === $p606_quiet['mailed'] && count( $GLOBALS['wpcap_test_mails'] ) === $p606_mails_after );
check( 'P6-06 reissue_ticket: a checked-in ticket cannot be reissued (409)', 'wpcap_ticket_not_reissuable' === $p606_err( wpcap_reissue_ticket( $r['tickets'][0]['public'] ) ) );

// ---- results and audit: no codes, no personal data
$p606_blob = wp_json_encode( array( $p606_old, $p606_early, $p606_hin, $p606_in, $p606_in2, $p606_again, $p606_refused, $p606_u, $p606_u2, $p606_mu, $p606_re, $p606_re2, $p606_quiet, $p606_newin ) );
$p606_codes = array_merge( array_column( $c['tickets'], 'code' ), array_column( $r['tickets'], 'code' ), array( $p606_new ) );
check( 'P6-06: results contain no ticket code, no hash and no personal data', ! preg_match( '/[a-f0-9]{64}/', $p606_blob ) && false === strpos( $p606_blob, '@' ) && array() === array_filter( $p606_codes, static fn( $x ) => false !== strpos( $p606_blob, $x ) ) );
$p606_audit = implode( "\n", $wpdb->get_col( "SELECT details FROM {$p}wpcap_audit_logs WHERE action='api_action' ORDER BY audit_id DESC LIMIT 60" ) );
$p606_hashes = array_map( static fn( $x ) => hash( 'sha256', $x ), $p606_codes );
check( 'P6-06: the actions are audited (api_action) without code, code hash, key or personal data', false !== strpos( $p606_audit, '"action":"check_in_code"' ) && false !== strpos( $p606_audit, '"action":"undo_checkin"' ) && false !== strpos( $p606_audit, '"action":"reissue_ticket"' ) && false === strpos( $p606_audit, 'p606-' ) && false === strpos( $p606_audit, '@' ) && array() === array_filter( array_merge( $p606_codes, $p606_hashes ), static fn( $x ) => false !== strpos( $p606_audit, $x ) ) );
check( 'P6-06: the audit of check_in_code names the ticket of the code (object id)', (int) $c['tickets'][0]['id'] === (int) $wpdb->get_var( "SELECT object_id FROM {$p}wpcap_audit_logs WHERE action='api_action' AND details LIKE '%\"action\":\"check_in_code\"%' AND details LIKE '%\"result\":\"ok\"%' ORDER BY audit_id ASC LIMIT 1" ) );
check( 'P6-06: the idempotency record holds no code', 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . PassCaptain\Api\Actions::table() . ' WHERE result LIKE %s OR args_hash=%s', '%' . $wpdb->esc_like( $c['tickets'][0]['code'] ) . '%', hash( 'sha256', $c['tickets'][0]['code'] ) ) ) );

// ---- payment instructions: manual order with text, no side effects; other providers null
PassCaptain\Settings::update( array( 'manual_instructions' => 'Bitte überweise an P606 Veranstalter.' ) );
$pay_type = make_type( 10, 10, 2000 );
wpcap_test_reset_transients();
$pay = Orders::create( array( 'email' => 'p606-pay@example.com', 'items' => array( array( 'ticket_type_id' => $pay_type, 'quantity' => 1 ) ), 'idempotency_key' => 'p606-pay-' . uniqid() ) );
$pay_row = Orders::get( $pay['order_id'] );
$p606_tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $p . 'wpcap_' ) . '%' ) );
$p606_count = static function () use ( $wpdb, $p606_tables ) {
	$out = array();
	foreach ( $p606_tables as $t ) { $out[ $t ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$t`" ); }
	return $out;
};
$p606_before = $p606_count();
$p606_actions = count( $GLOBALS['wpcap_test_actions'] ?? array() );
$p606_text = wpcap_get_payment_instructions( $pay_row->public_id );
$p606_text2 = wpcap_get_payment_instructions( (int) $pay['order_id'] );
check( 'P6-06 payment instructions: a manual order returns the text of the manual gateway (public or internal id)', 'manual' === $pay_row->payment_provider && 'Bitte überweise an P606 Veranstalter.' === $p606_text && $p606_text === $p606_text2 && $p606_text === PassCaptain\Payments\Registry::get( 'manual' )->create_payment( (array) $pay_row, array() )['instructions'] );
check( 'P6-06 payment instructions: no side effect (no new row in any table, no hook)', $p606_before === $p606_count() && count( $GLOBALS['wpcap_test_actions'] ?? array() ) === $p606_actions );
$wpdb->update( "{$p}wpcap_orders", array( 'payment_provider' => 'stripe' ), array( 'order_id' => (int) $pay['order_id'] ) );
check( 'P6-06 payment instructions: another provider or an unknown order gives null', null === wpcap_get_payment_instructions( (int) $pay['order_id'] ) && null === wpcap_get_payment_instructions( str_repeat( 'c', 32 ) ) && null === wpcap_get_payment_instructions( 'nonsense' ) );
PassCaptain\Settings::update( array( 'manual_instructions' => '' ) );
check( 'P6-06 payment instructions: without a text the default text of the gateway', PassCaptain\Payments\ManualGateway::instructions() === PassCaptain\Api\OrderInfo::payment_instructions( $c['order_id'] ) && '' !== PassCaptain\Payments\ManualGateway::instructions() );

// ---- order state: order_reference; order limits
$p606_state = wpcap_get_order_state( $pay_row->public_id );
check( 'P6-06 order state: order_reference is the short order number of mails and payment reference', is_array( $p606_state ) && 'order_reference' === array_key_last( $p606_state ) && PassCaptain\Frontend\Format::order_reference( $pay_row->public_id ) === $p606_state['order_reference'] && 1 === preg_match( '/^[A-F0-9]{4}-[A-F0-9]{4}$/', $p606_state['order_reference'] ) );
$p606_limits = wpcap_get_order_limits();
add_filter( 'wpcap_max_lines', static fn() => 4 );
add_filter( 'wpcap_max_line_quantity', static fn() => 7 );
$p606_filtered = wpcap_get_order_limits();
check( 'P6-06 order limits: max_lines and max_line_quantity as the checkout applies them (filters included)', array( 'max_lines', 'max_line_quantity' ) === array_keys( $p606_limits ) && Orders::max_lines() === 4 && array( 'max_lines' => 4, 'max_line_quantity' => 7 ) === $p606_filtered && is_int( $p606_limits['max_lines'] ) && $p606_limits['max_line_quantity'] >= 1 );

$p606_per = wpcap_get_order_limits( array( $pay_type, (string) $c['type'], 0, 'x', 99999999 ) );
check( 'P6-06 order limits: per ticket type max_per_order and max_quantity (smaller of both limits); unknown IDs left out', array( $pay_type => array( 'max_per_order' => 10, 'max_quantity' => 7 ), $c['type'] => array( 'max_per_order' => 20, 'max_quantity' => 7 ) ) == ( $p606_per['ticket_types'] ?? null ) && ! isset( $p606_filtered['ticket_types'] ) );
$GLOBALS['wpcap_test_hooks'] = $p606_hooks_before;
// Without the test filters above: the checkout refuses more than max_per_order with a stable code.
wpcap_test_reset_transients();
$p606_over = Orders::create( array( 'email' => 'p606-over@example.com', 'items' => array( array( 'ticket_type_id' => $pay_type, 'quantity' => 11 ) ), 'idempotency_key' => 'p606-over-' . uniqid() ) );
check( 'P6-06 order limits: more than max_per_order is refused with wpcap_checkout_failed, reason quantity_limit', 'wpcap_checkout_failed' === $p606_err( $p606_over ) && 'quantity_limit' === ( $p606_over->get_error_data()['reason'] ?? '' ) );
