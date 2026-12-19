# TS_LCN_Seriennummer

Das Modul liest die Seriennummern (SN) der LCN-Module aus und kann Module damit zuruecksetzen.

## Voraussetzungen

- Das Modul haengt am **Client Socket** (PCHK-Verbindung), also demselben wie das LCN-Gateway.
- Die LCN-Module sind als Instanzen "LCN Module" angelegt. Das Modul nutzt deren `LCN_SendCommand`.

## Einrichtung

1. Instanz "TS_LCN_Seriennummer" anlegen und den Client Socket als Gateway waehlen.
2. Segment einstellen (Standard 0).
3. "SN aller Module abfragen" druecken. Danach liegen die SN als Variablen unter der Instanz.

## Einstellungen

| Feld | Bedeutung |
|---|---|
| LCN-Segment | Segment, dessen Module bearbeitet werden |
| Module vom Reset ausschliessen | Modulnummern, durch Komma getrennt (z. B. das Interface-Modul) |
| Pause zwischen SN-Abfragen | Standard 300 ms |
| Pause zwischen Resets | Standard 2 s |
| SN darf hoechstens so alt sein | Standard 10 Minuten |

Es werden nur Module mit den Nummern **5 bis 254** beruecksichtigt.

## Variablen

- `M000161SN` ist die SN von Segment 0, Modul 161 (`M` + Segment + Modul).
- Format: **HEX, 12 Zeichen**, so wie das Modul sie meldet. Beispiel: `0D0816772301`.
- In Tabelle und Kachel wird sie in Byte-Gruppen angezeigt (`0D 08 16 77 23 01`).
- Fuer das Reset-Kommando rechnet das Modul sie in **18 Stellen dezimal** um (je 3 Stellen pro Byte): `013008022119035001`.
- "Letzter Reset-Bericht" zeigt das Ergebnis des letzten Resets.

## Visualisierung

**WebFront (klassisch):** Diese Variablen der Instanz ins WebFront ziehen:

| Variable | Zweck |
|---|---|
| SN-Uebersicht | Tabelle mit Modul, Name, SN und Alter |
| SN aller Module abfragen | Button, laeuft im Hintergrund |
| Status | Fortschritt und Ergebnis |
| Reset freigeben (30 s) | Schalter, schaltet sich nach 30 s oder nach einem Reset selbst aus |
| Modul fuer Reset | Auswahl des Moduls |
| Gewaehltes Modul zuruecksetzen | Button |
| ALLE Module zuruecksetzen | Button |

**Kachel-Visu:** Die Instanz selbst als Kachel anlegen. Sie zeigt Tabelle, "SN abfragen" und einen eingeklappten Reset-Bereich mit Rueckfrage.

**Absicherung des Resets:** Ohne eingeschaltete Freigabe wird in der Visu nichts gesendet. Die Freigabe gilt fuer genau einen Reset und hoechstens 30 Sekunden. Im Formular laesst sich der Reset in der Visu mit "Reset in WebFront und Kachel-Visu erlauben" komplett abschalten.

## Funktionen

```php
TSSN_QuerySN($id);                  // SN aller Module des Segments abfragen
TSSN_QueryModule($id, 161);         // SN eines Moduls abfragen
TSSN_GetSerial($id, 161);           // letzte SN als HEX (12 Zeichen) oder ''
TSSN_GetSerialDecimal($id, 161);    // dieselbe SN als 18 Stellen dezimal oder ''
TSSN_ResetAll($id, false);          // Vorschau, es wird nichts gesendet
TSSN_ResetModule($id, 161, false);  // Vorschau fuer ein Modul
TSSN_ResetAll($id, true);           // Reset senden
TSSN_ResetModule($id, 161, true);   // Reset eines Moduls senden
```

`$id` ist die Instanz-ID. Der zweite Parameter `$Execute` steuert, ob wirklich gesendet wird.

## Ablauf des Resets

Pro Modul wird gesendet:

1. **Programmiermodus:** `X3` mit `120` + SN (18 Stellen dezimal, aus der HEX-SN umgerechnet) versetzt das Modul mit dieser Seriennummer in den Programmiermodus.
2. 1 s Pause
3. **Reset:** `X2` mit `121170085` loest den Reset aus.

Schlaegt `X3` fehl, wird kein Reset gesendet. Es laeuft immer nur ein Reset gleichzeitig.

Die SN dient dabei als Schutz: Der Programmiermodus wird nur fuer das Modul aktiviert, dessen Seriennummer stimmt, und nur dieses wird anschliessend zurueckgesetzt. Deshalb prueft das Modul vorher, dass die SN gueltig (12 Hex-Zeichen) und frisch ist.

## Sicherheit

- Ein Reset geht nur an Module mit gueltiger (12 Hex-Zeichen) und frischer SN.
- Zuerst immer die Vorschau ausfuehren und die Liste pruefen.
- Ein Reset aller Module dauert etwa 90 Sekunden. Im Formular laeuft er im Hintergrund, das Ergebnis steht in "Letzter Reset-Bericht".
- `true` von `LCN_SendCommand` heisst nur, dass das Kommando gesendet wurde, nicht, dass das Modul es ausgefuehrt hat.

## Aenderungen

### 1.1
- Visualisierung: WebFront-Variablen (Uebersicht, Abfrage, Reset mit Freigabe) und Kachel-Visu.
- Die SN wird als HEX gespeichert und angezeigt, fuer das Reset-Kommando in 18 Stellen dezimal umgerechnet.
- Neu: `TSSN_GetSerialDecimal`. `TSSN_GetSerial` liefert jetzt HEX.
- Neu: Einstellung "Reset in WebFront und Kachel-Visu erlauben".
- Es werden nur Module mit den Nummern 5 bis 254 beruecksichtigt.
- Beim Laden werden SN-Werte im alten Dezimalformat geleert, die naechste Abfrage fuellt sie neu.

### 1.0
- Erste Fassung: SN-Abfrage und Reset per Skript und Konfigurationsformular.
