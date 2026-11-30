<?php
/**
 * Marketing opt-in at purchase (owner decision 30.11.2026, suite F-13/S11; PassCaptain\MarketingConsent).
 *
 * Setting off: no checkbox, no record. Setting on: optional, never pre-ticked checkbox in the own checkout;
 * an order with the opt-in records the proof (order, text version, language, time, source, keyed e-mail
 * hash) in the consent log, an order without it records nothing. Public API: wpcap_has_marketing_consent(),
 * wpcap_withdraw_marketing_consent() (idempotent, audit without the address), action
 * wpcap_marketing_consent_changed. WooCommerce opt-in, Workflow Captain bridge (consent filter and
 * unsubscribe action), order portal button, privacy export/erasure and retention.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

require_once dirname( __DIR__ ) . '/lib/fixtures_shared.php';
require_once WPCAP_PATH . 'src/functions.php'; // Public functions (loaded by earlier modules in a full run).

use PassCaptain\Admin\SettingsPage;
use PassCaptain\Consents;
use PassCaptain\Integrations\WooCommerce\Attendees as WooAttendees;
use PassCaptain\Integrations\WooCommerce\OrderAdapter as Woo;
use PassCaptain\Integrations\WorkflowCaptain\Consent as WorkflowConsent;
use PassCaptain\MarketingConsent;
use PassCaptain\Orders;
use PassCaptain\PublicApi;
use PassCaptain\Settings;
use PassCaptain\SettingsSchema;

if ( ! function_exists( 'wp_create_nonce' ) ) { function wp_create_nonce( $a = -1 ) { return 'n'; } }
if ( ! function_exists( 'wp_verify_nonce' ) ) { function wp_verify_nonce( $n, $a = -1 ) { return 'n' === $n ? 1 : false; } }
if ( ! function_exists( 'get_userdata' ) ) {
	function get_userdata( $id ) {
		foreach ( $GLOBALS['wpcap_test_users'] ?? array() as $user ) { if ( (int) $user->ID === (int) $id ) { return $user; } }
		return (object) array( 'ID' => $id, 'display_name' => 'Staff ' . $id );
	}
}
if ( ! class_exists( 'Wpcap_Test_Optin_User' ) ) {
	class Wpcap_Test_Optin_User {
		public $ID;
		public $user_email;
		public $display_name = 'Optin';
		public function __construct( $id, $email ) { $this->ID = $id; $this->user_email = $email; }
		public function has_cap( $cap ) { return false; }
	}
}

echo "Marketing opt-in at purchase (MarketingConsent)\n";
global $wpdb;
$p = $wpdb->prefix;
MarketingConsent::register();
$mo_option = get_option( Settings::OPTION, array() );
$mo_set = static function ( array $values ) { Settings::update( $values ); Settings::flush(); SettingsSchema::flush(); };
$mo_set( array( 'marketing_optin' => 0, 'marketing_optin_text' => '' ) );
$GLOBALS['wpcap_test_user_id'] = 0;
$mo_changes = array();
add_action( 'wpcap_marketing_consent_changed', static function ( $hash, $granted, $context ) use ( &$mo_changes ) { $mo_changes[] = array( $hash, $granted, $context ); }, 10, 3 );

$mo_type = make_type( 0, 10, 0 );
$mo_event = (int) $wpdb->get_var( "SELECT o.event_id FROM {$p}wpcap_ticket_types tt JOIN {$p}wpcap_occurrences o ON o.occurrence_id=tt.occurrence_id WHERE tt.ticket_type_id=$mo_type" );
$mo_buy = static function ( $email, array $extra = array(), array $internal = array() ) use ( $mo_type ) {
	$GLOBALS['wpcap_test_transients'] = array();
	return Orders::create( array( 'email' => $email, 'items' => array( array( 'ticket_type_id' => $mo_type, 'quantity' => 1 ) ), 'idempotency_key' => 'mo-' . uniqid( '', true ) ) + $extra, $internal + array( 'skip_rate_limit' => true ) );
};
$mo_rows = static function ( $email = null ) use ( $wpdb, $p ) {
	$sql = "SELECT * FROM {$p}wpcap_consent_log WHERE ticket_id=0 AND field_id=0 AND field_key='marketing'";
	if ( null !== $email ) { $sql .= $wpdb->prepare( ' AND subject_hash=%s', Consents::subject_hash( $email ) ); }
	return $wpdb->get_results( $sql . ' ORDER BY log_id' );
};
$mo_count = static function () use ( $mo_rows ) { return count( $mo_rows() ); };

/* ------------------------------------------------------------------ Setting */

