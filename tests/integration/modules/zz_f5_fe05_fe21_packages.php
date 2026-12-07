<?php
/**
 * PASS-FE-05, PASS-FE-21 and the package follow-ups (technical rest, 07.12.2026):
 * - packages: attendee data belongs to the ticket components (checkout card data, WooCommerce attendee step);
 *   an attendee entry for the package type itself is refused (also through wpcap_create_order(), finding of the
 *   Pro team), never silently dropped; seat pools of passes, allocations (holds) and series pools no longer count
 *   package lines and add-on products; the box office marks packages and add-on products;
 * - PASS-FE-05: staff printing (badges, batch tickets) follows the rights per participant field;
 * - PASS-FE-21: transfer, assignment and exchange mails carry the date as .ics; an exchange to another date
 *   withdraws the old date (METHOD:CANCEL, only with an organizer address) when nobody in the order attends it.
 * Included from run.php.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

use PassCaptain\CapacityCounters;
use PassCaptain\Orders;
use PassCaptain\Sales\Packages;
use PassCaptain\Settings;

require_once WPCAP_PATH . 'src/functions.php';

echo "F5: packages (attendees, pools, box office), PASS-FE-05 print rights, PASS-FE-21 calendar files\n";
global $wpdb;
$p = $wpdb->prefix;
$f5_saved = Settings::all();
Settings::update( array( 'refund_approval_threshold' => 0, 'auto_invoice' => 0, 'service_fee_ticket_minor' => 0, 'service_fee_order_minor' => 0, 'require_terms' => 0, 'manual_instructions' => '' ) );
$GLOBALS['wpcap_test_denied_caps'] = array();
$GLOBALS['wpcap_test_user_id'] = 1;

/** Saturday + Sunday day tickets, parking add-on, package "Wochenende" (Sa + So + parking); Saturday has a required field "diet". */
function f5_setup( $sat_seats = 0 ) {
	global $wpdb;
	$p = $wpdb->prefix;
	$sat = make_type( 0, 10, 2500, $sat_seats );
	$occ_sat = (int) $wpdb->get_var( $wpdb->prepare( "SELECT occurrence_id FROM {$p}wpcap_ticket_types WHERE ticket_type_id=%d", $sat ) );
	$event = (int) $wpdb->get_var( $wpdb->prepare( "SELECT event_id FROM {$p}wpcap_occurrences WHERE occurrence_id=%d", $occ_sat ) );
	$wpdb->update( "{$p}wpcap_ticket_types", array( 'name' => 'Tagesticket Samstag', 'attendee_name' => 'required' ), array( 'ticket_type_id' => $sat ) );
	$wpdb->insert( "{$p}wpcap_participant_fields", array( 'ticket_type_id' => $sat, 'field_key' => 'diet', 'label' => 'Ernährung', 'field_type' => 'text', 'required' => 1, 'position' => 1 ) );
	$wpdb->insert( "{$p}wpcap_occurrences", array( 'event_id' => $event, 'starts_at' => gmdate( 'Y-m-d H:i:s', time() + 8 * 86400 ), 'timezone' => 'Europe/Vienna', 'location' => 'Wien', 'capacity' => 0, 'status' => 'scheduled' ) );
	$occ_sun = (int) $wpdb->insert_id;
	$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $occ_sun, 'name' => 'Tagesticket Sonntag', 'price_minor' => 3000, 'currency' => 'EUR', 'capacity' => 0, 'max_per_order' => 10, 'status' => 'active', 'attendee_name' => 'off' ) );
	$sun = (int) $wpdb->insert_id;
	$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $occ_sat, 'name' => 'Parkplatz', 'price_minor' => 1000, 'currency' => 'EUR', 'capacity' => 0, 'max_per_order' => 10, 'status' => 'active', 'kind' => 'addon', 'attendee_name' => 'off' ) );
	$parking = (int) $wpdb->insert_id;
	$wpdb->insert( "{$p}wpcap_ticket_types", array( 'occurrence_id' => $occ_sat, 'name' => 'Wochenende', 'price_minor' => 5000, 'currency' => 'EUR', 'capacity' => 0, 'max_per_order' => 4, 'status' => 'active', 'kind' => 'package', 'attendee_name' => 'off', 'components' => Packages::encode( array( $sat => 1, $sun => 1, $parking => 1 ) ) ) );
	return array( 'sat' => $sat, 'sun' => $sun, 'parking' => $parking, 'package' => (int) $wpdb->insert_id, 'occ_sat' => $occ_sat, 'occ_sun' => $occ_sun, 'event' => $event );
}
function f5_order( array $items, array $attendees = array(), $pay = true ) {
	wpcap_test_reset_transients();
	$lines = array();
	foreach ( $items as $type => $qty ) { $lines[] = array( 'ticket_type_id' => $type, 'quantity' => $qty ); }
	$order = Orders::create( array( 'email' => 'f5-' . uniqid() . '@example.com', 'items' => $lines, 'attendees' => $attendees, 'idempotency_key' => 'f5-' . wp_generate_uuid4() ) );
	if ( $pay && is_array( $order ) && 'pending' === $order['payment_status'] ) { Orders::confirm_manual_payment( (int) $order['order_id'] ); }
	return $order;
}
function f5_ticket_of( $order_id, $type_id ) {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT ticket_id FROM {$wpdb->prefix}wpcap_tickets WHERE order_id=%d AND ticket_type_id=%d ORDER BY ticket_id LIMIT 1", (int) $order_id, (int) $type_id ) );
}
function f5_ics_files( array $mail ) {
	return array_filter( (array) ( $mail['files'] ?? array() ), static fn( $name ) => '.ics' === substr( (string) $name, -4 ), ARRAY_FILTER_USE_KEY );
}

