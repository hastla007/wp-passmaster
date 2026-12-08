<?php
/**
 * Partner settlements ("Abrechnungen") per calendar month (site timezone).
 *
 * A settlement for period P contains every not yet settled item of the partner's events up to the
 * end of P (and not before the partner's settlement start):
 *  - sale        order line of a paid (or later refunded) order created in P,
 *  - late_sale   order line of an order created before P that was not settled yet (e.g. paid late),
 *  - refund      completed refund of an order created in P,
 *  - correction  completed refund of an order created before P (e.g. after that period was finalized).
 * Complimentary orders (guest lists, Data::comp_providers()) are never settled; their tickets are only
 * counted in totals.comp_tickets.
 * Amounts are gross incl. VAT from the order line snapshots (discount allocated like checkout);
 * refunds are allocated to lines like the reports module. Commission = commission % of the net amount
 * per line, fixed fee = fee per ticket; on refunds both are reversed according to the partner's refund
 * policy. VAT on the platform fee (commission + fees) uses the partner's fee VAT rate.
 * Payout = gross after refunds − platform fee incl. VAT (negative = claim against the partner).
 *
 * Lifecycle draft → finalized → paid. Drafts are recomputed on demand and right before finalizing.
 * Finalizing assigns a gapless document number (Invoices::next_document_number, series "partner"),
 * snapshots the partner data and marks every line with a globally unique source key, so an item can
 * never be settled twice – not even by another partner after its event was moved (A448).
 * Finalized/paid settlements are never changed again.
 *
 * Terms (A491): commission, fee per ticket and refund policy are taken from the version of the
 * organizer's terms that applied when the order was created (Repository::terms_at(),
 * wpcap_partner_terms_history), so changing them affects later sales only.
 *
 * Attribution (A448): a sale belongs to the organizer that was assigned to its event when the order
 * was created (Repository::assignments(), wpcap_partner_event_history); a refund belongs to the
 * organizer that settled the sale, or – not settled yet – the one assigned at sale time. Moving an
 * event therefore leaves earlier sales and their later corrections with the previous organizer.
 *
 * Document type follows the partner's sales model (SalesModel, docs/SALES-MODELS.md), fixed at finalizing:
 *  - agent    → "Provisionsrechnung" (platform invoices commission + fees, VAT or reverse charge) with an
 *               informative statement of the ticket revenue collected for the organizer,
 *  - own_name → combined document: part A "Gutschrift" (self-billing for the organizer's supply, own
 *               gapless series "credit-self"), part B invoice for the platform fees (series "partner"),
 *               part C netting/payout.
 * Settlements finalized before sales models existed keep document_type '' (legacy "Veranstalter-Abrechnung").
 */
namespace PassCaptain\Partners;

use PassCaptain\Audit;
use PassCaptain\Invoices;
use PassCaptain\Reports\Data;
use PassCaptain\Reports\Scope;
use PassCaptain\Settings;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 *
 * No-show fees (E18-3, owner decision 07.12.2026): payment orders of no-show fees (Services\NoShowFees) are no
 * ticket revenue. They never become settlement lines (no commission, no ticket fee, not in the payout) and are
 * shown as their own line (totals.noshow_fees: payments of orders created in the period, refunds completed in the
 * period; document note, CSV section). Their tax treatment and whether the organizer receives them are open (E18-2).
 * Service period (PASS-INV-15): the settled month (service_period()), on the document, in the CSV and the read API.
 */
final class Settlements {
	const STATUSES = array( 'draft', 'finalized', 'paid' );
	const SERIES = 'partner';
	const SELF_BILLING_SERIES = 'credit-self';
	const TYPE_SELF_BILLING = 'self_billing';
	const TYPE_COMMISSION = 'commission_invoice';
	const MANAGE_CAP = 'wpcap_view_finance';

	public static function status_labels() {
		return array( 'draft' => __( 'Entwurf', 'pass-captain' ), 'finalized' => __( 'Abgeschlossen', 'pass-captain' ), 'paid' => __( 'Ausgezahlt', 'pass-captain' ) );
	}

	public static function kind_labels() {
		return array(
			'sale' => __( 'Verkauf', 'pass-captain' ),
			'late_sale' => __( 'Nachtrag Verkauf (Vorperiode)', 'pass-captain' ),
			'refund' => __( 'Erstattung', 'pass-captain' ),
			'correction' => __( 'Korrektur Erstattung (Vorperiode)', 'pass-captain' ),
			'voucher' => __( 'Einzweckgutschein (Forderung gegen den Gutscheinverkäufer)', 'pass-captain' ),
			'voucher_refund' => __( 'Einzweckgutschein zurückgegeben (Erstattung)', 'pass-captain' ),
		);
	}

	public static function valid_period( $period ) {
		return is_string( $period ) && preg_match( '/^(\d{4})-(0[1-9]|1[0-2])$/', $period );
	}

	/** UTC bounds [start, end) of a month in the site timezone. */
	public static function period_bounds( $period ) {
		$first = $period . '-01';
		$last = gmdate( 'Y-m-t', strtotime( $first . ' 00:00:00 UTC' ) );
		return Data::bounds( $first, $last, Scope::site_timezone() );
	}

	/** Rounds half away from zero (symmetric for refunds). */
	private static function pct( $amount, $bp ) {
		return (int) round( (int) $amount * (int) $bp / 10000 );
	}

	/* ------------------------------------------------------------------ Calculation */