$mo_defaults = Settings::defaults();
$mo_entry = SettingsSchema::get( 'marketing_optin' );
$mo_entry_text = SettingsSchema::get( 'marketing_optin_text' );
check( 'MO setting: off by default, own label text empty (built-in text), both marked for legal review (Rechtsprüfung)', 0 === $mo_defaults['marketing_optin'] && '' === $mo_defaults['marketing_optin_text'] && ! empty( $mo_entry['legal'] ) && ! empty( $mo_entry_text['legal'] ) && ! empty( $mo_entry['described'] ) && '' !== trim( (string) $mo_entry['help'] ) && 'legal' === ( $mo_entry['tab'] ?? '' ) );
check( 'MO setting: the label text has translations per language (legal_texts)', in_array( 'marketing_optin_text', Settings::TEXT_KEYS, true ) && ! in_array( 'marketing_optin_text', Settings::LEGAL_KEYS, true ) );
check( 'MO built-in text: German "du" form with the unsubscribe hint', 'Ja, ich möchte per E-Mail über künftige Veranstaltungen informiert werden. Abmelden ist jederzeit möglich.' === MarketingConsent::text( Settings::legal_default_locale() ) );

/* ------------------------------------------------------------------ Off */

$mo_before = $mo_count();
check( 'MO off: no checkbox in the checkout', '' === MarketingConsent::checkout_html( 'wpcap-x' ) && ! MarketingConsent::enabled() );
$mo_off = $mo_buy( 'mo-off@example.com', array( 'marketing_optin' => true ) );
check( 'MO off: an order whose request claims an opt-in records nothing', is_array( $mo_off ) && $mo_before === $mo_count() && ! wpcap_has_marketing_consent( 'mo-off@example.com' ) );
$mo_card_off = PassCaptain\PublicEvents::render_shortcode( array( 'event' => $mo_event ) );
check( 'MO off: the event card has no marketing checkbox', false === strpos( (string) $mo_card_off, 'name="marketing_optin"' ) );

/* ------------------------------------------------------------------ On: checkbox */

