<?php
/**
 * Online sale end and pro-rata price of passes (owner decision 30.11.2026, docs/PASSES.md
 * "Online-Verkauf").
 *
 * Sale end per pass (Definitions sale_end):
 *  - 'last' (default for new passes): online sales run until the start of the LAST included date
 *    that is not cancelled. The core closes online sales of a ticket type when its anchor occurrence
 *    starts; advance() therefore moves the anchor of such a pass to the next included date shortly
 *    before the anchor starts (LEAD_SECONDS, every run of `wpcap_process_jobs`), with the core API
 *    CapacityCounters::move_type() that the cancellation re-anchoring uses as well. The pass is then
 *    listed and sold on that next date. After the start of the last date there is no next date and
 *    the core closes the sale.
 *  - 'first': online sales end at the start of the first included date (not cancelled).
 * reserve_check() enforces the end in the checkout for both modes (also when the anchor was not
 * moved in time); door sales (box office) are not limited by it, only by the core rules.
 *
 * Pro-rata price (prorate, default off): the gross price is reduced to remaining ÷ all included dates
 * that are not cancelled, where remaining are the dates that have not started yet. Applied through
 * `wpcap_ticket_unit_price` (all channels that use the core price) with a public price label.
 *
 * @package PassCaptain
 */

namespace PassCaptain\Passes;

