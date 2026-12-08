<?php
/**
 * SET-PC-14 follow-up (C2/C5): own invoice layout per organizer in the agent model.
 *
 * An organizer (wpcap_partners.invoice_layout) may carry its own invoice layout; an invoice issued in its name
 * (agent model) takes it as a whole instead of the setting invoice_layout (logo, footer and seller identifiers of
 * the organizer included). Without one the setting applies as before (agent model: language and payment term
 * only). Frozen at issue: older invoices stay unchanged when the organizer's layout changes. The document API
 * returns it as `layout`. Preview per organizer; the logo field explains that the logo is a media reference.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

require_once dirname( __DIR__ ) . '/lib/fixtures_shared.php';

use PassCaptain\Api\Invoices as IplApi;
use PassCaptain\InvoiceLayout;
use PassCaptain\Invoices;
use PassCaptain\Orders;
use PassCaptain\Partners\AdminPage as IplAdmin;
use PassCaptain\Partners\Repository as IplPartners;
use PassCaptain\Partners\SalesModel;
use PassCaptain\Printing\InvoicePdf;
use PassCaptain\Settings;
use PassCaptain\SettingsSchema;

echo "SET-PC-14 own invoice layout per organizer (agent model)\n";
global $wpdb;
$p = $wpdb->prefix;
PassCaptain\Modules\Partners::register();
$ipl_option = get_option( Settings::OPTION, array() );
$ipl_set = static function ( array $values ) { Settings::update( $values ); Settings::flush(); SettingsSchema::flush(); };
$ipl_set( array( 'invoice_layout' => InvoiceLayout::defaults(), 'auto_invoice' => 0, 'refund_approval_threshold' => 0, 'service_fee_ticket_minor' => 0, 'service_fee_order_minor' => 0, 'seller_name' => 'Plattform GmbH', 'seller_address' => "Ring 1\n1010 Wien", 'seller_vat_id' => 'DE999999999', 'seller_country' => 'DE' ) );
$GLOBALS['wpcap_test_user_id'] = 1;
$GLOBALS['wpcap_test_denied_caps'] = array();

$ipl_png = WPCAP_PATH . 'assets/offline-scanner/icon-192.png';
$ipl_logo_file = static function ( $file, $id ) use ( $ipl_png ) { return in_array( (int) $id, array( 4731, 4732 ), true ) ? $ipl_png : $file; };
add_filter( 'wpcap_print_logo_file', $ipl_logo_file, 10, 2 );
PassCaptain\Printing\Templates::reset_logos();

$ipl_event_of = static function ( $type ) use ( $wpdb, $p ) { return (int) $wpdb->get_var( "SELECT o.event_id FROM {$p}wpcap_ticket_types tt JOIN {$p}wpcap_occurrences o ON o.occurrence_id=tt.occurrence_id WHERE tt.ticket_type_id=" . (int) $type ); };
$ipl_paid = static function ( $email, $type ) {
	wpcap_test_reset_transients();
	$order = Orders::create( array( 'email' => $email, 'items' => array( array( 'ticket_type_id' => $type, 'quantity' => 1 ) ), 'idempotency_key' => 'ipl-' . wp_generate_uuid4() ) );
	if ( is_wp_error( $order ) ) { return array( 0, 0 ); }
	Orders::confirm_manual_payment( $order['order_id'] );
	$invoice = Invoices::issue_for_order( $order['order_id'] );
	return array( (int) $order['order_id'], is_array( $invoice ) ? (int) $invoice['invoice_id'] : 0 );
};
$ipl_snapshot = static function ( $invoice_id ) use ( $wpdb, $p ) { return (array) json_decode( (string) $wpdb->get_var( $wpdb->prepare( "SELECT buyer_snapshot FROM {$p}wpcap_invoices WHERE invoice_id=%d", $invoice_id ) ), true ); };

$ipl_type_own = make_type( 100, 10, 2000 );   // agent organizer with its own layout
$ipl_type_plain = make_type( 100, 10, 2000 ); // agent organizer without own layout
$ipl_type_oname = make_type( 100, 10, 2000 ); // own_name organizer with a layout (not the seller)
$ipl_base = array( 'currency' => 'EUR', 'commission' => '10', 'fee_per_ticket' => '0', 'fee_tax_rate' => '19', 'country' => 'DE', 'vat_id' => 'DE123456789' );

/* ------------------------------------------------------------------ Save / validation */

