<?php
/**
 * Review round 01.12.2026, follow-ups:
 * R3-01: the service waitlist confirmation deadline is shown in the resource's time zone with the
 *        site/document format and the zone named (like the offer mail and the event waitlist).
 * R3-06: no fixed "d.m.Y" formats in the listed places; Reports\Scope::local() defaults to the
 *        document format (document setting, else WordPress date_format/time_format, else d.m.Y H:i).
 * R3-07: the WooCommerce order note shows the amount through Money::format().
 * R3-08: "aktiv bis %s" / "gültig bis %s" as whole sentences with a placeholder.
 * R3-09: ServiceBookings::rebook_options() and ServiceBookingFlow::supplement_options() without N+1
 *        queries – old-vs-new comparison and a query budget.
 * R3-10: WalletPasses\Service::issue() with a provider that returns no serial number: no PHP warning,
 *        no pass row with an empty serial, the failure is logged.
 * Self-contained (WPCAP_TEST_ONLY='^zz_r3_followups$').
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

use PassCaptain\Clock;
use PassCaptain\Frontend\Format;
use PassCaptain\Reports\Scope;
use PassCaptain\ServiceBookingFlow;
use PassCaptain\ServiceBookings;
use PassCaptain\ServiceResources;
use PassCaptain\ServiceWaitlist;
use PassCaptain\WalletPasses\Service as WalletService;
use PassCaptain\WalletPasses\Store as WalletStore;

require_once dirname( __DIR__ ) . '/lib/fixtures_shared.php';
global $wpdb;
$p = $wpdb->prefix;
$r3f_saved_user = $GLOBALS['wpcap_test_user_id'] ?? null;
$GLOBALS['wpcap_test_user_id'] = 1;
$GLOBALS['wpcap_test_denied_caps'] = array();
$r3f_root = WPCAP_PATH;
$r3f_src = static function ( $file ) use ( $r3f_root ) { return (string) file_get_contents( $r3f_root . 'src/' . $file ); };
// Services module only (not svc_setup(): zzzz_services_a_rules.php registers ServiceBookingFlow itself).
wpcap_test_ensure_registered( PassCaptain\Modules\Services::class );
$r3f_settings = array( 'refund_approval_threshold' => PassCaptain\Settings::get( 'refund_approval_threshold' ), 'require_terms' => PassCaptain\Settings::get( 'require_terms' ) );
PassCaptain\Settings::update( array( 'refund_approval_threshold' => 0, 'require_terms' => 0 ) );

/* ================================================================== R3-01 */
echo "R3-01: service waitlist confirmation deadline in the resource time zone\n";
// The test bootstrap switches the confirmation off for other modules (filter wpcap_waitlist_double_opt_in).
$r3f_doi_filter = $GLOBALS['wpcap_test_filters']['wpcap_waitlist_double_opt_in'] ?? null;
unset( $GLOBALS['wpcap_test_filters']['wpcap_waitlist_double_opt_in'] );
list( $r3f_wl_event ) = svc_event();
$r3f_wl_res = svc_resource( $r3f_wl_event, array( 'capacity' => 1, 'timezone' => 'America/New_York' ) );
$r3f_wl_slot = svc_slot( $r3f_wl_res, 80, 60, 1 );
$r3f_holder = svc_book( $r3f_wl_slot, 'r3f-holder@svc.test' );
ServiceBookings::confirm_free( $r3f_holder['booking_id'], $r3f_holder['manage_token'] );
svc_reset_limits();
$r3f_mails = count( $GLOBALS['wpcap_test_mails'] );
$r3f_before = Clock::now();
$r3f_join = ServiceWaitlist::join( $r3f_wl_slot, 'r3f-wait@svc.test' );
$r3f_mail = svc_mails_to( 'r3f-wait@svc.test', $r3f_mails );
$r3f_body = (string) ( $r3f_mail[0]['body'] ?? '' );
$r3f_expected = array();
foreach ( array( 0, 1, 2 ) as $r3f_skew ) { $r3f_expected[] = Format::deadline( $r3f_before + $r3f_skew + PassCaptain\Waitlists::CONFIRM_HOURS * HOUR_IN_SECONDS, 'America/New_York' ); }
$r3f_found = false;
foreach ( $r3f_expected as $r3f_text ) { $r3f_found = $r3f_found || false !== strpos( $r3f_body, $r3f_text ); }
check( 'R3-01: the confirmation mail names the deadline in the resource zone with the site format', ! is_wp_error( $r3f_join ) && 1 === count( $r3f_mail ) && $r3f_found && false !== strpos( $r3f_body, '(America/New_York)' ) );
check( 'R3-01: no fixed d.m.Y H:i T format left in ServiceWaitlist', false === strpos( $r3f_src( 'ServiceWaitlist.php' ), "'d.m.Y H:i T'" ) && false !== strpos( $r3f_src( 'ServiceWaitlist.php' ), "'confirm_expires' => Frontend\\Format::deadline(" ) );
if ( null !== $r3f_doi_filter ) { $GLOBALS['wpcap_test_filters']['wpcap_waitlist_double_opt_in'] = $r3f_doi_filter; }