use PassCaptain\Audit;
use PassCaptain\Clock;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class Sales {
	/** The anchor of a 'last' pass moves on this many seconds before it starts (cron runs every 5 minutes). */
	const LEAD_SECONDS = 600;

	/**
	 * End of online sales of a pass (UTC datetime): start of the first or last included date that is
	 * not cancelled; null for other types or when every included date is cancelled.
	 */
	public static function online_until( $type_id ) {
		$config = Definitions::get( $type_id );
		if ( ! $config ) { return null; }
		$active = Definitions::active_occurrences( $type_id );
		if ( ! $active ) { return null; }
		$occ = 'first' === $config->sale_end ? $active[0] : $active[ count( $active ) - 1 ];
		return (string) $occ->starts_at;
	}

	/**
	 * `wpcap_reserve_capacity` (priority 1001, new orders only): refuses a pass whose online sale has
	 * ended. Door sales (box office) and the completion of existing orders are not affected.
	 */
	public static function reserve_check( $result, $demand, $context ) {
		if ( is_wp_error( $result ) || ! is_array( $demand ) || ! Definitions::all_ids() ) { return $result; }
		$context = is_array( $context ) ? $context : array();
		if ( 'create' !== ( $context['phase'] ?? '' ) ) { return $result; }
		$internal = is_array( $context['internal'] ?? null ) ? $context['internal'] : array();
		if ( ! empty( $internal['allow_door_sales'] ) || 'pos' === ( $context['source'] ?? '' ) ) { return $result; }
		$now = (string) ( $context['now'] ?? Clock::mysql() );
		foreach ( $demand as $type_id => $quantity ) {
			if ( absint( $quantity ) < 1 || ! Definitions::is_pass( (int) $type_id ) ) { continue; }
			$until = self::online_until( (int) $type_id );
			if ( null === $until || $until <= $now ) {
				$config = Definitions::get( (int) $type_id );
				$message = $config && 'first' === $config->sale_end
					? __( 'Der Online-Verkauf dieses Passes ist mit Beginn des ersten enthaltenen Termins beendet.', 'pass-captain' )
					: __( 'Der Online-Verkauf dieses Passes ist mit Beginn des letzten enthaltenen Termins beendet.', 'pass-captain' );
				return new \WP_Error( 'pass_sales_closed', $message, array( 'status' => 409, 'reason' => 'sales_closed', 'ticket_type_id' => (int) $type_id ) );
			}
		}
		return $result;
	}

	/**
	 * Pro-rata share of a pass at $now: remaining (not started) and total included dates that are not
	 * cancelled; null when the pass has no pro-rata price or nothing is reduced.
	 *
	 * @return array{remaining:int,total:int}|null
	 */
	public static function prorata( $type_id, $now = null ) {
		$config = Definitions::get( $type_id );
		if ( ! $config || ! $config->prorate ) { return null; }
		$now = null === $now ? Clock::mysql() : (string) $now;
		$active = Definitions::active_occurrences( $type_id );
		$total = count( $active );
		$remaining = count( array_filter( $active, static function ( $occ ) use ( $now ) { return (string) $occ->starts_at > $now; } ) );
		if ( ! $total || ! $remaining || $remaining >= $total ) { return null; }
		return array( 'remaining' => $remaining, 'total' => $total );
	}

	/** `wpcap_ticket_unit_price` (priority 30): pro-rata price of a pass after included dates began. */
	public static function unit_price( $price, $type, $context ) {
		if ( ! is_object( $type ) || empty( $type->ticket_type_id ) ) { return $price; }
		$share = self::prorata( (int) $type->ticket_type_id, is_array( $context ) ? ( $context['now'] ?? null ) : null );
		if ( ! $share ) { return $price; }
		return (int) round( max( 0, (int) $price ) * $share['remaining'] / $share['total'] );
	}

	/** `wpcap_ticket_price_label` (priority 30): "Anteilig: x von y Terminen". */
	public static function price_label( $label, $type, $context ) {
		if ( ! is_object( $type ) || empty( $type->ticket_type_id ) ) { return $label; }
		$share = self::prorata( (int) $type->ticket_type_id, is_array( $context ) ? ( $context['now'] ?? null ) : null );
		if ( ! $share ) { return $label; }
		/* translators: 1: remaining dates, 2: included dates */
		$own = sprintf( __( 'Anteilig: %1$d von %2$d Terminen', 'pass-captain' ), $share['remaining'], $share['total'] );
		return '' === (string) $label ? $own : $label . ' · ' . $own;
	}

	/** `wpcap_process_jobs` (priority 6): anchor follow-up of 'last' passes (see advance()). */
	public static function advance_anchors() {
		self::advance();
	}

	/**
	 * Moves the anchor of every active 'last' pass whose anchor starts within LEAD_SECONDS (or has
	 * started) to the next included date that is not cancelled, starts after the anchor and has not
	 * started yet. Idempotent.
	 *
	 * @return int Number of passes moved.
	 */
	public static function advance( $now = null ) {
		$now_ts = null === $now ? Clock::now() : (int) $now;
		$limit = gmdate( 'Y-m-d H:i:s', $now_ts + self::LEAD_SECONDS );
		$moved = 0;
		foreach ( Definitions::all_ids() as $type_id ) {
			$config = Definitions::get( $type_id );
			$type = Definitions::type_row( $type_id );
			if ( ! $config || ! $type || 'last' !== $config->sale_end || 'active' !== (string) $type->status ) { continue; }
			if ( 'cancelled' === (string) $type->occurrence_status || (string) $type->starts_at > $limit ) { continue; }
			$next = null;
			$current = gmdate( 'Y-m-d H:i:s', $now_ts );
			foreach ( Definitions::active_occurrences( $type_id ) as $occ ) {
				// The next included date after the anchor that has not started yet (it may start within the
				// lead time itself; the following run moves on again).
				if ( (int) $occ->occurrence_id !== (int) $type->occurrence_id && (string) $occ->starts_at > $current && (string) $occ->starts_at > (string) $type->starts_at ) {
					$next = $occ;
					break;
				}
			}
			if ( ! $next ) { continue; }
			if ( ! \PassCaptain\CapacityCounters::move_type( $type_id, (int) $type->occurrence_id, (int) $next->occurrence_id ) ) { continue; }
			++$moved;
			Audit::record( 'pass_reanchored', 'occurrence', (int) $type->occurrence_id, array( 'ticket_type_id' => (int) $type_id, 'new_occurrence_id' => (int) $next->occurrence_id, 'reason' => 'sale_end_last' ) );
			\PassCaptain\PageCache::event_changed( (int) $type->event_id, 'ticket_type' );
			if ( (int) $next->event_id !== (int) $type->event_id ) { \PassCaptain\PageCache::event_changed( (int) $next->event_id, 'ticket_type' ); }
		}
		if ( $moved ) { Definitions::flush(); }
		return $moved;
	}
}
