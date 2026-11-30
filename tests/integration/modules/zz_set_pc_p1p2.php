<?php
/**
 * SET-PC-P1/P2 (review of 30.11.2026): regression tests for the verified findings.
 */
use PassCaptain\Settings;
use PassCaptain\SettingsManager;
use PassCaptain\SettingsSchema;
use PassCaptain\Waitlists;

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

// Restore the settings of the run.
update_option( Settings::OPTION, $pq_saved );
Settings::flush();
