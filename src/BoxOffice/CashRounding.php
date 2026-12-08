<?php
/**
 * SET-PC-23: cash rounding and denominations per currency at the box office.
 *
 * Setting boxoffice_cash_rounding, one rule per line "CHF = 0.05" (steps 0.05 or 0.10, "aus" = off;
 * only currencies with two decimals). Default empty = no rounding anywhere (the behaviour before).
 * Rounding only changes the cash that changes hands at the till: the order, its VAT, the invoice
 * and the turnover keep the exact amount. A cash sale stores the difference (rounded payable minus
 * total) in wpcap_boxoffice_sales.rounding_minor, a cash payout (storno/refund) its cash effect in
 * wpcap_boxoffice_movements.rounding_minor; the receipt, the payout receipt and the Z report (with
 * its CSV export) show a line "Rundung", and the expected cash of the shift contains it.
 *
 * Fiscalization (safe option): while a fiscal solution signs the box office receipts
 * (Service::fiscal_ready(): an active production POS fiscal profile or an add-on via
 * wpcap_boxoffice_fiscal_ready) or an order has fiscal documents, no rounding is applied, because the
 * fiscal receipt payload carries the exact amount and the payment would differ from it. Rounding as
 * part of the fiscal receipt needs adapter support and a legal/tax review per country.
 *
 * Setting boxoffice_denominations, one line per currency "CHF = 1000; 200; …; 0.05" (major units,
 * separated by semicolons or spaces), replaces the built-in notes and coins of that currency for
 * counting; the filter wpcap_boxoffice_denominations still applies afterwards.
 *
 * Legal/tax review (Rechtsprüfung, Steuerberatung): whether and how rounding is allowed in a country
 * is not decided here; both settings start empty.
 *
 * @package PassCaptain
 */

namespace PassCaptain\BoxOffice;

