<?php
/**
 * E-17 (decision of 25.11.2026): one log model for consents of participant fields. E-mail only as
 * keyed hash, append-only, anonymise instead of delete; Sales\Consents (field type consent) migrated
 * into `wpcap_consent_log` (schema 3.18.9, idempotent, timestamps and meaning kept); a holder change
 * ends all consents of the ticket; consent.granted / consent.withdrawn (webhook + connector event) also
 * for fields of type consent; privacy export and erasure (anonymising) keep working.
 */

// phpcs:ignoreFile

use PassCaptain\Consents;
use PassCaptain\Installer;
use PassCaptain\Integrations\ConnectorEvents;
use PassCaptain\Integrations\ConnectorInterface;
use PassCaptain\Jobs;
use PassCaptain\Orders;
use PassCaptain\Sales\Consents as SalesConsents;
use PassCaptain\Webhooks\Dispatcher;

if ( ! function_exists( 'wp_create_nonce' ) ) { function wp_create_nonce( $a = -1 ) { return 'n'; } }
if ( ! function_exists( 'wp_verify_nonce' ) ) { function wp_verify_nonce( $n, $a = -1 ) { return 'n' === $n ? 1 : false; } }
if ( ! function_exists( 'esc_url' ) ) { function esc_url( $u ) { return htmlspecialchars( (string) $u, ENT_QUOTES ); } }
if ( ! function_exists( 'admin_url' ) ) { function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . ltrim( $path, '/' ); } }
if ( ! function_exists( 'esc_attr__' ) ) { function esc_attr__( $t, $d = null ) { return esc_attr( $t ); } }
if ( ! function_exists( 'wp_nonce_field' ) ) { function wp_nonce_field( $a = -1 ) { echo '<input type="hidden" name="_wpnonce" value="n">'; } }
if ( ! function_exists( 'wp_nonce_url' ) ) { function wp_nonce_url( $u, $a = -1 ) { return $u . '&_wpnonce=n'; } }
if ( ! function_exists( 'wp_timezone_string' ) ) { function wp_timezone_string() { return 'UTC'; } }

if ( ! class_exists( 'E17CL_Stub_Connector' ) ) {
	final class E17CL_Stub_Connector implements ConnectorInterface {
		public array $received = array();
		public function key() { return 'e17_conn'; }
		public function version() { return '1.0.0'; }
		public function capabilities() { return array( 'tickets' ); }
		public function deliver( $event_name, array $payload, $idempotency_key ) {
			$this->received[] = array( 'event' => $event_name, 'payload' => $payload, 'key' => $idempotency_key );
			return true;
		}
		public function of( $event ) { return array_values( array_filter( $this->received, static fn( $r ) => $event === $r['event'] ) ); }
	}
}

echo "E17: one consent log (hash only, append-only, migration, holder change, events, privacy)\n";
global $wpdb;
$p = $wpdb->prefix;
// Static-guarded registrations stay for the rest of the run (a later register() call would be a no-op).
SalesConsents::register();
ConnectorEvents::register();
// Everything below is restored at the end of this file: hooks, user, denied caps, DNS stubs.
$e17_saved_hooks  = $GLOBALS['wpcap_test_hooks'];
$e17_saved_user   = $GLOBALS['wpcap_test_user_id'] ?? null;
$e17_saved_denied = $GLOBALS['wpcap_test_denied_caps'] ?? array();
$e17_saved_dns    = $GLOBALS['wpcap_test_dns'] ?? null;
// Once per request (earlier modules may have registered it): a second registration doubles every webhook listener.
if ( false === has_action( 'wpcap_consent_granted', array( PassCaptain\Modules\Webhooks::class, 'consent_granted' ) ) ) { PassCaptain\Modules\Webhooks::register(); }
$GLOBALS['wpcap_test_user_id'] = 1;
$GLOBALS['wpcap_test_denied_caps'] = array();
wpcap_test_reset_transients();

/** Log rows of a ticket, oldest first. */
function e17_rows( $ticket_id ) {
	global $wpdb;
	return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}wpcap_consent_log WHERE ticket_id=%d ORDER BY log_id", (int) $ticket_id ) );
}

/* ------------------------------------------------------------------ 1. Schema */
$e17_cols = $wpdb->get_col( "SHOW COLUMNS FROM {$p}wpcap_consent_texts" );
check( 'E17 schema 3.18.9: consent texts keep body and version label; unified log ready', version_compare( Installer::DB_VERSION, '3.18.9', '>=' ) && in_array( 'body', $e17_cols, true ) && in_array( 'version_label', $e17_cols, true ) && Consents::unified_ready() );
check( 'E17 install() runs the migration of the former records', false !== strpos( (string) file_get_contents( WPCAP_PATH . 'src/Installer.php' ), 'Consents::migrate_legacy_records();' ) );