$ipl_org_layout = array(
	'logo' => '4731',
	'footer' => "Konzertbüro Nord GmbH · Hafenstr. 3\r\nBank: IBAN DE11 1111 1111 1111 1111 11",
	'payment_days' => '10',
	'payment_note' => 'Bitte {invoice_number} bis {due_date} überweisen.',
	'seller_ids' => array( array( 'label' => 'Handelsregister', 'value' => 'HRB 777, AG Hamburg' ), array( 'label' => '', 'value' => '' ) ),
	'language' => '',
	'translations' => array(),
);
$ipl_r = IplAdmin::admin_action( $ipl_base + array( 'do' => 'save_partner', 'name' => 'Konzertbüro Nord', 'billing_address' => "Hafenstr. 3\n20457 Hamburg", 'sales_model' => 'agent', 'legal_name' => 'Konzertbüro Nord GmbH', 'invoice_prefix' => 'KBN', 'event_ids' => array( $ipl_event_of( $ipl_type_own ) ), 'invoice_layout' => $ipl_org_layout ) );
$ipl_own = (int) ( $ipl_r['partner_id'] ?? 0 );
$ipl_own_layout = $ipl_own ? InvoiceLayout::of_partner( IplPartners::get( $ipl_own ) ) : null;
check( 'C2 save: the partner form stores the own layout in canonical form', $ipl_own > 0 && is_array( $ipl_own_layout ) && 4731 === $ipl_own_layout['logo'] && 10 === $ipl_own_layout['payment_days'] && 1 === count( $ipl_own_layout['seller_ids'] ) && "Konzertbüro Nord GmbH · Hafenstr. 3\nBank: IBAN DE11 1111 1111 1111 1111 11" === $ipl_own_layout['footer'] );

$ipl_r2 = IplAdmin::admin_action( $ipl_base + array( 'do' => 'save_partner', 'name' => 'Theater Süd', 'billing_address' => "Gasse 1\n80331 München", 'sales_model' => 'agent', 'invoice_prefix' => 'THS', 'event_ids' => array( $ipl_event_of( $ipl_type_plain ) ), 'invoice_layout' => InvoiceLayout::defaults() ) );
$ipl_plain = (int) ( $ipl_r2['partner_id'] ?? 0 );
check( 'C2 save: all fields empty = no own layout (column empty)', $ipl_plain > 0 && null === InvoiceLayout::of_partner( IplPartners::get( $ipl_plain ) ) && '' === (string) IplPartners::get( $ipl_plain )->invoice_layout );

$ipl_r3 = IplAdmin::admin_action( $ipl_base + array( 'do' => 'save_partner', 'name' => 'Eigenhändler West', 'billing_address' => "Weg 9\n50667 Köln", 'sales_model' => 'own_name', 'event_ids' => array( $ipl_event_of( $ipl_type_oname ) ), 'invoice_layout' => array_merge( $ipl_org_layout, array( 'logo' => '4732', 'footer' => 'Fußzeile West' ) ) ) );
$ipl_oname = (int) ( $ipl_r3['partner_id'] ?? 0 );

$ipl_bad = IplPartners::save( array( 'name' => 'Konzertbüro Nord', 'invoice_layout' => array( 'logo' => '999999', 'payment_days' => '500', 'seller_ids' => array( array( 'label' => 'HRB', 'value' => '' ) ) ) ), $ipl_own );
check( 'C2 save: an invalid layout is refused like the setting (400), the stored layout stays', is_wp_error( $ipl_bad ) && 'wpcap_invoice_layout' === $ipl_bad->get_error_code() && 400 === ( $ipl_bad->get_error_data()['status'] ?? 0 ) && 3 === count( (array) ( $ipl_bad->get_error_data()['messages'] ?? array() ) ) && $ipl_own_layout === InvoiceLayout::of_partner( IplPartners::get( $ipl_own ) ) );
IplPartners::save( array( 'name' => 'Konzertbüro Nord', 'billing_address' => "Hafenstr. 3\n20457 Hamburg", 'vat_id' => 'DE123456789', 'commission_bp' => 1000 ), $ipl_own );
check( 'C2 save: an update without the layout key keeps the own layout', $ipl_own_layout === InvoiceLayout::of_partner( IplPartners::get( $ipl_own ) ) );

/* ------------------------------------------------------------------ Issue */

