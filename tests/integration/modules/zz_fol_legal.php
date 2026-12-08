<?php
/**
 * Owner decisions of 08.12.2026 on legal texts, thresholds and the organizer snapshot:
 * - D10 (SET-PC-25 / SET-PC-P3-04): built-in small-business notes only for DE and AT; elsewhere an own note
 *   is mandatory when saving, invoices print no foreign text, legacy gaps get an admin notice.
 * - D11 (SET-PC-P3-10): new installs start without a withdrawal notice text; existing installs keep the
 *   former default and stored texts (migration).
 * - D13 (SET-PC-P3-03): threshold for the billing address per currency, the single value as fallback.
 * - D3 (§ 312f BGB): contract partner of an agent-model order frozen when the order is created.
 *
 * @package PassCaptain
 */

// phpcs:ignoreFile

use PassCaptain\Billing;
use PassCaptain\Frontend\LegalNotice;
use PassCaptain\Installer;
use PassCaptain\Invoices;
use PassCaptain\Orders;
use PassCaptain\Partners\Repository as FlPartners;
use PassCaptain\Partners\SalesModel;
use PassCaptain\Settings;
use PassCaptain\SettingsSchema;

global $wpdb;
$p = $wpdb->prefix;
PassCaptain\Payments\Registry::reset();
$GLOBALS['wpcap_test_denied_caps'] = array();
$GLOBALS['wpcap_test_user_id'] = 1;
$fl_hooks_before = $GLOBALS['wpcap_test_hooks'] ?? array();
PassCaptain\Modules\Partners::register();
$fl_saved = array();
foreach ( array( 'seller_country', 'seller_small_business', 'seller_small_business_note', 'withdrawal_notice', 'billing_required_threshold_minor', 'billing_required_threshold_by_currency', 'billing_region_field', 'tax_profile_four_eyes', 'auto_invoice' ) as $fl_key ) { $fl_saved[ $fl_key ] = Settings::get( $fl_key ); }
$fl_raw_before = get_option( Settings::OPTION, array() );
$fl_withdrawal_option = get_option( Settings::WITHDRAWAL_DEFAULT_OPTION, false );
Settings::update( array( 'seller_name' => 'Plattform GmbH', 'seller_address' => "Ring 1\n1010 Wien", 'seller_vat_id' => 'DE999999999', 'seller_country' => 'DE', 'seller_small_business' => 0, 'seller_small_business_note' => '' ) );

function fl_type( $price, $tax_bp = 0 ) {
	global $wpdb;
	$type = make_type( 100, 10, $price );
	$wpdb->query( "UPDATE {$wpdb->prefix}wpcap_ticket_types SET tax_rate_bp=" . (int) $tax_bp . ' WHERE ticket_type_id=' . (int) $type );
	return $type;
}
function fl_event( $type ) {
	global $wpdb;
	return (int) $wpdb->get_var( "SELECT o.event_id FROM {$wpdb->prefix}wpcap_ticket_types tt INNER JOIN {$wpdb->prefix}wpcap_occurrences o ON o.occurrence_id=tt.occurrence_id WHERE tt.ticket_type_id=" . (int) $type );
}
function fl_buy( $type, $key ) {
	$GLOBALS['wpcap_test_transients'] = array(); // no checkout rate limit between the test orders
	return Orders::create( array( 'email' => "$key@example.com", 'items' => array( array( 'ticket_type_id' => $type, 'quantity' => 1 ) ), 'idempotency_key' => $key . '-' . uniqid() ) );
}
$fl_seller_form = static function ( array $over ) {
	$base = array( 'wpcap_tab' => 'invoices', 'wpcap_section' => 'seller' );
	foreach ( array( 'billing_region_field', 'tax_profile_four_eyes', 'auto_invoice' ) as $bool ) {
		if ( Settings::get( $bool ) ) { $base[ $bool ] = 1; }
	}
	foreach ( array( 'seller_name', 'seller_address', 'seller_vat_id', 'seller_tax_number', 'seller_country', 'seller_small_business_note', 'invoice_prefix', 'credit_note_prefix', 'billing_required_threshold_minor' ) as $key ) {
		$value = Settings::get( $key );
		$base[ $key ] = 'billing_required_threshold_minor' === $key ? number_format( (int) $value / 100, 2, ',', '' ) : (string) $value;
	}
	if ( Settings::get( 'seller_small_business' ) ) { $base['seller_small_business'] = 1; }
	return array_merge( $base, $over );
};