/* ------------------------------------------------------------------ Fixtures */
$e17_type = make_type( 20, 10, 0 );
$e17_event = (int) $wpdb->get_var( "SELECT o.event_id FROM {$p}wpcap_ticket_types tt JOIN {$p}wpcap_occurrences o ON o.occurrence_id=tt.occurrence_id WHERE tt.ticket_type_id=$e17_type" );
$wpdb->insert( "{$p}wpcap_participant_fields", array( 'ticket_type_id' => $e17_type, 'field_key' => 'news', 'label' => 'E17 Newsletter', 'field_type' => 'checkbox', 'required' => 0, 'consent' => 1, 'purpose' => 'Monatlicher Newsletter', 'position' => 1, 'status' => 'active' ) );
$e17_news = (int) $wpdb->insert_id;
$e17_f = PassCaptain\Admin\EventsPage::save_participant_field( array( 'ticket_type_id' => $e17_type, 'field_key' => 'photo', 'label' => 'E17 Fotos', 'field_type' => 'consent', 'required' => '0', 'consent_text' => 'E17 Fotos sind ok.', 'consent_version' => '1' ) );
$e17_photo = is_array( $e17_f ) ? (int) $e17_f['field_id'] : 0;
check( 'E17 fixture: checkbox consent and field of type consent', $e17_news > 0 && $e17_photo > 0 );

$e17_hooks = array();
$e17_g = static function ( ...$a ) use ( &$e17_hooks ) { $e17_hooks[] = array( 'granted', $a ); };
$e17_w = static function ( ...$a ) use ( &$e17_hooks ) { $e17_hooks[] = array( 'withdrawn', $a ); };
add_action( 'wpcap_consent_granted', $e17_g, 10, 2 );
add_action( 'wpcap_consent_withdrawn', $e17_w, 10, 2 );

// Webhook subscription and connector for the event checks.
$GLOBALS['wpcap_test_dns']['consent-e17.example'] = array( '93.184.216.34' );
$e17_sub = Dispatcher::create_subscription( 'https://consent-e17.example/in', array( 'consent.granted', 'consent.withdrawn' ) );
$e17_sid = is_wp_error( $e17_sub ) ? 0 : (int) $e17_sub['subscription_id'];
$e17_conn = new E17CL_Stub_Connector();
$e17_conn_filter = static function ( $list ) use ( $e17_conn ) { $list[] = $e17_conn; return $list; };
add_filter( 'wp_pass_captain_connectors_v1', $e17_conn_filter );
$e17_enabled_before = get_option( 'wpcap_enabled_connectors', array() );
update_option( 'wpcap_enabled_connectors', array( 'e17_conn' ) );
$e17_run = static function () use ( $wpdb, $p ) {
	$wpdb->query( "UPDATE {$p}wpcap_jobs SET run_after='2000-01-01 00:00:00' WHERE job_type='connector_delivery' AND status='queued'" );
	Jobs::process_due( 200 );
};

/* ------------------------------------------------------------------ 2. Checkout: both kinds in the log, hash only */
$e17_legacy_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_consents" );
$e17_r = Orders::create( array( 'email' => 'e17-buyer@example.com', 'items' => array( array( 'ticket_type_id' => $e17_type, 'quantity' => 2 ) ), 'attendees' => array(
	array( 'ticket_type_id' => $e17_type, 'name' => 'Ella', 'email' => 'e17-ella@example.com', 'answers' => array( 'news' => '1', 'photo' => '1' ) ),
	array( 'ticket_type_id' => $e17_type, 'name' => 'Bea Buyer', 'answers' => array( 'photo' => '1' ) ),
), 'idempotency_key' => 'e17-' . uniqid() ), array( 'skip_rate_limit' => true ) );
check( 'E17 checkout with both kinds is issued', is_array( $e17_r ) && 'complete' === $e17_r['status'] );
$e17_oid = (int) $e17_r['order_id'];
$e17_order = Orders::get( $e17_oid );
$e17_t = $wpdb->get_results( "SELECT ticket_id,public_id,attendee_email FROM {$p}wpcap_tickets WHERE order_id=$e17_oid ORDER BY ticket_id" );
$e17_ella = (int) $e17_t[0]->ticket_id;
$e17_bea = (int) $e17_t[1]->ticket_id;
$e17_photo_row = array_values( array_filter( e17_rows( $e17_ella ), static fn( $r ) => (int) $r->field_id === $e17_photo ) );
check( 'E17 field of type consent is logged (not in wpcap_consents) with the record text hash, source and order time', 1 === count( $e17_photo_row ) && 'granted' === $e17_photo_row[0]->action && 'checkout' === $e17_photo_row[0]->source && Consents::record_text_version( 'E17 Fotos sind ok.', '1' ) === $e17_photo_row[0]->text_version && (string) $e17_order->created_at === (string) $e17_photo_row[0]->created_at && $e17_legacy_before === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_consents" ) );
$e17_text = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}wpcap_consent_texts WHERE text_id=%d", (int) $e17_photo_row[0]->text_id ) );
check( 'E17 text row keeps label, full consent text and version label', $e17_text && 'E17 Fotos' === $e17_text->label && 'E17 Fotos sind ok.' === $e17_text->body && '1' === $e17_text->version_label );
check( 'E17 e-mail only as keyed hash: subject of attendee, else buyer; no address in any log column', Consents::subject_hash( 'e17-ella@example.com' ) === $e17_photo_row[0]->subject_hash && Consents::subject_hash( 'e17-buyer@example.com' ) === (string) ( e17_rows( $e17_bea )[0]->subject_hash ?? '' ) && false === strpos( wp_json_encode( $wpdb->get_results( "SELECT * FROM {$p}wpcap_consent_log WHERE order_id=$e17_oid" ) ), '@' ) );
$e17_rec = SalesConsents::for_order( $e17_oid );
check( 'E17 Sales\\Consents::for_order() keeps the record shape from the log (consent_id = grant log id, no clear e-mail)', 2 === count( $e17_rec ) && (int) $e17_photo_row[0]->log_id === (int) $e17_rec[0]->consent_id && 'E17 Fotos sind ok.' === $e17_rec[0]->consent_text && '1' === $e17_rec[0]->text_version && SalesConsents::text_hash( 'E17 Fotos sind ok.', '1' ) === $e17_rec[0]->text_hash && '' === $e17_rec[0]->subject_email && null === $e17_rec[0]->withdrawn_at );

