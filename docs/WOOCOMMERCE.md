# WooCommerce-Adapter

Der Adapter ist optional und wird nur geladen, wenn WooCommerce aktiv ist. Er nutzt ausschließlich die CRUD-APIs von WooCommerce (`wc_get_order()`, Bestell-/Produktmetadaten) und ist mit HPOS und dem klassischen Bestellspeicher sowie mit Cart/Checkout Blocks kompatibel deklariert. Den neuen Produkt-Block-Editor (`product_block_editor`) deklariert er als inkompatibel: Das Feld **Pass Captain Ticketkategorie** ist ein klassisches Produktdatenfeld. Pass Captain greift nie direkt auf WooCommerce-Tabellen zu.

## Einrichtung

1. In Pass Captain Event, Termin und Ticketkategorie mit Kontingent anlegen.
2. In WooCommerce ein (virtuelles) Produkt anlegen und im Tab „Allgemein“ unter **Pass Captain Ticketkategorie** die Kategorie wählen. Bei variablen Produkten erben Varianten die Kategorie des Elternprodukts.
   **Berechtigung:** Verknüpfen, Ändern und Entfernen dürfen nur Administratoren (`manage_options`) und Personen mit `wpcap_manage_events` für das Event der Ticketkategorie (Eventzuweisung, `Access::can_access_event`). Shop-Manager ohne Eventzuweisung sehen in der Auswahl nur Kategorien ihrer Events (ohne Zuweisung: keine). Ist ein Produkt mit einer Kategorie eines fremden Events verknüpft, wird sie schreibgeschützt angezeigt; ein unzulässiger Wert wird nicht gespeichert (Fehlerhinweis im Produkt-Editor, die übrigen Produktdaten werden gespeichert). Dieselbe Regel gilt für andere Speicherwege angemeldeter Nutzer (WooCommerce-REST-API, Schnellbearbeitung, CSV-Import): Der gespeicherte Wert bleibt, Audit `woocommerce_product_link_refused`. Speichern ohne angemeldeten Nutzer (Cron, WP-CLI) ist nicht eingeschränkt.
3. Den Preis in WooCommerce pflegen – oder unter **WooCommerce → Einstellungen → Produkte → Pass Captain** „Pass-Captain-Preise (z. B. Serien-Preisstufen) im WooCommerce-Warenkorb verwenden“ aktivieren (siehe unten). Kontingent, Verkaufsfenster und Höchstmenge je Bestellung kommen aus Pass Captain. Die WooCommerce-Lagerverwaltung für Ticketprodukte nicht zusätzlich aktivieren, damit es nur eine Quelle für das Kontingent gibt.

## Ablauf

| WooCommerce | Pass Captain |
|---|---|
| In den Warenkorb / Menge ändern / Kasse | Prüfung von Verkaufsstatus, Verkaufsfenster, Höchstmenge, Restkontingent und – bei Saalplänen – freien passenden Plätzen (nicht sperrend). Im Warenkorb-Block (Store API) wird die Höchstmenge der Mengenauswahl begrenzt und `update-item` über dem Kontingent abgelehnt. Höchstmenge = Minimum aus „Höchstmenge je Bestellung“ der Ticketart und der Einstellung „Höchstmenge je Bestellposition“ (`max_line_quantity`, SET-PC-P2-02). Eine bezahlte Bestellung ohne vorherige Reservierung (z. B. im Admin angelegt) mit zu hoher Menge bekommt keine Tickets, aber eine Bestellnotiz mit der Grenze und einen Eintrag im Fehlerprotokoll (`woocommerce_paid_without_tickets`) |
| Bestellung angelegt, vor der Zahlung (`woocommerce_checkout_order_processed`, `woocommerce_store_api_checkout_order_processed`) | Bestellung mit Reservierung anlegen (atomar, mit Zeilensperren). Kein Kontingent → Checkout bricht vor der Zahlung ab |
| Erneuter Checkout derselben offenen Bestellung | vorherige unbezahlte Reservierung wird storniert, neue angelegt |
| `processing` / `completed` / `payment_complete` | Reservierung umwandeln, je Einheit genau ein Ticket ausstellen, Tickets und persönlichen Bestelllink mailen |
| `processing` bei Nachnahme (`cod`) | noch keine Tickets; Reservierung auf 14 Tage verlängern (Filter `wpcap_woocommerce_deferred_hold_minutes`). Ausgestellt wird erst bei `completed`. Liste der Zahlarten: Filter `wpcap_woocommerce_issue_on_completed_gateways` (Standard `array( 'cod' )`) |
| Zahlung nach Ablauf der Reservierung | Termin-/Eventstatus, Terminende, Kontingent, Rabattcode-Limit und Käuferlimit erneut prüfen (siehe STATE-MACHINES.md, „Späte Zahlung“); schlägt das fehl, wird die Bestellung `needs_review` / `paid_unallocated`, es werden keine Tickets ausgestellt und der Admin wird per E-Mail informiert (keine automatische Erstattung, die läuft in WooCommerce) |
| `on-hold` (z. B. Überweisung) | Reservierung auf 3 Tage verlängern (Filter `wpcap_woocommerce_on_hold_minutes`) |
| `cancelled` | Reservierung freigeben, gültige Tickets widerrufen. Kommt später doch eine Zahlung, wird neu reserviert |
| `failed` | wie `cancelled`, aber nur solange die Bestellung unbezahlt ist; ein späteres `failed` nach der Zahlung lässt die Tickets gültig (Bestellnotiz) |
| Erstattung (`woocommerce_order_refunded`) | je WooCommerce-Erstattung genau einmal: Erstattung im Pass-Captain-Erstattungsjournal buchen (Zeile in `wpcap_refunds`, erstatteter Betrag der Bestellung, Tickets als erstattet markiert und – sofern gültig – widerrufen, Kontingent frei, Gutschrift, `wpcap_refund_completed`). Mengen wählen die Tickets (gültige zuerst, eingecheckte nur wenn erlaubt), der Betrag ist der Brutto-Erstattungsbetrag der Ticketpositionen; reine Betragserstattungen werden anteilig den Tickets zugerechnet. Aufgeteilte Bestellungen: je Rechnungssteller, siehe „Mehrere Rechnungssteller im Warenkorb“. Benötigt `Refunds::record_external()` im Kern; ohne diese Methode werden wie bisher nur die erstatteten Tickets widerrufen |
| Unbezahlte Bestellung in den Papierkorb / endgültig gelöscht (`woocommerce_trash_order`, `woocommerce_before_delete_order`; im klassischen Speicher zusätzlich `wp_trash_post`/`before_delete_post` für `shop_order`) | Reservierung freigeben (`Orders::cancel_order(…, only_unpaid)`), Kontingent frei |
| Unbezahlte Bestellung aus dem Papierkorb wiederhergestellt (`woocommerce_untrash_order`, `untrashed_post`) | erneut reservieren (Status `pending`/`on-hold`/`checkout-draft`); reicht das Kontingent nicht mehr, Bestellnotiz |
| Bezahlte Bestellung in den Papierkorb / gelöscht | Tickets bleiben gültig (Löschen ist keine Erstattung); Audit-Eintrag `woocommerce_paid_order_removed`, beim Papierkorb zusätzlich eine Bestellnotiz. Für einen Widerruf erstatten oder stornieren |
| `refunded` | war die Bestellung nie bezahlt, wird sie nur storniert (keine Erstattung gebucht). Sonst: offene WooCommerce-Erstattungen zuerst buchen (WooCommerce setzt den Status vor `woocommerce_order_refunded`), dann alle noch gültigen Tickets widerrufen, Kontingent freigeben |