echo "D10: small-business note per country\n";
check( 'D10: built-in note only for DE (§ 19 UStG) and AT (§ 6 Abs. 1 Z 27 UStG); none for CH, FR or an unknown country',
	false !== strpos( SalesModel::default_small_business_note( 'DE' ), '§ 19 UStG' )
	&& false !== strpos( SalesModel::default_small_business_note( 'at' ), '§ 6 Abs. 1 Z 27' )
	&& '' === SalesModel::default_small_business_note( 'CH' )
	&& '' === SalesModel::default_small_business_note( 'FR' )
	&& '' === SalesModel::default_small_business_note( '' ) );
$fl_err = SalesModel::small_business_note_error( true, 'CH', '', 'Hinweis' );
check( 'D10: a small business in CH without own note is an error that names no German paragraph', $fl_err instanceof WP_Error && 'wpcap_small_business_note_required' === $fl_err->get_error_code() && false === strpos( $fl_err->get_error_message(), '§' ) && false !== strpos( $fl_err->get_error_message(), 'CH' ) );
check( 'D10: no error with an own note, in DE/AT or without small-business status', null === SalesModel::small_business_note_error( true, 'CH', 'Von der MWST befreit.', 'H' ) && null === SalesModel::small_business_note_error( true, 'DE', '', 'H' ) && null === SalesModel::small_business_note_error( true, 'AT', '', 'H' ) && null === SalesModel::small_business_note_error( false, 'CH', '', 'H' ) );

// Settings screen: CH platform switching on the small-business status without a note is refused.
$fl_save = PassCaptain\Admin\SettingsPage::save( $fl_seller_form( array( 'seller_country' => 'CH', 'seller_small_business' => 1, 'seller_small_business_note' => '' ) ) );
check( 'D10: settings screen refuses a small-business platform in CH without own note (field error, nothing of the three stored)', ! empty( $fl_save['field_errors']['seller_small_business_note'] ) && false === strpos( $fl_save['field_errors']['seller_small_business_note'], '§' ) && 0 === (int) Settings::get( 'seller_small_business' ) && 'DE' === Settings::get( 'seller_country' ) );
$fl_save = PassCaptain\Admin\SettingsPage::save( $fl_seller_form( array( 'seller_country' => 'CH', 'seller_small_business' => 1, 'seller_small_business_note' => 'Nicht MWST-pflichtig (Umsatz unter CHF 100 000).' ) ) );
check( 'D10: with an own note it is saved and printed as the seller note', empty( $fl_save['field_errors'] ) && 1 === (int) Settings::get( 'seller_small_business' ) && 'Nicht MWST-pflichtig (Umsatz unter CHF 100 000).' === Invoices::seller()['small_business_note'] );
$fl_save = PassCaptain\Admin\SettingsPage::save( $fl_seller_form( array( 'seller_country' => 'DE', 'seller_small_business' => 1, 'seller_small_business_note' => '' ) ) );
check( 'D10: DE small business without own note is saved and gets the § 19 UStG text', empty( $fl_save['field_errors'] ) && 'DE' === Settings::get( 'seller_country' ) && false !== strpos( Invoices::seller()['small_business_note'], '§ 19 UStG' ) );

