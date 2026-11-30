<?php
/**
 * Cancellation of a single occurrence linked to passes (`wpcap_occurrence_cancelled`).
 *
 * before_core() (priority 5, before OccurrenceCancellation at 10): a pass whose ANCHOR occurrence
 * is cancelled is moved to the earliest remaining scheduled linked occurrence, so the core neither
 * revokes nor refunds the pass tickets (the core acts on tickets of types anchored at the
 * cancelled occurrence). Without a remaining date – or with on_cancel = 'revoke' – the core
 * handles the pass like any ticket of the cancelled occurrence (revocation, optional auto refund).
 *
 * after_core() (step `wpcap_occurrence_cancellation_step` of the cancellation run, A428; idempotent:
 * refunds by key, mails through the run's message queue with one mail per order) for passes
 * linked to the cancelled occurrence:
 *  - on_cancel 'keep' (default): the pass stays valid for the other dates. Decision 30.11.2026: the
 *    allowance adjusts itself (Definitions::allowance(): M = dates not cancelled, N capped at M). With
 *    a configured partial refund per day, each paid order receives refund_per_day_minor × usable dates
 *    lost × pass tickets as an amount-only refund (Refunds::request_amount, idempotent per occurrence
 *    and pass type) – one date for an "all dates" pass, for "N of M" only when N had to be capped;
 *    holders get the cancellation mail with a pass note (remaining allowance, refund).
 *  - on_cancel 'revoke': the whole pass is revoked and every buyer gets the cancellation mail; with
 *    `auto_refund_cancelled` paid native orders are refunded for the pass tickets (Refunds::request,
 *    releases capacity in all occurrences). Otherwise the orders are recorded as "refund open"
 *    (audit pass_refund_open, summary mail to the site admin) and stay refundable.
 *
 * Capacity: a cancelled linked occurrence no longer counts pass units (Capacity skips it).
 *
 * @package PassCaptain
 */

namespace PassCaptain\Passes;

use PassCaptain\Audit;
use PassCaptain\OccurrenceCancellation;
use PassCaptain\Orders;
use PassCaptain\Settings;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * @internal Not part of the public add-on API (A402): may change in any release.
 */
final class Cancellation {
	/** Summaries of the last after_core() run per occurrence (request scope). */
	private static $summaries = array();

	public static function last_summary( $occurrence_id ) {
		return self::$summaries[ absint( $occurrence_id ) ] ?? array();
	}

	/**
	 * wpcap_occurrence_cancellation_preview: what cancelling the occurrence does to linked passes.
	 *
	 * @return array[] name, tickets, effect.
	 */
	public static function preview( $items, $occurrence_id ) {
		global $wpdb;
		foreach ( Definitions::pass_ids_for_occurrence( absint( $occurrence_id ) ) as $type_id ) {
			$config = Definitions::get( $type_id );
			$type = Definitions::type_row( $type_id );
			if ( ! $config || ! $type ) { continue; }
			$tickets = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wpcap_tickets WHERE ticket_type_id=%d AND status IN ('valid','checked_in') AND refunded=0", $type_id ) );
			if ( 'revoke' === $config->on_cancel ) {
				$effect = Settings::get( 'auto_refund_cancelled' ) ? __( 'der ganze Pass wird widerrufen und erstattet', 'pass-captain' ) : __( 'der ganze Pass wird widerrufen; Erstattung offen (manuell)', 'pass-captain' );
			} else {
				// Allowance after this date is gone (it is still scheduled while the preview is shown).
				$now = Definitions::allowance( $type_id );
				$m_after = max( 0, $now['m'] - 1 );
				$n_after = (int) $config->max_occurrences > 0 ? min( (int) $config->max_occurrences, $m_after ) : $m_after;
				$lost = max( 0, $now['n'] - $n_after );
				if ( (int) $config->refund_per_day_minor > 0 && $lost > 0 ) {
					/* translators: %s: amount per pass */
					$effect = sprintf( __( 'bleibt für die übrigen Termine gültig; Teilerstattung %s je Pass', 'pass-captain' ), \PassCaptain\Frontend\Format::money( (int) $config->refund_per_day_minor * $lost, (string) $type->currency ) );
				} else {
					$effect = __( 'bleibt für die übrigen Termine gültig, keine Erstattung', 'pass-captain' );
				}
				if ( (int) $config->max_occurrences > 0 && $n_after < $m_after ) {
					/* translators: 1: usable dates, 2: dates that still take place */
					$effect .= ' ' . sprintf( __( '(danach %1$d aus %2$d Terminen)', 'pass-captain' ), $n_after, $m_after );
				}
			}
			$items[] = array( 'name' => (string) $type->name, 'tickets' => $tickets, 'effect' => $effect );
		}
		return $items;
	}

