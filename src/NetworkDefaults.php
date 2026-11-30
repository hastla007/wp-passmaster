<?php
/**
 * Network defaults on a multisite network (SET-PC-30, owner decision E7 of 30.11.2026, core part).
 *
 * The network administration (Network admin → Pass Captain → Netzwerk-Vorgaben, Admin\NetworkSettingsPage)
 * chooses values for new sites and can lock single values network-wide. Stored in the network option
 * OPTION: ['values' => key => value, 'locked' => key[], 'updated_at', 'updated_by'].
 *
 *  - New sites: when Pass Captain is installed on a site for the first time (activation, network
 *    activation batches, the lazy install of a site's first request, a site created later), the values are
 *    written to that site's settings once (Installer::install() → apply_to_current_site(), change log
 *    source "network"). Existing sites are not changed: distributing to existing sites is a Pro feature
 *    (owner decision); the add-on hooks into wp_pass_captain_network_settings_saved_v1 and may call
 *    apply_to_current_site() per site inside switch_to_blog().
 *  - Locks: a locked value is the effective value on every site (Settings::all() overlays it); site
 *    admins see it read-only with a note, and saving, import, reset, presets and WP-CLI on the site refuse
 *    to change it (SettingsAccess).
 *
 * Lockable and presettable are the register entries (SettingsSchema) that are no secrets, not internal,
 * not protected (uninstall choice), not stored by an add-on itself ('storage' => 'external'), of a scalar
 * type (no groups and lists) and not site-specific number sequences (*_number_start).
 *
 * @package PassCaptain
 */

namespace PassCaptain;

if ( ! defined( 'ABSPATH' ) ) { exit; }

final class NetworkDefaults {
	/** Network option. */
	const OPTION = 'wpcap_network_settings';

	/** Register types that can be preset on the network page. */
	const TYPES = array( 'int', 'bool', 'choice', 'text', 'textarea', 'html', 'money', 'email', 'iban', 'bic', 'currency', 'currencies', 'country', 'countries', 'url', 'prefix', 'roles' );

	/** @var array|null Per-request cache of get(). */
	private static $cache = null;

	/** Drops the per-request cache (network option changed, site switched). */
	public static function flush() {
		self::$cache = null;
	}

	/** Whether network defaults apply here at all (multisite with network options). */
	public static function available() {
		return function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_site_option' );
	}

	/**
	 * Stored network defaults.
	 *
	 * @return array{values: array<string,mixed>, locked: string[], updated_at: string, updated_by: int}
	 */
	public static function get() {
		if ( ! self::available() ) { return array( 'values' => array(), 'locked' => array(), 'updated_at' => '', 'updated_by' => 0 ); }
		if ( null !== self::$cache ) { return self::$cache; }
		$raw = get_site_option( self::OPTION, array() );
		$raw = is_array( $raw ) ? $raw : array();
		$values = is_array( $raw['values'] ?? null ) ? $raw['values'] : array();
		$locked = array_values( array_filter( array_map( 'strval', is_array( $raw['locked'] ?? null ) ? $raw['locked'] : array() ), static function ( $key ) use ( $values ) {
			return array_key_exists( $key, $values );
		} ) );
		self::$cache = array( 'values' => $values, 'locked' => $locked, 'updated_at' => (string) ( $raw['updated_at'] ?? '' ), 'updated_by' => (int) ( $raw['updated_by'] ?? 0 ) );
		return self::$cache;
	}

	/** Locked keys => network value (effective on every site). */
	public static function locked_values() {
		$data = self::get();
		return array_intersect_key( $data['values'], array_flip( $data['locked'] ) );
	}

	/** Whether a key is locked network-wide. */
	public static function is_locked( $key ) {
		if ( ! self::available() ) { return false; }
		return in_array( (string) $key, self::get()['locked'], true );
	}