	/**
	 * Computes the lines and totals of a period (pure read, nothing is stored).
	 *
	 * @param object $partner Partner row (terms are read from it).
	 * @return array ['lines' => array[], 'totals' => array]
	 */
	public static function compute( $partner, $period ) {
		global $wpdb;
		$p = $wpdb->prefix;
		list( $start, $end ) = self::period_bounds( $period );
		$tz = Scope::site_timezone();
		$lower = '';
		if ( ! empty( $partner->settlement_start ) && Data::valid_date( substr( (string) $partner->settlement_start, 0, 10 ) ) ) {
			$lower = Data::bounds( substr( (string) $partner->settlement_start, 0, 10 ), substr( (string) $partner->settlement_start, 0, 10 ), $tz )[0];
		}
		$partner_id = (int) $partner->partner_id;
		// Every event the partner owns or owned (A448); each line is then attributed to the organizer
		// assigned when its order was created – or to the organizer that already settled its sale.
		$events = Repository::settlement_event_ids( $partner_id );
		$lines = array();
		$comp_tickets = 0;
		$collected_self = 0;
		// A425: service fee of the partner's orders (shown separately; part of the lines only when passed on).
		$service_fee = array( 'gross' => 0, 'tax' => 0, 'refunded' => 0, 'refunded_tax' => 0, 'to_partner' => \PassCaptain\ServiceFee::to_partner() );
		$self_orders = array();
		$noshow = array(); // E18-3: currency => Data::noshow_bucket().
		if ( $events ) {
			$in = implode( ',', array_map( 'absint', $events ) );
			$assignments = Repository::assignments( $events );
			$line_sql = "SELECT STRAIGHT_JOIN oi.item_id,oi.order_id,oi.ticket_type_id," . \PassCaptain\OrderLines::paid_columns() . \PassCaptain\ServiceFee::columns() . ",oi.tax_rate_bp,o.event_id,e.name AS event_name FROM {$p}wpcap_order_items oi INNER JOIN {$p}wpcap_ticket_types tt ON tt.ticket_type_id=oi.ticket_type_id INNER JOIN {$p}wpcap_occurrences o ON o.occurrence_id=tt.occurrence_id INNER JOIN {$p}wpcap_events e ON e.event_id=o.event_id";
			// Lines of these events: from the events via ticket types (indexes), not from every order.
			$event_items = "SELECT xi.order_id FROM {$p}wpcap_occurrences xo INNER JOIN {$p}wpcap_ticket_types xt ON xt.occurrence_id=xo.occurrence_id INNER JOIN {$p}wpcap_order_items xi ON xi.ticket_type_id=xt.ticket_type_id WHERE xo.event_id IN ($in)";
			// A425 (owner decision 23.11.2026): the service fee is the operator's revenue unless it is passed on;
			// its lines are then never settled (and never keep an order open for settlement).
			$fees_out = \PassCaptain\ServiceFee::ready() && ! \PassCaptain\ServiceFee::to_partner();
			$open_items = $event_items . ( $fees_out ? " AND xi.fee_kind=''" : '' );
			$lower_sql = '' !== $lower ? $wpdb->prepare( ' AND ord.created_at >= %s', $lower ) : '';
			// E18-3 (owner decision 07.12.2026): payment orders of no-show fees are no ticket revenue – never a
			// settlement line (no commission, no ticket fee, not in the payout); shown apart (totals.noshow_fees).
			// Refunds of a fee whose sale was settled before this change still follow that sale (correction).
			$noshow_like = \PassCaptain\Services\NoShowFees::snapshot_like();
			$settled_sale = "SELECT 1 FROM {$p}wpcap_partner_settlement_lines ss WHERE ss.order_id=r.order_id AND ss.kind IN ('sale','late_sale') AND ss.source_key IS NOT NULL";
			$noshow_refunds_out = $wpdb->prepare( " AND NOT (COALESCE(ord.price_snapshot,'') LIKE %s AND NOT EXISTS ($settled_sale))", $noshow_like ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table prefix only.
			$comp_providers = Data::comp_providers();
			$comp_in = $comp_providers ? implode( ',', array_map( static function ( $c ) use ( $wpdb ) { return $wpdb->prepare( '%s', $c ); }, $comp_providers ) ) : "''";

			// A435: only sources that are not settled yet, in SQL – orders with a line of these events
			// whose sale nobody settled (source key "sale:<item>", unique index) and completed refunds this
			// partner has not settled; complimentary orders only from the period (they are only counted).
			// Settled history is never read again; the rest is processed in blocks.
			$order_ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ord.order_id FROM {$p}wpcap_orders ord WHERE ord.order_id IN ($open_items AND NOT EXISTS (SELECT 1 FROM {$p}wpcap_partner_settlement_lines sl WHERE sl.source_key=CONCAT('sale:',xi.item_id))) AND ord.payment_status IN ('paid','refunded') AND ord.currency=%s AND ord.created_at < %s{$lower_sql} AND (ord.payment_provider NOT IN ($comp_in) OR ord.created_at >= %s) AND COALESCE(ord.price_snapshot,'') NOT LIKE %s ORDER BY ord.order_id", $partner->currency, $end, $start, $noshow_like ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list / prepared fragments.
			$refunds = $wpdb->get_results( $wpdb->prepare( "SELECT r.refund_id,r.order_id,r.amount_minor,r.tax_minor,r.ticket_ids" . \PassCaptain\Refunds::fee_columns() . ",r.updated_at,ord.created_at AS order_created_at,ord.discount_minor,ord.price_snapshot,(ord.voucher_snapshot IS NOT NULL AND ord.voucher_snapshot<>'') AS has_voucher FROM {$p}wpcap_refunds r INNER JOIN {$p}wpcap_orders ord ON ord.order_id=r.order_id WHERE r.status='completed' AND ord.currency=%s AND r.updated_at < %s AND ord.created_at < %s{$lower_sql} AND r.order_id IN ($event_items) AND NOT EXISTS (SELECT 1 FROM {$p}wpcap_partner_settlement_lines sl WHERE sl.order_id=r.order_id AND sl.refund_id=r.refund_id AND sl.partner_id=%d AND sl.source_key IS NOT NULL){$noshow_refunds_out} ORDER BY r.refund_id", $partner->currency, $end, $end, $partner_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Refunds::fee_columns() is a fixed column list.
			$is_own = static function ( array $settled, $line, $order_created_at ) use ( $assignments, $partner_id ) {
				$by = $settled[ 'sale:' . (int) $line->item_id ] ?? 0;
				if ( $by ) { return $by === $partner_id; }
				return Repository::partner_at( $assignments[ (int) $line->event_id ] ?? array(), $order_created_at ) === $partner_id;
			};
			foreach ( array_chunk( $order_ids, Data::BLOCK ) as $block ) {
				// Settled items of all partners (A448: an item is settled once, whoever settled it).
				$settled = self::settled_keys( $block );
				// API sales this organizer sold and collected itself (seller of record = this partner): the money
				// is already with the organizer, so it is netted against the payout (fees still apply).
				$self_orders = self::self_collected_orders( $partner, $block );
				foreach ( Data::order_blocks( $block, "order_id,created_at,discount_minor,price_snapshot,payment_provider,(voucher_snapshot IS NOT NULL AND voucher_snapshot<>'') AS has_voucher", $line_sql ) as list( $order_id, $order, $order_lines ) ) {
					if ( in_array( (string) $order->payment_provider, $comp_providers, true ) ) {
						// Guest list comps (GuestLists module): no sale, no commission/fee; counted for information
						// only (orders created in the period).
						if ( $order->created_at >= $start ) {
							foreach ( $order_lines as $line ) {
								if ( $is_own( $settled, $line, $order->created_at ) ) { $comp_tickets += (int) $line->quantity; }
							}
						}
						continue;
					}
					// Campaign and single-purpose voucher discounts per line as stored with the order (price snapshot).
					$gross_lines = Data::allocate_discount( $order_lines, (int) $order->discount_minor, \PassCaptain\Orders::snapshot_line_discounts( $order ) );
					$supplement = \PassCaptain\Exchange\Service::is_supplement( (int) $order->order_id );
					$own_line = static function ( $line ) use ( $is_own, $settled, $order ) { return $is_own( $settled, $line, $order->created_at ); };
					foreach ( $order_lines as $i => $line ) {
						if ( ! $own_line( $line ) ) { continue; }
						// Lines moved in by a ticket exchange carry no paid amount (OrderLines): the money is on
						// the original line, a supplementary order or a refund.
						if ( \PassCaptain\OrderLines::is_moved_in( $line ) ) { continue; }
						$key = 'sale:' . (int) $line->item_id;
						if ( isset( $settled[ $key ] ) ) { continue; }
						$gross = (int) $gross_lines[ $i ];
						$tax = (int) $line->tax_minor;
						if ( \PassCaptain\ServiceFee::is_fee_line( $line ) ) {
							if ( $order->created_at >= $start ) {
								$service_fee['gross'] += $gross;
								$service_fee['tax'] += $tax;
							}
							if ( $fees_out ) { continue; } // Operator's revenue: not settled with the organizer.
						}
						// An exchange supplement pays for a ticket already counted (and charged) on its original order.
						$tickets = $supplement ? 0 : (int) $line->quantity;
						$lines[] = self::line( $order->created_at >= $start ? 'sale' : 'late_sale', $key, $line, (int) $order->order_id, 0, $order->created_at, $order->created_at, $tickets, $gross, $tax, $partner, $tz );
						if ( isset( $self_orders[ (int) $order->order_id ] ) ) { $collected_self += $gross; }
					}
					// A single-purpose voucher was booked as a discount (VAT was due when it was sold): the
					// organizer still earns the full ticket price, the voucher value is a claim against the
					// voucher seller. Shown as its own line for the partner's share of the order.
					// Ticket service exchanges (free tickets) use the stored voucher value (face_value_minor).
					$single = (int) $order->has_voucher ? \PassCaptain\Integrations\Vouchers\Checkout::single_purpose_minor( (int) $order->order_id ) : 0;
					if ( $single > 0 && ! self::voucher_settled( $settled, 'voucher:' . (int) $order->order_id, $partner_id ) ) {
						list( $first, $share ) = self::voucher_share( $single, $order_lines, $own_line );
						if ( $first && $share > 0 ) {
							$lines[] = self::line( 'voucher', 'voucher:' . (int) $order->order_id, $first, (int) $order->order_id, 0, $order->created_at, $order->created_at, 0, $share, 0, $partner, $tz );
						}
					}
				}
			}

			// Completed refunds: they follow their sale – to the organizer that settled it or, if not
			// settled yet, the one assigned when the order was created (also after a reassignment).
			foreach ( array_chunk( $refunds, Data::BLOCK ) as $refund_block ) {
				$refund_orders = array_values( array_unique( array_map( static function ( $r ) { return (int) $r->order_id; }, $refund_block ) ) );
				$settled = self::settled_keys( $refund_orders );
				$self_orders = self::self_collected_orders( $partner, $refund_orders );
				$refund_lines = self::lines_by_order( $refund_orders, $line_sql );
				foreach ( $refund_block as $refund ) {
					// A multi-purpose voucher paid part of the order: the sale counts the full ticket value, so the refund
					// must count cash and the voucher share given back (same numbers as the credit note).
					// Read from the stored refund plan (Vouchers\Checkout::refund_amounts()).
					$amounts = \PassCaptain\Integrations\Vouchers\Checkout::refund_amounts( $refund );
					$refund->amount_minor = $amounts['amount_minor'];
					$refund->tax_minor = $amounts['tax_minor'];
					$order_lines = $refund_lines[ (int) $refund->order_id ] ?? array();
					$own_line = static function ( $line ) use ( $is_own, $settled, $refund ) { return $is_own( $settled, $line, $refund->order_created_at ); };
					// A single-purpose voucher share given back to the voucher ends the organizer's claim against the
					// voucher seller for the refunded tickets: reverse it (own line, no VAT).
					$back_key = 'voucher_refund:' . (int) $refund->refund_id;
					if ( \PassCaptain\Integrations\Vouchers\Checkout::PURPOSE_SINGLE === $amounts['purpose'] && $amounts['voucher_minor'] > 0 && ! self::voucher_settled( $settled, $back_key, $partner_id ) ) {
						list( $first, $back ) = self::voucher_share( $amounts['voucher_minor'], $order_lines, $own_line );
						if ( $first && $back > 0 ) {
							$lines[] = self::line( 'voucher_refund', $back_key, $first, (int) $refund->order_id, (int) $refund->refund_id, $refund->updated_at, $refund->order_created_at, 0, -$back, 0, $partner, $tz );
						}
					}
					// Weighted by the discounted line values the sales above were booked with (campaign and
					// single-purpose voucher discounts per line), not by list prices.
					$discounted = Data::allocate_discount( $order_lines, (int) $refund->discount_minor, \PassCaptain\Orders::snapshot_line_discounts( $refund ) );
					// A425: the service fee given back (refund fee_minor) is shown separately; when it is the operator's,
					// it is taken out of the refund and the fee lines take no part in the split.
					$fee_back = (int) ( $refund->fee_minor ?? 0 );
					$fee_back_tax = (int) ( $refund->fee_tax_minor ?? 0 );
					$own_fee = false;
					foreach ( $order_lines as $fee_line ) { if ( \PassCaptain\ServiceFee::is_fee_line( $fee_line ) && $own_line( $fee_line ) ) { $own_fee = true; break; } }
					if ( $own_fee && $fee_back > 0 ) {
						$service_fee['refunded'] += $fee_back;
						$service_fee['refunded_tax'] += $fee_back_tax;
					}
					if ( $fees_out ) {
						$refund = clone $refund;
						$refund->amount_minor = max( 0, (int) $refund->amount_minor - $fee_back );
						$refund->tax_minor = max( 0, (int) $refund->tax_minor - $fee_back_tax );
						$kept = array();
						foreach ( $order_lines as $i => $line ) { if ( ! \PassCaptain\ServiceFee::is_fee_line( $line ) ) { $kept[ $i ] = true; } }
						$order_lines = array_values( array_intersect_key( $order_lines, $kept ) );
						$discounted = array_values( array_intersect_key( $discounted, $kept ) );
					}
					foreach ( self::allocate_refund( $refund, $order_lines, $discounted ) as $i => $share ) {
						$line = $order_lines[ $i ];
						if ( ! $own_line( $line ) ) { continue; }
						$key = 'refund:' . (int) $refund->refund_id . ':' . (int) $line->item_id;
						if ( isset( $settled[ $key ] ) ) { continue; }
						$kind = $refund->order_created_at >= $start ? 'refund' : 'correction';
						$lines[] = self::line( $kind, $key, $line, (int) $refund->order_id, (int) $refund->refund_id, $refund->updated_at, $refund->order_created_at, -$share['tickets'], -$share['amount'], -$share['tax'], $partner, $tz );
						// The organizer refunded its own API sale from the money it collected.
						if ( isset( $self_orders[ (int) $refund->order_id ] ) ) { $collected_self -= (int) $share['amount']; }
					}
				}
			}

			// E18-3: no-show fees of the period on this organizer's events (informative own line): payments of orders
			// created in the period, refunds completed in the period; attributed like the sales (A448).
			$fee_orders = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ord.order_id FROM {$p}wpcap_orders ord WHERE ord.order_id IN ($event_items) AND ord.payment_status IN ('paid','refunded') AND ord.currency=%s AND ord.created_at >= %s AND ord.created_at < %s{$lower_sql} AND COALESCE(ord.price_snapshot,'') LIKE %s ORDER BY ord.order_id", $partner->currency, $start, $end, $noshow_like ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list / prepared fragments.
			foreach ( array_chunk( $fee_orders, Data::BLOCK ) as $block ) {
				$settled = self::settled_keys( $block );
				foreach ( Data::order_blocks( $block, 'order_id,created_at,currency,price_snapshot', $line_sql ) as list( , $order, $order_lines ) ) {
					$counted = false;
					foreach ( $order_lines as $line ) {
						if ( ! $is_own( $settled, $line, $order->created_at ) ) { continue; }
						Data::noshow_add( $noshow, (string) $order->currency, $line, array( 'gross' => (int) $line->line_total_minor, 'tax' => (int) $line->tax_minor ) );
						$counted = true;
					}
					if ( $counted ) { ++$noshow[ (string) $order->currency ]['orders']; }
				}
			}
			$fee_refunds = $wpdb->get_results( $wpdb->prepare( "SELECT r.refund_id,r.order_id,r.amount_minor,r.tax_minor,r.ticket_ids,ord.created_at AS order_created_at,ord.currency FROM {$p}wpcap_refunds r INNER JOIN {$p}wpcap_orders ord ON ord.order_id=r.order_id WHERE r.status='completed' AND ord.currency=%s AND r.updated_at >= %s AND r.updated_at < %s{$lower_sql} AND r.order_id IN ($event_items) AND COALESCE(ord.price_snapshot,'') LIKE %s AND NOT EXISTS ($settled_sale) ORDER BY r.refund_id", $partner->currency, $start, $end, $noshow_like ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list / prepared fragments.
			foreach ( array_chunk( (array) $fee_refunds, Data::BLOCK ) as $refund_block ) {
				$refund_orders = array_values( array_unique( array_map( static function ( $r ) { return (int) $r->order_id; }, $refund_block ) ) );
				$settled = self::settled_keys( $refund_orders );
				$refund_lines = self::lines_by_order( $refund_orders, $line_sql );
				foreach ( $refund_block as $refund ) {
					$order_lines = $refund_lines[ (int) $refund->order_id ] ?? array();
					foreach ( self::allocate_refund( $refund, $order_lines ) as $i => $share ) {
						if ( ! $is_own( $settled, $order_lines[ $i ], $refund->order_created_at ) ) { continue; }
						Data::noshow_add( $noshow, (string) $refund->currency, $order_lines[ $i ], array( 'refunded' => (int) $share['amount'], 'refunded_tax' => (int) $share['tax'] ) );
					}
				}
			}
		}
		usort( $lines, static function ( $a, $b ) { return array( $a['occurred_at'], $a['item_key'] ) <=> array( $b['occurred_at'], $b['item_key'] ); } );
		$totals = self::totals( $lines, $partner, array( 'collected_self' => $collected_self, 'carry_in' => self::carry_in( $partner, $period ), 'terms_at' => $end ) );
		$totals['comp_tickets'] = $comp_tickets;
		$totals['service_fee'] = $service_fee;
		// E18-3: no-show fees apart from the ticket revenue (not part of any amount above or of the payout).
		$totals['noshow_fees'] = self::noshow_block( $noshow, (string) $partner->currency );
		return array( 'lines' => $lines, 'totals' => $totals );
	}

	/**
	 * E18-3: no-show fee figures of the settlement currency (Data::noshow_totals() shape: orders, gross, tax, net,
	 * refunded, refunded_tax, revenue, revenue_tax, revenue_net, rates); zeros without fees.
	 *
	 * @param array $noshow currency => Data::noshow_bucket().
	 */
	private static function noshow_block( array $noshow, $currency ) {
		$all = Data::noshow_totals( array( $currency => $noshow[ $currency ] ?? Data::noshow_bucket() ) );
		return $all[ $currency ];
	}

	/**
	 * E18-3: no-show fee block of a stored settlement (totals.noshow_fees); zeros for settlements computed before
	 * the block existed.
	 *
	 * @return array{orders:int,gross:int,tax:int,net:int,refunded:int,refunded_tax:int,revenue:int,revenue_tax:int,revenue_net:int,rates:array}
	 */
	public static function noshow_fees( $s ) {
		$block = (array) ( self::decoded_totals( $s )['noshow_fees'] ?? array() );
		$out = array();
		foreach ( array( 'orders', 'gross', 'tax', 'net', 'refunded', 'refunded_tax', 'revenue', 'revenue_tax', 'revenue_net' ) as $key ) { $out[ $key ] = (int) ( $block[ $key ] ?? 0 ); }
		$out['rates'] = array();
		foreach ( (array) ( $block['rates'] ?? array() ) as $bp => $r ) {
			$out['rates'][ (int) $bp ] = array( 'gross' => (int) ( $r['gross'] ?? 0 ), 'tax' => (int) ( $r['tax'] ?? 0 ), 'refunded' => (int) ( $r['refunded'] ?? 0 ), 'refunded_tax' => (int) ( $r['refunded_tax'] ?? 0 ) );
		}
		return $out;
	}

	/**
	 * E18-3: stable shape of a no-show fee block for the APIs (Partners\Api /reports and /settlements, settlement
	 * read API): amounts in minor units, VAT per rate as charged (tax treatment open, E18-2).
	 *
	 * @param array $fee orders, gross, tax, net, refunded, refunded_tax, revenue, revenue_tax, revenue_net, rates.
	 * @return array<string,mixed>
	 */
	public static function noshow_payload( array $fee ) {
		$rates = array();
		foreach ( (array) ( $fee['rates'] ?? array() ) as $bp => $r ) {
			$rates[] = array( 'tax_rate_bp' => (int) $bp, 'gross_minor' => (int) ( $r['gross'] ?? 0 ), 'tax_minor' => (int) ( $r['tax'] ?? 0 ), 'refunded_minor' => (int) ( $r['refunded'] ?? 0 ), 'refunded_tax_minor' => (int) ( $r['refunded_tax'] ?? 0 ) );
		}
		return array(
			'orders' => (int) ( $fee['orders'] ?? 0 ),
			'gross_minor' => (int) ( $fee['gross'] ?? 0 ),
			'tax_minor' => (int) ( $fee['tax'] ?? 0 ),
			'net_minor' => (int) ( $fee['net'] ?? 0 ),
			'refunded_minor' => (int) ( $fee['refunded'] ?? 0 ),
			'refunded_tax_minor' => (int) ( $fee['refunded_tax'] ?? 0 ),
			'revenue_minor' => (int) ( $fee['revenue'] ?? 0 ),
			'revenue_tax_minor' => (int) ( $fee['revenue_tax'] ?? 0 ),
			'revenue_net_minor' => (int) ( $fee['revenue_net'] ?? 0 ),
			'rates' => $rates,
		);
	}

	/**
	 * PASS-INV-15: service period of a settlement document – the settled calendar month as local dates (Y-m-d,
	 * site timezone): the platform's service (sale and handling) is rendered in that month; late sales and
	 * corrections of earlier months are named by their origin period on the lines.
	 *
	 * @return array{start:string,end:string}
	 */
	public static function service_period( $s ) {
		$period = (string) ( $s->period ?? '' );
		if ( ! self::valid_period( $period ) ) { return array( 'start' => '', 'end' => '' ); }
		$first = $period . '-01';
		return array( 'start' => $first, 'end' => gmdate( 'Y-m-t', (int) strtotime( $first . ' 00:00:00 UTC' ) ) );
	}

	/** PASS-INV-15: service period of a settlement as display text ("01.11.2026 – 30.11.2026", document date format). */
	public static function service_period_label( $s ) {
		$sp = self::service_period( $s );
		if ( '' === $sp['start'] ) { return (string) ( $s->period ?? '' ); }
		$utc = new \DateTimeZone( 'UTC' );
		$day = static function ( $ymd ) use ( $utc ) { return wp_date( \PassCaptain\Frontend\Format::date_format(), (int) strtotime( $ymd . ' 00:00:00 UTC' ), $utc ); };
		return $day( $sp['start'] ) . ' – ' . $day( $sp['end'] );
	}

	private static function line( $kind, $key, $line, $order_id, $refund_id, $occurred_at, $order_created_at, $tickets, $gross, $tax, $partner, $tz ) {
		$net = $gross - $tax;
		$is_refund = $refund_id > 0;
		// A491: the terms that applied when the order was created – also for its later refunds, so a
		// correction reverses exactly what was charged on the sale.
		$terms = Repository::terms_at( $partner, $order_created_at );
		$policy = (string) $terms['refund_policy'];
		$commission = self::pct( $net, (int) $terms['commission_bp'] );
		$fee = $tickets * (int) $terms['fee_per_ticket_minor'];
		if ( $is_refund ) {
			if ( 'keep_all' === $policy ) { $commission = 0; }
			if ( 'reverse_all' !== $policy ) { $fee = 0; }
		}
		return array(
			'kind' => $kind,
			'item_key' => $key,
			'order_id' => $order_id,
			'refund_id' => $refund_id,
			'item_id' => (int) $line->item_id,
			'event_id' => (int) $line->event_id,
			'event_name' => (string) $line->event_name,
			'origin_period' => Scope::local( $order_created_at, $tz, 'Y-m' ),
			'occurred_at' => (string) $occurred_at,
			'tax_rate_bp' => (int) $line->tax_rate_bp,
			'tickets' => (int) $tickets,
			'gross_minor' => (int) $gross,
			'tax_minor' => (int) $tax,
			'net_minor' => (int) $net,
			'commission_minor' => $commission,
			'fee_minor' => $fee,
		);
	}

	/**
	 * Splits a refund over the order lines (refunded tickets weighted by their discounted unit value;
	 * amount-only refunds by the discounted line value). The last share receives the rounding remainder.
	 *
	 * @param int[]|null $discounted Line value after discounts per line index (Data::allocate_discount():
	 *                               price_snapshot.line_discounts incl. single-purpose vouchers, else the
	 *                               proportional split of the order discount). Null: list prices (legacy).
	 * @return array<int,array{tickets:int,amount:int,tax:int}> line index => share.
	 */
	public static function allocate_refund( $refund, array $lines, $discounted = null ) {
		global $wpdb;
		if ( ! $lines ) { return array(); }
		// Fully discounted order (nothing left to weight): fall back to list prices.
		if ( is_array( $discounted ) && array_sum( array_map( 'intval', $discounted ) ) <= 0 ) { $discounted = null; }
		$by_type = array();
		foreach ( $lines as $i => $line ) {
			if ( ! isset( $by_type[ (int) $line->ticket_type_id ] ) ) { $by_type[ (int) $line->ticket_type_id ] = $i; }
		}
		$weights = array();
		$ids = array_filter( array_map( 'absint', (array) json_decode( (string) $refund->ticket_ids, true ) ) );
		if ( $ids ) {
			foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT ticket_type_id FROM %i WHERE ticket_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $wpdb->prefix . 'wpcap_tickets' ), $ids ) ) ) as $type_id ) {
				$i = $by_type[ (int) $type_id ] ?? null;
				if ( null === $i ) { continue; }
				$unit = intdiv( self::line_value( $lines, $i, $discounted ), max( 1, (int) $lines[ $i ]->quantity ) );
				$weights[ $i ] = array( ( $weights[ $i ][0] ?? 0 ) + 1, ( $weights[ $i ][1] ?? 0 ) + $unit );
			}
		}
		if ( ! $weights ) {
			foreach ( $lines as $i => $line ) { $weights[ $i ] = array( 0, self::line_value( $lines, $i, $discounted ) ); }
		}
		$sum = max( 1, array_sum( array_column( $weights, 1 ) ) );
		$amount_left = (int) $refund->amount_minor;
		$tax_left = (int) $refund->tax_minor;
		$keys = array_keys( $weights );
		$out = array();
		foreach ( $keys as $n => $i ) {
			$last = $n === count( $keys ) - 1;
			$amount = $last ? $amount_left : intdiv( (int) $refund->amount_minor * $weights[ $i ][1], $sum );
			$tax = $last ? $tax_left : intdiv( (int) $refund->tax_minor * $weights[ $i ][1], $sum );
			$amount_left -= $amount;
			$tax_left -= $tax;
			$out[ $i ] = array( 'tickets' => (int) $weights[ $i ][0], 'amount' => $amount, 'tax' => $tax );
		}
		return $out;
	}