// ---------------------------------------------------------------- Packages: attendees
$f = f5_setup();
$f5_orders_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_orders" );
$f5_bad = f5_order( array( $f['package'] => 1 ), array( array( 'ticket_type_id' => $f['package'], 'name' => 'Paul Paket' ) ), false );
$f5_bad_data = is_wp_error( $f5_bad ) ? (array) $f5_bad->get_error_data() : array();
check( 'f5 package attendee: an entry with data for the package type itself is refused (attendees_invalid, reason package_attendee, 400)', is_wp_error( $f5_bad ) && 'wpcap_attendees_invalid' === $f5_bad->get_error_code() && 'package_attendee' === ( $f5_bad_data['reason'] ?? '' ) && 400 === (int) ( $f5_bad_data['status'] ?? 0 ) );
check( 'f5 package attendee: the refusal names the entry (index 0, ticket_type_id = package, position 0); no order is created', 0 === ( $f5_bad_data['index'] ?? -1 ) && $f['package'] === ( $f5_bad_data['ticket_type_id'] ?? 0 ) && 0 === ( $f5_bad_data['position'] ?? -1 ) && $f5_orders_before === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_orders" ) );
$f5_bad2 = f5_order( array( $f['package'] => 2 ), array( array( 'ticket_type_id' => $f['package'] ), array( 'ticket_type_id' => $f['package'], 'answers' => array( 'diet' => 'vegan' ) ) ), false );
check( 'f5 package attendee: answers alone count as data; the second entry of the package is named (index 1, position 1)', is_wp_error( $f5_bad2 ) && 1 === ( $f5_bad2->get_error_data()['index'] ?? -1 ) && 1 === ( $f5_bad2->get_error_data()['position'] ?? -1 ) );
$f5_empty = f5_order( array( $f['package'] => 1 ), array( array( 'ticket_type_id' => $f['package'], 'name' => '', 'email' => '', 'answers' => array() ) ) );
check( 'f5 package attendee: an empty placeholder entry for the package loses nothing and stays accepted', is_array( $f5_empty ) && 'paid' === Orders::get( (int) $f5_empty['order_id'] )->payment_status );
check( 'f5 package attendee: without entries the package is sold as before (component data later in the portal)', is_array( f5_order( array( $f['package'] => 1 ) ) ) );
$f5_ok = f5_order( array( $f['package'] => 1 ), array( array( 'ticket_type_id' => $f['sat'], 'name' => 'Alex Muster', 'answers' => array( 'diet' => 'vegan' ) ), array( 'ticket_type_id' => $f['sun'], 'email' => 'sonntag@example.com' ) ) );
$f5_ok_sat = is_array( $f5_ok ) ? f5_ticket_of( (int) $f5_ok['order_id'], $f['sat'] ) : 0;
$f5_ok_sun = is_array( $f5_ok ) ? f5_ticket_of( (int) $f5_ok['order_id'], $f['sun'] ) : 0;
check( 'f5 package attendee: entries per component type are stored on the component tickets (name, answer, e-mail)', $f5_ok_sat && 'Alex Muster' === $wpdb->get_var( $wpdb->prepare( "SELECT attendee_name FROM {$p}wpcap_ticket_assignments WHERE ticket_id=%d", $f5_ok_sat ) ) && 'vegan' === $wpdb->get_var( $wpdb->prepare( "SELECT answer FROM {$p}wpcap_participant_answers WHERE ticket_id=%d", $f5_ok_sat ) ) && 'sonntag@example.com' === $wpdb->get_var( $wpdb->prepare( "SELECT attendee_email FROM {$p}wpcap_tickets WHERE ticket_id=%d", $f5_ok_sun ) ) );
$f5_req = f5_order( array( $f['package'] => 1 ), array( array( 'ticket_type_id' => $f['sat'], 'name' => 'Alex Muster' ) ), false );
check( 'f5 package attendee: a sent component entry is validated like a single ticket (required field "diet" missing)', is_wp_error( $f5_req ) && 'wpcap_attendee_field_required' === $f5_req->get_error_code() && $f['sat'] === ( $f5_req->get_error_data()['ticket_type_id'] ?? 0 ) && 'diet' === ( $f5_req->get_error_data()['field_key'] ?? '' ) );

// wpcap_create_order() (Pass Captain Pro finding): the same refusal with the attendee field data.
$f5_api = wpcap_create_order( array( 'email' => 'f5-api@example.com', 'items' => array( array( 'ticket_type_id' => $f['package'], 'quantity' => 1 ) ), 'attendees' => array( array( 'ticket_type_id' => $f['package'], 'name' => 'Paul Paket' ) ) ), array( 'idempotency_key' => 'f5-api-' . uniqid() ) );
$f5_api_data = is_wp_error( $f5_api ) ? (array) $f5_api->get_error_data() : array();
check( 'f5 wpcap_create_order: an attendee for the package id is refused (order_invalid, reason attendees_invalid, index, ticket_type_id, position)', is_wp_error( $f5_api ) && 'wpcap_action_order_invalid' === $f5_api->get_error_code() && 'attendees_invalid' === ( $f5_api_data['reason'] ?? '' ) && 0 === ( $f5_api_data['index'] ?? -1 ) && $f['package'] === ( $f5_api_data['ticket_type_id'] ?? 0 ) && 0 === ( $f5_api_data['position'] ?? -1 ) && 400 === (int) ( $f5_api_data['status'] ?? 0 ) );
$f5_api_ok = wpcap_create_order( array( 'email' => 'f5-api@example.com', 'items' => array( array( 'ticket_type_id' => $f['package'], 'quantity' => 1 ) ), 'attendees' => array( array( 'ticket_type_id' => $f['sat'], 'name' => 'Alex Muster', 'answers' => array( 'diet' => 'keine' ) ) ) ), array( 'idempotency_key' => 'f5-api-ok-' . uniqid() ) );
// ticket_count is documented as the sum of the line quantities (package line 1 + Saturday + Sunday + parking).
check( 'f5 wpcap_create_order: attendees per component type are accepted', is_array( $f5_api_ok ) && 'pending' === $f5_api_ok['payment_status'] && 4 === (int) $f5_api_ok['ticket_count'] );

// Card data: attendee blocks of the package are those of its ticket components.
$wpdb->query( $wpdb->prepare( "UPDATE {$p}wpcap_occurrences SET starts_at=%s WHERE occurrence_id=%d", gmdate( 'Y-m-d H:i:s', time() + 100 ), $f['occ_sat'] ) );
$f5_listing = PassCaptain\PublicEvents::listing_data( array( (object) array( 'event_id' => $f['event'], 'name' => 'Konzert', 'description' => '', 'occurrence_id' => $f['occ_sat'], 'location' => 'Wien' ) ) );
$f5_card = null;
foreach ( $f5_listing[ $f['occ_sat'] ] ?? array() as $f5_t ) { if ( $f['package'] === (int) $f5_t->ticket_type_id ) { $f5_card = $f5_t; } }
$f5_pa = $f5_card ? (array) ( $f5_card->package_attendees ?? array() ) : array();
check( 'f5 card data: package_attendees lists the ticket components (Saturday, Sunday), not parking', 2 === count( $f5_pa ) && $f['sat'] === $f5_pa[0]['ticket_type_id'] && $f['sun'] === $f5_pa[1]['ticket_type_id'] && 1 === $f5_pa[0]['quantity'] );
check( 'f5 card data: per component its name mode, name requirement and field definitions (no answers)', 'required' === $f5_pa[0]['attendee_name'] && true === $f5_pa[0]['name_required'] && 'diet' === ( $f5_pa[0]['fields'][0]['key'] ?? '' ) && ! isset( $f5_pa[0]['fields'][0]['answer'] ) && 'off' === $f5_pa[1]['attendee_name'] && array() === $f5_pa[1]['fields'] );
$f5_tpl = (string) file_get_contents( WPCAP_PATH . 'templates/event-card.php' );
check( 'f5 card template: the package quantity input carries data-components (package_attendees)', false !== strpos( $f5_tpl, 'data-components="' ) && false !== strpos( $f5_tpl, 'package_attendees' ) );

// WooCommerce attendee step: requirements per component ticket; package and add-on need none.
$f5_wreq = PassCaptain\Integrations\WooCommerce\Attendees::requirements( array( $f['package'] => 2, $f['parking'] => 1 ) );
$f5_wreq_ids = array_column( $f5_wreq, 'ticket_type_id' );
check( 'f5 WooCommerce: a package in the cart asks for its ticket components (2 × Saturday with "diet"), not for package or parking', array( $f['sat'] ) === $f5_wreq_ids && 2 === $f5_wreq[0]['quantity'] && 'diet' === ( $f5_wreq[0]['fields'][0]['key'] ?? '' ) );
Settings::update( array( 'woo_collect_attendees' => 'always' ) );
$f5_wreq_all = array_column( PassCaptain\Integrations\WooCommerce\Attendees::requirements( array( $f['package'] => 1, $f['parking'] => 1 ) ), 'ticket_type_id' );
check( 'f5 WooCommerce "always": Saturday and Sunday are asked, the package line and the add-on product never', array( $f['sat'], $f['sun'] ) === $f5_wreq_all );
$f5_wn = PassCaptain\Integrations\WooCommerce\Attendees::normalize( array( $f['sat'] => array( array( 'name' => 'Alex', 'answers' => array( 'diet' => 'vegan' ) ) ), $f['sun'] => array( array( 'email' => 'so@example.com' ) ) ), array( $f['package'] => 1 ) );
check( 'f5 WooCommerce: entries per component are normalised and validated (strict) for a package product', is_array( $f5_wn ) && array( $f['sat'], $f['sun'] ) === array_column( $f5_wn, 'ticket_type_id' ) );
$f5_wpkg = PassCaptain\Integrations\WooCommerce\Attendees::normalize( array( $f['package'] => array( array( 'name' => 'Paul' ) ) ), array( $f['package'] => 1 ) );
check( 'f5 WooCommerce: an entry for the package itself is refused (unknown_ticket_type)', is_wp_error( $f5_wpkg ) && 'wpcap_attendees_invalid' === $f5_wpkg->get_error_code() && 'unknown_ticket_type' === ( $f5_wpkg->get_error_data()['reason'] ?? '' ) );
Settings::update( array( 'woo_collect_attendees' => 'fields' ) );
check( 'f5 attendee_quantities: package → components × units, add-on stays, single types stay', array( 7 => 1 ) === Packages::attendee_quantities( array( 7 => 1 ) ) && array( $f['parking'] => 1, $f['sat'] => 3, $f['sun'] => 3 ) === Packages::attendee_quantities( array( $f['package'] => 3, $f['parking'] => 1 ) ) );

// ---------------------------------------------------------------- Packages: pools of passes, allocations, series
$g = f5_setup( 10 );
$g_order = f5_order( array( $g['package'] => 2 ) );
CapacityCounters::flush_dirty();
check( 'f5 allocations: seats used at the Saturday date = 2 Saturday tickets (package line and parking not counted)', is_array( $g_order ) && 2 === PassCaptain\Allocations\Capacity::occurrence_used( $g['occ_sat'], 0, PassCaptain\Clock::mysql() ) );
$g_types = array();
foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$p}wpcap_ticket_types WHERE occurrence_id=%d", $g['occ_sat'] ) ) as $g_row ) { $g_types[ (int) $g_row->ticket_type_id ] = $g_row; }
$g_occs = array( $g['occ_sat'] => $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}wpcap_occurrences WHERE occurrence_id=%d", $g['occ_sat'] ) ) );
$g_hold = (object) array( 'hold_id' => 999001, 'occurrence_id' => $g['occ_sat'], 'ticket_type_id' => 0, 'kind' => 'kill', 'quantity' => 7, 'used' => 0, 'status' => 'active' );
// 10 seats − 2 sold − 7 blocked = 1 left: one more package (1 Saturday ticket + package line + parking) fits.
check( 'f5 allocations: an open hold check counts only the ticket units of a package (1 package fits 1 free seat)', '' === PassCaptain\Allocations\Capacity::check( array( $g['package'] => 1, $g['sat'] => 1, $g['parking'] => 1 ), $g_types, $g_occs, array( 999001 => $g_hold ), array(), 0, PassCaptain\Clock::mysql() ) );
check( 'f5 allocations: two more Saturday tickets do not fit (occurrence_sold_out)', 'occurrence_sold_out' === PassCaptain\Allocations\Capacity::check( array( $g['sat'] => 2 ), $g_types, $g_occs, array( 999001 => $g_hold ), array(), 0, PassCaptain\Clock::mysql() ) );
check( 'f5 passes: core seats used at the Saturday date = 2 (package line and parking not counted)', 2 === PassCaptain\Passes\Capacity::core_used( $g['occ_sat'], 0, PassCaptain\Clock::mysql() ) );
check( 'f5 passes: the pass seat filter leaves package and add-on availability alone', 5 === PassCaptain\Passes\Capacity::availability( 5, $g_types[ $g['package'] ] ) && 5 === PassCaptain\Passes\Capacity::availability( 5, $g_types[ $g['parking'] ] ) );
$g_now = gmdate( 'Y-m-d H:i:s' );
$wpdb->insert( "{$p}wpcap_series", array( 'event_id' => $g['event'], 'name' => 'F5 Serie', 'template_occurrence_id' => $g['occ_sat'], 'definition' => '{}', 'definition_hash' => str_repeat( 'a', 64 ), 'created_at' => $g_now, 'updated_at' => $g_now ) );
$g_series = (int) $wpdb->insert_id;
check( 'f5 series pools: fixture series created', $g_series > 0 );
foreach ( array( $g['occ_sat'], $g['occ_sun'] ) as $g_occ ) { $wpdb->insert( "{$p}wpcap_series_occurrences", array( 'series_id' => $g_series, 'occurrence_id' => $g_occ, 'starts_at' => $g_now, 'created_at' => $g_now ) ); }
$g_members = $g_series ? PassCaptain\Series\Pools::member_type_ids( (object) array( 'series_id' => $g_series, 'type_name' => '' ) ) : array();
sort( $g_members );
check( 'f5 series pools: a pool over all types counts the day tickets only (no package line, no add-on product)', array( $g['sat'], $g['sun'] ) === $g_members );
$wpdb->insert( "{$p}wpcap_series_pools", array( 'series_id' => $g_series, 'name' => 'F5', 'type_name' => '', 'capacity' => 100, 'status' => 'active', 'created_at' => $g_now, 'updated_at' => $g_now ) );
$g_pools = PassCaptain\Series\Pools::pools_for_types( array_values( $g_types ) );
$g_pool_types = $g_pools ? array_values( $g_pools )[0]['type_ids'] : array();
check( 'f5 series pools: the reservation check takes the Saturday ticket of a package, not the package line or parking', array( $g['sat'] ) === $g_pool_types );