	/**
	 * Register entries that can be preset and locked (see class comment): key => entry.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function eligible() {
		$external = Admin\SettingsPage::external_fields();
		$out = array();
		foreach ( SettingsSchema::all() as $key => $entry ) {
			$key = (string) $key;
			if ( $entry['secret'] || $entry['internal'] || empty( $entry['described'] ) || isset( $external[ $key ] ) ) { continue; }
			if ( in_array( $key, SettingsManager::PROTECTED_KEYS, true ) || ! in_array( $entry['type'], self::TYPES, true ) ) { continue; }
			if ( preg_match( '/_number_start$/', $key ) ) { continue; }
			$out[ $key ] = $entry;
		}
		return $out;
	}

	/**
	 * Stores the network defaults (network admin page). Every value is checked through the register; with
	 * any error nothing is stored. Locks are only kept for keys with a value.
	 *
	 * @param array    $values key => raw value (only eligible keys).
	 * @param string[] $locked Keys to lock.
	 * @return array|\WP_Error The stored data.
	 */
	public static function save( array $values, array $locked ) {
		if ( ! self::available() ) { return new \WP_Error( 'wpcap_network_unavailable', __( 'Netzwerk-Vorgaben gibt es nur in einer Multisite-Installation.', 'pass-captain' ) ); }
		$eligible = self::eligible();
		$clean = array();
		$errors = array();
		foreach ( $values as $key => $value ) {
			$key = (string) $key;
			if ( ! isset( $eligible[ $key ] ) ) { continue; }
			$checked = SettingsSchema::validate( $key, $value );
			if ( is_wp_error( $checked ) ) { $errors[] = $checked->get_error_message(); continue; }
			$clean[ $key ] = $checked;
		}
		if ( $errors ) { return new \WP_Error( 'wpcap_network_settings_invalid', implode( ' ', $errors ), array( 'messages' => $errors ) ); }
		ksort( $clean );
		$locked = array_values( array_intersect( array_unique( array_map( 'strval', $locked ) ), array_keys( $clean ) ) );
		sort( $locked );
		$previous = self::get();
		$data = array( 'values' => $clean, 'locked' => $locked, 'updated_at' => gmdate( 'Y-m-d H:i:s', Clock::real() ), 'updated_by' => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );
		update_site_option( self::OPTION, $data );
		self::flush();
		Settings::flush();
		Audit::record( 'network_settings_changed', 'settings', 0, array( 'keys' => array_keys( $clean ), 'locked' => $locked ) );
		/**
		 * SET-PC-30: after the network administration saved the network defaults. Pass Captain itself does
		 * not change existing sites (distribution is an add-on feature): an add-on may apply the values per
		 * site, e.g. switch_to_blog( $id ); NetworkDefaults::apply_to_current_site( $keys ); restore_current_blog().
		 *
		 * @param array $data     New data: values (key => value), locked (keys), updated_at, updated_by.
		 * @param array $previous Data before the change (same shape).
		 */
		do_action( 'wp_pass_captain_network_settings_saved_v1', $data, $previous );
		return $data;
	}

	/**
	 * Writes the network defaults into the settings of the current site (fresh install of a site; an add-on
	 * may call it for existing sites). Values the site already stores are overwritten.
	 *
	 * @param string[]|null $keys Keys to apply (null = all network values).
	 * @return string[] Applied keys.
	 */
	public static function apply_to_current_site( $keys = null ) {
		if ( ! self::available() ) { return array(); }
		self::flush();
		$values = self::get()['values'];
		if ( is_array( $keys ) ) { $values = array_intersect_key( $values, array_flip( array_map( 'strval', $keys ) ) ); }
		$values = array_intersect_key( $values, self::eligible() );
		$site_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		/**
		 * SET-PC-30: network defaults about to be written into a site's settings.
		 *
		 * @param array $values  key => value.
		 * @param int   $site_id Site.
		 */
		$values = apply_filters( 'wp_pass_captain_network_defaults_for_site_v1', $values, $site_id );
		if ( ! is_array( $values ) || ! $values ) { return array(); }
		SettingsManager::with_source( 'network', static function () use ( $values ) { Settings::update( $values ); } );
		/**
		 * SET-PC-30: after network defaults were written into a site's settings.
		 *
		 * @param int   $site_id Site.
		 * @param array $values  key => value.
		 */
		do_action( 'wp_pass_captain_network_defaults_applied_v1', $site_id, $values );
		return array_keys( $values );
	}
}
