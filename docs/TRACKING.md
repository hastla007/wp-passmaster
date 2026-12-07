# Conversion-Messung ohne Tracker

Pass Captain lädt **keinen** Tracker und setzt keine Cookies für Marketing. Der eigene Checkout löst
stattdessen datensparsame JavaScript-Ereignisse aus (`assets/tracking.js`, wird mit der Eventliste und der
Eventseite geladen). Die Website entscheidet – nach Einwilligung, wo nötig –, ob sie diese Ereignisse an
ein Analysewerkzeug weitergibt.

## Ereignis `wpcap:track`

Auf `document`, `event.detail`:

| Feld | Inhalt |
|---|---|
| `event` | `view_item` (Ticketauswahl angezeigt), `add_to_cart` / `remove_from_cart` (Menge geändert, Differenz), `begin_checkout` (Bestellung wird abgesendet), `purchase` (Bestellung ohne Weiterleitung abgeschlossen) |
| `currency` | ISO-Währung der Ticketart |
| `value` | Summe in Währungseinheiten (bei `purchase` der Bestellbetrag nach Rabatt), umgerechnet mit den Nachkommastellen der Währung nach ISO 4217 (EUR 2, JPY 0, KWD 3; wie `PassCaptain\Money`), nie fest durch 100 |
| `items` | `[{ item_id (Ticketart-ID), item_name, price, quantity }]` |
| `transaction_id` | nur `purchase`: kurze Bestellnummer (`3F2A-9C1E`), nicht die Bestell-ID des Portallinks |

Keine E-Mail-Adressen, Namen, Teilnehmerdaten oder Zugangstokens.

**Zahlungen mit Weiterleitung (Stripe, PayPal, Mollie):** Der Checkout löst `begin_checkout` aus; `purchase`
kommt von der Rückkehrseite. Kommt die Käuferin mit dem Zustand „Erfolg“ (`?wpcap_payment=success`) und
dem Schlüssel der Rückkehradresse zurück, trägt der Zahlungshinweis die Daten des Kaufs im Attribut
`data-wpcap-purchase` (kurze Bestellnummer, Währung, Gesamtbetrag und Ticketpositionen in kleinsten
Einheiten; ein Paket als eine Position mit Paketpreis, Servicegebühren nur im Gesamtbetrag) und
`assets/tracking.js` löst daraus `purchase` aus – je Bestellung einmal pro Browsersitzung
(`sessionStorage`), ein Neuladen zählt den Kauf also nicht doppelt. Nicht bei abgebrochener,
fehlgeschlagener oder noch ausstehender Zahlung, nicht für stornierte, abgelaufene oder erstattete
Bestellungen und nicht für WooCommerce-Bestellungen (dort misst der Shop selbst). Ohne
`sessionStorage` (blockiert) wird je Seitenaufruf gezählt.

Beispiel (Weitergabe an einen vorhandenen Tag-Manager, erst nach Einwilligung):

```js
document.addEventListener('wpcap:track', function (e) {
	if (!window.dataLayer || !window.myConsent || !window.myConsent.statistics) return;
	window.dataLayer.push({ event: e.detail.event, ecommerce: { currency: e.detail.currency, value: e.detail.value, items: e.detail.items, transaction_id: e.detail.transaction_id } });
});
```

## Herkunft (UTM/Referrer) an der Bestellung

`utm_source`, `utm_medium` und `utm_campaign` der Einstiegsseite sowie der Host der verweisenden Seite
werden für die Browsersitzung gemerkt (`sessionStorage`) und mit der Bestellung gesendet. Der Server
speichert nur diese vier Schlüssel, reduziert auf `a–z 0–9 _ . -` und 64 Zeichen, als
`source=…;medium=…;campaign=…;ref=…` in `orders.attribution` (nur öffentlicher Checkout, nicht Kasse oder
Adapter), zeigt sie in der Bestelldetailansicht („Herkunft“) und löscht sie nach 90 Tagen
(`Privacy\Retention`, Schritt `attribution`, Filter `wpcap_privacy_retention_days`).

Ein Einbettungs-Widget (iFrame mit Höhenanpassung) ist nicht Teil des Kerns.
