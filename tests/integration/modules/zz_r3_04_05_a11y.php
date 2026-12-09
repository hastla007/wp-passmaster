<?php
/**
 * R3-04: final/destructive admin actions ask for confirmation (data-wpcap-confirm, assets/admin-confirm.js).
 * R3-05: input fields with only a placeholder get an accessible name; "Entfernen" buttons name their object.
 *
 * Renders the event sales section and the occurrence staff section, and scans src/ statically for
 * destructive forms (including actions given as class constants) and placeholder-only fields.
 *
 * @package PassCaptain
 */
// phpcs:ignoreFile

require_once dirname( __DIR__ ) . '/lib/fixtures_shared.php';
require_once dirname( __DIR__ ) . '/lib/admin_render_stubs.php';

use PassCaptain\Admin\SecurityScreens;
use PassCaptain\Sales\AdminSections;
use PassCaptain\Sales\BuyerLimits;
use PassCaptain\Sales\PriceRules;

PassCaptain\Modules\SalesRules::register();
global $wpdb;
$p = $wpdb->prefix;

echo "R3-04/R3-05: confirmation for final admin actions, accessible names\n";

$r3_src = static function ( $rel ) { return (string) file_get_contents( WPCAP_PATH . $rel ); };

/* ---------------------------------------------------------------- R3-04: rendered sales section */
$r3_type = make_type( 50, 10, 1000 );
$r3_occ = (int) $wpdb->get_var( "SELECT occurrence_id FROM {$p}wpcap_ticket_types WHERE ticket_type_id=" . (int) $r3_type );
$r3_event = (int) $wpdb->get_var( "SELECT event_id FROM {$p}wpcap_occurrences WHERE occurrence_id=" . $r3_occ );
$r3_rule = AdminSections::action( array( 'do' => 'rule_save', 'event_id' => $r3_event, 'kind' => 'last_minute', 'hours_before' => 2, 'price_mode' => 'fixed', 'amount' => '10', 'label' => 'R3 Spätbucher' ) );
$r3_limit = BuyerLimits::create( $r3_event, array( 'max_quantity' => 4, 'match_by' => 'email' ) );
$GLOBALS['wpcap_test_denied_caps'] = array();
ob_start();
AdminSections::render( (object) array( 'event_id' => $r3_event, 'status' => 'published' ), true );
$r3_html = (string) ob_get_clean();
preg_match_all( '/<button[^>]*>Entfernen<\/button>/u', $r3_html, $r3_remove );
check( 'R3-04: fixture has one price rule and one buyer limit, both with a remove button', is_array( $r3_rule ) && ! empty( $r3_rule['rule_id'] ) && is_int( $r3_limit ) && 2 === count( $r3_remove[0] ) );
$r3_rule_btn = (string) ( $r3_remove[0][0] ?? '' );
$r3_limit_btn = (string) ( $r3_remove[0][1] ?? '' );
check( 'R3-04: removing a price rule asks first and names the rule', false !== strpos( $r3_rule_btn, 'data-wpcap-confirm="Preisregel „R3 Spätbucher“ wirklich entfernen?"' ) );
check( 'R3-04: removing a buyer limit asks first', false !== strpos( $r3_limit_btn, 'data-wpcap-confirm="Käuferlimit für „' ) && false !== strpos( $r3_limit_btn, 'wirklich entfernen?"' ) );
check( 'R3-05: both "Entfernen" buttons carry an aria-label with the object', false !== strpos( $r3_rule_btn, 'aria-label="Preisregel „R3 Spätbucher“ entfernen"' ) && 1 === preg_match( '/aria-label="Käuferlimit für „[^"]+“ entfernen"/u', $r3_limit_btn ) );

