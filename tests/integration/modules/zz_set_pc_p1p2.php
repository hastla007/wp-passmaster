<?php
/**
 * SET-PC-P1/P2 (review of 30.11.2026): regression tests for the verified findings.
 */
use PassCaptain\Settings;
use PassCaptain\SettingsManager;
use PassCaptain\SettingsSchema;
use PassCaptain\Waitlists;
use PassCaptain\BoxOffice\TerminalRegistry as PqTerminals;
use PassCaptain\Integrations\WooCommerce\Attendees as PqWooAttendees;
use PassCaptain\Integrations\WooCommerce\OrderAdapter as PqWoo;
use PassCaptain\Payments\Rules as PqRules;

echo "SET-PC-P1/P2: review findings of 30.11.2026\n";
PassCaptain\Security\Policy::register(); // waitlist_double_opt_in is a Policy setting (registered by Plugin::boot()).
$pq_saved = get_option( Settings::OPTION, array() );

/* ---- P1-01: offer window only on the waitlist page, the filter wins ---- */
$pq_group = (array) Settings::get( 'waitlist' );
check( 'P1-01: waitlist_offer_hours is gone from the general tab and the register', null === SettingsSchema::get( 'waitlist_offer_hours' ) && ! isset( PassCaptain\Security\Policy::sections( array() )['general']['fields']['waitlist_offer_hours'] ) );
Settings::update( array( 'waitlist' => array_merge( $pq_group, array( 'offer_hours' => 72 ) ) ) );
check( 'P1-01: the waitlist page value is the offer window', 72 === Waitlists::config()['offer_hours'] && 72 === Waitlists::offer_hours() );
$pq_filter = static fn( $h ) => 5;
add_filter( 'wpcap_waitlist_offer_hours', $pq_filter );
check( 'P1-01: the filter wpcap_waitlist_offer_hours wins over the page value', 5 === Waitlists::config()['offer_hours'] && 5 === Waitlists::offer_hours() && 72 === Waitlists::config( false )['offer_hours'] );
remove_filter( 'wpcap_waitlist_offer_hours', $pq_filter );
check( 'P1-01: the page refuses values above 336 hours', is_wp_error( SettingsSchema::check_group( 'waitlist', array( 'offer_hours' => 337 ) ) ) && is_array( SettingsSchema::check_group( 'waitlist', array( 'offer_hours' => 336 ) ) ) );
// A general value stored before is moved once into the page group (default page value), clamped and audited.
$pq_raw = get_option( Settings::OPTION, array() );
$pq_raw['waitlist'] = array_merge( $pq_group, array( 'offer_hours' => 24 ) );
$pq_raw['waitlist_offer_hours'] = 500;
update_option( Settings::OPTION, $pq_raw );
Settings::flush();
$pq_audit_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wpcap_audit_logs WHERE action='settings_migrated'" );
$pq_moved = Waitlists::migrate_legacy_settings();
$pq_raw = get_option( Settings::OPTION, array() );
check( 'P1-01: a stored general value moves into the waitlist page (clamped to 336) and is removed', array( 'waitlist_offer_hours' ) === $pq_moved && 336 === (int) $pq_raw['waitlist']['offer_hours'] && ! array_key_exists( 'waitlist_offer_hours', $pq_raw ) && 336 === Waitlists::offer_hours() );
check( 'P1-01: the move is recorded in the audit log and runs only once', $pq_audit_before + 1 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wpcap_audit_logs WHERE action='settings_migrated'" ) && array() === Waitlists::migrate_legacy_settings() );
// A changed page value is never overwritten by the old general value.
$pq_raw['waitlist']['offer_hours'] = 12;
$pq_raw['waitlist_offer_hours'] = 48;
update_option( Settings::OPTION, $pq_raw );
Settings::flush();
Waitlists::migrate_legacy_settings();
$pq_raw = get_option( Settings::OPTION, array() );
check( 'P1-01: a page value that differs from the default is kept', 12 === (int) $pq_raw['waitlist']['offer_hours'] && ! array_key_exists( 'waitlist_offer_hours', $pq_raw ) );
// An export file from before carries the old key: it is read into the page group.
$pq_doc = SettingsManager::export();
$pq_doc['settings']['waitlist'] = array_merge( $pq_group, array( 'offer_hours' => 24 ) );
$pq_doc['settings']['waitlist_offer_hours'] = 30;
$pq_prev = SettingsManager::preview( wp_json_encode( $pq_doc ) );
$pq_row = array_values( array_filter( $pq_prev['rows'], static fn( $r ) => 'waitlist' === $r['key'] ) );
check( 'P1-01: an older export file sets the page value instead of an unknown key', 0 === $pq_prev['errors'] && ! isset( $pq_prev['skipped']['waitlist_offer_hours'] ) && 30 === (int) ( $pq_row[0]['new']['offer_hours'] ?? 0 ) );
Settings::update( array( 'waitlist' => $pq_group ) );

/* ---- P1-07: one double opt-in switch, help text with the configured period ---- */
check( 'P1-07: the waitlist page has no own double opt-in switch any more', ! array_key_exists( 'double_opt_in', PassCaptain\Modules\Waitlist::settings_defaults()['waitlist'] ) );
Settings::update( array( 'waitlist_double_opt_in' => 0 ) );
check( 'P1-07: the general switch alone decides (and config() mirrors it)', false === Waitlists::double_opt_in_enabled() && 0 === Waitlists::config()['double_opt_in'] );
Settings::update( array( 'waitlist_double_opt_in' => 1 ) );
check( 'P1-07: switched on again, the confirmation applies', Waitlists::double_opt_in_enabled() === Waitlists::doi_ready() && 1 === Waitlists::config()['double_opt_in'] );
// A page switch stored off before (both had to be on) switches the single switch off.
$pq_raw = get_option( Settings::OPTION, array() );
$pq_raw['waitlist'] = array_merge( $pq_group, array( 'double_opt_in' => 0 ) );
unset( $pq_raw['waitlist_double_opt_in'] );
update_option( Settings::OPTION, $pq_raw );
Settings::flush();
$pq_moved = Waitlists::migrate_legacy_settings();
$pq_raw = get_option( Settings::OPTION, array() );
check( 'P1-07: a page switch that was off is folded into the single switch (effective setting kept)', array( 'waitlist.double_opt_in' ) === $pq_moved && 0 === (int) $pq_raw['waitlist_double_opt_in'] && ! array_key_exists( 'double_opt_in', $pq_raw['waitlist'] ) && false === Waitlists::double_opt_in_enabled() );
Settings::update( array( 'waitlist_double_opt_in' => 1, 'waitlist' => array_merge( $pq_group, array( 'confirm_hours' => 12 ) ) ) );
$pq_help = PassCaptain\Security\Policy::sections( array() )['general']['fields']['waitlist_double_opt_in']['description'];
check( 'P1-07: the help text names the configured link validity instead of a fixed 48 hours', false !== strpos( $pq_help, 'Event-Warteliste: 12 Stunden' ) && false === strpos( $pq_help, 'Event-Warteliste: 48' ) );
$pq_page = PassCaptain\Waitlists\AdminPage::save_settings( array( 'auto_offers' => '1', 'offer_hours' => '24', 'confirm_hours' => '12', 'double_opt_in' => '1' ) );
check( 'P1-07: saving the waitlist page stores no second switch', is_array( $pq_page ) && ! array_key_exists( 'double_opt_in', (array) Settings::get( 'waitlist' ) ) );
Settings::update( array( 'waitlist' => $pq_group ) );

/* ---- P1-02: WP-CLI and the overview know fields an add-on stores itself ---- */
$pq_store = array( 'pq_undo_days' => 9 );
$pq_calls = 0;
$pq_defaults = static function ( $d ) { return $d + array( 'pq_undo_days' => 7, 'pq_orphan' => 1 ); };
$pq_sections = static function ( $sections ) use ( &$pq_store ) {
	$sections['pq_addon'] = array( 'title' => 'PQ', 'tab' => 'advanced', 'fields' => array(
		'pq_undo_days' => array( 'type' => 'int', 'label' => 'Rücknahme', 'description' => 'Tage', 'min' => 0, 'max' => 30, 'storage' => 'external', 'value' => static function ( $key ) use ( &$pq_store ) { return $pq_store[ $key ] ?? 7; } ),
		'pq_orphan' => array( 'type' => 'int', 'label' => 'Ohne Speicher', 'description' => 'x', 'min' => 0, 'max' => 30, 'storage' => 'external' ),
	) );
	return $sections;
};
$pq_hook = static function ( $tab, $values ) use ( &$pq_store, &$pq_calls ) {
	++$pq_calls;
	if ( 'advanced' === $tab && array_key_exists( 'pq_undo_days', $values ) ) { $pq_store['pq_undo_days'] = (int) $values['pq_undo_days']; }
};
add_filter( 'wp_pass_captain_settings_defaults_v1', $pq_defaults );
add_filter( 'wp_pass_captain_settings_sections_v1', $pq_sections );
add_action( 'wp_pass_captain_settings_saved_v1', $pq_hook, 10, 2 );
Settings::flush();
check( 'P1-02: get shows the value the add-on stores', 9 === PassCaptain\Ops\SettingsCli::get_value( 'pq_undo_days' ) );
$pq_rows = array_values( array_filter( PassCaptain\Ops\SettingsCli::list_rows( 'pq_undo' ), static fn( $r ) => 'pq_undo_days' === $r['key'] ) );
check( 'P1-02: list shows the add-on value, marked as changed and external', '9' === (string) ( $pq_rows[0]['value'] ?? '' ) && 'yes' === ( $pq_rows[0]['changed'] ?? '' ) && 'external' === ( $pq_rows[0]['storage'] ?? '' ) );
$pq_tool_rows = array_values( array_filter( PassCaptain\Admin\SettingsTools::overview_rows( 'pq_undo' ), static fn( $r ) => 'pq_undo_days' === $r['key'] ) );
check( 'P1-02: the settings overview shows the add-on value too', '9' === (string) ( $pq_tool_rows[0]['value'] ?? '' ) && ! empty( $pq_tool_rows[0]['external'] ) );
$pq_audit = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wpcap_audit_logs WHERE action='settings_changed'" );
$pq_set = PassCaptain\Ops\SettingsCli::set_value( 'pq_undo_days', '12' );
$pq_raw = get_option( Settings::OPTION, array() );
check( 'P1-02: set hands the checked value to the add-on (action for its tab), not to wpcap_settings', 12 === $pq_set && 12 === $pq_store['pq_undo_days'] && 1 === $pq_calls && ! array_key_exists( 'pq_undo_days', $pq_raw ) );
check( 'P1-02: the change is in the change log', $pq_audit + 1 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wpcap_audit_logs WHERE action='settings_changed'" ) );
check( 'P1-02: set still validates (limits of the field)', is_wp_error( PassCaptain\Ops\SettingsCli::set_value( 'pq_undo_days', '31' ) ) && 12 === $pq_store['pq_undo_days'] && 1 === $pq_calls );
$pq_orphan = PassCaptain\Ops\SettingsCli::set_value( 'pq_orphan', '5' );
check( 'P1-02: without a value callback the CLI reports it instead of claiming success', is_wp_error( $pq_orphan ) && 'wpcap_settings_external' === $pq_orphan->get_error_code() && ! array_key_exists( 'pq_orphan', get_option( Settings::OPTION, array() ) ) );
remove_action( 'wp_pass_captain_settings_saved_v1', $pq_hook, 10 );
$pq_ignored = PassCaptain\Ops\SettingsCli::set_value( 'pq_undo_days', '4' );
check( 'P1-02: without a handler of the save action the CLI reports it', is_wp_error( $pq_ignored ) && 12 === $pq_store['pq_undo_days'] );
$pq_dropped = static function () {};
add_action( 'wp_pass_captain_settings_saved_v1', $pq_dropped, 10, 2 );
$pq_lost = PassCaptain\Ops\SettingsCli::set_value( 'pq_undo_days', '4' );
check( 'P1-02: a handler that does not store the value is reported (no false success)', is_wp_error( $pq_lost ) && 'wpcap_settings_external_unchanged' === $pq_lost->get_error_code() );
remove_action( 'wp_pass_captain_settings_saved_v1', $pq_dropped, 10 );
remove_filter( 'wp_pass_captain_settings_sections_v1', $pq_sections );
remove_filter( 'wp_pass_captain_settings_defaults_v1', $pq_defaults );
Settings::flush();

/* ---- P1-03: single module keys get the checks of their module page in import and WP-CLI ---- */
$pq_lines = array();
for ( $pq_i = 1; $pq_i <= 250; $pq_i++ ) { $pq_lines[] = sprintf( '%d|BOX-%03d|Abendkassa Eingang %d', $pq_i, $pq_i, $pq_i ); }
$pq_list = implode( "\n", $pq_lines );
check( 'P1-03: the register list may be as long as on the box office page (10000 characters)', mb_strlen( $pq_list ) > 5000 && $pq_list === SettingsSchema::validate_complete( 'boxoffice_terminals', $pq_list ) );
Settings::update( array( 'boxoffice_terminals' => $pq_list ) );
$pq_doc = json_decode( wp_json_encode( SettingsManager::export() ), true );
Settings::forget( array( 'boxoffice_terminals' ) );
$pq_import = SettingsManager::import( $pq_doc, false );
check( 'P1-03: export and import keep all 250 registers (no cut at 5000 characters)', ! is_wp_error( $pq_import ) && 250 === count( PqTerminals::entries() ) && PqTerminals::allows( 250, 'BOX-250' ) );
check( 'P1-03: a register list above 10000 characters is refused, not cut', is_wp_error( SettingsSchema::validate_complete( 'boxoffice_terminals', str_repeat( "1|BOX-1|x\n", 1200 ) ) ) );
$pq_bad = PassCaptain\Ops\SettingsCli::set_value( 'boxoffice_terminals', "kaputt\nnoch kaputt" );
check( 'P1-03: an invalid register list is refused with the line numbers and does not lock the registers', is_wp_error( $pq_bad ) && false !== strpos( $pq_bad->get_error_message(), '1, 2' ) && 250 === count( PqTerminals::entries() ) && PqTerminals::allows( 1, 'BOX-001' ) );
$pq_doc['settings']['boxoffice_terminals'] = "kaputt";
check( 'P1-03: an import with an invalid register list stores nothing', is_wp_error( SettingsManager::import( $pq_doc, false ) ) && 250 === count( PqTerminals::entries() ) );
Settings::forget( array( 'boxoffice_terminals' ) );
Settings::update( array( 'boxoffice_receipt_prefix' => PassCaptain\BoxOffice\Service::clean_receipt_prefix( 'Bon_1' ) ) );
$pq_doc = json_decode( wp_json_encode( SettingsManager::export() ), true );
Settings::forget( array( 'boxoffice_receipt_prefix' ) );
SettingsManager::import( $pq_doc, false );
check( 'P1-03: the receipt prefix Bon_1 survives the export/import round trip', 'Bon_1' === Settings::get( 'boxoffice_receipt_prefix' ) && 'Bon_1' === PassCaptain\Ops\SettingsCli::set_value( 'boxoffice_receipt_prefix', 'Bon_1' ) && 'Bon_1' === PassCaptain\BoxOffice\Service::receipt_prefix() );
check( 'P1-03: the receipt footer is one line of at most 300 characters, as on the page', "a b" === SettingsSchema::validate_complete( 'boxoffice_receipt_footer', "a\nb" ) && is_wp_error( SettingsSchema::validate_complete( 'boxoffice_receipt_footer', str_repeat( 'x', 301 ) ) ) );
Settings::forget( array( 'boxoffice_receipt_prefix', 'boxoffice_receipt_footer' ) );
// Wallet and SMS identifiers.
$pq_cases = array(
	'wallet_apns_host' => 'https://attacker.example',
	'wallet_apple_team_id' => 'x',
	'wallet_apple_pass_type_id' => 'com.example',
	'wallet_google_issuer_id' => 'abc',
	'wallet_google_logo_url' => 'http://example.com/logo.png',
	'wallet_background_color' => 'red',
	'wallet_label_color' => '#12345',
	'twilio_account_sid' => 'AC!!',
);
$pq_refused = array();
foreach ( $pq_cases as $pq_key => $pq_value ) {
	if ( is_wp_error( PassCaptain\Ops\SettingsCli::set_value( $pq_key, $pq_value ) ) ) { $pq_refused[] = $pq_key; }
}
check( 'P1-03: WP-CLI refuses Wallet and SMS values the module pages refuse', array_keys( $pq_cases ) === $pq_refused );
$pq_import_doc = SettingsManager::export();
$pq_import_doc['settings']['wallet_apns_host'] = 'https://attacker.example';
check( 'P1-03: an import with a foreign push server is refused', is_wp_error( SettingsManager::import( $pq_import_doc, false ) ) && 'https://api.push.apple.com' === Settings::get( 'wallet_apns_host' ) );
check( 'P1-03: valid values pass and are normalised like on the page', 'https://api.sandbox.push.apple.com' === PassCaptain\Ops\SettingsCli::set_value( 'wallet_apns_host', 'https://api.sandbox.push.apple.com/' ) && 'ABCDE12345' === PassCaptain\Ops\SettingsCli::set_value( 'wallet_apple_team_id', 'abcde12345' ) && '#1e3a8a' === PassCaptain\Ops\SettingsCli::set_value( 'wallet_background_color', '#1E3A8A' ) && 'AC' . str_repeat( 'ab', 16 ) === PassCaptain\Ops\SettingsCli::set_value( 'twilio_account_sid', 'AC' . str_repeat( 'ab', 16 ) ) );
check( 'P1-03: the Wallet page refuses a foreign push server too', is_wp_error( PassCaptain\WalletPasses\AdminPage::save( array( 'wallet_apns_host' => 'https://attacker.example' ) ) ) );
check( 'P1-03: the SMS page refuses an invalid account SID', is_wp_error( PassCaptain\Modules\Sms::save( array( 'twilio_account_sid' => 'AC!!' ) ) ) );
Settings::forget( array_merge( array_keys( $pq_cases ) ) );

/* ---- P1-05: resetting the event page address or switch schedules the rewrite flush ---- */
$pq_flush = PassCaptain\Frontend\EventPage::FLUSH_OPTION;
Settings::update( array( 'event_base' => SettingsSchema::validate_complete( 'event_base', 'veranstaltung' ) ) );
delete_option( $pq_flush );
SettingsManager::reset( array( 'event_base' ) );
check( 'P1-05: resetting event_base schedules the permalink flush', (bool) get_option( $pq_flush ) && 'event' === PassCaptain\Frontend\EventPage::base() );
Settings::update( array( 'event_pages' => PassCaptain\Settings::defaults()['event_pages'] ? 0 : 1 ) );
delete_option( $pq_flush );
SettingsManager::reset( array( 'event_pages' ) );
check( 'P1-05: resetting event_pages schedules the permalink flush', (bool) get_option( $pq_flush ) );
delete_option( $pq_flush );
SettingsManager::reset( array( 'event_base' ) );
check( 'P1-05: a reset without change schedules nothing', ! get_option( $pq_flush ) );

/* ---- P1-06: register limit of payment_poll_after_minutes matches the code (5) ---- */
check( 'P1-06: 1–4 minutes are reported, 5 is accepted', is_wp_error( SettingsSchema::validate( 'payment_poll_after_minutes', 4 ) ) && is_wp_error( PassCaptain\Ops\SettingsCli::set_value( 'payment_poll_after_minutes', '1' ) ) && 5 === SettingsSchema::validate( 'payment_poll_after_minutes', '5' ) );

/* ---- P2-01: woo_collect_attendees = never still asks the mandatory data of a ticket type ---- */
$pq_type = make_type( 10, 10 );
$wpdb->update( "{$wpdb->prefix}wpcap_ticket_types", array( 'attendee_name_required' => 1 ), array( 'ticket_type_id' => $pq_type ) );
$wpdb->insert( "{$wpdb->prefix}wpcap_participant_fields", array( 'ticket_type_id' => $pq_type, 'field_key' => 'pq_company', 'label' => 'Firma', 'field_type' => 'text', 'required' => 1, 'position' => 1, 'status' => 'active' ) );
$wpdb->insert( "{$wpdb->prefix}wpcap_participant_fields", array( 'ticket_type_id' => $pq_type, 'field_key' => 'pq_diet', 'label' => 'Essenswunsch', 'field_type' => 'text', 'required' => 0, 'position' => 2, 'status' => 'active' ) );
$pq_plain = make_type( 10, 10 );
$wpdb->insert( "{$wpdb->prefix}wpcap_participant_fields", array( 'ticket_type_id' => $pq_plain, 'field_key' => 'pq_note', 'label' => 'Notiz', 'field_type' => 'text', 'required' => 0, 'position' => 1, 'status' => 'active' ) );
Settings::update( array( 'woo_collect_attendees' => 'never' ) );
$pq_req = PqWooAttendees::requirements( array( $pq_type => 2, $pq_plain => 1 ) );
check( 'P2-01: with "never" the checkout (classic and block share requirements()) still asks the required name and fields', 1 === count( $pq_req ) && $pq_type === $pq_req[0]['ticket_type_id'] && $pq_req[0]['name_required'] && array( 'pq_company' ) === array_column( $pq_req[0]['fields'], 'key' ) );
check( 'P2-01: a ticket type with only optional data is not asked with "never"', ! in_array( $pq_plain, array_column( $pq_req, 'ticket_type_id' ), true ) );
$pq_empty = PqWooAttendees::normalize( array(), array( $pq_type => 2 ) );
check( 'P2-01: empty mandatory data fails with a clear field error', is_wp_error( $pq_empty ) && in_array( $pq_empty->get_error_code(), array( 'wpcap_attendee_name_required', 'wpcap_attendee_field_required' ), true ) );
$pq_block_error = '';
try {
	PqWooAttendees::save_store_api( make_wc_order( 9301, $pq_type, 2 ), array( 'extensions' => array( 'wpcap' => array( 'attendees' => '' ) ) ) );
} catch ( \Exception $pq_e ) { $pq_block_error = $pq_e->getMessage(); }
check( 'P2-01: the block checkout refuses the order with that message', '' !== $pq_block_error && $pq_block_error === esc_html( $pq_empty->get_error_message() ) );
$pq_filled = array( $pq_type => array( array( 'name' => 'Ada Muster', 'answers' => array( 'pq_company' => 'ACME' ) ), array( 'name' => 'Bob Muster', 'answers' => array( 'pq_company' => 'ACME' ) ) ) );
$pq_wc = make_wc_order( 9302, $pq_type, 2 );
PqWooAttendees::save_store_api( $pq_wc, array( 'extensions' => array( 'wpcap' => array( 'attendees' => wp_json_encode( $pq_filled ) ) ) ) );
$pq_res = PqWoo::reserve( $pq_wc );
check( 'P2-01: with the mandatory data filled in the reservation succeeds', ! is_wp_error( $pq_res ) && $pq_res > 0 );
if ( ! is_wp_error( $pq_res ) && $pq_res ) { PassCaptain\Orders::cancel_order( $pq_res, 'test' ); }
$pq_res2 = PqWoo::reserve( make_wc_order( 9303, $pq_type, 2 ) );
check( 'P2-01: without the data the reservation fails with the field error (no silent issue)', is_wp_error( $pq_res2 ) );
Settings::forget( array( 'woo_collect_attendees' ) );

/* ---- P2-02: the WooCommerce cart follows max_line_quantity ---- */
Settings::update( array( 'max_line_quantity' => 5 ) );
$pq_cap = make_type( 50, 10 );
$pq_cap_error = PqWoo::quantity_error( $pq_cap, 8 );
check( 'P2-02: the cart limit (classic and Store API maximum) is min(max_per_order, max_line_quantity)', 5 === PqWoo::quantity_limit( $pq_cap ) && 3 === PqWoo::quantity_limit( $pq_cap, 2 ) );
check( 'P2-02: the cart refuses 8 tickets with a clear message (classic and block share quantity_error)', false !== strpos( $pq_cap_error, 'höchstens 5 Tickets' ) && '' === PqWoo::quantity_error( $pq_cap, 5 ) );
$pq_cap_res = PqWoo::reserve( make_wc_order( 9310, $pq_cap, 8 ) );
check( 'P2-02: the checkout reservation names the limit instead of "invalid line"', is_wp_error( $pq_cap_res ) && 'wpcap_line_quantity' === $pq_cap_res->get_error_code() && false !== strpos( $pq_cap_res->get_error_message(), 'höchstens 5 Tickets' ) );
$pq_cap_wc = make_wc_order( 9311, $pq_cap, 8 );
$pq_log_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wpcap_logs WHERE channel='woocommerce_paid_without_tickets'" );
$pq_sync = PqWoo::sync_paid_order( 9311 );
$pq_notes = implode( ' | ', (array) ( $pq_cap_wc->notes ?? array() ) );
check( 'P2-02: a paid order without hold does not fail silently (clear error, order note and error log)', is_wp_error( $pq_sync ) && 'wpcap_line_quantity' === $pq_sync->get_error_code() && false !== strpos( $pq_notes, 'höchstens 5 Tickets' ) && array() === PqWoo::core_order_ids( $pq_cap_wc ) && $pq_log_before + 1 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}wpcap_logs WHERE channel='woocommerce_paid_without_tickets'" ) );
Settings::forget( array( 'max_line_quantity' ) );

/* ---- P2-03: payment method rules report invalid entries instead of widening ---- */
$pq_rule_error = static function ( $text ) { $r = PqRules::sanitize_setting( $text ); return is_wp_error( $r ) ? $r->get_error_message() : ''; };
check( 'P2-03: an ISO-3 or unknown country code is refused with the line and the code', false !== strpos( $pq_rule_error( 'manual | countries=DEU' ), 'DEU' ) && false !== strpos( $pq_rule_error( "manual | max=5\nmanual | countries=AT,XX" ), 'Zeile 2' ) );
check( 'P2-03: a non-numeric event id is refused', false !== strpos( $pq_rule_error( 'manual | events=abc' ), 'abc' ) && '' === $pq_rule_error( 'manual | events=12, 15' ) );
check( 'P2-03: min above max is refused', '' !== $pq_rule_error( 'manual | min=500 | max=10' ) && '' === $pq_rule_error( 'manual | min=10 | max=500' ) );
check( 'P2-03: an unknown payment method is reported', false !== strpos( $pq_rule_error( 'strpe | max=10' ), 'strpe' ) && '' === $pq_rule_error( "manual | countries=de,AT\n# strpe | max=10" ) );
check( 'P2-03: settings screen, import and WP-CLI use the same check', is_wp_error( SettingsSchema::validate_complete( 'payment_rules', 'manual | countries=DEU' ) ) && is_wp_error( PassCaptain\Ops\SettingsCli::set_value( 'payment_rules', 'manual | events=abc' ) ) );
$pq_rules_doc = SettingsManager::export();
$pq_rules_doc['settings']['payment_rules'] = 'manual | min=500 | max=10';
check( 'P2-03: an import with contradicting limits stores nothing', is_wp_error( SettingsManager::import( $pq_rules_doc, false ) ) && '' === (string) Settings::get( 'payment_rules' ) );
$pq_page = PassCaptain\Admin\SettingsPage::save( array( 'wpcap_tab' => 'payments', 'payment_rules' => 'manual | countries=DEU' ) );
check( 'P2-03: the settings screen shows the error and keeps the stored rules', ! empty( $pq_page['field_errors']['payment_rules'] ) && '' === (string) Settings::get( 'payment_rules' ) );
// A rule stored before the check is read fail closed: the restriction never widens to every country.
$pq_raw = get_option( Settings::OPTION, array() );
$pq_raw['payment_rules'] = "manual | countries=DEU\nstripe | events=abc";
update_option( Settings::OPTION, $pq_raw );
Settings::flush();
check( 'P2-03: an invalid stored restriction does not allow the method for every country or event', ! PqRules::allows( 'manual', array( 'country' => 'US', 'total_minor' => 100 ) ) && ! PqRules::allows( 'stripe', array( 'event_ids' => array( 1 ) ) ) && PqRules::allows( 'paypal', array( 'country' => 'US' ) ) );
Settings::forget( array( 'payment_rules' ) );

// Restore the settings of the run.
update_option( Settings::OPTION, $pq_saved );
Settings::flush();
