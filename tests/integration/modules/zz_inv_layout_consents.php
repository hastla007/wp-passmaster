<?php
/**
 * SET-PC-14 (invoice layout and mandatory data) and SET-PC-17 (additional consents in the checkout).
 *
 * SET-PC-14: setting invoice_layout (logo, footer, payment term and note, freely named seller identifiers,
 * invoice language, translations) is frozen into the invoice snapshot at issue (only when it has values, so
 * the default keeps the former invoice) and applies to invoice HTML/PDF, corrections and the document API
 * (additive key `layout`); preview in the settings. SET-PC-17: setting checkout_consents (text per language,
 * required flag, order, event selection, active); never pre-ticked; required ones are checked by the server;
 * proof per order (text version, language, time, source) in the consent log, shown on the order detail,
 * exported and erased with the privacy tools, anonymised after the order retention; WooCommerce classic and
 * block checkout. Both settings are marked for legal review (Rechtsprüfung); defaults keep the former
 * behaviour.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

require_once dirname( __DIR__ ) . '/lib/fixtures_shared.php';

use PassCaptain\Admin\SettingsPage;
use PassCaptain\Api\Invoices as InvApi;
use PassCaptain\CheckoutConsents;
use PassCaptain\Consents;
use PassCaptain\InvoiceLayout;
use PassCaptain\Invoices;
use PassCaptain\Integrations\WooCommerce\Attendees as WooAttendees;
use PassCaptain\Integrations\WooCommerce\OrderAdapter as Woo;
use PassCaptain\Mail\Mailer;
use PassCaptain\Orders;
use PassCaptain\Partners\SalesModel;
use PassCaptain\Printing\InvoicePdf;
use PassCaptain\Refunds;
use PassCaptain\Settings;
use PassCaptain\SettingsSchema;

echo "SET-PC-14 invoice layout / SET-PC-17 checkout consents\n";
global $wpdb;
$p = $wpdb->prefix;
CheckoutConsents::register();
$ilc_option = get_option( Settings::OPTION, array() );
$ilc_set = static function ( array $values ) { Settings::update( $values ); Settings::flush(); SettingsSchema::flush(); };
$ilc_set( array( 'checkout_consents' => array(), 'invoice_layout' => InvoiceLayout::defaults(), 'refund_approval_threshold' => 0, 'auto_invoice' => 0, 'require_2fa_for_refunds' => 0, 'service_fee_ticket_minor' => 0, 'service_fee_order_minor' => 0 ) );
$GLOBALS['wpcap_test_user_id'] = 0;
$ilc_locale = Settings::legal_default_locale();

/* ================================================================== Register */

$ilc_defaults = Settings::defaults();
$ilc_wrong = array();
foreach ( array( 'invoice_layout', 'checkout_consents' ) as $ilc_key ) {
	$ilc_entry = SettingsSchema::get( $ilc_key );
	if ( ! $ilc_entry || empty( $ilc_entry['described'] ) || '' === trim( (string) $ilc_entry['help'] ) || empty( $ilc_entry['legal'] ) || 'group' !== $ilc_entry['type'] ) { $ilc_wrong[] = $ilc_key; }
}
check( 'SET-PC-14/-17: both settings registered as groups with label, help and legal flag (Rechtsprüfung)' . ( $ilc_wrong ? ' – ' . implode( ', ', $ilc_wrong ) : '' ), array() === $ilc_wrong );
check( 'SET-PC-14/-17: defaults are the former behaviour (no layout, no consents)', array() === $ilc_defaults['checkout_consents'] && InvoiceLayout::defaults() === $ilc_defaults['invoice_layout'] && ! InvoiceLayout::active( InvoiceLayout::get() ) && array() === CheckoutConsents::all() );
$ilc_sections = SettingsPage::sections();
check( 'SET-PC-14/-17: sections on the invoices tab (layout) and the legal tab (consents)', 'invoices' === ( $ilc_sections['invoice_layout']['tab'] ?? '' ) && 'legal' === ( $ilc_sections['checkout_consents']['tab'] ?? '' ) );

/* ================================================================== SET-PC-17: setting */

$ilc_type = make_type( 0, 10, 0 );
$ilc_event = (int) $wpdb->get_var( "SELECT o.event_id FROM {$p}wpcap_ticket_types tt JOIN {$p}wpcap_occurrences o ON o.occurrence_id=tt.occurrence_id WHERE tt.ticket_type_id=$ilc_type" );
$ilc_type2 = make_type( 0, 10, 0 );
$ilc_event2 = (int) $wpdb->get_var( "SELECT o.event_id FROM {$p}wpcap_ticket_types tt JOIN {$p}wpcap_occurrences o ON o.occurrence_id=tt.occurrence_id WHERE tt.ticket_type_id=$ilc_type2" );