// ---------------------------------------------------------------- Box office
PassCaptain\Modules\BoxOffice::register();
$b_rows = array();
foreach ( PassCaptain\BoxOffice\Service::ticket_types( $g['occ_sat'] ) as $b_row ) { $b_rows[ $b_row['ticket_type_id'] ] = $b_row; }
check( 'f5 box office: ticket types carry kind and, for packages, their contents', 'package' === ( $b_rows[ $g['package'] ]['kind'] ?? '' ) && 'addon' === ( $b_rows[ $g['parking'] ]['kind'] ?? '' ) && 'ticket' === ( $b_rows[ $g['sat'] ]['kind'] ?? '' ) && false !== strpos( (string) ( $b_rows[ $g['package'] ]['contents'] ?? '' ), '1 × Tagesticket Sonntag' ) );
$b_page = (string) file_get_contents( WPCAP_PATH . 'src/BoxOffice/Page.php' );
$b_js = (string) file_get_contents( WPCAP_PATH . 'assets/boxoffice/pos.js' );
check( 'f5 box office: the sale table marks packages "(Paket)" and add-ons "(Zusatzprodukt)" with data-kind; pos.js asks no participant data for them', false !== strpos( $b_page, 'Packages::line_label' ) && false !== strpos( $b_page, 'data-kind="' ) && false !== strpos( $b_js, "kind === 'package'" ) );

