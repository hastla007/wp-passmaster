<?php
/**
 * Guard rails for the deletion of financial records (SET-PC-P4-02, owner decision of 30.11.2026).
 *
 * The setting retention_financial_years (0 = never delete) lets the daily retention run delete invoices,
 * their lines and corrections irrevocably. Therefore:
 *
 * - Lower bound per seller country (MINIMUM, filter `wpcap_financial_retention_minimum`):
 *   DE 10, AT 7, CH 10, every other country 10 years. **Rechtsprüfung ausstehend:** the values are the
 *   owner's working assumption and still need a legal review. 0 ("never") always stays allowed.
 * - Shortening the period (also from 0 = never to any number of years) is only possible on the settings
 *   screen with the typed confirmation LÖSCHEN, LOESCHEN or DELETE (any letter case), like the deletion of
 *   all data at uninstall. Import, WP-CLI and country presets may keep or extend the period, never shorten
 *   it (SettingsSchema::guard()).
 * - The retention run itself never uses less than the minimum (effective(), last line of defence, also
 *   against the filter `wpcap_financial_retention_years`), and the upgrade raises stored values below the
 *   minimum (raise_stored(); no data is deleted, the change is logged).
 *
 * @package PassCaptain
 */

namespace PassCaptain\Privacy;

use PassCaptain\Audit;
use PassCaptain\Settings;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class FinancialRetention {
	/** Setting key. */
	const KEY = 'retention_financial_years';

	/**
	 * Minimum years per seller country (Rechtsprüfung ausstehend: DE § 147 AO / § 257 HGB, AT § 132 BAO,
	 * CH Art. 958f OR). Countries without an entry use MINIMUM_OTHER.
	 */
	const MINIMUM = array( 'DE' => 10, 'AT' => 7, 'CH' => 10 );

	/** Minimum for every other seller country. */
	const MINIMUM_OTHER = 10;

	/** Name of the confirmation input on the settings screen. */
	const CONFIRM_FIELD = 'retention_financial_years_confirm';

	/** Seller country the minimum is taken from (setting seller_country, upper case). */
	public static function country() {
		return strtoupper( trim( (string) Settings::get( 'seller_country' ) ) );
	}

	/**
	 * Smallest number of years (1–30) financial records are kept for $country (default: the seller country).
	 *
	 * @param string|null $country ISO country code.
	 */
	public static function minimum( $country = null ) {
		$country = null === $country ? self::country() : strtoupper( trim( (string) $country ) );
		$minimum = self::MINIMUM[ $country ] ?? self::MINIMUM_OTHER;
		/**
		 * Minimum retention of invoices and corrections in years for a seller country (SET-PC-P4-02). Values
		 * outside 1–30 are clamped; 0 ("never delete") stays allowed regardless of the minimum.
		 *
		 * @param int    $minimum Years.
		 * @param string $country Seller country (ISO code, may be empty).
		 */
		$filtered = function_exists( 'apply_filters' ) ? apply_filters( 'wpcap_financial_retention_minimum', $minimum, $country ) : $minimum;
		return max( 1, min( 30, (int) $filtered ) );
	}

	/** Years as a comparable period: 0 (never delete) is longer than any number of years. */
	private static function span( $years ) {
		$years = (int) $years;
		return $years <= 0 ? PHP_INT_MAX : $years;
	}

	/** Whether $years keeps financial records for a shorter time than $current (also 0 → N). */
	public static function shortens( $years, $current ) {
		return self::span( $years ) < self::span( null === $current || '' === $current ? 0 : $current );
	}

	/** Period the retention run uses: 0 stays 0 (never), otherwise at least the minimum. */
	public static function effective( $years ) {
		$years = (int) $years;
		return $years <= 0 ? 0 : max( self::minimum(), min( 30, $years ) );
	}

	/**
	 * Checks a new value against the minimum and – when it shortens the period – the confirmation.
	 *
	 * @param mixed  $value     New value (already an integer 0–30 from the register).
	 * @param mixed  $old       Current value.
	 * @param bool   $confirmed The confirmation word was typed (settings screen only).
	 * @param string $source    'page' (settings screen) or anything else (import, WP-CLI, preset).
	 * @return int|\WP_Error
	 */
	public static function check( $value, $old, $confirmed = false, $source = 'page' ) {
		$years = (int) $value;
		$minimum = self::minimum();
		if ( $years > 0 && $years < $minimum ) {
			return new \WP_Error(
				'wpcap_financial_retention_minimum',
				/* translators: 1: smallest number of years, 2: seller country code */
				sprintf( __( 'Rechnungen und Rechnungskorrekturen müssen mindestens %1$d Jahre aufbewahrt werden (Verkäuferland %2$s; Rechtsprüfung ausstehend). 0 = nie löschen.', 'pass-captain' ), $minimum, '' !== self::country() ? self::country() : '–' )
			);
		}
		if ( self::shortens( $years, $old ) && ( 'page' !== $source || ! $confirmed ) ) {
			if ( 'page' !== $source ) {
				return new \WP_Error( 'wpcap_financial_retention_shorten', __( 'Die Aufbewahrungsfrist für Rechnungen und Rechnungskorrekturen lässt sich nur auf der Einstellungsseite mit Bestätigung verkürzen, nicht per Import, WP-CLI oder Länderprofil.', 'pass-captain' ) );
			}
			$affected = self::affected( $years );
			return new \WP_Error(
				'wpcap_financial_retention_confirm',
				/* translators: %d: number of invoices and corrections */
				sprintf( _n( 'Die Aufbewahrungsfrist für Rechnungen wurde nicht verkürzt: Bitte zur Bestätigung LÖSCHEN eintragen. Mit der neuen Frist würde beim nächsten Lauf %d Beleg unwiderruflich gelöscht.', 'Die Aufbewahrungsfrist für Rechnungen wurde nicht verkürzt: Bitte zur Bestätigung LÖSCHEN eintragen. Mit der neuen Frist würden beim nächsten Lauf %d Belege unwiderruflich gelöscht.', $affected, 'pass-captain' ), $affected )
			);
		}
		return $years;
	}

	/** Invoices and corrections the next run would delete with $years (0 = none). */
	public static function affected( $years, $now = null ) {
		global $wpdb;
		$cutoff = Retention::financial_cutoff( null === $now ? \PassCaptain\Clock::now() : (int) $now, self::effective( $years ) );
		if ( '' === $cutoff ) { return 0; }
		$p = $wpdb->prefix;
		$credit = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_credit_notes WHERE issued_at<%s", $cutoff ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table prefix.
		$invoices = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}wpcap_invoices WHERE issued_at<%s", $cutoff ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table prefix.
		return $credit + $invoices;
	}

	/** Note under the field on the settings screen: minimum and the confirmation input. */
	public static function render_confirm() {
		/* translators: 1: smallest number of years, 2: seller country code */
		echo '<p class="description">' . esc_html( sprintf( __( 'Mindestens %1$d Jahre für das Verkäuferland %2$s (Rechtsprüfung ausstehend). Import, WP-CLI und Länderprofile können die Frist nur verlängern.', 'pass-captain' ), self::minimum(), '' !== self::country() ? self::country() : '–' ) ) . '</p>';
		echo '<p><label for="wpcap-set-financial-confirm">' . esc_html__( 'Zum Verkürzen der Frist LÖSCHEN eintragen:', 'pass-captain' ) . '</label> <input type="text" id="wpcap-set-financial-confirm" name="' . esc_attr( self::CONFIRM_FIELD ) . '" autocomplete="off" size="10" value=""></p>';
	}

	/**
	 * Upgrade step: a stored period below the minimum is raised to the minimum (the stricter rule; nothing is
	 * deleted). Idempotent; returns whether the value was changed.
	 */
	public static function raise_stored() {
		$stored = get_option( Settings::OPTION, array() );
		if ( ! is_array( $stored ) || ! isset( $stored[ self::KEY ] ) ) { return false; }
		$years = (int) $stored[ self::KEY ];
		$minimum = self::minimum();
		if ( $years <= 0 || $years >= $minimum ) { return false; }
		$stored[ self::KEY ] = $minimum;
		update_option( Settings::OPTION, $stored, true );
		Settings::flush();
		Audit::record( 'financial_retention_raised', 'settings', 0, array( 'from' => $years, 'to' => $minimum, 'country' => self::country() ) );
		\PassCaptain\Log::warning( 'settings', sprintf( 'retention_financial_years raised from %d to the minimum of %d years (seller country %s).', $years, $minimum, self::country() ), array( 'audit' => false ) );
		return true;
	}
}