	/** Value of a line for the refund split: discounted when known, else the list price total. */
	private static function line_value( array $lines, $i, $discounted ) {
		return is_array( $discounted ) && isset( $discounted[ $i ] ) ? max( 0, (int) $discounted[ $i ] ) : (int) $lines[ $i ]->line_total_minor;
	}

	/**
	 * Partner's share of a single-purpose voucher amount on an order: by line value, or by ticket count when
	 * the lines are free (ticket service exchanges). The share is booked on the partner's first line.
	 *
	 * @param callable $own fn( object $line ): bool – whether the line belongs to this partner.
	 * @return array{0:object|null,1:int} [first own line, share]
	 */
	private static function voucher_share( $amount, array $order_lines, callable $own ) {
		$all = 0;
		$own_total = 0;
		$all_tickets = 0;
		$own_tickets = 0;
		$first = null;
		foreach ( $order_lines as $line ) {
			if ( \PassCaptain\OrderLines::is_moved_in( $line ) ) { continue; }
			$all += (int) $line->line_total_minor;
			$all_tickets += (int) $line->quantity;
			if ( $own( $line ) ) {
				$own_total += (int) $line->line_total_minor;
				$own_tickets += (int) $line->quantity;
				$first = $first ? $first : $line;
			}
		}
		if ( $all > 0 ) {
			$share = (int) round( (int) $amount * $own_total / $all );
		} else {
			$share = $all_tickets > 0 ? (int) round( (int) $amount * $own_tickets / $all_tickets ) : 0;
		}
		return array( $first, $share );
	}

