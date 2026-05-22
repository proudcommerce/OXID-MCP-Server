# OXID MCP Server

MCP-Server fuer OXID eShop 6 und 7. In Claude Code registriert kann Claude
damit Artikel, Kategorien, Kunden und Bestellungen suchen, einzeln laden und
auch anlegen oder aktualisieren — alles ueber die OXID-Model-API
(oxArticle, oxCategory, oxUser, oxOrder).

Aktuelle Version: **1.0.0**

## Nutzung in Claude Code

Einmal in Claude Code registriert, kombiniert Claude die Tools selbststaendig
in der Chat-Session — kein manuelles SQL, kein Admin-UI. Typische Anfragen:

- *„Wie viele Bestellungen hatten wir letzte Woche und welche Folder-Status haben sie?"*
- *„Liste alle offenen Bestellungen ohne Trackingcode, gruppiert nach Versandart."*
- *„Setze Bestellung 115632 auf bezahlt und ergaenze Trackingcode XYZ."*
- *„Leg einen Testkunden + zwei Testbestellungen fuer den Checkout-QA an."*

Reine Lese-Operationen sind unkritisch; Schreib-Operationen koennen ueber
`PCMCP_READONLY` global blockiert werden (siehe Env-Vars).

Andere MCP-Clients funktionieren ebenfalls — das Protokoll ist standard-MCP
via stdio.

## Wie es funktioniert

- Eine einzelne PHP-Datei (`server.php`), spricht stdio-JSON-RPC 2.0 nach
  MCP-Spec 2024-11-05. Reines PHP, keine externen Dependencies.
- Beim ersten Tool-Call wird `source/bootstrap.php` des konfigurierten OXID-Projekts
  geladen. Danach laufen alle Operationen ueber OXID-Models im selben Prozess.
- Ein Server-Prozess pro Claude-Code-Session. Mehrere Projekte parallel sind kein
  Problem — jede Session hat ihren eigenen Prozess + eigene Config.

### ddev-Variante (`start.sh`)

Bei `php_bin: "ddev php"` kopiert `start.sh` die Master-`server.php` in
`.ddev/.pc-mcp-oxid/server.php` des Projekts und translatiert Pfade in
Container-Pfade. Das bedeutet:

> **Wichtig:** Aenderungen direkt an `.ddev/.pc-mcp-oxid/server.php` werden beim
> naechsten Claude-Code-Start ueberschrieben. Master ist immer
> `~/.claude/mcp/pc-mcp-oxid/server.php` — dort entwickeln, von da synct
> `start.sh`.

## Voraussetzungen

- **PHP** kompatibel zur OXID-Version (OXID 6.3 → PHP 7.4, OXID 7.1 → PHP 8.1).
- **bash** fuer den `start.sh`-Launcher.
- **python3** wird von `start.sh` zum Lesen der JSON-Config genutzt. Auf
  macOS/Linux standardmaessig vorhanden.

## Setup

### 1. Repository installieren

```bash
git clone <repo-url> ~/.claude/mcp/pc-mcp-oxid
chmod +x ~/.claude/mcp/pc-mcp-oxid/start.sh
```

Ein anderer Pfad ist moeglich — `start.sh` ermittelt sich selbst ueber
`$HOME/.claude/mcp/pc-mcp-oxid/`. Wenn du den MCP woanders ablegst, passe
entweder den Pfad in `start.sh` an oder rufe `server.php` direkt aus deinem
MCP-Client auf.

### 2. In Claude Code registrieren (einmalig)

```bash
claude mcp add pc-mcp-oxid --scope user -- ~/.claude/mcp/pc-mcp-oxid/start.sh
```

### 3. Pro Projekt: `pc-mcp-oxid.json` im Projekt-Root

```json
{
  "oxid_source_path": "/absoluter/pfad/zu/projekt/source",
  "php_bin": "php"
}
```

Beispiel ddev + OXID 6.3 / PHP 7.4:

```json
{
  "oxid_source_path": "/Users/you/project/source",
  "php_bin": "ddev php"
}
```

Beispiel ddev + OXID 7.1 / PHP 8.1:

```json
{
  "oxid_source_path": "/Users/you/project/source",
  "php_bin": "ddev php"
}
```

Beispiel lokales PHP 7.4 (Homebrew shivammathur-Tap):

```json
{
  "oxid_source_path": "/Users/you/project/source",
  "php_bin": "/opt/homebrew/opt/php@7.4/bin/php"
}
```

### 3. Claude Code neu starten

`start.sh` erkennt die Config beim naechsten Start automatisch via CWD.

## Config-Prioritaet

1. CLI `--config=<pfad>` (von `start.sh` gesetzt)
2. Env-Vars `OXID_SOURCE_PATH`, `OXID_SHOP_ID`, `OXID_LANG_ID`
3. `OXID_CONFIG_FILE` (alternative JSON-Pfad)
4. `pc-mcp-oxid.json` im CWD
5. Defaults (Shop 1, Lang 0)