> **Achtung – Kauf auf Rechnung und andere „Zahlung später“-Zahlarten (A654).** Pass Captain stellt die Tickets aus, sobald WooCommerce eine Bestellung als bezahlt meldet – also bei `processing`. Viele Rechnungs- bzw. „Zahlung später“-Plugins (z. B. „Kauf auf Rechnung“ von German Market oder Germanized, eigene Rechnungs-Gateways) setzen eine Bestellung **sofort** auf `processing`, obwohl das Geld erst Tage später eingeht. Ohne weitere Einstellung gehen die Tickets dann **vor dem Geldeingang** an die Käuferin – wird die Rechnung nie bezahlt, sind sie trotzdem gültig. Nur Nachnahme (`cod`) ist voreingestellt ausgenommen. Für jede solche Zahlart deren Gateway-ID (WooCommerce → Einstellungen → Zahlungen, Spalte „ID“ bzw. Feld `payment_method` der Bestellung) in den Filter aufnehmen; die Tickets werden dann erst bei `completed` ausgestellt (bis dahin wird die Reservierung auf 14 Tage verlängert):
>
> ```php
> add_filter( 'wpcap_woocommerce_issue_on_completed_gateways', static function ( $gateways ) {
> 	$gateways[] = 'german_market_purchase_on_account'; // German Market „Kauf auf Rechnung“
> 	$gateways[] = 'invoice';                           // Germanized „Rechnung“
> 	return $gateways;
> } );
> ```
>
> Die Bestellung nach Geldeingang auf „Abgeschlossen“ setzen. Zahlarten, bei denen der Anbieter das Geld garantiert (z. B. Klarna, PayPal „Später bezahlen“), brauchen das nicht. Ist WooCommerce mit Ticketprodukten aktiv und eine aktivierte Zahlart heißt nach Rechnung/„Zahlung später“ (ID enthält `invoice`, `rechnung`, `purchase_on_account`, `on_account`, `pay_later`, `paylater`, `kauf_auf`, `billie` oder `ratepay`) und steht nicht im Filter, zeigt der Admin-Bereich (Dashboard, Pass-Captain-Seiten, WooCommerce-Einstellungen) eine Warnung.

**Datenbank ausgelastet (A344):** Scheitert das Verbuchen einer Zahlung (Reservieren, Zahlung bestätigen,
Tickets ausstellen) oder einer Erstattung an einem vorübergehenden Datenbankfehler (Deadlock, Lock-Timeout,
Verbindungsabbruch; `Errors::is_busy()`), plant der Adapter einen Job ein – `woocommerce_paid_sync` je
WooCommerce-Bestellung bzw. `woocommerce_refund_sync` je WooCommerce-Erstattungs-ID – und vermerkt das einmal
in der Bestellnotiz. Der Job wiederholt die Synchronisierung mit Backoff (bis zum Dead Letter unter
**Betrieb**); beide Wege sind idempotent (Tickets je Einheit einmal, Erstattung je WooCommerce-Erstattung
einmal). Endgültige Fehler (z. B. `needs_review`) werden wie bisher nur notiert.

**Zuordnung Bestellung ↔ Pass-Captain-Bestellung:** Die Metadaten `_wpcap_core_order_id` / `_wpcap_core_orders` gelten nur, wenn die Pass-Captain-Bestellung wirklich für diese WooCommerce-Bestellung angelegt wurde (ihr Idempotenzschlüssel ist der aus Bestell-ID und Checkout-Versuch abgeleitete, oder ihre Zahlung wurde mit `woocommerce:{ID}` bestätigt). Kopierte Metadaten – Verlängerungsbestellungen von WooCommerce Subscriptions, „Bestellung duplizieren“-Plugins, Importe – werden ignoriert: Eine fehlgeschlagene Verlängerung storniert nicht die Tickets der Erstbestellung. Zusätzlich filtert der Adapter `_wpcap_*` aus den Kopierfiltern von WooCommerce Subscriptions (`wc_subscriptions_renewal_order_data`, `wc_subscriptions_resubscribe_order_data`, `wc_subscriptions_subscription_data`, `wcs_*_meta` und `wcs_*_meta_query`). Enthält eine Verlängerung selbst Ticketprodukte, bekommt sie bei Zahlung eine eigene Reservierung.

Eingecheckte Tickets werden bei Storno oder Erstattung nicht verändert und bleiben als Einlasshistorie erhalten; die Bestellnotiz weist darauf hin. Erstattungen mit Menge, die eingecheckte Tickets bräuchten, lehnt WooCommerce schon beim Anlegen ab, wenn die Erstattung nach Check-in nicht erlaubt ist (siehe unten).

### Serien-Preisstufen und gemeinsame Kontingente

**Standard (Einstellung aus):** WooCommerce behält seine eigenen Produktpreise. Preisstufen des Moduls „Serientermine“ (Frühbucher, Last-Minute, Nachfrage, Wochentag/Zeitfenster) wirken dann nur im eigenen Checkout und an der Kasse.

**Pass-Captain-Preise im Warenkorb (Opt-in):** Die globale Einstellung **WooCommerce → Einstellungen → Produkte → Pass Captain → „Pass-Captain-Preise (z. B. Serien-Preisstufen) im WooCommerce-Warenkorb verwenden“** (Option `wpcap_woocommerce_core_prices`, Standard `no`) ersetzt für alle verknüpften Ticketprodukte den WooCommerce-Preis durch `Orders::unit_price()` – den gespeicherten Preis der Ticketkategorie plus Filter `wpcap_ticket_unit_price` (also jede aktive Serien-Preisstufe oder eigene Preislogik). Einzelne Produkte lassen sich mit dem Filter `wpcap_woocommerce_use_core_prices` ( `bool $enabled, WC_Product $product, int $ticket_type_id` ) ausnehmen oder einschließen. Der im WooCommerce-Produkt gepflegte Preis wird dann im Warenkorb ignoriert (für Feeds/Sortierung am besten gleich dem Ticketpreis setzen).

- **Berechnung nur serverseitig:** Grundlage sind ausschließlich die verknüpfte Ticketkategorie und die Warenkorbmenge der Kategorie (Kontext `source` = `woocommerce`, `phase` = `cart`, Produktanzeige `display` mit Menge 1). Der Preis wird bei jedem Laden des Warenkorbs und vor jeder Summenberechnung (`woocommerce_cart_loaded_from_session`, `woocommerce_before_calculate_totals` → `set_price()`) neu ermittelt – im klassischen Warenkorb, Mini-Warenkorb, Checkout und in der Store API (Warenkorb-/Checkout-Block).
- **Steuern:** Pass-Captain-Preise sind Bruttopreise. Bei „Preise inkl. Steuer eingeben“ (oder ohne Steuerberechnung) wird der Bruttopreis direkt gesetzt. Werden Preise in WooCommerce **ohne** Steuer eingegeben, rechnet der Adapter mit den WooCommerce-Basissteuersätzen der Steuerklasse des Produkts auf netto zurück (zusammengesetzte Sätze wie WooCommerce; ohne passenden Satz mit dem Steuersatz der Ticketkategorie). Annahme: Kundschaft am Shop-Standort zahlt damit genau den Pass-Captain-Bruttopreis (Rundung auf 6 Nachkommastellen netto); bei abweichenden Steuersätzen anderer Länder rechnet WooCommerce wie bei jedem Nettopreis. Ein Paketprodukt wird mit dem gemischten Satz seiner Bestandteile auf netto zurückgerechnet (Punkt 7 unter „Verbindliche Aufteilungsregeln“).
- **Währung:** Weicht die Währung der Ticketkategorie von der Shopwährung ab, bleibt der WooCommerce-Preis (keine Umrechnung).
- **Anzeige:** Produktseite, Shop-Listen, Produkt-Blöcke und `price_html` der Store API zeigen den wirksamen Preis mit Stufenbezeichnung und – wenn günstiger – „statt“ regulärem Ticketpreis (`woocommerce_get_price_html`). Klassischer Warenkorb und Mini-Warenkorb zeigen Einzelpreis und „statt“ (`woocommerce_cart_item_price`), die Stufe steht als Positionsangabe „Preisstufe: …“ (`woocommerce_get_item_data`, auch im Warenkorb-/Checkout-Block). Für den Block-Warenkorb setzt der Adapter zusätzlich regulären und Angebotspreis der Warenkorbposition, sodass dort „Vorheriger Preis“ und „Spare …“ erscheinen. Nicht angepasst wird das `prices`-Objekt der Store-API-*Produkt*-Endpunkte (`/wc/store/v1/products`); JS-Produktlisten, die nur dieses Objekt nutzen, zeigen weiter den WooCommerce-Preis.
- **Preisänderung zwischen Warenkorb und Bestellung** (z. B. Frühbucherfrist abgelaufen, Nachfragestufe erreicht): Der beim Hinzufügen gezeigte Einzelpreis wird an der Warenkorbposition gemerkt (`wpcap_seen_unit_minor`). Ändert er sich, zeigen klassischer Warenkorb und Checkout-Seite einmalig einen Hinweis „Der Ticketpreis für „…“ hat sich geändert: jetzt X statt bisher Y.“. Beim Absenden der Bestellung (klassisch und Block) bricht eine Änderung den Checkout **einmal** mit dieser Meldung ab und aktualisiert die Summe – niemand zahlt einen Preis, den er nicht gesehen hat; erneutes Absenden bestellt zum neuen Preis. Im Block-Warenkorb aktualisieren sich die Summen ohne zusätzliche Meldung.
- **Reservierung:** unverändert übergibt der Adapter die WooCommerce-Zeilensummen als vertrauenswürdige `unit_prices`/`line_totals`, sodass die Pass-Captain-Bestellung exakt der WooCommerce-Bestellung entspricht (inklusive Gutscheinen). Der Filter `wpcap_ticket_unit_price` läuft bei der Reservierung daher nicht erneut.

