# Verkaufsmodelle: Eigenhändler und Vermittler

Pass Captain unterstützt je Veranstalter eines von zwei Verkaufsmodellen. Das Modell entscheidet,
**wer** gegenüber den Ticketkäufern leistet und Rechnungen ausstellt und **welche Belege** die Plattform
monatlich mit dem Veranstalter austauscht.

> **Wichtig:** Diese Seite beschreibt die technische Umsetzung und die Rechtsgrundlagen, an denen sie
> sich orientiert. Sie ersetzt keine Steuerberatung. Wahl des Modells, Vertragsgestaltung und
> Belegtexte sind vor dem Produktivbetrieb mit der Steuerberatung abzustimmen (offene Fragen siehe unten).

## Überblick

| | Eigenhändler (`own_name`, Standard) | Vermittler (`agent`) |
|---|---|---|
| Verkauf an Kunden | Plattform im eigenen Namen (für Rechnung des Veranstalters) | Plattform im Namen und für Rechnung des Veranstalters |
| Kundenrechnung | Plattform als Rechnungssteller, Nummernkreis der Plattform (`WPC-…`) | **Veranstalter** als Rechnungssteller, eigener Nummernkreis je Veranstalter (`TAG-…` bzw. `V{ID}-…`), Zusatz „Vermittelt durch {Plattform}“ |
| Rechnungskorrekturen | Serie der Plattform (`RK-…`, Bestandsinstallationen weiter `GS-…`) | Serie des Veranstalters (`{Präfix}-K-…`) |
| USt auf Ticketumsatz schuldet | Plattform | Veranstalter |
| Monatlicher Beleg an Veranstalter | **Gutschrift** (Teil A, Serie `credit-self`, `GU-…`) + **Rechnung über Plattformgebühren** (Teil B, `PA-…`) + Verrechnung (Teil C) | **Provisionsrechnung** (`PA-…`) + informative Aufstellung der vereinnahmten Ticketerlöse |
| Events ohne Veranstalter | immer Eigenhändler (Plattform verkauft) | – |

Einstellung: *Pass Captain → Veranstalter → (Veranstalter) → Verkaufsmodell und Rechnungsangaben*.
Die Liste der Veranstalter zeigt das Modell und markiert unvollständige Rechnungsangaben; die
Bestellansicht zeigt das Verkaufsmodell bzw. den Rechnungssteller der Bestellung.

## Rechtsgrundlagen (Orientierung)
### Eigenhändler / Leistungskommission

- **DE:** § 3 Abs. 11 UStG (Dienstleistungskommission): Wer im eigenen Namen für fremde Rechnung eine
  sonstige Leistung besorgt, wird so behandelt, als hätte er sie selbst erhalten und erbracht. Es liegen
  zwei Leistungen vor: Veranstalter → Plattform und Plattform → Kunde.
- **AT:** § 3a Abs. 4 UStG (Besorgungsleistung), gleiche Wirkung.
- Die Plattform stellt die Kundenrechnungen aus (bisheriges Verhalten).
- Über die Leistung des Veranstalters an die Plattform rechnet die Plattform mit einer **Gutschrift**
  ab: § 14 Abs. 2 Satz 2 UStG (Abrechnung durch den Leistungsempfänger, vorherige Vereinbarung
  erforderlich), Pflichtangabe „Gutschrift“ nach § 14 Abs. 4 Satz 1 Nr. 10 UStG; AT: § 11 Abs. 7 UStG.
  Der Begriff „Gutschrift“ ist für dieses Abrechnungsverfahren reserviert; Korrekturen von
  Kundenrechnungen heißen im Plugin „Rechnungskorrektur“.
- Die Plattformgebühr (Provision und Ticketgebühren) wird separat in Rechnung gestellt (Teil B).

### Vermittler / Agentur

- Die Plattform vermittelt im fremden Namen; die Leistung an den Kunden erbringt der Veranstalter.
  Die Kundenrechnung muss den Veranstalter als leistenden Unternehmer ausweisen (§ 14 Abs. 4 Nr. 1, 2
  UStG: Name, Anschrift, USt-IdNr. oder Steuernummer) und eine fortlaufende Nummer aus einem
  Nummernkreis **des Veranstalters** tragen (§ 14 Abs. 4 Nr. 4 UStG). Die Plattform darf die Rechnung im
  Auftrag ausstellen (§ 14 Abs. 2 Satz 4 UStG).
- Die Plattform erbringt nur ihre Vermittlungsleistung an den Veranstalter und stellt diese mit der
  **Provisionsrechnung** in Rechnung.
- **Reverse Charge**: Ist der Veranstalter Unternehmer in einem anderen EU-Mitgliedstaat und hat er
  eine gültige USt-IdNr., liegt der Leistungsort der Vermittlungsleistung (B2B-Grundregel) beim
  Veranstalter; die Steuer schuldet der Leistungsempfänger. Rechtsgrundlagen: § 3a Abs. 2, § 13b Abs. 1,
  Abs. 5 UStG, § 14a Abs. 1, 5 UStG (Hinweis „Steuerschuldnerschaft des Leistungsempfängers“); Art. 44,
  196 MwStSystRL; AT: § 3a Abs. 6, § 19 Abs. 1 UStG. Die Rechnung enthält dann keine USt, beide
  USt-IdNrn. und den Hinweis **„Steuerschuldnerschaft des Leistungsempfängers / Reverse Charge“**.
  Bei innergemeinschaftlichen B2B-Dienstleistungen ist eine Zusammenfassende Meldung abzugeben (§ 18a UStG).

## Was das Plugin tut
### Veranstalter-Felder

| Feld | Verwendung |
|---|---|
| Verkaufsmodell | `own_name` (Standard) oder `agent` |
| Rechtlicher Name | Firmenname auf Rechnungen/Gutschriften (sonst der Anzeigename) |
| Rechnungsanschrift, USt-IdNr. | aus den Stammdaten |
| Land (ISO) | Reverse-Charge-Prüfung; leer = Land der Plattform |
| Steuernummer | Pflichtangabe, wenn keine USt-IdNr. vorhanden ist |
| USt-IdNr. qualifiziert bestätigt am | Dokumentation der Prüfung (BZSt/VIES); ohne Datum warnt die Admin-Ansicht |
| Präfix Rechnungsnummern | nur Buchstaben/Ziffern, eindeutig, nicht gleich den Plattform-Präfixen; leer = `V{ID}` |
| Kleinunternehmer + Hinweistext | keine USt auf Veranstalter-Belegen; Standardtext nur für DE (§ 19 UStG) und AT (§ 6 Abs. 1 Z 27 UStG); für alle anderen Länder ist ein eigener Text Pflicht (Speichern wird sonst abgelehnt, `wpcap_small_business_note_required`); eigener Text hat Vorrang |