	/**
	 * Settled items of the given orders across all partners (A448): source_key => partner_id. Read per
	 * order (indexed), not the partner's whole settlement history.
	 *
	 * @param int[] $order_ids
	 * @return array<string,int>
	 */
	public static function settled_keys( array $order_ids ) {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( array_values( array_unique( array_filter( array_map( 'absint', $order_ids ) ) ) ), 500 ) as $chunk ) {
			foreach ( (array) $wpdb->get_results( "SELECT source_key, partner_id FROM {$wpdb->prefix}wpcap_partner_settlement_lines WHERE order_id IN (" . implode( ',', $chunk ) . ') AND source_key IS NOT NULL' ) as $row ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list.
				$out[ (string) $row->source_key ] = (int) $row->partner_id;
			}
		}
		return $out;
	}

	/**
	 * Source key a finalized line is locked with: the item key, globally unique. A voucher claim (and its
	 * reversal) is split between the organizers of an order, so its key also names the partner.
	 */
	public static function source_key( $kind, $item_key, $partner_id ) {
		return in_array( (string) $kind, array( 'voucher', 'voucher_refund' ), true ) ? $item_key . ':' . (int) $partner_id : (string) $item_key;
	}

	/** Whether this partner's voucher line was settled (current key, or the partner's own key from before 3.10.8). */
	private static function voucher_settled( array $settled, $item_key, $partner_id ) {
		return isset( $settled[ self::source_key( 'voucher', $item_key, $partner_id ) ] ) || ( $settled[ $item_key ] ?? 0 ) === (int) $partner_id;
	}

	private static function lines_by_order( array $order_ids, $line_sql ) {
		global $wpdb;
		$out = array();
		foreach ( array_chunk( array_map( 'absint', $order_ids ), 500 ) as $chunk ) {
			foreach ( $wpdb->get_results( $line_sql . ' WHERE oi.order_id IN (' . implode( ',', $chunk ) . ') ORDER BY oi.order_id,oi.item_id' ) as $line ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- integer list.
				$out[ (int) $line->order_id ][] = $line;
			}
		}
		return $out;
	}

	/** Order ids (as keys) the partner sold through the API and collected itself. */
	/** Orders among $order_ids that this partner sold and collected itself through the API (order id => index). */
	private static function self_collected_orders( $partner, array $order_ids ) {
		global $wpdb;
		$order_ids = array_values( array_filter( array_map( 'absint', $order_ids ) ) );
		if ( ! $order_ids || ! \PassCaptain\Privacy::has_table( 'wpcap_partner_orders' ) ) { return array(); }
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT po.order_id FROM {$wpdb->prefix}wpcap_partner_orders po INNER JOIN {$wpdb->prefix}wpcap_orders o ON o.order_id=po.order_id WHERE po.order_id IN (" . implode( ',', $order_ids ) . ') AND po.partner_id=%d AND o.payment_provider=%s', (int) $partner->partner_id, Sales::PROVIDER ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list.
		return array_flip( array_map( 'intval', (array) $ids ) );
	}

	/**
	 * Negative balance carried in from the partner's previous finalized settlement (≤ 0): a period in
	 * which the organizer owed more than it was due (self-collected sales, fees) is netted here.
	 */
	public static function carry_in( $partner, $period ) {
		global $wpdb;
		$prev = $wpdb->get_var( $wpdb->prepare( "SELECT totals FROM {$wpdb->prefix}wpcap_partner_settlements WHERE partner_id=%d AND status='finalized' AND period < %s ORDER BY period DESC, settlement_id DESC LIMIT 1", (int) $partner->partner_id, (string) $period ) );
		$t = $prev ? (array) json_decode( (string) $prev, true ) : array();
		return min( 0, (int) ( $t['carry_out'] ?? 0 ) );
	}

	/** How a negative balance is settled: 'carry' (default, next statement) or 'invoice' (amount due now). */
	public static function negative_balance_mode() {
		$mode = (string) \PassCaptain\Settings::get( 'partner_negative_balance' );
		return 'invoice' === $mode ? 'invoice' : 'carry';
	}

	/** Totals of a line set under the partner's terms. */
	public static function totals( array $lines, $partner, array $netting = array() ) {
		// A523: sales model and fee VAT rate as they applied at the end of the period – a later change of the
		// organizer's terms does not rewrite an open settlement (commission/fees per line already follow the sale date).
		if ( ! empty( $netting['terms_at'] ) ) {
			$at = Repository::terms_at( $partner, (string) $netting['terms_at'] );
			$partner = (object) array_merge( (array) $partner, array( 'sales_model' => '' !== (string) $at['sales_model'] ? (string) $at['sales_model'] : (string) ( $partner->sales_model ?? '' ), 'fee_tax_rate_bp' => (int) $at['fee_tax_rate_bp'] ) );
		}
		$t = array( 'tickets_sold' => 0, 'tickets_refunded' => 0, 'sales_gross' => 0, 'sales_tax' => 0, 'refunded' => 0, 'refunded_tax' => 0, 'gross' => 0, 'tax' => 0, 'net' => 0, 'corrections' => 0, 'commission' => 0, 'fee' => 0, 'rates' => array(), 'events' => array(), 'kinds' => array() );
		foreach ( $lines as $l ) {
			if ( 0 === $l['refund_id'] ) {
				$t['tickets_sold'] += $l['tickets'];
				$t['sales_gross'] += $l['gross_minor'];
				$t['sales_tax'] += $l['tax_minor'];
			} else {
				$t['tickets_refunded'] += -$l['tickets'];
				$t['refunded'] += -$l['gross_minor'];
				$t['refunded_tax'] += -$l['tax_minor'];
			}
			if ( in_array( $l['kind'], array( 'late_sale', 'correction' ), true ) ) { $t['corrections'] += $l['gross_minor']; }
			$t['gross'] += $l['gross_minor'];
			$t['tax'] += $l['tax_minor'];
			$t['net'] += $l['net_minor'];
			$t['commission'] += $l['commission_minor'];
			$t['fee'] += $l['fee_minor'];
			$rate = (string) $l['tax_rate_bp'];
			$t['rates'][ $rate ] = array(
				'gross' => ( $t['rates'][ $rate ]['gross'] ?? 0 ) + $l['gross_minor'],
				'tax' => ( $t['rates'][ $rate ]['tax'] ?? 0 ) + $l['tax_minor'],
				'net' => ( $t['rates'][ $rate ]['net'] ?? 0 ) + $l['net_minor'],
			);
			$ev = (string) $l['event_id'];
			$t['events'][ $ev ] = array(
				'name' => $l['event_name'],
				'tickets' => ( $t['events'][ $ev ]['tickets'] ?? 0 ) + $l['tickets'],
				'gross' => ( $t['events'][ $ev ]['gross'] ?? 0 ) + $l['gross_minor'],
				'net' => ( $t['events'][ $ev ]['net'] ?? 0 ) + $l['net_minor'],
				'commission' => ( $t['events'][ $ev ]['commission'] ?? 0 ) + $l['commission_minor'],
				'fee' => ( $t['events'][ $ev ]['fee'] ?? 0 ) + $l['fee_minor'],
			);
			$t['kinds'][ $l['kind'] ] = array(
				'tickets' => ( $t['kinds'][ $l['kind'] ]['tickets'] ?? 0 ) + $l['tickets'],
				'gross' => ( $t['kinds'][ $l['kind'] ]['gross'] ?? 0 ) + $l['gross_minor'],
				'tax' => ( $t['kinds'][ $l['kind'] ]['tax'] ?? 0 ) + $l['tax_minor'],
			);
		}
		ksort( $t['rates'], SORT_NUMERIC );
		$t['platform_fee_net'] = $t['commission'] + $t['fee'];
		// Sales model: reverse charge on the fee invoice, self-billing amounts for own_name organizers.
		$model = SalesModel::model_of( $partner );
		$platform = SalesModel::platform_seller();
		$partner_country = SalesModel::partner_country( $partner );
		$t['sales_model'] = $model;
		$t['fee_reverse_charge'] = SalesModel::reverse_charge( $platform['country'], $partner_country, (string) $partner->vat_id );
		// A small-business platform shows no VAT on its commission/fee invoice (§ 19 UStG / § 6 Abs. 1 Z 27 UStG).
		$t['fee_small_business'] = ! empty( $platform['small_business'] );
		$t['fee_small_business_note'] = $t['fee_small_business'] ? (string) $platform['small_business_note'] : '';
		$t['platform_fee_tax'] = ( $t['fee_reverse_charge'] || $t['fee_small_business'] ) ? 0 : self::pct( $t['platform_fee_net'], (int) $partner->fee_tax_rate_bp );
		$t['platform_fee_gross'] = $t['platform_fee_net'] + $t['platform_fee_tax'];
		if ( SalesModel::OWN_NAME === $model ) {
			$t['self_billing'] = self::self_billing_totals( $t['rates'], $partner, $partner_country, $platform );
			$t['payout_before_netting'] = $t['self_billing']['gross'] - $t['platform_fee_gross'];
		} else {
			$t['payout_before_netting'] = $t['gross'] - $t['platform_fee_gross'];
		}
		// Netting: money the organizer collected itself (own API sales) is not paid out again; a negative
		// balance of the previous statement is carried in. A negative result is never paid out: it is
		// carried to the next statement (default) or due from the organizer now (setting).
		$t['collected_self'] = (int) ( $netting['collected_self'] ?? 0 );
		$t['carry_in'] = min( 0, (int) ( $netting['carry_in'] ?? 0 ) );
		$t['balance'] = $t['payout_before_netting'] - $t['collected_self'] + $t['carry_in'];
		$t['negative_balance_mode'] = self::negative_balance_mode();
		$t['payout'] = max( 0, $t['balance'] );
		$t['carry_out'] = ( $t['balance'] < 0 && 'carry' === $t['negative_balance_mode'] ) ? $t['balance'] : 0;
		$t['due_from_partner'] = ( $t['balance'] < 0 && 'invoice' === $t['negative_balance_mode'] ) ? -$t['balance'] : 0;
		$t['terms'] = array( 'commission_bp' => (int) $partner->commission_bp, 'fee_per_ticket_minor' => (int) $partner->fee_per_ticket_minor, 'fee_tax_rate_bp' => (int) $partner->fee_tax_rate_bp, 'refund_policy' => (string) $partner->refund_policy, 'currency' => (string) $partner->currency );
		return $t;
	}

	/**
	 * Gutschrift amounts (organizer's supply to the platform): net ticket revenue per VAT rate plus the
	 * organizer's VAT at the same rate; no VAT for small businesses or under reverse charge (foreign EU
	 * organizer, platform owes the VAT).
	 */
	private static function self_billing_totals( array $rates, $partner, $partner_country, array $platform ) {
		$reverse_charge = SalesModel::reverse_charge( $partner_country, $platform['country'], $platform['vat_id'] );
		$small = ! empty( $partner->small_business );
		$out = array( 'net' => 0, 'tax' => 0, 'gross' => 0, 'rates' => array(), 'reverse_charge' => $reverse_charge, 'small_business' => $small );
		foreach ( $rates as $bp => $r ) {
			$tax = ( $small || $reverse_charge ) ? 0 : (int) $r['tax'];
			$out['rates'][ $bp ] = array( 'net' => (int) $r['net'], 'tax' => $tax, 'gross' => (int) $r['net'] + $tax );
			$out['net'] += (int) $r['net'];
			$out['tax'] += $tax;
		}
		$out['gross'] = $out['net'] + $out['tax'];
		return $out;
	}

	/* ------------------------------------------------------------------ Persistence */

	public static function get( $settlement_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE settlement_id=%d', $wpdb->prefix . 'wpcap_partner_settlements', absint( $settlement_id ) ) );
	}

	public static function lines( $settlement_id ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE settlement_id=%d ORDER BY occurred_at,line_id', $wpdb->prefix . 'wpcap_partner_settlement_lines', absint( $settlement_id ) ) );
	}

	/**
	 * Settlements, optionally limited to partners and statuses (newest period first).
	 *
	 * @param int[]|null    $partner_ids Null = all partners.
	 * @param string[]|null $statuses    Null = all statuses.
	 */
	public static function query( $partner_ids = null, $statuses = null, $limit = 200 ) {
		global $wpdb;
		$where = '1=1';
		$args = array( $wpdb->prefix . 'wpcap_partner_settlements', $wpdb->prefix . 'wpcap_partners' );
		if ( null !== $partner_ids ) {
			$partner_ids = array_values( array_filter( array_map( 'absint', (array) $partner_ids ) ) );
			if ( ! $partner_ids ) { return array(); }
			$where .= ' AND s.partner_id IN (' . implode( ',', array_fill( 0, count( $partner_ids ), '%d' ) ) . ')';
			$args = array_merge( $args, $partner_ids );
		}
		if ( null !== $statuses ) {
			$statuses = array_values( array_intersect( self::STATUSES, (array) $statuses ) );
			if ( ! $statuses ) { return array(); }
			$where .= ' AND s.status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
			$args = array_merge( $args, $statuses );
		}
		$args[] = max( 1, (int) $limit );
		// $where: literal conditions with placeholders for every value ($args).
		return $wpdb->get_results( $wpdb->prepare( "SELECT s.*,pa.name AS partner_name FROM %i s INNER JOIN %i pa ON pa.partner_id=s.partner_id WHERE $where ORDER BY s.period DESC, s.settlement_id DESC LIMIT %d", $args ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- replacements passed as one array, built together with $where.
	}

	/** Creates a draft for a partner and month. */
	public static function create_draft( $partner_id, $period ) {
		global $wpdb;
		$partner = Repository::get( $partner_id );
		if ( ! $partner ) { return new \WP_Error( 'wpcap_partner_missing', __( 'Veranstalter nicht gefunden.', 'pass-captain' ), array( 'status' => 404 ) ); }
		if ( ! self::valid_period( $period ) ) { return new \WP_Error( 'wpcap_settlement_period', __( 'Ungültiger Abrechnungszeitraum (JJJJ-MM).', 'pass-captain' ), array( 'status' => 400 ) ); }
		list( $start, $end ) = self::period_bounds( $period );
		if ( $start > \PassCaptain\Clock::mysql() ) { return new \WP_Error( 'wpcap_settlement_future', __( 'Für zukünftige Zeiträume kann keine Abrechnung erstellt werden.', 'pass-captain' ), array( 'status' => 400 ) ); }
		$latest = (string) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(period) FROM %i WHERE partner_id=%d AND status IN ('finalized','paid')", $wpdb->prefix . 'wpcap_partner_settlements', (int) $partner->partner_id ) );
		if ( '' !== $latest && $period <= $latest ) {
			/* translators: %s: period */
			return new \WP_Error( 'wpcap_settlement_order', sprintf( __( 'Es gibt bereits eine abgeschlossene Abrechnung bis %s. Spätere Änderungen werden in der nächsten Periode als Korrektur abgerechnet.', 'pass-captain' ), $latest ), array( 'status' => 409 ) );
		}
		$now = \PassCaptain\Clock::mysql();
		$saved = $wpdb->insert( "{$wpdb->prefix}wpcap_partner_settlements", array(
			'partner_id' => (int) $partner->partner_id,
			'period' => $period,
			'period_start' => $start,
			'period_end' => $end,
			'status' => 'draft',
			'currency' => $partner->currency,
			'totals' => '{}',
			'created_by' => get_current_user_id(),
			'created_at' => $now,
			'updated_at' => $now,
		) );
		if ( false === $saved ) { return new \WP_Error( 'wpcap_settlement_exists', __( 'Für diesen Veranstalter und Zeitraum gibt es bereits eine Abrechnung.', 'pass-captain' ), array( 'status' => 409 ) ); }
		$id = (int) $wpdb->insert_id;
		$r = self::recompute( $id );
		if ( is_wp_error( $r ) ) { return $r; }
		Audit::record( 'partner_settlement_created', 'partner_settlement', $id, array( 'partner_id' => (int) $partner->partner_id, 'period' => $period ) );
		return $id;
	}

	private static function immutable_error() {
		return new \WP_Error( 'wpcap_settlement_immutable', __( 'Abgeschlossene Abrechnungen können nicht mehr geändert werden. Spätere Änderungen werden in der nächsten Periode als Korrektur abgerechnet.', 'pass-captain' ), array( 'status' => 409 ) );
	}

	/** Recomputes a draft (lines and totals). */
	public static function recompute( $settlement_id ) {
		$s = self::get( $settlement_id );
		if ( ! $s ) { return new \WP_Error( 'wpcap_settlement_missing', __( 'Abrechnung nicht gefunden.', 'pass-captain' ), array( 'status' => 404 ) ); }
		if ( 'draft' !== $s->status ) { return self::immutable_error(); }
		$partner = Repository::get( $s->partner_id );
		$result = self::compute( $partner, $s->period );
		self::store( $s, $result, $partner );
		return $result;
	}

	/** Replaces the lines and totals of a draft. */
	private static function store( $s, array $result, $partner ) {
		global $wpdb;
		$p = $wpdb->prefix;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE settlement_id=%d', $p . 'wpcap_partner_settlement_lines', (int) $s->settlement_id ) );
		foreach ( $result['lines'] as $line ) {
			$wpdb->insert( "{$p}wpcap_partner_settlement_lines", array_merge( $line, array( 'settlement_id' => (int) $s->settlement_id, 'partner_id' => (int) $s->partner_id, 'event_name' => \PassCaptain\Text::cut( $line['event_name'], 190 ) ) ) );
		}
		$t = $result['totals'];
		$model = (string) ( $t['sales_model'] ?? SalesModel::OWN_NAME );
		$wpdb->update( "{$p}wpcap_partner_settlements", array(
			'currency' => $partner->currency,
			'sales_model' => $model,
			'document_type' => SalesModel::AGENT === $model ? self::TYPE_COMMISSION : self::TYPE_SELF_BILLING,
			'tickets_sold' => $t['tickets_sold'],
			'tickets_refunded' => $t['tickets_refunded'],
			'gross_minor' => $t['gross'],
			'tax_minor' => $t['tax'],
			'net_minor' => $t['net'],
			'refunded_minor' => $t['refunded'],
			'corrections_minor' => $t['corrections'],
			'commission_minor' => $t['commission'],
			'fee_minor' => $t['fee'],
			'platform_fee_net_minor' => $t['platform_fee_net'],
			'platform_fee_tax_minor' => $t['platform_fee_tax'],
			'platform_fee_gross_minor' => $t['platform_fee_gross'],
			'payout_minor' => $t['payout'],
			'totals' => wp_json_encode( $t ),
			'updated_at' => \PassCaptain\Clock::mysql(),
		), array( 'settlement_id' => (int) $s->settlement_id ) );
	}

	/**
	 * Finalizes a draft: recomputes it, assigns the document number and locks the lines.
	 */
	public static function finalize( $settlement_id ) {
		global $wpdb;
		$p = $wpdb->prefix;
		$settlement_id = absint( $settlement_id );
		$wpdb->query( 'START TRANSACTION' );
		$s = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE settlement_id=%d FOR UPDATE', $p . 'wpcap_partner_settlements', $settlement_id ) );
		$fail = static function ( $error ) use ( $wpdb ) { $wpdb->query( 'ROLLBACK' ); return $error; };
		if ( ! $s ) { return $fail( new \WP_Error( 'wpcap_settlement_missing', __( 'Abrechnung nicht gefunden.', 'pass-captain' ), array( 'status' => 404 ) ) ); }
		if ( 'draft' !== $s->status ) { return $fail( self::immutable_error() ); }
		if ( $s->period_end > \PassCaptain\Clock::mysql() ) { return $fail( new \WP_Error( 'wpcap_settlement_open_period', __( 'Der Abrechnungszeitraum ist noch nicht beendet.', 'pass-captain' ), array( 'status' => 409 ) ) ); }
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE partner_id=%d AND status='draft' AND period < %s LIMIT 1", $p . 'wpcap_partner_settlements', (int) $s->partner_id, $s->period ) ) ) {
			return $fail( new \WP_Error( 'wpcap_settlement_order', __( 'Bitte zuerst die Entwürfe früherer Zeiträume abschließen oder löschen.', 'pass-captain' ), array( 'status' => 409 ) ) );
		}
		$partner = Repository::get( $s->partner_id );
		$model = SalesModel::model_of( $partner );
		// A Gutschrift names the organizer as supplier: address and VAT ID or tax number are mandatory.
		$missing = SalesModel::OWN_NAME === $model ? SalesModel::missing_supplier_fields( $partner ) : array();
		if ( $missing ) {
			/* translators: %s: missing fields */
			return $fail( new \WP_Error( 'wpcap_settlement_supplier_incomplete', sprintf( __( 'Gutschrift nicht möglich – beim Veranstalter fehlen: %s.', 'pass-captain' ), implode( ', ', $missing ) ), array( 'status' => 409 ) ) );
		}
		self::store( $s, self::compute( $partner, $s->period ), $partner );
		$settings = (array) Settings::get( 'partners' );
		$prefix = (string) ( $settings['settlement_prefix'] ?? 'PA' );
		$number = Invoices::next_document_number( self::SERIES, '' !== $prefix ? $prefix : 'PA', true );
		if ( is_wp_error( $number ) ) { return $fail( $number ); }
		$self_billing_number = null;
		if ( SalesModel::OWN_NAME === $model ) {
			$sb_prefix = (string) ( $settings['self_billing_prefix'] ?? 'GU' );
			$self_billing_number = Invoices::next_document_number( self::SELF_BILLING_SERIES, '' !== $sb_prefix ? $sb_prefix : 'GU', true );
			if ( is_wp_error( $self_billing_number ) ) { return $fail( $self_billing_number ); }
		}
		// Locks every line: the unique source_key index rejects items settled elsewhere – also by another
		// partner (A448: an event moved between organizers). Voucher keys name the partner (source_key()).
		if ( false === $wpdb->query( $wpdb->prepare( "UPDATE %i SET source_key=IF(kind IN ('voucher','voucher_refund'),CONCAT(item_key,':',partner_id),item_key) WHERE settlement_id=%d", $p . 'wpcap_partner_settlement_lines', $settlement_id ) ) ) {
			return $fail( new \WP_Error( 'wpcap_settlement_conflict', __( 'Einzelne Positionen wurden bereits in einer anderen Abrechnung abgerechnet. Bitte neu berechnen.', 'pass-captain' ), array( 'status' => 409 ) ) );
		}
		$snapshot = array(
			'partner' => array_intersect_key( (array) $partner, array_flip( array( 'partner_id', 'name', 'contact_name', 'contact_email', 'billing_address', 'vat_id', 'payout_details', 'currency', 'sales_model', 'legal_name', 'country', 'tax_number', 'vat_id_checked_at', 'small_business', 'small_business_note' ) ) ),
			'seller' => SalesModel::platform_seller(),
			'supplier' => SalesModel::organizer_seller( $partner ),
			'sales_model' => $model,
		);
		// The snapshot keeps the payout account the settlement is paid to, encrypted for this settlement.
		$snapshot['partner']['payout_details'] = \PassCaptain\Security\Vault::encrypt( (string) Repository::payout_details( $partner ), Repository::snapshot_payout_context( $settlement_id ) );
		$now = \PassCaptain\Clock::mysql();
		$sb_sql = null === $self_billing_number ? 'NULL' : $wpdb->prepare( '%s', $self_billing_number );
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$p}wpcap_partner_settlements SET status='finalized', document_number=%s, self_billing_number=$sb_sql, partner_snapshot=%s, finalized_by=%d, finalized_at=%s, updated_at=%s WHERE settlement_id=%d AND status='draft'", $number, wp_json_encode( $snapshot ), get_current_user_id(), $now, $now, $settlement_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prepared fragment.
		if ( 1 !== (int) $updated ) { return $fail( new \WP_Error( 'wpcap_settlement_save', __( 'Abrechnung konnte nicht abgeschlossen werden.', 'pass-captain' ), array( 'status' => 500 ) ) ); }
		$wpdb->query( 'COMMIT' );
		Audit::record( 'partner_settlement_finalized', 'partner_settlement', $settlement_id, array( 'partner_id' => (int) $s->partner_id, 'period' => $s->period, 'number' => $number, 'self_billing_number' => $self_billing_number, 'sales_model' => $model ) );
		\PassCaptain\Api\Invoices::created( $settlement_id, 'settlement', array( 'partner_id' => (int) $s->partner_id, 'period' => (string) $s->period, 'number' => $number, 'self_billing_number' => (string) $self_billing_number ) );
		return self::get( $settlement_id );
	}

	/** Marks a finalized settlement as paid out. */
	public static function mark_paid( $settlement_id, $reference = '' ) {
		global $wpdb;
		$s = self::get( $settlement_id );
		if ( ! $s ) { return new \WP_Error( 'wpcap_settlement_missing', __( 'Abrechnung nicht gefunden.', 'pass-captain' ), array( 'status' => 404 ) ); }
		if ( 'finalized' !== $s->status ) { return new \WP_Error( 'wpcap_settlement_state', __( 'Nur abgeschlossene Abrechnungen können als ausgezahlt markiert werden.', 'pass-captain' ), array( 'status' => 409 ) ); }
		$now = \PassCaptain\Clock::mysql();
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status='paid', paid_at=%s, payment_reference=%s, updated_at=%s WHERE settlement_id=%d AND status='finalized'", $wpdb->prefix . 'wpcap_partner_settlements', $now, \PassCaptain\Text::cut( sanitize_text_field( (string) $reference ), 190 ), $now, (int) $s->settlement_id ) );
		Audit::record( 'partner_settlement_paid', 'partner_settlement', (int) $s->settlement_id, array( 'partner_id' => (int) $s->partner_id, 'reference' => \PassCaptain\Text::cut( sanitize_text_field( (string) $reference ), 190 ) ) );
		return self::get( $settlement_id );
	}

	/** Deletes a draft. */
	public static function delete_draft( $settlement_id ) {
		global $wpdb;
		$s = self::get( $settlement_id );
		if ( ! $s ) { return new \WP_Error( 'wpcap_settlement_missing', __( 'Abrechnung nicht gefunden.', 'pass-captain' ), array( 'status' => 404 ) ); }
		if ( 'draft' !== $s->status ) { return self::immutable_error(); }
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE settlement_id=%d', $wpdb->prefix . 'wpcap_partner_settlement_lines', (int) $s->settlement_id ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE settlement_id=%d AND status='draft'", $wpdb->prefix . 'wpcap_partner_settlements', (int) $s->settlement_id ) );
		Audit::record( 'partner_settlement_deleted', 'partner_settlement', (int) $s->settlement_id, array( 'partner_id' => (int) $s->partner_id, 'period' => $s->period ) );
		return array( 'deleted' => (int) $s->settlement_id );
	}

	/* ------------------------------------------------------------------ Access */

	public static function can_manage() {
		return current_user_can( 'manage_options' ) || current_user_can( self::MANAGE_CAP );
	}

	/** Finance sees everything; linked partner users see their own finalized/paid settlements. */
	public static function can_view( $settlement ) {
		if ( ! $settlement ) { return false; }
		if ( self::can_manage() ) { return true; }
		return 'draft' !== $settlement->status && in_array( (int) $settlement->partner_id, Repository::partners_of_user( get_current_user_id() ), true );
	}

	/** Settlements visible to the current user. */
	public static function visible() {
		if ( self::can_manage() ) { return self::query(); }
		return self::query( Repository::partners_of_user( get_current_user_id() ), array( 'finalized', 'paid' ) );
	}

	/* ------------------------------------------------------------------ Output */

	public static function decoded_totals( $s ) {
		$t = json_decode( (string) $s->totals, true );
		return is_array( $t ) ? $t : array();
	}

	/** Document type: stored type, derived from the draft totals, or '' for legacy settlements. */
	public static function document_type( $s ) {
		if ( ! empty( $s->document_type ) ) { return (string) $s->document_type; }
		if ( 'draft' !== $s->status ) { return ''; }
		$model = (string) ( self::decoded_totals( $s )['sales_model'] ?? SalesModel::model_of( Repository::get( $s->partner_id ) ) );
		return SalesModel::AGENT === $model ? self::TYPE_COMMISSION : self::TYPE_SELF_BILLING;
	}

	/** Document title incl. numbers ("Provisionsrechnung PA-…", "Gutschrift GU-… und Rechnung PA-…"). */
	public static function document_title( $s ) {
		$type = self::document_type( $s );
		$draft = 'draft' === $s->status;
		if ( self::TYPE_COMMISSION === $type ) {
			return $draft ? __( 'Entwurf Provisionsrechnung', 'pass-captain' ) : __( 'Provisionsrechnung', 'pass-captain' ) . ' ' . $s->document_number;
		}
		if ( self::TYPE_SELF_BILLING === $type ) {
			/* translators: 1: Gutschrift number, 2: invoice number */
			return $draft ? __( 'Entwurf Gutschrift und Rechnung über Plattformgebühren', 'pass-captain' ) : sprintf( __( 'Gutschrift %1$s und Rechnung %2$s', 'pass-captain' ), $s->self_billing_number, $s->document_number );
		}
		return $draft ? __( 'Abrechnungsentwurf', 'pass-captain' ) : __( 'Veranstalter-Abrechnung', 'pass-captain' ) . ' ' . $s->document_number;
	}

	/** Short document type label for lists. */
	public static function document_label( $s ) {
		$type = self::document_type( $s );
		if ( self::TYPE_COMMISSION === $type ) { return __( 'Provisionsrechnung (Vermittler)', 'pass-captain' ); }
		if ( self::TYPE_SELF_BILLING === $type ) { return __( 'Gutschrift + Gebührenrechnung (Eigenhändler)', 'pass-captain' ); }
		return __( 'Veranstalter-Abrechnung', 'pass-captain' );
	}

	private static function m( $minor, $currency = 'EUR' ) {
		return \PassCaptain\Money::to_decimal( $minor, $currency );
	}

	/**
	 * Payout details of a settlement for the CSV export: the account stored (encrypted) in the
	 * finalized snapshot, for drafts the partner's current one. Finance/admins (can_manage()) get the
	 * full text they need for the transfer; linked partner users only the masked hint (last 4).
	 * Never part of the printable document or the partner REST API.
	 */
	public static function payout_details_for_export( $s ) {
		$snapshot = (array) json_decode( (string) $s->partner_snapshot, true );
		if ( isset( $snapshot['partner']['payout_details'] ) ) {
			$plain = \PassCaptain\Security\Vault::decrypt( (string) $snapshot['partner']['payout_details'], Repository::snapshot_payout_context( (int) $s->settlement_id ) );
		} else {
			$plain = Repository::payout_details( Repository::get( $s->partner_id ) );
		}
		if ( null === $plain ) { return __( '(nicht entschlüsselbar)', 'pass-captain' ); }
		return self::can_manage() ? (string) $plain : Repository::mask_payout( (string) $plain );
	}

	/** CSV rows (amounts as decimals, lines included). */
	public static function csv_rows( $s ) {
		$t = self::decoded_totals( $s );
		$snapshot = (array) json_decode( (string) $s->partner_snapshot, true );
		$partner_name = (string) ( $snapshot['partner']['name'] ?? ( Repository::get( $s->partner_id )->name ?? '' ) );
		$kinds = self::kind_labels();
		$rows = array(
			array( self::document_label( $s ), (string) $s->document_number, $partner_name, $s->period, self::status_labels()[ $s->status ] ?? $s->status, $s->currency, (string) ( $s->self_billing_number ?? '' ) ),
			array(),
			array( __( 'Art', 'pass-captain' ), __( 'Datum (UTC)', 'pass-captain' ), __( 'Event', 'pass-captain' ), __( 'Bestellung', 'pass-captain' ), __( 'Erstattung', 'pass-captain' ), __( 'Ursprungsperiode', 'pass-captain' ), __( 'USt-Satz %', 'pass-captain' ), __( 'Tickets', 'pass-captain' ), __( 'Brutto', 'pass-captain' ), __( 'USt', 'pass-captain' ), __( 'Netto', 'pass-captain' ), __( 'Provision', 'pass-captain' ), __( 'Ticketgebühr', 'pass-captain' ) ),
		);
		foreach ( self::lines( $s->settlement_id ) as $l ) {
			$rows[] = array( $kinds[ $l->kind ] ?? $l->kind, $l->occurred_at, $l->event_name, (int) $l->order_id, (int) $l->refund_id ?: '', $l->origin_period, number_format( (int) $l->tax_rate_bp / 100, 2, '.', '' ), (int) $l->tickets, self::m( $l->gross_minor, $s->currency ), self::m( $l->tax_minor, $s->currency ), self::m( $l->net_minor, $s->currency ), self::m( $l->commission_minor, $s->currency ), self::m( $l->fee_minor, $s->currency ) );
		}
		$rows[] = array();
		$rows[] = array( __( 'USt-Satz %', 'pass-captain' ), __( 'Brutto', 'pass-captain' ), __( 'USt', 'pass-captain' ), __( 'Netto', 'pass-captain' ) );
		foreach ( (array) ( $t['rates'] ?? array() ) as $bp => $r ) {
			$rows[] = array( number_format( (int) $bp / 100, 2, '.', '' ), self::m( $r['gross'], $s->currency ), self::m( $r['tax'], $s->currency ), self::m( $r['net'], $s->currency ) );
		}
		$rows[] = array();
		$rows[] = array( __( 'Verkaufte Tickets', 'pass-captain' ), (int) $s->tickets_sold );
		$rows[] = array( __( 'Erstattete Tickets', 'pass-captain' ), (int) $s->tickets_refunded );
		if ( ! empty( $t['comp_tickets'] ) ) { $rows[] = array( __( 'Freikarten (nicht abgerechnet)', 'pass-captain' ), (int) $t['comp_tickets'] ); }
		foreach ( self::summary( $s ) as $label => $minor ) { $rows[] = array( $label, self::m( $minor, $s->currency ) ); }
		// PASS-INV-15: service period of the document (local dates Y-m-d).
		$service = self::service_period( $s );
		$rows[] = array( __( 'Leistungszeitraum', 'pass-captain' ), $service['start'], $service['end'] );
		// E18-3: no-show fees as their own section (not ticket revenue, not part of the amounts above).
		$fee = self::noshow_fees( $s );
		if ( $fee['gross'] || $fee['refunded'] ) {
			$cur = (string) $s->currency;
			$rows[] = array();
			$rows[] = array( __( 'No-Show-Gebühren (nicht im Ticketumsatz)', 'pass-captain' ) );
			$rows[] = array( __( 'USt-Satz %', 'pass-captain' ), __( 'Zahlungen', 'pass-captain' ), __( 'Brutto', 'pass-captain' ), __( 'USt', 'pass-captain' ), __( 'Erstattet brutto', 'pass-captain' ), __( 'Erstattet USt', 'pass-captain' ), __( 'Umsatz nach Erstattung', 'pass-captain' ), __( 'USt nach Erstattung', 'pass-captain' ), __( 'Netto nach Erstattung', 'pass-captain' ) );
			foreach ( $fee['rates'] as $bp => $r ) {
				$rows[] = array( number_format( (int) $bp / 100, 2, '.', '' ), '', self::m( $r['gross'], $cur ), self::m( $r['tax'], $cur ), self::m( $r['refunded'], $cur ), self::m( $r['refunded_tax'], $cur ), self::m( $r['gross'] - $r['refunded'], $cur ), self::m( $r['tax'] - $r['refunded_tax'], $cur ), self::m( $r['gross'] - $r['refunded'] - $r['tax'] + $r['refunded_tax'], $cur ) );
			}
			$rows[] = array( __( 'Gesamt', 'pass-captain' ), $fee['orders'], self::m( $fee['gross'], $cur ), self::m( $fee['tax'], $cur ), self::m( $fee['refunded'], $cur ), self::m( $fee['refunded_tax'], $cur ), self::m( $fee['revenue'], $cur ), self::m( $fee['revenue_tax'], $cur ), self::m( $fee['revenue_net'], $cur ) );
			$rows[] = array();
		}
		$payout = self::payout_details_for_export( $s );
		if ( '' !== $payout ) {
			// One cell, line breaks flattened (the operator copies it into the bank transfer).
			$rows[] = array( __( 'Auszahlungskonto', 'pass-captain' ), trim( (string) preg_replace( '/\s*[\r\n]+\s*/', ' | ', $payout ) ) );
		}
		return $rows;
	}

	/** Summary amounts: label => minor amount. */
	public static function summary( $s ) {
		$t = self::decoded_totals( $s );
		$extra = array();
		if ( self::TYPE_SELF_BILLING === self::document_type( $s ) && isset( $t['self_billing'] ) ) {
			$extra = array(
				__( 'Gutschrift netto', 'pass-captain' ) => (int) $t['self_billing']['net'],
				__( 'Gutschrift USt', 'pass-captain' ) => (int) $t['self_billing']['tax'],
				__( 'Gutschrift brutto', 'pass-captain' ) => (int) $t['self_billing']['gross'],
			);
		}
		return $extra + array(
			__( 'Erstattungen brutto', 'pass-captain' ) => (int) $s->refunded_minor,
			__( 'davon Korrekturen/Nachträge aus Vorperioden', 'pass-captain' ) => (int) $s->corrections_minor,
			__( 'Ticketumsatz brutto nach Erstattungen', 'pass-captain' ) => (int) $s->gross_minor,
			__( 'darin USt', 'pass-captain' ) => (int) $s->tax_minor,
			__( 'Ticketumsatz netto', 'pass-captain' ) => (int) $s->net_minor,
			__( 'Provision (netto)', 'pass-captain' ) => (int) $s->commission_minor,
			__( 'Ticketgebühren (netto)', 'pass-captain' ) => (int) $s->fee_minor,
			__( 'Plattformgebühr netto', 'pass-captain' ) => (int) $s->platform_fee_net_minor,
			__( 'USt auf Plattformgebühr', 'pass-captain' ) => (int) $s->platform_fee_tax_minor,
			__( 'Plattformgebühr brutto', 'pass-captain' ) => (int) $s->platform_fee_gross_minor,
			__( 'Auszahlungsbetrag', 'pass-captain' ) => (int) $s->payout_minor,
		);
	}

	/** Printable HTML document (escaped; drafts are marked as such). Layout depends on the document type. */
	public static function render_html( $s ) {
		$t = self::decoded_totals( $s );
		$snapshot = (array) json_decode( (string) $s->partner_snapshot, true );
		$current = Repository::get( $s->partner_id );
		$partner = (array) ( $snapshot['partner'] ?? (array) $current );
		$seller = (array) ( $snapshot['seller'] ?? SalesModel::platform_seller() );
		$supplier = (array) ( $snapshot['supplier'] ?? ( $current ? SalesModel::organizer_seller( $current ) : array() ) );
		$type = self::document_type( $s );
		$cur = (string) $s->currency;
		$money = static function ( $minor ) use ( $cur ) { return Scope::money( $minor, $cur ); };
		$pct = static function ( $bp ) { return number_format_i18n( (int) $bp / 100, 2 ) . ' %'; };
		$terms = (array) ( $t['terms'] ?? array() );
		$kinds = self::kind_labels();
		$title = self::document_title( $s );
		$date = \PassCaptain\Frontend\Format::local( $s->finalized_at ?: $s->updated_at, Scope::site_timezone(), 'date' );
		$block = static function ( array $lines, $heading = '' ) {
			$first = array_shift( $lines );
			return '<div class="addr">' . ( '' !== $heading ? '<small>' . esc_html( $heading ) . '</small>' . "\n" : '' ) . '<strong>' . esc_html( (string) $first ) . '</strong>' . ( $lines ? "\n" . esc_html( implode( "\n", $lines ) ) : '' ) . '</div>';
		};
		$h = '<!doctype html><html ' . \PassCaptain\Frontend\Format::html_lang_attributes() . '><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html( $title ) . '</title>';
		$h .= '<style>body{font:14px/1.45 system-ui,sans-serif;max-width:56rem;margin:2rem auto;padding:0 1rem;color:#1d2327}table{width:100%;border-collapse:collapse;margin:1rem 0}th,td{border-bottom:1px solid #dcdcde;padding:.35rem;text-align:left}td.n,th.n{text-align:right}.addr{white-space:pre-line}.cols{display:flex;gap:2rem;justify-content:space-between;flex-wrap:wrap}.draft{color:#b32d2e;font-weight:bold;text-transform:uppercase}section.part{border-top:2px solid #1d2327;margin-top:2rem;padding-top:.5rem}.note{font-weight:600}@media print{button{display:none}section.part{break-inside:avoid}}</style></head><body>';
		if ( '' === $type ) {
			// Legacy layout (settlements finalized before sales models existed).
			$h .= '<div class="cols">' . $block( \PassCaptain\Invoices::seller_lines( $seller ) ) . $block( array_merge( array( (string) ( $partner['name'] ?? '' ) ), preg_split( '/\r\n|\r|\n/', (string) ( $partner['billing_address'] ?? '' ) ), ! empty( $partner['vat_id'] ) ? array( __( 'USt-IdNr.:', 'pass-captain' ) . ' ' . $partner['vat_id'] ) : array() ) ) . '</div>';
		} else {
			$h .= '<div class="cols">' . $block( \PassCaptain\Invoices::seller_lines( $seller ), __( 'Aussteller', 'pass-captain' ) ) . $block( \PassCaptain\Invoices::seller_lines( $supplier ), __( 'Veranstalter', 'pass-captain' ) ) . '</div>';
		}
		if ( 'draft' === $s->status ) { $h .= '<p class="draft">' . esc_html__( 'Entwurf – nicht abgeschlossen, Werte können sich noch ändern', 'pass-captain' ) . '</p>'; }
		$h .= '<h1>' . esc_html( $title ) . '</h1><p>' . esc_html( sprintf( /* translators: 1: period, 2: date */ __( 'Zeitraum: %1$s · Erstellt: %2$s', 'pass-captain' ), $s->period, $date ) );
		// PASS-INV-15: service period of the document (the settled month).
		$h .= '<br>' . esc_html( sprintf( /* translators: %s: service period, e.g. 01.11.2026 – 30.11.2026 */ __( 'Leistungszeitraum: %s', 'pass-captain' ), self::service_period_label( $s ) ) );
		if ( 'paid' === $s->status ) { $h .= '<br>' . esc_html( sprintf( /* translators: 1: date, 2: reference */ __( 'Ausgezahlt am %1$s %2$s', 'pass-captain' ), \PassCaptain\Frontend\Format::local( $s->paid_at, Scope::site_timezone(), 'date' ), $s->payment_reference ) ); }
		$h .= '<br>' . esc_html( sprintf( /* translators: 1: commission, 2: fee, 3: VAT */ __( 'Konditionen: Provision %1$s vom Nettoumsatz, Ticketgebühr %2$s pro Ticket, USt auf Plattformgebühr %3$s', 'pass-captain' ), $pct( $terms['commission_bp'] ?? 0 ), $money( $terms['fee_per_ticket_minor'] ?? 0 ), $pct( $terms['fee_tax_rate_bp'] ?? 0 ) ) ) . '</p>';

		if ( self::TYPE_SELF_BILLING === $type ) {
			$h .= self::html_self_billing( $s, $t, $seller, $supplier, $money, $pct, $date );
			$h .= self::html_fee_invoice( $s, $t, $seller, $supplier, $money, $pct, __( 'Teil B – Rechnung über Plattformgebühren', 'pass-captain' ) );
			$h .= '<section class="part"><h2>' . esc_html__( 'Teil C – Verrechnung', 'pass-captain' ) . '</h2><table><tbody>';
			$h .= '<tr><td>' . esc_html__( 'Gutschriftsbetrag (Teil A)', 'pass-captain' ) . '</td><td class="n">' . esc_html( $money( (int) ( $t['self_billing']['gross'] ?? 0 ) ) ) . '</td></tr>';
			$h .= '<tr><td>' . esc_html__( 'abzüglich Rechnungsbetrag Plattformgebühren (Teil B)', 'pass-captain' ) . '</td><td class="n">' . esc_html( $money( -(int) $s->platform_fee_gross_minor ) ) . '</td></tr>';
			$h .= self::payout_row( $s, $money ) . '</tbody></table></section>';
		} elseif ( self::TYPE_COMMISSION === $type ) {
			$h .= self::html_fee_invoice( $s, $t, $seller, $supplier, $money, $pct, '' );
			$h .= '<section class="part"><h2>' . esc_html__( 'Informative Aufstellung: vereinnahmte Ticketerlöse (keine Rechnung)', 'pass-captain' ) . '</h2><p>' . esc_html__( 'Die Ticketerlöse wurden im Namen und für Rechnung des Veranstalters vereinnahmt. Die Kundenrechnungen wurden im Namen des Veranstalters ausgestellt; die Umsatzsteuer auf die Ticketumsätze schuldet der Veranstalter.', 'pass-captain' ) . '</p><table><tbody>';
			$rows = array(
				__( 'Ticketumsatz brutto (Verkäufe)', 'pass-captain' ) => (int) ( $t['sales_gross'] ?? 0 ),
				__( 'Erstattungen brutto', 'pass-captain' ) => -(int) $s->refunded_minor,
				__( 'Vereinnahmte Ticketerlöse nach Erstattungen', 'pass-captain' ) => (int) $s->gross_minor,
				__( 'darin enthaltene USt (Schuldner: Veranstalter)', 'pass-captain' ) => (int) $s->tax_minor,
				__( 'abzüglich Provisionsrechnung (brutto)', 'pass-captain' ) => -(int) $s->platform_fee_gross_minor,
			);
			foreach ( $rows as $label => $minor ) { $h .= '<tr><td>' . esc_html( $label ) . '</td><td class="n">' . esc_html( $money( $minor ) ) . '</td></tr>'; }
			$h .= self::payout_row( $s, $money ) . '</tbody></table></section>';
		} else {
			$h .= '<h2>' . esc_html__( 'Abrechnung', 'pass-captain' ) . '</h2><table><tbody>';
			$rows = array(
				__( 'Ticketumsatz brutto (Verkäufe)', 'pass-captain' ) => (int) ( $t['sales_gross'] ?? 0 ),
				__( 'Erstattungen brutto', 'pass-captain' ) => -(int) $s->refunded_minor,
				__( 'Ticketumsatz brutto nach Erstattungen', 'pass-captain' ) => (int) $s->gross_minor,
				__( 'darin enthaltene USt', 'pass-captain' ) => (int) $s->tax_minor,
				__( 'Ticketumsatz netto', 'pass-captain' ) => (int) $s->net_minor,
				sprintf( /* translators: %s: percent */ __( 'Provision %s vom Nettoumsatz', 'pass-captain' ), $pct( $terms['commission_bp'] ?? 0 ) ) => -(int) $s->commission_minor,
				__( 'Ticketgebühren', 'pass-captain' ) => -(int) $s->fee_minor,
				sprintf( /* translators: %s: percent */ __( 'USt %s auf Plattformgebühr', 'pass-captain' ), $pct( $terms['fee_tax_rate_bp'] ?? 0 ) ) => -(int) $s->platform_fee_tax_minor,
			);
			foreach ( $rows as $label => $minor ) { $h .= '<tr><td>' . esc_html( $label ) . '</td><td class="n">' . esc_html( $money( $minor ) ) . '</td></tr>'; }
			$h .= self::payout_row( $s, $money ) . '</tbody></table>';
		}
		if ( (int) $s->corrections_minor ) {
			$h .= '<p>' . esc_html( sprintf( /* translators: %s: amount */ __( 'Enthält Korrekturen und Nachträge aus bereits abgeschlossenen Vorperioden: %s brutto.', 'pass-captain' ), $money( $s->corrections_minor ) ) ) . '</p>';
		}
		$h .= self::service_fee_note( $t, $money );
		$h .= self::noshow_fee_note( $s, $money );

		$h .= '' !== $type ? '<section class="part"><h2>' . esc_html__( 'Anlage: Einzelaufstellung', 'pass-captain' ) . '</h2>' : '';
		$h .= '<h2>' . esc_html__( 'Übersicht nach Art', 'pass-captain' ) . '</h2><table><thead><tr><th>' . esc_html__( 'Art', 'pass-captain' ) . '</th><th class="n">' . esc_html__( 'Tickets', 'pass-captain' ) . '</th><th class="n">' . esc_html__( 'USt', 'pass-captain' ) . '</th><th class="n">' . esc_html__( 'Brutto', 'pass-captain' ) . '</th></tr></thead><tbody>';
		foreach ( $kinds as $kind => $label ) {
			if ( empty( $t['kinds'][ $kind ] ) ) { continue; }
			$k = $t['kinds'][ $kind ];
			$h .= '<tr><td>' . esc_html( $label ) . '</td><td class="n">' . (int) $k['tickets'] . '</td><td class="n">' . esc_html( $money( $k['tax'] ) ) . '</td><td class="n">' . esc_html( $money( $k['gross'] ) ) . '</td></tr>';
		}
		$h .= '</tbody></table>';
		$h .= '<h2>' . esc_html__( 'Nach Event', 'pass-captain' ) . '</h2><table><thead><tr><th>' . esc_html__( 'Event', 'pass-captain' ) . '</th><th class="n">' . esc_html__( 'Tickets', 'pass-captain' ) . '</th><th class="n">' . esc_html__( 'Brutto', 'pass-captain' ) . '</th><th class="n">' . esc_html__( 'Netto', 'pass-captain' ) . '</th><th class="n">' . esc_html__( 'Provision', 'pass-captain' ) . '</th><th class="n">' . esc_html__( 'Ticketgebühr', 'pass-captain' ) . '</th></tr></thead><tbody>';
		foreach ( (array) ( $t['events'] ?? array() ) as $ev ) {
			$h .= '<tr><td>' . esc_html( $ev['name'] ) . '</td><td class="n">' . (int) $ev['tickets'] . '</td><td class="n">' . esc_html( $money( $ev['gross'] ) ) . '</td><td class="n">' . esc_html( $money( $ev['net'] ) ) . '</td><td class="n">' . esc_html( $money( $ev['commission'] ) ) . '</td><td class="n">' . esc_html( $money( $ev['fee'] ) ) . '</td></tr>';
		}
		$h .= '</tbody></table>';
		$h .= '<h2>' . esc_html__( 'Ticketumsatz nach Steuersatz (Kundenverkauf)', 'pass-captain' ) . '</h2><table><thead><tr><th>' . esc_html__( 'USt-Satz', 'pass-captain' ) . '</th><th class="n">' . esc_html__( 'Netto', 'pass-captain' ) . '</th><th class="n">' . esc_html__( 'USt', 'pass-captain' ) . '</th><th class="n">' . esc_html__( 'Brutto', 'pass-captain' ) . '</th></tr></thead><tbody>';
		foreach ( (array) ( $t['rates'] ?? array() ) as $bp => $r ) {
			$h .= '<tr><td>' . esc_html( $pct( $bp ) ) . '</td><td class="n">' . esc_html( $money( $r['net'] ) ) . '</td><td class="n">' . esc_html( $money( $r['tax'] ) ) . '</td><td class="n">' . esc_html( $money( $r['gross'] ) ) . '</td></tr>';
		}
		$h .= '</tbody></table>';
		$h .= '<h2>' . esc_html__( 'Positionen', 'pass-captain' ) . '</h2><table><thead><tr><th>' . esc_html__( 'Datum', 'pass-captain' ) . '</th><th>' . esc_html__( 'Art', 'pass-captain' ) . '</th><th>' . esc_html__( 'Event', 'pass-captain' ) . '</th><th class="n">' . esc_html__( 'Bestellung', 'pass-captain' ) . '</th><th class="n">' . esc_html__( 'Tickets', 'pass-captain' ) . '</th><th class="n">' . esc_html__( 'USt-Satz', 'pass-captain' ) . '</th><th class="n">' . esc_html__( 'Brutto', 'pass-captain' ) . '</th><th class="n">' . esc_html__( 'Provision', 'pass-captain' ) . '</th><th class="n">' . esc_html__( 'Gebühr', 'pass-captain' ) . '</th></tr></thead><tbody>';
		foreach ( self::lines( $s->settlement_id ) as $l ) {
			$label = ( $kinds[ $l->kind ] ?? $l->kind ) . ( in_array( $l->kind, array( 'late_sale', 'correction' ), true ) ? ' ' . $l->origin_period : '' );
			$h .= '<tr><td>' . esc_html( \PassCaptain\Frontend\Format::local( $l->occurred_at, Scope::site_timezone(), 'date' ) ) . '</td><td>' . esc_html( $label ) . '</td><td>' . esc_html( $l->event_name ) . '</td><td class="n">' . (int) $l->order_id . '</td><td class="n">' . (int) $l->tickets . '</td><td class="n">' . esc_html( $pct( $l->tax_rate_bp ) ) . '</td><td class="n">' . esc_html( $money( $l->gross_minor ) ) . '</td><td class="n">' . esc_html( $money( $l->commission_minor ) ) . '</td><td class="n">' . esc_html( $money( $l->fee_minor ) ) . '</td></tr>';
		}
		$extra_links = 'draft' === $s->status ? '' : \PassCaptain\Api\Invoices::links_html( (int) $s->settlement_id, 'settlement', array( 'audience' => 'admin', 'location' => 'settlement_view', 'partner_id' => (int) $s->partner_id ) );
		$h .= '</tbody></table>' . ( '' !== $type ? '</section>' : '' ) . ( '' !== $extra_links ? '<p class="wpcap-invoice-extra">' . $extra_links . '</p>' : '' ) . \PassCaptain\Frontend\PrintButton::html( __( 'Drucken oder als PDF speichern', 'pass-captain' ) ) . '</body></html>';
		return $h;
	}

	/** A425: the buyers' service fee of the period, shown apart from the organizer's revenue ('' without fee). */
	public static function service_fee_note( array $t, $money ) {
		$fee = (array) ( $t['service_fee'] ?? array() );
		if ( ! (int) ( $fee['gross'] ?? 0 ) && ! (int) ( $fee['refunded'] ?? 0 ) ) { return ''; }
		$text = ! empty( $fee['to_partner'] )
			/* translators: 1: gross service fees of the sales, 2: service fees refunded */
			? __( 'Servicegebühren der Käufer: %1$s brutto, erstattet %2$s – an den Veranstalter weitergegeben und in den Beträgen oben enthalten.', 'pass-captain' )
			/* translators: 1: gross service fees of the sales, 2: service fees refunded */
			: __( 'Servicegebühren der Käufer: %1$s brutto, erstattet %2$s – Umsatz des Betreibers, nicht Teil dieser Abrechnung.', 'pass-captain' );
		return '<p class="wpcap-service-fee-note">' . esc_html( sprintf( $text, $money( (int) $fee['gross'] ), $money( (int) $fee['refunded'] ) ) ) . '</p>';
	}

	/**
	 * E18-3 (owner decision 07.12.2026): no-show fees of the organizer's events in the period, shown as their own
	 * line – no ticket revenue, no commission or ticket fee, not part of the amounts or the payout above ('' without fees).
	 */
	public static function noshow_fee_note( $s, $money ) {
		$fee = self::noshow_fees( $s );
		if ( ! $fee['gross'] && ! $fee['refunded'] ) { return ''; }
		/* translators: 1: number of payments, 2: gross no-show fees paid, 3: refunded, 4: after refunds */
		$text = _n( 'No-Show-Gebühren: %1$d Zahlung, %2$s brutto, erstattet %3$s, nach Erstattungen %4$s – nicht im Ticketumsatz, ohne Provision und Ticketgebühr, nicht in den Beträgen und im Auszahlungsbetrag dieser Abrechnung enthalten.', 'No-Show-Gebühren: %1$d Zahlungen, %2$s brutto, erstattet %3$s, nach Erstattungen %4$s – nicht im Ticketumsatz, ohne Provision und Ticketgebühr, nicht in den Beträgen und im Auszahlungsbetrag dieser Abrechnung enthalten.', $fee['orders'], 'pass-captain' );
		return '<p class="wpcap-noshow-fee-note">' . esc_html( sprintf( $text, $fee['orders'], $money( $fee['gross'] ), $money( $fee['refunded'] ), $money( $fee['revenue'] ) ) ) . '</p>';
	}

	private static function payout_row( $s, $money ) {
		$t = (array) json_decode( (string) ( $s->totals ?? '' ), true );
		$h = '';
		if ( isset( $t['balance'] ) ) {
			// Netting (statements from this version on): self-collected API sales and the carried balance.
			$row = static function ( $label, $minor ) use ( $money ) { return '<tr><td>' . esc_html( $label ) . '</td><td class="n">' . esc_html( $money( (int) $minor ) ) . '</td></tr>'; };
			if ( (int) $t['collected_self'] || (int) $t['carry_in'] ) {
				$h .= $row( __( 'Zwischensumme vor Verrechnung', 'pass-captain' ), (int) $t['payout_before_netting'] );
				if ( (int) $t['collected_self'] ) { $h .= $row( __( 'abzüglich von dir selbst vereinnahmte Ticketerlöse (eigene API-Verkäufe, nach Erstattungen)', 'pass-captain' ), -(int) $t['collected_self'] ); }
				if ( (int) $t['carry_in'] ) { $h .= $row( __( 'Saldovortrag aus der vorigen Abrechnung', 'pass-captain' ), (int) $t['carry_in'] ); }
			}
			$h .= '<tr><th>' . esc_html__( 'Auszahlungsbetrag an Veranstalter', 'pass-captain' ) . '</th><th class="n">' . esc_html( $money( (int) $t['payout'] ) ) . '</th></tr>';
			if ( (int) $t['carry_out'] < 0 ) { $h .= $row( __( 'Offener Saldo, wird mit der nächsten Abrechnung verrechnet', 'pass-captain' ), (int) $t['carry_out'] ); }
			if ( (int) $t['due_from_partner'] > 0 ) { $h .= '<tr><th>' . esc_html__( 'Forderung an Veranstalter (bitte überweisen)', 'pass-captain' ) . '</th><th class="n">' . esc_html( $money( (int) $t['due_from_partner'] ) ) . '</th></tr>'; }
			return $h;
		}
		$payout_label = (int) $s->payout_minor >= 0 ? __( 'Auszahlungsbetrag an Veranstalter', 'pass-captain' ) : __( 'Forderung an Veranstalter', 'pass-captain' );
		return '<tr><th>' . esc_html( $payout_label ) . '</th><th class="n">' . esc_html( $money( abs( (int) $s->payout_minor ) ) ) . '</th></tr>';
	}

	/** Part A of the own_name document: self-billing "Gutschrift" for the organizer's supply to the platform. */
	private static function html_self_billing( $s, array $t, array $seller, array $supplier, $money, $pct, $date ) {
		$sb = (array) ( $t['self_billing'] ?? array() );
		$number = 'draft' === $s->status ? __( '(Nummer wird beim Abschließen vergeben)', 'pass-captain' ) : (string) $s->self_billing_number;
		$h = '<section class="part"><h2>' . esc_html( sprintf( /* translators: %s: number */ __( 'Teil A – Gutschrift %s', 'pass-captain' ), $number ) ) . '</h2>';
		$h .= '<p>' . esc_html__( 'Abrechnung im Gutschriftsverfahren: Der Leistungsempfänger rechnet über die Leistung des Veranstalters ab (§ 14 Abs. 2 Satz 2 UStG; Österreich: § 11 Abs. 7 UStG). Der Veranstalter kann der Gutschrift widersprechen; sie verliert damit ihre Wirkung als Rechnung.', 'pass-captain' ) . '</p>';
		$h .= '<div class="cols"><div class="addr"><small>' . esc_html__( 'Leistender Unternehmer (Gutschriftsempfänger)', 'pass-captain' ) . '</small>' . "\n" . esc_html( implode( "\n", \PassCaptain\Invoices::seller_lines( $supplier ) ) ) . '</div>';
		$h .= '<div class="addr"><small>' . esc_html__( 'Leistungsempfänger (Gutschriftsaussteller)', 'pass-captain' ) . '</small>' . "\n" . esc_html( implode( "\n", \PassCaptain\Invoices::seller_lines( $seller ) ) ) . '</div></div>';
		$h .= '<p>' . esc_html( sprintf( /* translators: 1: period, 2: date */ __( 'Leistung: Durchführung der Veranstaltungen und Einräumung der Eintrittsberechtigungen laut Anlage (Leistungskommission, Verkauf durch die Plattform im eigenen Namen für Rechnung des Veranstalters). Leistungszeitraum: %1$s. Gutschriftsdatum: %2$s.', 'pass-captain' ), self::service_period_label( $s ), $date ) ) . '</p>';
		$h .= '<table><thead><tr><th>' . esc_html__( 'USt-Satz', 'pass-captain' ) . '</th><th class="n">' . esc_html__( 'Netto', 'pass-captain' ) . '</th><th class="n">' . esc_html__( 'USt', 'pass-captain' ) . '</th><th class="n">' . esc_html__( 'Brutto', 'pass-captain' ) . '</th></tr></thead><tbody>';
		$no_vat = ! empty( $sb['small_business'] ) || ! empty( $sb['reverse_charge'] );
		foreach ( (array) ( $sb['rates'] ?? array() ) as $bp => $r ) {
			$h .= '<tr><td>' . esc_html( $no_vat ? '—' : $pct( $bp ) ) . '</td><td class="n">' . esc_html( $money( $r['net'] ) ) . '</td><td class="n">' . esc_html( $money( $r['tax'] ) ) . '</td><td class="n">' . esc_html( $money( $r['gross'] ) ) . '</td></tr>';
		}
		$h .= '<tr><th>' . esc_html__( 'Gutschriftsbetrag', 'pass-captain' ) . '</th><th class="n">' . esc_html( $money( (int) ( $sb['net'] ?? 0 ) ) ) . '</th><th class="n">' . esc_html( $money( (int) ( $sb['tax'] ?? 0 ) ) ) . '</th><th class="n">' . esc_html( $money( (int) ( $sb['gross'] ?? 0 ) ) ) . '</th></tr></tbody></table>';
		$sb_note = (string) ( $supplier['small_business_note'] ?? SalesModel::default_small_business_note( (string) ( $supplier['country'] ?? '' ) ) );
		if ( ! empty( $sb['small_business'] ) ) {
			// D10: no built-in note outside DE/AT; an empty note prints nothing (never a foreign country's text).
			$h .= '' !== $sb_note ? '<p class="note">' . esc_html( $sb_note ) . '</p>' : '';
		} elseif ( ! empty( $sb['reverse_charge'] ) ) {
			$h .= '<p class="note">' . esc_html( SalesModel::reverse_charge_note() ) . '</p><p><small>' . esc_html__( 'Die Steuer schuldet der Leistungsempfänger (§ 13b UStG / Art. 196 MwStSystRL / § 19 Abs. 1 öUStG).', 'pass-captain' ) . '</small></p>';
		}
		return $h . '</section>';
	}

	/** Platform fee invoice (part B of the own_name document, or the whole "Provisionsrechnung" for agents). */
	private static function html_fee_invoice( $s, array $t, array $seller, array $supplier, $money, $pct, $heading ) {
		$terms = (array) ( $t['terms'] ?? array() );
		$rc = ! empty( $t['fee_reverse_charge'] );
		$h = '<section class="part">';
		if ( '' !== $heading ) {
			$number = 'draft' === $s->status ? __( '(Nummer wird beim Abschließen vergeben)', 'pass-captain' ) : (string) $s->document_number;
			$h .= '<h2>' . esc_html( $heading . ' ' . $number ) . '</h2>';
			$h .= '<div class="cols"><div class="addr"><small>' . esc_html__( 'Rechnungssteller', 'pass-captain' ) . '</small>' . "\n" . esc_html( implode( "\n", \PassCaptain\Invoices::seller_lines( $seller ) ) ) . '</div>';
			$h .= '<div class="addr"><small>' . esc_html__( 'Rechnungsempfänger', 'pass-captain' ) . '</small>' . "\n" . esc_html( implode( "\n", \PassCaptain\Invoices::seller_lines( $supplier ) ) ) . '</div></div>';
		} else {
			$h .= '<h2>' . esc_html__( 'Rechnung über Vermittlungsleistungen', 'pass-captain' ) . '</h2>';
		}
		$h .= '<p>' . esc_html( sprintf( /* translators: %s: period */ __( 'Leistung: Vermittlung und Abwicklung des Ticketverkaufs für die Veranstaltungen laut Anlage. Leistungszeitraum: %s.', 'pass-captain' ), self::service_period_label( $s ) ) ) . '</p><table><tbody>';
		$h .= '<tr><td>' . esc_html( sprintf( /* translators: 1: percent, 2: net revenue */ __( 'Provision %1$s auf Netto-Ticketumsatz %2$s', 'pass-captain' ), $pct( $terms['commission_bp'] ?? 0 ), $money( (int) $s->net_minor ) ) ) . '</td><td class="n">' . esc_html( $money( (int) $s->commission_minor ) ) . '</td></tr>';
		$h .= '<tr><td>' . esc_html( sprintf( /* translators: %s: fee per ticket */ __( 'Ticketgebühren (%s je Ticket)', 'pass-captain' ), $money( $terms['fee_per_ticket_minor'] ?? 0 ) ) ) . '</td><td class="n">' . esc_html( $money( (int) $s->fee_minor ) ) . '</td></tr>';
		$h .= '<tr><td>' . esc_html__( 'Nettobetrag', 'pass-captain' ) . '</td><td class="n">' . esc_html( $money( (int) $s->platform_fee_net_minor ) ) . '</td></tr>';
		$small = ! $rc && ! empty( $t['fee_small_business'] );
		$tax_label = $rc ? __( 'Umsatzsteuer (Reverse Charge)', 'pass-captain' ) : sprintf( /* translators: %s: percent */ __( 'Umsatzsteuer %s', 'pass-captain' ), $pct( $terms['fee_tax_rate_bp'] ?? 0 ) );
		if ( ! $small ) {
			$h .= '<tr><td>' . esc_html( $tax_label ) . '</td><td class="n">' . esc_html( $money( (int) $s->platform_fee_tax_minor ) ) . '</td></tr>';
		}
		$h .= '<tr><th>' . esc_html__( 'Rechnungsbetrag', 'pass-captain' ) . '</th><th class="n">' . esc_html( $money( (int) $s->platform_fee_gross_minor ) ) . '</th></tr></tbody></table>';
		if ( $rc ) {
			$h .= '<p class="note">' . esc_html( SalesModel::reverse_charge_note() ) . '</p><p><small>' . esc_html__( 'Die Steuer schuldet der Leistungsempfänger (§ 13b UStG / Art. 196 MwStSystRL / § 19 Abs. 1 öUStG).', 'pass-captain' ) . '</small></p>';
		} elseif ( $small ) {
			$h .= '<p class="note">' . esc_html( (string) ( $t['fee_small_business_note'] ?? '' ) ) . '</p>';
		}
		return $h . '</section>';
	}
}