$ilc_bad = CheckoutConsents::sanitize( array(
	array( 'key' => '9bad', 'label' => 'x' ),
	array( 'key' => 'nolabel', 'label' => '  ' ),
	array( 'key' => 'long', 'label' => str_repeat( 'a', 191 ) ),
	array( 'key' => 'ev', 'label' => 'x', 'events' => '999999999' ),
	array( 'key' => 'pos', 'label' => 'x', 'position' => 'eins' ),
	array( 'key' => 'dup', 'label' => 'x' ),
	array( 'key' => 'dup', 'label' => 'y' ),
) );
$ilc_msgs = is_wp_error( $ilc_bad ) ? (array) ( $ilc_bad->get_error_data()['messages'] ?? array() ) : array();
check( 'SET-PC-17 sanitize: every invalid row is reported (key, text, length, event, order, duplicate)', is_wp_error( $ilc_bad ) && 'wpcap_checkout_consents' === $ilc_bad->get_error_code() && 6 === count( $ilc_msgs ) );
$ilc_many = array();
for ( $i = 1; $i <= 21; $i++ ) { $ilc_many[] = array( 'key' => 'c' . $i, 'label' => 'Text ' . $i ); }
check( 'SET-PC-17 sanitize: at most 20 consents', is_wp_error( CheckoutConsents::sanitize( $ilc_many ) ) && is_wp_error( CheckoutConsents::sanitize( 'x' ) ) );
$ilc_clean = CheckoutConsents::sanitize( array(
	array( 'key' => 'rules', 'label' => 'Ich akzeptiere die <b>Hausordnung</b>.', 'translations' => array( 'en_US' => 'I accept the house rules.' ), 'required' => '0', 'position' => '2', 'events' => '', 'active' => '1' ),
	array( 'key' => '', 'label' => '', 'required' => '0', 'active' => '1' ), // Empty form row.
	array( 'key' => '', 'label' => 'Fotos dürfen veröffentlicht werden.', 'required' => '0', 'position' => '1', 'events' => (string) $ilc_event2, 'active' => '1' ),
) );
check( 'SET-PC-17 sanitize: form rows become the canonical map (plain text, sorted by position, key for a row without one, events as ids)',
	is_array( $ilc_clean ) && array( 'consent_1', 'rules' ) === array_keys( $ilc_clean )
	&& 'Ich akzeptiere die Hausordnung.' === $ilc_clean['rules']['label'] && array( 'en_US' => 'I accept the house rules.' ) === $ilc_clean['rules']['translations']
	&& array( $ilc_event2 ) === $ilc_clean['consent_1']['events'] && 0 === $ilc_clean['rules']['required'] && 1 === $ilc_clean['rules']['active'] );
check( 'SET-PC-17 sanitize: the canonical map (import, WP-CLI) passes unchanged', is_array( $ilc_clean ) && $ilc_clean === CheckoutConsents::sanitize( $ilc_clean ) );
check( 'SET-PC-17 register: check_group uses the sanitize callback', is_wp_error( SettingsSchema::check_group( 'checkout_consents', array( array( 'key' => 'Bad Key', 'label' => 'x' ) ) ) ) && is_array( SettingsSchema::check_group( 'checkout_consents', array( array( 'key' => 'ok', 'label' => 'x' ) ) ) ) );

/* ================================================================== SET-PC-17: own checkout */