/* ================================================================== R3-06 */
echo "R3-06: site/document date formats instead of fixed d.m.Y\n";
$r3f_utc = '2026-12-24 19:05:00';
check( 'R3-06: Scope::local() without a format keeps d.m.Y H:i when nothing is configured', '24.12.2026 20:05' === Scope::local( $r3f_utc, 'Europe/Vienna' ) && '' === Scope::local( '', 'UTC' ) && '' === Scope::local( 'kein Datum', 'UTC' ) );
check( 'R3-06: an explicit format is still honoured', '2026-12-24' === Scope::local( $r3f_utc, 'Europe/Vienna', 'Y-m-d' ) && '20:05' === Scope::local( $r3f_utc, 'Europe/Vienna', 'H:i' ) );
$r3f_df = $GLOBALS['wpcap_test_options']['date_format'] ?? null;
$r3f_tf = $GLOBALS['wpcap_test_options']['time_format'] ?? null;
$GLOBALS['wpcap_test_options']['date_format'] = 'Y/m/d';
$GLOBALS['wpcap_test_options']['time_format'] = 'g:i A';
check( 'R3-06: without a document format the default follows the WordPress date/time format', '2026/12/24 8:05 PM' === Scope::local( $r3f_utc, 'Europe/Vienna' ) );
$r3f_doc = PassCaptain\Settings::get( 'document_date_format', '' );
$r3f_doct = PassCaptain\Settings::get( 'document_time_format', '' );
PassCaptain\Settings::update( array( 'document_date_format' => 'd.m.y', 'document_time_format' => 'H.i' ) );
check( 'R3-06: a configured document format keeps precedence (upgrade safety)', '24.12.26 20.05' === Scope::local( $r3f_utc, 'Europe/Vienna' ) );
PassCaptain\Settings::update( array( 'document_date_format' => (string) $r3f_doc, 'document_time_format' => (string) $r3f_doct ) );
foreach ( array( 'date_format' => $r3f_df, 'time_format' => $r3f_tf ) as $r3f_k => $r3f_v ) {
	if ( null === $r3f_v ) { unset( $GLOBALS['wpcap_test_options'][ $r3f_k ] ); } else { $GLOBALS['wpcap_test_options'][ $r3f_k ] = $r3f_v; }
}
$r3f_fixed = array();
foreach ( array( 'Integrations/WooCommerce/ServiceSlots.php', 'Partners/AdminPage.php', 'Admin/ChangeHistory.php', 'Series/Generator.php', 'Admin/Menu.php', 'Admin/TaxPage.php', 'Modules/Sms.php', 'Operations/Queues.php', 'WalletPasses/AdminPage.php', 'Printing/Page.php' ) as $r3f_file ) {
	if ( preg_match( "/'d\\.m\\.Y/", $r3f_src( $r3f_file ) ) ) { $r3f_fixed[] = $r3f_file; }
}
check( 'R3-06: the listed places use no fixed d.m.Y format any more' . ( $r3f_fixed ? ' (' . implode( ', ', $r3f_fixed ) . ')' : '' ), array() === $r3f_fixed && false === strpos( $r3f_src( 'Reports/Scope.php' ), "\$format = 'd.m.Y H:i'" ) );