// ---------------------------------------------------------------- PASS-FE-05: print rights per field
$pr = f5_setup();
$pr_order = f5_order( array( $pr['sat'] => 1 ), array( array( 'ticket_type_id' => $pr['sat'], 'name' => 'Kim Druck', 'answers' => array( 'diet' => 'glutenfrei' ) ) ) );
$pr_ticket = is_array( $pr_order ) ? f5_ticket_of( (int) $pr_order['order_id'], $pr['sat'] ) : 0;
$pr_rows = array( (object) array( 'ticket_id' => $pr_ticket ) );
$pr_deny = static function ( $allowed, $key, $user_id ) { return 'diet' === $key && 7 === (int) $user_id ? false : $allowed; };
check( 'f5 FE-05 print: without a filter badges/batch tickets print every answer (unchanged)', 'glutenfrei' === ( PassCaptain\Printing\Templates::attach_fields( $pr_rows )[0]->_fields['diet'] ?? '' ) );
add_filter( 'wpcap_pii_can_view_answer', $pr_deny, 10, 3 );
$GLOBALS['wpcap_test_user_id'] = 7;
$pr_hidden = PassCaptain\Printing\Templates::attach_fields( array( (object) array( 'ticket_id' => $pr_ticket ) ) );
$GLOBALS['wpcap_test_user_id'] = 1;
$pr_other = PassCaptain\Printing\Templates::attach_fields( array( (object) array( 'ticket_id' => $pr_ticket ) ) );
$pr_job = PassCaptain\Printing\Templates::attach_fields( array( (object) array( 'ticket_id' => $pr_ticket ) ), 7 );
$pr_own = PassCaptain\Printing\Templates::field_answers( array( $pr_ticket ) );
remove_filter( 'wpcap_pii_can_view_answer', $pr_deny, 10 );
check( 'f5 FE-05 print: a field the printing person may not see prints empty (wpcap_pii_can_view_answer)', ! isset( $pr_hidden[0]->_fields['diet'] ) && 'glutenfrei' === ( $pr_other[0]->_fields['diet'] ?? '' ) );
check( 'f5 FE-05 print: the background job applies the rights of the person who started it', ! isset( $pr_job[0]->_fields['diet'] ) );
check( 'f5 FE-05 print: the buyer\'s own ticket PDF (no viewer) keeps the answers', 'glutenfrei' === ( $pr_own[ $pr_ticket ]['diet'] ?? '' ) );
$pr_src = (string) file_get_contents( WPCAP_PATH . 'src/Printing/BatchJob.php' );
check( 'f5 FE-05 print: the batch job passes its creator to attach_fields()', false !== strpos( $pr_src, "attach_fields( Templates::tickets_by_ids( array_map( static fn( \$l ) => (int) \$l[0], \$slice ) ), (int) ( \$batch->user_id ?? 0 ) )" ) );