$mo_set( array( 'marketing_optin' => 1 ) );
$mo_locale = Settings::legal_default_locale();
$mo_html = MarketingConsent::checkout_html( 'wpcap-9', $mo_locale );
$mo_version = MarketingConsent::version( $mo_locale );
check( 'MO on: checkbox rendered, unchecked, not required, label bound to it, hidden text version', false !== strpos( $mo_html, 'type="checkbox" name="marketing_optin" value="1">' ) && false === strpos( $mo_html, 'checked' ) && false === strpos( $mo_html, 'required' ) && false !== strpos( $mo_html, 'id="wpcap-9-marketing"' ) && false !== strpos( $mo_html, '<label for="wpcap-9-marketing">Ja, ich möchte per E-Mail' ) && false !== strpos( $mo_html, 'name="marketing_optin_version" value="' . $mo_version . '"' ) );
check( 'MO on: the text version is the SHA-256 of label and purpose, stored as consent text (field 0)', 64 === strlen( $mo_version ) && $mo_version === Consents::text_version( MarketingConsent::text( $mo_locale ), MarketingConsent::PURPOSE ) && 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_consent_texts WHERE field_id=0 AND text_version=%s", $mo_version ) ) );
$mo_card = (string) PassCaptain\PublicEvents::render_shortcode( array( 'event' => $mo_event ) );
if ( false !== strpos( $mo_card, 'wpcap-submit' ) ) {
	check( 'MO on: the event card shows the checkbox before the order button, unchecked', false !== strpos( $mo_card, 'name="marketing_optin"' ) && strpos( $mo_card, 'name="marketing_optin"' ) < strpos( $mo_card, 'wpcap-submit' ) && false === strpos( $mo_card, 'name="marketing_optin" value="1" checked' ) );
} else {
	echo "  note MO: event card without order form in this environment; checkbox checked through checkout_html()\n";
}
$mo_tpl = (string) file_get_contents( WPCAP_PATH . 'templates/event-card.php' );
check( 'MO on: the template renders MarketingConsent::checkout_html()', false !== strpos( $mo_tpl, 'MarketingConsent::checkout_html(' ) );

/* ------------------------------------------------------------------ On: orders */

$mo_before = $mo_count();
$mo_none = $mo_buy( 'mo-none@example.com', array( 'marketing_optin' => false, 'marketing_optin_version' => $mo_version ) );
check( 'MO order without opt-in: nothing recorded', is_array( $mo_none ) && $mo_before === $mo_count() && ! wpcap_has_marketing_consent( 'mo-none@example.com' ) );

$mo_changes = array();
$mo_t0 = gmdate( 'Y-m-d H:i:s', time() - 5 );
$mo_yes = $mo_buy( 'MO-Yes@Example.com', array( 'marketing_optin' => '1', 'marketing_optin_version' => $mo_version, 'locale' => $mo_locale ) );
$mo_row = $mo_rows( 'mo-yes@example.com' )[0] ?? null;
$mo_label = $mo_row ? (string) $wpdb->get_var( $wpdb->prepare( "SELECT label FROM {$p}wpcap_consent_texts WHERE text_id=%d", (int) $mo_row->text_id ) ) : '';
check( 'MO order with opt-in: proof recorded (order, granted, source checkout, text version, language, UTC time, e-mail as keyed hash)', is_array( $mo_yes ) && $mo_row && (int) $mo_row->order_id === (int) $mo_yes['order_id'] && 'granted' === $mo_row->action && 'checkout' === $mo_row->source && $mo_version === $mo_row->text_version && $mo_locale === $mo_row->locale && $mo_row->created_at >= $mo_t0 && 64 === strlen( (string) $mo_row->subject_hash ) && false === stripos( (string) $mo_row->subject_hash, 'example' ) );
check( 'MO order with opt-in: the exact label shown is kept with the version', MarketingConsent::text( $mo_locale ) === $mo_label );
check( 'MO hook wpcap_marketing_consent_changed( hash, true, context ) fired once', 1 === count( $mo_changes ) && Consents::subject_hash( 'mo-yes@example.com' ) === $mo_changes[0][0] && true === $mo_changes[0][1] && (int) $mo_yes['order_id'] === $mo_changes[0][2]['order_id'] && 'checkout' === $mo_changes[0][2]['source'] && $mo_version === $mo_changes[0][2]['text_version'] );
$mo_audit = (string) $wpdb->get_var( "SELECT details FROM {$p}wpcap_audit_logs WHERE action='marketing_consent_granted' ORDER BY audit_id DESC LIMIT 1" );
check( 'MO audit entry without the e-mail address in clear', '' !== $mo_audit && false === stripos( $mo_audit, 'mo-yes' ) && false === stripos( $mo_audit, 'example.com' ) );
check( 'MO has_consent: true for the address (case-insensitive), false for others and invalid input', wpcap_has_marketing_consent( 'mo-yes@example.com' ) && wpcap_has_marketing_consent( ' MO-YES@example.com ' ) && ! wpcap_has_marketing_consent( 'mo-other@example.com' ) && ! wpcap_has_marketing_consent( '' ) && ! wpcap_has_marketing_consent( 'no-address' ) );

$mo_before = $mo_count();
$mo_pos = $mo_buy( 'mo-pos@example.com', array( 'marketing_optin' => true ), array( 'external' => true, 'key_namespace' => 'pos', 'payment_provider' => 'pos_cash', 'source' => 'pos' ) );
$mo_comp = $mo_buy( 'mo-comp@example.com', array( 'marketing_optin' => true ), array( 'comp' => true ) );
check( 'MO other channels (box office, guest list) record no opt-in from the payload', is_array( $mo_pos ) && $mo_before === $mo_count() && ! wpcap_has_marketing_consent( 'mo-pos@example.com' ) && ! wpcap_has_marketing_consent( 'mo-comp@example.com' ) );

// A page rendered before the text changed: the record keeps the version (and text) that was shown.
$mo_set( array( 'marketing_optin_text' => 'Ja, schickt mir Neuigkeiten.' ) );
$mo_new_version = MarketingConsent::version( $mo_locale );
$mo_old = $mo_buy( 'mo-old@example.com', array( 'marketing_optin' => true, 'marketing_optin_version' => $mo_version, 'locale' => $mo_locale ) );
$mo_new = $mo_buy( 'mo-new@example.com', array( 'marketing_optin' => true, 'locale' => $mo_locale ) );
check( 'MO text version: a changed text is a new version; the record names the version shown, without one the current one', $mo_new_version !== $mo_version && $mo_version === ( $mo_rows( 'mo-old@example.com' )[0]->text_version ?? '' ) && $mo_new_version === ( $mo_rows( 'mo-new@example.com' )[0]->text_version ?? '' ) );
$mo_set( array( 'legal_texts' => SettingsPage::sanitize_legal_texts( array( 'en_US' => array( 'marketing_optin_text' => 'Yes, <b>keep me posted</b> by e-mail.' ) ) ) ) );
check( 'MO translation per language (plain text); other languages fall back to the default language', 'Yes, keep me posted by e-mail.' === MarketingConsent::text( 'en_US' ) && 'Ja, schickt mir Neuigkeiten.' === MarketingConsent::text( 'fr_FR' ) && MarketingConsent::version( 'en_US' ) !== $mo_new_version );
$mo_set( array( 'marketing_optin_text' => '', 'legal_texts' => is_array( $mo_option['legal_texts'] ?? null ) ? $mo_option['legal_texts'] : array() ) );

/* ------------------------------------------------------------------ Withdrawal */

$mo_changes = array();
$mo_w = wpcap_withdraw_marketing_consent( 'mo-yes@example.com', array( 'source' => 'api', 'note' => 'per Telefon' ) );
$mo_last = $mo_rows( 'mo-yes@example.com' );
$mo_last = end( $mo_last );
check( 'MO withdraw: true, state false, withdrawal row with time and the version of the grant', true === $mo_w && ! wpcap_has_marketing_consent( 'mo-yes@example.com' ) && 'withdrawn' === $mo_last->action && 'api' === $mo_last->source && $mo_version === $mo_last->text_version && '' !== (string) $mo_last->created_at );
check( 'MO withdraw: hook with granted=false', 1 === count( $mo_changes ) && false === $mo_changes[0][1] && 'api' === $mo_changes[0][2]['source'] );
$mo_before = $mo_count();
check( 'MO withdraw is idempotent: true again, no second row, no hook', true === wpcap_withdraw_marketing_consent( 'mo-yes@example.com' ) && true === wpcap_withdraw_marketing_consent( 'mo-never@example.com' ) && $mo_before === $mo_count() && 1 === count( $mo_changes ) );
$mo_bad = wpcap_withdraw_marketing_consent( 'not-an-address' );
check( 'MO withdraw: an invalid address is a WP_Error', is_wp_error( $mo_bad ) && 'wpcap_marketing_invalid_email' === $mo_bad->get_error_code() );
$mo_audit = (string) $wpdb->get_var( "SELECT details FROM {$p}wpcap_audit_logs WHERE action='marketing_consent_withdrawn' ORDER BY audit_id DESC LIMIT 1" );
check( 'MO withdraw audit: person only as shortened hash', '' !== $mo_audit && false === stripos( $mo_audit, 'mo-yes' ) && false !== strpos( $mo_audit, substr( Consents::subject_hash( 'mo-yes@example.com' ), 0, 16 ) ) );
$mo_again = $mo_buy( 'mo-yes@example.com', array( 'marketing_optin' => true ) );
check( 'MO a new opt-in in a later order grants again (own proof row)', is_array( $mo_again ) && wpcap_has_marketing_consent( 'mo-yes@example.com' ) && 3 === count( $mo_rows( 'mo-yes@example.com' ) ) );

/* ------------------------------------------------------------------ Public API registration */

check( 'MO public functions registered with contract 1.7.0', function_exists( 'wpcap_has_marketing_consent' ) && function_exists( 'wpcap_withdraw_marketing_consent' ) && '1.7.0' === ( PublicApi::FUNCTIONS['wpcap_has_marketing_consent'] ?? '' ) && '1.7.0' === ( PublicApi::FUNCTIONS['wpcap_withdraw_marketing_consent'] ?? '' ) );
$mo_docs = (string) file_get_contents( WPCAP_PATH . 'docs/EXTENSIONS.md' ) . (string) file_get_contents( WPCAP_PATH . 'docs/HOOKS.md' );
check( 'MO documented: functions and action in docs/EXTENSIONS.md / docs/HOOKS.md', false !== strpos( $mo_docs, '`wpcap_has_marketing_consent(' ) && false !== strpos( $mo_docs, '`wpcap_withdraw_marketing_consent(' ) && false !== strpos( $mo_docs, 'wpcap_marketing_consent_changed' ) );

/* ------------------------------------------------------------------ WooCommerce */

$mo_wc = woo_t_order( 7921, array( array( $mo_type, 1, '0.00' ) ) );
WooAttendees::save_store_api( $mo_wc, array( 'extensions' => array( 'wpcap' => array( 'attendees' => '', 'marketing_optin' => false, 'marketing_optin_version' => $mo_version ) ) ) );
check( 'MO WooCommerce block: an unticked box stores nothing on the order', null === MarketingConsent::woo_optin( $mo_wc ) );
WooAttendees::save_store_api( $mo_wc, array( 'extensions' => array( 'wpcap' => array( 'attendees' => '', 'marketing_optin' => true, 'marketing_optin_version' => $mo_version ) ) ) );
$mo_meta = MarketingConsent::woo_optin( $mo_wc );
check( 'MO WooCommerce block: a ticked box stores version, language, time on the order', is_array( $mo_meta ) && $mo_version === $mo_meta['version'] && '' !== (string) $mo_meta['at'] );
$mo_core = Woo::reserve( $mo_wc );
$mo_woo_email = is_int( $mo_core ) ? (string) Orders::get( $mo_core )->customer_email : '';
$mo_woo_row = '' !== $mo_woo_email ? ( $mo_rows( $mo_woo_email )[0] ?? null ) : null;
check( 'MO WooCommerce: the Pass order records the opt-in with source woocommerce and the version shown', is_int( $mo_core ) && $mo_woo_row && 'woocommerce' === $mo_woo_row->source && (int) $mo_core === (int) $mo_woo_row->order_id && $mo_version === $mo_woo_row->text_version && wpcap_has_marketing_consent( $mo_woo_email ) );
$mo_wc2 = woo_t_order( 7922, array( array( $mo_type, 1, '0.00' ) ) );
$mo_before = $mo_count();
$mo_core2 = Woo::reserve( $mo_wc2 );
check( 'MO WooCommerce: without the opt-in nothing is recorded', is_int( $mo_core2 ) && $mo_before === $mo_count() );
$mo_cart = WooAttendees::cart_data();
$mo_cart_offer = $mo_cart['marketing_optin'] ?? null;
check( 'MO WooCommerce: block cart data names the offer (label and version with tickets in the cart, else null)', array_key_exists( 'marketing_optin', $mo_cart ) && ( Woo::cart_quantities() ? ( is_array( $mo_cart_offer ) && $mo_version === $mo_cart_offer['version'] ) : null === $mo_cart_offer ) );
$mo_set( array( 'marketing_optin' => 0 ) );
check( 'MO WooCommerce: switched off, no offer and nothing stored', null === MarketingConsent::woo_offer() && ( static function () use ( $mo_version ) { $o = woo_t_order( 7923, array() ); MarketingConsent::store_woo( $o, true, $mo_version ); return null === MarketingConsent::woo_optin( $o ); } )() );
$mo_set( array( 'marketing_optin' => 1 ) );

/* ------------------------------------------------------------------ Workflow Captain */

$GLOBALS['wpcap_test_users'][] = new Wpcap_Test_Optin_User( 98711, 'mo-account@example.com' );
$GLOBALS['wpcap_test_user_id'] = 98711;
$mo_user_order = $mo_buy( 'mo-user-order@example.com', array( 'marketing_optin' => true ) );
$GLOBALS['wpcap_test_user_id'] = 0;
$mo_ctx = array( 'workflow_id' => 3, 'event' => 'pass.order.paid' );
check( 'MO Workflow filter: true for a user with an active consent (order of the logged-in user)', is_array( $mo_user_order ) && true === apply_filters( WorkflowConsent::FILTER, false, 98711, $mo_ctx ) );
check( 'MO Workflow filter: false stays false for a user without consent; another plugin\'s true stays true', false === apply_filters( WorkflowConsent::FILTER, false, 98712, $mo_ctx ) && true === apply_filters( WorkflowConsent::FILTER, true, 98712, $mo_ctx ) && false === WorkflowConsent::has_consent( false, 0, $mo_ctx ) && 'x' === WorkflowConsent::has_consent( 'x', 98712, $mo_ctx ) );
$mo_user = get_userdata( 98711 );
if ( is_object( $mo_user ) && 'mo-account@example.com' === (string) ( $mo_user->user_email ?? '' ) ) {
	check( 'MO Workflow filter: the account e-mail is one of the user\'s references', in_array( Consents::subject_hash( 'mo-account@example.com' ), MarketingConsent::hashes_for_user( 98711 ), true ) );
} else {
	echo "  note MO: get_userdata() of this run has no user_email; account e-mail path not checked\n";
}
$GLOBALS['wpcap_test_multisite'] = true;
$GLOBALS['wpcap_test_blog_id'] = 1;
do_action( WorkflowConsent::UNSUBSCRIBED, 98711, array( 'site_id' => 2, 'at' => '2026-11-30T10:00:00Z' ) );
check( 'MO Workflow unsubscribe: ignored for another site of the network', wpcap_has_marketing_consent( 'mo-user-order@example.com' ) );
do_action( WorkflowConsent::UNSUBSCRIBED, 98711, array( 'site_id' => 1, 'at' => '2026-11-30T10:00:00Z' ) );
$GLOBALS['wpcap_test_multisite'] = false;
$mo_un = $mo_rows( 'mo-user-order@example.com' );
$mo_un = end( $mo_un );
check( 'MO Workflow unsubscribe: withdraws the user\'s consents (source workflow_unsubscribe); the filter answers false', ! wpcap_has_marketing_consent( 'mo-user-order@example.com' ) && 'withdrawn' === $mo_un->action && 'workflow_unsubscribe' === $mo_un->source && false === apply_filters( WorkflowConsent::FILTER, false, 98711, $mo_ctx ) );
$mo_before = $mo_count();
do_action( WorkflowConsent::UNSUBSCRIBED, 98711, array( 'site_id' => 1, 'at' => '2026-11-30T10:05:00Z' ) );
check( 'MO Workflow unsubscribe is idempotent', $mo_before === $mo_count() && 0 === WorkflowConsent::unsubscribed( 98711, array() ) && 0 === WorkflowConsent::unsubscribed( 0, array() ) );

/* ------------------------------------------------------------------ Order portal */

$mo_portal_order = Orders::get( (int) $mo_again['order_id'] );
$mo_portal = MarketingConsent::portal_html( $mo_portal_order );
check( 'MO portal: state with the button "Werbe-E-Mails abbestellen"', false !== strpos( $mo_portal, 'id="wpcap-marketing"' ) && false !== strpos( $mo_portal, 'Werbe-E-Mails abbestellen' ) && false !== strpos( $mo_portal, 'name="wpcap_marketing_op" value="withdraw"' ) );
check( 'MO portal: a wrong nonce changes nothing', is_wp_error( MarketingConsent::handle_portal_post( $mo_portal_order, array( '_wpcap_marketing_nonce' => 'x', 'wpcap_marketing_op' => 'withdraw' ) ) ) && wpcap_has_marketing_consent( 'mo-yes@example.com' ) );
$mo_portal_result = MarketingConsent::handle_portal_post( $mo_portal_order, array( '_wpcap_marketing_nonce' => wp_create_nonce( 'x' ), 'wpcap_marketing_op' => 'withdraw' ) );
$mo_portal_after = MarketingConsent::portal_html( $mo_portal_order, 'withdrawn' );
$mo_last = $mo_rows( 'mo-yes@example.com' );
$mo_last = end( $mo_last );
check( 'MO portal: the button withdraws (source portal); the card confirms and shows no button', 'withdrawn' === $mo_portal_result && ! wpcap_has_marketing_consent( 'mo-yes@example.com' ) && 'portal' === $mo_last->source && false === strpos( $mo_portal_after, 'wpcap_marketing_op' ) && false !== strpos( $mo_portal_after, 'role="status"' ) );
check( 'MO portal: no card for an address without marketing record', '' === MarketingConsent::portal_html( Orders::get( (int) $mo_none['order_id'] ) ) );
$mo_portal_src = (string) file_get_contents( WPCAP_PATH . 'src/OrderPortal.php' );
check( 'MO portal: OrderPortal renders the card and handles the POST', false !== strpos( $mo_portal_src, 'MarketingConsent::portal_html(' ) && false !== strpos( $mo_portal_src, 'MarketingConsent::handle_portal_post(' ) );

/* ------------------------------------------------------------------ Privacy */

$mo_exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
$mo_erasers = apply_filters( 'wp_privacy_personal_data_erasers', array() );
check( 'MO privacy: exporter and eraser registered', isset( $mo_exporters['pass-captain-marketing'] ) && isset( $mo_erasers['pass-captain-marketing'] ) );
$mo_export = MarketingConsent::export( 'mo-new@example.com' );
$mo_export_flat = wp_json_encode( $mo_export['data'] );
check( 'MO privacy export: the records with text, version, language, time and order', 1 === count( $mo_export['data'] ) && false !== strpos( $mo_export_flat, 'Ja, schickt mir Neuigkeiten.' ) && false !== strpos( $mo_export_flat, $mo_new_version ) && false !== strpos( $mo_export_flat, (string) Orders::get( (int) $mo_new['order_id'] )->public_id ) && array() === MarketingConsent::export( 'mo-nobody@example.com' )['data'] );
$mo_rows_before = count( $mo_rows( 'mo-new@example.com' ) );
$mo_erase = MarketingConsent::erase( 'mo-new@example.com' );
$mo_anon = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_consent_log WHERE field_key='marketing' AND ticket_id=0 AND order_id=%d AND subject_hash='' AND ip_hash=''", (int) $mo_new['order_id'] ) );
check( 'MO privacy erasure: consent ends, every row loses the person reference, the proof stays anonymous', 1 === $mo_rows_before && $mo_erase['items_removed'] >= 2 && ! wpcap_has_marketing_consent( 'mo-new@example.com' ) && array() === $mo_rows( 'mo-new@example.com' ) && 1 === $mo_anon && array() === MarketingConsent::export( 'mo-new@example.com' )['data'] );

/* ------------------------------------------------------------------ Retention */

$mo_ret_hash = Consents::subject_hash( 'mo-retention@example.com' );
$mo_act_hash = Consents::subject_hash( 'mo-active@example.com' );
foreach ( array( array( $mo_ret_hash, 'granted', '2001-01-01 10:00:00' ), array( $mo_ret_hash, 'withdrawn', '2002-01-01 10:00:00' ), array( $mo_act_hash, 'granted', '2001-01-01 10:00:00' ) ) as $mo_r ) {
	$wpdb->insert( "{$p}wpcap_consent_log", array( 'ticket_id' => 0, 'order_id' => 0, 'field_id' => 0, 'field_key' => 'marketing', 'text_id' => 0, 'text_version' => $mo_version, 'action' => $mo_r[1], 'source' => 'checkout', 'locale' => 'de_DE', 'subject_hash' => $mo_r[0], 'ip_hash' => 'ip', 'created_at' => $mo_r[2] ) );
}
$mo_anonymised = MarketingConsent::retention( time() );
check( 'MO retention: a withdrawal older than the order retention loses the person reference; an active consent stays', $mo_anonymised >= 2 && 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_consent_log WHERE subject_hash=%s", $mo_ret_hash ) ) && MarketingConsent::granted_hash( $mo_act_hash ) );

/* ------------------------------------------------------------------ Isolation from ticket consents */

check( 'MO records never appear as ticket consents (history, states)', array() === Consents::history( array( 0 ) ) );

// Leave no test user behind: later modules register their own users (e.g. ID 4711 in zz_phase1_security).
$GLOBALS['wpcap_test_users'] = array_values( array_filter( $GLOBALS['wpcap_test_users'] ?? array(), static fn( $u ) => ! $u instanceof Wpcap_Test_Optin_User ) );
update_option( Settings::OPTION, $mo_option );
Settings::flush();
$GLOBALS['wpcap_test_user_id'] = 1;