/* ================================================================== R3-07 / R3-08 */
echo "R3-07/R3-08: order note amount and whole sentences\n";
$r3f_wc = $r3f_src( 'Integrations/WooCommerce/ServiceSlots.php' );
check( 'R3-07: the WooCommerce order note amount uses Money::format()', false !== strpos( $r3f_wc, '$money    = \\PassCaptain\\Money::format( $amount, (string) $wc->get_currency() );' ) && false === strpos( $r3f_wc, "', ', '.' ) . ' ' . \$wc->get_currency()" ) );
check( 'R3-07: Money::format() gives the localised amount with the currency code', '1.234,50 EUR' === PassCaptain\Money::format( 123450, 'EUR' ) && '1.500 JPY' === PassCaptain\Money::format( 1500, 'JPY' ) );
check( 'R3-08: "aktiv bis" and "gültig bis" are sentences with a placeholder, not concatenated', false !== strpos( $r3f_src( 'Admin/DevicesPage.php' ), "__( 'aktiv bis %s', 'pass-captain' )" ) && false === strpos( $r3f_src( 'Admin/DevicesPage.php' ), "__( 'aktiv bis', 'pass-captain' ) . ' '" ) && false !== strpos( $r3f_src( 'Partners/AdminPage.php' ), "__( 'gültig bis %s', 'pass-captain' )" ) && false === strpos( $r3f_src( 'Partners/AdminPage.php' ), "__( 'gültig bis', 'pass-captain' ) . ' '" ) );

/* ================================================================== R3-09 */
echo "R3-09: rebook and supplement options without N+1 queries\n";

/** ServiceBookings::rebook_options() before R3-09 (per-slot reads). */
function r3f_old_core_rebook( $booking, $limit = 50, $supplements = true ) {
	global $wpdb;
	$slot = ServiceResources::slot( (int) $booking->slot_id );
	if ( ! $slot ) { return array(); }
	$resource = ServiceResources::resource( (int) $slot->resource_id );
	$policy = ServiceResources::rules( $resource )['price_policy'];
	$old_unit = (int) $booking->quantity ? intdiv( (int) $booking->amount_minor, (int) $booking->quantity ) : 0;
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT s.*,r.name AS resource_name,r.ticket_type_id,r.timezone,r.event_id FROM %i s INNER JOIN %i r ON r.resource_id=s.resource_id WHERE r.event_id=%d AND r.status='active' AND s.status='open' AND s.starts_at>%s AND s.slot_id<>%d ORDER BY s.starts_at LIMIT 300", $wpdb->prefix . 'wpcap_service_slots', $wpdb->prefix . 'wpcap_resources', (int) $resource->event_id, Clock::mysql(), (int) $slot->slot_id ) );
	$out = array();
	foreach ( (array) $rows as $row ) {
		$target = ServiceResources::resource( (int) $row->resource_id );
		list( $unit ) = ServiceResources::price_of( $target );
		if ( (int) $target->ticket_type_id === (int) $resource->ticket_type_id ) { $unit = $old_unit; }
		if ( $unit !== $old_unit && 'same_price' === $policy ) { continue; }
		$possible = (int) $booking->order_id && ! (int) $booking->pass_use_id && ! (int) $booking->supplement_for && ! (int) $booking->origin_order_id && $target && (int) $target->ticket_type_id && '' !== (string) $booking->currency;
		if ( $unit > $old_unit && ( ! $supplements || ! $possible ) ) { continue; }
		$row->supplement_minor = max( 0, ( $unit - $old_unit ) * (int) $booking->quantity );
		$free = (int) $row->capacity - ServiceResources::booked_quantity( (int) $row->slot_id ) - ServiceWaitlist::held_quantity( (int) $row->slot_id );
		if ( $free < (int) $booking->quantity ) { continue; }
		$row->free = $free;
		$row->unit_minor = $unit;
		$out[] = $row;
		if ( count( $out ) >= $limit ) { break; }
	}
	return $out;
}

