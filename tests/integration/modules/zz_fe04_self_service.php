<?php
/**
 * PASS-FE-04 (remaining scope): self-service rules for the attendee name and e-mail address (settings
 * attendee_{name|email}_self_service / _edit_hours) in the order portal and on the ticket page, enforced
 * on the server; and the buyer's tickets in the WordPress/WooCommerce account (AccountTickets).
 * Included from run.php.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

use PassCaptain\AccountTickets;
use PassCaptain\Integrations\WooCommerce\OrderAdapter as Fe4Woo;
use PassCaptain\OrderPortal;
use PassCaptain\Orders;
use PassCaptain\ParticipantFields;
use PassCaptain\Settings;
use PassCaptain\SettingsSchema;
use PassCaptain\TicketAssignments;
use PassCaptain\TicketPage;

global $wpdb;
$p = $wpdb->prefix;
if ( ! function_exists( 'wp_create_nonce' ) ) { function wp_create_nonce( $a = -1 ) { return 'n'; } }

echo "PASS-FE-04: name/e-mail self-service rules and account tickets\n";
$fe4_keys = array( 'attendee_edit_hours', 'attendee_name_self_service', 'attendee_name_edit_hours', 'attendee_email_self_service', 'attendee_email_edit_hours' );
$fe4_saved = array_intersect_key( Settings::all(), array_flip( $fe4_keys ) );
$fe4_defaults = Settings::defaults();
check( 'FE-04: defaults keep the previous behaviour (name and e-mail until the general deadline)', 'edit' === $fe4_defaults['attendee_name_self_service'] && 'edit' === $fe4_defaults['attendee_email_self_service'] && 0 === $fe4_defaults['attendee_name_edit_hours'] && 0 === $fe4_defaults['attendee_email_edit_hours'] );
$fe4_schema = SettingsSchema::all();
check( 'FE-04: the four settings are registered with options/limits and help text', isset( $fe4_schema['attendee_name_self_service'], $fe4_schema['attendee_email_edit_hours'] ) && array( 'edit', 'hours', 'locked' ) === array_keys( (array) ( $fe4_schema['attendee_name_self_service']['options'] ?? array() ) ) && '' !== (string) ( $fe4_schema['attendee_email_self_service']['help'] ?? $fe4_schema['attendee_email_self_service']['description'] ?? '' ) && 8760 === (int) ( $fe4_schema['attendee_name_edit_hours']['max'] ?? 0 ) );
check( 'FE-04: an unknown mode is refused by the settings register', is_wp_error( SettingsSchema::validate( 'attendee_name_self_service', 'never' ) ) && 'locked' === SettingsSchema::validate( 'attendee_email_self_service', 'locked' ) );

Settings::update( array( 'attendee_edit_hours' => 24, 'attendee_name_self_service' => 'edit', 'attendee_email_self_service' => 'edit', 'attendee_name_edit_hours' => 0, 'attendee_email_edit_hours' => 0 ) );
$fe4_type = make_type( 10, 10, 0 );
// Starts in 30 hours: the general deadline (24 h) still allows changes, a 48-hour own deadline does not.
$fe4_start = gmdate( 'Y-m-d H:i:s', time() + 30 * HOUR_IN_SECONDS );
$wpdb->query( $wpdb->prepare( "UPDATE {$p}wpcap_occurrences o INNER JOIN {$p}wpcap_ticket_types tt ON tt.occurrence_id=o.occurrence_id SET o.starts_at=%s WHERE tt.ticket_type_id=%d", $fe4_start, $fe4_type ) );
$fe4_mails = count( $GLOBALS['wpcap_test_mails'] );
$fe4_o = Orders::create( array( 'email' => 'fe4@example.com', 'items' => array( array( 'ticket_type_id' => $fe4_type, 'quantity' => 2 ) ), 'attendees' => array( array( 'ticket_type_id' => $fe4_type, 'name' => 'Ada' ), array( 'ticket_type_id' => $fe4_type, 'name' => 'Bob' ) ), 'idempotency_key' => 'fe4-' . uniqid() ) );
$fe4_code = '';
foreach ( array_slice( $GLOBALS['wpcap_test_mails'], $fe4_mails ) as $fe4_m ) { if ( 'fe4@example.com' === $fe4_m['to'] && '' === $fe4_code && preg_match( '/wpcap_ticket=([a-f0-9]{64})/', $fe4_m['body'], $fe4_mm ) ) { $fe4_code = $fe4_mm[1]; } }
$fe4_order = Orders::get( (int) ( $fe4_o['order_id'] ?? 0 ) );
$fe4_token = str_repeat( 'cd', 32 );
$wpdb->update( "{$p}wpcap_orders", array( 'access_token_hash' => hash( 'sha256', $fe4_token ), 'access_expires_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ) ), array( 'order_id' => (int) $fe4_order->order_id ) );
$fe4_tickets = tickets( (int) $fe4_order->order_id );
$fe4_name = static function ( $ticket ) use ( $wpdb, $p ) { return (string) $wpdb->get_var( $wpdb->prepare( "SELECT attendee_name FROM {$p}wpcap_ticket_assignments WHERE ticket_id=%d", (int) $ticket->ticket_id ) ); };
$fe4_email = static function ( $ticket ) use ( $wpdb, $p ) { return (string) $wpdb->get_var( $wpdb->prepare( "SELECT attendee_email FROM {$p}wpcap_tickets WHERE ticket_id=%d", (int) $ticket->ticket_id ) ); };
check( 'FE-04 fixture: paid free order with two named tickets and a holder code', $fe4_order && 'paid' === $fe4_order->payment_status && 2 === count( $fe4_tickets ) && 'Ada' === $fe4_name( $fe4_tickets[0] ) && 64 === strlen( $fe4_code ) );
$fe4_assign = static function ( $ticket, $name, $email = '' ) use ( $fe4_order, $fe4_token ) { return TicketAssignments::assign( $fe4_order->public_id, $fe4_token, $ticket->public_id, $name, $email ); };

// Default: name and e-mail follow the general deadline only.
check( 'FE-04: by default name and e-mail are editable and shown as normal inputs', ParticipantFields::core_editable( 'name', $fe4_start ) && ParticipantFields::core_editable( 'email', $fe4_start ) && false === strpos( OrderPortal::core_field_html( (object) array( 'ticket_id' => 1, 'attendee_name' => 'Ada', 'attendee_email' => '', 'starts_at' => $fe4_start ) ), 'readonly' ) );
$fe4_r = $fe4_assign( $fe4_tickets[0], 'Ada Lovelace' );
check( 'FE-04: by default the name can be corrected in the portal', is_array( $fe4_r ) && 'Ada Lovelace' === $fe4_name( $fe4_tickets[0] ) );

// Name locked after the purchase.
Settings::update( array( 'attendee_name_self_service' => 'locked' ) );
$fe4_r = $fe4_assign( $fe4_tickets[0], 'Eve' );
check( 'FE-04: a locked name is refused in the portal (403, field attendee_name) and stays', is_wp_error( $fe4_r ) && 'wpcap_attendee_field_locked' === $fe4_r->get_error_code() && 'attendee_name' === ( $fe4_r->get_error_data()['field_key'] ?? '' ) && 403 === ( $fe4_r->get_error_data()['status'] ?? 0 ) && 'Ada Lovelace' === $fe4_name( $fe4_tickets[0] ) );
$fe4_r = $fe4_assign( $fe4_tickets[0], 'Ada Lovelace' );
check( 'FE-04: the locked name sent unchanged is accepted (other data can still be saved)', is_array( $fe4_r ) );
$fe4_r = TicketAssignments::update_by_holder( $fe4_code, 'Mallory' );
check( 'FE-04: the ticket page refuses a locked name as well', is_wp_error( $fe4_r ) && 'attendee_name' === ( $fe4_r->get_error_data()['field_key'] ?? '' ) );
$wpdb->update( "{$p}wpcap_ticket_assignments", array( 'attendee_name' => '' ), array( 'ticket_id' => (int) $fe4_tickets[1]->ticket_id ) );
$fe4_r = $fe4_assign( $fe4_tickets[1], 'Carla' );
check( 'FE-04: a locked but still empty name can be filled in once', is_array( $fe4_r ) && 'Carla' === $fe4_name( $fe4_tickets[1] ) );
$fe4_r = $fe4_assign( $fe4_tickets[1], 'Dora' );
check( 'FE-04: after that the locked name stays', is_wp_error( $fe4_r ) && 'Carla' === $fe4_name( $fe4_tickets[1] ) );
$fe4_html = OrderPortal::core_field_html( (object) array( 'ticket_id' => 7, 'attendee_name' => 'Ada <b>', 'attendee_email' => '', 'starts_at' => $fe4_start ) );
check( 'FE-04: the portal shows a locked name read only with an explanation (escaped), the e-mail stays editable', false !== strpos( $fe4_html, 'name="attendee_name" type="text" maxlength="190" value="Ada &lt;b&gt;" required readonly aria-describedby="wpcap-pa-7-name-locked"' ) && false !== strpos( $fe4_html, 'id="wpcap-pa-7-name-locked"' ) && false !== strpos( $fe4_html, 'Kann nach dem Kauf nicht mehr selbst geändert werden' ) && false === strpos( $fe4_html, 'wpcap-pa-7-email-locked' ) );
$fe4_empty = OrderPortal::core_field_html( (object) array( 'ticket_id' => 8, 'attendee_name' => '', 'attendee_email' => '', 'starts_at' => $fe4_start ) );
check( 'FE-04: an empty locked name stays an editable input', false === strpos( $fe4_empty, 'readonly' ) );
$fe4_page = TicketPage::attendee_html( (object) array( 'ticket_id' => (int) $fe4_tickets[0]->ticket_id, 'ticket_type_id' => $fe4_type, 'status' => 'valid', 'starts_at' => $fe4_start ) );
check( 'FE-04: the ticket page shows the locked name read only with the explanation', false !== strpos( $fe4_page, 'readonly aria-describedby="wpcap-attendee-name-locked"' ) && false !== strpos( $fe4_page, 'id="wpcap-attendee-name-locked"' ) );

// Name with its own deadline (48 h before the start, the occurrence starts in 30 h).
Settings::update( array( 'attendee_name_self_service' => 'hours', 'attendee_name_edit_hours' => 48 ) );
$fe4_r = $fe4_assign( $fe4_tickets[0], 'Ada King' );
check( 'FE-04: a name past its own deadline is refused although the form is open', is_wp_error( $fe4_r ) && 'wpcap_attendee_field_locked' === $fe4_r->get_error_code() && 'Ada Lovelace' === $fe4_name( $fe4_tickets[0] ) );
check( 'FE-04: the explanation names the own deadline', false !== strpos( OrderPortal::core_field_html( (object) array( 'ticket_id' => 9, 'attendee_name' => 'Ada', 'attendee_email' => '', 'starts_at' => $fe4_start ) ), 'Konnte bis 48 Stunden vor Beginn selbst geändert werden' ) );
Settings::update( array( 'attendee_name_edit_hours' => 12 ) );
$fe4_r = $fe4_assign( $fe4_tickets[0], 'Ada King' );
check( 'FE-04: before its own deadline the name can be changed', is_array( $fe4_r ) && 'Ada King' === $fe4_name( $fe4_tickets[0] ) );
Settings::update( array( 'attendee_name_self_service' => 'edit', 'attendee_name_edit_hours' => 48 ) );
check( 'FE-04: the own deadline only applies in the mode "hours"', ParticipantFields::core_editable( 'name', $fe4_start ) );

// E-mail address locked: no move to another person in the portal, name corrections stay possible.
Settings::update( array( 'attendee_email_self_service' => 'locked' ) );
$fe4_before = $fe4_email( $fe4_tickets[1] );
$fe4_r = $fe4_assign( $fe4_tickets[1], 'Carla', 'other.fe4@example.com' );
check( 'FE-04: a locked e-mail address is refused (field attendee_email), the holder stays', is_wp_error( $fe4_r ) && 'attendee_email' === ( $fe4_r->get_error_data()['field_key'] ?? '' ) && $fe4_before === $fe4_email( $fe4_tickets[1] ) );
$fe4_r = $fe4_assign( $fe4_tickets[1], 'Karla', '' );
check( 'FE-04: with a locked e-mail address the name can still be corrected (address sent empty = kept)', is_array( $fe4_r ) && empty( $fe4_r['code_rotated'] ) && 'Karla' === $fe4_name( $fe4_tickets[1] ) );
$fe4_html = OrderPortal::core_field_html( (object) array( 'ticket_id' => 7, 'attendee_name' => 'Ada', 'attendee_email' => 'a@example.com', 'starts_at' => $fe4_start ) );
check( 'FE-04: the portal shows the locked e-mail address read only with an explanation', false !== strpos( $fe4_html, 'value="a@example.com" readonly aria-describedby="wpcap-pa-7-email-locked"' ) && false !== strpos( $fe4_html, 'id="wpcap-pa-7-email-locked"' ) );
$fe4_portal = (string) OrderPortal::render_page( Orders::get( (int) $fe4_order->order_id ), $fe4_token );
check( 'FE-04: the order portal renders the assignment form with the locked e-mail input', false !== strpos( $fe4_portal, 'wpcap-assignment-form' ) && false !== strpos( $fe4_portal, 'wpcap-pa-' . (int) $fe4_tickets[0]->ticket_id . '-email-locked' ) );
Settings::update( array( 'attendee_email_self_service' => 'edit' ) );
$fe4_r = $fe4_assign( $fe4_tickets[1], 'Karla', 'other.fe4@example.com' );
check( 'FE-04: unlocked again, the e-mail address moves the ticket as before (new code)', is_array( $fe4_r ) && ! empty( $fe4_r['code_rotated'] ) && 'other.fe4@example.com' === $fe4_email( $fe4_tickets[1] ) );

Settings::update( $fe4_saved );

/* ---------------------------------------------------------------- account integration (AccountTickets) */
require_once __DIR__ . '/../lib/wc_orders_stub.php';
if ( ! function_exists( 'add_shortcode' ) ) { function add_shortcode( $tag, $cb ) { $GLOBALS['wpcap_test_shortcodes'][ $tag ] = $cb; } }
if ( ! function_exists( 'sanitize_title' ) ) { function sanitize_title( $t ) { return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $t ) ), '-' ); } }
if ( ! function_exists( 'is_user_logged_in' ) ) { function is_user_logged_in() { return get_current_user_id() > 0; } }
AccountTickets::register();
AccountTickets::register_endpoint_hooks(); // init, priority 1
check( 'FE-04 account: shortcode [wpcap_my_tickets] registered', isset( $GLOBALS['wpcap_test_shortcodes']['wpcap_my_tickets'] ) );
check( 'FE-04 account: with WooCommerce the endpoint "Tickets" is registered (query var, menu, content and title on init)', 1 === has_action( 'init', array( AccountTickets::class, 'register_endpoint_hooks' ) ) && false !== has_filter( 'woocommerce_get_query_vars', array( AccountTickets::class, 'query_vars' ) ) && false !== has_filter( 'woocommerce_account_menu_items', array( AccountTickets::class, 'menu_items' ) ) && false !== has_action( 'woocommerce_account_tickets_endpoint', array( AccountTickets::class, 'render_endpoint' ) ) && false !== has_filter( 'woocommerce_endpoint_tickets_title', array( AccountTickets::class, 'endpoint_title' ) ) );
check( 'FE-04 account: the endpoint is a WooCommerce query var and sits after "Bestellungen"', array( 'orders' => 'orders', 'tickets' => 'tickets' ) === AccountTickets::query_vars( array( 'orders' => 'orders' ) ) && array( 'dashboard', 'orders', 'tickets', 'customer-logout' ) === array_keys( AccountTickets::menu_items( array( 'dashboard' => 'Dashboard', 'orders' => 'Bestellungen', 'customer-logout' => 'Abmelden' ) ) ) && array( 'dashboard', 'tickets', 'customer-logout' ) === array_keys( AccountTickets::menu_items( array( 'dashboard' => 'D', 'customer-logout' => 'A' ) ) ) );
$GLOBALS['wpcap_test_filters']['wpcap_account_tickets_endpoint'] = 'Meine Tickets';
$fe4_slug = AccountTickets::endpoint();
$GLOBALS['wpcap_test_filters']['wpcap_account_tickets_endpoint'] = '';
$fe4_slug_empty = AccountTickets::endpoint();
unset( $GLOBALS['wpcap_test_filters']['wpcap_account_tickets_endpoint'] );
check( 'FE-04 account: the slug filter is sanitised, an empty slug falls back to "tickets"', 'meine-tickets' === $fe4_slug && 'tickets' === $fe4_slug_empty );
check( 'FE-04 account: a page with [wpcap_my_tickets] is never stored by a page cache', 'account_tickets' === PassCaptain\PageCache::no_store_context( array(), '<p>Konto</p>[wpcap_my_tickets]' ) );