Plattformdaten (Einstellungen → Rechnungssteller): Name, Anschrift, USt-IdNr., **Steuernummer**,
**Land** (Standard DE) und **Kleinunternehmer** mit optionalem Hinweistext. Ist die Plattform selbst
Kleinunternehmer, tragen ihre Rechnungen (Eigenhändler-Modell und Plattform-Events) den Hinweis
(leer = Standardtext, nur für DE und AT), und eine Rechnung wird verweigert, solange die Bestellung
Umsatzsteuer enthält (`wpcap_invoice_small_business_vat`; die Meldung nennt § 14c UStG nur bei Land DE) –
Ticketarten dann mit 0 % anlegen.

**Kleinunternehmer außerhalb von DE/AT (Entscheidung D10, 08.12.2026, Rechtsprüfung):** Es gibt keinen
Standardtext; beim Speichern (Einstellungen → Rechnungssteller, Veranstalter-Formular) ist ein eigener
Hinweis Pflicht. Rechnungen und Gutschriften drucken nie den Text eines anderen Landes. Bestehende
Installationen, die vorher ohne Text gespeichert hatten, behalten ihre Daten; ihre Belege tragen dann keinen
Hinweis, und ein Admin-Hinweis „Rechtstexte fehlen“ nennt Plattform bzw. Veranstalter. Ein Veranstalter ohne
Text bleibt bearbeitbar, solange Kleinunternehmer, Hinweis und Land nicht mitgesendet werden.

**Kleinunternehmer schon beim Anlegen und im Checkout:** Maßgeblich ist der Rechnungssteller der Tickets
(Vermittler-Veranstalter: dessen Feld „Kleinunternehmer“; Eigenhändler-Veranstalter und Events ohne
Veranstalter: die Plattform-Einstellung `seller_small_business`).

- Ticketart speichern (Event-Formular, „Event anlegen“ mit der ersten Ticketart, CSV-Import) mit einem
  Steuersatz > 0 % wird mit Feldfehler abgelehnt (`wpcap_type_small_business_vat`, Feld `tax_rate`); ergibt
  erst ein aktives Steuerprofil der Steuerklasse einen Satz > 0 %, nennt der Fehler das Feld `tax_class`.
- Der eigene Checkout (auch Abendkasse, Partner-API) lehnt Bestellungen ab, deren Positionen oder
  Servicegebühr Umsatzsteuer tragen würden (`wpcap_checkout_failed`, `reason` = `small_business_vat`,
  HTTP 409, neutrale Meldung für Käufer, Log-Eintrag mit den Ticketarten) – statt eine bezahlte Bestellung
  anzulegen, für die keine Rechnung ausgestellt werden darf. Bestellungen externer Systeme (WooCommerce,
  Adapter) sind dort schon bezahlt und behalten ihre Steuer.
- Bestehende Ticketarten mit > 0 % (angelegt vor dem Update oder vor dem Setzen des Kennzeichens bzw. der
  Zuordnung zum Veranstalter) werden **nicht** automatisch geändert: Website-Zustand zeigt sie als
  kritischen Test „Ticketarten mit Umsatzsteuer bei Kleinunternehmern“ (aktive Ticketarten kommender
  Termine), dazu der Hinweis auf den Plugin-Seiten. Bereits verkaufte Bestellungen mit USt werden wie
  bisher bei der Rechnungsstellung abgelehnt.

### Kundenrechnungen

- Rechnungssteller wird bei der Ausstellung ermittelt: Gehören alle Tickets einer Bestellung zu Events
  eines Vermittler-Veranstalters, wird die Rechnung im Namen dieses Veranstalters ausgestellt (Schnappschuss
  der Veranstalterdaten, Nummer aus der Serie `invoice-org-{ID}`, Präfix des Veranstalters). Sonst stellt
  die Plattform aus (Eigenhändler-Veranstalter, Events ohne Veranstalter).
- **Vertragspartner im Checkout:** Bei Events eines Vermittler-Veranstalters zeigen die Hinweise unter dem
  Bestellbutton „Vertragspartner: {Veranstalter}, {Anschrift}“ (rechtlicher Name, sonst Anzeigename;
  Rechnungsanschrift). Dieselbe Zeile steht in der Bestellübersicht (Bestellportal), in der Ticket-Mail und
  in der Mail mit dem Bestellzugang (Platzhalter `{contract_partner}`, im Eigenhändler-Modell leer; eigene
  Mailvorlagen müssen den Platzhalter selbst aufnehmen). Im Checkout gelten die aktuellen Veranstalterdaten;
  beim Anlegen der Bestellung werden Name, Anschrift, USt-IdNr., Steuernummer und Land festgeschrieben
  (Entscheidung D3, § 312f BGB; Tabelle `wpcap_partner_order_snapshots`). Bestellportal und
  `{contract_partner}` zeigen diesen Schnappschuss, auch wenn der Veranstalter später seine Daten oder sein
  Verkaufsmodell ändert. Bestellungen von vor dieser Änderung (ohne Schnappschuss) zeigen wie bisher die
  aktuellen Veranstalterdaten.
- Der Beleg enthält „Vermittelt durch {Plattform}, {Anschrift} (USt-IdNr.)“ und den Hinweis, dass die
  Plattform im Namen und für Rechnung des Veranstalters handelt.
- **Gemischte Bestellungen** (Vermittler-Veranstalter zusammen mit anderen Veranstaltern oder
  Plattform-Events) werden im Plugin **nie zu einer Bestellung**:
  - Der eigene Checkout lehnt solche Warenkörbe ab („Bitte für jeden Veranstalter separat bestellen“).
    Abschaltbar mit dem Filter `wpcap_refuse_mixed_seller_orders` (nicht empfohlen).
  - WooCommerce: Standard ist Ablehnen schon beim Hinzufügen zum Warenkorb (klassisch und Store API);
    alternativ lässt sich einstellen, dass je Rechnungssteller eine eigene Pass-Captain-Bestellung mit
    eigener Rechnung entsteht. Aufteilungsregeln für Gutscheine, Gebühren, Versand und Rundung:
    docs/WOOCOMMERCE.md, „Mehrere Rechnungssteller im Warenkorb“.
  - Bestehende gemischte Bestellungen (z. B. vor dem Update oder vor einem Modellwechsel angelegt) werden
    bei der Rechnungsstellung mit einer klaren Fehlermeldung abgelehnt (`wpcap_invoice_mixed_sellers`,
    HTTP 409, Audit-Eintrag `invoice_refused`); die Bestellansicht zeigt den Hinweis. Keine Nummer wird
    verbraucht. Diese Rechnungen sind außerhalb des Plugins je Veranstalter zu erstellen oder die
    Bestellung ist zu stornieren und getrennt neu anzulegen.