// ---------------------------------------------------------------- PASS-FE-21: calendar files for new holders and exchanges
PassCaptain\Modules\Exchange::register();
ex_policy( array() );
// Temporary attachments are deleted right after sending (no leftovers in the temp directory between runs).
$f5_saved_ttl = $GLOBALS['wpcap_test_filters']['wpcap_mail_attachment_ttl'] ?? null;
$GLOBALS['wpcap_test_filters']['wpcap_mail_attachment_ttl'] = 0;
Settings::update( array( 'calendar' => array( 'checkout_url' => '', 'attach_ics' => 1, 'first_weekday' => 1 ) ) );
$c_event = ex_event( 'F5 Kalender' );
$c_occ_a = ex_occ( $c_event );
$c_occ_b = ex_occ( $c_event, 0, 192 );
$c_a = ex_type( $c_occ_a, 'Standard', 2500 );
$c_b = ex_type( $c_occ_b, 'Standard', 2500 );

// Transfer: the recipient gets the date as .ics.
list( $c_order_id, $c_ids ) = ex_buy( $c_a, 1, 'f5-cal@example.com' );
$c_token = bin2hex( random_bytes( 32 ) );
$wpdb->query( $wpdb->prepare( "UPDATE {$p}wpcap_orders SET access_token_hash=%s,access_expires_at=%s WHERE order_id=%d", hash( 'sha256', $c_token ), gmdate( 'Y-m-d H:i:s', time() + 86400 ), $c_order_id ) );
$c_order = Orders::get( $c_order_id );
$c_pub = (string) $wpdb->get_var( $wpdb->prepare( "SELECT public_id FROM {$p}wpcap_tickets WHERE ticket_id=%d", $c_ids[0] ) );
$c_before = count( $GLOBALS['wpcap_test_mails'] );
$c_tr = Orders::transfer_ticket( $c_order->public_id, $c_token, $c_pub, 'f5-freund@example.com' );
$c_tr_mail = array_values( array_filter( array_slice( $GLOBALS['wpcap_test_mails'], $c_before ), static fn( $m ) => 'f5-freund@example.com' === $m['to'] ) );
$c_tr_ics = $c_tr_mail ? array_values( f5_ics_files( $c_tr_mail[0] ) ) : array();
check( 'f5 FE-21 transfer: the new holder\'s mail carries the date as .ics (UID of the occurrence, PUBLISH)', ! is_wp_error( $c_tr ) && 1 === count( $c_tr_ics ) && false !== strpos( $c_tr_ics[0], 'UID:' . PassCaptain\Calendar\Ics::uid( $c_occ_a ) ) && false !== strpos( $c_tr_ics[0], 'METHOD:PUBLISH' ) );
$c_sender = array_values( array_filter( array_slice( $GLOBALS['wpcap_test_mails'], $c_before ), static fn( $m ) => 'f5-cal@example.com' === $m['to'] ) );
check( 'f5 FE-21 transfer: the previous holder\'s notice carries no calendar file', $c_sender && array() === f5_ics_files( $c_sender[0] ) );