/* ------------------------------------------------------------------ 3. Events for fields of type consent */
$e17_granted = array_values( array_filter( $e17_hooks, static fn( $h ) => 'granted' === $h[0] ) );
$e17_photo_grants = array_values( array_filter( $e17_granted, static fn( $h ) => $e17_photo === (int) $h[1][0]['field_id'] ) );
check( 'E17 wpcap_consent_granted fires after the commit for fields of type consent too (record array + record object)', 3 === count( $e17_granted ) && 2 === count( $e17_photo_grants ) && 'consent' === $e17_photo_grants[0][1][0]['field_type'] && '1' === $e17_photo_grants[0][1][0]['version_label'] && is_object( $e17_photo_grants[0][1][1] ) && (int) $e17_photo_grants[0][1][1]->consent_id === (int) $e17_photo_grants[0][1][0]['log_id'] );
$e17_wh = $e17_sid ? $wpdb->get_col( "SELECT payload FROM {$p}wpcap_webhook_deliveries WHERE subscription_id=$e17_sid AND event_type='consent.granted'" ) : array();
$e17_wh_photo = array_values( array_filter( array_map( static fn( $x ) => json_decode( (string) $x, true )['data']['object'] ?? array(), $e17_wh ), static fn( $o ) => $e17_photo === (int) ( $o['field_id'] ?? 0 ) ) );
check( 'E17 webhook consent.granted for the field of type consent (no e-mail without include_pii)', 2 === count( $e17_wh_photo ) && 'granted' === $e17_wh_photo[0]['state'] && 'photo' === $e17_wh_photo[0]['field_key'] && 0 === strpos( (string) $e17_wh_photo[0]['consent_id'], 'log:' ) && false === strpos( implode( '', $e17_wh ), '@' ) );
$e17_run();
$e17_cg = array_values( array_filter( $e17_conn->of( 'consent_granted' ), static fn( $r ) => $e17_photo === $r['payload']['data']['field_id'] ) );
check( 'E17 connector event consent_granted (contract 1.4.0) for the field of type consent, ids only', version_compare( ConnectorEvents::CONTRACT_VERSION, '1.4.0', '>=' ) && in_array( 'consent_granted', ConnectorEvents::EVENTS, true ) && in_array( 'consent_withdrawn', ConnectorEvents::EVENTS, true ) && 2 === count( $e17_cg ) && 'consent' === $e17_cg[0]['payload']['data']['field_type'] && $e17_oid === $e17_cg[0]['payload']['data']['order_id'] && false === strpos( wp_json_encode( $e17_conn->received ), '@' ) );