// Existing install: CH small business with empty note (stored before the change, not through the form).
Settings::update( array( 'seller_country' => 'CH', 'seller_small_business' => 1, 'seller_small_business_note' => '' ) );
check( 'D10: legacy CH small business without note: the seller block carries no note (no German text)', '' === Invoices::seller()['small_business_note'] );
check( 'D10: legacy gap is listed for the admin notice (platform name)', in_array( 'Plattform GmbH', SalesModel::small_business_note_gaps(), true ) );
$fl_notice = PassCaptain\Admin\Menu::legal_texts_notice_html();
check( 'D10: admin notice names the platform and says invoices carry no note until a text is entered', false !== strpos( $fl_notice, 'wpcap-legal-texts-notice' ) && false !== strpos( $fl_notice, 'Plattform GmbH' ) && false !== strpos( $fl_notice, 'Rechtsprüfung' ) );
$fl_t0 = fl_type( 1000, 0 );
$fl_o0 = fl_buy( $fl_t0, 'fl-ch-sb' );
Orders::confirm_manual_payment( $fl_o0['order_id'] );
$fl_inv = Invoices::issue_for_order( $fl_o0['order_id'] );
$fl_inv_html = is_wp_error( $fl_inv ) ? '' : Invoices::render_html( $fl_inv['invoice_id'] );
check( 'D10: invoice of the CH small-business platform prints no § 19 UStG / § 6 UStG text', ! is_wp_error( $fl_inv ) && '' !== $fl_inv_html && false === strpos( $fl_inv_html, '§ 19 UStG' ) && false === strpos( $fl_inv_html, 'Z 27 UStG' ) );
$fl_ctx = array( 'model' => SalesModel::OWN_NAME, 'seller' => array_merge( Invoices::seller(), array( 'country' => 'CH', 'small_business' => true ) ) );
$fl_vat = SalesModel::validate_agent_invoice( $fl_ctx, array( (object) array( 'tax_minor' => 77 ) ) );
$fl_ctx['seller']['country'] = 'DE';
$fl_vat_de = SalesModel::validate_agent_invoice( $fl_ctx, array( (object) array( 'tax_minor' => 77 ) ) );
check( 'D10: invoice refusal for VAT: CH without § 14c UStG, DE keeps it', $fl_vat instanceof WP_Error && 'wpcap_invoice_small_business_vat' === $fl_vat->get_error_code() && false === strpos( $fl_vat->get_error_message(), '§' ) && $fl_vat_de instanceof WP_Error && false !== strpos( $fl_vat_de->get_error_message(), '§ 14c UStG' ) );
Settings::update( array( 'seller_small_business_note' => 'Eigener Hinweis CH' ) );
check( 'D10: with an own note the gap disappears', ! in_array( 'Plattform GmbH', SalesModel::small_business_note_gaps(), true ) );
Settings::update( array( 'seller_country' => 'DE', 'seller_small_business' => 0, 'seller_small_business_note' => '' ) );

// Organizers.
$fl_pch = FlPartners::save( array( 'name' => 'FL Zürich Events', 'billing_address' => "Gasse 3\n8001 Zürich", 'country' => 'CH', 'tax_number' => 'CHE-123.456.789', 'sales_model' => 'agent', 'small_business' => 1 ) );
check( 'D10: organizer in CH as small business without note is refused (no § in the message)', $fl_pch instanceof WP_Error && 'wpcap_small_business_note_required' === $fl_pch->get_error_code() && false === strpos( $fl_pch->get_error_message(), '§' ) );
$fl_pch = FlPartners::save( array( 'name' => 'FL Zürich Events', 'billing_address' => "Gasse 3\n8001 Zürich", 'country' => 'CH', 'tax_number' => 'CHE-123.456.789', 'sales_model' => 'agent', 'small_business' => 1, 'small_business_note' => 'Nicht MWST-pflichtig.' ) );
check( 'D10: with an own note the CH organizer is saved; its seller block carries that note', is_int( $fl_pch ) && 'Nicht MWST-pflichtig.' === SalesModel::organizer_seller( FlPartners::get( $fl_pch ) )['small_business_note'] );
$fl_pde = FlPartners::save( array( 'name' => 'FL Kiel', 'billing_address' => 'Weg 9, Kiel', 'tax_number' => '15/123/45678', 'small_business' => 1 ) );
check( 'D10: organizer without country (platform DE) as small business keeps the § 19 default', is_int( $fl_pde ) && false !== strpos( SalesModel::organizer_seller( FlPartners::get( $fl_pde ) )['small_business_note'], '§ 19 UStG' ) );
$wpdb->update( "{$p}wpcap_partners", array( 'small_business_note' => '' ), array( 'partner_id' => $fl_pch ) );
check( 'D10: legacy CH organizer without note: no German note on its documents, listed in the admin notice', '' === SalesModel::organizer_seller( FlPartners::get( $fl_pch ) )['small_business_note'] && in_array( 'FL Zürich Events', SalesModel::small_business_note_gaps(), true ) && ! in_array( 'FL Kiel', SalesModel::small_business_note_gaps(), true ) );
check( 'D10: a partial update of other fields keeps working for the legacy organizer (no silent change, no block)', $fl_pch === FlPartners::save( array( 'name' => 'FL Zürich Events', 'billing_address' => "Gasse 3\n8001 Zürich", 'commission_bp' => 500 ), $fl_pch ) && '' === (string) FlPartners::get( $fl_pch )->small_business_note );
check( 'D10: changing the small-business values of the legacy organizer needs the note', is_wp_error( FlPartners::save( array( 'name' => 'FL Zürich Events', 'billing_address' => "Gasse 3\n8001 Zürich", 'small_business' => 1, 'small_business_note' => '' ), $fl_pch ) ) );
$wpdb->update( "{$p}wpcap_partners", array( 'small_business' => 0 ), array( 'partner_id' => $fl_pch ) );
check( 'D10: reverse-charge note stays translatable per document language (wording unchanged)', 'Steuerschuldnerschaft des Leistungsempfängers / Reverse Charge' === SalesModel::reverse_charge_note() );