// Assignment to another person (portal): the new holder gets the .ics as well.
list( $c_order2_id, $c_ids2 ) = ex_buy( $c_a, 1, 'f5-cal2@example.com' );
$c_token2 = bin2hex( random_bytes( 32 ) );
$wpdb->query( $wpdb->prepare( "UPDATE {$p}wpcap_orders SET access_token_hash=%s,access_expires_at=%s WHERE order_id=%d", hash( 'sha256', $c_token2 ), gmdate( 'Y-m-d H:i:s', time() + 86400 ), $c_order2_id ) );
$c_pub2 = (string) $wpdb->get_var( $wpdb->prepare( "SELECT public_id FROM {$p}wpcap_tickets WHERE ticket_id=%d", $c_ids2[0] ) );
$c_before = count( $GLOBALS['wpcap_test_mails'] );
$c_as = PassCaptain\TicketAssignments::assign( Orders::get( $c_order2_id )->public_id, $c_token2, $c_pub2, 'Neue Person', 'f5-neu@example.com' );
$c_as_mail = array_values( array_filter( array_slice( $GLOBALS['wpcap_test_mails'], $c_before ), static fn( $m ) => 'f5-neu@example.com' === $m['to'] ) );
check( 'f5 FE-21 assignment: the new holder\'s mail carries the date as .ics', ! is_wp_error( $c_as ) && $c_as_mail && 1 === count( f5_ics_files( $c_as_mail[0] ) ) );

