<?php
/**
 * Owner decisions of 08.12.2026 on consents:
 * - SET-PC-17 withdrawal: checkout consents are withdrawn in the order portal (source portal) and in the admin
 *   order detail (source admin with the user ID); each withdrawal is its own log row, nothing is deleted; a
 *   required consent (part of the contract) is withdrawn the same way but only recorded – the order stays; the
 *   order detail shows the current state; the privacy export shows the withdrawal.
 * - PC-4b: read facade wpcap_get_order_consent_state() / wpcap_get_ticket_consent_state() – only the state
 *   (key, kind, granted/withdrawn/never given, text version, time) of checkout consents, participant fields
 *   marked as consent and fields of type consent; never contact data; only reading queries.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

use PassCaptain\Api\ReadFacade;
use PassCaptain\CheckoutConsents;
use PassCaptain\Consents;
use PassCaptain\Orders;
use PassCaptain\Settings;
use PassCaptain\SettingsSchema;

require_once WPCAP_PATH . 'src/functions.php';

if ( ! function_exists( 'wp_create_nonce' ) ) { function wp_create_nonce( $a = -1 ) { return 'n'; } }
if ( ! function_exists( 'wp_verify_nonce' ) ) { function wp_verify_nonce( $n, $a = -1 ) { return 'n' === $n ? 1 : false; } }
if ( ! function_exists( 'esc_url' ) ) { function esc_url( $u ) { return htmlspecialchars( (string) $u, ENT_QUOTES ); } }
if ( ! function_exists( 'admin_url' ) ) { function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . ltrim( $path, '/' ); } }
if ( ! function_exists( 'esc_attr__' ) ) { function esc_attr__( $t, $d = null ) { return esc_attr( $t ); } }
if ( ! function_exists( 'wp_nonce_field' ) ) { function wp_nonce_field( $a = -1 ) { echo '<input type="hidden" name="_wpnonce" value="n">'; } }
if ( ! function_exists( 'wp_timezone_string' ) ) { function wp_timezone_string() { return 'UTC'; } }

echo "F2: withdrawal of checkout consents (SET-PC-17) and consent state read facade (PC-4b)\n";
global $wpdb;
$p = $wpdb->prefix;
CheckoutConsents::register();
PassCaptain\Sales\Consents::register();
$GLOBALS['wpcap_test_user_id'] = 1;
$GLOBALS['wpcap_test_denied_caps'] = array();
$f2_set = static function ( array $values ) { Settings::update( $values ); Settings::flush(); SettingsSchema::flush(); };
$f2_set( array( 'require_terms' => 0 ) );
try { // The consents configured here must not reach later modules, also when a check throws.

// Fixture: three checkout consents (one required, one optional, one never ticked), a participant field marked
// as consent (log), a field of type consent (Sales\Consents) and an active consent field nobody ticked.
$f2_type = make_type( 20, 10, 0 );
$f2_event = (int) $wpdb->get_var( "SELECT o.event_id FROM {$p}wpcap_ticket_types tt JOIN {$p}wpcap_occurrences o ON o.occurrence_id=tt.occurrence_id WHERE tt.ticket_type_id=$f2_type" );
$f2_set( array( 'checkout_consents' => array(
	'rules' => array( 'label' => 'F2MarkerText Hausordnung akzeptiert.', 'required' => 1, 'position' => 1, 'events' => array(), 'active' => 1 ),
	'photo' => array( 'label' => 'F2MarkerText Fotos dürfen veröffentlicht werden.', 'required' => 0, 'position' => 2, 'events' => array(), 'active' => 1 ),
	'never' => array( 'label' => 'F2MarkerText Nie angekreuzt.', 'required' => 0, 'position' => 3, 'events' => array( $f2_event ), 'active' => 1 ),
) ) );
$wpdb->insert( "{$p}wpcap_participant_fields", array( 'ticket_type_id' => $f2_type, 'field_key' => 'news', 'label' => 'F2MarkerText Newsletter', 'field_type' => 'checkbox', 'required' => 0, 'consent' => 1, 'purpose' => 'F2MarkerText Zweck', 'position' => 1, 'status' => 'active' ) );
$f2_news = (int) $wpdb->insert_id;
$f2_pic = PassCaptain\Admin\EventsPage::save_participant_field( array( 'ticket_type_id' => $f2_type, 'field_key' => 'pic', 'label' => 'F2MarkerText Bilder', 'field_type' => 'consent', 'required' => '0', 'consent_text' => 'F2MarkerText Bilder sind ok.', 'consent_version' => 'v7' ) );
$f2_pic = is_array( $f2_pic ) ? (int) $f2_pic['field_id'] : 0;
$f2_unused = PassCaptain\Admin\EventsPage::save_participant_field( array( 'ticket_type_id' => $f2_type, 'field_key' => 'unused', 'label' => 'F2MarkerText Ungenutzt', 'field_type' => 'consent', 'required' => '0', 'consent_text' => 'F2MarkerText Ungenutzt ok.', 'consent_version' => '1' ) );
check( 'F2 fixture: consent fields of both kinds created', $f2_news > 0 && $f2_pic > 0 && is_array( $f2_unused ) );
$GLOBALS['wpcap_test_user_id'] = 0;

$f2_v = array();
foreach ( CheckoutConsents::offers( array( $f2_event ) ) as $f2_offer ) { $f2_v[ $f2_offer['key'] ] = $f2_offer['version']; }
$f2_buy = static function ( $email, array $consents, $attendees = array() ) use ( $f2_type ) {
	wpcap_test_reset_transients();
	return Orders::create( array( 'email' => $email, 'buyer_name' => 'F2MarkerBuyerName', 'items' => array( array( 'ticket_type_id' => $f2_type, 'quantity' => 1 ) ), 'checkout_consents' => $consents, 'attendees' => $attendees, 'idempotency_key' => 'f2-' . uniqid( '', true ) ), array( 'skip_rate_limit' => true ) );
};
$f2_a = $f2_buy( 'f2-marker-buyer@example.com', array( 'rules' => $f2_v['rules'] ?? '1', 'photo' => $f2_v['photo'] ?? '1' ), array(
	array( 'ticket_type_id' => $f2_type, 'name' => 'F2MarkerAttendeeName', 'email' => 'f2-marker-attendee@example.com', 'answers' => array( 'news' => '1', 'pic' => '1' ) ),
) );
check( 'F2 fixture: order with two checkout consents and both field kinds issued', is_array( $f2_a ) && 'complete' === ( $f2_a['status'] ?? '' ) );
$f2_oid = is_array( $f2_a ) ? (int) $f2_a['order_id'] : 0;
$f2_order = Orders::get( $f2_oid );
$f2_ticket = tickets( $f2_oid )[0] ?? null;
$f2_rows = static function ( $order_id ) use ( $wpdb, $p ) { return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$p}wpcap_consent_log WHERE order_id=%d AND ticket_id=0 AND field_key LIKE 'checkout\\_consent:%%' ORDER BY log_id", $order_id ) ); };
$f2_before = $f2_rows( $f2_oid );
$f2_states = CheckoutConsents::states( $f2_oid );
check( 'F2 states: current state per key from the log (both granted)', 2 === count( $f2_before ) && array( 'rules', 'photo' ) === array_keys( $f2_states ) && 'granted' === $f2_states['rules']->action && CheckoutConsents::row_required( $f2_states['rules'] ) && ! CheckoutConsents::row_required( $f2_states['photo'] ) );

/* ------------------------------------------------------------------ Read facade before any withdrawal */