/* ------------------------------------------------------------------ 4. Append-only: withdrawal and re-grant */
$e17_before = e17_rows( $e17_ella );
$e17_hooks = array();
$e17_wd = SalesConsents::withdraw( (int) $e17_rec[0]->consent_id, 'portal' );
$e17_after = e17_rows( $e17_ella );
check( 'E17 withdrawal of a record appends a withdrawn row; earlier rows unchanged', true === $e17_wd && count( $e17_after ) === count( $e17_before ) + 1 && 'withdrawn' === end( $e17_after )->action && 'portal' === end( $e17_after )->source && wp_json_encode( $e17_before ) === wp_json_encode( array_slice( $e17_after, 0, count( $e17_before ) ) ) && null === $wpdb->get_var( "SELECT answer FROM {$p}wpcap_participant_answers WHERE ticket_id=$e17_ella AND field_id=$e17_photo" ) );
check( 'E17 the record shows the withdrawal; a second withdrawal is refused', null !== SalesConsents::get( (int) $e17_rec[0]->consent_id )->withdrawn_at && 'portal' === SalesConsents::get( (int) $e17_rec[0]->consent_id )->withdrawn_source && is_wp_error( SalesConsents::withdraw( (int) $e17_rec[0]->consent_id ) ) );
check( 'E17 wpcap_consent_withdrawn of a record: record array first, record object (consent_id) second', 1 === count( $e17_hooks ) && 'withdrawn' === $e17_hooks[0][0] && is_array( $e17_hooks[0][1][0] ) && 'portal' === $e17_hooks[0][1][0]['source'] && (int) $e17_rec[0]->consent_id === (int) $e17_hooks[0][1][1]->consent_id && null !== $e17_hooks[0][1][1]->withdrawn_at );
$e17_run();
check( 'E17 webhook consent.withdrawn and connector consent_withdrawn for the record', $e17_sid && 1 <= (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_webhook_deliveries WHERE subscription_id=$e17_sid AND event_type='consent.withdrawn'" ) && 1 === count( array_filter( $e17_conn->of( 'consent_withdrawn' ), static fn( $r ) => $e17_photo === $r['payload']['data']['field_id'] && 'portal' === $r['payload']['data']['source'] ) ) );
$e17_regrant = SalesConsents::grant_for_order( $e17_order, $e17_bea, $e17_photo );
check( 'E17 buyer-held ticket: an active consent is not granted twice (no extra row)', is_wp_error( $e17_regrant ) && 1 === count( e17_rows( $e17_bea ) ) );
$e17_upd = 0;
foreach ( glob( WPCAP_PATH . 'src/{,*/,*/*/}*.php', GLOB_BRACE ) as $e17_file ) {
	$e17_src = (string) file_get_contents( $e17_file );
	if ( preg_match_all( '/UPDATE[^;]*?wpcap_consent_log[^;]*?SET ([^"\']*?) WHERE/s', $e17_src, $e17_m ) ) {
		foreach ( $e17_m[1] as $e17_set ) { if ( "subject_hash='',ip_hash='',note=''" !== trim( $e17_set ) ) { ++$e17_upd; } }
	}
	if ( preg_match( '/DELETE FROM[^;]*?wpcap_consent_log/', $e17_src ) && ! str_ends_with( $e17_file, 'Issuance.php' ) ) { ++$e17_upd; }
}
check( 'E17 append-only in code: log rows are only ever anonymised (subject/IP hash, note), deleted only for a failed issuance', 0 === $e17_upd );

/* ------------------------------------------------------------------ 5. Holder change ends all consents of the ticket */
// Ella grants the checkbox consent; her ticket goes to another person (admin holder change).
check( 'E17 fixture: Ella still has the checkbox consent', Consents::is_granted( $e17_ella, $e17_news ) );
// Re-grant the record consent for Ella first (through the holder flow: she is the attendee).
$e17_rg = SalesConsents::grant_for_holder( $e17_ella, array( $e17_photo ), 'attendee_link' );
check( 'E17 holder re-grant through the consent link appends a grant (source attendee_link)', 1 === count( $e17_rg ) && Consents::is_granted( $e17_ella, $e17_photo ) && 'attendee_link' === ( array_slice( e17_rows( $e17_ella ), -1 )[0]->source ?? '' ) );
$e17_hooks = array();
$e17_n_before = count( e17_rows( $e17_ella ) );
$e17_move = Orders::change_ticket_holder( $e17_ella, 'e17-fred@example.com', 'Fred Neu', array( 'reason' => 'Test', 'notify' => false ) );
$e17_after_move = e17_rows( $e17_ella );
$e17_tail = array_slice( $e17_after_move, $e17_n_before );
check( 'E17 holder change ends both consents of the ticket (one withdrawn row each, nothing deleted)', ! is_wp_error( $e17_move ) && 2 === count( $e17_tail ) && array( 'withdrawn', 'withdrawn' ) === array_map( static fn( $r ) => $r->action, $e17_tail ) && ! Consents::is_granted( $e17_ella, $e17_news ) && ! Consents::is_granted( $e17_ella, $e17_photo ) && count( $e17_after_move ) === $e17_n_before + 2 );
check( 'E17 the ended consents keep the previous person as reference (hash), the hook names the previous person', Consents::subject_hash( 'e17-ella@example.com' ) === $e17_tail[0]->subject_hash && 2 === count( array_filter( $e17_hooks, static fn( $h ) => 'withdrawn' === $h[0] && 'e17-ella@example.com' === $h[1][0]['email'] ) ) );
check( 'E17 the new holder has open consents of type consent (consent link), none carried over', isset( SalesConsents::missing_for_ticket( $e17_ella )[ $e17_photo ] ) );
$e17_n2 = count( e17_rows( $e17_ella ) );
check( 'E17 ending again is a no-op (deprecated wrapper end_for_holder_change())', 0 === SalesConsents::end_for_holder_change( $e17_ella, 'e17-fred@example.com' ) && $e17_n2 === count( e17_rows( $e17_ella ) ) );
/* ------------------------------------------------------------------ 6. Admin and CSV read the one log */
ob_start();
Consents::render_admin_section( $e17_order, array( (object) array( 'ticket_id' => $e17_bea, 'public_id' => 'pubE17' ) ) );
$e17_admin = (string) ob_get_clean();
check( 'E17 admin section lists the field of type consent from the log with its version label and a withdraw form', str_contains( $e17_admin, 'E17 Fotos' ) && str_contains( $e17_admin, 'E17 Fotos sind ok.' ) && str_contains( $e17_admin, 'Textversion 1)' ) && str_contains( $e17_admin, 'name="field_id" value="' . $e17_photo . '"' ) );
$e17_csv = Consents::export_rows( $e17_event );
$e17_csv_photo = is_array( $e17_csv ) ? array_values( array_filter( array_slice( $e17_csv, 1 ), static fn( $r ) => 'photo' === $r[6] ) ) : array();
check( 'E17 event CSV: records once each from the log (consent text as purpose, version label), no e-mail', count( $e17_csv_photo ) === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_consent_log l JOIN {$p}wpcap_tickets t ON t.ticket_id=l.ticket_id WHERE l.field_id=%d", $e17_photo ) ) && 'E17 Fotos sind ok.' === $e17_csv_photo[0][8] && '1' === $e17_csv_photo[0][9] && false === strpos( wp_json_encode( $e17_csv ), '@example.com' ) );

// A569: the holder renames the ticket to another person (same address) – a holder change as well.
$e17_code = bin2hex( random_bytes( 32 ) );
$wpdb->update( "{$p}wpcap_tickets", array( 'token_hash' => hash( 'sha256', $e17_code ) ), array( 'ticket_id' => $e17_bea ) );
check( 'E17 fixture: Bea holds a granted consent of type consent', Consents::is_granted( $e17_bea, $e17_photo ) );
$e17_fix = PassCaptain\TicketAssignments::update_by_holder( $e17_code, 'bea  BUYER' );
check( 'E17 a small name correction of the same person keeps the consents', ! is_wp_error( $e17_fix ) && Consents::is_granted( $e17_bea, $e17_photo ) );
$e17_ren = PassCaptain\TicketAssignments::update_by_holder( $e17_code, 'Xaver Zimmermann' );
$e17_bea_last = array_slice( e17_rows( $e17_bea ), -1 )[0] ?? null;
check( 'E17 a name of another person (A569) ends the consents of the ticket (holder_change)', ! is_wp_error( $e17_ren ) && ! Consents::is_granted( $e17_bea, $e17_photo ) && $e17_bea_last && 'withdrawn' === $e17_bea_last->action && 'holder_change' === $e17_bea_last->source );

/* ------------------------------------------------------------------ 7. Migration of the former records */
$e17_m = Orders::create( array( 'email' => 'e17-mig@example.com', 'items' => array( array( 'ticket_type_id' => $e17_type, 'quantity' => 2 ) ), 'idempotency_key' => 'e17-m-' . uniqid() ), array( 'skip_rate_limit' => true ) );
$e17_mt = $wpdb->get_col( 'SELECT ticket_id FROM ' . $p . 'wpcap_tickets WHERE order_id=' . (int) $e17_m['order_id'] . ' ORDER BY ticket_id' );
$e17_mo = (int) $e17_m['order_id'];
$e17_legacy = array(
	// Active record of the attendee.
	array( 'ticket_id' => (int) $e17_mt[0], 'order_id' => $e17_mo, 'field_id' => $e17_photo, 'subject_email' => 'e17-old@example.com', 'consent_label' => 'E17 Fotos', 'consent_text' => 'Alter Text', 'text_version' => '0', 'text_hash' => SalesConsents::text_hash( 'Alter Text', '0' ), 'source' => 'checkout', 'granted_at' => '2026-01-02 10:00:00', 'withdrawn_at' => null, 'withdrawn_source' => '' ),
	// Ended by a holder change, then granted again by the new holder.
	array( 'ticket_id' => (int) $e17_mt[1], 'order_id' => $e17_mo, 'field_id' => $e17_photo, 'subject_email' => 'e17-prev@example.com', 'consent_label' => 'E17 Fotos', 'consent_text' => 'Alter Text', 'text_version' => '0', 'text_hash' => SalesConsents::text_hash( 'Alter Text', '0' ), 'source' => 'box_office', 'granted_at' => '2026-01-03 09:00:00', 'withdrawn_at' => '2026-01-04 08:00:00', 'withdrawn_source' => 'holder_changed' ),
	array( 'ticket_id' => (int) $e17_mt[1], 'order_id' => $e17_mo, 'field_id' => $e17_photo, 'subject_email' => 'e17-next@example.com', 'consent_label' => 'E17 Fotos', 'consent_text' => 'Alter Text', 'text_version' => '0', 'text_hash' => '', 'source' => 'attendee_link', 'granted_at' => '2026-01-05 12:00:00', 'withdrawn_at' => '2026-01-06 13:00:00', 'withdrawn_source' => 'portal' ),
);
$e17_legacy_ids = array();
foreach ( $e17_legacy as $e17_row ) { $wpdb->insert( "{$p}wpcap_consents", $e17_row ); $e17_legacy_ids[] = (int) $wpdb->insert_id; }
$e17_moved = Consents::migrate_legacy_records();
$e17_m0 = e17_rows( (int) $e17_mt[0] );
$e17_m1 = e17_rows( (int) $e17_mt[1] );
check( 'E17 migration: every record moved, the former table holds none of them any more', $e17_moved >= 3 && 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_consents WHERE consent_id IN (" . implode( ',', $e17_legacy_ids ) . ')' ) && 1 === count( $e17_m0 ) && 4 === count( $e17_m1 ) );
check( 'E17 migration keeps timestamps and meaning: grant/withdrawal rows with their times and sources (holder_changed → holder_change)', 'granted' === $e17_m0[0]->action && '2026-01-02 10:00:00' === $e17_m0[0]->created_at && 'checkout' === $e17_m0[0]->source
	&& array( 'granted', 'withdrawn', 'granted', 'withdrawn' ) === array_map( static fn( $r ) => $r->action, $e17_m1 )
	&& array( '2026-01-03 09:00:00', '2026-01-04 08:00:00', '2026-01-05 12:00:00', '2026-01-06 13:00:00' ) === array_map( static fn( $r ) => $r->created_at, $e17_m1 )
	&& array( 'box_office', 'holder_change', 'attendee_link', 'portal' ) === array_map( static fn( $r ) => $r->source, $e17_m1 ) );
check( 'E17 migration: e-mail becomes the keyed hash (withdrawal refers to its grant), text version = record text hash, note names the former id', Consents::subject_hash( 'e17-old@example.com' ) === $e17_m0[0]->subject_hash && Consents::subject_hash( 'e17-prev@example.com' ) === $e17_m1[1]->subject_hash && Consents::subject_hash( 'e17-next@example.com' ) === $e17_m1[3]->subject_hash && SalesConsents::text_hash( 'Alter Text', '0' ) === $e17_m1[2]->text_version && 'legacy:' . $e17_legacy_ids[0] === $e17_m0[0]->note && false === strpos( wp_json_encode( array_merge( $e17_m0, $e17_m1 ) ), '@' ) );
$e17_mtext = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}wpcap_consent_texts WHERE text_id=%d", (int) $e17_m0[0]->text_id ) );
check( 'E17 migration: the text of the record (label, text, version label) is one shared text row', $e17_mtext && 'Alter Text' === $e17_mtext->body && '0' === $e17_mtext->version_label && (int) $e17_m0[0]->text_id === (int) $e17_m1[2]->text_id );
check( 'E17 migration: current state derived from the log (ticket 1 granted, ticket 2 withdrawn)', Consents::is_granted( (int) $e17_mt[0], $e17_photo ) && ! Consents::is_granted( (int) $e17_mt[1], $e17_photo ) );
$e17_mrec = SalesConsents::for_order( $e17_mo );
check( 'E17 migration: Sales\\Consents::for_order() shows the migrated records as before (3 records, times and sources)', 3 === count( $e17_mrec ) && '2026-01-03 09:00:00' === $e17_mrec[1]->granted_at && '2026-01-04 08:00:00' === $e17_mrec[1]->withdrawn_at && 'holder_change' === $e17_mrec[1]->withdrawn_source && '0' === $e17_mrec[0]->text_version && null === $e17_mrec[0]->withdrawn_at );
$e17_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_consent_log" );
check( 'E17 migration is idempotent (second run moves nothing, adds no row)', 0 === Consents::migrate_legacy_records() && $e17_count === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_consent_log" ) );
// Upgrade path (3.18.8 → 3.18.9): install() runs the migration once the new columns exist (after dbDelta and
// the schema check, before the version is stored). The test bootstrap's dbDelta recreates every table, so
// install() itself is not run here; its order is checked in the source.
$e17_install_src = (string) file_get_contents( WPCAP_PATH . 'src/Installer.php' );
$e17_pos_check = strpos( $e17_install_src, '$missing = self::missing_schema( $all_queries );' );
$e17_pos_mig = strpos( $e17_install_src, 'Consents::migrate_legacy_records();' );
$e17_pos_ver = strpos( $e17_install_src, "update_option( 'wpcap_db_version', self::version() );" );
check( 'E17 upgrade: install() migrates after the schema check and before storing the schema version', false !== $e17_pos_check && false !== $e17_pos_mig && false !== $e17_pos_ver && $e17_pos_check < $e17_pos_mig && $e17_pos_mig < $e17_pos_ver );
// A record the former code wrote during a deferred upgrade (checkbox-flagged field, empty text hash) is moved too.
$wpdb->insert( "{$p}wpcap_consents", array( 'ticket_id' => (int) $e17_mt[0], 'order_id' => $e17_mo, 'field_id' => $e17_news, 'subject_email' => 'e17-old@example.com', 'consent_label' => 'X', 'consent_text' => 'Y', 'text_version' => '9', 'text_hash' => '', 'source' => 'checkout', 'granted_at' => '2026-01-07 07:00:00', 'withdrawn_at' => null, 'withdrawn_source' => '' ) );
$e17_upgrade_id = (int) $wpdb->insert_id;
check( 'E17 upgrade: a record written later is moved by the next run (text hash computed when missing)', 1 === Consents::migrate_legacy_records() && 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_consent_log WHERE note=%s AND created_at='2026-01-07 07:00:00' AND text_version=%s", 'legacy:' . $e17_upgrade_id, SalesConsents::text_hash( 'Y', '9' ) ) ) );
// A failing record is rolled back as a whole (no half-moved record) and stays for the next run.
$wpdb->insert( "{$p}wpcap_consents", array( 'ticket_id' => (int) $e17_mt[0], 'order_id' => $e17_mo, 'field_id' => $e17_photo, 'subject_email' => 'e17-fail@example.com', 'consent_label' => 'E17 Fotos', 'consent_text' => 'Fail', 'text_version' => 'f', 'text_hash' => '', 'source' => 'checkout', 'granted_at' => '2026-01-08 07:00:00', 'withdrawn_at' => '2026-01-09 07:00:00', 'withdrawn_source' => 'portal' ) );
$e17_fail_id = (int) $wpdb->insert_id;
$e17_fail_filter = static function ( $q ) use ( $p ) { return 1 === preg_match( '/^INSERT INTO `?' . preg_quote( $p, '/' ) . 'wpcap_consent_log`?/', (string) $q ) && false !== strpos( (string) $q, "'withdrawn'" ) ? 'SELECT broken FROM nowhere_e17' : $q; };
add_filter( 'query', $e17_fail_filter );
$e17_suppress = $wpdb->suppress_errors( true );
$e17_fail_moved = Consents::migrate_legacy_records();
$wpdb->suppress_errors( $e17_suppress );
remove_filter( 'query', $e17_fail_filter );
check( 'E17 migration: a failing record is rolled back completely and kept for the next run', 0 === $e17_fail_moved && 1 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_consents WHERE consent_id=$e17_fail_id" ) && 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_consent_log WHERE note=%s", 'legacy:' . $e17_fail_id ) ) );
check( 'E17 migration: the retry moves it', 1 === Consents::migrate_legacy_records() && 2 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_consent_log WHERE note=%s", 'legacy:' . $e17_fail_id ) ) );

/* ------------------------------------------------------------------ 8. Privacy export and erasure */
$e17_x = Orders::create( array( 'email' => 'e17-pb@example.com', 'items' => array( array( 'ticket_type_id' => $e17_type, 'quantity' => 1 ) ), 'attendees' => array(
	array( 'ticket_type_id' => $e17_type, 'name' => 'Ida', 'email' => 'e17-ida@example.com', 'answers' => array( 'photo' => '1', 'news' => '1' ) ),
), 'idempotency_key' => 'e17-x-' . uniqid() ), array( 'skip_rate_limit' => true ) );
$e17_xt = (int) $wpdb->get_var( 'SELECT ticket_id FROM ' . $p . 'wpcap_tickets WHERE order_id=' . (int) $e17_x['order_id'] );
$e17_exp_ida = SalesConsents::export( 'e17-ida@example.com' );
$e17_exp_buyer = SalesConsents::export( 'e17-pb@example.com' );
check( 'E17 privacy export by person (hash): the attendee gets her consents with text and version, the buyer none of them', 2 === count( $e17_exp_ida['data'] ) && str_contains( wp_json_encode( $e17_exp_ida ), 'E17 Fotos sind ok.' ) && array() === $e17_exp_buyer['data'] && true === $e17_exp_ida['done'] );
$e17_core_export = PassCaptain\Privacy::export( 'e17-pb@example.com' );
$e17_core_flat = wp_json_encode( $e17_core_export );
check( 'E17 core privacy export of the buyer: the attendee\'s record (type consent) is left out, the checkbox history stays', is_array( $e17_core_export ) && false === strpos( $e17_core_flat, 'E17 Fotos sind ok.' ) && false !== strpos( $e17_core_flat, 'news' ) );
$e17_erase_buyer = SalesConsents::erase( 'e17-pb@example.com' );
check( 'E17 the buyer\'s erasure does not touch the attendee\'s consents', 0 === $e17_erase_buyer['items_removed'] && Consents::is_granted( $e17_xt, $e17_photo ) && Consents::subject_hash( 'e17-ida@example.com' ) === e17_rows( $e17_xt )[0]->subject_hash );
$e17_hooks = array();
$e17_n3 = count( e17_rows( $e17_xt ) );
$e17_erase = SalesConsents::erase( 'e17-ida@example.com' );
$e17_xr = e17_rows( $e17_xt );
check( 'E17 erasure anonymises instead of deleting: consents end (privacy_erasure), all rows stay without person reference', $e17_erase['items_removed'] >= 2 && true === $e17_erase['done'] && count( $e17_xr ) === $e17_n3 + 2 && ! Consents::is_granted( $e17_xt, $e17_photo ) && ! Consents::is_granted( $e17_xt, $e17_news ) && array() === array_filter( $e17_xr, static fn( $r ) => '' !== $r->subject_hash || '' !== $r->ip_hash ) && 2 === count( array_filter( $e17_xr, static fn( $r ) => 'privacy_erasure' === $r->source ) ) );
check( 'E17 erasure: the withdrawal hooks fire without e-mail; the export is empty afterwards', 2 === count( array_filter( $e17_hooks, static fn( $h ) => 'withdrawn' === $h[0] && null === $h[1][0]['email'] ) ) && array() === SalesConsents::export( 'e17-ida@example.com' )['data'] );
check( 'E17 privacy exporter and eraser stay registered under their keys', isset( SalesConsents::register_exporter( array() )['pass-captain-consents'] ) && isset( SalesConsents::register_eraser( array() )['pass-captain-consents'] ) );

// Core erasure of the buyer (whole order anonymised): the attendee's record keeps her reference, the checkbox log is anonymised.
$e17_y = Orders::create( array( 'email' => 'e17-yb@example.com', 'items' => array( array( 'ticket_type_id' => $e17_type, 'quantity' => 1 ) ), 'attendees' => array(
	array( 'ticket_type_id' => $e17_type, 'name' => 'Yan', 'email' => 'e17-yan@example.com', 'answers' => array( 'photo' => '1', 'news' => '1' ) ),
), 'idempotency_key' => 'e17-y-' . uniqid() ), array( 'skip_rate_limit' => true ) );
$e17_yt = (int) $wpdb->get_var( 'SELECT ticket_id FROM ' . $p . 'wpcap_tickets WHERE order_id=' . (int) $e17_y['order_id'] );
$e17_defer = static fn() => false;
add_filter( 'wpcap_privacy_defer_upcoming', $e17_defer );
PassCaptain\Privacy::erase( 'e17-yb@example.com' );
remove_filter( 'wpcap_privacy_defer_upcoming', $e17_defer );
$e17_yr = e17_rows( $e17_yt );
$e17_y_photo = array_values( array_filter( $e17_yr, static fn( $r ) => $e17_photo === (int) $r->field_id ) );
$e17_y_news = array_values( array_filter( $e17_yr, static fn( $r ) => $e17_news === (int) $r->field_id ) );
check( 'E17 core erasure of the buyer: checkbox consent ended and anonymised; the attendee\'s own record untouched (her request or the retention anonymises it)', ! Consents::is_granted( $e17_yt, $e17_news ) && array() === array_filter( $e17_y_news, static fn( $r ) => '' !== $r->subject_hash ) && 1 === count( $e17_y_photo ) && Consents::subject_hash( 'e17-yan@example.com' ) === $e17_y_photo[0]->subject_hash );

/* ------------------------------------------------------------------ 9. Retention anonymises (no deletion) */
$e17_rcount = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_consent_log WHERE field_id=$e17_photo" );
check( 'E17 retention keeps the reference before end + retention days', 0 === SalesConsents::retention( time() ) || '' !== (string) $wpdb->get_var( $wpdb->prepare( "SELECT subject_hash FROM {$p}wpcap_consent_log WHERE ticket_id=%d AND field_id=%d", $e17_yt, $e17_photo ) ) );
$e17_ret = SalesConsents::retention( time() + 3 * 365 * DAY_IN_SECONDS );
check( 'E17 retention after end + retention days anonymises the records of type consent, deletes nothing', $e17_ret >= 1 && $e17_rcount === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p}wpcap_consent_log WHERE field_id=$e17_photo" ) && 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_consent_log l JOIN {$p}wpcap_tickets t ON t.ticket_id=l.ticket_id JOIN {$p}wpcap_ticket_types tt ON tt.ticket_type_id=t.ticket_type_id WHERE l.field_id=%d AND tt.ticket_type_id=%d AND l.subject_hash<>''", $e17_photo, $e17_type ) ) );

remove_action( 'wpcap_consent_granted', $e17_g, 10 );
remove_action( 'wpcap_consent_withdrawn', $e17_w, 10 );
remove_filter( 'wp_pass_captain_connectors_v1', $e17_conn_filter );
update_option( 'wpcap_enabled_connectors', $e17_enabled_before );
if ( $e17_sid ) {
	$wpdb->query( "DELETE FROM {$p}wpcap_webhook_deliveries WHERE subscription_id=$e17_sid" );
	$wpdb->query( "DELETE FROM {$p}wpcap_webhook_subscriptions WHERE subscription_id=$e17_sid" );
}
$GLOBALS['wpcap_test_hooks']       = $e17_saved_hooks;
$GLOBALS['wpcap_test_user_id']     = $e17_saved_user;
$GLOBALS['wpcap_test_denied_caps'] = $e17_saved_denied;
if ( null === $e17_saved_dns ) { unset( $GLOBALS['wpcap_test_dns'] ); } else { $GLOBALS['wpcap_test_dns'] = $e17_saved_dns; }
