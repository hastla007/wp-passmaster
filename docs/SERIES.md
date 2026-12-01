# Serientermine: Bearbeiten und Änderungsverläufe

Modul „Serientermine“ (Seite `admin.php?page=wpcap-series`, erreichbar über das Event: „Serientermine
anlegen oder bearbeiten“; seit 30.11.2026 ohne eigenen Menüpunkt, siehe unten). Grundfunktionen: Wiederholungsregel (täglich,
wöchentlich an Wochentagen, monatlich am Tag X oder am n-ten Wochentag, Datumsliste) mit Ausnahmen,
Vorschau, idempotentes Anlegen, Ticketarten aus einem Vorlagentermin, Terminkontingent,
Verkaufsfenster relativ zum Beginn, Saalplan-Verknüpfung, Preisregeln (Frühbucher, Last-Minute,
Nachfrage, Wochentag/Zeitfenster) und gemeinsame Kontingente über alle Termine der Serie.
Gemeinsame Kontingente zählen nur Tickets: Zusatzprodukte und Paketzeilen sind nie Mitglied eines
Kontingents; die Tickets eines Pakets zählen als Tickets ihrer Ticketart (siehe
[OPERATIONS.md](OPERATIONS.md#pakete-und-kombi-tickets), „Kontingente“).
Sommer-/Winterzeit: Die Uhrzeit bleibt Ortszeit; Zeiten in der ausgelassenen Stunde werden
verschoben, doppelte Zeiten nehmen die erste (Sommerzeit) – beides wird in jeder Vorschau markiert.

## Ein Weg für wiederkehrende Termine (A299, Entscheidung der Inhaberin 30.11.2026)

„Serien-Modul ist der Weg“: Die Terminserie im Formular **Event anlegen** (Feld „Terminserie:
Wöchentlich“, Anzahl Termine, höchstens 12) legt eine **Serie dieses Moduls** an – gleiche Felder wie
bisher, aber das Ergebnis ist ein Serien-Datensatz (`wpcap_series`), dessen Termine das Modul verwaltet:

- Der erste Termin (mit der Ticketart aus dem Formular) wird angelegt und ist **Vorlage und Mitglied**
  der Serie (`Series\Generator::link_occurrence()`); die weiteren Termine erzeugt
  `Series\Generator::create()` mit der Regel „wöchentlich am Wochentag des ersten Termins, gleiche
  Ortszeit, Dauer aus Beginn/Ende, Anzahl = Formularwert“. Ticketart, Teilnehmerfelder, Einlassregeln
  usw. kommen damit wie bei jeder Serie aus der Vorlage; spätere Änderungen der ganzen Serie, andere
  Rhythmen, Ausnahmen und mehr Termine über „Serientermine anlegen oder bearbeiten“ am Event.
- Die Regel wird geprüft, bevor etwas gespeichert wird (z. B. eine Dauer über 14 Tage →
  `wpcap_series_duration`, nichts angelegt). Scheitert das Anlegen der Serie danach (Datenbank), bleiben
  Event und erster Termin gespeichert; die Meldung verweist auf die Serienseite.
- Sommer-/Winterzeit wie bei jeder Serie (Hinweis in der Meldung). Wiederholungen, die schon begonnen
  hätten, legt die Serie nicht an (wie jede Serie).
- Ergebnis von `EventsPage::create_event()`: zusätzlich `series_id`; Audit `event_created` mit
  `occurrences` (alle Termine) und `series_id`, dazu `series_generated` der Serie.
- **Modul „Serientermine“ abgeschaltet** (Einstellungen → Funktionen, `disabled_modules`): Rückfall auf
  einzelne Termine im Wochenabstand wie bisher (keine Serie, je Termin eigene Ticketart); das Formular
  sagt das.
- **Bestand:** Bereits angelegte Termine bleiben unverändert; es gibt keine Migration früherer
  Wochenwiederholungen in Serien.
- **Kein doppelter Menüweg:** Die Seite „Serientermine“ hat keinen eigenen Menüpunkt mehr
  (`Admin\Menu::linked_pages()`: verlinkte Seite des Menüpunkts „Events“, Lesezeichen und Links
  funktionieren weiter); Einstieg ist das Event.

## Was aus dem Vorlagentermin übernommen wird (A332)

Jeder neue Serientermin (Anlegen und Erweitern/Bearbeiten einer Serie) bekommt je Ticketart des
Vorlagentermins eine Kopie mit Preis, USt.-Satz und Steuerklasse, Kontingent, Höchstmenge, Status und
Verkaufsfenster (relativ zum Beginn) sowie

- den **aktiven Teilnehmerfeldern** (Schlüssel, Bezeichnung, Typ, Pflichtfeld, Zweck, Einwilligung mit
  Textversion, Aufbewahrungsdauer, Reihenfolge; deaktivierte Felder nicht),
- der **Einlassprüfung** (Ausweis prüfen, Mindestalter, Hinweis für das Einlasspersonal),
- der **Einlassregel** (Modul Einlass; die Tage einer Mehrtagesregel werden um den Abstand zwischen
  Vorlagen- und neuem Termin verschoben) und den **Einlassbereichen** der Ticketart,
- der Zuordnung zu Saalplan-Bereichen (bei gewähltem Saalplan, wie bisher).

Die Vorschau listet unter „Aus der Vorlage übernommen“ je Ticketart, was kopiert wird. Alles geschieht in
der Transaktion der Serie; Erweiterungen kopieren eigene Einstellungen über die Aktion
`wpcap_ticket_type_copied` (siehe [HOOKS.md](HOOKS.md)). Bereits angelegte Termine werden dabei nicht
nachträglich angepasst.

Die Liste „Gespeicherte Serien“ zeigt die Regel lesbar (z. B. „Wöchentlich am Montag, Mittwoch · 19:00 Europe/Vienna · bis 31.12.2026“, `Series\AdminPage::rule_summary()`), Daten der Vorschau im Datumsformat der Website und „Zuletzt ausgeführt“ in der Website-Zeitzone (A521).

## Serie bearbeiten (A128)

Unter „Gespeicherte Serien“ → **Serie bearbeiten** (oder im Serienbereich „Seriendefinition
bearbeiten“) ist das Formular mit der gespeicherten Definition vorbefüllt. Änderbar sind Regel
(Wiederholung, Wochentage, Intervall, Beginn/Ende/Anzahl, Ausnahmen, Uhrzeit, Dauer, Zeitzone),
Bezeichnung, Vorlagentermin, Ort, Terminkontingent, Verkaufsfenster und Saalplan-Version.

**Auswirkungen prüfen** zeigt vor dem Speichern:

- die Änderungen der Definition (alt → neu),
- je betroffenem Termin die Aktion: *neu*, *geändert* (Feld: alt → neu), *gelöscht*,
  *bleibt bestehen und wird markiert*, *Markierung aufgehoben*, *übersprungen* oder *Konflikt*,
- Hinweise zu Zeitumstellung, Terminverschiebungen mit Ticketinhabern und Verkaufsfenstern.

**Änderungen übernehmen** wendet genau diese Vorschau an. Hat sich zwischenzeitlich etwas geändert
(neue Verkäufe, anderer Termin), wird nichts gespeichert und die Vorschau muss erneut geprüft werden.

Regeln:

- Nur **künftige** Termine werden angefasst. Vergangene bleiben unverändert.
- **Ausverkaufte** und **abgesagte** Termine bleiben unverändert, außer „Ausverkaufte Termine
  einbeziehen“ bzw. „Abgesagte Termine einbeziehen“ ist angehakt (abgesagte bleiben abgesagt).
- Bestehende Termine werden über den Tag zugeordnet, für den sie erzeugt wurden; ein von Hand
  verschobener Termin behält so seinen Platz in der Serie.
- Übertragen werden nur Werte, die sich **in der Definition** geändert haben (z. B. neues
  Kontingent oder neue Uhrzeit). Andere Einzeländerungen an einem Termin bleiben erhalten.
- Ein Kontingent unter den bereits verkauften Tickets ist ein Konflikt; der Termin bleibt unverändert.
- Fällt ein Termin aus der Regel, wird er nur gelöscht, wenn nichts auf ihn oder seine Ticketarten
  verweist (Bestellungen, Tickets, Reservierungen, Sitzplätze, Wartelisten, Gästelisten, Pässe …).
  Sonst **bleibt er bestehen und wird markiert** („außerhalb der Serienregel“). Markierte Termine
  stehen oben im Serienbereich mit Link auf „Termin absagen“ (normaler Absageablauf mit Erstattung
  und Benachrichtigung). Kommt der Tag wieder in die Regel, wird die Markierung aufgehoben.
- Wird der Beginn eines Termins mit ausgestellten Tickets verschoben, feuert
  `wpcap_occurrence_rescheduled` (Benachrichtigung der Ticketinhaber wie bei einer Einzeländerung).
  Ein größeres Kontingent löst `wpcap_capacity_increased` aus (Warteliste).
- Verkaufsfenster: Ein in der Definition gesetzter Abstand („Tage/Minuten vor Beginn“) wird neu
  berechnet; ohne festen Abstand wird ein vorhandenes Fenster mit dem Beginn mitverschoben.
- Saalplan: Neue Version → künftige Termine werden umgehängt (Bereichszuordnung des Termins bzw.
  der Vorlage nach Ticketart-Name). Verkaufte Plätze bleiben geschützt; scheitert die Umstellung
  für einen Termin, erscheint ein Hinweis.
- Am Ende feuert `wpcap_series_updated` (siehe [HOOKS.md](HOOKS.md)).

Preisregeln lassen sich in der Regelliste über **Bearbeiten** ändern (die Regel-ID bleibt, die
Änderung gilt sofort für alle Termine der Serie).

## Änderungsverläufe (A114)

- **Termin** (Events → Termin): Änderungen an Beginn, Ende, Einlass, Zeitzone, Ort, Kontingent und
  Status sowie an den Ticketarten (Preis, Steuersatz, Kontingent, Höchstmenge, Verkaufsfenster,
  Status) – jeweils „Feld: alt → neu“, mit Zeitpunkt, Benutzer und Herkunft (z. B. „durch Serie #3“),
  außerdem Absage mit Grund, Saalplan-Verknüpfung und Markierung durch eine Serienänderung.
- **Serie** (Serientermine → Serie): Definitionsänderungen alt → neu mit Auswirkung (hinzugefügt,
  geändert, entfernt, markiert, übersprungen), erzeugte Termine, Preisregeln (angelegt mit allen
  Werten, geändert alt → neu, entfernt) und gemeinsame Kontingente.

Die Verläufe werden aus dem Audit-Log gelesen (`details.changes` = Feld → [alt, neu], Rohwerte; die
Anzeige formatiert Zeiten in der Zeitzone des Termins bzw. der Serie). Sie folgen der
Aufbewahrungsfrist des Audit-Logs (Standard 730 Tage, `wpcap_privacy_retention_days`).
Serienbezogene Einträge (`series_*`) haben ab Schema 3.8.7 den Objekttyp `series`
(vorher `event` mit `series_id` in den Details).

Schema 3.8.7: `wpcap_series_occurrences.flag` / `flagged_at` (Markierung „außerhalb der Serienregel“).
