<?php
/**
 * Contract 1.23.0: customer overview for helpdesk plugins (PassCaptain\Api\Customers) –
 * wpcap_get_customer_tickets() (matching by e-mail and account, kinds, scope, cap, truncation, no secrets),
 * wpcap_get_member_passes() and GET /member-passes?email= (filter, cap, scope), wpcap_extend_member_pass()
 * (validation, direct extension by administrators, request + four-eyes approval/rejection, audit, action).
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

use PassCaptain\Memberships;
use PassCaptain\Passes\Definitions;

require_once WPCAP_PATH . 'src/functions.php';
require_once dirname( __DIR__ ) . '/lib/fixtures_admin.php';
\PassCaptain\Modules\Passes::register();

echo "C360: customer overview for helpdesk plugins (contract 1.23.0)\n";
global $wpdb;
$p = $wpdb->prefix;
$c3_before = array(
	'user' => $GLOBALS['wpcap_test_user_id'] ?? null,
	'denied' => $GLOBALS['wpcap_test_denied_caps'] ?? array(),
	'caps' => $GLOBALS['wpcap_test_user_caps'] ?? null,
	'users' => $GLOBALS['wpcap_test_users'] ?? array(),
	'deleted' => $GLOBALS['wpcap_test_deleted_users'] ?? array(),
);
$GLOBALS['wpcap_test_user_id'] = 1;
$GLOBALS['wpcap_test_denied_caps'] = array();

if ( ! class_exists( 'Wpcap_Test_C360_User' ) ) {
	final class Wpcap_Test_C360_User {
		public $display_name = 'C360';
		public function __construct( public int $ID, public string $user_email ) {}
		public function has_cap( $cap ) { return false; }
	}
}
$GLOBALS['wpcap_test_users'][] = new Wpcap_Test_C360_User( 4242, 'Kunde.360@Example.com' );
$GLOBALS['wpcap_test_users'][] = new Wpcap_Test_C360_User( 4243, '' );

function c3_event( $name ) {
	global $wpdb;
	$now = gmdate( 'Y-m-d H:i:s' );
	$wpdb->insert( "{$wpdb->prefix}wpcap_events", array( 'name' => $name, 'slug' => 'c3' . uniqid(), 'description' => '', 'status' => 'published', 'created_at' => $now, 'updated_at' => $now ) );
	return (int) $wpdb->insert_id;
}
function c3_occ( $event, $offset_days ) {
	global $wpdb;
	$start = gmdate( 'Y-m-d H:i:s', time() + $offset_days * 86400 );
	$wpdb->insert( "{$wpdb->prefix}wpcap_occurrences", array( 'event_id' => $event, 'starts_at' => $start, 'ends_at' => gmdate( 'Y-m-d H:i:s', strtotime( $start . ' UTC' ) + 3 * 3600 ), 'timezone' => 'Europe/Vienna', 'location' => 'Wien', 'capacity' => 0, 'status' => 'scheduled' ) );
	return (int) $wpdb->insert_id;
}
function c3_type( $occ, $name = 'Eintritt' ) {
	global $wpdb;
	$wpdb->insert( "{$wpdb->prefix}wpcap_ticket_types", array( 'occurrence_id' => $occ, 'name' => $name, 'price_minor' => 1500, 'currency' => 'EUR', 'capacity' => 0, 'max_per_order' => 10, 'status' => 'active' ) );
	return (int) $wpdb->insert_id;
}
function c3_order( $email, $user_id = 0 ) {
	global $wpdb;
	$now = gmdate( 'Y-m-d H:i:s' );
	$wpdb->insert( "{$wpdb->prefix}wpcap_orders", array( 'public_id' => bin2hex( random_bytes( 16 ) ), 'idempotency_key' => hash( 'sha256', uniqid( 'c3', true ) ), 'customer_email' => $email, 'customer_user_id' => $user_id, 'status' => 'complete', 'payment_status' => 'paid', 'currency' => 'EUR', 'price_snapshot' => '[]', 'created_at' => $now, 'updated_at' => $now, 'paid_at' => $now ) );
	return (int) $wpdb->insert_id;
}
function c3_ticket( $order, $type, $attendee = '', $status = 'valid', $refunded = 0 ) {
	global $wpdb;
	$wpdb->insert( "{$wpdb->prefix}wpcap_tickets", array( 'public_id' => bin2hex( random_bytes( 16 ) ), 'order_id' => $order, 'ticket_type_id' => $type, 'token_hash' => hash( 'sha256', uniqid( 'c3t', true ) ), 'attendee_email' => $attendee, 'status' => $status, 'refunded' => $refunded, 'issued_at' => gmdate( 'Y-m-d H:i:s' ) ) );
	return (int) $wpdb->insert_id;
}
function c3_ids( $result ) { return is_array( $result ) ? array_map( static fn( $i ) => (int) $i['ticket_id'], $result['items'] ) : array(); }
function c3_code( $result ) { return is_wp_error( $result ) ? $result->get_error_code() : ( is_array( $result ) ? (string) ( $result['status'] ?? 'ok' ) : 'none' ); }

// ---------------------------------------------------------------- Fixtures
$c3_e1 = c3_event( 'C360 Konzert' );
$c3_e2 = c3_event( 'C360 Fremdes Event' );
$c3_o1 = c3_occ( $c3_e1, 10 );
$c3_o1b = c3_occ( $c3_e1, 11 );
$c3_o2 = c3_occ( $c3_e2, 12 );
$c3_t1 = c3_type( $c3_o1 );
$c3_t2 = c3_type( $c3_o2 );
$c3_pass = Definitions::create( array( 'occurrence_id' => $c3_o1, 'name' => 'C360 Festivalpass', 'price_minor' => 5000, 'occurrence_ids' => array( $c3_o1, $c3_o1b ) ) );
$c3_pass = is_wp_error( $c3_pass ) ? 0 : (int) ( is_array( $c3_pass ) ? ( $c3_pass['type_id'] ?? 0 ) : $c3_pass );
Definitions::flush();
check( 'C360 fixture: festival pass type exists', $c3_pass > 0 && Definitions::is_pass( $c3_pass ) );

$c3_mine = c3_order( 'kunde.360@example.com' );
$c3_other = c3_order( 'other-buyer@example.com' );
$c3_acct = c3_order( 'alt-adresse@example.com', 4242 );
$c3_k_buyer = c3_ticket( $c3_mine, $c3_t1 );                                      // bought by the customer
$c3_k_holder = c3_ticket( $c3_other, $c3_t1, 'KUNDE.360@example.com' );            // issued to the customer (other case)
$c3_k_assigned = c3_ticket( $c3_other, $c3_t1 );                                   // assigned to the customer
$wpdb->insert( "{$p}wpcap_ticket_assignments", array( 'ticket_id' => $c3_k_assigned, 'buyer_email' => 'other-buyer@example.com', 'attendee_email' => 'kunde.360@example.com', 'attendee_name' => 'Kim Kunde', 'status' => 'assigned', 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );
$c3_k_account = c3_ticket( $c3_acct, $c3_t1 );                                     // account order with another address
$c3_k_scope = c3_ticket( $c3_mine, $c3_t2 );                                       // event outside the staff scope
$c3_k_pass = c3_ticket( $c3_mine, $c3_pass );                                      // festival pass
$c3_k_refunded = c3_ticket( $c3_mine, $c3_t1, '', 'revoked', 1 );
$c3_k_checked = c3_ticket( $c3_mine, $c3_t1, '', 'checked_in' );
$c3_k_foreign = c3_ticket( $c3_other, $c3_t1, 'someone@example.com' );             // not the customer

// ---------------------------------------------------------------- wpcap_get_customer_tickets()
echo "C360: wpcap_get_customer_tickets()\n";
$c3_all = wpcap_get_customer_tickets( '  Kunde.360@EXAMPLE.com ', array( 'limit' => 100 ) );
$c3_expected_mail = array( $c3_k_checked, $c3_k_refunded, $c3_k_pass, $c3_k_scope, $c3_k_assigned, $c3_k_holder, $c3_k_buyer );
check( 'C360: matching by e-mail is trimmed and case-insensitive: buyer, ticket holder and assignment; newest first', is_array( $c3_all ) && $c3_expected_mail === c3_ids( $c3_all ) && 7 === $c3_all['total'] && false === $c3_all['truncated'] );
check( 'C360: an order of the account with another address is not matched by the e-mail alone; foreign tickets never', ! in_array( $c3_k_account, c3_ids( $c3_all ), true ) && ! in_array( $c3_k_foreign, c3_ids( $c3_all ), true ) );
$c3_user = wpcap_get_customer_tickets( 4242, array( 'limit' => 100 ) );
check( 'C360: a user id matches the account orders plus everything of the account e-mail', is_array( $c3_user ) && array( $c3_k_checked, $c3_k_refunded, $c3_k_pass, $c3_k_scope, $c3_k_account, $c3_k_assigned, $c3_k_holder, $c3_k_buyer ) === c3_ids( $c3_user ) && 8 === $c3_user['total'] );
check( 'C360: the user id may be given as a numeric string', is_array( wpcap_get_customer_tickets( '4242' ) ) && 8 === wpcap_get_customer_tickets( '4242' )['total'] );
$c3_noemail = wpcap_get_customer_tickets( 4243 );
check( 'C360: an account without e-mail matches only its own orders (none here), never empty columns', is_array( $c3_noemail ) && 0 === $c3_noemail['total'] && array() === $c3_noemail['items'] );
$c3_items = array();
foreach ( $c3_all['items'] as $c3_item ) { $c3_items[ $c3_item['ticket_id'] ] = $c3_item; }
check( 'C360: every item has exactly the contract keys', array() === array_filter( $c3_all['items'], static fn( $i ) => PassCaptain\Api\Customers::TICKET_KEYS !== array_keys( $i ) ) && array( 'items', 'total', 'truncated' ) === array_keys( $c3_all ) );
$c3_b = $c3_items[ $c3_k_buyer ];
check( 'C360: a ticket has kind ticket, event, title, occurrence, ISO start (UTC), status, order', 'ticket' === $c3_b['kind'] && $c3_e1 === $c3_b['event_id'] && 'C360 Konzert' === $c3_b['event_title'] && $c3_o1 === $c3_b['occurrence_id'] && 1 === preg_match( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string) $c3_b['starts_at'] ) && 'valid' === $c3_b['status'] && $c3_mine === $c3_b['order_id'] && false === $c3_b['checked_in'] );
$c3_first = $wpdb->get_var( $wpdb->prepare( "SELECT starts_at FROM {$p}wpcap_occurrences WHERE occurrence_id=%d", $c3_o1 ) );
check( 'C360: a festival pass has kind pass, no single occurrence and starts with its first included date', 'pass' === $c3_items[ $c3_k_pass ]['kind'] && null === $c3_items[ $c3_k_pass ]['occurrence_id'] && gmdate( 'Y-m-d\TH:i:s\Z', strtotime( $c3_first . ' UTC' ) ) === $c3_items[ $c3_k_pass ]['starts_at'] );
check( 'C360: refunded tickets report status refunded, checked-in tickets checked_in = true', 'refunded' === $c3_items[ $c3_k_refunded ]['status'] && true === $c3_items[ $c3_k_checked ]['checked_in'] && 'checked_in' === $c3_items[ $c3_k_checked ]['status'] );
$c3_json = (string) wp_json_encode( $c3_all );
$c3_secrets = $wpdb->get_col( $wpdb->prepare( "SELECT token_hash FROM {$p}wpcap_tickets WHERE order_id IN (%d,%d)", $c3_mine, $c3_other ) );
$c3_public = $wpdb->get_col( $wpdb->prepare( "SELECT public_id FROM {$p}wpcap_tickets WHERE order_id IN (%d,%d)", $c3_mine, $c3_other ) );
check( 'C360: no ticket codes, token hashes, public ids, e-mail addresses or names in the result', false === strpos( $c3_json, '@' ) && false === stripos( $c3_json, 'Kim' ) && array() === array_filter( array_merge( $c3_secrets, $c3_public ), static fn( $s ) => '' !== (string) $s && false !== strpos( $c3_json, (string) $s ) ) );

$c3_cap = wpcap_get_customer_tickets( 'kunde.360@example.com', array( 'limit' => 3 ) );
check( 'C360: limit cuts the newest entries; total counts all, truncated is set', is_array( $c3_cap ) && array_slice( $c3_expected_mail, 0, 3 ) === c3_ids( $c3_cap ) && 7 === $c3_cap['total'] && true === $c3_cap['truncated'] );
check( 'C360: limit defaults to 20 and is capped at 100', 20 === PassCaptain\Api\Customers::TICKET_LIMIT && 100 === PassCaptain\Api\Customers::TICKET_LIMIT_MAX && 7 === count( wpcap_get_customer_tickets( 'kunde.360@example.com', array( 'limit' => 5000 ) )['items'] ) && 7 === count( wpcap_get_customer_tickets( 'kunde.360@example.com', array( 'limit' => 'x' ) )['items'] ) );
for ( $c3_i = 0; $c3_i < 101; $c3_i++ ) { c3_ticket( c3_order( 'bulk-360@example.com' ), $c3_t1 ); }
$c3_bulk = wpcap_get_customer_tickets( 'bulk-360@example.com', array( 'limit' => 500 ) );
check( 'C360: at most 100 items even when more are asked for (101 tickets: truncated)', is_array( $c3_bulk ) && 100 === count( $c3_bulk['items'] ) && 101 === $c3_bulk['total'] && true === $c3_bulk['truncated'] );
check( 'C360: default limit of 20', 20 === count( wpcap_get_customer_tickets( 'bulk-360@example.com' )['items'] ) );

check( 'C360: invalid customers give wpcap_invalid_customer (400)', 'wpcap_invalid_customer' === c3_code( wpcap_get_customer_tickets( 'no-mail' ) ) && 'wpcap_invalid_customer' === c3_code( wpcap_get_customer_tickets( 0 ) ) && 'wpcap_invalid_customer' === c3_code( wpcap_get_customer_tickets( array( 'x' ) ) ) && 400 === wpcap_get_customer_tickets( '' )->get_error_data()['status'] );
$GLOBALS['wpcap_test_deleted_users'][] = 4299;
check( 'C360: an unknown user id gives wpcap_invalid_customer', 'wpcap_invalid_customer' === c3_code( wpcap_get_customer_tickets( 4299 ) ) );

// Permissions: capability and event scope of the viewer.
$wpdb->insert( "{$p}wpcap_event_staff", array( 'event_id' => $c3_e1, 'user_id' => 7, 'capability' => 'wpcap_manage_orders' ) );
$GLOBALS['wpcap_test_user_id'] = 7;
$GLOBALS['wpcap_test_denied_caps'] = array( 'manage_options' );
$c3_staff = wpcap_get_customer_tickets( 'kunde.360@example.com', array( 'limit' => 100 ) );
check( 'C360: staff see only tickets of events in their scope (the other event is left out, also in total)', is_array( $c3_staff ) && ! in_array( $c3_k_scope, c3_ids( $c3_staff ), true ) && 6 === $c3_staff['total'] && in_array( $c3_k_pass, c3_ids( $c3_staff ), true ) );
$GLOBALS['wpcap_test_denied_caps'] = array( 'manage_options', 'wpcap_manage_orders' );
$c3_denied = wpcap_get_customer_tickets( 'kunde.360@example.com' );
check( 'C360: without wpcap_manage_orders: wpcap_forbidden (403)', 'wpcap_forbidden' === c3_code( $c3_denied ) && 403 === $c3_denied->get_error_data()['status'] );
// viewer argument: checked with user_can() for that user, scope of that user, current user restored.
$GLOBALS['wpcap_test_user_id'] = 1;
$GLOBALS['wpcap_test_denied_caps'] = array( 'manage_options' );
$GLOBALS['wpcap_test_user_caps'][9] = array( 'read' );
$GLOBALS['wpcap_test_user_caps'][7] = array( 'wpcap_manage_orders' );
check( 'C360: a viewer without wpcap_manage_orders is refused', 'wpcap_forbidden' === c3_code( wpcap_get_customer_tickets( 'kunde.360@example.com', array( 'viewer' => 9 ) ) ) && 1 === get_current_user_id() );
check( 'C360: an unknown or invalid viewer is refused', 'wpcap_forbidden' === c3_code( wpcap_get_customer_tickets( 'kunde.360@example.com', array( 'viewer' => 4299 ) ) ) && 'wpcap_forbidden' === c3_code( wpcap_get_customer_tickets( 'kunde.360@example.com', array( 'viewer' => 'abc' ) ) ) );
$c3_viewer = wpcap_get_customer_tickets( 'kunde.360@example.com', array( 'viewer' => 7, 'limit' => 100 ) );
check( 'C360: viewer = staff member: their scope applies, the current user is restored afterwards', is_array( $c3_viewer ) && 6 === $c3_viewer['total'] && ! in_array( $c3_k_scope, c3_ids( $c3_viewer ), true ) && 1 === get_current_user_id() );
$GLOBALS['wpcap_test_denied_caps'] = array();

// ---------------------------------------------------------------- wpcap_get_member_passes() and REST ?email=
echo "C360: wpcap_get_member_passes() and GET /member-passes?email=\n";
$c3_rule1 = array( array( 'event_id' => $c3_e1, 'ticket_type_id' => 0, 'uses_total' => 0, 'uses_per_day' => 1 ) );
$c3_rule2 = array( array( 'event_id' => $c3_e2, 'ticket_type_id' => 0, 'uses_total' => 0, 'uses_per_day' => 1 ) );
$c3_from = gmdate( 'Y-m-d H:i:s', time() - 86400 );
$c3_until = gmdate( 'Y-m-d H:i:s', time() + 30 * 86400 );
$c3_mp1 = Memberships::issue( 'Kunde.360@Example.com', $c3_from, $c3_until, $c3_rule1 );
$c3_mp2 = Memberships::issue( 'kunde.360@example.com', $c3_from, $c3_until, $c3_rule1 );
$c3_mp3 = Memberships::issue( 'kunde.360@example.com', $c3_from, $c3_until, $c3_rule2 );
$c3_mpx = Memberships::issue( 'jemand-anders@example.com', $c3_from, $c3_until, $c3_rule1 );
check( 'C360 fixture: member passes issued', ! is_wp_error( $c3_mp1 ) && ! is_wp_error( $c3_mp2 ) && ! is_wp_error( $c3_mp3 ) && ! is_wp_error( $c3_mpx ) );
$c3_mps = wpcap_get_member_passes( ' KUNDE.360@example.COM ' );
$c3_mp_ids = is_array( $c3_mps ) ? array_map( static fn( $i ) => $i['pass_id'], $c3_mps['items'] ) : array();
check( 'C360: member passes of the address (case-insensitive, trimmed), newest first, no other address', array( (int) $c3_mp3['pass_id'], (int) $c3_mp2['pass_id'], (int) $c3_mp1['pass_id'] ) === $c3_mp_ids && 3 === $c3_mps['total'] && false === $c3_mps['truncated'] );
check( 'C360: member pass items carry the fields of the REST list plus pending_extension, no code', array() === array_filter( $c3_mps['items'], static fn( $i ) => PassCaptain\Api\Customers::PASS_KEYS !== array_keys( $i ) ) && false === stripos( (string) wp_json_encode( $c3_mps ), 'token' ) && false === strpos( (string) wp_json_encode( $c3_mps ), (string) $c3_mp1['token'] ) && null === $c3_mps['items'][0]['pending_extension'] && 0 === $c3_mps['items'][0]['uses'] && $c3_e2 === $c3_mps['items'][0]['rules'][0]['event_id'] );
$c3_mpcap = wpcap_get_member_passes( 'kunde.360@example.com', array( 'limit' => 2 ) );
check( 'C360: member pass limit and truncation (limit default 50, max 200)', is_array( $c3_mpcap ) && 2 === count( $c3_mpcap['items'] ) && 3 === $c3_mpcap['total'] && true === $c3_mpcap['truncated'] && 50 === PassCaptain\Api\Customers::PASS_LIMIT && 200 === PassCaptain\Api\Customers::PASS_LIMIT_MAX );
check( 'C360: invalid e-mail for member passes: wpcap_invalid_customer', 'wpcap_invalid_customer' === c3_code( wpcap_get_member_passes( 'kein-mail' ) ) && 'wpcap_invalid_customer' === c3_code( wpcap_get_member_passes( '' ) ) );
$GLOBALS['wpcap_test_user_id'] = 7;
$GLOBALS['wpcap_test_denied_caps'] = array( 'manage_options' );
$c3_mpstaff = wpcap_get_member_passes( 'kunde.360@example.com' );
check( 'C360: staff see only member passes whose rules are in their scope (as the REST list)', is_array( $c3_mpstaff ) && 2 === $c3_mpstaff['total'] && ! in_array( (int) $c3_mp3['pass_id'], array_map( static fn( $i ) => $i['pass_id'], $c3_mpstaff['items'] ), true ) );
$GLOBALS['wpcap_test_denied_caps'] = array( 'manage_options', 'wpcap_manage_orders' );
check( 'C360: member passes need wpcap_manage_orders (wpcap_forbidden)', 'wpcap_forbidden' === c3_code( wpcap_get_member_passes( 'kunde.360@example.com' ) ) );
$GLOBALS['wpcap_test_user_id'] = 1;
$GLOBALS['wpcap_test_denied_caps'] = array();

PassCaptain\Rest\Controller::register_routes();
$c3_route = $GLOBALS['wpcap_test_routes']['pass-captain/v1/member-passes'] ?? array();
$c3_get = array_values( array_filter( (array) $c3_route, static fn( $e ) => is_array( $e ) && \WP_REST_Server::READABLE === ( $e['methods'] ?? '' ) ) )[0] ?? array();
check( 'C360: GET /member-passes documents the email parameter (format email, sanitize and validate callbacks)', isset( $c3_get['args']['email'] ) && 'email' === ( $c3_get['args']['email']['format'] ?? '' ) && is_callable( $c3_get['args']['email']['sanitize_callback'] ?? null ) && is_callable( $c3_get['args']['email']['validate_callback'] ?? null ) && '' !== (string) ( $c3_get['args']['email']['description'] ?? '' ) );
check( 'C360: the email parameter is validated and sanitized', true === call_user_func( $c3_get['args']['email']['validate_callback'], ' Kunde.360@Example.com ' ) && is_wp_error( call_user_func( $c3_get['args']['email']['validate_callback'], 'x' ) ) && 'kunde.360@example.com' === call_user_func( $c3_get['args']['email']['sanitize_callback'], ' Kunde.360@Example.com ' ) );
$c3_req = new WP_REST_Request( 'GET' );
$c3_req->set_param( 'email', 'kunde.360@example.com' );
$c3_rest = PassCaptain\Rest\Controller::list_member_passes( $c3_req );
$c3_rest_data = $c3_rest instanceof WP_REST_Response ? $c3_rest->get_data() : array();
check( 'C360: GET /member-passes?email= filters on the server (only that address, all its passes)', 3 === count( $c3_rest_data ) && array() === array_filter( $c3_rest_data, static fn( $r ) => 'kunde.360@example.com' !== strtolower( $r['email'] ) ) && array_keys( $c3_rest_data[0] ) === PassCaptain\Api\Customers::PASS_KEYS );
$c3_req_bad = new WP_REST_Request( 'GET' );
$c3_req_bad->set_param( 'email', 'kaputt' );
check( 'C360: GET /member-passes?email= with an invalid address is a 400', is_wp_error( PassCaptain\Rest\Controller::list_member_passes( $c3_req_bad ) ) );
$c3_req_all = new WP_REST_Request( 'GET' );
$c3_rest_all = PassCaptain\Rest\Controller::list_member_passes( $c3_req_all )->get_data();
check( 'C360: without email the REST list is unchanged (other addresses included, at most 200)', count( $c3_rest_all ) <= 200 && in_array( (int) $c3_mpx['pass_id'], array_map( static fn( $r ) => $r['pass_id'], $c3_rest_all ), true ) );

// ---------------------------------------------------------------- wpcap_extend_member_pass()
echo "C360: wpcap_extend_member_pass()\n";
$c3_pid = (int) $c3_mp1['pass_id'];
$c3_old = Memberships::get( $c3_pid )->valid_until;
$c3_later = gmdate( 'Y-m-d H:i:s', strtotime( $c3_old . ' UTC' ) + 30 * 86400 );
check( 'C360: extending needs a reason', 'wpcap_reason_required' === c3_code( wpcap_extend_member_pass( $c3_pid, $c3_later, array( 'reason' => '  ' ) ) ) && 'wpcap_reason_required' === c3_code( wpcap_extend_member_pass( $c3_pid, $c3_later ) ) );
check( 'C360: invalid or not later dates give wpcap_invalid_date', 'wpcap_invalid_date' === c3_code( wpcap_extend_member_pass( $c3_pid, '2027-02-30', array( 'reason' => 'Kulanz' ) ) ) && 'wpcap_invalid_date' === c3_code( wpcap_extend_member_pass( $c3_pid, 'morgen', array( 'reason' => 'Kulanz' ) ) ) && 'wpcap_invalid_date' === c3_code( wpcap_extend_member_pass( $c3_pid, '2027-01-01 25:00:00', array( 'reason' => 'Kulanz' ) ) ) && 'wpcap_invalid_date' === c3_code( wpcap_extend_member_pass( $c3_pid, $c3_old, array( 'reason' => 'Kulanz' ) ) ) && 'wpcap_invalid_date' === c3_code( wpcap_extend_member_pass( $c3_pid, gmdate( 'Y-m-d', time() - 86400 ), array( 'reason' => 'Kulanz' ) ) ) );
check( 'C360: unknown pass: wpcap_pass_not_found', 'wpcap_pass_not_found' === c3_code( wpcap_extend_member_pass( 99999999, $c3_later, array( 'reason' => 'Kulanz' ) ) ) && 'wpcap_pass_not_found' === c3_code( wpcap_extend_member_pass( 0, $c3_later, array( 'reason' => 'Kulanz' ) ) ) );
$GLOBALS['wpcap_test_actions'] = array();
$c3_fired = array();
add_action( 'wpcap_member_pass_extended', static function ( $id, $until, $ctx ) use ( &$c3_fired ) { $c3_fired[] = array( $id, $until, $ctx ); }, 10, 3 );
$c3_direct = wpcap_extend_member_pass( $c3_pid, $c3_later, array( 'reason' => 'Kulanz nach Ausfall' ) );
$c3_audit = admin_last_audit( 'member_pass_extended' );
check( 'C360: an administrator extends directly: status extended, new end stored', is_array( $c3_direct ) && array( 'pass_id' => $c3_pid, 'valid_until' => $c3_later, 'status' => 'extended' ) === $c3_direct && $c3_later === Memberships::get( $c3_pid )->valid_until );
check( 'C360: audit entry member_pass_extended with old and new end and reason', $c3_audit && $c3_pid === (int) $c3_audit->object_id && false !== strpos( (string) $c3_audit->details, $c3_later ) && false !== strpos( (string) $c3_audit->details, 'Kulanz nach Ausfall' ) && false !== strpos( (string) $c3_audit->details, '"approval":"direct"' ) );
check( 'C360: action wpcap_member_pass_extended fires once with pass, new end and context', 1 === count( $c3_fired ) && $c3_pid === $c3_fired[0][0] && $c3_later === $c3_fired[0][1] && $c3_old === $c3_fired[0][2]['previous_until'] && 'direct' === $c3_fired[0][2]['approval'] && 'Kulanz nach Ausfall' === $c3_fired[0][2]['reason'] );
// Y-m-d: end of that day in the site time zone (like issuing).
$c3_day = gmdate( 'Y-m-d', strtotime( $c3_later . ' UTC' ) + 10 * 86400 );
$c3_dayr = wpcap_extend_member_pass( $c3_pid, $c3_day, array( 'reason' => 'Verlängerung' ) );
check( 'C360: a date Y-m-d means the end of that day (site time zone, stored in UTC)', is_array( $c3_dayr ) && 'extended' === $c3_dayr['status'] && Memberships::normalize_validity( $c3_day, true ) === $c3_dayr['valid_until'] );

// Four-eyes path: staff request, a second person approves or rejects.
$wpdb->insert( "{$p}wpcap_event_staff", array( 'event_id' => $c3_e1, 'user_id' => 8, 'capability' => 'wpcap_approve_comps' ) );
$c3_pid2 = (int) $c3_mp2['pass_id'];
$c3_old2 = Memberships::get( $c3_pid2 )->valid_until;
$c3_new2 = gmdate( 'Y-m-d H:i:s', strtotime( $c3_old2 . ' UTC' ) + 60 * 86400 );
$GLOBALS['wpcap_test_user_id'] = 7;
$GLOBALS['wpcap_test_denied_caps'] = array( 'manage_options' );
$c3_fired = array();
check( 'C360: staff cannot extend a pass outside their scope (wpcap_forbidden)', 'wpcap_forbidden' === c3_code( wpcap_extend_member_pass( (int) $c3_mp3['pass_id'], $c3_new2, array( 'reason' => 'Kulanz' ) ) ) );
$c3_req2 = wpcap_extend_member_pass( $c3_pid2, $c3_new2, array( 'reason' => 'Krankheit' ) );
$c3_row2 = Memberships::get( $c3_pid2 );
check( 'C360: staff without administrator rights only request: pending_approval, the pass keeps its end and stays active', is_array( $c3_req2 ) && array( 'pass_id' => $c3_pid2, 'valid_until' => $c3_new2, 'status' => 'pending_approval' ) === $c3_req2 && $c3_old2 === $c3_row2->valid_until && 'active' === $c3_row2->status && $c3_new2 === $c3_row2->extension_until && 7 === (int) $c3_row2->extension_requested_by && 'Krankheit' === $c3_row2->extension_reason && array() === $c3_fired );
check( 'C360: the request is audited (member_pass_extension_requested)', ( $c3_ar = admin_last_audit( 'member_pass_extension_requested' ) ) && $c3_pid2 === (int) $c3_ar->object_id && 7 === (int) $c3_ar->user_id );
check( 'C360: asking again for the same end changes nothing (unchanged)', array( 'pass_id' => $c3_pid2, 'valid_until' => $c3_new2, 'status' => 'unchanged' ) === wpcap_extend_member_pass( $c3_pid2, $c3_new2, array( 'reason' => 'Krankheit' ) ) );
$c3_mp_pending = wpcap_get_member_passes( 'kunde.360@example.com' );
$c3_pe = array_values( array_filter( $c3_mp_pending['items'], static fn( $i ) => $c3_pid2 === $i['pass_id'] ) )[0]['pending_extension'] ?? null;
check( 'C360: the pending extension is listed with the pass (valid_until, requested_by, requested_at, reason)', is_array( $c3_pe ) && $c3_new2 === $c3_pe['valid_until'] && 7 === $c3_pe['requested_by'] && '' !== $c3_pe['requested_at'] && 'Krankheit' === $c3_pe['reason'] );
check( 'C360: the requester cannot approve the own extension (four-eyes)', 'wpcap_pass_four_eyes' === c3_code( Memberships::approve( $c3_pid2 ) ) );
check( 'C360: the admin list of requested extensions shows it', in_array( $c3_pid2, array_map( static fn( $r ) => (int) $r->pass_id, Memberships::list_passes( '', 200, array( 'extension_pending' => true ) ) ), true ) );
$GLOBALS['wpcap_test_user_id'] = 8;
$GLOBALS['wpcap_test_denied_caps'] = array( 'manage_options', 'wpcap_approve_comps' );
check( 'C360: approving needs wpcap_approve_comps', 'wpcap_pass_forbidden' === c3_code( Memberships::approve( $c3_pid2 ) ) );
$GLOBALS['wpcap_test_denied_caps'] = array( 'manage_options' );
$c3_rq = new WP_REST_Request( 'POST' );
$c3_rq->set_param( 'pass_id', $c3_pid2 );
$c3_ok = PassCaptain\Rest\Controller::approve_member_pass( $c3_rq );
$c3_ok_data = $c3_ok instanceof WP_REST_Response ? $c3_ok->get_data() : null;
check( 'C360: a second person approves via POST /member-passes/{id}/approve: status extended, new end in effect', array( 'pass_id' => $c3_pid2, 'status' => 'extended', 'valid_until' => $c3_new2 ) === $c3_ok_data && $c3_new2 === Memberships::get( $c3_pid2 )->valid_until && null === Memberships::get( $c3_pid2 )->extension_until && 'active' === Memberships::get( $c3_pid2 )->status );
check( 'C360: the approval is audited and fires the action with approval = approval', ( $c3_aa = admin_last_audit( 'member_pass_extension_approved' ) ) && 8 === (int) $c3_aa->user_id && 1 === count( $c3_fired ) && 'approval' === $c3_fired[0][2]['approval'] && 7 === $c3_fired[0][2]['requested_by'] && 8 === $c3_fired[0][2]['approved_by'] && $c3_old2 === $c3_fired[0][2]['previous_until'] );
check( 'C360: an approved extension cannot be approved twice', is_wp_error( Memberships::approve( $c3_pid2 ) ) );
// Reject path, with actor_id instead of switching the current user.
$GLOBALS['wpcap_test_user_id'] = 1;
$c3_new3 = gmdate( 'Y-m-d H:i:s', strtotime( $c3_new2 . ' UTC' ) + 86400 );
$c3_req3 = wpcap_extend_member_pass( $c3_pid2, $c3_new3, array( 'reason' => 'Nochmal', 'actor_id' => 7 ) );
check( 'C360: actor_id runs the extension as that user (request, audit user), the current user is restored', is_array( $c3_req3 ) && 'pending_approval' === $c3_req3['status'] && 7 === (int) Memberships::get( $c3_pid2 )->extension_requested_by && 7 === (int) admin_last_audit( 'member_pass_extension_requested' )->user_id && 1 === get_current_user_id() );
$GLOBALS['wpcap_test_user_caps'][9] = array( 'read' );
check( 'C360: an actor without wpcap_manage_orders is refused', 'wpcap_forbidden' === c3_code( wpcap_extend_member_pass( $c3_pid2, $c3_new3, array( 'reason' => 'x', 'actor_id' => 9 ) ) ) );
$GLOBALS['wpcap_test_user_id'] = 8;
$c3_rj = new WP_REST_Request( 'POST' );
$c3_rj->set_param( 'pass_id', $c3_pid2 );
$c3_rej = PassCaptain\Rest\Controller::reject_member_pass( $c3_rj );
check( 'C360: POST /member-passes/{id}/reject drops the pending extension; the pass keeps its end and stays active', $c3_rej instanceof WP_REST_Response && array( 'status' => 'rejected' ) === $c3_rej->get_data() && $c3_new2 === Memberships::get( $c3_pid2 )->valid_until && null === Memberships::get( $c3_pid2 )->extension_until && 'active' === Memberships::get( $c3_pid2 )->status && admin_last_audit( 'member_pass_extension_rejected' ) );
// Administrator extension replaces a pending request.
$GLOBALS['wpcap_test_user_id'] = 7;
wpcap_extend_member_pass( $c3_pid2, $c3_new3, array( 'reason' => 'Antrag' ) );
$GLOBALS['wpcap_test_user_id'] = 1;
$GLOBALS['wpcap_test_denied_caps'] = array();
$c3_new4 = gmdate( 'Y-m-d H:i:s', strtotime( $c3_new3 . ' UTC' ) + 86400 );
$c3_adm = wpcap_extend_member_pass( $c3_pid2, $c3_new4, array( 'reason' => 'Direkt' ) );
check( 'C360: an administrator extension replaces a pending request', is_array( $c3_adm ) && 'extended' === $c3_adm['status'] && $c3_new4 === Memberships::get( $c3_pid2 )->valid_until && null === Memberships::get( $c3_pid2 )->extension_until && false !== strpos( (string) admin_last_audit( 'member_pass_extended' )->details, 'replaced_request' ) );
// Not extendable: revoked, pending (not yet issued).
Memberships::revoke( $c3_pid );
check( 'C360: a revoked pass is not extendable (wpcap_pass_not_extendable, 409)', 'wpcap_pass_not_extendable' === c3_code( $c3_rv = wpcap_extend_member_pass( $c3_pid, gmdate( 'Y-m-d', time() + 400 * 86400 ), array( 'reason' => 'x' ) ) ) && 409 === $c3_rv->get_error_data()['status'] );
$GLOBALS['wpcap_test_user_id'] = 7;
$GLOBALS['wpcap_test_denied_caps'] = array( 'manage_options' );
$c3_pending_pass = Memberships::issue( 'kunde.360@example.com', $c3_from, $c3_until, $c3_rule1 );
check( 'C360: a requested (not yet issued) pass is not extendable', 'pending' === ( $c3_pending_pass['status'] ?? '' ) && 'wpcap_pass_not_extendable' === c3_code( wpcap_extend_member_pass( (int) $c3_pending_pass['pass_id'], gmdate( 'Y-m-d', time() + 400 * 86400 ), array( 'reason' => 'x' ) ) ) );
// The approval of the pending pass itself is unchanged (issue path, not the extension path).
$GLOBALS['wpcap_test_user_id'] = 8;
$c3_issue_ok = Memberships::approve( (int) $c3_pending_pass['pass_id'] );
check( 'C360: approving a requested pass still issues it (status active, code)', is_array( $c3_issue_ok ) && 'active' === $c3_issue_ok['status'] && ! empty( $c3_issue_ok['token'] ) );
check( 'C360: schema 3.18.10 has the extension columns', Memberships::extension_ready() && version_compare( PassCaptain\Installer::DB_VERSION, '3.18.10', '>=' ) );
check( 'C360: public functions registered with contract 1.23.0', '1.23.0' === ( PassCaptain\PublicApi::FUNCTIONS['wpcap_get_customer_tickets'] ?? '' ) && '1.23.0' === ( PassCaptain\PublicApi::FUNCTIONS['wpcap_get_member_passes'] ?? '' ) && '1.23.0' === ( PassCaptain\PublicApi::FUNCTIONS['wpcap_extend_member_pass'] ?? '' ) );
$c3_hooks = (string) file_get_contents( WPCAP_PATH . 'docs/HOOKS.md' );
check( 'C360: docs/HOOKS.md documents wpcap_member_pass_extended', false !== strpos( $c3_hooks, '`wpcap_member_pass_extended`' ) );

// ---------------------------------------------------------------- Cleanup
$wpdb->query( $wpdb->prepare( "DELETE FROM {$p}wpcap_event_staff WHERE event_id=%d AND user_id IN (7,8)", $c3_e1 ) );
unset( $GLOBALS['wpcap_test_hooks']['wpcap_member_pass_extended'] );
$GLOBALS['wpcap_test_user_id'] = $c3_before['user'];
$GLOBALS['wpcap_test_denied_caps'] = $c3_before['denied'];
if ( null === $c3_before['caps'] ) { unset( $GLOBALS['wpcap_test_user_caps'] ); } else { $GLOBALS['wpcap_test_user_caps'] = $c3_before['caps']; }
$GLOBALS['wpcap_test_users'] = $c3_before['users'];
$GLOBALS['wpcap_test_deleted_users'] = $c3_before['deleted'];