// The setting has values too: the platform's logo/footer/identifiers and a 30-day term.
$ipl_global = InvoiceLayout::sanitize( array( 'logo' => '4732', 'footer' => 'Plattform GmbH · Fußzeile', 'payment_days' => '30', 'payment_note' => '', 'seller_ids' => array( array( 'label' => 'Plattform-Register', 'value' => 'FN 1' ) ), 'language' => '', 'translations' => array() ) );
$ipl_set( array( 'invoice_layout' => $ipl_global ) );

list( $ipl_o1, $ipl_i1 ) = $ipl_paid( 'ipl-own@example.com', $ipl_type_own );
$ipl_s1 = $ipl_snapshot( $ipl_i1 );
$ipl_l1 = (array) ( $ipl_s1['layout'] ?? array() );
check( 'C2 issue: invoice of an organizer with own layout (agent model) freezes the organizer layout as a whole', $ipl_i1 > 0 && SalesModel::AGENT === ( $ipl_s1['sales_model'] ?? '' ) && $ipl_own === (int) ( $ipl_s1['partner_id'] ?? 0 )
	&& 4731 === ( $ipl_l1['logo'] ?? 0 ) && 10 === ( $ipl_l1['payment_days'] ?? 0 ) && 'Bitte {invoice_number} bis {due_date} überweisen.' === ( $ipl_l1['payment_note'] ?? '' )
	&& array( array( 'label' => 'Handelsregister', 'value' => 'HRB 777, AG Hamburg' ) ) === ( $ipl_l1['seller_ids'] ?? null ) && false !== strpos( (string) ( $ipl_l1['footer'] ?? '' ), 'Konzertbüro Nord GmbH' ) );
$ipl_html1 = Invoices::render_html( $ipl_i1 );
$ipl_pdf1 = wpcap_pdf_plain( InvoicePdf::render( $ipl_i1 ) );
check( 'C2 documents: view and PDF show the organizer identifiers, footer and payment note, none of the platform layout', false !== strpos( $ipl_html1, 'Handelsregister: HRB 777, AG Hamburg' ) && false !== strpos( $ipl_html1, 'wpcap-invoice-footer' ) && false !== strpos( $ipl_html1, 'Konzertbüro Nord GmbH · Hafenstr. 3' ) && false === strpos( $ipl_html1, 'Plattform-Register' ) && false === strpos( $ipl_html1, 'Plattform GmbH · Fußzeile' )
	&& false !== strpos( $ipl_pdf1, 'Handelsregister: HRB 777' ) && false !== strpos( $ipl_pdf1, 'Bank: IBAN DE11' ) && false !== strpos( $ipl_pdf1, "\nBI /W " ) && false === strpos( $ipl_pdf1, 'Plattform-Register' ) );
$ipl_api1 = IplApi::get( $ipl_i1 );
$ipl_al = is_array( $ipl_api1 ) ? $ipl_api1['layout'] : null;
check( 'C2 API: layout of the organizer invoice (logo id, footer, identifiers, term, printed terms)', is_array( $ipl_al ) && 4731 === $ipl_al['logo_id'] && 10 === $ipl_al['payment_days'] && '' !== $ipl_al['due_date'] && false !== strpos( $ipl_al['payment_terms'], (string) $ipl_api1['number'] ) && array( array( 'label' => 'Handelsregister', 'value' => 'HRB 777, AG Hamburg' ) ) === $ipl_al['seller_identifiers'] && false !== strpos( $ipl_al['footer'], 'Bank: IBAN DE11' ) && array( 'language', 'logo_id', 'footer', 'payment_days', 'due_date', 'payment_terms', 'seller_identifiers' ) === array_keys( $ipl_al ) );

list( $ipl_o2, $ipl_i2 ) = $ipl_paid( 'ipl-plain@example.com', $ipl_type_plain );
$ipl_l2 = (array) ( $ipl_snapshot( $ipl_i2 )['layout'] ?? array() );
$ipl_api2 = IplApi::get( $ipl_i2 );
check( 'C2 issue: organizer without own layout = setting as before (agent model: term only, no platform logo/footer/identifiers)', $ipl_i2 > 0 && 0 === ( $ipl_l2['logo'] ?? -1 ) && '' === ( $ipl_l2['footer'] ?? 'x' ) && array() === ( $ipl_l2['seller_ids'] ?? null ) && 30 === ( $ipl_l2['payment_days'] ?? 0 )
	&& is_array( $ipl_api2 ) && is_array( $ipl_api2['layout'] ) && 0 === $ipl_api2['layout']['logo_id'] && array() === $ipl_api2['layout']['seller_identifiers'] && 30 === $ipl_api2['layout']['payment_days'] );