/* ---------------------------------------------------------------- R3-04: rendered occurrence staff */
$wpdb->insert( "{$p}wpcap_occurrence_staff", array( 'occurrence_id' => $r3_occ, 'event_id' => $r3_event, 'user_id' => 9971, 'capability' => 'wpcap_checkin' ) );
ob_start();
SecurityScreens::render_occurrence_staff( (object) array( 'occurrence_id' => $r3_occ ) );
$r3_staff = (string) ob_get_clean();
$r3_staff_form = preg_match( '/<form[^>]*>(?:(?!<\/form>).)*name="action" value="wpcap_remove_occurrence_staff"(?:(?!<\/form>).)*<\/form>/su', $r3_staff, $r3_sm ) ? $r3_sm[0] : '';
check( 'R3-04: removing occurrence staff asks first and names the person', '' !== $r3_staff_form && 1 === preg_match( '/^<form[^>]*data-wpcap-confirm="[^"]*#9971[^"]*aus dem Einlasspersonal dieses Termins entfernen\?"/u', $r3_staff_form ) );
check( 'R3-05: occurrence staff "Entfernen" button names the person', 1 === preg_match( '/<button[^>]*aria-label="[^"]*#9971[^"]*aus dem Einlasspersonal dieses Termins entfernen"[^>]*>Entfernen<\/button>/u', $r3_staff_form ) );
$wpdb->delete( "{$p}wpcap_occurrence_staff", array( 'occurrence_id' => $r3_occ, 'user_id' => 9971 ) );

/* ---------------------------------------------------------------- R3-04: further locations (source) */
$r3_fis = $r3_src( 'src/Modules/Fiscalization.php' );
check( 'R3-04: efsta full void asks first ("nur einen Sendeversuch")', 1 === preg_match( "/wpcap_fiscal_submit_efsta_void.{0,600}data-wpcap-confirm=\"' \\. esc_attr__\\( 'efsta-Vollstorno jetzt senden\\? Es gibt nur einen Sendeversuch\\.'/s", $r3_fis ) );
check( 'R3-04: removing the seat map link asks first', 1 === preg_match( "/open_form\\( 'wpcap_seating_unlink' \\).{0,400}data-wpcap-confirm=/s", $r3_src( 'src/Seating/AdminPage.php' ) ) );
check( 'R3-04: revoking support access asks first and names the person', 1 === preg_match( "/open_form\\( self::REVOKE_ACTION, null, '[^']*data-wpcap-confirm=\"' \\. esc_attr\\( sprintf\\(.{0,80}Supportzugriff für %s jetzt widerrufen\\?/s", $r3_src( 'src/Admin/SecurityScreens.php' ) ) );

// Generalised A381 scan: also resolves actions given as class constants (self::X) and counts "unlink".
$r3_missing = array();
$r3_exempt = array( 'wpcap_cancel_occurrence', 'wpcap_cancel_event', 'wpcap_pos_device_cancel' );
$r3_it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( WPCAP_PATH . 'src', FilesystemIterator::SKIP_DOTS ) );
foreach ( $r3_it as $r3_file ) {
	if ( 'php' !== $r3_file->getExtension() ) { continue; }
	$r3_text = (string) file_get_contents( $r3_file->getPathname() );
	preg_match_all( "/const\\s+([A-Z_]+)\\s*=\\s*'([a-z_]+)'/", $r3_text, $r3_cm );
	$r3_consts = array_combine( $r3_cm[1], $r3_cm[2] );
	$r3_lines = explode( "\n", $r3_text );
	foreach ( $r3_lines as $r3_n => $r3_line ) {
		if ( ! preg_match( "/open_form\\(\\s*(?:'([a-z_]+)'|self::([A-Z_]+))/", $r3_line, $r3_m ) ) { continue; }
		$r3_action = '' !== $r3_m[1] ? $r3_m[1] : ( $r3_consts[ $r3_m[2] ?? '' ] ?? '' );
		if ( ! preg_match( '/(?:delete|remove|revoke|purge|discard|erase|unpair|unlink|cancel)/', $r3_action ) || in_array( $r3_action, $r3_exempt, true ) ) { continue; }
		$r3_window = implode( "\n", array_slice( $r3_lines, $r3_n, 13 ) );
		if ( false === strpos( $r3_window, 'wpcap-confirm' ) && false === strpos( $r3_window, 'confirm(' ) ) {
			$r3_missing[] = str_replace( WPCAP_PATH, '', $r3_file->getPathname() ) . ':' . ( $r3_n + 1 ) . ' ' . $r3_action;
		}
	}
}
check( 'R3-04: every destructive form (literal or constant action, incl. unlink) asks first' . ( $r3_missing ? ' – missing: ' . implode( ', ', $r3_missing ) : '' ), ! $r3_missing );
check( 'R3-04: no inline JS confirm handlers (strict CSP)', 0 === preg_match( '/onclick=|onsubmit=/i', $r3_fis . $r3_src( 'src/Seating/AdminPage.php' ) . $r3_src( 'src/Admin/SecurityScreens.php' ) . $r3_src( 'src/Sales/AdminSections.php' ) ) );