## Tools

### Lese-Tools

| Tool | Zweck |
|------|-------|
| `oxid_info` | Smoke-Test: Shop-Version, Theme, DB, Counts, Sprachen, Multishop-Hint, aktive Schalter |
| `oxid_user_search` | Kunden suchen. Filter: email, firstname, lastname, company, customer_number, zip, city, country_id, active |
| `oxid_article_search` | Artikel suchen. Filter: artnum, title, active, category_id |
| `oxid_category_search` | Kategorien suchen. Filter: title, parent_id, active |
| `oxid_order_search` | Bestellungen suchen. Filter: user_id, email, ordernr, folder, date_from, date_to. `with_articles=true` joint oxorderarticles batched |
| `oxid_order_get` | Einzelne Bestellung samt aller Positionen. `order_id` akzeptiert OXID (Hex) oder OXORDERNR (numerisch) |

**Spalten-Hygiene:** Lese-Tools liefern kuratierte Whitelists statt
`SELECT *`:

- `oxid_user_search` enthaelt **keine** `OXPASSWORD`, `OXPASSSALT`, `OXBONI`,
  `OXUPDATEKEY/OXUPDATEEXP`, `OXISOPENID`.
- `oxid_order_search` / `oxid_order_get` enthalten **keine** Legacy-CC-Felder
  (`OXCARDID`, `OXCARDTEXT`), keine Payment-Provider-Tokens
  (`OXTRANSID`, `OXPAYID`, `OXPIDENT`, `OXXID`), kein `OXIP`.

### Schreib-Tools

> Alle Schreib-Tools koennen via `PCMCP_READONLY` (Werte: `1`, `true`, `yes`,
> `on`) global blockiert werden (siehe Env-Vars). Im blockierten Zustand
> werfen sie eine klare Fehlermeldung statt zu schreiben.

| Tool | Pflicht | Optional |
|------|---------|----------|
| `oxid_article_create` | `title`, `artnum`, `price` | `shortdesc`, `longdesc`, `stock`, `active`, `tax`, `weight`, `vendor_id`, `manufacturer_id`, `category_ids[]` |
| `oxid_category_create` | `title` | `parent_id` (default `oxrootid`), `sort`, `active`, `shortdesc`, `longdesc` |
| `oxid_user_create` | `email`, `firstname`, `lastname` | `password` (zufaellig wenn leer), `salutation` (`MR`/`MRS`), `street`, `streetnr`, `zip`, `city`, `country_id`, `company`, `customer_number` |
| `oxid_order_create` | `user_id`, `articles[{artnum, amount}]` | `payment_id`, `delivery_id`, `ordernr` (auto `MAX+1`), `folder` (default `ORDERFOLDER_NEW`) |
| `oxid_order_update` | `order_id` + mindestens ein Update-Feld | Whitelist: `folder`, `trackcode`, `paid`, `sent`, `transstatus`, `billnr` |

**Wichtig zu `oxid_order_create`:**

- Stock wird NICHT reduziert, keine Mails versendet, keine Discounts/Voucher
  berechnet.
- Billing-Adresse wird aus dem User uebernommen.
- **Mixed-VAT-Warenkoerbe werden abgelehnt** (nur ein VAT-Satz). Bei mehreren
  Steuersaetzen `InvalidArgumentException`.

## Env-Vars

| Variable | Default | Wirkung |
|----------|---------|---------|
| `PCMCP_READONLY` | `''` | `1`, `true`, `yes` oder `on` (case-insensitive) deaktiviert alle Schreib-Tools mit klarer Fehlermeldung. Lese-Tools bleiben erreichbar. |
| `PCMCP_DEBUG` | `''` | `1` schreibt rohe Fehlermeldungen + Stacktraces nach STDERR und ueberspringt PII-Redaction in Error-Responses. Default: maskiert. |
| `PCMCP_MAX_LIMIT` | `500` | Cap fuer `limit`-Parameter in Search-Tools. |

## Such-Semantik

- **LIKE-Filter** (Teilstring): `email`, `firstname`, `lastname`, `company`,
  `city`, `zip`, `title`, `artnum`. Default ist `%foo%` — also Teilstring,
  nicht Prefix.
- **Exakter Match**: `country_id`, `category_id`, `parent_id`, `user_id`,
  `customer_number`, `ordernr`.
- **Datum**: `date_from` / `date_to` akzeptieren `YYYY-MM-DD` oder
  `YYYY-MM-DD HH:MM:SS`. `date_to` ohne Uhrzeit wird automatisch auf `23:59:59`
  erweitert, damit der Tag inklusiv ist.
- **Sortierung**: User nach `OXREGISTER DESC`, Bestellungen nach
  `OXORDERDATE DESC`, Artikel nach `OXTIMESTAMP DESC`, Kategorien nach
  `OXSORT, OXTITLE`.

## Multishop