$f2_state = wpcap_get_order_consent_state( $f2_oid );
$f2_by = static function ( $state ) {
	$out = array();
	foreach ( (array) ( $state['consents'] ?? array() ) as $e ) { $out[ $e['kind'] . ':' . $e['key'] ] = $e; }
	return $out;
};
$f2_e = $f2_by( $f2_state );
check( 'PC-4b order: keys of the positive list', is_array( $f2_state ) && ReadFacade::ORDER_CONSENT_KEYS === array_keys( $f2_state ) && 1 === $f2_state['version'] && $f2_oid === $f2_state['order_id'] && (string) $f2_order->public_id === $f2_state['order_public_id'] );
check( 'PC-4b order: every entry has exactly the entry keys, a known kind and state', array() === array_filter( (array) $f2_state['consents'], static fn( $e ) => ReadFacade::CONSENT_ENTRY_KEYS !== array_keys( $e ) || ! in_array( $e['kind'], ReadFacade::CONSENT_KINDS, true ) || ! in_array( $e['status'], ReadFacade::CONSENT_STATES, true ) ) );
check( 'PC-4b order: checkout consents granted with SHA-256 text version and UTC time, the unticked one never_given', 'granted' === ( $f2_e['checkout:rules']['status'] ?? '' ) && ( $f2_v['rules'] ?? 'x' ) === $f2_e['checkout:rules']['text_version'] && 1 === preg_match( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string) $f2_e['checkout:rules']['at'] ) && null === $f2_e['checkout:rules']['ticket_id'] && 'granted' === ( $f2_e['checkout:photo']['status'] ?? '' ) && 'never_given' === ( $f2_e['checkout:never']['status'] ?? '' ) && null === $f2_e['checkout:never']['text_version'] && null === $f2_e['checkout:never']['at'] );
check( 'PC-4b order: participant field (log) and field of type consent granted, unused consent field never_given, per ticket', $f2_ticket && 'granted' === ( $f2_e['participant_field:news']['status'] ?? '' ) && 64 === strlen( (string) $f2_e['participant_field:news']['text_version'] ) && (int) $f2_ticket->ticket_id === $f2_e['participant_field:news']['ticket_id'] && 'granted' === ( $f2_e['consent_field:pic']['status'] ?? '' ) && 'v7' === $f2_e['consent_field:pic']['text_version'] && 'never_given' === ( $f2_e['consent_field:unused']['status'] ?? '' ) );