/* ---------------------------------------------------------------- R3-05: named locations */
$r3_named = array(
	'Storno-Grund (Bestellung)' => array( 'src/Admin/OrdersPage.php', "/name=\"reason\" placeholder=\"' \\. esc_attr__\\( 'Grund \\(optional\\)'[^;]*Forms::aria_label\\( __\\( 'Grund der Stornierung \\(optional\\)'/" ),
	'Ablehnungsgrund (Erstattung)' => array( 'src/Admin/OrdersPage.php', "/placeholder=\"<\\?php esc_attr_e\\( 'Grund der Ablehnung', 'pass-captain' \\); \\?>\" aria-label=\"<\\?php esc_attr_e\\( 'Grund der Ablehnung'/" ),
	'Widerrufsgrund (Ticket)' => array( 'src/Admin/TicketsPage.php', "/placeholder=\"<\\?php esc_attr_e\\( 'Grund', 'pass-captain' \\); \\?>\" aria-label=\"<\\?php esc_attr_e\\( 'Grund des Widerrufs'/" ),
	'Notiz (Einlasskonflikt)' => array( 'src/Admission/ConflictsPage.php', "/name=\"note\"[^\\n]*aria-label=\"<\\?php esc_attr_e\\( 'Notiz zur Klärung'/" ),
	'Grund (Übergabe stornieren)' => array( 'src/BoxOffice/ShiftPage.php', "/name=\"reason\"[^\\n]*aria-label=\"' \\. esc_attr__\\( 'Grund für das Stornieren der Übergabe'/" ),
	'Zahlungsreferenz (Abrechnung)' => array( 'src/Partners/AdminPage.php', "/name=\"reference\"[^\\n]*aria-label=\"' \\. esc_attr__\\( 'Zahlungsreferenz'/" ),
	'Person zuweisen (Einlassbereich)' => array( 'src/Admission/RulesPage.php', "/name=\"user\" placeholder=[^\\n]*aria-label=/" ),
);
foreach ( $r3_named as $r3_label => $r3_def ) {
	check( 'R3-05: ' . $r3_label . ' has an accessible name', 1 === preg_match( $r3_def[1] . 'u', $r3_src( $r3_def[0] ) ) );
}

// Guard: no <input>/<textarea> in src/ relies on its placeholder alone. Accepted names: aria-label(ledby),
// Forms::aria_label(), an id (for a <label for>), or an enclosing <label> on the same line.
$r3_bare = array();
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( WPCAP_PATH . 'src', FilesystemIterator::SKIP_DOTS ) ) as $r3_file ) {
	if ( 'php' !== $r3_file->getExtension() ) { continue; }
	foreach ( file( $r3_file->getPathname() ) as $r3_n => $r3_line ) {
		$r3_line = (string) preg_replace( '/<\?php.*?\?>/', 'X', $r3_line );
		if ( ! preg_match_all( '/<(?:input|textarea)\b[^>]*placeholder=[^>]*>/', $r3_line, $r3_pm, PREG_OFFSET_CAPTURE ) ) { continue; }
		foreach ( $r3_pm[0] as $r3_hit ) {
			if ( preg_match( '/aria-label|aria_label\(|aria-labelledby|\bid=/', $r3_hit[0] ) ) { continue; }
			$r3_before = substr( $r3_line, 0, $r3_hit[1] );
			$r3_open = strrpos( $r3_before, '<label' );
			$r3_close = strrpos( $r3_before, '</label' );
			if ( false !== $r3_open && ( false === $r3_close || $r3_open > $r3_close ) ) { continue; }
			$r3_bare[] = str_replace( WPCAP_PATH, '', $r3_file->getPathname() ) . ':' . ( $r3_n + 1 );
		}
	}
}
check( 'R3-05: no input field in src/ has only a placeholder as its name' . ( $r3_bare ? ' – ' . implode( ', ', $r3_bare ) : '' ), ! $r3_bare );