$fe4_user_before = $GLOBALS['wpcap_test_user_id'] ?? null;
$fe4_type2 = make_type( 20, 10, 0 );
$wpdb->query( $wpdb->prepare( "UPDATE {$p}wpcap_events e INNER JOIN {$p}wpcap_occurrences o ON o.event_id=e.event_id INNER JOIN {$p}wpcap_ticket_types tt ON tt.occurrence_id=o.occurrence_id SET e.name=%s WHERE tt.ticket_type_id=%d", 'Gala <script>x</script>', $fe4_type2 ) );
$fe4_buy = static function ( $user, $email ) use ( $fe4_type2 ) {
	$GLOBALS['wpcap_test_user_id'] = $user;
	return Orders::create( array( 'email' => $email, 'items' => array( array( 'ticket_type_id' => $fe4_type2, 'quantity' => 1 ) ), 'attendees' => array( array( 'ticket_type_id' => $fe4_type2, 'name' => 'Kim' ) ), 'idempotency_key' => 'fe4acc-' . uniqid() ) );
};
$fe4_own = $fe4_buy( 91041, 'owner.fe4@example.com' );
$fe4_other = $fe4_buy( 91042, 'other.acc.fe4@example.com' );
$GLOBALS['wpcap_test_user_id'] = $fe4_user_before ?? 1;
$fe4_own_row = Orders::get( (int) ( $fe4_own['order_id'] ?? 0 ) );
$fe4_other_row = Orders::get( (int) ( $fe4_other['order_id'] ?? 0 ) );
check( 'FE-04 account fixture: native orders carry the buyer account', $fe4_own_row && 91041 === (int) $fe4_own_row->customer_user_id && $fe4_other_row && 91042 === (int) $fe4_other_row->customer_user_id );