/* ------------------------------------------------------------------ Portal withdrawal */

$f2_tickets = $wpdb->get_results( $wpdb->prepare( "SELECT t.ticket_id,t.public_id,t.ticket_type_id,t.status,'F2' AS title FROM {$p}wpcap_tickets t WHERE t.order_id=%d", $f2_oid ) );
$f2_html = Consents::portal_html( $f2_order, $f2_tickets );
check( 'F2 portal: the consent card lists the checkout consents with a withdrawal form each and the required hint', 1 === substr_count( $f2_html, '<section' ) && str_contains( $f2_html, 'F2MarkerText Hausordnung akzeptiert.' ) && str_contains( $f2_html, 'name="wpcap_checkout_consent_key" value="photo"' ) && str_contains( $f2_html, 'name="wpcap_checkout_consent_key" value="rules"' ) && str_contains( $f2_html, 'Teil deiner Bestellung' ) );
$f2_bad = CheckoutConsents::handle_portal_post( $f2_order, array( CheckoutConsents::PORTAL_NONCE => 'x', CheckoutConsents::PORTAL_OP => 'withdraw', 'wpcap_checkout_consent_key' => 'photo' ) );
$f2_unknown = CheckoutConsents::handle_portal_post( $f2_order, array( CheckoutConsents::PORTAL_NONCE => 'n', CheckoutConsents::PORTAL_OP => 'withdraw', 'wpcap_checkout_consent_key' => 'never' ) );
check( 'F2 portal: wrong nonce and a consent never given change nothing', is_wp_error( $f2_bad ) && 'wpcap_consent_nonce' === $f2_bad->get_error_code() && is_wp_error( $f2_unknown ) && 404 === ( $f2_unknown->get_error_data()['status'] ?? 0 ) && 2 === count( $f2_rows( $f2_oid ) ) );
$f2_audit_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_audit_logs WHERE action='checkout_consent_withdrawn'" );
$f2_res = CheckoutConsents::handle_portal_post( $f2_order, array( CheckoutConsents::PORTAL_NONCE => 'n', CheckoutConsents::PORTAL_OP => 'withdraw', 'wpcap_checkout_consent_key' => 'photo' ) );
$f2_after = $f2_rows( $f2_oid );
$f2_w = end( $f2_after );
check( 'F2 portal: withdrawal appended as own row (source portal, no user, grant version, language and person hash), grants kept', 'withdrawn' === $f2_res && 3 === count( $f2_after ) && 'withdrawn' === $f2_w->action && 'checkout_consent:photo' === $f2_w->field_key && 'portal' === $f2_w->source && 0 === (int) $f2_w->actor_user_id && $f2_before[1]->text_version === $f2_w->text_version && $f2_before[1]->subject_hash === $f2_w->subject_hash && $f2_before[1]->locale === $f2_w->locale && 'optional' === $f2_w->note && $f2_before[0]->log_id === $f2_after[0]->log_id && $f2_before[1]->created_at === $f2_after[1]->created_at && 'granted' === $f2_after[1]->action );
check( 'F2 portal: audit entry checkout_consent_withdrawn without address', $f2_audit_before + 1 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_audit_logs WHERE action='checkout_consent_withdrawn'" ) && ! str_contains( (string) $wpdb->get_var( "SELECT details FROM {$p}wpcap_audit_logs WHERE action='checkout_consent_withdrawn' ORDER BY audit_id DESC LIMIT 1" ), 'f2-marker' ) );
$f2_again = CheckoutConsents::handle_portal_post( $f2_order, array( CheckoutConsents::PORTAL_NONCE => 'n', CheckoutConsents::PORTAL_OP => 'withdraw', 'wpcap_checkout_consent_key' => 'photo' ) );
check( 'F2 portal: a second withdrawal is refused (409), no extra row', is_wp_error( $f2_again ) && 'wpcap_consent_unchanged' === $f2_again->get_error_code() && 3 === count( $f2_rows( $f2_oid ) ) );
$f2_req = CheckoutConsents::handle_portal_post( $f2_order, array( CheckoutConsents::PORTAL_NONCE => 'n', CheckoutConsents::PORTAL_OP => 'withdraw', 'wpcap_checkout_consent_key' => 'rules' ) );
$f2_order_after = Orders::get( $f2_oid );
$f2_last_rows = $f2_rows( $f2_oid );
$f2_last = end( $f2_last_rows );
check( 'F2 portal: a required consent is withdrawn and only recorded – order and tickets stay', 'withdrawn_required' === $f2_req && 'required' === ( $f2_last->note ?? '' ) && (string) $f2_order->status === (string) $f2_order_after->status && (string) $f2_order->payment_status === (string) $f2_order_after->payment_status && 1 === count( tickets( $f2_oid, 'valid' ) ) && '' !== Consents::result_notice( 'withdrawn_required' ) );
$f2_html2 = Consents::portal_html( $f2_order, $f2_tickets );
check( 'F2 portal: after the withdrawal the card shows "Widerrufen am" and no withdrawal form for checkout consents', str_contains( $f2_html2, 'Widerrufen am' ) && ! str_contains( $f2_html2, 'name="wpcap_checkout_consent_key"' ) );
$f2_portal_src = (string) file_get_contents( WPCAP_PATH . 'src/OrderPortal.php' );
check( 'F2 portal: OrderPortal handles the POST and redirects to the consent card', str_contains( $f2_portal_src, 'CheckoutConsents::handle_portal_post(' ) && str_contains( $f2_portal_src, 'CheckoutConsents::PORTAL_OP' ) );

/* ------------------------------------------------------------------ Admin withdrawal */

$f2_b = $f2_buy( 'f2-admin@example.com', array( 'rules' => $f2_v['rules'] ?? '1', 'photo' => $f2_v['photo'] ?? '1' ) );
$f2_bid = is_array( $f2_b ) ? (int) $f2_b['order_id'] : 0;
$GLOBALS['wpcap_test_user_id'] = 4711;
$GLOBALS['wpcap_test_denied_caps'] = array( 'wpcap_manage_orders', 'manage_options' );
$f2_denied = CheckoutConsents::admin_withdraw( array( 'order_id' => $f2_bid, 'consent' => 'rules' ) );
$GLOBALS['wpcap_test_denied_caps'] = array();
check( 'F2 admin: without the order right nothing is withdrawn (403)', is_wp_error( $f2_denied ) && 403 === ( $f2_denied->get_error_data()['status'] ?? 0 ) && 2 === count( $f2_rows( $f2_bid ) ) );
$f2_wrong = CheckoutConsents::admin_withdraw( array( 'order_id' => $f2_bid, 'consent' => 'nope' ) );
$f2_adm = CheckoutConsents::admin_withdraw( array( 'order_id' => $f2_bid, 'consent' => 'rules' ) );
$f2_b_rows = $f2_rows( $f2_bid );
$f2_bw = end( $f2_b_rows );
check( 'F2 admin: withdrawal recorded with source admin and the user ID; unknown key refused', is_wp_error( $f2_wrong ) && is_array( $f2_adm ) && $f2_bid === $f2_adm['order_id'] && 3 === count( $f2_b_rows ) && 'withdrawn' === $f2_bw->action && 'admin' === $f2_bw->source && 4711 === (int) $f2_bw->actor_user_id && 'required' === $f2_bw->note && 'checkout_consent:rules' === $f2_bw->field_key );
$GLOBALS['wpcap_test_user_id'] = 0;
ob_start();
CheckoutConsents::render_admin_section( Orders::get( $f2_bid ) );
$f2_admin = (string) ob_get_clean();
check( 'F2 admin: order detail shows the current state (withdrawn / granted), the history with user ID and a form only while granted', str_contains( $f2_admin, 'id="wpcap-checkout-consents"' ) && 1 === substr_count( $f2_admin, 'data-state="withdrawn"' ) && 1 === substr_count( $f2_admin, 'data-state="granted"' ) && str_contains( $f2_admin, 'Benutzer-ID 4711' ) && str_contains( $f2_admin, 'Widerrufen am' ) && 1 === substr_count( $f2_admin, 'name="consent" value="photo"' ) && ! str_contains( $f2_admin, 'name="consent" value="rules"' ) && str_contains( $f2_admin, 'Rechtsprüfung' ) && str_contains( $f2_admin, 'value="' . CheckoutConsents::ADMIN_ACTION . '"' ) );
check( 'F2 admin: admin-post handler registered', isset( PassCaptain\Admin\Menu::handlers()[ CheckoutConsents::ADMIN_ACTION ] ) );
check( 'F2 admin: an order is not changed by the withdrawal of its required consent', (string) Orders::get( $f2_bid )->status === (string) ( $f2_b['status'] ?? '' ) && 1 === count( tickets( $f2_bid, 'valid' ) ) );

/* ------------------------------------------------------------------ Privacy export */

$f2_export = CheckoutConsents::export( 'f2-marker-buyer@example.com' );
$f2_flat = (string) json_encode( $f2_export['data'], JSON_UNESCAPED_UNICODE );
check( 'F2 privacy export: grants and withdrawals (with source) of the address', 4 === count( $f2_export['data'] ) && 2 === substr_count( $f2_flat, '"widerrufen"' ) && str_contains( $f2_flat, 'Bestellübersicht' ) );
$f2_export_b = (string) json_encode( CheckoutConsents::export( 'f2-admin@example.com' )['data'], JSON_UNESCAPED_UNICODE );
check( 'F2 privacy export: the admin withdrawal is listed with source Verwaltung', 1 === substr_count( $f2_export_b, '"widerrufen"' ) && str_contains( $f2_export_b, 'Verwaltung' ) );

/* ------------------------------------------------------------------ Read facade after the withdrawals */

$f2_e = $f2_by( wpcap_get_order_consent_state( (string) $f2_order->public_id ) );
check( 'PC-4b order by public ID: withdrawn checkout consents with the grant version and the withdrawal time', 'withdrawn' === ( $f2_e['checkout:rules']['status'] ?? '' ) && 'withdrawn' === ( $f2_e['checkout:photo']['status'] ?? '' ) && ( $f2_v['photo'] ?? 'x' ) === $f2_e['checkout:photo']['text_version'] && gmdate( 'Y-m-d\TH:i:s\Z', strtotime( $f2_w->created_at . ' UTC' ) ) === $f2_e['checkout:photo']['at'] );
PassCaptain\Consents::withdraw( (int) $f2_ticket->ticket_id, $f2_news, 'admin' );
// E-17: records of fields of type consent live in the consent log; consent_id = log ID of the grant.
$f2_pic_rec = 0;
foreach ( PassCaptain\Sales\Consents::for_order( (int) $f2_oid ) as $f2_r ) { if ( (int) $f2_r->ticket_id === (int) $f2_ticket->ticket_id && (int) $f2_r->field_id === (int) $f2_pic && null === $f2_r->withdrawn_at ) { $f2_pic_rec = (int) $f2_r->consent_id; } }
PassCaptain\Sales\Consents::withdraw( (int) $f2_pic_rec, 'portal' );
$f2_ts = wpcap_get_ticket_consent_state( (string) $f2_ticket->public_id );
$f2_te = $f2_by( $f2_ts );
check( 'PC-4b ticket: keys, ticket and order IDs, checkout consents of its order and its own consents', is_array( $f2_ts ) && ReadFacade::TICKET_CONSENT_KEYS === array_keys( $f2_ts ) && (int) $f2_ticket->ticket_id === $f2_ts['ticket_id'] && (string) $f2_ticket->public_id === $f2_ts['ticket_public_id'] && $f2_oid === $f2_ts['order_id'] && (string) $f2_order->public_id === $f2_ts['order_public_id'] && isset( $f2_te['checkout:rules'], $f2_te['checkout:never'] ) );
check( 'PC-4b ticket: withdrawn participant field and field of type consent, unused still never_given', 'withdrawn' === ( $f2_te['participant_field:news']['status'] ?? '' ) && 'withdrawn' === ( $f2_te['consent_field:pic']['status'] ?? '' ) && 'v7' === $f2_te['consent_field:pic']['text_version'] && null !== $f2_te['consent_field:pic']['at'] && 'never_given' === ( $f2_te['consent_field:unused']['status'] ?? '' ) );
check( 'PC-4b: unknown and invalid IDs give null', null === wpcap_get_order_consent_state( 999999999 ) && null === wpcap_get_ticket_consent_state( str_repeat( 'f', 32 ) ) && null === wpcap_get_order_consent_state( 'abc' ) && null === wpcap_get_ticket_consent_state( 0 ) && null === wpcap_get_order_consent_state( array() ) );

// No contact data: marker values (e-mail addresses, names, texts) and the person hashes never appear.
$f2_json = (string) wp_json_encode( array( wpcap_get_order_consent_state( $f2_oid ), $f2_ts, wpcap_get_order_consent_state( $f2_bid ) ) );
$f2_hashes = array_filter( array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT subject_hash FROM {$p}wpcap_consent_log WHERE order_id IN (%d,%d) AND subject_hash<>''", $f2_oid, $f2_bid ) ) ) );
$f2_leaks = array_filter( array_merge( array( 'f2-marker-buyer@example.com', 'f2-marker-attendee@example.com', 'f2-admin@example.com', 'F2MarkerBuyerName', 'F2MarkerAttendeeName', 'F2MarkerText', '@' ), $f2_hashes ), static fn( $m ) => str_contains( $f2_json, $m ) );
check( 'PC-4b: no contact data in the answers (no e-mail, no name, no person hash, no consent text)', array() === $f2_leaks && array() !== $f2_hashes );

// Pure reads: only SELECT/SHOW statements, no SELECT *, tables unchanged, no capability needed.
$GLOBALS['wpcap_test_denied_caps'] = array( 'manage_options', 'wpcap_manage_events', 'wpcap_manage_orders', 'wpcap_view_reports', 'wpcap_scan' );
$f2_sum = static function () use ( $wpdb, $p ) {
	$sums = array();
	foreach ( array( 'wpcap_consent_log', 'wpcap_consent_texts', 'wpcap_consents', 'wpcap_participant_answers', 'wpcap_orders', 'wpcap_tickets' ) as $t ) { $sums[ $t ] = $wpdb->get_row( "CHECKSUM TABLE {$p}{$t}", ARRAY_A )['Checksum'] ?? null; }
	return $sums;
};
$f2_sum_before = $f2_sum();
$f2_actions = count( $GLOBALS['wpcap_test_actions'] ?? array() );
$wpdb->wpcap_log = array();
$f2_reads = array( wpcap_get_order_consent_state( $f2_oid ), wpcap_get_ticket_consent_state( (int) $f2_ticket->ticket_id ) );
$f2_log = $wpdb->wpcap_log;
$wpdb->wpcap_log = null;
$GLOBALS['wpcap_test_denied_caps'] = array();
check( 'PC-4b: reads issue only SELECT/SHOW statements, never SELECT * or a locking read', is_array( $f2_reads[0] ) && is_array( $f2_reads[1] ) && count( $f2_log ) > 0 && array() === array_filter( $f2_log, static fn( $sql ) => 1 !== preg_match( '/^\s*(SELECT|SHOW)\s/i', $sql ) || 1 === preg_match( '/SELECT\s+\*|\.\*|FOR UPDATE|LOCK IN SHARE MODE/i', $sql ) ) );
check( 'PC-4b: no column with contact data is read (subject, e-mail, name, label, text, note, hashes)', array() === array_filter( $f2_log, static fn( $sql ) => 1 === preg_match( '/subject_|_email|_name\b|\blabel\b|consent_text(?!s)|\bnote\b|ip_hash/i', $sql ) ) );
check( 'PC-4b: tables unchanged, no hook fired, no capability needed', $f2_sum_before === $f2_sum() && count( $GLOBALS['wpcap_test_actions'] ?? array() ) === $f2_actions );
check( 'PC-4b: public functions listed (not newer than WPCAP_CONTRACT_VERSION) and documented', isset( PassCaptain\PublicApi::FUNCTIONS['wpcap_get_order_consent_state'], PassCaptain\PublicApi::FUNCTIONS['wpcap_get_ticket_consent_state'] ) && 1 === preg_match( "/^define\\( 'WPCAP_CONTRACT_VERSION', '([^']+)' \\);/m", (string) file_get_contents( WPCAP_PATH . 'pass-captain.php' ), $f2_cv ) && version_compare( PassCaptain\PublicApi::FUNCTIONS['wpcap_get_order_consent_state'], $f2_cv[1], '<=' ) && str_contains( (string) file_get_contents( WPCAP_PATH . 'docs/EXTENSIONS.md' ), '`wpcap_get_ticket_consent_state(' ) );

} finally {
	$f2_set( array( 'checkout_consents' => array() ) );
	$GLOBALS['wpcap_test_user_id'] = 1;
	$GLOBALS['wpcap_test_denied_caps'] = array();
}