// Exchange to another date with an organizer: new date + withdrawal of the old one.
$GLOBALS['wpcap_test_filters']['wpcap_calendar_organizer'] = 'tickets@example.test';
list( $c_ex_order, $c_ex_ids ) = ex_buy( $c_a, 1, 'f5-ex@example.com' );
$c_before = count( $GLOBALS['wpcap_test_mails'] );
$c_x = PassCaptain\Exchange\Service::request( $c_ex_ids[0], $c_b, array( 'channel' => 'admin', 'idempotency_key' => 'f5-x-' . uniqid() ) );
$c_x_mail = array_values( array_filter( array_slice( $GLOBALS['wpcap_test_mails'], $c_before ), static fn( $m ) => false !== strpos( (string) $m['subject'], 'umgetauscht' ) ) );
$c_x_ics = $c_x_mail ? array_values( f5_ics_files( $c_x_mail[0] ) ) : array();
$c_new_ics = array_values( array_filter( $c_x_ics, static fn( $i ) => false !== strpos( $i, 'UID:' . PassCaptain\Calendar\Ics::uid( $c_occ_b ) ) ) );
$c_old_ics = array_values( array_filter( $c_x_ics, static fn( $i ) => false !== strpos( $i, 'UID:' . PassCaptain\Calendar\Ics::uid( $c_occ_a ) ) ) );
check( 'f5 FE-21 exchange: the exchange mail carries the new date (PUBLISH, CONFIRMED)', ! is_wp_error( $c_x ) && 2 === count( $c_x_ics ) && 1 === count( $c_new_ics ) && false !== strpos( $c_new_ics[0], 'METHOD:PUBLISH' ) && false !== strpos( $c_new_ics[0], 'STATUS:CONFIRMED' ) );
check( 'f5 FE-21 exchange: and withdraws the old date (METHOD:CANCEL, ORGANIZER, SEQUENCE revision + 1)', 1 === count( $c_old_ics ) && false !== strpos( $c_old_ics[0], 'METHOD:CANCEL' ) && false !== strpos( $c_old_ics[0], 'ORGANIZER' ) && false !== strpos( $c_old_ics[0], 'STATUS:CANCELLED' ) && 1 === preg_match( '/SEQUENCE:([0-9]+)/', $c_old_ics[0], $c_seq ) && (int) $c_seq[1] === 1 + (int) $wpdb->get_var( $wpdb->prepare( "SELECT revision FROM {$p}wpcap_occurrences WHERE occurrence_id=%d", $c_occ_a ) ) );
check( 'f5 FE-21 exchange: the withdrawal is a single holder\'s file – the date itself stays scheduled and its download stays CONFIRMED', 'scheduled' === $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$p}wpcap_occurrences WHERE occurrence_id=%d", $c_occ_a ) ) && false !== strpos( (string) PassCaptain\Calendar\Ics::occurrence_calendar( $c_occ_a ), 'STATUS:CONFIRMED' ) );
// One of two tickets exchanged: the order still attends the old date, so nothing is withdrawn.
list( $c_two_order, $c_two_ids ) = ex_buy( $c_a, 2, 'f5-two@example.com' );
$c_before = count( $GLOBALS['wpcap_test_mails'] );
$c_x2 = PassCaptain\Exchange\Service::request( $c_two_ids[0], $c_b, array( 'channel' => 'admin', 'idempotency_key' => 'f5-x2-' . uniqid() ) );
$c_x2_mail = array_values( array_filter( array_slice( $GLOBALS['wpcap_test_mails'], $c_before ), static fn( $m ) => false !== strpos( (string) $m['subject'], 'umgetauscht' ) ) );
$c_x2_ics = $c_x2_mail ? array_values( f5_ics_files( $c_x2_mail[0] ) ) : array();
check( 'f5 FE-21 exchange: one of two tickets moved – only the new date, the old one is not withdrawn (still attended)', ! is_wp_error( $c_x2 ) && 1 === count( $c_x2_ics ) && false !== strpos( $c_x2_ics[0], 'UID:' . PassCaptain\Calendar\Ics::uid( $c_occ_b ) ) );
// Without organizer: no withdrawal (PUBLISH + CANCELLED would say the date itself was cancelled).
unset( $GLOBALS['wpcap_test_filters']['wpcap_calendar_organizer'] );
check( 'f5 FE-21: without organizer address there is no withdrawal file', null === PassCaptain\Calendar\Ics::withdrawal_calendar( $c_occ_a ) );
list( $c_no_order, $c_no_ids ) = ex_buy( $c_a, 1, 'f5-noorg@example.com' );
$c_before = count( $GLOBALS['wpcap_test_mails'] );
$c_x3 = PassCaptain\Exchange\Service::request( $c_no_ids[0], $c_b, array( 'channel' => 'admin', 'idempotency_key' => 'f5-x3-' . uniqid() ) );
$c_x3_mail = array_values( array_filter( array_slice( $GLOBALS['wpcap_test_mails'], $c_before ), static fn( $m ) => false !== strpos( (string) $m['subject'], 'umgetauscht' ) ) );
check( 'f5 FE-21 exchange without organizer: only the new date is attached', ! is_wp_error( $c_x3 ) && $c_x3_mail && 1 === count( f5_ics_files( $c_x3_mail[0] ) ) );
// Setting "attach .ics" off: no calendar files on these mails either.
Settings::update( array( 'calendar' => array( 'checkout_url' => '', 'attach_ics' => 0, 'first_weekday' => 1 ) ) );
check( 'f5 FE-21: with ".ics an Ticket-E-Mail" switched off no calendar file is attached', array() === PassCaptain\Notifications::holder_ics_files( $c_ids[0] ) );
$c_lines = $c_old_ics ? explode( "\r\n", rtrim( $c_old_ics[0], "\r\n" ) ) : array();
check( 'f5 FE-21: the withdrawal file is CRLF-terminated, folded at 75 octets, one VEVENT', $c_lines && "\r\n" === substr( $c_old_ics[0], -2 ) && ! array_filter( $c_lines, static fn( $l ) => strlen( $l ) > 75 || false !== strpos( $l, "\n" ) ) && 1 === substr_count( $c_old_ics[0], 'BEGIN:VEVENT' ) );

if ( null === $f5_saved_ttl ) { unset( $GLOBALS['wpcap_test_filters']['wpcap_mail_attachment_ttl'] ); } else { $GLOBALS['wpcap_test_filters']['wpcap_mail_attachment_ttl'] = $f5_saved_ttl; }
Settings::update( $f5_saved );