$ilc_buy = static function ( $email, array $extra = array(), array $internal = array(), $type = null ) use ( $ilc_type ) {
	$GLOBALS['wpcap_test_transients'] = array();
	return Orders::create( array( 'email' => $email, 'items' => array( array( 'ticket_type_id' => $type ?: $ilc_type, 'quantity' => 1 ) ), 'idempotency_key' => 'ilc-' . uniqid( '', true ) ) + $extra, $internal + array( 'skip_rate_limit' => true ) );
};
$ilc_count = static function () use ( $wpdb, $p ) { return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_consent_log WHERE ticket_id=0 AND field_id=0 AND field_key LIKE 'checkout\\_consent:%'" ); };

// No consents configured: nothing rendered, nothing recorded, a payload claim is ignored.
$ilc_before = $ilc_count();
$ilc_none = $ilc_buy( 'ilc-none@example.com', array( 'checkout_consents' => array( 'rules' => '1' ) ) );
check( 'SET-PC-17 off: no box, an order with a claimed consent records nothing', '' === CheckoutConsents::checkout_html( 'wpcap-1', $ilc_event ) && is_array( $ilc_none ) && $ilc_before === $ilc_count() );

$ilc_set( array( 'checkout_consents' => array(
	'rules' => array( 'label' => 'Ich akzeptiere die Hausordnung.', 'translations' => array( 'en_US' => 'I accept the house rules.' ), 'required' => 1, 'position' => 1, 'events' => array(), 'active' => 1 ),
	'photo' => array( 'label' => 'Fotos dürfen veröffentlicht werden.', 'required' => 0, 'position' => 2, 'events' => array(), 'active' => 1 ),
	'other' => array( 'label' => 'Nur für das andere Event.', 'required' => 1, 'position' => 3, 'events' => array( $ilc_event2 ), 'active' => 1 ),
	'off' => array( 'label' => 'Ausgeschaltet.', 'required' => 1, 'position' => 4, 'events' => array(), 'active' => 0 ),
) ) );
$ilc_html = CheckoutConsents::checkout_html( 'wpcap-7', $ilc_event, $ilc_locale );
$ilc_offers = CheckoutConsents::offers( array( $ilc_event ), $ilc_locale );
$ilc_v_rules = $ilc_offers[0]['version'] ?? '';
$ilc_v_photo = $ilc_offers[1]['version'] ?? '';
check( 'SET-PC-17 boxes: in order, only active ones of the event, never pre-ticked, required ones with required, version attribute',
	2 === count( $ilc_offers ) && 'rules' === $ilc_offers[0]['key'] && 'photo' === $ilc_offers[1]['key']
	&& false !== strpos( $ilc_html, 'name="checkout_consent_rules" value="1" data-consent-key="rules" data-consent-version="' . $ilc_v_rules . '" required>' )
	&& false !== strpos( $ilc_html, 'name="checkout_consent_photo" value="1" data-consent-key="photo" data-consent-version="' . $ilc_v_photo . '">' )
	&& false === strpos( $ilc_html, 'checked' ) && false === strpos( $ilc_html, 'checkout_consent_other' ) && false === strpos( $ilc_html, 'checkout_consent_off' )
	&& strpos( $ilc_html, 'checkout_consent_rules' ) < strpos( $ilc_html, 'checkout_consent_photo' ) && false !== strpos( $ilc_html, '<label for="wpcap-7-consent-rules">Ich akzeptiere die Hausordnung.' ) );
check( 'SET-PC-17 text version: SHA-256 of text and purpose, kept as consent text; translation per language', 64 === strlen( $ilc_v_rules ) && $ilc_v_rules === Consents::text_version( 'Ich akzeptiere die Hausordnung.', CheckoutConsents::purpose( 'rules' ) ) && 'I accept the house rules.' === ( CheckoutConsents::offers( array( $ilc_event ), 'en_US' )[0]['label'] ?? '' ) && 'Fotos dürfen veröffentlicht werden.' === ( CheckoutConsents::offers( array( $ilc_event ), 'en_US' )[1]['label'] ?? '' ) );
check( 'SET-PC-17 event selection: the consent of another event is offered there only', array( 'rules', 'photo', 'other' ) === array_column( CheckoutConsents::offers( array( $ilc_event2 ) ), 'key' ) );
$ilc_tpl = (string) file_get_contents( WPCAP_PATH . 'templates/event-card.php' );
check( 'SET-PC-17: the event card renders CheckoutConsents::checkout_html()', false !== strpos( $ilc_tpl, 'CheckoutConsents::checkout_html(' ) );

$ilc_before = $ilc_count();
$ilc_refused = $ilc_buy( 'ilc-refused@example.com', array( 'checkout_consents' => array( 'photo' => $ilc_v_photo ) ) );
check( 'SET-PC-17 server check: an order without a required consent is refused (400, field and key), nothing recorded', is_wp_error( $ilc_refused ) && 'wpcap_consent_required' === $ilc_refused->get_error_code() && 400 === ( $ilc_refused->get_error_data()['status'] ?? 0 ) && 'checkout_consent_rules' === ( $ilc_refused->get_error_data()['field'] ?? '' ) && false !== strpos( $ilc_refused->get_error_message(), 'Hausordnung' ) && $ilc_before === $ilc_count() );
$ilc_refused2 = $ilc_buy( 'ilc-refused2@example.com', array( 'checkout_consents' => array( 'rules' => '1' ) ), array(), $ilc_type2 );
check( 'SET-PC-17 server check: the required consent of the selected event is asked there', is_wp_error( $ilc_refused2 ) && 'checkout_consent_other' === ( $ilc_refused2->get_error_data()['field'] ?? '' ) );

$ilc_t0 = gmdate( 'Y-m-d H:i:s', time() - 5 );
$ilc_ok = $ilc_buy( 'ILC-Yes@Example.com', array( 'checkout_consents' => array( 'rules' => $ilc_v_rules, 'other' => '1' ), 'locale' => $ilc_locale ) );
$ilc_rows = is_array( $ilc_ok ) ? CheckoutConsents::for_order( (int) $ilc_ok['order_id'] ) : array();
$ilc_row = $ilc_rows[0] ?? null;
check( 'SET-PC-17 proof: one row per ticked consent of the order\'s events (other event ignored): key, text version, label, required, source checkout, language, time, e-mail as hash',
	is_array( $ilc_ok ) && 1 === count( $ilc_rows ) && $ilc_row && 'rules' === CheckoutConsents::key_of( $ilc_row ) && $ilc_v_rules === $ilc_row->text_version && 'Ich akzeptiere die Hausordnung.' === $ilc_row->label
	&& 'required' === $ilc_row->note && 'checkout' === $ilc_row->source && 'granted' === $ilc_row->action && $ilc_locale === $ilc_row->locale && $ilc_row->created_at >= $ilc_t0
	&& Consents::subject_hash( 'ilc-yes@example.com' ) === $ilc_row->subject_hash && 0 === (int) $ilc_row->ticket_id );
$ilc_audit = (string) $wpdb->get_var( "SELECT details FROM {$p}wpcap_audit_logs WHERE action='checkout_consent_granted' ORDER BY audit_id DESC LIMIT 1" );
check( 'SET-PC-17 proof: audit entry without the e-mail address', '' !== $ilc_audit && false !== strpos( $ilc_audit, 'rules' ) && false === stripos( $ilc_audit, 'example.com' ) );
check( 'SET-PC-17 proof: consent rows never appear as ticket consents', array() === Consents::history( array( 0 ) ) );

$ilc_both = $ilc_buy( 'ilc-both@example.com', array( 'checkout_consents' => array( 'rules' => $ilc_v_rules, 'photo' => $ilc_v_photo ) ) );
$ilc_both_rows = is_array( $ilc_both ) ? CheckoutConsents::for_order( (int) $ilc_both['order_id'] ) : array();
check( 'SET-PC-17 proof: optional consents are recorded as optional', 2 === count( $ilc_both_rows ) && 'optional' === $ilc_both_rows[1]->note && 'photo' === CheckoutConsents::key_of( $ilc_both_rows[1] ) );

// Page rendered before the text changed: the proof names the version (and text) shown.
$ilc_all = CheckoutConsents::all();
$ilc_all['rules']['label'] = 'Ich akzeptiere die neue Hausordnung.';
$ilc_set( array( 'checkout_consents' => $ilc_all ) );
$ilc_old = $ilc_buy( 'ilc-old@example.com', array( 'checkout_consents' => array( 'rules' => $ilc_v_rules ) ) );
$ilc_new = $ilc_buy( 'ilc-new@example.com', array( 'checkout_consents' => array( 'rules' => '1' ) ) );
$ilc_old_row = is_array( $ilc_old ) ? ( CheckoutConsents::for_order( (int) $ilc_old['order_id'] )[0] ?? null ) : null;
$ilc_new_row = is_array( $ilc_new ) ? ( CheckoutConsents::for_order( (int) $ilc_new['order_id'] )[0] ?? null ) : null;
check( 'SET-PC-17 text version: the shown version is kept, without one the current version is recorded', $ilc_old_row && $ilc_new_row && $ilc_v_rules === $ilc_old_row->text_version && 'Ich akzeptiere die Hausordnung.' === $ilc_old_row->label && $ilc_v_rules !== $ilc_new_row->text_version && 'Ich akzeptiere die neue Hausordnung.' === $ilc_new_row->label );

$ilc_before = $ilc_count();
$ilc_pos = $ilc_buy( 'ilc-pos@example.com', array( 'checkout_consents' => array( 'rules' => '1' ) ), array( 'external' => true, 'key_namespace' => 'pos', 'payment_provider' => 'pos_cash', 'source' => 'pos' ) );
$ilc_comp = $ilc_buy( 'ilc-comp@example.com', array(), array( 'comp' => true ) );
check( 'SET-PC-17 other channels (box office, guest list) are not asked and record nothing', is_array( $ilc_pos ) && is_array( $ilc_comp ) && $ilc_before === $ilc_count() );

/* ------------------------------------------------------------------ Order detail */

ob_start();
do_action( 'wpcap_admin_order_detail', Orders::get( (int) $ilc_both['order_id'] ), array() );
$ilc_admin = (string) ob_get_clean();
check( 'SET-PC-17 order detail: section with text, key, required, source, language and version', false !== strpos( $ilc_admin, 'id="wpcap-checkout-consents"' ) && false !== strpos( $ilc_admin, 'Ich akzeptiere die Hausordnung.' ) && false !== strpos( $ilc_admin, '<code>photo</code>' ) && false !== strpos( $ilc_admin, substr( $ilc_v_photo, 0, 12 ) ) );
ob_start();
CheckoutConsents::render_admin_section( Orders::get( (int) $ilc_none['order_id'] ) );
check( 'SET-PC-17 order detail: nothing for an order without consents', '' === (string) ob_get_clean() );

/* ------------------------------------------------------------------ WooCommerce */

$ilc_wc = woo_t_order( 7951, array( array( $ilc_type, 1, '0.00' ) ) );
$ilc_thrown = '';
try {
	WooAttendees::save_store_api( $ilc_wc, array( 'extensions' => array( 'wpcap' => array( 'attendees' => '', 'checkout_consents' => array( 'photo' => $ilc_v_photo ) ) ) ) );
} catch ( \Exception $e ) { $ilc_thrown = $e->getMessage(); }
check( 'SET-PC-17 WooCommerce block: a missing required consent stops the submission', false !== strpos( $ilc_thrown, 'Hausordnung' ) );
$ilc_v_rules_new = CheckoutConsents::offers( array( $ilc_event ) )[0]['version'] ?? '';
$ilc_thrown = '';
try {
	WooAttendees::save_store_api( $ilc_wc, array( 'extensions' => array( 'wpcap' => array( 'attendees' => '', 'checkout_consents' => array( 'rules' => $ilc_v_rules_new, 'photo' => true, 'other' => '1', 'bogus' => '1' ) ) ) ) );
} catch ( \Exception $e ) { $ilc_thrown = $e->getMessage(); }
$ilc_meta = CheckoutConsents::woo_consents( $ilc_wc );
check( 'SET-PC-17 WooCommerce block: ticked consents offered for the order are stored with version, language, time', '' === $ilc_thrown && is_array( $ilc_meta ) && array( 'rules' => $ilc_v_rules_new, 'photo' => $ilc_v_photo ) === $ilc_meta['items'] && '' !== (string) $ilc_meta['at'] );
$ilc_core = Woo::reserve( $ilc_wc );
$ilc_woo_rows = is_int( $ilc_core ) ? CheckoutConsents::for_order( $ilc_core ) : array();
check( 'SET-PC-17 WooCommerce: the Pass order records the consents with source woocommerce', is_int( $ilc_core ) && 2 === count( $ilc_woo_rows ) && 'woocommerce' === $ilc_woo_rows[0]->source && $ilc_v_rules_new === $ilc_woo_rows[0]->text_version );
$ilc_wc2 = woo_t_order( 7952, array( array( $ilc_type, 1, '0.00' ) ) );
$ilc_before = $ilc_count();
$ilc_core2 = Woo::reserve( $ilc_wc2 );
check( 'SET-PC-17 WooCommerce: without stored consents nothing is recorded (the Woo checkout validates itself)', is_int( $ilc_core2 ) && $ilc_before === $ilc_count() );
$ilc_classic = CheckoutConsents::woo_classic_html( array( $ilc_type => 1 ) );
check( 'SET-PC-17 WooCommerce classic: boxes with version fields, required marked, never pre-ticked', false !== strpos( $ilc_classic, 'name="wpcap_checkout_consents[rules]" value="1" required>' ) && false !== strpos( $ilc_classic, 'name="wpcap_checkout_consents_version[photo]" value="' . $ilc_v_photo . '"' ) && false === strpos( $ilc_classic, 'checked' ) );
$_POST[ CheckoutConsents::WOO_FIELD ] = array( 'photo' => '1', 'Bad' => '1' );
$_POST[ CheckoutConsents::WOO_VERSION_FIELD ] = array( 'photo' => $ilc_v_photo );
$ilc_posted = CheckoutConsents::woo_posted();
$ilc_missing = CheckoutConsents::woo_missing( array( $ilc_type => 1 ), $ilc_posted );
unset( $_POST[ CheckoutConsents::WOO_FIELD ], $_POST[ CheckoutConsents::WOO_VERSION_FIELD ] );
check( 'SET-PC-17 WooCommerce classic: posted boxes read with their version; a missing required one is an error', array( 'photo' => $ilc_v_photo ) === $ilc_posted && is_wp_error( $ilc_missing ) && 'rules' === ( $ilc_missing->get_error_data()['consent'] ?? '' ) && null === CheckoutConsents::woo_missing( array(), array() ) );
$ilc_cart = WooAttendees::cart_data();
check( 'SET-PC-17 WooCommerce block: cart data names the offers', array_key_exists( 'checkout_consents', $ilc_cart ) && is_array( $ilc_cart['checkout_consents'] ) );

/* ------------------------------------------------------------------ Privacy */

$ilc_exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
$ilc_erasers = apply_filters( 'wp_privacy_personal_data_erasers', array() );
check( 'SET-PC-17 privacy: exporter and eraser registered', isset( $ilc_exporters['pass-captain-checkout-consents'], $ilc_erasers['pass-captain-checkout-consents'] ) );
$ilc_export = CheckoutConsents::export( 'ilc-both@example.com' );
$ilc_flat = wp_json_encode( $ilc_export['data'] );
check( 'SET-PC-17 privacy export: every consent with text, key, version and order', 2 === count( $ilc_export['data'] ) && false !== strpos( $ilc_flat, 'Fotos d' ) && false !== strpos( $ilc_flat, $ilc_v_photo ) && false !== strpos( $ilc_flat, (string) Orders::get( (int) $ilc_both['order_id'] )->public_id ) && array() === CheckoutConsents::export( 'ilc-nobody@example.com' )['data'] );
$ilc_erase = CheckoutConsents::erase( 'ilc-both@example.com' );
check( 'SET-PC-17 privacy erasure: the rows lose the person reference, the proof stays', 2 === $ilc_erase['items_removed'] && array() === CheckoutConsents::export( 'ilc-both@example.com' )['data'] && 2 === count( CheckoutConsents::for_order( (int) $ilc_both['order_id'] ) ) );
$ilc_old_hash = Consents::subject_hash( 'ilc-retention@example.com' );
$wpdb->insert( "{$p}wpcap_consent_log", array( 'ticket_id' => 0, 'order_id' => 0, 'field_id' => 0, 'field_key' => 'checkout_consent:rules', 'text_id' => 0, 'text_version' => $ilc_v_rules, 'action' => 'granted', 'source' => 'checkout', 'locale' => 'de_DE', 'subject_hash' => $ilc_old_hash, 'ip_hash' => 'ip', 'created_at' => '2001-01-01 10:00:00' ) );
$ilc_anon = CheckoutConsents::retention( time() );
check( 'SET-PC-17 retention: rows older than the order retention lose the person reference, recent ones stay', $ilc_anon >= 1 && 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_consent_log WHERE subject_hash=%s", $ilc_old_hash ) ) && 1 === count( CheckoutConsents::export( 'ilc-yes@example.com' )['data'] ) );

/* ------------------------------------------------------------------ Settings screen */

ob_start();
SettingsPage::render( 'legal' );
$ilc_legal = (string) ob_get_clean();
check( 'SET-PC-17 settings screen: table with the consents and empty rows', false !== strpos( $ilc_legal, 'id="wpcap-set-checkout_consents"' ) && false !== strpos( $ilc_legal, 'name="checkout_consents[0][key]"' ) && false !== strpos( $ilc_legal, 'value="rules"' ) );

/* ================================================================== SET-PC-14: invoice layout */

$ilc_set( array( 'checkout_consents' => array() ) );
$ilc_paid = static function ( $email, $type ) {
	wpcap_test_reset_transients();
	$order = Orders::create( array( 'email' => $email, 'items' => array( array( 'ticket_type_id' => $type, 'quantity' => 2 ) ), 'idempotency_key' => 'ilc-' . wp_generate_uuid4() ) );
	if ( is_wp_error( $order ) ) { return array( 0, null ); }
	Orders::confirm_manual_payment( $order['order_id'] );
	$invoice = Invoices::issue_for_order( $order['order_id'] );
	return array( (int) $order['order_id'], is_array( $invoice ) ? (int) $invoice['invoice_id'] : 0 );
};
$ilc_snapshot = static function ( $invoice_id ) use ( $wpdb, $p ) { return (array) json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT buyer_snapshot FROM {$p}wpcap_invoices WHERE invoice_id=%d", $invoice_id ) ), true ); };
$ilc_ptype = make_type( 100, 10, 2500 );

// Default: invoice as before.
list( $ilc_o0, $ilc_i0 ) = $ilc_paid( 'ilc-inv0@example.com', $ilc_ptype );
$ilc_html0 = $ilc_i0 ? Invoices::render_html( $ilc_i0 ) : '';
$ilc_api0 = $ilc_i0 ? InvApi::get( $ilc_i0 ) : null;
check( 'SET-PC-14 default: no layout in the snapshot, no footer/terms in the view, API layout null', $ilc_i0 > 0 && ! array_key_exists( 'layout', $ilc_snapshot( $ilc_i0 ) ) && false === strpos( $ilc_html0, 'wpcap-invoice-footer' ) && false === strpos( $ilc_html0, 'wpcap-payment-terms' ) && is_array( $ilc_api0 ) && array_key_exists( 'layout', $ilc_api0 ) && null === $ilc_api0['layout'] );

// Sanitize.
$ilc_lbad = InvoiceLayout::sanitize( array( 'logo' => '4712', 'payment_days' => '400', 'footer' => str_repeat( 'x', 1001 ), 'seller_ids' => array( array( 'label' => 'HRB', 'value' => '' ) ), 'language' => 'xx_YY_bad' ) );
$ilc_lmsgs = is_wp_error( $ilc_lbad ) ? (array) ( $ilc_lbad->get_error_data()['messages'] ?? array() ) : array();
check( 'SET-PC-14 sanitize: logo, term, length, half identifier and language are reported', is_wp_error( $ilc_lbad ) && 'wpcap_invoice_layout' === $ilc_lbad->get_error_code() && 5 === count( $ilc_lmsgs ) );
$ilc_png = WPCAP_PATH . 'assets/offline-scanner/icon-192.png';
$ilc_logo_file = static function ( $file, $id ) use ( $ilc_png ) { return 4721 === (int) $id ? $ilc_png : $file; };
add_filter( 'wpcap_print_logo_file', $ilc_logo_file, 10, 2 );
PassCaptain\Printing\Templates::reset_logos();
$ilc_layout = InvoiceLayout::sanitize( array(
	'logo' => '4721',
	'footer' => "Beispiel GmbH · Musterweg 1\r\nBank: IBAN DE00 0000 0000 0000 0000 00",
	'payment_days' => '14',
	'payment_note' => '',
	'seller_ids' => array( array( 'label' => 'Handelsregister', 'value' => 'HRB 12345, AG Musterstadt' ), array( 'label' => '', 'value' => '' ), array( 'label' => 'Geschäftsführung', 'value' => 'Erika Muster' ) ),
	'language' => '',
	'translations' => array( 'en_US' => array( 'footer' => 'Example Ltd', 'payment_note' => 'Please pay {invoice_number} by {due_date}.' ) ),
) );
check( 'SET-PC-14 sanitize: canonical form (line breaks, empty identifier rows dropped, translations per language)', is_array( $ilc_layout ) && 4721 === $ilc_layout['logo'] && 14 === $ilc_layout['payment_days'] && 2 === count( $ilc_layout['seller_ids'] ) && "Beispiel GmbH · Musterweg 1\nBank: IBAN DE00 0000 0000 0000 0000 00" === $ilc_layout['footer'] && 'Example Ltd' === ( $ilc_layout['translations']['en_US']['footer'] ?? '' ) );
$ilc_set( array( 'invoice_layout' => $ilc_layout ) );

list( $ilc_o1, $ilc_i1 ) = $ilc_paid( 'ilc-inv1@example.com', $ilc_ptype );
$ilc_snap1 = $ilc_snapshot( $ilc_i1 );
$ilc_frozen = (array) ( $ilc_snap1['layout'] ?? array() );
$ilc_issued = (string) $wpdb->get_var( $wpdb->prepare( "SELECT issued_at FROM {$p}wpcap_invoices WHERE invoice_id=%d", $ilc_i1 ) );
$ilc_due = gmdate( 'Y-m-d', strtotime( wp_date( 'Y-m-d', strtotime( $ilc_issued . ' UTC' ), PassCaptain\Frontend\Format::site_timezone() ) . ' 12:00:00 UTC' ) + 14 * DAY_IN_SECONDS );
check( 'SET-PC-14 issue: the layout is frozen into the invoice (logo, footer, term with due date, identifiers)', $ilc_i1 > 0 && 4721 === ( $ilc_frozen['logo'] ?? 0 ) && $ilc_layout['footer'] === ( $ilc_frozen['footer'] ?? '' ) && 14 === ( $ilc_frozen['payment_days'] ?? 0 ) && $ilc_due === ( $ilc_frozen['due_date'] ?? '' ) && 2 === count( $ilc_frozen['seller_ids'] ?? array() ) && '' === ( $ilc_frozen['locale'] ?? 'x' ) );

$ilc_html1 = Invoices::render_html( $ilc_i1 );
$ilc_terms = InvoiceLayout::payment_text( InvoiceLayout::of( $ilc_snap1 ), 'x' );
check( 'SET-PC-14 HTML: identifiers, payment term, footer (escaped, line breaks kept)', false !== strpos( $ilc_html1, 'Handelsregister: HRB 12345, AG Musterstadt' ) && false !== strpos( $ilc_html1, 'Geschäftsführung: Erika Muster' ) && false !== strpos( $ilc_html1, '<p class="wpcap-payment-terms">' . esc_html( $ilc_terms ) ) && false !== strpos( $ilc_terms, '14' ) && false !== strpos( $ilc_html1, '<footer class="wpcap-invoice-footer">Beispiel GmbH · Musterweg 1' . "\n" . 'Bank: IBAN' ) );
$ilc_pdf1 = wpcap_pdf_plain( InvoicePdf::render( $ilc_i1 ) );
check( 'SET-PC-14 PDF: identifiers, payment term, footer lines and logo image', str_starts_with( InvoicePdf::render( $ilc_i1 ), '%PDF' ) && false !== strpos( $ilc_pdf1, 'Handelsregister: HRB 12345, AG Musterstadt' ) && false !== strpos( $ilc_pdf1, 'Bank: IBAN DE00' ) && false !== strpos( $ilc_pdf1, 'Beispiel GmbH' ) && false !== strpos( $ilc_pdf1, 'Zahlungsziel: 14 Tage' ) && false !== strpos( $ilc_pdf1, "\nBI /W " ) );
$ilc_pdf0 = wpcap_pdf_plain( InvoicePdf::render( $ilc_i0 ) );
check( 'SET-PC-14 PDF: an invoice issued without layout keeps the former document', false === strpos( $ilc_pdf0, 'Handelsregister' ) && false === strpos( $ilc_pdf0, "\nBI /W " ) );

// A later change of the setting leaves the issued invoice unchanged.
$ilc_set( array( 'invoice_layout' => array_merge( $ilc_layout, array( 'footer' => 'Neue Fußzeile', 'seller_ids' => array() ) ) ) );
$ilc_html1b = Invoices::render_html( $ilc_i1 );
check( 'SET-PC-14: changing the setting does not change an issued invoice', false !== strpos( $ilc_html1b, 'Handelsregister: HRB 12345' ) && false === strpos( $ilc_html1b, 'Neue Fußzeile' ) && $ilc_snap1 === $ilc_snapshot( $ilc_i1 ) );
$ilc_set( array( 'invoice_layout' => $ilc_layout ) );

// Document API (additive key) and correction.
$ilc_api1 = InvApi::get( $ilc_i1 );
$ilc_al = is_array( $ilc_api1 ) ? $ilc_api1['layout'] : null;
check( 'SET-PC-14 API: layout with language, logo id, footer, term, due date, printed terms and identifiers', is_array( $ilc_al ) && 4721 === $ilc_al['logo_id'] && 14 === $ilc_al['payment_days'] && $ilc_due === $ilc_al['due_date'] && $ilc_terms !== '' && '' !== $ilc_al['payment_terms'] && array( 'label' => 'Handelsregister', 'value' => 'HRB 12345, AG Musterstadt' ) === $ilc_al['seller_identifiers'][0] && '' === $ilc_al['language'] );
$ilc_ticket = tickets( $ilc_o1 )[0] ?? null;
$ilc_refund = $ilc_ticket ? Refunds::request( $ilc_o1, array( (int) $ilc_ticket->ticket_id ), 'SET-PC-14', 'ilc-r1', array( 'system' => true ) ) : null;
$ilc_credit = is_array( $ilc_refund ) && ! empty( $ilc_refund['refund_id'] ) ? Invoices::credit_note_for_refund( (int) $ilc_refund['refund_id'] ) : null;
if ( is_array( $ilc_credit ) ) {
	$ilc_capi = InvApi::get( (int) $ilc_credit['credit_note_id'], 'correction' );
	check( 'SET-PC-14 API correction: the layout of its invoice without payment term', is_array( $ilc_capi ) && is_array( $ilc_capi['layout'] ) && 4721 === $ilc_capi['layout']['logo_id'] && 0 === $ilc_capi['layout']['payment_days'] && '' === $ilc_capi['layout']['payment_terms'] && 2 === count( $ilc_capi['layout']['seller_identifiers'] ) );
	$ilc_cpdf = wpcap_pdf_plain( InvoicePdf::render( $ilc_i1, (int) $ilc_credit['credit_note_id'] ) );
	check( 'SET-PC-14 PDF correction: identifiers and footer of its invoice', false !== strpos( $ilc_cpdf, 'Handelsregister: HRB 12345' ) && false !== strpos( $ilc_cpdf, 'Bank: IBAN DE00' ) );
	check( 'SET-PC-14 HTML: the correction on the invoice view keeps the footer', false !== strpos( Invoices::render_html( $ilc_i1 ), 'wpcap-invoice-footer' ) );
} else {
	check( 'SET-PC-14: refund with correction created for the test', false );
}

// Language: fixed language with its translation; agent model without seller data.
$ilc_en = InvoiceLayout::for_invoice( (object) array( 'locale' => 'fr_FR' ), SalesModel::OWN_NAME, '2026-12-07 10:00:00', array_merge( $ilc_layout, array( 'language' => 'en_US' ) ) );
$ilc_order_lang = InvoiceLayout::for_invoice( (object) array( 'locale' => 'en_US' ), SalesModel::OWN_NAME, '2026-12-07 10:00:00', array_merge( $ilc_layout, array( 'language' => 'order' ) ) );
check( 'SET-PC-14 language: fixed language or the order language selects the translation; due date in calendar days', is_array( $ilc_en ) && 'en_US' === $ilc_en['locale'] && 'Example Ltd' === $ilc_en['footer'] && 'Please pay {invoice_number} by {due_date}.' === $ilc_en['payment_note'] && '2026-12-21' === $ilc_en['due_date'] && is_array( $ilc_order_lang ) && 'en_US' === $ilc_order_lang['locale'] );
check( 'SET-PC-14 payment note placeholders', 'Please pay RE-1 by ' . InvoiceLayout::due_date_text( $ilc_en ) . '.' === InvoiceLayout::payment_text( $ilc_en, 'RE-1' ) && '' !== InvoiceLayout::due_date_text( $ilc_en ) );
$ilc_seen = InvoiceLayout::in_locale( $ilc_en, static function () { return Mailer::active_locale(); } );
check( 'SET-PC-14 language: the document is rendered in the layout language', 'en_US' === $ilc_seen && 'x' === InvoiceLayout::in_locale( InvoiceLayout::of( array() ), static function () { return 'x'; } ) );
$ilc_agent = InvoiceLayout::for_invoice( (object) array(), SalesModel::AGENT, '2026-12-07 10:00:00', $ilc_layout );
check( 'SET-PC-14 agent model: only language and payment term, no logo, footer or seller identifiers of the platform', is_array( $ilc_agent ) && 0 === $ilc_agent['logo'] && '' === $ilc_agent['footer'] && array() === $ilc_agent['seller_ids'] && 14 === $ilc_agent['payment_days'] );

// Preview.
$ilc_prev = InvoiceLayout::preview_data();
$ilc_prev_html = Invoices::render_document( $ilc_prev['invoice'], $ilc_prev['lines'], array(), $ilc_prev['snapshot'], array(), true );
$ilc_prev_pdf = InvoicePdf::render_document( $ilc_prev['invoice'], $ilc_prev['lines'], array(), $ilc_prev['snapshot'] );
check( 'SET-PC-14 preview: sample invoice with the current layout (HTML and PDF), nothing stored', isset( $ilc_prev['snapshot']['layout'] ) && false !== strpos( $ilc_prev_html, 'Handelsregister: HRB 12345' ) && false !== strpos( $ilc_prev_html, 'wpcap-invoice-footer' ) && str_starts_with( $ilc_prev_pdf, '%PDF' ) && false !== strpos( wpcap_pdf_plain( $ilc_prev_pdf ), 'Bank: IBAN DE00' ) && 0 === (int) $ilc_prev['invoice']->invoice_id );
check( 'SET-PC-14 preview: admin-post action with nonce', false !== strpos( InvoiceLayout::preview_url( 'pdf' ), 'action=wpcap_invoice_layout_preview' ) && false !== strpos( InvoiceLayout::preview_url( 'pdf' ), 'format=pdf' ) && false !== strpos( (string) file_get_contents( WPCAP_PATH . 'src/Invoices.php' ), "'admin_post_wpcap_invoice_layout_preview', array( InvoiceLayout::class, 'handle_preview' )" ) );
ob_start();
SettingsPage::render( 'invoices' );
$ilc_inv_html = (string) ob_get_clean();
check( 'SET-PC-14 settings screen: layout fields and preview links', false !== strpos( $ilc_inv_html, 'id="wpcap-set-invoice_layout"' ) && false !== strpos( $ilc_inv_html, 'name="invoice_layout[seller_ids][0][label]"' ) && false !== strpos( $ilc_inv_html, 'wpcap_invoice_layout_preview' ) );

remove_filter( 'wpcap_print_logo_file', $ilc_logo_file, 10 );
PassCaptain\Printing\Templates::reset_logos();

/* ------------------------------------------------------------------ Docs */

$ilc_docs = (string) file_get_contents( WPCAP_PATH . 'docs/EXTENSIONS.md' );
check( 'SET-PC-14/-17 documented: API key layout, cart data / payload checkout_consents, error code', false !== strpos( $ilc_docs, 'seller_identifiers' ) && false !== strpos( $ilc_docs, 'checkout_consents' ) && false !== strpos( $ilc_docs, 'wpcap_consent_required' ) );

update_option( Settings::OPTION, $ilc_option );
Settings::flush();
SettingsSchema::flush();
$GLOBALS['wpcap_test_user_id'] = 1;
