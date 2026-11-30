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