echo "D11: withdrawal notice without country preset\n";
delete_option( Settings::WITHDRAWAL_DEFAULT_OPTION );
Settings::forget( array( 'withdrawal_notice_text' ) );
Settings::update( array( 'withdrawal_notice' => 1, 'seller_country' => 'DE' ) );
check( 'D11 migration: an existing install (no marker) keeps the former default text with § 312g BGB / § 18 FAGG', Settings::legacy_withdrawal_default() && false !== strpos( (string) Settings::get( 'withdrawal_notice_text' ), '§ 312g Abs. 2 Nr. 9 BGB' ) && false !== strpos( LegalNotice::withdrawal( true )['text'], '§ 18 Abs. 1 Z 10 FAGG' ) );
check( 'D11: legacy default with seller country DE: no admin hint', '' === LegalNotice::withdrawal_text_issue() );
Settings::update( array( 'seller_country' => 'CH' ) );
check( 'D11: legacy default with seller country CH: admin hint about foreign law', 'foreign_law' === LegalNotice::withdrawal_text_issue() && false !== strpos( PassCaptain\Admin\Menu::legal_texts_notice_html(), '§ 312g BGB / § 18 FAGG' ) );
check( 'D11 installer: an existing site gets no marker (keeps the former default)', false === Installer::mark_withdrawal_default( false ) && false === get_option( Settings::WITHDRAWAL_DEFAULT_OPTION, false ) );
check( 'D11 installer: a fresh site is marked once (idempotent)', true === Installer::mark_withdrawal_default( true ) && 'empty' === get_option( Settings::WITHDRAWAL_DEFAULT_OPTION ) && false === Installer::mark_withdrawal_default( true ) );
check( 'D11: new install: the default text is empty and the checkout shows no withdrawal notice', ! Settings::legacy_withdrawal_default() && '' === Settings::defaults()['withdrawal_notice_text'] && '' === (string) Settings::get( 'withdrawal_notice_text' ) && '' === LegalNotice::withdrawal( true )['kind'] );
check( 'D11: new install: admin hint that the text is missing', 'missing' === LegalNotice::withdrawal_text_issue() && false !== strpos( PassCaptain\Admin\Menu::legal_texts_notice_html(), 'ohne Text' ) );
Settings::update( array( 'withdrawal_notice_text' => 'Eigener Hinweis: kein Rücktritt.' ) );
check( 'D11 migration: a stored text stays unchanged whatever the default (new install marker)', 'Eigener Hinweis: kein Rücktritt.' === Settings::get( 'withdrawal_notice_text' ) && '' === LegalNotice::withdrawal_text_issue() );
delete_option( Settings::WITHDRAWAL_DEFAULT_OPTION );
Settings::flush();
check( 'D11 migration: the stored text also stays for an existing install', 'Eigener Hinweis: kein Rücktritt.' === Settings::get( 'withdrawal_notice_text' ) );
$fl_ch_preset = PassCaptain\CountryPresets::all()['CH']['values']['withdrawal_notice_text'] ?? '';
check( 'D11: the country presets still propose their own text (CH without § 312g)', '' !== $fl_ch_preset && false === strpos( $fl_ch_preset, '§ 312g' ) );
Settings::update( array( 'withdrawal_notice' => 0 ) );
check( 'D11: switched off: no hint', '' === LegalNotice::withdrawal_text_issue() );
Settings::update( array( 'seller_country' => 'DE' ) );