use PassCaptain\Settings;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class CashRounding {
	/** Allowed steps in minor units (0.05 and 0.10 of a currency with two decimals). */
	const STEPS = array( 5, 10 );

	/** Longest value of each setting. */
	const MAX_LENGTH = 2000;

	/** Whether the columns exist (dbDelta of the box office schema; not yet during a deferred upgrade). */
	public static function ready() {
		return \PassCaptain\Log::has_column( 'wpcap_boxoffice_sales', 'rounding_minor' ) && \PassCaptain\Log::has_column( 'wpcap_boxoffice_movements', 'rounding_minor' );
	}

	/**
	 * Lines "CUR = value" of a setting: [currency => value text] plus the numbers of unreadable lines.
	 *
	 * @return array{lines:array<string,string>,errors:int[]}
	 */
	private static function lines( $raw ) {
		$out = array( 'lines' => array(), 'errors' => array() );
		foreach ( preg_split( '/\r\n|\r|\n/', is_scalar( $raw ) ? (string) $raw : '' ) as $n => $line ) {
			$line = trim( $line );
			if ( '' === $line || '#' === $line[0] ) { continue; }
			if ( ! preg_match( '/^([A-Za-z]{3})\s*[=:]\s*(.+)$/', $line, $m ) || isset( $out['lines'][ strtoupper( $m[1] ) ] ) ) {
				$out['errors'][] = $n + 1;
				continue;
			}
			$out['lines'][ strtoupper( $m[1] ) ] = trim( $m[2] );
		}
		return $out;
	}

	/** Step in minor units of a rule value ("0.05", "0,10", "aus" = 0); null when not allowed. */
	private static function parse_step( $value ) {
		$value = strtolower( trim( (string) $value ) );
		if ( in_array( $value, array( 'aus', 'off', '0', '0.00', '0,00' ), true ) ) { return 0; }
		$minor = \PassCaptain\Admin\Forms::parse_money( $value, 2 );
		return null !== $minor && in_array( (int) $minor, self::STEPS, true ) ? (int) $minor : null;
	}

	/**
	 * Rounding rules of the setting text: currency => step (minor units, only steps > 0).
	 *
	 * @return array{rules:array<string,int>,errors:int[]}
	 */
	public static function parse( $raw ) {
		$parsed = self::lines( $raw );
		$rules = array();
		foreach ( $parsed['lines'] as $currency => $value ) {
			$step = self::parse_step( $value );
			if ( null === $step || 2 !== \PassCaptain\Money::decimals( $currency ) ) {
				$parsed['errors'][] = $currency;
				continue;
			}
			if ( $step ) { $rules[ $currency ] = $step; }
		}
		return array( 'rules' => $rules, 'errors' => $parsed['errors'] );
	}

	/** Register sanitizer of boxoffice_cash_rounding: normalised text ("CHF = 0.05" per line) or WP_Error. */
	public static function sanitize_setting( $value ) {
		$parsed = self::parse( $value );
		if ( $parsed['errors'] ) {
			/* translators: %s: comma separated line numbers or currency codes */
			return new \WP_Error( 'wpcap_pos_cash_rounding', sprintf( __( '„Bargeld-Rundung je Währung“ ist ungültig (%s). Erwartet wird je Zeile z. B. „CHF = 0,05“ mit 0,05, 0,10 oder „aus“, nur für Währungen mit zwei Nachkommastellen.', 'pass-captain' ), implode( ', ', array_map( 'strval', $parsed['errors'] ) ) ) );
		}
		$out = array();
		foreach ( $parsed['rules'] as $currency => $step ) { $out[] = $currency . ' = ' . number_format( $step / 100, 2, '.', '' ); }
		return implode( "\n", $out );
	}

	/** Configured step of a currency (minor units, 0 = off), without the fiscal check. */
	public static function rule_step( $currency ) {
		return (int) ( self::parse( Settings::get( 'boxoffice_cash_rounding', '' ) )['rules'][ strtoupper( (string) $currency ) ] ?? 0 );
	}

	/**
	 * Whether rounding is blocked by fiscalization: a fiscal solution signs box office receipts, or the
	 * order has fiscal documents (their payload carries the exact amount).
	 */
	public static function fiscal_blocked( $order_id = 0 ) {
		if ( Service::fiscal_ready() ) { return true; }
		if ( $order_id && class_exists( \PassCaptain\Modules\Fiscalization::class ) ) {
			return 'none' !== \PassCaptain\Modules\Fiscalization::order_documents_state( (int) $order_id );
		}
		return false;
	}

	/** Step in effect for a cash amount in this currency (0 = no rounding; see the class comment). */
	public static function step( $currency, $order_id = 0 ) {
		$step = self::rule_step( $currency );
		if ( ! $step || ! self::ready() || self::fiscal_blocked( $order_id ) ) { return 0; }
		return $step;
	}

	/** Amount rounded to the step, halves away from zero (12,325 → 12,35 is not possible: minor units). */
	public static function round( $amount_minor, $step ) {
		$amount = (int) $amount_minor;
		$step = (int) $step;
		if ( $step <= 1 ) { return $amount; }
		$sign = $amount < 0 ? -1 : 1;
		$abs = abs( $amount );
		$rest = $abs % $step;
		$rounded = $rest * 2 >= $step ? $abs - $rest + $step : $abs - $rest;
		return $sign * $rounded;
	}

	/** Rounding difference of a cash amount (rounded minus exact). */
	public static function difference( $amount_minor, $step ) {
		return self::round( $amount_minor, $step ) - (int) $amount_minor;
	}

	/* ------------------------------------------------------------------ denominations */

	/**
	 * Denominations of the setting text: currency => [minor units, highest first].
	 *
	 * @return array{lists:array<string,int[]>,errors:array<int,int|string>}
	 */
	public static function parse_denominations( $raw ) {
		$parsed = self::lines( $raw );
		$lists = array();
		foreach ( $parsed['lines'] as $currency => $value ) {
			$decimals = \PassCaptain\Money::decimals( $currency );
			$list = array();
			foreach ( preg_split( '/[;\s|]+/', $value, -1, PREG_SPLIT_NO_EMPTY ) as $part ) {
				$minor = \PassCaptain\Admin\Forms::parse_money( $part, $decimals );
				if ( null === $minor || $minor <= 0 ) { $list = null; break; }
				$list[] = (int) $minor;
			}
			if ( ! $list ) {
				$parsed['errors'][] = $currency;
				continue;
			}
			$list = array_values( array_unique( $list ) );
			rsort( $list );
			$lists[ $currency ] = $list;
		}
		return array( 'lists' => $lists, 'errors' => $parsed['errors'] );
	}

	/** Register sanitizer of boxoffice_denominations: normalised text or WP_Error. */
	public static function sanitize_denominations( $value ) {
		$parsed = self::parse_denominations( $value );
		if ( $parsed['errors'] ) {
			/* translators: %s: comma separated line numbers or currency codes */
			return new \WP_Error( 'wpcap_pos_denominations_setting', sprintf( __( '„Stückelung je Währung“ ist ungültig (%s). Erwartet wird je Zeile z. B. „CHF = 1000; 200; 100; 50; 20; 10; 5; 2; 1; 0,50; 0,20; 0,10; 0,05“.', 'pass-captain' ), implode( ', ', array_map( 'strval', $parsed['errors'] ) ) ) );
		}
		$out = array();
		foreach ( $parsed['lists'] as $currency => $list ) {
			$decimals = \PassCaptain\Money::decimals( $currency );
			$out[] = $currency . ' = ' . implode( '; ', array_map( static function ( $minor ) use ( $decimals ) { return number_format( $minor / ( 10 ** $decimals ), $decimals, '.', '' ); }, $list ) );
		}
		return implode( "\n", $out );
	}

	/** Own denominations of a currency from the setting (minor units, highest first); null = built-in list. */
	public static function denominations( $currency ) {
		$lists = self::parse_denominations( Settings::get( 'boxoffice_denominations', '' ) )['lists'];
		return $lists[ strtoupper( (string) $currency ) ] ?? null;
	}
}