/** ServiceBookingFlow::supplement_options() before R3-09 (bookable_slot/rule_error/blocking_slot per slot). */
function r3f_old_supplement( $booking ) {
	if ( ! ServiceBookings::flow_ready() || ! (int) $booking->order_id || ! in_array( (string) $booking->status, ServiceBookings::REBOOKABLE, true ) ) { return array(); }
	if ( ServiceBookings::open_supplement( (int) $booking->booking_id ) || ! PassCaptain\Payments\Registry::enabled( (string) $booking->currency ) ) { return array(); }
	$public = array();
	foreach ( ServiceBookings::public_slots( (int) $booking->event_id ) as $slot ) { $public[ (int) $slot['slot_id'] ] = $slot; }
	$out = array();
	foreach ( r3f_old_core_rebook( $booking ) as $row ) {
		$supplement = (int) ( $row->supplement_minor ?? 0 );
		$slot = $public[ (int) $row->slot_id ] ?? null;
		if ( $supplement <= 0 || ! $slot || (int) $slot['available'] < (int) $booking->quantity ) { continue; }
		$bookable = ServiceBookings::bookable_slot( (int) $row->slot_id );
		if ( ! $bookable || ServiceBookings::rule_error( $bookable, (string) $booking->customer_email, (int) $booking->booking_id, (int) $booking->quantity ) || ServiceBookings::blocking_slot( $bookable, (int) $booking->booking_id ) ) { continue; }
		$out[] = array( 'slot_id' => (int) $row->slot_id, 'resource_name' => (string) $slot['resource_name'], 'starts_at' => (string) $slot['starts_at'], 'ends_at' => (string) $slot['ends_at'], 'available' => min( (int) $slot['available'], (int) $row->free ), 'supplement_minor' => $supplement, 'currency' => (string) $booking->currency );
	}
	return $out;
}
function r3f_count( callable $fn ) {
	global $wpdb;
	$before = $wpdb->num_queries;
	$out = $fn();
	return array( $wpdb->num_queries - $before, $out );
}
function r3f_ids( array $rows ) { return array_map( static function ( $r ) { return (int) ( is_array( $r ) ? $r['slot_id'] : $r->slot_id ); }, $rows ); }