list( $ipl_o3, $ipl_i3 ) = $ipl_paid( 'ipl-oname@example.com', $ipl_type_oname );
$ipl_l3 = (array) ( $ipl_snapshot( $ipl_i3 )['layout'] ?? array() );
check( 'C2 issue: an own_name organizer is not the seller, its layout is not used (platform setting)', $ipl_oname > 0 && $ipl_i3 > 0 && 4732 === ( $ipl_l3['logo'] ?? 0 ) && 'Plattform GmbH · Fußzeile' === ( $ipl_l3['footer'] ?? '' ) && 30 === ( $ipl_l3['payment_days'] ?? 0 ) );

/* ------------------------------------------------------------------ Old invoices stay unchanged */

$ipl_s1_before = $ipl_snapshot( $ipl_i1 );
$ipl_s2_before = $ipl_snapshot( $ipl_i2 );
IplAdmin::admin_action( $ipl_base + array( 'do' => 'save_partner', 'id' => $ipl_own, 'name' => 'Konzertbüro Nord', 'billing_address' => "Hafenstr. 3\n20457 Hamburg", 'sales_model' => 'agent', 'legal_name' => 'Konzertbüro Nord GmbH', 'invoice_prefix' => 'KBN', 'invoice_layout' => array_merge( $ipl_org_layout, array( 'footer' => 'Neue Fußzeile Nord', 'seller_ids' => array() ) ) ) );
IplAdmin::admin_action( $ipl_base + array( 'do' => 'save_partner', 'id' => $ipl_plain, 'name' => 'Theater Süd', 'billing_address' => "Gasse 1\n80331 München", 'sales_model' => 'agent', 'invoice_prefix' => 'THS', 'invoice_layout' => array_merge( InvoiceLayout::defaults(), array( 'footer' => 'Theater Süd Fußzeile' ) ) ) );
$ipl_html1b = Invoices::render_html( $ipl_i1 );
check( 'C2 frozen: changing the organizer layout leaves issued invoices unchanged (snapshot, view, API)', $ipl_s1_before === $ipl_snapshot( $ipl_i1 ) && $ipl_s2_before === $ipl_snapshot( $ipl_i2 ) && false !== strpos( $ipl_html1b, 'Handelsregister: HRB 777' ) && false === strpos( $ipl_html1b, 'Neue Fußzeile Nord' ) && $ipl_al === IplApi::get( $ipl_i1 )['layout'] && false === strpos( Invoices::render_html( $ipl_i2 ), 'Theater Süd Fußzeile' ) );
list( $ipl_o4, $ipl_i4 ) = $ipl_paid( 'ipl-new@example.com', $ipl_type_own );
$ipl_l4 = (array) ( $ipl_snapshot( $ipl_i4 )['layout'] ?? array() );
check( 'C2 frozen: a new invoice takes the changed organizer layout', $ipl_i4 > 0 && 'Neue Fußzeile Nord' === ( $ipl_l4['footer'] ?? '' ) && array() === ( $ipl_l4['seller_ids'] ?? null ) );

// Correction of the organizer invoice: layout of its invoice without the payment term.
$ipl_ticket = tickets( $ipl_o1 )[0] ?? null;
$ipl_refund = $ipl_ticket ? PassCaptain\Refunds::request( $ipl_o1, array( (int) $ipl_ticket->ticket_id ), 'C2', 'ipl-r1', array( 'system' => true ) ) : null;
$ipl_credit = is_array( $ipl_refund ) && ! empty( $ipl_refund['refund_id'] ) ? Invoices::credit_note_for_refund( (int) $ipl_refund['refund_id'] ) : null;
$ipl_capi = is_array( $ipl_credit ) ? IplApi::get( (int) $ipl_credit['credit_note_id'], 'correction' ) : null;
check( 'C2 correction: the organizer layout of its invoice without payment term', is_array( $ipl_capi ) && is_array( $ipl_capi['layout'] ) && 4731 === $ipl_capi['layout']['logo_id'] && 0 === $ipl_capi['layout']['payment_days'] && '' === $ipl_capi['layout']['payment_terms'] && 1 === count( $ipl_capi['layout']['seller_identifiers'] ) );

/* ------------------------------------------------------------------ Preview and admin form */