echo "D13: billing address threshold per currency\n";
$fl_map = Billing::threshold_map( "chf = 400,00\n# Kommentar\nJPY: 40000\nEUR = 0" );
check( 'D13: map parsed in units of each currency (CHF 400.00 = 40000, JPY 40000 = 40000, EUR 0 = never)', array( 'CHF' => 40000, 'JPY' => 40000, 'EUR' => 0 ) === $fl_map['map'] && array() === $fl_map['errors'] );
check( 'D13: sanitizer normalises and reports bad lines or duplicates', "CHF = 400.00\nJPY = 40000" === Billing::sanitize_threshold_map( "chf=400\njpy = 40000" ) && is_wp_error( Billing::sanitize_threshold_map( 'CHF = viel' ) ) && is_wp_error( Billing::sanitize_threshold_map( "CHF = 1\nCHF = 2" ) ) && is_wp_error( Billing::sanitize_threshold_map( 'Franken = 400' ) ) );
check( 'D13: register entry is legal, empty by default and checked on every way in', true === ( SettingsSchema::get( 'billing_required_threshold_by_currency' )['legal'] ?? null ) && '' === Settings::defaults()['billing_required_threshold_by_currency'] && is_wp_error( SettingsSchema::validate_complete( 'billing_required_threshold_by_currency', 'CHF = ?' ) ) && 'CHF = 400.00' === SettingsSchema::validate_complete( 'billing_required_threshold_by_currency', 'CHF=400' ) );
Settings::update( array( 'billing_required_threshold_minor' => 25000, 'billing_required_threshold_by_currency' => '' ) );
check( 'D13: without a map the single value applies to every currency (as before)', 25000 === Billing::required_threshold( 'EUR' ) && 25000 === Billing::required_threshold( 'CHF' ) && Billing::required_for( 25001, 'CHF' ) );
Settings::update( array( 'billing_required_threshold_by_currency' => "CHF = 400.00\nEUR = 300" ) );
check( 'D13: listed currencies use their own threshold, others the single value as fallback', 40000 === Billing::required_threshold( 'CHF' ) && 30000 === Billing::required_threshold( 'eur' ) && 25000 === Billing::required_threshold( 'USD' ) && ! Billing::required_for( 30000, 'CHF' ) && Billing::required_for( 40001, 'CHF' ) && Billing::required_for( 30001, 'EUR' ) && ! Billing::required_for( 30000, 'EUR' ) );
$fl_bt = fl_type( 28000 );
$fl_bo = fl_buy( $fl_bt, 'fl-threshold' );
check( 'D13: checkout uses the per-currency value (EUR 280 below the EUR 300 threshold needs no address)', ! is_wp_error( $fl_bo ) );
Settings::update( array( 'billing_required_threshold_by_currency' => 'EUR = 250' ) );
$fl_bo2 = fl_buy( $fl_bt, 'fl-threshold-2' );
check( 'D13: above the per-currency value the checkout asks for the address', is_wp_error( $fl_bo2 ) && 'wpcap_billing_required' === $fl_bo2->get_error_code() );
$GLOBALS['wpcap_test_filters']['wpcap_billing_required_threshold'] = 0;
check( 'D13: the filter still has the last word', 0 === Billing::required_threshold( 'EUR' ) );
unset( $GLOBALS['wpcap_test_filters']['wpcap_billing_required_threshold'] );
Settings::update( array( 'billing_required_threshold_by_currency' => '', 'billing_required_threshold_minor' => 0 ) );
$fl_page = PassCaptain\Admin\SettingsPage::save( $fl_seller_form( array( 'billing_required_threshold_by_currency' => "CHF = 400\nXX" ) ) );
check( 'D13: settings screen reports a bad map at the field and keeps the stored value', ! empty( $fl_page['field_errors']['billing_required_threshold_by_currency'] ) && '' === Settings::get( 'billing_required_threshold_by_currency' ) );
$fl_page = PassCaptain\Admin\SettingsPage::save( $fl_seller_form( array( 'billing_required_threshold_by_currency' => 'CHF = 400' ) ) );
check( 'D13: settings screen stores the normalised map', 'CHF = 400.00' === Settings::get( 'billing_required_threshold_by_currency' ) );
Settings::update( array( 'billing_required_threshold_by_currency' => '', 'billing_required_threshold_minor' => 0 ) );