- Weitere Ablehnungsgründe (ohne Nummernverbrauch): Veranstalter ohne Anschrift oder ohne
  USt-IdNr./Steuernummer (`wpcap_invoice_organizer_incomplete`); Kleinunternehmer-Veranstalter mit
  Ticketarten mit USt-Satz > 0 % (`wpcap_invoice_small_business_vat`, sonst unberechtigter Steuerausweis
  nach § 14c UStG).
- Rechnungskorrekturen folgen immer dem Rechnungssteller und Nummernkreis der korrigierten Rechnung.
- Rechnungskorrekturen schlüsseln Netto/USt/Brutto je Steuersatz auf: Der Korrekturbetrag und die
  USt werden auf die Bestellpositionen der Erstattung verteilt (erstattete Tickets mit dem bezahlten
  Positionsbrutto nach Rabatt, reine Betragserstattungen über alle Positionen; Restcent-Verteilung
  nach größtem Rest) und mit dem Beleg gespeichert (`wpcap_credit_notes.rates`). Belege von vor
  Schema 3.8.3 werden bei der Anzeige identisch berechnet. Der Buchhaltungsexport enthält je
  Rechnungskorrektur eine Zeile je Steuersatz (Belegart `Rechnungskorrektur`).
- Der Buchhaltungsexport (Spalten und Zeilenarten: [OPERATIONS.md](OPERATIONS.md#buchhaltungsexport)) enthält die Spalten `Verkaufsmodell` und `Rechnungssteller`. Belege im Modell
  Vermittler sind **keine Umsätze der Plattform** und in der Buchhaltung der Plattform als
  fremde Belege (Durchlaufposten/Verrechnungskonto Veranstalter) zu behandeln.
- Ausgestellte Rechnungen sind unveränderlich; spätere Änderungen am Veranstalter wirken nur auf neue
  Rechnungen.

### Monatliche Abrechnung

Der Belegtyp wird beim Abschließen festgeschrieben (Spalte `document_type`, Schnappschuss von Plattform
und Veranstalter):

**Vermittler – Provisionsrechnung (`commission_invoice`)**

- Rechnungssteller Plattform, Empfänger Veranstalter, Nummer aus Serie `partner` (`PA-…`).
- Positionen: Provision (x % vom Netto-Ticketumsatz), Ticketgebühren, Nettobetrag, USt (Satz laut
  Veranstalter) oder Reverse Charge (0 € USt + Hinweis), Rechnungsbetrag; Leistungszeitraum = Monat.
- Darunter eine als „keine Rechnung“ gekennzeichnete **informative Aufstellung** der im Namen des
  Veranstalters vereinnahmten Ticketerlöse und des Auszahlungsbetrags
  (`vereinnahmt brutto − Provisionsrechnung brutto`).

**Eigenhändler – Gutschrift + Gebührenrechnung (`self_billing`)**

- **Teil A – Gutschrift `GU-…`** (eigener lückenloser Nummernkreis `credit-self`, Präfix einstellbar):
  leistender Unternehmer = Veranstalter (Name, Anschrift, USt-IdNr./Steuernummer), Aussteller und
  Leistungsempfänger = Plattform, Hinweis auf das Gutschriftsverfahren, Leistung und Leistungszeitraum,
  Netto/USt/Brutto **je Steuersatz** (Netto-Ticketumsatz nach Erstattungen, USt zum selben Satz).
  Keine USt bei Kleinunternehmern (mit Hinweistext) oder wenn der Veranstalter in einem anderen
  EU-Staat ansässig ist und die Plattform eine USt-IdNr. hat (Reverse Charge, Hinweis).
- **Teil B – Rechnung `PA-…` über Plattformgebühren** (Provision + Ticketgebühren, USt oder Reverse Charge).
- **Teil C – Verrechnung:** Gutschriftsbetrag − Rechnungsbetrag = Auszahlungsbetrag (negativ =
  Forderung an den Veranstalter).
- Abschließen wird verweigert, solange beim Veranstalter Anschrift oder USt-IdNr./Steuernummer fehlen
  (`wpcap_settlement_supplier_incomplete`, keine Nummer verbraucht).

Für beide gilt außerdem (Entscheidungen der Inhaberin vom 07.12.2026):

- **Leistungszeitraum (PASS-INV-15):** Kopf des Dokuments, Gutschrift (Teil A) und Gebührenrechnung nennen den
  abgerechneten Monat als Datumsbereich („Leistungszeitraum: 01.11.2026 – 30.11.2026“, Datumsformat der Belege);
  die CSV hat die Zeile „Leistungszeitraum“ mit Beginn und Ende (`Y-m-d`), die Beleg-API `service_period`
  (`Settlements::service_period()`). Nachträge und Korrekturen aus Vorperioden behalten ihre Ursprungsperiode.
- **No-Show-Gebühren (E18-3):** Zahlungsbestellungen von No-Show-Gebühren sind kein Ticketumsatz und nie
  Positionen (keine Provision, keine Ticketgebühr, nicht im Auszahlungsbetrag). Sie stehen als eigene Zeile im
  Dokument („No-Show-Gebühren: … nicht in den Beträgen … dieser Abrechnung enthalten“), als eigener CSV-Abschnitt
  und in `totals.noshow_fees`. Steuerliche Behandlung und Weitergabe an den Veranstalter sind offen (E18-2).

Für beide gilt: Nummern werden in derselben Datenbank-Transaktion wie das Abschließen reserviert
(lückenlos je Serie und Jahr, Rollback bei Fehler), Gutschrifts- und Belegnummern sind per
Unique-Index eindeutig, abgeschlossene/ausgezahlte Belege können nicht neu berechnet, erneut
abgeschlossen oder gelöscht werden. Ein späterer Wechsel des Verkaufsmodells oder der Konditionen wirkt
nur auf Entwürfe und künftige Abrechnungen. Vor dem Update abgeschlossene Abrechnungen bleiben
unverändert („Veranstalter-Abrechnung“, `document_type` leer).

### Nummernkreise

| Serie | Präfix (Beispiel) | Beleg |
|---|---|---|
| Jahreszähler `wpcap_invoice_sequences` | `WPC-2026-000001` | Kundenrechnung der Plattform |
| `credit` | `RK-2026-000001` | Rechnungskorrektur der Plattform (Präfix einstellbar; vor Schema 3.8.3 Standard `GS`) |
| `invoice-org-{ID}` | `TAG-2026-000001` / `V7-2026-000001` | Kundenrechnung im Namen des Veranstalters |
| `credit-org-{ID}` | `TAG-K-2026-000001` | Rechnungskorrektur im Namen des Veranstalters |
| `partner` | `PA-2026-000001` | Provisionsrechnung / Rechnung über Plattformgebühren |
| `credit-self` | `GU-2026-000001` | Gutschrift (Gutschriftsverfahren) |

Die Spalte `series` der Tabelle `wpcap_document_sequences` wurde auf 40 Zeichen erweitert (Schema 3.5.0).

## Länder-Steuerprofile (Steuerprüfung)

Seit Schema 3.9.2 (A115) kann der Umsatzsteuersatz eines Tickets aus einem **Steuerprofil** je Land
und Steuerklasse kommen statt aus dem Feld „Steuersatz“ der Ticketart.

- **Leistungsort:** Für Eintrittsberechtigungen ist das Land der Veranstaltung maßgeblich
  (Art. 53/54 MwStSystRL, § 3a Abs. 3 Nr. 5 UStG). Jeder Termin hat dafür das Feld
  **„Veranstaltungsland“** (ISO-Code); leer = Land des Rechnungsstellers (Einstellungen →
  Rechnungssteller → Land).
- **Auflösung je Bestellposition:** Hat die Ticketart eine **Steuerklasse** (z. B. `culture`) und gibt
  es für (Veranstaltungsland, Steuerklasse) ein **aktives** Profil, dessen Gültigkeit
  (`gültig ab`/`gültig bis`, einschließlich, Datum in der Zeitzone der Website) den Verkaufstag
  enthält, gilt dessen Satz. Sonst gilt wie bisher der Satz der Ticketart – bestehende Installationen
  ändern sich also erst, wenn Ticketarten eine Steuerklasse bekommen und ein Profil aktiviert wird.
- **Nachvollziehbarkeit:** Die Bestellposition speichert neben `tax_rate_bp` die Quelle
  (`tax_source`: `profile`, `ticket_type` oder `external` für vom Kanal vorgegebene Steuer), Profil-ID,
  Profilversion und Land. Die Bestellansicht zeigt das unter dem Steuersatz. Rechnungen,
  Rechnungskorrekturen (Aufstellung je Steuersatz), Buchhaltungsexport, Berichte, Z-Bericht und
  Veranstalterabrechnungen lesen ausschließlich den gespeicherten Satz der Position: Ein späteres
  Außerkraftsetzen oder eine neue Profilversion ändert verkaufte Bestellungen nicht.
- **Steuerprüfung (Menü Finanzen & Auswertung → Steuerprüfung):** Profile entstehen als **Entwurf**
  (Admin-Seite oder `POST /pass-captain/v1/tax-profiles`). Aktivieren kann nur, wer Finanzrechte
  hat (`wpcap_view_finance`, z. B. Rolle „Finanzbuchhaltung“, oder Administration), nach Bestätigung
  der Prüfung und mit optionalem Prüfvermerk. **Vier-Augen-Prinzip** (Einstellung
  „Vier-Augen-Prinzip für Steuerprofile“, Standard an): Wer den Entwurf angelegt oder zuletzt
  bearbeitet hat, darf ihn nicht selbst aktivieren; Administratoren sind ausgenommen (wie bei der
  Gästeliste). Ein zweites aktives Profil für dasselbe Land und dieselbe Steuerklasse mit
  überlappendem Zeitraum wird abgelehnt. Aktive Profile werden nicht bearbeitet, sondern außer Kraft
  gesetzt und durch eine neue Version ersetzt. Anlegen, Bearbeiten, Aktivieren, abgelehnte Prüfungen
  und Außerkraftsetzen stehen im Audit-Log (`tax_profile_*`).
- **Geltungsbereich:** eigener Checkout, Abendkasse (auch Katalog), Partner-API (auch Netto-Preislisten
  und Katalog), Wartelisten-Angebote, Ticketumtausch und Gutscheineinlösungen.
  **WooCommerce-Bestellungen** verwenden die Steuereinstellungen von WooCommerce; die Profile gelten
  dort nicht (Position mit dem Satz der Ticketart). Andere Kanäle können über den Filter
  `wpcap_tax_profiles_apply` ausgenommen werden (docs/HOOKS.md).
- Die Seite zeigt außerdem, welche Steuerklassen kommende Termine verwenden und ob heute ein Profil
  greift – ohne Profil gilt der Satz der Ticketart.

## Auszahlungsmodell: Belege, Geldfluss und Verantwortung (technisch)

Dieser Abschnitt beschreibt, **was das Plugin technisch abbildet** – wer welchen Beleg erhält, über welches
Konto das Geld läuft und wo das Plugin endet. Er trifft keine rechtliche oder steuerliche Aussage; ob ein
Modell für einen konkreten Betrieb zulässig ist und wer wofür haftet, regeln die Verträge des Betreibers
und die Beratung (siehe oben).

### Wer stellt welche Belege aus

| Beleg | Eigenhändler (`own_name`) | Vermittler (`agent`) |
|---|---|---|
| Kundenrechnung je Pass-Captain-Bestellung | Plattform (Serie der Plattform) | Veranstalter (Serie `invoice-org-{ID}`, ausgestellt durch die Plattform im Namen des Veranstalters) |
| Rechnungskorrektur bei Erstattung | Plattform (`credit`) | Veranstalter (`credit-org-{ID}`) |
| Monatsbeleg Plattform ↔ Veranstalter | Gutschrift (`credit-self`) + Gebührenrechnung (`partner`) | Provisionsrechnung (`partner`) + informative Aufstellung |
| Gebühren/Versand einer WooCommerce-Bestellung | Shopbetreiber in WooCommerce (nicht Pass Captain) | Shopbetreiber in WooCommerce (nicht Pass Captain) |

Eine Pass-Captain-Bestellung hat genau einen Rechnungssteller. Gemischte WooCommerce-Warenkörbe werden
abgelehnt oder je Rechnungssteller aufgeteilt (docs/WOOCOMMERCE.md, „Mehrere Rechnungssteller im
Warenkorb“); jede Teilbestellung erhält die Belege ihres Rechnungsstellers.

### Geldfluss

1. **Zahlung der Kundschaft:** Alle Zahlungen laufen über die Zahlungsanbieter-Konten, die der Betreiber im
   Plugin bzw. in WooCommerce hinterlegt hat (Stripe, PayPal, Mollie, WooCommerce-Zahlarten, Kasse). Das
   Plugin kennt **ein** Händlerkonto je Anbieter; es gibt keine Aufteilung der Zahlung auf mehrere
   Empfänger (kein „Split Payment“, keine Marktplatz-Unterkonten). Auch bei Vermittler-Veranstaltern geht
   der Kundenbetrag zunächst auf dem Konto des Betreibers ein (Inkasso für den Veranstalter).
2. **Erfassung:** Je Pass-Captain-Bestellung werden Bruttobetrag, USt je Position und Erstattungen
   gespeichert; bei aufgeteilten WooCommerce-Bestellungen je Teilbestellung nach den Aufteilungsregeln.
3. **Erstattungen:** Die Auszahlung an die Kundschaft führt der Zahlungsanbieter bzw. WooCommerce aus. Das
   Plugin bucht sie im Erstattungsjournal der betroffenen (Teil-)Bestellung, erzeugt die
   Rechnungskorrektur des jeweiligen Rechnungsstellers und berücksichtigt sie in der Abrechnung des
   Veranstalters (im selben Monat als „Erstattung“, nach einem abgeschlossenen Monat als „Korrektur
   Erstattung (Vorperiode)“ im nächsten).
4. **Monatsabrechnung:** Pro Veranstalter und Monat berechnet das Plugin Ticketumsatz nach Erstattungen,
   Plattformgebühr (Provision + Ticketgebühren inkl. USt bzw. Reverse Charge) und den
   **Auszahlungsbetrag** (= Ticketumsatz brutto − Plattformgebühr brutto; negativ = Forderung an den
   Veranstalter). Der Beleg wird beim Abschließen nummeriert und eingefroren.
5. **Auszahlung:** findet **außerhalb des Plugins** statt (Überweisung durch den Betreiber). Das Plugin
   speichert nur den Status „Ausgezahlt“ mit Referenz (`Settlements::mark_paid()`); es löst keine
   Zahlungen aus (das Feld „Auszahlung (z. B. IBAN, BIC, Kontoinhaber)“ am Veranstalter ist nur
   Information für den Betreiber). Es wird verschlüsselt gespeichert (`Security\Vault`, an den
   Veranstalter gebunden), im Admin nur gekürzt angezeigt (letzte 4 Zeichen der IBAN) und nur im
   CSV-Export der Abrechnung für Finanzen/Admins vollständig ausgegeben (Zeile „Auszahlungskonto“;
   verknüpfte Veranstalter-Benutzer sehen dort nur die gekürzte Form). Nie im Druckbeleg, in der
   Partner-API oder anderen Exporten, siehe `docs/SECURITY.md`.

### Verantwortung je Modell – was das Plugin abbildet

| Thema | Eigenhändler | Vermittler |
|---|---|---|
| Vertragspartner der Kundschaft laut Belegen | Plattform | Veranstalter („Vermittelt durch …“) |
| Steuerausweis auf Kundenrechnungen | Plattform (Satz der Ticketart) | Veranstalter (Satz der Ticketart; Kleinunternehmer 0 %) |
| Erstattungsbeträge im Plugin | gebucht auf die Bestellung der Plattform, Weitergabe an den Veranstalter über die Abrechnung | gebucht auf die Bestellung des Veranstalters, Verrechnung über die Abrechnung |
| Einbehalt der Plattform | Gebührenrechnung, verrechnet mit der Gutschrift | Provisionsrechnung, verrechnet mit dem vereinnahmten Betrag |
| Rückforderungen (negativer Auszahlungsbetrag) | als Forderung ausgewiesen, Einzug außerhalb des Plugins | als Forderung ausgewiesen, Einzug außerhalb des Plugins |

Nicht abgebildet und Sache des Betreibers: Vertragsgestaltung, Treuhand-/Kundengeldkonten,
Zahlungsdienste-Aufsicht für das Inkasso fremder Gelder, Durchführung und Fristen der Auszahlungen,
Mahnwesen, Buchhaltung außerhalb des Exports sowie fiskalische Belege.

## Pflichten des Betreibers

1. **Verträge mit Veranstaltern**, die das gewählte Modell eindeutig festlegen (Kommissions- bzw.
   Vermittlungsvertrag, Auftreten gegenüber Kunden, Inkassovollmacht, Abrechnungsrhythmus,
   Behandlung von Erstattungen). Das Auftreten im Shop (AGB, Impressum, Checkout-Hinweise, Ticket- und
   Bestelltexte) muss zum Modell passen – beim Vermittler muss für Kunden erkennbar sein, dass der
   Vertrag mit dem Veranstalter zustande kommt.
2. **Gutschriftsvereinbarung** (Eigenhändler): Das Gutschriftsverfahren setzt eine vorherige
   Vereinbarung mit dem Veranstalter voraus (§ 14 Abs. 2 Satz 2 UStG; AT § 11 Abs. 7 UStG). Der
   Veranstalter kann einer Gutschrift widersprechen; dann verliert sie ihre Wirkung als Rechnung.
3. **Rechnungsausstellung im Auftrag** (Vermittler): schriftliche Vereinbarung, dass die Plattform
   Rechnungen im Namen des Veranstalters ausstellt, inkl. Nummernkreis-Präfix und Übermittlung der
   Belege an den Veranstalter (Aufbewahrungspflicht liegt beim Veranstalter).
4. **USt-IdNr.-Prüfung**: USt-IdNrn. ausländischer Veranstalter qualifiziert bestätigen (BZSt bzw.
   VIES), Ergebnis aufbewahren und das Prüfdatum im Veranstalter erfassen. Das Plugin prüft nur das
   Format; Reverse Charge wird angewendet, sobald das Format zum Land passt.
5. **Stammdaten aktuell halten** (rechtlicher Name, Anschrift, Steuernummer/USt-IdNr.,
   Kleinunternehmerstatus) – Belege übernehmen die Daten als unveränderlichen Schnappschuss.
6. **Steuersätze der Ticketarten** passend zum Modell und Veranstalter pflegen (Kleinunternehmer: 0 %);
   bei Steuerprofilen Satzänderungen rechtzeitig als neue Version anlegen und prüfen lassen.
7. **Zusammenfassende Meldung** und Umsatzsteuer-Voranmeldung für Reverse-Charge-Leistungen;
   Buchung der Vermittler-Erlöse als fremde Gelder.
8. **E-Rechnung:** Ab 2025/2027/2028 gelten in DE gestaffelte Pflichten zur E-Rechnung im B2B-Bereich
   (§ 14 Abs. 1 UStG n. F.). Die HTML/PDF-Belege des Plugins sind keine strukturierten E-Rechnungen
   (XRechnung/ZUGFeRD) – Gutschriften, Provisions- und Gebührenrechnungen an Veranstalter sind B2B.

## Offene Fragen für die Steuerberatung

- Ist die Bemessungsgrundlage der Gutschrift (Eigenhändler) der volle Netto-Ticketumsatz mit separater
  Gebührenrechnung (so umgesetzt) oder – üblicher bei der Leistungskommission – der um die Provision
  gekürzte Betrag (dann keine separate Provisionsrechnung)?
- Leistungsort bei Eintrittsberechtigungen: B2B-Eintrittsberechtigungen sind am Veranstaltungsort
  steuerbar (§ 3a Abs. 3 Nr. 5 UStG / Art. 53 MwStSystRL). Reverse Charge in der Gutschrift wird derzeit
  nach Sitz des Veranstalters ermittelt, nicht nach Veranstaltungsort – bei Events im Ausland ggf.
  Registrierungspflicht im Veranstaltungsland.
- Vermittlungsleistungen im Zusammenhang mit Eintrittsberechtigungen: gilt für die Provision die
  B2B-Grundregel (§ 3a Abs. 2) oder ein Sondertatbestand?
- Reicht ein formaler Check plus Prüfdatum, oder soll Reverse Charge erst nach eingetragener
  qualifizierter Bestätigung greifen?
- Erledigt (Schema 3.8.3): Rechnungskorrekturen der Plattform tragen für neue Installationen das
  Präfix `RK` und heißen im Buchhaltungsexport, in Berichten und in der Erstattungsmail
  „Rechnungskorrektur“ (nicht „Gutschrift“, Verwechslung mit § 14 Abs. 2 Satz 2 UStG). Bestehende
  Installationen behalten ihr bisheriges Präfix (ohne gespeicherte Einstellung wird `GS` fest
  eingetragen); ausgestellte Belege werden nicht umnummeriert. Rechnungskorrekturen weisen Netto, USt
  und Brutto je Steuersatz aus (Druckansicht, PDF, Buchhaltungsexport mit einer Zeile je Satz).
- Negative Monatswerte (mehr Erstattungen als Verkäufe): Gutschrift mit negativem Betrag oder
  Korrekturbeleg zu einer früheren Gutschrift?
- Kleinunternehmer im Eigenhändler-Modell: Wer trägt die USt auf den Kundenumsatz wirtschaftlich
  (umgesetzt: Gutschrift = Netto-Umsatz ohne USt)?
- Österreich: Formulierung der Hinweise (Kleinunternehmer § 6 Abs. 1 Z 27 UStG, Reverse Charge
  § 19 Abs. 1 UStG) und Anforderungen an Gutschriften nach § 11 Abs. 7, 8 UStG.

## Verkaufsregeln im Checkout

Unabhängig vom Verkaufsmodell gelten im Checkout (`Orders::create()`) die folgenden Regeln. Code:
`src/Sales/`, Modul `Modules/SalesRules`, Tabellen `wpcap_price_rules`, `wpcap_buyer_limits`,
Einwilligungen im Protokoll `wpcap_consent_log` (seit Schema 3.18.9, E-17; vorher `wpcap_consents`, Kernschema 3.8.0). Steuern: siehe [TAX-PROFILES.md](TAX-PROFILES.md).

### Automatische Preisregeln

*Event bearbeiten → „Automatische Preisregeln“* (Terminserien zusätzlich unter „Serientermine“).

- Arten: **Frühbucher** (Buchung vor einem Zeitpunkt), **Last-Minute** (ab X Stunden vor Beginn),
  **Nachfrage** (ab X % verkauft oder reserviert), **Wochentag/Zeitfenster** (Beginn des Termins in
  Ortszeit). Preis fest (brutto) oder prozentual zum gespeicherten Preis (kaufmännisch gerundet).
- Geltungsbereich: ganzes Event, ein Termin, eine Ticketart und/oder Ticketarten eines Namens.
- Grenzen (UTC verglichen): Frühbucher gilt solange `jetzt < bis`; Last-Minute ab `Beginn − Stunden`
  (inklusive); Nachfrage ab `verkauft % ≥ Schwelle` (bezahlte Einheiten + aktive Reservierungen
  anderer Bestellungen gegen das Kontingent der Ticketart, sonst des Termins); Zeitfenster „von“
  inklusive, „bis“ exklusive, `von > bis` geht über Mitternacht.
- Von allen passenden Regeln – Event- und Serienregeln gemeinsam – gewinnt die **höchste Priorität**
  (Standard: Last-Minute 40, Nachfrage 30, Frühbucher 20, Wochentag 10; Gleichstand: höhere
  Nachfrageschwelle, dann ältere Regel).
- Käufer sehen Bezeichnung, regulären Preis („statt …“) und eine **Erklärung** („Frühbucherpreis: gilt
  bei Buchung bis 01.12.2026 18:00“). Die angewendete Regel wird mit Basis- und Einzelpreis,
  Erklärung und Auswertungszeitpunkt in `wpcap_order_items.line_snapshot.price` gespeichert.
- Regeln wirken serverseitig über `wpcap_ticket_unit_price` (Online-Checkout, Warteliste, Kasse ohne
  Preisvorgabe; WooCommerce nur mit aktivierter Option „Pass-Captain-Preise verwenden“).

### Kampagnencodes und Stapelregeln

*Pass Captain → Kampagnen*. Höchstens drei Codes je Bestellung, angewendet nach Priorität (kleinere
Zahl zuerst) jeweils auf den Restbetrag. Jeder Code wird anteilig auf die Positionen verteilt, für die er
gilt (nach dem, was nach den vorherigen Codes von ihnen übrig ist); genau diese Aufteilung wird mit der
Bestellung gespeichert (`price_snapshot.line_discounts`) und für Zeilen-USt, Rechnung, Erstattungen und
Abrechnungen verwendet. Ein auf eine Ticketart beschränkter Code kann daher höchstens den Restbetrag dieser
Positionen nach den vorherigen Codes abziehen.

- **Kombinierbar** (Standard ja): ein nicht kombinierbarer Code muss allein eingelöst werden; sonst
  Meldung „Der Code … kann nicht mit anderen Codes kombiniert werden.“
- **Auch auf Tickets mit automatischem Preis** (Standard ja): sonst ignoriert der Code Positionen, deren
  Preis aus einer Preisregel stammt.
- **Höchstrabatt je Bestellung** (optional, Betrag): deckelt den Rabatt eines Codes.
- **Maximaler Gesamtrabatt** (Einstellung `max_total_discount_bp`, nur Administratoren, auf der
  Kampagnenseite): Summe aus Preisregel-Ermäßigungen und Codes je Bestellung, bezogen auf die
  regulären Preise; spätere Codes werden zuerst gekürzt, ein Code ohne verbleibenden Rabatt wird mit
  Meldung abgelehnt.
- **Gültigkeitszeitraum** (`starts_at`/`ends_at`): im Formular in Ortszeit der Website, gespeichert in
  UTC. Per REST (`POST /events/{id}/campaigns`) und `Campaigns::create()/update()` nur
  `JJJJ-MM-TT HH:MM:SS` (UTC) oder ISO 8601 mit Offset (`2026-12-01T18:00:00+01:00`, `…Z`); andere
  Formate (`01.12.2026`, `tomorrow`) und ein Ende vor dem Beginn ergeben HTTP 400 mit Feldname
  (`wpcap_invalid_datetime` bzw. `wpcap_campaign_window`, `data.field`).
- **Mindestmenge (Gruppenrabatt)** (`min_quantity`): der Code gilt erst ab so vielen Tickets auf den
  Positionen, für die er gilt; darunter Meldung „Der Code … gilt ab N passenden Tickets.“
- **Einlösungen je Käufer** (`per_buyer_limit`): je Bestell-E-Mail (reservierte und abgeschlossene
  Nutzungen); gezählt mit sperrendem Lesen nach der Zeilensperre der Kampagne, parallele Bestellungen
  derselben Person sehen sich also gegenseitig.
- **Automatisch anwenden** (`auto_apply`): Kampagne ohne Codeeingabe. Passende aktive Kampagnen (Währung,
  Zeitraum, Limit, Event/Ticketart, Mindestmenge, Käuferlimit) werden nach den eingegebenen Codes ergänzt,
  höchstens drei, in Prioritätsreihenfolge; eine nicht passende wird still übergangen. Ein nicht
  kombinierbarer eingegebener Code verhindert automatische Rabatte; eine nicht kombinierbare automatische
  Kampagne gilt nur allein. Nie für WooCommerce/Adapter-Bestellungen und Freikarten. Die Aufteilung auf
  die Positionen, Zeilen-USt, Rechnung und Erstattung laufen wie bei Codes (Geld-Invarianten-Test
  `zzzzz_y3_money_invariants.php`).
- **Einzelcodes** (Kampagne bearbeiten → „Einzelcodes erzeugen“): bis zu 5.000 einmal einlösbare Codes
  (`PRÄFIX-XXXXXXXXXX`, ohne verwechselbare Zeichen) mit den Einstellungen der Vorlage; jede ist eine
  eigene Kampagne mit `usage_limit` 1 und `batch_id` = Vorlage (in der Liste zusammengefasst). Export
  „Codes als CSV“ (Code, Status, eingelöst; formelsicher).

### Versteckte Ticketarten und Freischaltcodes

Ticketart bearbeiten → **Sichtbarkeit** (`ticket_types.visibility`):

- *Öffentlich* (Standard).
- *Nur mit Freischaltcode* (Vorverkauf, Mitglieder, Presse): sichtbar und kaufbar nur mit einem Code aus
  der **Codeliste** der Ticketart (`access_codes`, ein Code pro Zeile, reine Freischaltung ohne Rabatt)
  oder mit einem aktiven Kampagnencode, der genau auf diese Ticketart beschränkt ist (Freischaltung mit
  Rabatt). Käufer geben den Code im Rabattcode-Feld ein oder öffnen den Link `?wpcap_code=CODE`; die
  Eventliste zeigt dann die freigeschalteten Ticketarten (Feld „Freischaltcode“ über der Liste, das
  Rabattcode-Feld ist vorbelegt). REST: `GET /events?code=CODE`.
- *Versteckt*: nie in Listen, nie im öffentlichen Checkout; nur Abendkasse, Freikarten, Wartelisten-Angebote
  und Adapter.

Der **Server prüft** die Freischaltung in jeder öffentlichen Bestellung (`Orders::create()`): versteckte
Ticketarten und gesperrte ohne passenden Code werden als „nicht verfügbar“ abgelehnt. Die Codeliste wird
ohne zusätzliche Abfrage in der Sperrphase geprüft, die Kampagnen-Freischaltung über die gesperrten
Kampagnenzeilen nach der Rabattberechnung. Reine Freischaltcodes werden aus den Rabattcodes entfernt
(auch wenn am Ende nur öffentliche Ticketarten des Termins bestellt werden). Ist ein Code zugleich in der
Codeliste und eine Kampagne, gilt er nur als Freischaltcode.

### Freikarten und Gästeliste

Termin bearbeiten → **Tickets ausstellen** (`Sales\Comps`, Recht `wpcap_manage_orders` bzw. Event
verwalten): Ticketart, Menge und Empfänger oder eine Gästeliste (CSV „Name,E-Mail[,Menge]“, auch `;` oder
Tab, höchstens 500 Zeilen). Jede Person erhält eine eigene Bestellung über `Orders::create()` mit der
vertrauenswürdigen Option `comp`: Preis 0, Zahlungsanbieter `comp`, sofortige Ausstellung mit Ticket-Mail;
keine Kassensitzung, kein Bon, kein Fiskalbeleg (keine Gegenleistung), keine Bedingungen, Rabatte,
Ratenbegrenzung, Käuferlimits, Höchstmenge je Bestellung und kein Online-Verkaufszeitraum (bis zum
Terminende). **Das Kontingent gilt wie beim Verkauf**: eine erschöpfte Ticketart stoppt die übrigen Zeilen
(Meldung mit Anzahl). Pflicht-Teilnehmerfelder dürfen leer bleiben und werden im Bestellportal ergänzt.
Wiederholtes Absenden desselben Formulars stellt nichts doppelt aus (Schlüssel je Zeile). Audit
`comp_tickets_issued`; Berichte filtern „Bestellungen: Verkäufe / Freikarten“ (`channel`).

### Stornoanfragen im Bestellportal

Event bearbeiten → **Stornoanfragen im Bestellportal** (`events.refund_policy`, `Sales\SelfService`):
Frist in Stunden vor Beginn und Bearbeitungsgebühr in % des Ticketwerts. Käufer wählen im Portal gültige,
nicht eingecheckte Tickets bezahlter Bestellungen (nicht WooCommerce, keine Freikarten) und senden die
Anfrage. Sie wird eine normale Erstattung (`Refunds::request()` mit `self_service`), die **immer** auf die
Freigabe unter „Erstattungen“ wartet; erst die Freigabe zahlt über den Anbieter aus, widerruft die Tickets
und stellt die Rechnungskorrektur über den erstatteten Betrag aus. Die Gebühr bleibt einbehalten
(`refunds.deducted_minor`) und wird bei späteren Erstattungen derselben Bestellung nicht ausgezahlt.

Gemeinsamer Einstieg für Sonderfälle: `Sales\SelfService::request( $order, $ticket_ids, array( 'waive_policy' => true, 'reason' => … ) )`
– ohne Frist, ohne Gebühr und ohne Eventregel (z. B. Button „verschobener Termin“).

### Erstattungsvorschau, Abzug und Höchstbetrag

Bestellung → Erstatten: **Betrag berechnen** zeigt vor dem Absenden Wert, Abzug, Erstattung und USt
(`Refunds::preview()`, nichts wird gespeichert). Optional **Abzug** (z. B. Bearbeitungsgebühr) und
**Höchstbetrag** (Kulanz): Erstattung = max(0, Wert − Abzug), gedeckelt auf den Höchstbetrag; die USt wird
anteilig auf den erstatteten Betrag gerechnet, die Rechnungskorrektur weist genau ihn aus; der einbehaltene
Teil steht in `refunds.deducted_minor` und zählt bei der Resterstattung nicht mit.

### Käuferlimits

*Event bearbeiten → „Käuferlimits“*: höchstens N Tickets je Person für das Event, einen Termin oder
eine Ticketart, über alle Bestellungen. Person = Bestell-E-Mail (ohne Groß-/Kleinschreibung), das
angemeldete Kundenkonto (`orders.customer_user_id`, nur native Checkouts) oder beides.

- Gezählt werden bezahlte, nicht erstattete Tickets (abzüglich erstatteter Einheiten) und aktive,
  nicht abgelaufene Reservierungen offener Bestellungen.
- Atomar: Bestellungen derselben Person werden über eine Datenbanksperre (`GET_LOCK` je E-Mail bzw.
  Konto) vor Beginn der Bestell-Transaktion serialisiert; die Prüfung erfolgt in der Transaktion nach
  allen Zeilensperren. Andere Käufer werden nicht ausgebremst (Integrationstest: 8 parallele
  Bestellungen gegen ein Limit von 3 → genau 3 erfolgreich).
- Verspätete Zahlungsbestätigungen abgelaufener Reservierungen (`Orders::confirm_external_payment()`,
  Webhook, WooCommerce, manuelle Bestätigung) werden unter denselben Sperren erneut geprüft: Würde die
  Person damit ein Limit überschreiten, werden keine Tickets ausgestellt; die Bestellung geht wie bei
  fehlendem Kontingent auf „Prüfung nötig“ (`needs_review`/`paid_unallocated`, Admin-Mail „Bezahlte
  Bestellung über dem Käuferlimit“, Audit `payment_unallocated` mit Grund `buyer_limit`). Der Betreiber
  erstattet die Zahlung oder hebt das Limit an und bestätigt die Zahlung erneut.
- Nicht begrenzt: Abendkasse (Türverkauf); Adapter können `skip_buyer_limits` setzen.

### Einwilligungsfelder für Teilnehmer

*Event → Termin → Ticketart → Teilnehmerfelder*, Typ **„Einwilligung (protokolliert)“** mit
Einwilligungstext und Version.

- Checkout: Checkbox mit Text; bei Pflichtfeldern ist die Einwilligung Voraussetzung. Bei der
  Ticketausgabe entsteht je Ticket ein Eintrag „erteilt“ im Einwilligungsprotokoll (`wpcap_consent_log`, dasselbe
  Protokoll wie für Checkboxen mit „Einwilligung“, Entscheidung E-17) mit Textfassung (Text, Version, SHA-256-Hash
  in `wpcap_consent_texts`), Quelle (`checkout`), HMAC-Hash der betroffenen E-Mail (Teilnehmer, sonst Käufer;
  die Adresse selbst wird nicht gespeichert) und Zeitpunkt der Bestellung. Nach dem Commit folgen der Hook
  `wpcap_consent_granted`, der Webhook `consent.granted` und das Connector-Ereignis `consent_granted`.
- Ändert sich der Text, nachdem Einwilligungen erteilt wurden, muss die Version geändert werden;
  bestehende Datensätze behalten ihre Fassung.
- Widerruf im **Bestellportal** (Abschnitt „Einwilligungen“): ein Eintrag „widerrufen“ mit Quelle wird
  angehängt (die Erteilung bleibt), die Antwort wird gelöscht, Audit-Eintrag `consent_withdrawn`. Im Teilnehmerformular
  des Portals sind Einwilligungsfelder nicht änderbar.
- Kasse: dieselbe Checkbox mit Text und Version im Teilnehmerformular; Datensatz wie im Checkout mit
  Quelle `box_office`.
- **Inhaberwechsel** (Zuweisung an eine andere Person, Name einer anderen Person, Ticketübertragung, „Inhaber
  ändern“): **alle** Einwilligungen des Tickets enden (Eintrag „widerrufen“ mit Quelle `holder_change` bzw.
  `transfer`, Antwort gelöscht, Audit `consent_withdrawn`) – sie gehen nie auf die neue Person über. Die neue Person erhält in der Ticket-Mail einen Link
  `?wpcap_consent=<Ticketcode>` (Code = Berechtigung, nach erneuter Code-Rotation ungültig) und willigt dort
  selbst ein (Quelle `attendee_link`). Hält die Käuferin das Ticket selbst, kann sie offene Einwilligungen im
  Bestellportal erteilen (Quelle `portal`); für Tickets anderer Personen ist das nicht möglich. Eine bloße
  Namenskorrektur derselben Person lässt die Einwilligung bestehen.
- Datenschutz: eigener Exporter/Löscher („Pass Captain Einwilligungen“, über den E-Mail-Hash; der Löscher
  anonymisiert und beendet laufende Einwilligungen); nach Terminende + Aufbewahrungsdauer des Felds (bzw. der
  globalen Einstellung) wird der Personenbezug entfernt, die Einträge bleiben
  ([BETREIBERPFLICHTEN.md](BETREIBERPFLICHTEN.md#5-einwilligungen-in-teilnehmerfeldern-nachweis-widerruf-löschung)).