// WooCommerce orders: one of the owner (customer 91041), one of someone else with the same billing address.
$fe4_product = new WC_Product( 93141 );
$fe4_product->update_meta_data( Fe4Woo::PRODUCT_META, $fe4_type2 );
$GLOBALS['wpcap_test_products'][93141] = $fe4_product;
$fe4_wc = new WC_Order( 93141 );
$fe4_wc->email = 'woo.owner.fe4@example.com';
$fe4_wc->customer_id = 91041;
$fe4_wc->items[] = new WC_Order_Item_Product( 93141, $fe4_product, 1, '0.00', '0' );
$fe4_wc_core = Fe4Woo::reserve( $fe4_wc );
Fe4Woo::sync_paid_order( 93141 );
$fe4_wc2 = new WC_Order( 93142 );
$fe4_wc2->email = 'owner.fe4@example.com';
$fe4_wc2->customer_id = 91042;
$fe4_wc2->items[] = new WC_Order_Item_Product( 93142, $fe4_product, 1, '0.00', '0' );
$fe4_wc2_core = Fe4Woo::reserve( $fe4_wc2 );
Fe4Woo::sync_paid_order( 93142 );
check( 'FE-04 account fixture: WooCommerce orders reserved (core orders without an account id)', is_int( $fe4_wc_core ) && is_int( $fe4_wc2_core ) && 0 === (int) $wpdb->get_var( "SELECT customer_user_id FROM {$p}wpcap_orders WHERE order_id=" . (int) $fe4_wc_core ) );