echo "D3: contract partner snapshot\n";
$fl_at = fl_type( 1000 );
$fl_ot = fl_type( 1000 );
$fl_agent = FlPartners::save( array( 'name' => 'FL Agentur', 'legal_name' => 'FL Agentur GmbH', 'billing_address' => "Bühnenweg 2\n80331 München", 'vat_id' => 'DE111111111', 'tax_number' => '143/1/2', 'country' => 'DE', 'sales_model' => 'agent' ) );
$fl_own = FlPartners::save( array( 'name' => 'FL Eigen', 'billing_address' => 'Weg 1, Kiel' ) );
FlPartners::set_events( $fl_agent, array( fl_event( $fl_at ) ) );
FlPartners::set_events( $fl_own, array( fl_event( $fl_ot ) ) );
$fl_ao = fl_buy( $fl_at, 'fl-cp' );
$fl_oo = fl_buy( $fl_ot, 'fl-cp-own' );
$fl_snap = SalesModel::contract_partner_snapshot( $fl_ao['order_id'] );
check( 'D3: agent-model order stores name, address, VAT ID, tax number and country of the organizer', is_object( $fl_snap ) && 'FL Agentur GmbH' === $fl_snap->name && "Bühnenweg 2\n80331 München" === $fl_snap->address && 'DE111111111' === $fl_snap->vat_id && '143/1/2' === $fl_snap->tax_number && 'DE' === $fl_snap->country && $fl_agent === (int) $fl_snap->partner_id );
check( 'D3: own_name order gets no snapshot', null === SalesModel::contract_partner_snapshot( $fl_oo['order_id'] ) && null === SalesModel::contract_partner_for_order( $fl_oo['order_id'] ) );
check( 'D3: snapshot is written once (idempotent)', false === SalesModel::snapshot_contract_partner( $fl_ao['order_id'] ) );
FlPartners::save( array( 'name' => 'FL Agentur', 'legal_name' => 'FL Neue Firma AG', 'billing_address' => "Neuer Weg 5\n10115 Berlin", 'vat_id' => 'DE222222222' ), $fl_agent );
$fl_cp = SalesModel::contract_partner_for_order( $fl_ao['order_id'] );
check( 'D3: after the organizer changed, the order keeps the contract partner of the order date', is_array( $fl_cp ) && 'FL Agentur GmbH' === $fl_cp['name'] && false !== strpos( $fl_cp['address'], 'Bühnenweg 2' ) && 'DE111111111' === $fl_cp['vat_id'] && true === $fl_cp['snapshot'] );
Orders::confirm_manual_payment( $fl_ao['order_id'] );
$fl_order = Orders::get( $fl_ao['order_id'] );
$fl_mail = PassCaptain\Mail\Mailer::compose( 'tickets', Orders::ticket_mail_vars( $fl_order, array(), PassCaptain\Mail\Blocks::links( array() ) ) );
check( 'D3: {contract_partner} in the ticket mail uses the snapshot', false !== strpos( (string) $fl_mail['body'], 'Vertragspartner: FL Agentur GmbH, Bühnenweg 2, 80331 München' ) && false === strpos( (string) $fl_mail['body'], 'FL Neue Firma AG' ) );
$fl_new = fl_buy( $fl_at, 'fl-cp-new' );
check( 'D3: a new order freezes the new organizer data', 'FL Neue Firma AG' === ( SalesModel::contract_partner_for_order( $fl_new['order_id'] )['name'] ?? '' ) );
$wpdb->delete( "{$p}wpcap_partner_order_snapshots", array( 'order_id' => $fl_ao['order_id'] ) );
$fl_cp_old = SalesModel::contract_partner_for_order( $fl_ao['order_id'] );
check( 'D3: an order from before (no snapshot) shows the current organizer data as before', is_array( $fl_cp_old ) && 'FL Neue Firma AG' === $fl_cp_old['name'] && false === $fl_cp_old['snapshot'] );
FlPartners::save( array( 'name' => 'FL Agentur', 'sales_model' => 'own_name' ), $fl_agent );
check( 'D3: switching the organizer to own_name later keeps the snapshot of an agent order', 'FL Neue Firma AG' === ( SalesModel::contract_partner_for_order( $fl_new['order_id'] )['name'] ?? '' ) && null === SalesModel::contract_partner_for_order( $fl_ao['order_id'] ) );

// Restore.
$GLOBALS['wpcap_test_hooks'] = $fl_hooks_before;
if ( false === $fl_withdrawal_option ) { delete_option( Settings::WITHDRAWAL_DEFAULT_OPTION ); } else { update_option( Settings::WITHDRAWAL_DEFAULT_OPTION, $fl_withdrawal_option ); }
update_option( Settings::OPTION, $fl_raw_before );
Settings::flush();