	/** Priority 5: re-anchor passes sold on the cancelled occurrence. */
	public static function before_core( $occurrence_id ) {
		global $wpdb;
		$p = $wpdb->prefix;
		$occurrence_id = absint( $occurrence_id );
		$pass_ids = Definitions::all_ids();
		if ( ! $pass_ids ) { return; }
		$anchored = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ticket_type_id FROM {$p}wpcap_ticket_types WHERE occurrence_id=%d AND ticket_type_id IN (" . implode( ',', $pass_ids ) . ')', $occurrence_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list.
		foreach ( $anchored as $type_id ) {
			$config = Definitions::get( $type_id );
			if ( ! $config || 'keep' !== $config->on_cancel ) { continue; }
			$next = 0;
			foreach ( Definitions::linked_occurrences( $type_id ) as $occ ) {
				if ( (int) $occ->occurrence_id !== $occurrence_id && 'scheduled' === $occ->status && 'cancelled' !== $occ->event_status ) {
					$next = (int) $occ->occurrence_id;
					break;
				}
			}
			if ( ! $next ) { continue; }
			// Core API: moves the type's sold/held units between the occurrence counters as well.
			\PassCaptain\CapacityCounters::move_type( $type_id, $occurrence_id, $next );
			Audit::record( 'pass_reanchored', 'occurrence', $occurrence_id, array( 'ticket_type_id' => $type_id, 'new_occurrence_id' => $next ) );
		}
		Definitions::flush();
	}

	/**
	 * VAT inside a pass day refund at the pass line's own rate (the order may mix rates, e.g. pass
	 * and merchandise or another tax class) – not the order average.
	 */
	public static function pass_tax( $order_id, $type_id, $amount_minor ) {
		global $wpdb;
		$line = $wpdb->get_row( $wpdb->prepare( "SELECT COALESCE(SUM(line_total_minor),0) AS gross, COALESCE(SUM(tax_minor),0) AS tax FROM {$wpdb->prefix}wpcap_order_items WHERE order_id=%d AND ticket_type_id=%d", absint( $order_id ), absint( $type_id ) ) );
		if ( ! $line || (int) $line->gross <= 0 ) { return 0; }
		return min( absint( $amount_minor ), (int) round( absint( $amount_minor ) * (int) $line->tax / (int) $line->gross ) );
	}

	/** Run step: keep/refund per day or revoke passes linked to the cancelled occurrence. */
	public static function after_core( $occurrence_id, $run_id = 0 ) {
		global $wpdb;
		$p = $wpdb->prefix;
		$occurrence_id = absint( $occurrence_id );
		$summary = array( 'passes' => 0, 'kept' => 0, 'day_refunds' => 0, 'refund_errors' => 0, 'revoked' => 0, 'notified' => 0, 'refunds_open' => 0 );
		$occ = $wpdb->get_row( $wpdb->prepare( "SELECT o.*,e.name AS event_name FROM {$p}wpcap_occurrences o INNER JOIN {$p}wpcap_events e ON e.event_id=o.event_id WHERE o.occurrence_id=%d", $occurrence_id ) );
		if ( ! $occ ) { return $summary; }
		foreach ( Definitions::pass_ids_for_occurrence( $occurrence_id ) as $type_id ) {
			$config = Definitions::get( $type_id );
			$type = Definitions::type_row( $type_id );
			// Still anchored here: the core already handled (revoked/refunded) the pass tickets.
			if ( ! $config || ! $type || (int) $type->occurrence_id === $occurrence_id ) { continue; }
			++$summary['passes'];
			$orders = $wpdb->get_results( $wpdb->prepare( "SELECT t.order_id,ord.payment_provider,ord.customer_email,ord.locale,COUNT(*) AS n FROM {$p}wpcap_tickets t INNER JOIN {$p}wpcap_orders ord ON ord.order_id=t.order_id WHERE t.ticket_type_id=%d AND t.refunded=0 AND t.status IN ('valid','checked_in') AND ord.payment_status='paid' GROUP BY t.order_id,ord.payment_provider,ord.customer_email,ord.locale ORDER BY t.order_id", $type_id ) );
			if ( 'revoke' === $config->on_cancel ) {
				$summary = self::revoke_pass( $type_id, $orders, $occurrence_id, $summary, $run_id );
				continue;
			}
			++$summary['kept'];
			// Decision 30.11.2026: the cancelled date no longer counts (M - 1); N is capped at the dates
			// that remain. A day refund only applies to usable dates actually lost: one per cancelled
			// date for an "all dates" pass, for "N of M" only when N had to be capped.
			$before = Definitions::allowance( $type_id, 1 );
			$after = Definitions::allowance( $type_id );
			$lost = max( 0, $before['n'] - $after['n'] );
			if ( $before['limited'] || (int) $config->max_occurrences > 0 ) {
				Audit::record( 'pass_allowance_adjusted', 'occurrence', $occurrence_id, array( 'ticket_type_id' => $type_id, 'before' => array( $before['n'], $before['m'] ), 'after' => array( $after['n'], $after['m'] ) ) );
			}
			$per_day = (int) $config->refund_per_day_minor * $lost;
			foreach ( (array) $orders as $row ) {
				if ( $per_day > 0 ) {
					$job = array(
						'mode' => 'amount',
						'order_id' => (int) $row->order_id,
						'occurrence_id' => $occurrence_id,
						'amount_minor' => $per_day * (int) $row->n,
						'tax_minor' => self::pass_tax( (int) $row->order_id, $type_id, $per_day * (int) $row->n ),
						/* translators: 1: pass name, 2: event name, 3: date */
						'reason' => sprintf( __( 'Pass „%1$s“: Termin %2$s am %3$s abgesagt', 'pass-captain' ), $type->name, $occ->event_name, Display::date( $occ->starts_at, $occ->timezone ) ),
						'key' => 'pass-day-' . $occurrence_id . '-' . $type_id,
					);
					$result = 'woocommerce' === $row->payment_provider
						? new \WP_Error( 'wpcap_refund_woocommerce', 'woocommerce' )
						: OccurrenceCancellation::request_refund( $job );
					if ( is_wp_error( $result ) || ! in_array( $result['status'] ?? '', array( 'completed', 'pending_approval' ), true ) ) {
						++$summary['refund_errors'];
						$error = is_wp_error( $result ) ? $result->get_error_code() : ( $result['status'] ?? '' );
						Audit::record( 'pass_day_refund_pending', 'order', (int) $row->order_id, array( 'occurrence_id' => $occurrence_id, 'ticket_type_id' => $type_id, 'error' => $error ) );
						// A354: a failed native refund is retried in the background (idempotent refund key).
						if ( 'woocommerce' !== $row->payment_provider && 'retry' === OccurrenceCancellation::refund_outcome( $result ) ) { OccurrenceCancellation::schedule_refund_retry( $job, $error ); }
						/** A partial pass refund could not be executed here (e.g. WooCommerce order: refund there). */
						do_action( 'wpcap_pass_day_refund_failed', (int) $row->order_id, $type_id, $occurrence_id, $per_day * (int) $row->n );
					} else {
						++$summary['day_refunds'];
					}
				}
				$summary['notified'] += self::notify( $row, $occ, $type, $per_day * (int) $row->n, $run_id, $after );
			}
		}
		if ( $summary['passes'] ) { Audit::record( 'pass_occurrence_cancelled', 'occurrence', $occurrence_id, $summary ); }
		Definitions::flush();
		self::$summaries[ $occurrence_id ] = $summary;
		return $summary;
	}

	/**
	 * on_cancel 'revoke': the pass becomes invalid. Paid native orders are refunded automatically
	 * with `auto_refund_cancelled`; otherwise (and for WooCommerce or failed refunds) the order is
	 * recorded as "refund open" (audit + one summary mail to the site admin) and the revoked pass
	 * tickets stay refundable (filter refundable_tickets()). Every buyer gets the cancellation mail.
	 */
	private static function revoke_pass( $type_id, $orders, $occurrence_id, array $summary, $run_id = 0 ) {
		global $wpdb;
		$auto = (bool) Settings::get( 'auto_refund_cancelled' );
		$type = Definitions::type_row( $type_id );
		$occ = $wpdb->get_row( $wpdb->prepare( "SELECT o.*,e.name AS event_name FROM {$wpdb->prefix}wpcap_occurrences o INNER JOIN {$wpdb->prefix}wpcap_events e ON e.event_id=o.event_id WHERE o.occurrence_id=%d", absint( $occurrence_id ) ) );
		$open = array();
		foreach ( (array) $orders as $row ) {
			$refunded = false;
			if ( $auto && 'woocommerce' !== $row->payment_provider ) {
				// A436: ticket ids per order (GROUP_CONCAT would be cut at group_concat_max_len).
				$ticket_ids = array_map( 'absint', $wpdb->get_col( $wpdb->prepare( "SELECT ticket_id FROM {$wpdb->prefix}wpcap_tickets WHERE order_id=%d AND ticket_type_id=%d AND refunded=0 AND status IN ('valid','checked_in') ORDER BY ticket_id", (int) $row->order_id, $type_id ) ) );
				$job = array( 'mode' => 'tickets', 'order_id' => (int) $row->order_id, 'occurrence_id' => absint( $occurrence_id ), 'ticket_ids' => $ticket_ids, 'reason' => __( 'Pass: Termin abgesagt', 'pass-captain' ), 'key' => 'pass-cancelled-' . $occurrence_id . '-' . $type_id );
				// A354: system refund, also for passes already used for admission on another day.
				$result = OccurrenceCancellation::request_refund( $job );
				if ( is_wp_error( $result ) || ! in_array( $result['status'] ?? '', array( 'completed', 'pending_approval' ), true ) ) {
					++$summary['refund_errors'];
					if ( 'retry' === OccurrenceCancellation::refund_outcome( $result ) ) { OccurrenceCancellation::schedule_refund_retry( $job, is_wp_error( $result ) ? $result->get_error_code() : (string) ( $result['status'] ?? '' ) ); }
				} else {
					$refunded = true;
				}
			}
			if ( 'woocommerce' === $row->payment_provider ) {
				do_action( 'wpcap_occurrence_cancelled_woocommerce_order', (int) $row->order_id, absint( $occurrence_id ) );
			}
			if ( ! $refunded ) {
				$open[] = (int) $row->order_id;
				Audit::record( 'pass_refund_open', 'order', (int) $row->order_id, array( 'occurrence_id' => absint( $occurrence_id ), 'ticket_type_id' => absint( $type_id ), 'tickets' => (int) $row->n ) );
			}
		}
		$revoked = Orders::revoke_ids( $wpdb->get_col( $wpdb->prepare( "SELECT ticket_id FROM {$wpdb->prefix}wpcap_tickets WHERE ticket_type_id=%d AND status='valid'", $type_id ) ) );
		Orders::fire_revoked( $revoked, 'occurrence_cancelled' );
		$summary['revoked'] += count( $revoked );
		if ( $type && $occ ) {
			foreach ( (array) $orders as $row ) {
				$summary['notified'] += self::notify_revoked( $row, $occ, $type, $auto && ! in_array( (int) $row->order_id, $open, true ), $run_id );
			}
		}
		$summary['refunds_open'] = ( $summary['refunds_open'] ?? 0 ) + count( $open );
		if ( $open && $type && $occ ) {
			\PassCaptain\Alerts::raise(
				'pass_refunds_open',
				__( 'Pass Captain: Erstattungen für abgesagte Pässe offen', 'pass-captain' ),
				/* translators: 1: pass name, 2: event name, 3: date, 4: number of orders, 5: order ids */
				sprintf( __( 'Der Pass „%1$s“ wurde wegen der Absage von %2$s am %3$s widerrufen. Für %4$d bezahlte Bestellungen ist noch keine Erstattung erfolgt (Bestellungen: %5$s). Die widerrufenen Pässe bleiben in der Bestellansicht erstattbar.', 'pass-captain' ), $type->name, $occ->event_name, Display::date( $occ->starts_at, $occ->timezone ), count( $open ), implode( ', ', array_map( static function ( $id ) { $o = Orders::get( $id ); return $o ? $o->public_id : (string) $id; }, $open ) ) )
			);
		}
		return $summary;
	}

	/**
	 * Filter wpcap_refundable_tickets: revoked, unrefunded pass tickets of a pass with on_cancel
	 * 'revoke' and a cancelled linked occurrence stay refundable (the core only covers tickets of a
	 * cancelled anchor occurrence).
	 */
	/**
	 * A526: proposal for a prorated refund of a pass ticket after partial use – value × dates not used ÷ all
	 * linked dates (an admission at a date counts it as used). null for tickets that are no pass or when the
	 * pass has no dates.
	 *
	 * @param int $ticket_id   Ticket.
	 * @param int $value_minor Refundable value of the ticket (minor units).
	 * @return array{total:int,used:int,suggested_minor:int}|null
	 */
	public static function prorated( $ticket_id, $value_minor ) {
		global $wpdb;
		$type_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT ticket_type_id FROM %i WHERE ticket_id=%d', $wpdb->prefix . 'wpcap_tickets', absint( $ticket_id ) ) );
		if ( ! $type_id || ! Definitions::is_pass( $type_id ) ) { return null; }
		$dates = Definitions::occurrence_ids( $type_id );
		$total = count( $dates );
		if ( ! $total ) { return null; }
		$used = min( $total, Admission::used_occurrences( (int) $ticket_id, $dates ) );
		return array( 'total' => $total, 'used' => $used, 'suggested_minor' => intdiv( max( 0, (int) $value_minor ) * ( $total - $used ), $total ) );
	}

	public static function refundable_tickets( $rows, $order_id ) {
		global $wpdb;
		$pass_ids = Definitions::all_ids();
		if ( ! $pass_ids ) { return $rows; }
		$known = array();
		foreach ( (array) $rows as $row ) { $known[ (int) $row->ticket_id ] = true; }
		$revoked = $wpdb->get_results( $wpdb->prepare( "SELECT ticket_id,ticket_type_id FROM {$wpdb->prefix}wpcap_tickets WHERE order_id=%d AND refunded=0 AND status='revoked' AND ticket_type_id IN (" . implode( ',', array_map( 'intval', $pass_ids ) ) . ') ORDER BY ticket_id', absint( $order_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integer list.
		foreach ( (array) $revoked as $ticket ) {
			if ( isset( $known[ (int) $ticket->ticket_id ] ) ) { continue; }
			$config = Definitions::get( (int) $ticket->ticket_type_id );
			if ( ! $config || 'revoke' !== $config->on_cancel ) { continue; }
			foreach ( Definitions::linked_occurrences( (int) $ticket->ticket_type_id ) as $occ ) {
				if ( 'cancelled' === $occ->status || 'cancelled' === $occ->event_status ) { $rows[] = $ticket; break; }
			}
		}
		return $rows;
	}

	/**
	 * wpcap_bulk_mail: builds the queued pass mails (pass_kept, pass_revoked) when they are sent.
	 *
	 * @return array|null type, vars.
	 */
	public static function mail_spec( $spec, $payload ) {
		global $wpdb;
		$kind = (string) ( $payload['mail'] ?? '' );
		if ( null !== $spec || ! in_array( $kind, array( 'pass_kept', 'pass_revoked' ), true ) ) { return $spec; }
		$occ = $wpdb->get_row( $wpdb->prepare( "SELECT o.*,e.name AS event_name FROM {$wpdb->prefix}wpcap_occurrences o INNER JOIN {$wpdb->prefix}wpcap_events e ON e.event_id=o.event_id WHERE o.occurrence_id=%d", absint( $payload['occurrence_id'] ?? 0 ) ) );
		$type = Definitions::type_row( absint( $payload['type_id'] ?? 0 ) );
		if ( ! $occ || ! $type ) { return null; }
		$allowance = isset( $payload['allowance_n'], $payload['allowance_m'] ) ? array( 'n' => absint( $payload['allowance_n'] ), 'm' => absint( $payload['allowance_m'] ), 'limited' => absint( $payload['allowance_n'] ) < absint( $payload['allowance_m'] ) ) : null;
		$vars = 'pass_kept' === $kind ? self::kept_vars( $occ, $type, absint( $payload['refund_minor'] ?? 0 ), $allowance ) : self::revoked_vars( $occ, $type, ! empty( $payload['refunded'] ) );
		return array( 'type' => 'occurrence_cancelled', 'vars' => $vars );
	}

	/** Sends a pass mail now, or queues it in the cancellation run (one per order). @return int 1 when sent/queued. */
	private static function deliver( $row, $occ, $type, array $spec, array $vars, $run_id ) {
		if ( ! is_email( $row->customer_email ) ) { return 0; }
		if ( $run_id ) {
			$spec += array( 'occurrence_id' => (int) $occ->occurrence_id, 'type_id' => (int) $type->ticket_type_id );
			return \PassCaptain\BulkRuns::queue_mail( (int) $run_id, (string) $row->customer_email, (string) $row->locale, $spec, 'pass|' . (int) $occ->occurrence_id . '|' . (int) $type->ticket_type_id . '|' . (int) $row->order_id ) ? 1 : 0;
		}
		return \PassCaptain\Mail\Mailer::send( 'occurrence_cancelled', $row->customer_email, $vars, array(), (string) $row->locale ) ? 1 : 0;
	}

	/** Cancellation mail for a revoked pass. @return int 1 when sent/queued. */
	private static function notify_revoked( $row, $occ, $type, $refunded, $run_id = 0 ) {
		return self::deliver( $row, $occ, $type, array( 'mail' => 'pass_revoked', 'refunded' => $refunded ? 1 : 0 ), self::revoked_vars( $occ, $type, $refunded ), $run_id );
	}

	private static function revoked_vars( $occ, $type, $refunded ) {
		$tz = \PassCaptain\Admission\Engine::timezone( $occ->timezone );
		$vars = array(
			'event_name' => (string) $occ->event_name,
			'event_date' => \PassCaptain\Frontend\Format::local( $occ->starts_at, $tz ),
			'event_location' => (string) $occ->location,
			'timezone' => (string) $occ->timezone,
			'refund_note' => static function () use ( $type, $refunded ) {
				/* translators: %s: pass name */
				$note = sprintf( __( 'Dein Pass „%s“ ist deshalb nicht mehr gültig.', 'pass-captain' ), $type->name );
				return $note . ' ' . ( $refunded ? __( 'Der Ticketpreis wird automatisch erstattet.', 'pass-captain' ) : __( 'Der Veranstalter informiert dich über Erstattung oder Ersatztermin.', 'pass-captain' ) );
			},
		);
		return $vars;
	}

	/** Cancellation mail to the buyer of a pass that stays valid. @return int 1 when sent/queued. */
	private static function notify( $row, $occ, $type, $refund_minor, $run_id = 0, $allowance = null ) {
		$spec = array( 'mail' => 'pass_kept', 'refund_minor' => (int) $refund_minor );
		if ( is_array( $allowance ) ) { $spec += array( 'allowance_n' => (int) $allowance['n'], 'allowance_m' => (int) $allowance['m'] ); }
		return self::deliver( $row, $occ, $type, $spec, self::kept_vars( $occ, $type, $refund_minor, $allowance ), $run_id );
	}

	/**
	 * Pass-specific text of the cancellation mail of a pass that stays valid: remaining allowance
	 * ("N aus M" after the cancellation) and the partial refund.
	 *
	 * @param array|null $allowance Definitions::allowance() after the cancellation (null = not shown).
	 */
	public static function kept_note( $type, $refund_minor, $allowance = null ) {
		/* translators: %s: pass name */
		$note = sprintf( __( 'Dein Pass „%s“ bleibt für die übrigen Termine gültig.', 'pass-captain' ), $type->name );
		if ( is_array( $allowance ) && ! empty( $allowance['limited'] ) ) {
			/* translators: 1: usable dates, 2: dates that still take place */
			$note .= ' ' . sprintf( __( 'Du kannst ihn jetzt an %1$d von %2$d Terminen nutzen; der abgesagte Termin zählt nicht mehr mit.', 'pass-captain' ), (int) $allowance['n'], (int) $allowance['m'] );
		} elseif ( is_array( $allowance ) && (int) $allowance['m'] > 0 ) {
			/* translators: %d: dates that still take place */
			$note .= ' ' . sprintf( _n( 'Er gilt jetzt für den verbleibenden %d Termin.', 'Er gilt jetzt für alle %d verbleibenden Termine.', (int) $allowance['m'], 'pass-captain' ), (int) $allowance['m'] );
		}
		if ( $refund_minor > 0 ) {
			/* translators: %s: amount */
			$note .= ' ' . sprintf( __( 'Für den abgesagten Termin erstatten wir dir %s.', 'pass-captain' ), \PassCaptain\Frontend\Format::money( $refund_minor, (string) $type->currency ) );
		}
		return $note;
	}

	private static function kept_vars( $occ, $type, $refund_minor, $allowance = null ) {
		$tz = \PassCaptain\Admission\Engine::timezone( $occ->timezone );
		$vars = array(
			'event_name' => (string) $occ->event_name,
			'event_date' => \PassCaptain\Frontend\Format::local( $occ->starts_at, $tz ),
			'event_location' => (string) $occ->location,
			'timezone' => (string) $occ->timezone,
			'refund_note' => static function () use ( $type, $refund_minor, $allowance ) {
				return self::kept_note( $type, $refund_minor, $allowance );
			},
		);
		return $vars;
	}
}