svc_supp_gateway();
$r3f_providers = PassCaptain\Settings::get( 'enabled_providers' );
PassCaptain\Settings::update( array( 'enabled_providers' => array( 'manual', 'svc_supp' ) ) );
list( $r3f_event, $r3f_type ) = svc_event( 3000 );
$r3f_occ = (int) $wpdb->get_var( "SELECT occurrence_id FROM {$p}wpcap_ticket_types WHERE ticket_type_id=$r3f_type" );
$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $r3f_occ, 'name' => 'Premium R3', 'price_minor' => 5000, 'currency' => 'EUR', 'capacity' => 500, 'max_per_order' => 10, 'status' => 'active' ) );
$r3f_dear_type = (int) $wpdb->insert_id;
$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $r3f_occ, 'name' => 'Luxus R3', 'price_minor' => 8000, 'currency' => 'EUR', 'capacity' => 500, 'max_per_order' => 10, 'status' => 'active' ) );
$r3f_lux_type = (int) $wpdb->insert_id;
$r3f_res = svc_resource( $r3f_event, array( 'ticket_type_id' => $r3f_type, 'capacity' => 4, 'rules' => array( 'price_policy' => 'refund_difference' ) ) );
$r3f_dear = svc_resource( $r3f_event, array( 'ticket_type_id' => $r3f_dear_type, 'capacity' => 4 ) );
$r3f_lux = svc_resource( $r3f_event, array( 'ticket_type_id' => $r3f_lux_type, 'capacity' => 4, 'buffer_after' => 30 ) );
$r3f_src_slot = svc_slot( $r3f_res, 200 );
$r3f_all = array();
for ( $i = 0; $i < 30; $i++ ) {
	$r3f_all['same'][ $i ] = svc_slot( $r3f_res, 210 + $i * 3 );
	$r3f_all['dear'][ $i ] = svc_slot( $r3f_dear, 211 + $i * 3, 60, 0 === $i % 5 ? 1 : 4 ); // every fifth too small for 2 places
	$r3f_all['lux'][ $i ] = svc_slot( $r3f_lux, 212 + $i * 3 );
}
// Booked places, an open waitlist offer and an overlap block (lux buffer) vary the result.
svc_book( $r3f_all['dear'][1], 'r3f-other1@svc.test', 3, array( 'actor' => 'admin', 'status' => 'confirmed' ) ); // 1 left: too few
svc_book( $r3f_all['lux'][2], 'r3f-other2@svc.test', 1, array( 'actor' => 'admin', 'status' => 'confirmed' ) );
$r3f_overlap = svc_slot( $r3f_lux, 212 + 2 * 3 + 0.5 ); // inside the buffer of the booked lux slot 2
$wpdb->insert( "{$p}wpcap_service_waitlist", array( 'slot_id' => $r3f_all['dear'][3], 'email' => 'r3f-offer@svc.test', 'email_hash' => hash( 'sha256', 'r3f-offer@svc.test' ), 'quantity' => 3, 'position' => 1, 'status' => 'offered', 'offer_token_hash' => '', 'offer_expires_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ), 'manage_token_hash' => '', 'booking_id' => 0, 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ) );
list( $r3f_bid ) = svc_paid( $r3f_src_slot, $r3f_type, 'r3f-kunde@svc.test', 2 );
$r3f_booking = ServiceBookings::booking( $r3f_bid );
check( 'R3-09 setup: paid booking with 2 places and 91 target slots', $r3f_booking && 2 === (int) $r3f_booking->quantity && (int) $r3f_booking->order_id > 0 && 'EUR' === (string) $r3f_booking->currency );

$r3f_core_old = r3f_old_core_rebook( $r3f_booking );
list( $r3f_q_core, $r3f_core_new ) = r3f_count( static function () use ( $r3f_booking ) { return ServiceBookings::rebook_options( $r3f_booking ); } );
list( $r3f_q_core_old ) = r3f_count( static function () use ( $r3f_booking ) { return r3f_old_core_rebook( $r3f_booking ); } );
check( 'R3-09: ServiceBookings::rebook_options() equals the old result (rows, order, free places, supplement)', $r3f_core_old == $r3f_core_new && 50 === count( $r3f_core_new ) && ! in_array( $r3f_all['dear'][0], r3f_ids( $r3f_core_new ), true ) && ! in_array( $r3f_all['dear'][1], r3f_ids( $r3f_core_new ), true ) && ! in_array( $r3f_all['dear'][3], r3f_ids( $r3f_core_new ), true ) );
check( "R3-09: ServiceBookings::rebook_options() within a fixed query budget ($r3f_q_core queries, before $r3f_q_core_old)", $r3f_q_core <= 10 && $r3f_q_core_old > 100 );
$r3f_core_ns_old = r3f_old_core_rebook( $r3f_booking, 300, false );
check( 'R3-09: without supplements and with a high limit both implementations agree too', $r3f_core_ns_old == ServiceBookings::rebook_options( $r3f_booking, 300, false ) && count( $r3f_core_ns_old ) > 0 );

wpcap_test_reset_transients();
$r3f_supp_old = r3f_old_supplement( $r3f_booking );
list( $r3f_q_supp, $r3f_supp_new ) = r3f_count( static function () use ( $r3f_booking ) { return ServiceBookingFlow::supplement_options( $r3f_booking ); } );
list( $r3f_q_supp_old ) = r3f_count( static function () use ( $r3f_booking ) { return r3f_old_supplement( $r3f_booking ); } );
$r3f_supp_ids = r3f_ids( $r3f_supp_new );
check( 'R3-09: supplement_options() equals the old result (blocked, full and too small slots left out)', $r3f_supp_old === $r3f_supp_new && count( $r3f_supp_new ) > 10 && ! in_array( $r3f_overlap, $r3f_supp_ids, true ) && ! in_array( $r3f_all['dear'][1], $r3f_supp_ids, true ) && in_array( $r3f_all['lux'][1], $r3f_supp_ids, true ) );
check( "R3-09: supplement_options() within a fixed query budget ($r3f_q_supp queries, before $r3f_q_supp_old)", $r3f_q_supp <= 25 && $r3f_q_supp_old > 100 );
$r3f_held = ServiceWaitlist::held_map( array( $r3f_all['dear'][3], $r3f_all['dear'][4] ) );
check( 'R3-09: held_map() equals held_quantity() per slot', 3 === ( $r3f_held[ $r3f_all['dear'][3] ] ?? 0 ) && ! isset( $r3f_held[ $r3f_all['dear'][4] ] ) && 3 === ServiceWaitlist::held_quantity( $r3f_all['dear'][3] ) && array() === ServiceWaitlist::held_map( array() ) );
PassCaptain\Settings::update( array( 'enabled_providers' => $r3f_providers ) );
$wpdb->query( $wpdb->prepare( "UPDATE {$p}wpcap_events SET status='draft' WHERE event_id=%d", $r3f_event ) );

/* ================================================================== R3-10 */
echo "R3-10: wallet issue() with a provider without serial number\n";
final class R3f_Empty_Wallet implements \PassCaptain\Wallet\ProviderInterface {
	public function create_pass( array $ticket ) { return array(); }
	public function update_pass( array $ticket, array $provider_pass ) { return array(); }
	public function revoke_pass( array $provider_pass ) { return array(); }
}
$r3f_fake = new R3f_Empty_Wallet();
$r3f_filter = static function ( $provider, $key ) use ( $r3f_fake ) { return in_array( $key, array( 'apple', 'google' ), true ) ? $r3f_fake : $provider; };
add_filter( 'wp_pass_captain_wallet_provider_v1', $r3f_filter, 1, 2 );
$r3f_wtype = make_type( 10, 10, 0 );
wpcap_test_reset_transients();
$r3f_order = PassCaptain\Orders::create( array( 'email' => 'r3f-wallet@example.com', 'items' => array( array( 'ticket_type_id' => $r3f_wtype, 'quantity' => 1 ) ), 'idempotency_key' => 'r3f-w-' . uniqid() ) );
$r3f_tid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ticket_id FROM {$p}wpcap_tickets WHERE order_id=%d", (int) ( $r3f_order['order_id'] ?? 0 ) ) );
$wpdb->query( "DELETE FROM {$p}wpcap_wallet_passes WHERE ticket_id=$r3f_tid" );
$r3f_warnings = array();
set_error_handler( static function ( $no, $msg ) use ( &$r3f_warnings ) { $r3f_warnings[] = $msg; return true; }, E_WARNING | E_NOTICE | E_USER_WARNING | E_DEPRECATED );
$r3f_issued = WalletService::issue( $r3f_tid, bin2hex( random_bytes( 32 ) ) );
restore_error_handler();
remove_filter( 'wp_pass_captain_wallet_provider_v1', $r3f_filter, 1 );
$r3f_log = (array) get_option( WalletService::LOG_OPTION, array() );
$r3f_last = end( $r3f_log );
check( 'R3-10: issue() with a provider that returns no serial number raises no PHP warning' . ( $r3f_warnings ? ' (' . implode( ' | ', $r3f_warnings ) . ')' : '' ), $r3f_tid > 0 && array() === $r3f_warnings );
check( 'R3-10: no pass row with an empty serial; the failure is logged', array() === $r3f_issued && array() === (array) WalletStore::passes( $r3f_tid ) && is_array( $r3f_last ) && 'issue_failed' === ( $r3f_last['code'] ?? '' ) && false !== strpos( (string) ( $r3f_last['message'] ?? '' ), 'serial' ) );

PassCaptain\Settings::update( $r3f_settings );
if ( null === $r3f_saved_user ) { unset( $GLOBALS['wpcap_test_user_id'] ); } else { $GLOBALS['wpcap_test_user_id'] = $r3f_saved_user; }