Gemeinsame Kontingente einer Serie (Pools) gelten in beiden Fällen auch für WooCommerce: Warenkorbprüfung über `Orders::availability()`, Reservierung und verspätete Zahlung über den Kern-Hook `wpcap_reserve_capacity`.

Die Reservierungsdauer entspricht mindestens der WooCommerce-Einstellung „Lagerbestand halten (Minuten)“ (Standard 60) und lässt sich mit dem Filter `wpcap_woocommerce_hold_minutes` ändern.

## Mehrere Rechnungssteller im Warenkorb

Rechnungssteller („Verkäufer“) eines Tickets ist der Vermittler-Veranstalter des Events, sonst die Plattform (Events ohne Veranstalter und Eigenhändler-Veranstalter; siehe [SALES-MODELS.md](SALES-MODELS.md)). Eine Pass-Captain-Bestellung hat immer genau einen Rechnungssteller. Für WooCommerce-Warenkörbe mit Tickets verschiedener Rechnungssteller gilt die Einstellung **WooCommerce → Einstellungen → Produkte → „Pass Captain – mehrere Rechnungssteller“ → Gemischte Warenkörbe** (Option `wpcap_woocommerce_mixed_sellers`, Filter `wpcap_woocommerce_mixed_seller_policy`):

| Richtlinie | Verhalten |
|---|---|
| **Ablehnen** (`reject`, Standard) | „In den Warenkorb“ lehnt ein Ticket eines anderen Rechnungsstellers mit einer Meldung ab, die beide Rechnungssteller nennt. Warenkorb und Kasse prüfen zusätzlich den ganzen Warenkorb, die Reservierung lehnt gemischte Bestellungen als letzte Stufe ab (`wpcap_mixed_sellers`, kein Kontingent wird gebunden, keine Zahlung). Andere Produkte und Tickets desselben Rechnungsstellers sind nicht betroffen. |
| **Aufteilen** (`split`) | Die WooCommerce-Bestellung ist erlaubt. Beim Reservieren entsteht je Rechnungssteller eine eigene Pass-Captain-Bestellung (alle oder keine: scheitert eine, werden die übrigen sofort storniert). Jede wird von ihrem Rechnungssteller in dessen Nummernkreis abgerechnet, hat eigene Tickets, eigene Ticket-Mail und eigenen Bestelllink. |

Beide Checkout-Wege setzen die Richtlinie durch:

| Prüfung | Klassischer Warenkorb/Checkout | Warenkorb-/Checkout-Block (Store API) |
|---|---|---|
| In den Warenkorb | `woocommerce_add_to_cart_validation` | `woocommerce_store_api_validate_add_to_cart` (RouteException `wpcap_mixed_sellers`, HTTP 400) |
| Warenkorb und Kasse | `woocommerce_check_cart_items` | `woocommerce_store_api_cart_errors` |
| Bestellung anlegen (Reservierung) | `woocommerce_checkout_order_processed` (Exception) | `woocommerce_store_api_checkout_order_processed` (RouteException, HTTP 409) |

### Verbindliche Aufteilungsregeln

Die Regeln gelten für jede WooCommerce-Bestellung, auch mit nur einem Rechnungssteller (ein Topf). Implementierung: `Integrations/WooCommerce/SellerSplit::allocate()`.