$ipl_prev = InvoiceLayout::preview_data( IplPartners::get( $ipl_own ) );
$ipl_prev_html = Invoices::render_document( $ipl_prev['invoice'], $ipl_prev['lines'], array(), $ipl_prev['snapshot'], array(), true );
check( 'C2 preview: sample invoice in the organizer name with its layout, nothing stored', SalesModel::AGENT === $ipl_prev['snapshot']['sales_model'] && 'Konzertbüro Nord GmbH' === $ipl_prev['snapshot']['seller']['name'] && 'Neue Fußzeile Nord' === ( $ipl_prev['snapshot']['layout']['footer'] ?? '' ) && false !== strpos( $ipl_prev_html, 'Neue Fußzeile Nord' ) && str_starts_with( InvoicePdf::render_document( $ipl_prev['invoice'], $ipl_prev['lines'], array(), $ipl_prev['snapshot'] ), '%PDF' ) && 0 === (int) $ipl_prev['invoice']->invoice_id );
$ipl_prev_plain = InvoiceLayout::preview_data( IplPartners::get( $ipl_oname ) );
check( 'C2 preview: an own_name organizer previews the platform invoice (its layout is not used)', SalesModel::OWN_NAME === $ipl_prev_plain['snapshot']['sales_model'] && 'Plattform GmbH' === $ipl_prev_plain['snapshot']['seller']['name'] && 'Plattform GmbH · Fußzeile' === ( $ipl_prev_plain['snapshot']['layout']['footer'] ?? '' ) );
IplAdmin::admin_action( $ipl_base + array( 'do' => 'save_partner', 'id' => $ipl_plain, 'name' => 'Theater Süd', 'billing_address' => "Gasse 1\n80331 München", 'sales_model' => 'agent', 'invoice_prefix' => 'THS', 'invoice_layout' => InvoiceLayout::defaults() ) );
$ipl_prev_agent = InvoiceLayout::preview_data( IplPartners::get( $ipl_plain ) );
check( 'C2 preview: an agent organizer without own layout previews the setting in the agent model (term only)', SalesModel::AGENT === $ipl_prev_agent['snapshot']['sales_model'] && 0 === ( $ipl_prev_agent['snapshot']['layout']['logo'] ?? -1 ) && '' === ( $ipl_prev_agent['snapshot']['layout']['footer'] ?? 'x' ) && 30 === ( $ipl_prev_agent['snapshot']['layout']['payment_days'] ?? 0 ) );
$ipl_url = InvoiceLayout::preview_url( 'pdf', $ipl_own );
check( 'C2 preview: URL with organizer id and its own nonce', false !== strpos( $ipl_url, 'partner_id=' . $ipl_own ) && false !== strpos( $ipl_url, 'format=pdf' ) && $ipl_url !== InvoiceLayout::preview_url( 'pdf' ) );

ob_start();
$ipl_ref = new ReflectionMethod( IplAdmin::class, 'render_partner_form' );
$ipl_ref->setAccessible( true );
$ipl_ref->invoke( null, IplPartners::get( $ipl_own ) );
$ipl_form = (string) ob_get_clean();
check( 'C2/C5 partner form: layout fields with the stored values, logo hint, preview links', false !== strpos( $ipl_form, 'id="wpcap-pa-invoice-layout"' ) && false !== strpos( $ipl_form, 'name="invoice_layout[seller_ids][0][label]"' ) && false !== strpos( $ipl_form, 'Neue Fußzeile Nord' ) && false !== strpos( $ipl_form, esc_html( InvoiceLayout::logo_hint() ) ) && false !== strpos( $ipl_form, 'wpcap_invoice_layout_preview' ) && false !== strpos( $ipl_form, 'Rechtsprüfung' ) );
ob_start();
PassCaptain\Admin\SettingsPage::render( 'invoices' );
$ipl_settings = (string) ob_get_clean();
check( 'C5 settings screen: the global logo field carries the hint (upload anew, do not replace)', false !== strpos( $ipl_settings, 'id="wpcap-set-invoice_layout"' ) && false !== strpos( $ipl_settings, esc_html( InvoiceLayout::logo_hint() ) ) );

remove_filter( 'wpcap_print_logo_file', $ipl_logo_file, 10 );
PassCaptain\Printing\Templates::reset_logos();
update_option( Settings::OPTION, $ipl_option );
Settings::flush();
SettingsSchema::flush();