// The wc_get_orders() stubs of the test run ignore customer_id and stop at "limit": only this module's two
// WooCommerce orders are visible to them here (AccountTickets checks the customer of every order itself).
$fe4_wc_all = $GLOBALS['wpcap_test_orders'];
$GLOBALS['wpcap_test_orders'] = array( 93141 => $fe4_wc, 93142 => $fe4_wc2 );
$fe4_ids = array_map( static function ( $o ) { return (int) $o->order_id; }, AccountTickets::orders_for_user( 91041 ) );
check( 'FE-04 account: the owner gets the native order and the own WooCommerce order, not the others (same address is not enough)', in_array( (int) $fe4_own_row->order_id, $fe4_ids, true ) && in_array( (int) $fe4_wc_core, $fe4_ids, true ) && ! in_array( (int) $fe4_other_row->order_id, $fe4_ids, true ) && ! in_array( (int) $fe4_wc2_core, $fe4_ids, true ) );
$fe4_ref_own = PassCaptain\Frontend\Format::order_reference( (string) $fe4_own_row->public_id );
$fe4_ref_other = PassCaptain\Frontend\Format::order_reference( (string) $fe4_other_row->public_id );
$fe4_acc = AccountTickets::html( 91041 );
check( 'FE-04 account: the owner sees the order, its ticket and the status, escaped', false !== strpos( $fe4_acc, $fe4_ref_own ) && false !== strpos( $fe4_acc, 'Gala &lt;script&gt;x&lt;/script&gt;' ) && false === strpos( $fe4_acc, '<script>' ) && false !== strpos( $fe4_acc, 'wpcap-account-order-tickets' ) );
check( 'FE-04 account: no portal link or token in the account (E-19), the link request per order address instead', false === strpos( $fe4_acc, 'wpcap_access' ) && false === strpos( $fe4_acc, 'wpcap_order=' ) && false === strpos( $fe4_acc, (string) $fe4_own_row->public_id ) && false !== strpos( $fe4_acc, 'wpcap-account-portal-link' ) && false !== strpos( $fe4_acc, 'value="owner.fe4@example.com"' ) && false !== strpos( $fe4_acc, 'value="woo.owner.fe4@example.com"' ) && false !== strpos( $fe4_acc, 'Bestellungen mit der Adresse' ) );
check( 'FE-04 account: the WooCommerce order links to its own order view', false !== strpos( $fe4_acc, 'my-account/view-order/93141/' ) && false === strpos( $fe4_acc, 'view-order/93142/' ) );
check( 'FE-04 account: nothing of other accounts is shown', false === strpos( $fe4_acc, $fe4_ref_other ) && false === strpos( $fe4_acc, 'other.acc.fe4@example.com' ) );
$fe4_acc_other = AccountTickets::html( 91042 );
check( 'FE-04 account: the other account sees only its own orders', false !== strpos( $fe4_acc_other, $fe4_ref_other ) && false === strpos( $fe4_acc_other, $fe4_ref_own ) && false === strpos( $fe4_acc_other, 'woo.owner.fe4@example.com' ) );
check( 'FE-04 account: an account without orders gets a hint and the public request link', false !== strpos( AccountTickets::html( 91049 ), 'In deinem Konto sind noch keine Tickets' ) && false !== strpos( AccountTickets::html( 91049 ), 'wpcap_order_link=1' ) );
$GLOBALS['wpcap_test_user_id'] = 0;
$fe4_guest = AccountTickets::render_shortcode();
$GLOBALS['wpcap_test_user_id'] = 91041;
$fe4_short = AccountTickets::render_shortcode();
$GLOBALS['wpcap_test_user_id'] = $fe4_user_before ?? 1;
check( 'FE-04 account: the shortcode shows guests only a sign-in hint, the logged-in owner the list', false !== strpos( $fe4_guest, 'Melde dich an' ) && false === strpos( $fe4_guest, 'wpcap-account-order' ) && false !== strpos( $fe4_short, $fe4_ref_own ) && false !== strpos( $fe4_short, '<h2>' ) );
ob_start();
$GLOBALS['wpcap_test_user_id'] = 91041;
AccountTickets::render_endpoint();
$GLOBALS['wpcap_test_user_id'] = $fe4_user_before ?? 1;
$fe4_endpoint = (string) ob_get_clean();
check( 'FE-04 account: the WooCommerce endpoint renders the list without its own heading', false !== strpos( $fe4_endpoint, $fe4_ref_own ) && false === strpos( $fe4_endpoint, '<h2>' ) );
$wpdb->update( "{$p}wpcap_orders", array( 'status' => 'expired' ), array( 'order_id' => (int) $fe4_own_row->order_id ) );
check( 'FE-04 account: expired orders are not listed', ! in_array( (int) $fe4_own_row->order_id, array_map( static function ( $o ) { return (int) $o->order_id; }, AccountTickets::orders_for_user( 91041 ) ), true ) );
$GLOBALS['wpcap_test_orders'] = $fe4_wc_all;
foreach ( array( $fe4_wc_core, $fe4_wc2_core ) as $fe4_core ) { if ( is_int( $fe4_core ) ) { Orders::cancel_order( $fe4_core, 'fe4_cleanup' ); } }