`oxid_info.shops_seen` / `.multishop` zeigen, ob mehrere `OXSHOPID`-Werte in
oxorder/oxuser/oxarticles vorliegen. Search-Tools filtern aktuell **nicht**
nach Shop — bei OXID-EE-Multishop manuell mit shop-spezifischen Folge-Queries
kombinieren.

## DSGVO

Der MCP liefert LIVE-Daten aus `oxuser` und `oxorder`. Ergebnisse koennen
personenbezogene Daten enthalten (Namen, E-Mails, Adressen, Telefonnummern,
Geburtsdaten, USt-IDs). Nur in autorisierten Kontexten verarbeiten. Keine
Weitergabe an Dritte. Keine Speicherung ausserhalb des autorisierten
Arbeitskontexts.

**Empfohlene Praxis:** Den MCP bevorzugt gegen **bereinigte/anonymisierte
Entwicklungs-Datenbanken** laufen lassen — z.B. mit
[db-anonymizer](https://github.com/proudcommerce/db-anonymizer) erzeugte
DB-Dumps. Wenn der MCP gegen Echtdaten laeuft, werden Tool-Responses an das
LLM weitergereicht; bei Cloud-Modellen (Anthropic, OpenAI) verlassen die
Daten damit das eigene System. Wo das nicht akzeptabel ist: **lokale Modelle**
(Ollama, LM Studio, lokale Inferenz) oder ein DPA mit dem Anbieter
voraussetzen, und/oder den MCP nur lesend (`PCMCP_READONLY=1`) mit
beschraenktem Toolset einsetzen.

## Logging

- **Ziel:** Ausschliesslich STDERR. In Claude Code via `/mcp` → Server
  auswaehlen → Logs sichtbar.
- **Kein Request-Logging.** Eingehende JSON-RPC-Nachrichten werden nicht
  geloggt. Bei Parse-Fehlern wird nur die Byte-Anzahl notiert
  (`malformed input (N bytes) — skipped`) — der Body wird nie ausgegeben.
- **Kein Response-Logging.** Erfolgreiche Tool-Calls erzeugen keinen Log-Eintrag.
- **Exception-Logging (PII-redacted):** Tool-Errors werden mit Klasse + Message
  geloggt. Die Message durchlaeuft `pcmcp_redact()` und maskiert E-Mails
  (`***@***`) und Password-Strings (`password=***`). Stacktraces werden im
  Default-Modus **nicht** ausgegeben.
- **Debug-Modus (`PCMCP_DEBUG=1`):** Logs unredigiert + Stacktraces. **Nicht
  fuer Echtdaten-Setups verwenden** — PII landet ungekuerzt in STDERR.
- **Persistierung:** Der MCP selbst schreibt in keine Datei. Was Claude Code
  mit den STDERR-Streams macht, haengt vom Client/Logsetup ab. Wer
  Audit-Anforderungen hat, muss STDERR explizit kapseln (z.B. in einen
  Wrapper mit eigener Redaction).

## Weitere Sicherheits-Mechanismen

- **Symmetrische Redaction in Error-Responses:** Die gleiche Maske wie im Log
  wird auf MCP-Tool-Error-Payloads angewandt — eine Email in einer Exception
  erscheint auch im Tool-Result als `***@***`.
- **Safe-Mode fuer Live-DB:** `PCMCP_READONLY=1` (oder `true`/`yes`/`on`)
  deaktiviert alle Schreib-Tools mit klarer Fehlermeldung.
- **Spalten-Whitelists:** Lese-Tools liefern explizite Whitelist statt
  `SELECT *` (Details siehe Tools-Sektion oben).

## Scope-Grenzen

Bewusst nicht enthalten:

- Updates fuer Artikel/Kategorie/User (nur `oxid_order_update` mit
  6-Felder-Whitelist).
- Deletes.
- Bilder, Varianten-Templates, Attribute, Multilang > Default-Sprache.
- Stock-Reduktion bei Bestellung.
- Discounts/Voucher-Berechnung.
- Mail-Versand.
- Payment-Capture / Transaction-Settle.

## 📄 Lizenz

Dieses Projekt ist lizenziert unter der **GNU Affero General Public License v3.0 (AGPL-3.0)**.

### Was bedeutet das?

- ✅ **Freie Nutzung** - Sie können die Software frei verwenden, modifizieren und verteilen
- ✅ **Open Source** - Der Quellcode bleibt immer verfügbar
- ✅ **SaaS-geschützt** - Auch bei Web-Service-Betrieb muss der Code offengelegt werden
- ⚠️ **Copyleft** - Änderungen müssen unter derselben Lizenz veröffentlicht werden
- ⚠️ **Netzwerk-Nutzung** - Bei SaaS-Betrieb muss ein Link zum Quellcode bereitgestellt werden

Für **Closed-Source** oder **proprietäre** Nutzung ist eine separate kommerzielle Lizenz erforderlich.

Siehe [LICENSE](LICENSE) für den vollständigen Lizenztext.

---

© [Proud Commerce](https://www.proudcommerce.com) | 2026