1. **Ticketpositionen und Gutscheine:** Betrag je Position = WooCommerce-Zeilensumme nach Gutscheinen plus Zeilensteuer. Gutscheine aller Art (auch „Fester Warenkorbrabatt“) verteilt WooCommerce selbst auf die Positionen; Pass Captain übernimmt diese Verteilung unverändert und verteilt Gutscheinbeträge nie neu.
2. **Negative Gebühren** (Warenkorbrabatte als Gebührenzeile): werden auf die Töpfe „Tickets je Rechnungssteller“ und „Shop“ (Nicht-Ticket-Produkte) im Verhältnis ihrer Bruttobeträge verteilt, danach innerhalb eines Rechnungsstellers auf seine Ticketpositionen (nach Ticketart-ID) im Verhältnis der Zeilenbeträge. Ein Rabatt über der Summe der Töpfe wird auf diese Summe begrenzt.
3. **Positive Gebühren** (Service-, Zahlungsgebühren) und **Versand** gehören dem Shopbetreiber: Sie bleiben in WooCommerce und sind weder Teil einer Pass-Captain-Bestellung noch einer Rechnung eines Veranstalters. Tickets sind virtuell und tragen keinen Versand.
4. **Nicht-Ticket-Produkte** bleiben wie bisher in WooCommerce.
5. **Rundung:** jede Verteilung nach dem Verfahren der größten Reste in Cent (bzw. kleinster Währungseinheit): alle Anteile abrunden, die restlichen Einheiten einzeln an die größten Nachkommareste; bei Gleichstand gewinnt der frühere Topf (Plattform vor Veranstaltern nach Partner-ID, Shop zuletzt; Positionen nach Ticketart-ID). Die Anteile ergeben immer exakt den verteilten Betrag; das Ergebnis ist reproduzierbar.
6. **Steuern:** Die USt einer Position berechnet der Kern aus dem zugeteilten Bruttobetrag und dem Steuersatz der Ticketart; gemischte Steuersätze bleiben je Position erhalten.
7. **Pakete mit gemischten Steuersätzen** (Übergangsregel bis zur Steuerprüfung, Entscheidung der Inhaberin 07.12.2026): Ein Produkt, das ein Paket verkauft, wird nicht mit der Steuerklasse des Produkts besteuert, sondern anteilig nach den Einzelpreisen der Bestandteile mit deren Steuersätzen (WooCommerce-Steuerklasse, deren Basissätze dem Satz des Bestandteils entsprechen). Die Zeile trägt dann mehrere Steuersätze; Warenkorb, Block-Checkout, Bestellung und die Neuberechnung im Admin rechnen gleich. Passt ein Satz zu keiner Steuerklasse, bleibt es bei der Klasse des Produkts. Details: [OPERATIONS.md](OPERATIONS.md#pakete-und-kombi-tickets).

Beispiel (in den Integrationstests nachgerechnet): Plattform 10,70 €, Veranstalter A 71,40 €, Veranstalter B 30,00 €, ein Fanartikel 10,00 €, Rabatt −10,00 €, Servicegebühr 2,50 €, Versand 4,90 € (Summe 119,50 €). Rabattanteile 0,87 / 5,85 / 2,46 / Shop 0,82 → Pass-Captain-Bestellungen 9,83 € / 65,55 € / 27,54 €; Shop 16,58 € (10,00 − 0,82 + 2,50 + 4,90).

Die WooCommerce-Bestellung speichert die erste Pass-Captain-Bestellung in `_wpcap_core_order_id`, bei Aufteilung alle in `_wpcap_core_orders` (Rechnungssteller → Bestellung) und je eine Zeile `_wpcap_split_core_id`, die Aufteilung als Schnappschuss in `_wpcap_seller_allocation`. Bestellnotizen, Meta-Box „Pass Captain Tickets“ und Kundenansicht zeigen alle Teilbestellungen mit Rechnungssteller.

### Erstattungen je Rechnungssteller und Position

| WooCommerce-Erstattung | Zuordnung |
|---|---|
| Positionen mit Menge | Jede erstattete Ticketposition gehört zur Pass-Captain-Bestellung, die die Ticketart enthält. Die Menge wählt dort Tickets (gültige zuerst, dann wegen Absage widerrufene, eingecheckte zuletzt und nur wenn erlaubt; jeweils neueste zuerst), der Brutto-Erstattungsbetrag der Position geht an diese Bestellung. Erstattete Gebühren und Versand bleiben beim Shop. |
| Nur Betrag | Ticketanteil = Betrag × (Summe der Pass-Captain-Bestellungen / WooCommerce-Gesamtsumme), verteilt auf die Teilbestellungen im Verhältnis ihres noch erstattbaren Betrags (größte Reste, Gleichstand nach Reihenfolge der Rechnungssteller). Es werden keine Tickets widerrufen. |
| Letzte Erstattung (Bestellung vollständig erstattet) | jede Teilbestellung erhält alle verbleibenden (erlaubten) Tickets und ihren Restbetrag und ist danach genau erstattet. |

Jede Teilbestellung bucht über `Refunds::record_external()` (idempotent je WooCommerce-Erstattung und Teilbestellung); die Rechnungskorrektur stellt der Rechnungssteller der Teilbestellung aus. Beträge werden auf den Restbetrag der Teilbestellung begrenzt. Schlägt die Übernahme einer WooCommerce-Erstattung fehl – vorübergehender Datenbankfehler, anderer Fehler oder Exception –, wird genau ein Job `woocommerce_refund_sync` je WooCommerce-Erstattung eingeplant (Idempotenzschlüssel = Erstattungs-ID; weitere Fehlschläge planen keinen zweiten Job), die Bestellnotiz weist darauf hin und das Audit-Log erhält `woocommerce_refund_sync_failed`. Der Job wiederholt die ganze Erstattung mit wachsendem Abstand; bereits gebuchte Teilbestellungen werden dabei übersprungen. Bleibt der Fehler bestehen, landet der Job nach 8 Versuchen im Dead-Letter-Status und erscheint mit der letzten Fehlermeldung unter „Pass Captain → Systemstatus“, wo er nach Behebung der Ursache erneut gestartet werden kann.

**Eingecheckte Tickets:** Maßgeblich ist die zentrale Einstellung `refund_after_checkin` (Pass Captain → Einstellungen → Erstattungen; Standard „erlauben“). Ist sie nicht erlaubt, wird eine Erstattung mit Menge, die nur mit eingecheckten Tickets erfüllt werden könnte, schon beim Anlegen in WooCommerce abgelehnt (`woocommerce_create_refund`, vor der Auszahlung über den Zahlungsanbieter) – mit Hinweis auf die Einstellung. Eine reine Betragserstattung bleibt möglich. Die WooCommerce-Option **„Eingecheckte Tickets erstatten“** (`wpcap_woocommerce_refund_checked_in`) gilt nur, solange die zentrale Einstellung leer ist; der Filter `wpcap_woocommerce_refund_checked_in` übersteuert beides. Wird eine Erstattung an der Prüfung vorbei angelegt (z. B. programmatisch), bucht Pass Captain den Betrag, markiert eingecheckte Tickets aber nicht als erstattet und vermerkt das in der Bestellnotiz.

**Veranstaltungsabsagen:** Der Kern widerruft die Tickets des abgesagten Termins; die WooCommerce-Bestellung erhält eine Notiz mit der betroffenen Teilbestellung und dem Rechnungssteller. Die anschließende WooCommerce-Erstattung dieser Positionen (mit Menge) erstattet genau die widerrufenen Tickets dieser Teilbestellung.

**Veranstalter-Abrechnungen:** Da jede Teilbestellung nur einen Rechnungssteller hat, erscheinen Verkäufe und Erstattungen in der Abrechnung des jeweiligen Veranstalters (`Partners/Settlements`). Erstattungen nach einem abgeschlossenen Monat werden in der nächsten Abrechnung als Zeile „Korrektur Erstattung (Vorperiode)“ geführt.

### Fiskalbelege je Verkäufer (Modul Fiscalization)

Gilt nur, wenn eine Ticketart der Bestellung unter **Pass Captain → Fiskalisierung** einem Rechtsträger zugeordnet ist; ohne Zuordnung bleibt alles wie oben beschrieben. Details: [fiscalization-adapters.md](fiscalization-adapters.md).

**Vorrangregeln (verbindlich):**

1. **Rechnungssteller vor Rechtsträger.** Die Aufteilung in Pass-Captain-Bestellungen bestimmt allein der Rechnungssteller (`Partners\SalesModel`, Schlüssel `platform` / `org-{partner_id}`, Richtlinie Ablehnen/Aufteilen). Fiskalbelege entstehen danach **je Pass-Captain-Bestellung und Rechtsträger**.
2. **Rechtsträger passt zum Verkaufsmodell.** Plattform-Tickets (Events ohne Veranstalter, Eigenhändler) brauchen die Rolle „Betreibergesellschaft ist Verkäufer“ (`platform_seller`), Tickets eines Vermittler-Veranstalters „Veranstalter ist Verkäufer“ (`organizer_seller`). Die Zuordnung wird beim Speichern und beim Checkout geprüft (`fiscal_seller_mode_mismatch`).
3. **Ein Rechtsträger je Bestellung für Tickets.** Alle fiskalisch zugeordneten Ticketarten einer Pass-Captain-Bestellung gehören zu einem Rechtsträger (`fiscal_seller_mismatch`); zugeordnete und nicht zugeordnete Ticketarten werden nicht gemischt (`fiscal_ticket_unmapped`) – ein Beleg ohne bezahlte Positionen wäre falsch.
4. **Weitere Positionen brauchen einen Rechtsträger.** Enthält die Bestellung fiskalisch zugeordnete Tickets, muss jedes Nicht-Ticket-Produkt, jede positive Gebühr und jeder Versand einen Rechtsträger haben (Produktfelder „Fiskalischer Verkäufer“/„Verkäuferrolle“, Positions-Meta `_wpcap_fiscal_seller_id`/`_wpcap_fiscal_seller_mode` oder Filter `wpcap_woocommerce_fiscal_item_seller`); sonst wird vor der Zahlung abgelehnt (`wpcap_fiscal_mixed_allocation_required`). Diese Positionen bleiben kaufmännisch beim Shop (Regel 3/4 oben), erscheinen aber mit ihren WooCommerce-Endbeträgen im Fiskalbeleg ihres Rechtsträgers. Sie werden der Teilbestellung angehängt, deren Tickets denselben Rechtsträger haben, sonst der ersten fiskalisch zugeordneten Teilbestellung.
5. **Negative Gebühren** werden weiter nach Regel 2 verteilt. Der Anteil der Tickets steckt in den gekürzten Ticketzeilen und ist so im Beleg abgebildet. Fällt ein Anteil auf Nicht-Ticket-Produkte, kann er nicht abgebildet werden: Solange für die Tickets ein Fiskalbeleg nötig ist (aktives Produktivprofil, nicht „Geprüft: nicht erforderlich“), lehnt die Kasse die Bestellung mit einem Hinweis auf Gutscheine ab (`wpcap_fiscal_negative_fee`). Ohne erforderlichen Beleg gilt das bisherige Verhalten unverändert.
6. **Erstattungen:** Ticketpositionen laufen wie oben über die Teilbestellungen; jede gebuchte Erstattung erzeugt am betroffenen Beleg eine Korrekturaufgabe `refund_adjustment / manual_required` (der Originalbeleg bleibt unverändert). Erstattete Nicht-Ticket-Positionen werden über ihren Positionsschlüssel dem ursprünglichen Beleg zugeordnet (über alle Teilbestellungen); Betragserstattungen ohne Position werden zur manuellen Verkäuferzuordnung markiert.

Bezahlte Bestellungen, deren Beleg noch nicht bestätigt ist, erhalten eine Bestellnotiz; Tickets werden erst nach Bestätigung ausgestellt (Wiederholung automatisch mit wachsendem Abstand oder unter **Fiskalisierung → Erneut versuchen**). Die Kundenansicht zeigt die bestätigten Belege je Rechtsträger.

## Angaben zu Teilnehmenden und Saalpläne

Hat eine Ticketkategorie Teilnehmerfelder, fragt der Checkout je Ticket Name, E-Mail (beide optional) und die Felder ab; Pflichtfelder werden geprüft, bevor reserviert wird. Es gelten dieselben Feldtypen (auch Auswahl, Mehrfachauswahl, Telefon, Datum, Zahl), Hilfetexte, Felder der Bestellebene und der Schalter „Name für jedes Ticket verlangen“ wie im eigenen Checkout (siehe [OPERATIONS.md](OPERATIONS.md#teilnehmerfelder-feldtypen-ebene-teilnehmername-und-versionen-a552-a680)).

- **Klassischer Checkout** (Shortcode): Felder nach den Bestellnotizen (`woocommerce_after_order_notes`), Prüfung in `woocommerce_after_checkout_validation`.
- **Checkout-Block:** ein kleiner innerer Block im Schritt „Kontaktinformationen“ (`assets/woocommerce/attendees.js`, ohne Build). Der Warenkorb liefert die nötigen Felder über die Store API (`extensions.wpcap.attendee_types`), die Antworten gehen als Checkout-Erweiterungsdaten (`extensions.wpcap.attendees`, JSON) zurück. Fehlende Pflichtangaben sperren „Bestellung aufgeben“ über den Validierungs-Store von WooCommerce; der Server prüft erneut.

**Bestellungen ohne Checkout** (im Admin oder per REST-API angelegt und dann bezahlt): Hier konnten keine Teilnehmerangaben erfasst werden. Die Tickets werden trotzdem ausgestellt, auch wenn die Kategorie Pflichtfelder hat (`Orders::create()` mit der vertrauenswürdigen Option `attendees_deferred`; nur Tickets ganz ohne Angaben, mitgeschickte Angaben werden weiter geprüft). Die Bestellung erhält eine Notiz, und die Kundschaft ergänzt Name, E-Mail und Pflichtangaben über den persönlichen Bestelllink aus der Ticket-E-Mail (Teilnehmerzuweisung im Portal, bis „Teilnehmerdaten änderbar bis“ vor Beginn). Über den Checkout bleiben Pflichtfelder verbindlich.

**Abgelehnt statt verworfen (A681):** Beide Checkouts prüfen serverseitig mit demselben Schema wie der eigene Checkout (`Attendees::normalize()` → `Orders::validate_attendees()` mit `strict`). Was nicht gespeichert werden kann, verhindert die Bestellung mit einer Meldung, statt still zu verschwinden: unbekannte Feldschlüssel (`wpcap_attendee_field_unknown`, `reason` `field_unknown`), inzwischen deaktivierte Felder (`field_inactive`, „Ein Teilnehmerfeld wird nicht mehr abgefragt …“), Angaben zu Ticketarten, die nicht im Warenkorb sind oder keine Teilnehmerdaten brauchen (`wpcap_attendees_invalid`, `unknown_ticket_type`), mehr Einträge als Tickets (`surplus`) und kaputte Eingaben (`malformed`). Der klassische Checkout zeigt die Meldung als Checkout-Fehler, der Checkout-Block als Fehler der Store API (`wpcap_attendees_invalid`, HTTP 400); an der Bestellung bleibt dann nichts Teilweises liegen.

Die Antworten liegen bis zur Ticketausstellung als Bestellmeta `_wpcap_attendees` an der WooCommerce-Bestellung und werden danach dort gelöscht (sie sind dann am Ticket gespeichert). Bei stornierten Bestellungen wird die Kopie sofort entfernt, bei fehlgeschlagenen nach 7 Tagen (Frist für einen erneuten Zahlungsversuch; `wpcap_privacy_retention_days`, Schritt `woocommerce_failed_attendees`), sofern die Bestellung nicht doch bezahlt wurde. Die Kopie ist Teil der WooCommerce-Datenschutzwerkzeuge (`woocommerce_privacy_export_order_personal_data`, `woocommerce_privacy_remove_order_personal_data`).

**Datenschutz (A196):** Personenbezogen ist an der WooCommerce-Bestellung nur diese Bestellmeta (Positionsmeta `_wpcap_ticket_type_id` und `_wpcap_core_order_id` enthalten keine Personendaten; Rechnungsadresse und Positionen sind WooCommerce-Daten und laufen über dessen Exporter/Löscher).

- **Auskunft:** Der WooCommerce-Exporter „Bestellungen“ listet noch nicht ausgestellte Teilnehmerangaben der Bestellung mit (Filter `woocommerce_privacy_export_order_personal_data`). Die Pass-Captain-Bestellung, ihre Tickets und Teilnehmerangaben exportiert der Exporter „Pass Captain Bestellungen und Tickets“ über die Rechnungs-E-Mail bzw. die Teilnehmer-E-Mail.
- **Löschung:** Der WooCommerce-Löscher und die WooCommerce-Aufbewahrung für stornierte/fehlgeschlagene/unbezahlte Bestellungen (Aktion `woocommerce_privacy_remove_order_personal_data`) entfernen `_wpcap_attendees`. Weil WooCommerce Bestelldaten nur bei aktivierter Einstellung „Persönliche Daten aus Bestellungen auf Anfrage entfernen“ anonymisiert, entfernt zusätzlich der Pass-Captain-Löscher die Meta, sobald er die zugehörige Pass-Captain-Bestellung anonymisiert – unabhängig von dieser Einstellung.
- **Aufbewahrung:** Leert der tägliche Löschlauf die Teilnehmerangaben einer nie bezahlten Pass-Captain-Bestellung (nach 1 Tag, Schritt `unpaid_attendee_data`), verschwindet auch die Kopie an der WooCommerce-Bestellung (Aktion `wpcap_privacy_unpaid_attendee_data_cleared`).

Mit dem Filter `wpcap_woocommerce_collect_attendees` ( `bool $collect, int $type_id` ) lassen sich Name/E-Mail auch für Kategorien ohne Felder abfragen.

Die Einstellung „Teilnehmerdaten im WooCommerce-Checkout“ (`woo_collect_attendees`) wählt *nur wenn die Ticketart Teilnehmerfelder hat* (Standard), *immer* oder *nie (nur Pflichtangaben)*. „nie“ lässt nur freiwillige Angaben weg: Verlangt eine Ticketart den Namen je Ticket oder hat sie Pflichtfelder, fragen klassischer und Block-Checkout genau diese Angaben trotzdem ab, sonst könnte die Reservierung nie gelingen. Fehlen sie, lehnt der Checkout mit der Feldmeldung ab (SET-PC-P2-01).

Ticketkategorien mit Saalplan sind über WooCommerce kaufbar: WooCommerce zeigt keine Platzwahl, der Kern vergibt beim Reservieren automatisch die besten freien Plätze der zugeordneten Zonen. Der Warenkorb prüft vorab, ob genug passende Plätze frei sind. Das gilt auch für **Paketprodukte mit
Saalplan-Bestandteilen** (Paket-Folgeaufgabe 4): Je Ticket eines Bestandteils mit Saalplan wird beim Reservieren der
beste freie passende Platz vergeben (keine Rollstuhl- und Begleitplätze); die Menge im Warenkorb ist durch die
Verfügbarkeit des Pakets begrenzt, die die freien Plätze der Bestandteile berücksichtigt. Eine Platzwahl im
WooCommerce-Checkout gibt es nicht (Grenze wie bei Einzeltickets; für Wunschplätze die Eventseite nutzen).

## Zeitfenster (Servicebuchungen) verkaufen (PASS-FE-17)

Neben Ticketprodukten verkauft WooCommerce auch Plätze in **Zeitfenstern einer Ressource** (Boot, Kurs, Raum;
siehe [SERVICE-BOOKINGS.md](SERVICE-BOOKINGS.md)). Code: `src/Integrations/WooCommerce/ServiceSlots.php`,
`ServiceSlotPicker.php` (Block-Produktseiten, Store API), `ServiceSlotOrders.php` (Admin/REST-Bestellungen),
`assets/woocommerce/service-slots.js`; Tests `tests/integration/modules/zzzz_services_h_woocommerce.php`,
`zzzz_services_i_woocommerce_fe17w.php`, `tests/js/wc-service-slots.test.js`.

**Einrichtung:** In Pass Captain eine Ressource mit Preis (Ticketart als Preisposition) und Zeitfenstern anlegen. In
WooCommerce ein Produkt anlegen und im Tab „Allgemein“ unter **Pass Captain Zeitfenster (Ressource)** die Ressource
wählen (Produktmeta `_wpcap_service_resource_id`, das Produkt wird virtuell; Varianten erben die Ressource). Es gelten
dieselben Rechte wie beim Ticketfeld: Administratoren und Personen, die die Ressource verwalten
(`ServiceResources::can_manage()`: Event-Rechte oder verknüpfter Veranstalter); andere Speicherwege (REST-API,
Schnellbearbeitung, Import) setzen einen unzulässigen Wert zurück (Audit `woocommerce_product_link_refused`).
Kostenlose Ressourcen (ohne Ticketart) und Produkte, die schon eine Ticketart verkaufen, werden abgelehnt. Den Preis
pflegt WooCommerce; Kapazität, Buchungsregeln (Buchungsschluss, Vorlauf, Höchstzahl je Person, Sperre nach
No-Shows), Kollisionen und Stornofristen kommen aus Pass Captain. Die WooCommerce-Lagerverwaltung nicht aktivieren.

| WooCommerce | Pass Captain |
|---|---|
| Produktseite (klassisches Formular „In den Warenkorb“, `woocommerce_before_add_to_cart_button`) | Wochenansicht der freien Zeitfenster der Ressource (`?wpcap_week=JJJJ-MM-TT`, Montag in der Zeitzone des Events, Links „Vorherige/Nächste Woche“), Auswahl per Optionsfeld, Pflichtfeld „E-Mail-Adresse für die Buchung“ (vorbelegt mit dem angemeldeten Konto). Die Menge ist die Zahl der Plätze (höchstens Kapazität der Ressource, 20 je Buchung). Funktioniert ohne JavaScript, keine Inline-Handler; mit JavaScript lädt `assets/woocommerce/service-slots.js` die Wochen ohne Seitenwechsel nach (FE17-W1, siehe unten), das Formular wird weiterhin normal abgeschickt. Shop-Listen und Produktblöcke führen mit „Termin wählen“ zur Produktseite (kein AJAX-Warenkorb). |
| Block-Produktseite (Block „Add to Cart with Options“ bzw. „Add to Cart Form“, FE17-W1) | Rendert der Block nicht das klassische Formular, ersetzt Pass Captain seine Ausgabe für Zeitfenster-Produkte (`render_block`) durch ein vollständiges Formular: dieselbe Auswahl, Feld „Anzahl der Plätze“ und „In den Warenkorb“. Ohne JavaScript wird es wie das klassische Formular abgeschickt (`?add-to-cart`); mit JavaScript lädt es die Wochen nach (`GET /pass-captain/v1/events/{id}/service-slots?resource=&week=`) und legt das Zeitfenster über die Store API in den Warenkorb (`POST /wc/store/v1/cart/add-item` mit `wpcap_service`), aktualisiert den Mini-Warenkorb aus der Antwort und zeigt Fehler als Text in einer Statusmeldung (`role="status"`) bzw. an den Feldern. Ist die Store API nicht nutzbar (Netzwerk, Nonce), wird das Formular normal abgeschickt. Gibt der Block das klassische Formular aus, bleibt seine Ausgabe unverändert. |
| In den Warenkorb (klassisch; Store API `cart/add-item` mit `wpcap_service: {slot_id, email, form}`) | `ServiceBookings::reserve()` als Kundin: Hold für 15 Minuten (wie die Buchungsseite), Buchungsregeln, Kapazität, Kollisionen, Ratenlimit. Idempotent je Formular (`wpcap_service_form`): doppeltes Absenden → „liegt bereits in deinem Warenkorb“. Fehler lehnen das Hinzufügen ab (klassisch Hinweis, Store API `RouteException` mit dem Fehlercode der Buchung, z. B. `wpcap_slot_full` 409). Die Buchung steht als Warenkorbdaten `wpcap_service` an der Position, Anzeige „Termin: Ressource · Datum“. Rechnungssteller wie bei Tickets (Ticketart der Ressource), gemischte Warenkörbe nach der Richtlinie oben. |
| Position entfernen (`woocommerce_remove_cart_item`) | Hold sofort frei (`ServiceBookings::release_hold()`, ohne Mail; Warteliste bekommt den Platz). |
| Menge ändern | Klassischer Warenkorb: neu reservieren mit der neuen Platzzahl (alter Hold zuerst frei; gelingt das nicht, wird die alte Menge wieder gehalten und die Änderung abgelehnt). Store API/Warenkorb-Block: Menge fest (`quantity_editable` false, `update-item` mit anderer Menge → Fehler `wpcap_service_quantity`). |
| Warenkorb und Kasse (`woocommerce_check_cart_items`, `woocommerce_store_api_cart_errors`) | Nicht sperrende Prüfung je Position: gültiger Hold → in Ordnung; abgelaufener Hold → in Ordnung, solange das Zeitfenster noch Platz hat und die Buchungsregeln passen (die Kasse reserviert neu); sonst „Das Zeitfenster „…“ ist nicht mehr frei …“. |
| Bestellung angelegt (beide Checkouts, `woocommerce_checkout_create_order_line_item` + Reservierung wie bei Tickets) | Positionsmeta `_wpcap_service_booking_id`, `_wpcap_service_slot_id`, sichtbar „Termin“. `OrderAdapter::reserve()` sorgt vorher je Position für einen gültigen, nicht verknüpften Hold auf die **Rechnungs-E-Mail** (Adresswechsel mit erneuter Regelprüfung; abgelaufen oder aus einem früheren Checkout-Versuch → neu reservieren). Die Pass-Captain-Bestellung (Ticketart der Ressource, Menge = Plätze, Woo-Zeilensummen als Preis) verknüpft die Buchungen **in ihrer Transaktion** (`service_booking_ids`, `ServiceBookingFlow::link_order()`, alle oder keine); der Hold läuft dann wie die Bestellreservierung, höchstens bis Beginn. Besteht die Bestellung nur aus Zeitfenstern, gelten für die Preisposition Verkaufsfenster und Terminbeginn nicht (wie im eigenen Checkout); die Buchungsregeln gelten. Kein Platz mehr → Checkout bricht vor der Zahlung ab. Bestellnotiz „Zeitfenster reserviert: Buchung #… (…)“. |
| `processing` / `completed` / `payment_complete` | Wie bei Tickets: Zahlung bestätigen, Tickets der Preisposition ausstellen; `wpcap_order_paid` bestätigt die Buchungen (`confirmed` bzw. `pending_confirmation`) und verknüpft je Buchung ihre Tickets. Wiederholte Statuswechsel bestätigen nicht doppelt (je Buchung eine Bestätigung, eine Mail). Späte Zahlung nach Ablauf: Platz noch frei → bestätigt; sonst wird die Buchung `capacity_lost` storniert und über WooCommerce erstattet (siehe unten). |
| `cancelled`, `failed` (unbezahlt), Papierkorb | Pass-Captain-Bestellung storniert → Holds `expired`, Plätze frei. Kommt später doch eine Zahlung, wird neu reserviert und bestätigt (oder bei vollem Zeitfenster eine Bestellnotiz). |
| Erstattung mit Menge (`woocommerce_order_refunded`) | Die erstattete Position nimmt zuerst die Tickets **ihrer** Buchung (auch wenn eine Bestellung mehrere Zeitfenster derselben Ressource enthält). Danach (`wpcap_refund_completed`, nur WooCommerce-Bestellungen): alle Tickets der Buchung erstattet → Buchung `cancelled` (Grund `order_ended`, keine zweite Erstattung); einzelne → Plätze, Ticketliste und Betrag der Buchung sinken (Audit `service_booking_reduced`), frei gewordene Plätze gehen an die Warteliste. Reine Betragserstattungen ändern die Buchung nicht. |
| Vollständige Erstattung / `refunded` | Pass-Captain-Bestellung `refunded` → `ServiceBookings::release_order()` storniert die Buchungen ohne zweite Erstattung. Eingecheckte und No-Show-Buchungen bleiben. |

**Reine Store-API-Frontends (FE17-W1):** Die Produktantwort der Store API (`GET /wc/store/v1/products/{id}`) enthält
`extensions.wpcap.service_slots` – bei Zeitfenster-Produkten `{resource_id, event_id, timezone, max_quantity, slots_url}`,
sonst `null`. Ein eigenes Frontend lädt damit die freien Zeitfenster (`slots_url?resource=<resource_id>&week=<Montag>`,
öffentlich, Zeiten in UTC) und legt sie mit `POST /wc/store/v1/cart/add-item` und
`{"id": <Produkt>, "quantity": <Plätze>, "wpcap_service": {"slot_id": …, "email": …, "form": "<UUID je Formular>"}}` in den
Warenkorb; Fehler kommen mit dem Code der Buchung (z. B. `wpcap_slot_full`, `wpcap_service_in_cart`).

**Teilnehmerfelder (FE17-W2):** Hat die Ticketart (Preisposition) einer Ressource Teilnehmerfelder bzw. einen
Pflichtnamen, fragt der WooCommerce-Checkout sie für Zeitfensterpositionen ab wie für Ticketprodukte – klassisch
(Fieldset „Angaben zu den Teilnehmenden“) und im Checkout-Block (`extensions.wpcap.attendee_types` enthält jetzt auch
die Preispositionen der Zeitfensterpositionen, `OrderAdapter::checkout_quantities()`). Die Antworten gehen wie bei
Tickets an die Pass-Captain-Bestellung und an die Tickets der Buchung. Entschieden wurde gegen das Ablehnen solcher
Ressourcen im Produktfeld: dieselbe Ticketart wird im eigenen Buchungsablauf mit Teilnehmerangaben verkauft, und die
Abfrage im Woo-Checkout war nur eine fehlende Mengenquelle. Mengen- und Bestandsgrenzen der Ticketprodukte rechnen
weiter nur mit Ticketprodukten (`cart_quantities()`); die freiwillige Werbe-Einwilligung erscheint wie bisher nur mit
Ticketprodukten.

**Zusätzliche Einwilligungen (SET-PC-17):** Die Kästchen der Einstellung „Zusätzliche Einwilligungen im Checkout“
erscheinen im klassischen Checkout vor dem Bestellknopf (`woocommerce_review_order_before_submit`, Felder
`wpcap_checkout_consents[kennung]`, Prüfung in `woocommerce_after_checkout_validation`) und im Checkout-Block im
Pass-Captain-Block (Warenkorb-Daten `extensions.wpcap.checkout_consents`, Antwort als Checkout-Daten
`extensions.wpcap.checkout_consents`; eine fehlende Pflicht-Einwilligung sperrt „Bestellung aufgeben“ und wird von
der Store API mit `wpcap_consent_required` abgelehnt). Nur für die Events der Ticketprodukte im Warenkorb, nie
vorangekreuzt. Die angekreuzten Einwilligungen liegen als Bestellmeta `_wpcap_checkout_consents` an der
WooCommerce-Bestellung und werden mit der Pass-Captain-Bestellung nachgewiesen (Quelle `woocommerce`). Eine eigene
Anzeige im WooCommerce-Bestelleditor gibt es nicht; der Nachweis steht in der Pass-Captain-Bestellung. Bestellungen
ohne Checkout (Admin, REST) haben keine Einwilligungen.

**Bestellungen ohne Checkout (FE17-W3):** Im Admin oder über die REST-API angelegte Bestellungen haben keinen Warenkorb.
- **Bestelleditor:** Unter jeder Position eines Zeitfenster-Produkts steht eine Auswahl „Zeitfenster (Pass Captain)“
  mit den freien Zeitfenstern der Ressource (Hinweis, solange keines gewählt ist). Gespeichert wird mit „Speichern“
  der Positionen oder „Aktualisieren/Erstellen“ der Bestellung (`woocommerce_saved_order_items`), nur mit eigener
  Nonce und der Berechtigung `edit_shop_orders`. Das Zeitfenster muss zur Ressource des Produkts gehören, buchbar sein
  und Platz für die Menge haben (sonst Fehlermeldung, nichts gespeichert); ein noch gehaltener, nicht verknüpfter Hold
  einer früheren Auswahl wird freigegeben. Bestellnotiz „Zeitfenster gewählt: …“, Audit `woocommerce_order_slot_chosen`.
  Ist die Buchung der Position schon mit einer Pass-Captain-Bestellung verknüpft, zeigt der Editor nur die Buchung –
  geändert wird über Pass Captain (Umbuchen).
- **REST:** `line_items[].meta_data` mit `{"key": "_wpcap_service_slot_id", "value": <slot_id>}`. Ein unbekanntes
  Zeitfenster, eines einer anderen Ressource oder ohne Platz lehnt die Anfrage mit `wpcap_service_slot_invalid` (400)
  ab, das Verschieben einer schon gebuchten Position mit `wpcap_service_slot_locked` (409). Positionen ohne Zeitfenster
  werden angenommen (Auswahl später im Editor).
- **Buchung:** wie beim Checkout über `OrderAdapter::reserve()` → `ServiceSlots::prepare_bookings()`, und zwar mit der
  Zahlung (`processing`/`completed`/`payment_complete`, nach der Zahlung zählen nur Kapazität und Kollisionen, nicht
  die Kundenregeln) – wie Ticketpositionen solcher Bestellungen wird vorher nichts reserviert. Fehlt bei einer bezahlten
  Bestellung das Zeitfenster, bleibt es bei der Bestellnotiz (`wpcap_service_slot_missing`, mit Hinweis auf den
  Editor); sobald das Zeitfenster gewählt und gespeichert ist (Editor oder REST-Aktualisierung), bucht Pass Captain
  sofort und stellt die Tickets aus. Ein Zeitfenster, das nicht zur Ressource des Produkts gehört, wird auch beim Hold
  abgelehnt (`wpcap_service_slot_invalid`).

**Stornierung in Pass Captain** (Bestellportal, Buchungsseite, Admin; Ablehnung oder Fristablauf einer Bestätigung,
verlorener Platz, günstigere Umbuchung): Die Fristen und Rechte der Servicebuchungen gelten unverändert. Die
Erstattung legt der Adapter als **WooCommerce-Erstattung der Buchungsposition** an (`wc_create_refund()` mit Menge
bzw. Betrag ohne Menge, Netto/Steuer im Verhältnis der Position, `refund_payment`), die anschließend wie jede
WooCommerce-Erstattung ins Erstattungsjournal geht (Filter `wpcap_service_refund_external`, idempotent je Vorgang
über die Bestellmeta `_wpcap_service_refunds`). Zahlarten ohne automatische Erstattung (z. B. Überweisung) und
Kundenerstattungen über der Freigabegrenze bekommen stattdessen eine Bestellnotiz mit dem Betrag; die Buchung zeigt
„Erstattung wird geprüft“ (Status `pending_approval`), erstattet wird manuell in WooCommerce (Position mit Menge).
Scheitert der Zahlungsanbieter, bleibt die Buchung storniert und der Job `service_booking_refund` wiederholt die
Erstattung (Bestellnotiz). **No-Show-Gebühren** laufen auch für über WooCommerce verkaufte Buchungen über den
Zahlungslink von Pass Captain (Entscheidung E-18), nicht über WooCommerce. Servicegebühren des eigenen Checkouts
gelten für WooCommerce-Bestellungen nicht (Gebühren stellt der Shop).

**Verwaltung:** Die Buchungsliste unter „Ressourcen & Zeitfenster“ zeigt bei WooCommerce-Bestellungen neben der
Bestellnummer einen Link „WooCommerce #…“ (HPOS: `get_edit_order_url()`, sonst Bestellungseditor). Die
WooCommerce-Bestellung zeigt „Termin“ an der Position und die Reservierungsnotiz.

**Grenzen:** Die Wochenansicht ist serverseitig (Seitenwechsel je Woche, kein Nachladen per Skript). Frontends, die
nur die Store API nutzen (eigene Block-Produktseiten ohne das klassische Formular), müssen `wpcap_service` selbst
mitsenden; einen Zeitfenster-Wähler als Block gibt es nicht. Admin- oder REST-Bestellungen ohne gewähltes Zeitfenster
(`_wpcap_service_slot_id`) werden beim Reservieren mit `wpcap_service_slot_missing` abgelehnt. Erfasst wird nur die
E-Mail-Adresse der Buchung; Teilnehmerfelder der Preis-Ticketart fragt der WooCommerce-Checkout für Zeitfenster
nicht ab (eine Ticketart mit Pflicht-Teilnehmerfeldern lässt den Checkout mit der Feldmeldung scheitern). Enthält eine Bestellung desselben
Rechnungsstellers Zeitfenster und gewöhnliche Tickets, gelten Verkaufsfenster und Terminbeginn der Preis-Ticketart.

## Anzeige und Verwaltung

- Danke-Seite und „Mein Konto → Bestellungen“ zeigen die Tickets mit Status. Die Ticket-Links mit QR-Code kommen per E-Mail, weil nur Hashes der Ticketcodes gespeichert werden. Terminzeiten stehen dort (wie in der Produktauswahl „Pass Captain Ticketkategorie“ und in der Bestell-Metabox) in der Zeitzone des Termins mit Zonenangabe, nicht in der Zeitzone der Website.
- „Mein Konto → Tickets“ (Endpunkt `tickets`, Filter `wpcap_account_tickets_endpoint`) listet die Pass-Captain-Bestellungen der angemeldeten Kundin bzw. des Kunden mit Tickets und Status: Bestellungen aus WooCommerce, deren Kunde das Konto ist, und Bestellungen aus dem Pass-Captain-Checkout mit diesem Konto. Die Bestellverwaltung (Bestellportal) öffnet weiterhin nur der Link per E-Mail (Entscheidung E-19); die Seite bietet dafür „Link zur Bestellverwaltung per E-Mail anfordern“. Details: [OPERATIONS.md](OPERATIONS.md#tickets-im-kundenkonto-pass-fe-04).
- Die Bestellansicht im Admin hat eine Meta-Box „Pass Captain Tickets“ und die Bestellaktionen **Tickets erneut senden (neue Codes)** und **Tickets erneut ausstellen** (z. B. nachdem eine `needs_review`-Bestellung durch Freigabe von Kontingent geklärt wurde). Beide erfordern die Berechtigung `wpcap_manage_orders`.

## Grenzen

- Kampagnencodes von Pass Captain gelten nicht im WooCommerce-Checkout; Rabatte laufen dort über WooCommerce-Gutscheine. Gespeichert wird der tatsächlich gezahlte Bruttobetrag je Ticket.
- Teilerstattungen nur über einen Betrag ohne Mengenangabe widerrufen keine Tickets (der Betrag wird gebucht). Für einen Widerruf die Menge in der Erstattung angeben.
- Erstattete (widerrufene) Tickets geben ihr Kontingent frei; eingecheckte Tickets bleiben eingecheckt und werden nur als erstattet markiert, wenn die Erstattung eingecheckter Tickets erlaubt ist.
- Bei aufgeteilten Bestellungen erhält die Kundschaft je Rechnungssteller eine eigene Ticket-Mail, einen eigenen Bestelllink und eine eigene Rechnung. Gebühren und Versand stellt der Shop selbst in Rechnung (außerhalb von Pass Captain).
- Bei aktivierten Pass-Captain-Preisen gelten WooCommerce-Angebotspreise (auch zeitgesteuerte) für Ticketprodukte nicht; Rabatte über Preisstufen oder WooCommerce-Gutscheine abbilden.
- Getestet mit den Integrationstests in `tests/integration/` (MariaDB plus WooCommerce-Attrappen). Pass-Captain-Preise im Warenkorb (Frühbucherstufe, Ablauf der Stufe zwischen Warenkorb und Bestellung, Preise inkl./exkl. Steuer) wurden zusätzlich mit WordPress 7.1 und WooCommerce 11.3 im klassischen und im Block-Warenkorb/-Checkout geprüft. Eine Abnahme mit echten Zahlungsanbietern steht aus.

## Getestete Versionen (A127)

Neben den Integrationstests mit WooCommerce-Attrappen läuft in `.github/workflows/wp-matrix.yml` (Job
`woocommerce`) `tests/wp-matrix/woocommerce-smoke.php` gegen ein echt installiertes WooCommerce –
8.2.0 („WC requires at least“) und die neueste Version, jeweils mit **HPOS** und mit dem klassischen
Bestellspeicher (**posts**): Reservierung beim Checkout, genau eine Ausstellung je Einheit bei Zahlung
und Abschluss, Teilerstattung über `wc_create_refund()` (einmal im Erstattungsjournal, ein Ticket
erstattet), Freigabe bei Stornierung, Abbruch des Checkouts bei zu wenig Kontingent. Lokal geprüft am
13.11.2026 mit WooCommerce 11.3.0 in beiden Speicherarten: alle 9 Prüfungen bestanden.

```bash
wp --path=/pfad/zu/wordpress eval-file tests/wp-matrix/woocommerce-smoke.php
```

Reihenfolge- und Mehrfachfälle aller Statuswechsel: [STATE-MACHINES.md](STATE-MACHINES.md).

## Verknüpfung prüfen (A284)

Die WooCommerce-Bestellung speichert die Pass-Captain-Bestellnummer (`_wpcap_core_order_id`). Diese Verknüpfung
wird bei jeder Verwendung gegengeprüft (`OrderAdapter::linked_core_id()` / `wc_order_for_core()`): Der
Idempotenzschlüssel der Pass-Captain-Bestellung muss aus der WooCommerce-Bestellnummer und einem Checkout-Versuch
entstanden sein. Zeigt eine Bestellung auf eine fremde Bestellung (etwa nach Deinstallation mit Datenlöschung und
Neuinstallation, wenn die Nummern neu beginnen), wird die Verknüpfung ignoriert und beim nächsten Checkout/Zahlungseingang
ersetzt; die fremde Bestellung wird weder storniert noch erstattet.
Umgekehrt speichert die Pass-Captain-Bestellung die WooCommerce-Bestellnummer in `provider_reference`
(`woocommerce:<ID>`, A445): Notizen zu Terminabsagen, Umtausch-Differenzen und die Datenschutz-Löschung finden die
WooCommerce-Bestellung damit direkt (ebenfalls gegengeprüft) statt per Metadatensuche; nur ältere Bestellungen ohne
diesen Eintrag werden noch über `_wpcap_core_order_id` gesucht.
