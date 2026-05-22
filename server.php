<?php
/**
 * pc-mcp-oxid MCP Server
 *
 * @author    Proud Commerce GmbH
 * @license   AGPL-3.0-or-later (siehe LICENSE im Repository-Root)
 *
 * Stdio JSON-RPC 2.0 Server fuer OXID eShop 6.x und 7.x (MCP-Spec 2024-11-05).
 * Bootstrapped das OXID-Framework in-process und stellt Lese-/Schreib-Zugriff
 * auf Artikel, Kategorien, Kunden und Bestellungen ueber die OXID-Model-API
 * bereit. Reines PHP, keine externen Dependencies.
 *
 * Konfiguration (Prioritaet: CLI --config > Env > pc-mcp-oxid.json im CWD):
 *   --config=<path>    JSON-Config-Datei (von start.sh gesetzt)
 *   OXID_SOURCE_PATH   Absoluter Pfad zum source/-Verzeichnis (required)
 *   OXID_SHOP_ID       Shop-ID bei Multishop (default: 1)
 *   OXID_LANG_ID       Default-Sprache (default: 0)
 *   OXID_CONFIG_FILE   Alternativer Pfad zur JSON-Config
 *
 * Runtime-Schalter (Env-Vars):
 *   PCMCP_READONLY     1|true|yes|on (case-insensitive): deaktiviert alle
 *                      Schreib-Tools. Lese-Tools bleiben erreichbar.
 *   PCMCP_DEBUG        1: rohe Fehlermeldungen + Stacktraces nach STDERR,
 *                      keine PII-Redaction. Default: maskiert (***@***).
 *   PCMCP_MAX_LIMIT    Cap fuer limit-Parameter in Search-Tools (default 500).
 *
 * Tools (11):
 *   Lesen:    oxid_info, oxid_user_search, oxid_article_search,
 *             oxid_category_search, oxid_order_search, oxid_order_get
 *   Schreiben: oxid_article_create, oxid_category_create, oxid_user_create,
 *              oxid_order_create, oxid_order_update
 *
 * Siehe README.md fuer Setup, Tool-Schemas, DSGVO-Hinweise und
 * Sicherheits-Verhalten.
 */

declare(strict_types=1);

// MCP stdio servers MUST NOT write to stdout (except JSON-RPC). Logs go to stderr.
error_reporting(E_ALL);
ini_set('display_errors', 'stderr');
ini_set('log_errors', '1');
ini_set('error_log', 'php://stderr');

const MCP_PROTO_VERSION = '2024-11-05';
const SERVER_NAME       = 'pc-mcp-oxid';
const SERVER_VERSION    = '1.0.0';

// Spalten-Whitelists fuer Search/Get-Tools.
//
// Ausgeschlossen aus oxuser: OXPASSWORD, OXPASSSALT (Hashes), OXBONI,
// OXUPDATEKEY/OXUPDATEEXP (Password-Reset-Token), OXISOPENID, oxefichecksum*,
// OXTIMESTAMP.
const USER_PUBLIC_COLUMNS = 'OXID, OXSHOPID, OXACTIVE, OXRIGHTS, OXUSERNAME, '
    . 'OXCUSTNR, OXUSTID, OXFNAME, OXLNAME, OXSAL, OXCOMPANY, '
    . 'OXSTREET, OXSTREETNR, OXADDINFO, OXZIP, OXCITY, OXCOUNTRYID, '
    . 'OXSTATEID, OXFON, OXFAX, OXPRIVFON, OXMOBFON, OXBIRTHDATE, '
    . 'OXURL, OXPOINTS, OXREGISTER, OXCREATE';

// Ausgeschlossen aus oxorder: OXCARDID/OXCARDTEXT (Legacy-CC),
// OXTRANSID/OXPAYID/OXPIDENT/OXXID (Payment-Provider-Tokens),
// OXIP (DSGVO: kein unnoetiger Bestand), oxefi* (interne Checksummen),
// OXTIMESTAMP, OXTRACKADR.
const ORDER_PUBLIC_COLUMNS = 'OXID, OXORDERNR, OXSHOPID, OXUSERID, OXORDERDATE, '
    . 'OXPAYMENTID, OXPAYMENTTYPE, OXDELTYPE, OXFOLDER, OXTRANSSTATUS, OXSTORNO, '
    . 'OXTOTALNETSUM, OXTOTALBRUTSUM, OXTOTALORDERSUM, '
    . 'OXDELCOST, OXDELVAT, OXPAYCOST, OXPAYVAT, OXWRAPCOST, OXWRAPVAT, '
    . 'OXGIFTCARDCOST, OXGIFTCARDVAT, OXVOUCHERDISCOUNT, OXDISCOUNT, '
    . 'OXARTVAT1, OXARTVATPRICE1, OXARTVAT2, OXARTVATPRICE2, '
    . 'OXCURRENCY, OXCURRATE, OXLANG, OXISNETTOMODE, '
    . 'OXBILLEMAIL, OXBILLSAL, OXBILLFNAME, OXBILLLNAME, OXBILLCOMPANY, '
    . 'OXBILLSTREET, OXBILLSTREETNR, OXBILLADDINFO, OXBILLZIP, OXBILLCITY, '
    . 'OXBILLCOUNTRYID, OXBILLSTATEID, OXBILLFON, OXBILLFAX, OXBILLUSTID, '
    . 'OXDELSAL, OXDELFNAME, OXDELLNAME, OXDELCOMPANY, OXDELSTREET, '
    . 'OXDELSTREETNR, OXDELADDINFO, OXDELZIP, OXDELCITY, OXDELCOUNTRYID, '
    . 'OXDELSTATEID, OXDELFON, OXDELFAX, '
    . 'OXTRACKCODE, OXPAID, OXSENDDATE, OXBILLNR, OXBILLDATE, OXINVOICENR, '
    . 'OXEXPORT, OXREMARK';

// ---------------------------------------------------------------------------
// Config Loader
// ---------------------------------------------------------------------------

function pcmcp_load_config(): array
{
    $fileCfg = [];
    $configFile = '';

    // --config=<path> CLI argument (highest priority; used by ddev launcher)
    global $argv;
    if (isset($argv) && is_array($argv)) {
        foreach ($argv as $a) {
            if (is_string($a) && strpos($a, '--config=') === 0) {
                $configFile = substr($a, strlen('--config='));
                break;
            }
        }
    }

    if ($configFile === '') {
        $configFile = getenv('OXID_CONFIG_FILE') ?: '';
    }
    if ($configFile === '') {
        $cwdCfg = getcwd() . '/pc-mcp-oxid.json';
        if (is_file($cwdCfg)) {
            $configFile = $cwdCfg;
        }
    }
    if ($configFile !== '' && is_file($configFile)) {
        $raw = file_get_contents($configFile);
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $fileCfg = $decoded;
        } else {
            fwrite(STDERR, "pc-mcp-oxid: config '$configFile' is not valid JSON\n");
        }
    }

    $get = static function (string $key, string $default = '') use ($fileCfg): string {
        $env = getenv(strtoupper($key));
        if ($env !== false && $env !== '') {
            return $env;
        }
        if (isset($fileCfg[strtolower($key)])) {
            return (string) $fileCfg[strtolower($key)];
        }
        return $default;
    };

    return [
        'oxid_source_path' => rtrim($get('oxid_source_path'), '/'),
        'shop_id'          => (int) ($get('oxid_shop_id', '1') ?: '1'),
        'lang_id'          => (int) ($get('oxid_lang_id', '0') ?: '0'),
        'config_file'      => $configFile,
    ];
}

// ---------------------------------------------------------------------------
// OXID Bootstrap (lazy)
// ---------------------------------------------------------------------------

class OxidBootstrap
{
    private static bool $loaded = false;
    private static ?string $error = null;
    private static array $config = [];

    public static function configure(array $cfg): void
    {
        self::$config = $cfg;
    }

    public static function ensure(): void
    {
        if (self::$loaded) {
            return;
        }
        if (self::$error !== null) {
            throw new \RuntimeException(self::$error);
        }
        $rawSrc = self::$config['oxid_source_path'] ?? '';
        if ($rawSrc === '') {
            self::$error = 'OXID_SOURCE_PATH is not set. Put pc-mcp-oxid.json into your project root or set the env var.';
            throw new \RuntimeException(self::$error);
        }
        $src = realpath($rawSrc);
        if ($src === false || !is_dir($src)) {
            self::$error = "OXID source path does not resolve to a directory: $rawSrc";
            throw new \RuntimeException(self::$error);
        }
        // Require both bootstrap.php AND config.inc.php as OXID-source markers
        $bootstrap = $src . '/bootstrap.php';
        if (!is_file($bootstrap) || !is_file($src . '/config.inc.php')) {
            self::$error = "Not a valid OXID source directory (missing bootstrap.php or config.inc.php): $src";
            throw new \RuntimeException(self::$error);
        }
        // Keep canonicalized path in config for downstream consumers (oxid_info, etc.)
        self::$config['oxid_source_path'] = $src;

        // Suppress direct output during bootstrap. OXID may echo warnings.
        ob_start();
        try {
            require_once $bootstrap;
        } catch (\Throwable $e) {
            ob_end_clean();
            self::$error = 'OXID bootstrap failed: ' . $e->getMessage();
            throw new \RuntimeException(self::$error, 0, $e);
        }
        $stray = ob_get_clean();
        if ($stray !== '' && $stray !== false) {
            fwrite(STDERR, "pc-mcp-oxid: bootstrap stray output: $stray\n");
        }

        // Select shop + language if configured
        $shopId = self::$config['shop_id'] ?? 1;
        $langId = self::$config['lang_id'] ?? 0;
        try {
            \OxidEsales\Eshop\Core\Registry::getConfig()->setShopId($shopId);
            \OxidEsales\Eshop\Core\Registry::getLang()->setBaseLanguage($langId);
        } catch (\Throwable $e) {
            fwrite(STDERR, "pc-mcp-oxid: setShopId/setBaseLanguage failed: {$e->getMessage()}\n");
        }

        self::$loaded = true;
    }

    public static function isLoaded(): bool
    {
        return self::$loaded;
    }

    /**
     * Accessor for the canonicalized config.
     * Use this instead of the raw $cfg passed to McpServer, because ensure()
     * rewrites oxid_source_path to its realpath()-resolved form.
     */
    public static function getConfig(): array
    {
        return self::$config;
    }
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function pcmcp_field(string $value = ''): \OxidEsales\Eshop\Core\Field
{
    return new \OxidEsales\Eshop\Core\Field($value);
}

function pcmcp_uid(): string
{
    return \OxidEsales\Eshop\Core\Registry::getUtilsObject()->generateUId();
}

function pcmcp_db(): \OxidEsales\Eshop\Core\Database\Adapter\DatabaseInterface
{
    return \OxidEsales\Eshop\Core\DatabaseProvider::getDb(
        \OxidEsales\Eshop\Core\DatabaseProvider::FETCH_MODE_ASSOC
    );
}

function pcmcp_require(array $args, array $keys): void
{
    $missing = [];
    foreach ($keys as $k) {
        if (!array_key_exists($k, $args) || $args[$k] === '' || $args[$k] === null) {
            $missing[] = $k;
        }
    }
    if ($missing) {
        throw new \InvalidArgumentException('Missing required fields: ' . implode(', ', $missing));
    }
}

/**
 * Save an OXID model and throw if the save reports failure.
 * OXID save() returns the OXID on success and false on failure.
 *
 * @return string|bool  whatever save() returned on success
 */
function pcmcp_save($model, string $context)
{
    $result = $model->save();
    if ($result === false) {
        throw new \RuntimeException("Failed to save $context");
    }
    return $result;
}

function pcmcp_bool($v, bool $default = true): bool
{
    if ($v === null) return $default;
    if (is_bool($v)) return $v;
    if (is_int($v)) return $v !== 0;
    if (is_string($v)) {
        $lv = strtolower($v);
        return in_array($lv, ['1', 'true', 'yes', 'on'], true);
    }
    return $default;
}

/**
 * Escape LIKE wildcards in user input and wrap with % for partial match.
 */
function pcmcp_like(string $v): string
{
    $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $v);
    return '%' . $escaped . '%';
}

/**
 * Fetch rows via SELECT and lowercase all column keys for a stable, predictable
 * response shape. Returns every column the SQL produced — callers decide which
 * ones to rely on.
 *
 * @return array<int, array<string, mixed>>
 */
function pcmcp_fetch_rows(string $sql, array $params = []): array
{
    $rows = pcmcp_db()->getAll($sql, $params);
    $out  = [];
    foreach ($rows as $r) {
        $out[] = array_change_key_case($r, CASE_LOWER);
    }
    return $out;
}

/**
 * Default/max for LIMIT. Cap is 500 by default, overridable via PCMCP_MAX_LIMIT env.
 */
function pcmcp_limit_default(): int { return 25; }
function pcmcp_limit_max(): int
{
    $env = getenv('PCMCP_MAX_LIMIT');
    if ($env !== false && $env !== '' && (int) $env > 0) {
        return (int) $env;
    }
    return 500;
}

/**
 * Extract validated limit/offset for LIMIT clauses (integers only — safe for
 * inlining, since PDO placeholders in LIMIT/OFFSET are not universally supported).
 *
 * @return array{0:int,1:int} [limit, offset]
 */
function pcmcp_limit_offset(array $args, ?int $default = null, ?int $max = null): array
{
    $default = $default ?? pcmcp_limit_default();
    $max     = $max     ?? pcmcp_limit_max();
    $limit  = (int) ($args['limit']  ?? $default);
    $offset = (int) ($args['offset'] ?? 0);
    if ($limit < 1)  $limit = 1;
    if ($limit > $max) $limit = $max;
    if ($offset < 0) $offset = 0;
    return [$limit, $offset];
}

/**
 * Read-only mode: PCMCP_READONLY=<truthy> disables every *_create / *_update tool.
 * Accepts 1, true, yes, on (case-insensitive) — must match operator intuition.
 *
 * SECURITY: strict equality on '1' would silently fail open for
 * PCMCP_READONLY=true/yes/on. Operator believes they are protected while write
 * tools remain enabled. Match anything plausibly truthy instead.
 */
function pcmcp_readonly(): bool
{
    $v = getenv('PCMCP_READONLY');
    if ($v === false || $v === '') {
        return false;
    }
    return in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
}

function pcmcp_assert_writable(string $tool): void
{
    if (pcmcp_readonly()) {
        throw new \RuntimeException(
            "Tool '$tool' is disabled: PCMCP_READONLY is set. "
          . "Unset the env var to enable write operations against this shop."
        );
    }
}

/**
 * Normalize a user-supplied date_to to the end of the day if no time is given.
 * 'YYYY-MM-DD' becomes 'YYYY-MM-DD 23:59:59' so BETWEEN-style filters include
 * the entire day instead of only matching midnight.
 */
function pcmcp_normalize_date_to(string $v): string
{
    $v = trim($v);
    if ($v === '') {
        return $v;
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
        return $v . ' 23:59:59';
    }
    return $v;
}

/**
 * Best-effort PII redaction for free-form strings sent back to the MCP client
 * via tool error responses. Symmetric to McpServer::redact() to keep redaction
 * surface aligned between STDERR logs and MCP error payloads.
 */
function pcmcp_redact(string $s): string
{
    $s = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '***@***', $s) ?? $s;
    $s = preg_replace('/(password\s*[:=]\s*)\S+/i', '$1***', $s) ?? $s;
    return $s;
}

// ---------------------------------------------------------------------------
// Tool Handlers
// ---------------------------------------------------------------------------

function tool_oxid_info(array $args, array $cfg): array
{
    // privacy_notice steht bewusst ganz oben: DSGVO-Hinweis muss im Output
    // sofort sichtbar sein, bevor Verbindungs-/Nutzdaten gezeigt werden.
    $out = [
        'privacy_notice' => 'DSGVO-HINWEIS: Dieser MCP liefert LIVE-Daten aus oxuser/oxorder. '
                          . 'Ergebnisse koennen personenbezogene Daten (Namen, E-Mails, Adressen) enthalten. '
                          . 'Nur in autorisierten Kontexten verarbeiten/ausgeben.',
        'server'      => SERVER_NAME . ' ' . SERVER_VERSION,
        'php'         => PHP_VERSION,
        'config_file' => $cfg['config_file'] ?: '(none)',
        'source_path' => $cfg['oxid_source_path'] ?: '(unset)',
        'shop_id'     => $cfg['shop_id'],
        'lang_id'     => $cfg['lang_id'],
    ];
    try {
        OxidBootstrap::ensure();
        $canonCfg = OxidBootstrap::getConfig();
        if (!empty($canonCfg['oxid_source_path'])) {
            $out['source_path'] = $canonCfg['oxid_source_path'];
        }
        $oxCfg = \OxidEsales\Eshop\Core\Registry::getConfig();
        $out['oxid_edition'] = $oxCfg->getEdition();
        $out['oxid_version'] = $oxCfg->getVersion();
        $out['shop_url']     = $oxCfg->getShopUrl();
        $out['active_theme'] = $oxCfg->getConfigParam('sTheme')
            ?? $oxCfg->getConfigParam('sCustomTheme');

        $db = pcmcp_db();
        $row = $db->getRow('SELECT DATABASE() AS db, VERSION() AS ver, @@time_zone AS db_tz, NOW() AS db_now');
        $out['database']     = $row['db'] ?? '(unknown)';
        $out['db_version']   = $row['ver'] ?? '(unknown)';

        // Record counts (gesamt — keine Shop/Lang-Filter, reine Groessenorientierung)
        $out['counts'] = [
            'oxuser'       => (int) $db->getOne('SELECT COUNT(*) FROM oxuser'),
            'oxarticles'   => (int) $db->getOne('SELECT COUNT(*) FROM oxarticles'),
            'oxcategories' => (int) $db->getOne('SELECT COUNT(*) FROM oxcategories'),
            'oxorder'      => (int) $db->getOne('SELECT COUNT(*) FROM oxorder'),
        ];

        // Multishop hint: distinct OXSHOPID values across the key tables.
        // CE/PE usually shows a single value; EE multishop setups will show
        // multiple — callers must decide whether to filter.
        try {
            $shopIds = $db->getCol(
                "SELECT DISTINCT OXSHOPID FROM ("
              . "  SELECT OXSHOPID FROM oxorder WHERE OXSHOPID IS NOT NULL AND OXSHOPID <> '' "
              . "  UNION SELECT OXSHOPID FROM oxuser WHERE OXSHOPID IS NOT NULL AND OXSHOPID <> '' "
              . "  UNION SELECT OXSHOPID FROM oxarticles WHERE OXSHOPID IS NOT NULL AND OXSHOPID <> '' "
              . ") s LIMIT 20"
            );
            $out['shops_seen'] = array_values(array_unique($shopIds ?: []));
            $out['multishop']  = count($out['shops_seen']) > 1;
        } catch (\Throwable $ignored) {
            $out['shops_seen'] = [];
            $out['multishop']  = false;
        }

        // Zeitzonen + current time (wichtig fuer date_from/date_to bei oxid_order_search)
        $out['time'] = [
            'php_tz'     => date_default_timezone_get(),
            'php_now'    => date('Y-m-d H:i:s'),
            'db_tz'      => $row['db_tz'] ?? '(unknown)',
            'db_now'     => $row['db_now'] ?? '(unknown)',
        ];

        // Verfuegbare Shop-Sprachen (id => Abbr)
        $languages = [];
        try {
            $langs = \OxidEsales\Eshop\Core\Registry::getLang()->getLanguageArray();
            foreach ($langs as $lang) {
                $lid = isset($lang->id) ? (int) $lang->id : null;
                if ($lid === null) continue;
                $languages[$lid] = [
                    'abbr'     => $lang->abbr   ?? '',
                    'name'     => $lang->name   ?? '',
                    'active'   => !empty($lang->active),
                    'selected' => !empty($lang->selected),
                ];
            }
        } catch (\Throwable $ignored) { /* Sprachen best-effort */ }
        $out['languages'] = $languages;

        $out['status'] = 'ok';
    } catch (\Throwable $e) {
        $out['status']       = 'error';
        $out['error']        = $e->getMessage();
    }
    $out['limits'] = [
        'default'         => pcmcp_limit_default(),
        'max'             => pcmcp_limit_max(),
        'override_env'    => 'PCMCP_MAX_LIMIT',
        'override_active' => getenv('PCMCP_MAX_LIMIT') !== false && getenv('PCMCP_MAX_LIMIT') !== '',
    ];
    $out['debug'] = [
        'env'    => 'PCMCP_DEBUG',
        'active' => getenv('PCMCP_DEBUG') === '1',
        'effect' => 'Wenn aktiv: STDERR-Logs enthalten rohe Fehlermeldungen inkl. PII und Stacktraces. '
                  . 'Inaktiv (Default): E-Mails/Passwords werden vor dem Logging maskiert.',
    ];
    $out['readonly'] = [
        'env'    => 'PCMCP_READONLY',
        'active' => pcmcp_readonly(),
        'accepts'=> ['1', 'true', 'yes', 'on'],
        'effect' => 'Wenn aktiv: alle *_create und *_update Tools werden blockiert (RuntimeException). '
                  . 'Lese-Tools (oxid_info, *_search, oxid_order_get) bleiben erreichbar.',
    ];
    $out['search_semantics'] = [
        'like_filters' => 'String-Filter (email, firstname, lastname, company, city, zip, title, artnum) '
                        . 'nutzen SQL LIKE mit %...% (Teilstring-Match, nicht Prefix!).',
        'exact_filters' => 'country_id, category_id, parent_id, user_id, customer_number, ordernr — exact match.',
        'dates'        => 'date_from/date_to akzeptieren YYYY-MM-DD oder YYYY-MM-DD HH:MM:SS (siehe time.db_tz). '
                        . 'date_to ohne Uhrzeit wird automatisch auf 23:59:59 erweitert (Tag inklusiv).',
        'columns'      => 'user_search liefert NICHT OXPASSWORD/OXPASSSALT/OXBONI. order_search/get liefern '
                        . 'eine kuratierte Spalten-Whitelist statt SELECT * (legacy Zahlungsfelder ausgeschlossen).',
    ];
    $out['tools'] = pcmcp_tools_summary();
    return $out;
}

function pcmcp_tools_summary(): array
{
    $paging  = ['limit', 'offset'];
    $summary = [];
    foreach (pcmcp_tool_schemas() as $tool) {
        $name  = $tool['name'] ?? '';
        $props = $tool['inputSchema']['properties'] ?? [];
        if (!is_array($props) || empty($props)) {
            $summary[$name] = ['params' => []];
            continue;
        }
        $required = $tool['inputSchema']['required'] ?? [];
        $isSearch = (bool) preg_match('/_search$/', $name);
        $entry    = [];
        foreach ($props as $param => $def) {
            if ($isSearch && in_array($param, $paging, true)) {
                continue;
            }
            $type = is_array($def) && isset($def['type']) ? $def['type'] : 'mixed';
            $note = in_array($param, $required, true) ? ' [required]' : '';
            $entry[] = "$param:$type$note";
        }
        $key            = $isSearch ? 'filters' : 'params';
        $summary[$name] = [$key => $entry];
    }
    return $summary;
}

function tool_oxid_article_create(array $args): array
{
    pcmcp_assert_writable('oxid_article_create');
    pcmcp_require($args, ['title', 'artnum', 'price']);
    OxidBootstrap::ensure();

    $db = pcmcp_db();
    $exists = $db->getOne(
        'SELECT OXID FROM oxarticles WHERE OXARTNUM = ?',
        [(string) $args['artnum']]
    );
    if ($exists) {
        throw new \RuntimeException("Article with OXARTNUM '{$args['artnum']}' already exists (OXID: $exists)");
    }

    /** @var \OxidEsales\Eshop\Application\Model\Article $article */
    $article = oxNew(\OxidEsales\Eshop\Application\Model\Article::class);
    $article->setId(pcmcp_uid());

    $article->oxarticles__oxartnum     = pcmcp_field((string) $args['artnum']);
    $article->oxarticles__oxtitle      = pcmcp_field((string) $args['title']);
    $article->oxarticles__oxprice      = pcmcp_field((string) (float) $args['price']);
    $article->oxarticles__oxactive     = pcmcp_field(pcmcp_bool($args['active'] ?? true) ? '1' : '0');
    $article->oxarticles__oxstock      = pcmcp_field((string) (int) ($args['stock'] ?? 0));
    $article->oxarticles__oxstockflag  = pcmcp_field('1');

    if (!empty($args['shortdesc'])) {
        $article->oxarticles__oxshortdesc = pcmcp_field((string) $args['shortdesc']);
    }
    if (isset($args['tax'])) {
        $article->oxarticles__oxvat = pcmcp_field((string) (float) $args['tax']);
    }
    if (isset($args['weight'])) {
        $article->oxarticles__oxweight = pcmcp_field((string) (float) $args['weight']);
    }
    if (!empty($args['vendor_id'])) {
        $article->oxarticles__oxvendorid = pcmcp_field((string) $args['vendor_id']);
    }
    if (!empty($args['manufacturer_id'])) {
        $article->oxarticles__oxmanufacturerid = pcmcp_field((string) $args['manufacturer_id']);
    }

    pcmcp_save($article, "article OXARTNUM={$args['artnum']}");

    // Long description goes into oxartextends
    if (!empty($args['longdesc'])) {
        $article->setArticleLongDesc((string) $args['longdesc']);
        pcmcp_save($article, "article longdesc OXARTNUM={$args['artnum']}");
    }

    // Category assignments
    $assignedCats = [];
    if (!empty($args['category_ids']) && is_array($args['category_ids'])) {
        foreach ($args['category_ids'] as $catId) {
            $catId = (string) $catId;
            if ($catId === '') continue;

            $o2cId = pcmcp_uid();
            $db->execute(
                'INSERT INTO oxobject2category (OXID, OXOBJECTID, OXCATNID, OXTIME)
                 VALUES (?, ?, ?, ?)',
                [$o2cId, $article->getId(), $catId, time()]
            );
            $assignedCats[] = $catId;
        }
        if ($assignedCats) {
            // Reset article-category cache
            $article->onChange();
        }
    }

    return [
        'oxid'         => $article->getId(),
        'oxartnum'     => $article->oxarticles__oxartnum->value,
        'oxtitle'      => $article->oxarticles__oxtitle->value,
        'categories'   => $assignedCats,
    ];
}

function tool_oxid_category_create(array $args): array
{
    pcmcp_assert_writable('oxid_category_create');
    pcmcp_require($args, ['title']);
    OxidBootstrap::ensure();

    /** @var \OxidEsales\Eshop\Application\Model\Category $cat */
    $cat = oxNew(\OxidEsales\Eshop\Application\Model\Category::class);
    $cat->setId(pcmcp_uid());

    $cat->oxcategories__oxtitle    = pcmcp_field((string) $args['title']);
    $cat->oxcategories__oxactive   = pcmcp_field(pcmcp_bool($args['active'] ?? true) ? '1' : '0');
    $cat->oxcategories__oxparentid = pcmcp_field((string) ($args['parent_id'] ?? 'oxrootid'));
    $cat->oxcategories__oxsort     = pcmcp_field((string) (int) ($args['sort'] ?? 0));

    if (!empty($args['shortdesc'])) {
        $cat->oxcategories__oxshortdesc = pcmcp_field((string) $args['shortdesc']);
    }
    if (!empty($args['longdesc'])) {
        $cat->oxcategories__oxlongdesc = pcmcp_field((string) $args['longdesc']);
    }

    pcmcp_save($cat, "category title={$args['title']}");

    return [
        'oxid'      => $cat->getId(),
        'oxtitle'   => $cat->oxcategories__oxtitle->value,
        'parent_id' => $cat->oxcategories__oxparentid->value,
    ];
}

function tool_oxid_user_create(array $args): array
{
    pcmcp_assert_writable('oxid_user_create');
    pcmcp_require($args, ['email', 'firstname', 'lastname']);
    OxidBootstrap::ensure();

    $email     = strtolower(trim((string) $args['email']));
    $firstname = trim((string) $args['firstname']);
    $lastname  = trim((string) $args['lastname']);

    if ($firstname === '' || $lastname === '') {
        throw new \InvalidArgumentException('firstname and lastname must not be empty after trim');
    }
    if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        throw new \InvalidArgumentException("Invalid email address: $email");
    }

    $salutation = strtoupper(trim((string) ($args['salutation'] ?? 'MR')));
    if (!in_array($salutation, ['MR', 'MRS'], true)) {
        throw new \InvalidArgumentException("Invalid salutation '$salutation' (allowed: MR, MRS)");
    }

    if (array_key_exists('password', $args) && $args['password'] !== null) {
        $pw = (string) $args['password'];
        if ($pw === '' || strlen($pw) < 8) {
            throw new \InvalidArgumentException('password must be at least 8 characters');
        }
    }

    $db = pcmcp_db();
    $exists = $db->getOne(
        'SELECT OXID FROM oxuser WHERE OXUSERNAME = ?',
        [$email]
    );
    if ($exists) {
        throw new \RuntimeException("User with email '$email' already exists (OXID: $exists)");
    }

    /** @var \OxidEsales\Eshop\Application\Model\User $user */
    $user = oxNew(\OxidEsales\Eshop\Application\Model\User::class);
    $user->setId(pcmcp_uid());

    $user->oxuser__oxactive    = pcmcp_field('1');
    $user->oxuser__oxrights    = pcmcp_field('user');
    $user->oxuser__oxusername  = pcmcp_field($email);
    $user->oxuser__oxfname     = pcmcp_field($firstname);
    $user->oxuser__oxlname     = pcmcp_field($lastname);
    $user->oxuser__oxsal       = pcmcp_field($salutation);
    $user->oxuser__oxregister  = pcmcp_field(date('Y-m-d H:i:s'));

    if (!empty($args['company'])) {
        $user->oxuser__oxcompany = pcmcp_field((string) $args['company']);
    }
    if (!empty($args['street'])) {
        $user->oxuser__oxstreet = pcmcp_field((string) $args['street']);
    }
    if (!empty($args['streetnr'])) {
        $user->oxuser__oxstreetnr = pcmcp_field((string) $args['streetnr']);
    }
    if (!empty($args['zip'])) {
        $user->oxuser__oxzip = pcmcp_field((string) $args['zip']);
    }
    if (!empty($args['city'])) {
        $user->oxuser__oxcity = pcmcp_field((string) $args['city']);
    }
    if (!empty($args['country_id'])) {
        $user->oxuser__oxcountryid = pcmcp_field((string) $args['country_id']);
    } else {
        // Default: Germany
        $user->oxuser__oxcountryid = pcmcp_field('a7c40f631fc920687.20179984');
    }
    if (!empty($args['customer_number'])) {
        $user->oxuser__oxcustnr = pcmcp_field((string) (int) $args['customer_number']);
    }

    // Password: random if not provided
    $password = (string) ($args['password'] ?? bin2hex(random_bytes(8)));
    $user->setPassword($password);

    pcmcp_save($user, "user email=$email");

    return [
        'oxid'            => $user->getId(),
        'oxusername'      => $user->oxuser__oxusername->value,
        'oxcustnr'        => $user->oxuser__oxcustnr->value ?? null,
        'password_set'    => !empty($args['password']) ? '(from input)' : '(random)',
    ];
}

function tool_oxid_order_create(array $args): array
{
    pcmcp_assert_writable('oxid_order_create');
    pcmcp_require($args, ['user_id', 'articles']);
    OxidBootstrap::ensure();

    if (!is_array($args['articles']) || count($args['articles']) === 0) {
        throw new \InvalidArgumentException('articles[] must contain at least one item');
    }

    $db = pcmcp_db();

    /** @var \OxidEsales\Eshop\Application\Model\User $user */
    $user = oxNew(\OxidEsales\Eshop\Application\Model\User::class);
    if (!$user->load((string) $args['user_id'])) {
        throw new \RuntimeException("User not found: {$args['user_id']}");
    }

    // Resolve & validate articles
    $resolved = [];
    $totalBrutto = 0.0;
    foreach ($args['articles'] as $i => $item) {
        if (empty($item['artnum'])) {
            throw new \InvalidArgumentException("articles[$i].artnum is required");
        }
        $artnum = (string) $item['artnum'];
        $amount = max(1, (int) ($item['amount'] ?? 1));

        $artOxid = $db->getOne('SELECT OXID FROM oxarticles WHERE OXARTNUM = ?', [$artnum]);
        if (!$artOxid) {
            throw new \RuntimeException("Article not found by OXARTNUM: $artnum");
        }
        /** @var \OxidEsales\Eshop\Application\Model\Article $article */
        $article = oxNew(\OxidEsales\Eshop\Application\Model\Article::class);
        if (!$article->load($artOxid)) {
            throw new \RuntimeException("Article load failed: $artnum");
        }

        $unitBrutto = (float) $article->getPrice()->getBruttoPrice();
        $lineBrutto = $unitBrutto * $amount;
        $totalBrutto += $lineBrutto;

        $resolved[] = [
            'article'     => $article,
            'amount'      => $amount,
            'unit_brutto' => $unitBrutto,
            'line_brutto' => $lineBrutto,
            'vat'         => (float) $article->getArticleVat(),
        ];
    }

    // Reject mixed-VAT carts: oxorder has 4 VAT buckets, but this tool only
    // fills oxartvat1/oxartvatprice1. Silently collapsing multiple rates into
    // one bucket would corrupt accounting downstream — fail loud instead.
    $vatRates = [];
    foreach ($resolved as $r) {
        $vatRates[(string) $r['vat']] = true;
    }
    if (count($vatRates) > 1) {
        throw new \InvalidArgumentException(
            'Mixed-VAT carts are not supported by oxid_order_create '
          . '(found rates: ' . implode(', ', array_keys($vatRates)) . '). '
          . 'Split the order or extend this tool to populate oxartvat1..4.'
        );
    }

    $vatRate = $resolved[0]['vat'] ?? 19.0;
    $totalNet = round($totalBrutto / (1 + $vatRate / 100), 2);
    $totalBrutto = round($totalBrutto, 2);
    $totalVat = round($totalBrutto - $totalNet, 2);

    // Atomic order persistence: lock MAX(OXORDERNR), save order + order articles
    // in a single transaction, rollback on any failure.
    $db->startTransaction();
    try {
        $hasExplicitOrdernr = array_key_exists('ordernr', $args)
            && $args['ordernr'] !== null
            && $args['ordernr'] !== '';
        if ($hasExplicitOrdernr) {
            $ordernr = (int) $args['ordernr'];
            if ($ordernr < 1) {
                throw new \InvalidArgumentException('ordernr must be a positive integer');
            }
            // Duplicate check within the same transaction so a concurrent
            // create cannot slip a row in between check and insert.
            $existing = $db->getOne(
                'SELECT OXID FROM oxorder WHERE OXORDERNR = ? FOR UPDATE',
                [$ordernr]
            );
            if ($existing) {
                throw new \RuntimeException("Order with OXORDERNR=$ordernr already exists (OXID: $existing)");
            }
        } else {
            $ordernr = (int) $db->getOne('SELECT COALESCE(MAX(OXORDERNR), 0) + 1 FROM oxorder FOR UPDATE');
        }

    /** @var \OxidEsales\Eshop\Application\Model\Order $order */
    $order = oxNew(\OxidEsales\Eshop\Application\Model\Order::class);
    $order->setId(pcmcp_uid());

    $order->oxorder__oxshopid    = pcmcp_field((string) (\OxidEsales\Eshop\Core\Registry::getConfig()->getShopId()));
    $order->oxorder__oxuserid    = pcmcp_field($user->getId());
    $order->oxorder__oxorderdate = pcmcp_field(date('Y-m-d H:i:s'));
    $order->oxorder__oxordernr   = pcmcp_field((string) $ordernr);
    $order->oxorder__oxbillnr    = pcmcp_field('');
    $order->oxorder__oxtrackcode = pcmcp_field('');
    // Sprache aus dem User uebernehmen, fallback auf Default-Sprache des Bootstraps.
    $userLang = isset($user->oxuser__oxlang) ? (string) $user->oxuser__oxlang->value : '';
    if ($userLang === '') {
        $userLang = (string) \OxidEsales\Eshop\Core\Registry::getLang()->getBaseLanguage();
    }
    $order->oxorder__oxlang      = pcmcp_field($userLang);
    $order->oxorder__oxfolder    = pcmcp_field((string) ($args['folder'] ?? 'ORDERFOLDER_NEW'));
    $order->oxorder__oxtransstatus = pcmcp_field('OK');
    $order->oxorder__oxpaymenttype = pcmcp_field((string) ($args['payment_id'] ?? 'oxidinvoice'));
    $order->oxorder__oxdeltype     = pcmcp_field((string) ($args['delivery_id'] ?? 'oxidstandard'));

    // Currency
    $cur = \OxidEsales\Eshop\Core\Registry::getConfig()->getActShopCurrencyObject();
    $order->oxorder__oxcurrency = pcmcp_field($cur->name ?? 'EUR');
    $order->oxorder__oxcurrate  = pcmcp_field((string) ($cur->rate ?? 1));

    // Totals
    $order->oxorder__oxtotalnetsum   = pcmcp_field((string) $totalNet);
    $order->oxorder__oxtotalbrutsum  = pcmcp_field((string) $totalBrutto);
    $order->oxorder__oxtotalordersum = pcmcp_field((string) $totalBrutto);
    $order->oxorder__oxartvat1       = pcmcp_field((string) $vatRate);
    $order->oxorder__oxartvatprice1  = pcmcp_field((string) $totalVat);
    $order->oxorder__oxdiscount      = pcmcp_field('0');
    $order->oxorder__oxdelcost       = pcmcp_field('0');
    $order->oxorder__oxpaycost       = pcmcp_field('0');
    $order->oxorder__oxwrapcost      = pcmcp_field('0');
    $order->oxorder__oxgiftcardcost  = pcmcp_field('0');
    $order->oxorder__oxvoucherdiscount = pcmcp_field('0');

    // Billing address snapshot
    $order->oxorder__oxbillsal       = pcmcp_field($user->oxuser__oxsal->value);
    $order->oxorder__oxbillfname     = pcmcp_field($user->oxuser__oxfname->value);
    $order->oxorder__oxbilllname     = pcmcp_field($user->oxuser__oxlname->value);
    $order->oxorder__oxbillcompany   = pcmcp_field($user->oxuser__oxcompany->value ?? '');
    $order->oxorder__oxbillstreet    = pcmcp_field($user->oxuser__oxstreet->value ?? '');
    $order->oxorder__oxbillstreetnr  = pcmcp_field($user->oxuser__oxstreetnr->value ?? '');
    $order->oxorder__oxbillzip       = pcmcp_field($user->oxuser__oxzip->value ?? '');
    $order->oxorder__oxbillcity      = pcmcp_field($user->oxuser__oxcity->value ?? '');
    $order->oxorder__oxbillcountryid = pcmcp_field($user->oxuser__oxcountryid->value ?? '');
    $order->oxorder__oxbillemail     = pcmcp_field($user->oxuser__oxusername->value);

    // Save order without mails / voucher logic
    pcmcp_save($order, "order ordernr=$ordernr");

    // Create oxorderarticles rows
    foreach ($resolved as $r) {
        /** @var \OxidEsales\Eshop\Application\Model\Article $article */
        $article = $r['article'];

        /** @var \OxidEsales\Eshop\Application\Model\OrderArticle $oa */
        $oa = oxNew(\OxidEsales\Eshop\Application\Model\OrderArticle::class);
        $oa->setId(pcmcp_uid());

        $oa->oxorderarticles__oxorderid      = pcmcp_field($order->getId());
        $oa->oxorderarticles__oxartid        = pcmcp_field($article->getId());
        $oa->oxorderarticles__oxartnum       = pcmcp_field($article->oxarticles__oxartnum->value);
        $oa->oxorderarticles__oxamount       = pcmcp_field((string) $r['amount']);
        $oa->oxorderarticles__oxtitle        = pcmcp_field($article->oxarticles__oxtitle->value);
        $oa->oxorderarticles__oxshortdesc    = pcmcp_field($article->oxarticles__oxshortdesc->value ?? '');
        $oa->oxorderarticles__oxprice        = pcmcp_field((string) $r['line_brutto']);
        $oa->oxorderarticles__oxbprice       = pcmcp_field((string) $r['unit_brutto']);
        $oa->oxorderarticles__oxnprice       = pcmcp_field((string) round($r['line_brutto'] / (1 + $r['vat'] / 100), 2));
        $oa->oxorderarticles__oxbrutprice    = pcmcp_field((string) $r['line_brutto']);
        $oa->oxorderarticles__oxnetprice     = pcmcp_field((string) round($r['line_brutto'] / (1 + $r['vat'] / 100), 2));
        $oa->oxorderarticles__oxvat          = pcmcp_field((string) $r['vat']);
        $oa->oxorderarticles__oxstorno       = pcmcp_field('0');

        pcmcp_save($oa, "orderarticle order=$ordernr artnum={$article->oxarticles__oxartnum->value}");
    }

        $db->commitTransaction();
    } catch (\Throwable $e) {
        // Never let a rollback failure mask the original cause.
        try {
            $db->rollbackTransaction();
        } catch (\Throwable $rollbackErr) {
            fwrite(STDERR, "pc-mcp-oxid[order_create]: rollback failed after error — {$rollbackErr->getMessage()}\n");
        }
        throw $e;
    }

    return [
        'oxid'         => $order->getId(),
        'oxordernr'    => $ordernr,
        'total_brutto' => $totalBrutto,
        'total_net'    => $totalNet,
        'total_vat'    => $totalVat,
        'articles'     => count($resolved),
    ];
}

// ---------------------------------------------------------------------------
// Search Tools (OXID ListModel based)
// ---------------------------------------------------------------------------

function tool_oxid_user_search(array $args): array
{
    OxidBootstrap::ensure();

    /** @var \OxidEsales\Eshop\Application\Model\User $user */
    $user = oxNew(\OxidEsales\Eshop\Application\Model\User::class);
    $view = $user->getViewName();

    $where  = ['1=1'];
    $params = [];
    if (!empty($args['email'])) {
        $where[]  = "OXUSERNAME LIKE ? ESCAPE '\\\\'";
        $params[] = pcmcp_like((string) $args['email']);
    }
    if (!empty($args['firstname'])) {
        $where[]  = "OXFNAME LIKE ? ESCAPE '\\\\'";
        $params[] = pcmcp_like((string) $args['firstname']);
    }
    if (!empty($args['lastname'])) {
        $where[]  = "OXLNAME LIKE ? ESCAPE '\\\\'";
        $params[] = pcmcp_like((string) $args['lastname']);
    }
    if (!empty($args['company'])) {
        $where[]  = "OXCOMPANY LIKE ? ESCAPE '\\\\'";
        $params[] = pcmcp_like((string) $args['company']);
    }
    if (!empty($args['customer_number'])) {
        $where[]  = 'OXCUSTNR = ?';
        $params[] = (int) $args['customer_number'];
    }
    if (!empty($args['zip'])) {
        $where[]  = "OXZIP LIKE ? ESCAPE '\\\\'";
        $params[] = pcmcp_like((string) $args['zip']);
    }
    if (!empty($args['city'])) {
        $where[]  = "OXCITY LIKE ? ESCAPE '\\\\'";
        $params[] = pcmcp_like((string) $args['city']);
    }
    if (!empty($args['country_id'])) {
        $where[]  = 'OXCOUNTRYID = ?';
        $params[] = (string) $args['country_id'];
    }
    if (array_key_exists('active', $args) && $args['active'] !== null) {
        $where[]  = 'OXACTIVE = ?';
        $params[] = pcmcp_bool($args['active']) ? '1' : '0';
    }

    [$limit, $offset] = pcmcp_limit_offset($args);
    // Whitelist statt SELECT *: oxv_oxuser enthaelt OXPASSWORD/OXPASSSALT/OXBONI
    // — die wuerden sonst in jeder MCP-Response landen.
    $sql = "SELECT " . USER_PUBLIC_COLUMNS . " FROM $view WHERE " . implode(' AND ', $where)
         . " ORDER BY OXREGISTER DESC LIMIT $limit OFFSET $offset";
    $items = pcmcp_fetch_rows($sql, $params);
    return ['count' => count($items), 'limit' => $limit, 'offset' => $offset, 'items' => $items];
}

function tool_oxid_article_search(array $args): array
{
    OxidBootstrap::ensure();

    /** @var \OxidEsales\Eshop\Application\Model\Article $article */
    $article = oxNew(\OxidEsales\Eshop\Application\Model\Article::class);
    $view = $article->getViewName();

    $where  = ['1=1'];
    $params = [];
    $join   = '';
    if (!empty($args['artnum'])) {
        $where[]  = "a.OXARTNUM LIKE ? ESCAPE '\\\\'";
        $params[] = pcmcp_like((string) $args['artnum']);
    }
    if (!empty($args['title'])) {
        $where[]  = "a.OXTITLE LIKE ? ESCAPE '\\\\'";
        $params[] = pcmcp_like((string) $args['title']);
    }
    if (array_key_exists('active', $args) && $args['active'] !== null) {
        $where[]  = 'a.OXACTIVE = ?';
        $params[] = pcmcp_bool($args['active']) ? '1' : '0';
    }
    if (!empty($args['category_id'])) {
        $join     = ' INNER JOIN oxobject2category o2c ON o2c.OXOBJECTID = a.OXID';
        $where[]  = 'o2c.OXCATNID = ?';
        $params[] = (string) $args['category_id'];
    }

    [$limit, $offset] = pcmcp_limit_offset($args);
    $sql = "SELECT a.* FROM $view a$join WHERE " . implode(' AND ', $where)
         . " ORDER BY a.OXTIMESTAMP DESC LIMIT $limit OFFSET $offset";
    $items = pcmcp_fetch_rows($sql, $params);
    return ['count' => count($items), 'limit' => $limit, 'offset' => $offset, 'items' => $items];
}

function tool_oxid_category_search(array $args): array
{
    OxidBootstrap::ensure();

    /** @var \OxidEsales\Eshop\Application\Model\Category $category */
    $category = oxNew(\OxidEsales\Eshop\Application\Model\Category::class);
    $view = $category->getViewName();

    $where  = ['1=1'];
    $params = [];
    if (!empty($args['title'])) {
        $where[]  = "OXTITLE LIKE ? ESCAPE '\\\\'";
        $params[] = pcmcp_like((string) $args['title']);
    }
    if (!empty($args['parent_id'])) {
        $where[]  = 'OXPARENTID = ?';
        $params[] = (string) $args['parent_id'];
    }
    if (array_key_exists('active', $args) && $args['active'] !== null) {
        $where[]  = 'OXACTIVE = ?';
        $params[] = pcmcp_bool($args['active']) ? '1' : '0';
    }

    [$limit, $offset] = pcmcp_limit_offset($args);
    $sql = "SELECT * FROM $view WHERE " . implode(' AND ', $where)
         . " ORDER BY OXSORT, OXTITLE LIMIT $limit OFFSET $offset";
    $items = pcmcp_fetch_rows($sql, $params);
    return ['count' => count($items), 'limit' => $limit, 'offset' => $offset, 'items' => $items];
}

function tool_oxid_order_search(array $args): array
{
    OxidBootstrap::ensure();

    /** @var \OxidEsales\Eshop\Application\Model\Order $order */
    $order = oxNew(\OxidEsales\Eshop\Application\Model\Order::class);
    $view = $order->getViewName();

    $where  = ['1=1'];
    $params = [];
    if (!empty($args['user_id'])) {
        $where[]  = 'OXUSERID = ?';
        $params[] = (string) $args['user_id'];
    }
    if (!empty($args['email'])) {
        $where[]  = "OXBILLEMAIL LIKE ? ESCAPE '\\\\'";
        $params[] = pcmcp_like((string) $args['email']);
    }
    if (!empty($args['ordernr'])) {
        $where[]  = 'OXORDERNR = ?';
        $params[] = (int) $args['ordernr'];
    }
    if (!empty($args['folder'])) {
        $where[]  = 'OXFOLDER = ?';
        $params[] = (string) $args['folder'];
    }
    if (!empty($args['date_from'])) {
        $where[]  = 'OXORDERDATE >= ?';
        $params[] = (string) $args['date_from'];
    }
    if (!empty($args['date_to'])) {
        $where[]  = 'OXORDERDATE <= ?';
        $params[] = pcmcp_normalize_date_to((string) $args['date_to']);
    }

    [$limit, $offset] = pcmcp_limit_offset($args);
    // Whitelist statt SELECT *: legacy CC-Felder (OXCARDNR/OXCARDCVC2) und
    // modul-erweiterte Spalten bleiben aussen vor.
    $sql = "SELECT " . ORDER_PUBLIC_COLUMNS . " FROM $view WHERE " . implode(' AND ', $where)
         . " ORDER BY OXORDERDATE DESC LIMIT $limit OFFSET $offset";
    $items = pcmcp_fetch_rows($sql, $params);

    if (!empty($items) && pcmcp_bool($args['with_articles'] ?? false, false)) {
        $items = pcmcp_attach_order_articles($items);
    }

    return ['count' => count($items), 'limit' => $limit, 'offset' => $offset, 'items' => $items];
}

/**
 * Hydriert eine Liste von oxorder-Rows mit ihren oxorderarticles. EINE Query
 * fuer alle Orders, dann per OXORDERID gruppieren — vermeidet N+1.
 */
function pcmcp_attach_order_articles(array $orders): array
{
    $ids = [];
    foreach ($orders as $o) {
        if (!empty($o['oxid'])) $ids[] = $o['oxid'];
    }
    if (!$ids) return $orders;

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $rows = pcmcp_fetch_rows(
        "SELECT OXID, OXORDERID, OXARTNUM, OXTITLE, OXAMOUNT, OXBPRICE, OXBRUTPRICE, "
      . "OXNETPRICE, OXVAT, OXSTORNO "
      . "FROM oxorderarticles WHERE OXORDERID IN ($placeholders) "
      . "ORDER BY OXORDERID, OXARTNUM",
        $ids
    );
    $byOrder = [];
    foreach ($rows as $r) {
        $byOrder[$r['oxorderid'] ?? ''][] = $r;
    }
    foreach ($orders as &$o) {
        $oid = $o['oxid'] ?? '';
        $o['articles'] = $byOrder[$oid] ?? [];
    }
    unset($o);
    return $orders;
}

function tool_oxid_order_get(array $args): array
{
    pcmcp_require($args, ['order_id']);
    OxidBootstrap::ensure();

    $db = pcmcp_db();
    $orderId = (string) $args['order_id'];

    // Akzeptiere sowohl OXID (Hex/UUID) als auch OXORDERNR (numerisch)
    $cols = ORDER_PUBLIC_COLUMNS;
    if (ctype_digit($orderId)) {
        $row = $db->getRow("SELECT $cols FROM oxorder WHERE OXORDERNR = ?", [(int) $orderId]);
    } else {
        $row = $db->getRow("SELECT $cols FROM oxorder WHERE OXID = ?", [$orderId]);
    }
    if (!$row) {
        throw new \RuntimeException("Order not found: $orderId");
    }
    $order = array_change_key_case($row, CASE_LOWER);

    $articles = pcmcp_fetch_rows(
        'SELECT OXID, OXORDERID, OXARTNUM, OXTITLE, OXAMOUNT, OXBPRICE, OXBRUTPRICE, '
      . 'OXNETPRICE, OXVAT, OXSTORNO, OXSELVARIANT, OXSHORTDESC '
      . 'FROM oxorderarticles WHERE OXORDERID = ? ORDER BY OXARTNUM',
        [$order['oxid']]
    );

    return [
        'order'    => $order,
        'articles' => $articles,
        'count'    => count($articles),
    ];
}

function tool_oxid_order_update(array $args): array
{
    pcmcp_assert_writable('oxid_order_update');
    pcmcp_require($args, ['order_id']);
    OxidBootstrap::ensure();

    $orderId = (string) $args['order_id'];
    $db = pcmcp_db();

    if (ctype_digit($orderId)) {
        $resolvedId = (string) $db->getOne('SELECT OXID FROM oxorder WHERE OXORDERNR = ?', [(int) $orderId]);
    } else {
        $resolvedId = (string) $db->getOne('SELECT OXID FROM oxorder WHERE OXID = ?', [$orderId]);
    }
    if ($resolvedId === '') {
        throw new \RuntimeException("Order not found: $orderId");
    }

    /** @var \OxidEsales\Eshop\Application\Model\Order $order */
    $order = oxNew(\OxidEsales\Eshop\Application\Model\Order::class);
    if (!$order->load($resolvedId)) {
        throw new \RuntimeException("Order load failed: $resolvedId");
    }

    // Whitelist — alles andere wuerde Voucher/Stock/Steuer-Logik durcheinander
    // bringen oder PCI-relevante Felder beruehren.
    $applied = [];
    if (array_key_exists('folder', $args) && $args['folder'] !== null && $args['folder'] !== '') {
        $order->oxorder__oxfolder = pcmcp_field((string) $args['folder']);
        $applied['folder'] = (string) $args['folder'];
    }
    if (array_key_exists('trackcode', $args) && $args['trackcode'] !== null) {
        $order->oxorder__oxtrackcode = pcmcp_field((string) $args['trackcode']);
        $applied['trackcode'] = (string) $args['trackcode'];
    }
    if (array_key_exists('paid', $args) && $args['paid'] !== null) {
        $paid = pcmcp_bool($args['paid']);
        $order->oxorder__oxpaid = pcmcp_field($paid ? date('Y-m-d H:i:s') : '0000-00-00 00:00:00');
        $applied['paid'] = $paid;
    }
    if (array_key_exists('sent', $args) && $args['sent'] !== null) {
        $sent = pcmcp_bool($args['sent']);
        $order->oxorder__oxsenddate = pcmcp_field($sent ? date('Y-m-d H:i:s') : '0000-00-00 00:00:00');
        $applied['sent'] = $sent;
    }
    if (array_key_exists('transstatus', $args) && $args['transstatus'] !== null && $args['transstatus'] !== '') {
        $order->oxorder__oxtransstatus = pcmcp_field((string) $args['transstatus']);
        $applied['transstatus'] = (string) $args['transstatus'];
    }
    if (array_key_exists('billnr', $args) && $args['billnr'] !== null) {
        $order->oxorder__oxbillnr = pcmcp_field((string) $args['billnr']);
        $applied['billnr'] = (string) $args['billnr'];
    }

    if (!$applied) {
        throw new \InvalidArgumentException(
            'No updatable fields provided. Allowed: folder, trackcode, paid, sent, transstatus, billnr.'
        );
    }

    pcmcp_save($order, "order update oxid=$resolvedId");

    return [
        'oxid'      => $resolvedId,
        'oxordernr' => (int) ($order->oxorder__oxordernr->value ?? 0),
        'applied'   => $applied,
    ];
}

// ---------------------------------------------------------------------------
// Server Instructions (via MCP initialize result.instructions)
// ---------------------------------------------------------------------------

function pcmcp_server_instructions(): string
{
    return <<<TXT
OXID eShop MCP Server (pc-mcp-oxid) — liest und schreibt OXID-Daten direkt via Model-API.

DSGVO-HINWEIS (WICHTIG):
Dieser MCP liefert LIVE-Daten aus oxuser/oxorder. Ergebnisse koennen personenbezogene
Daten (Namen, E-Mails, Adressen, Telefonnummern) enthalten. Nur in autorisierten
Kontexten verarbeiten/ausgeben. Keine Weitergabe an Dritte, keine Speicherung ausserhalb
des autorisierten Arbeitskontexts.

Output-Konvention (WICHTIG):
- Gib Listen/Tabellen-Ergebnisse IMMER vollstaendig aus. Alle Eintraege in EINER Tabelle
  mit Status-Spalte (aktiv/inaktiv etc.) — nicht nach Status, Typ oder Kategorie in
  separate Gruppen aufsplitten. Keine Zusammenfassungen oder Filter-Gruppierungen,
  ausser der User fordert sie explizit an.
- Alle Spalten des Results (oxid, title, parent_id, sort, active, ...) in der Tabelle
  zeigen — der User filtert/gruppiert selbst.

Such-Semantik:
- String-Filter (email, firstname, lastname, company, city, zip, title, artnum) nutzen
  SQL LIKE mit %...% (Teilstring-Match).
- Exact-Filter: country_id, category_id, parent_id, user_id, customer_number, ordernr.
- Datum: date_from/date_to im Format YYYY-MM-DD oder YYYY-MM-DD HH:MM:SS.
  date_to ohne Uhrzeit wird automatisch auf 23:59:59 erweitert (Tag inklusiv).

Read/Write:
- Lese-Tools: oxid_info, oxid_*_search, oxid_order_get.
- Schreib-Tools: oxid_*_create, oxid_order_update — koennen via
  PCMCP_READONLY=1|true|yes|on global deaktiviert werden.
- oxid_order_create lehnt Mixed-VAT-Warenkoerbe ab. Stock/Vouchers/Mails nicht
  angefasst. oxid_order_update aendert nur Whitelist: folder, trackcode, paid,
  sent, transstatus, billnr.

Spalten-Hygiene:
- oxid_user_search liefert eine kuratierte Spalten-Whitelist — KEINE
  OXPASSWORD/OXPASSSALT/OXBONI.
- oxid_order_search/get liefern eine kuratierte Spalten-Whitelist — KEINE
  Legacy-Zahlungsfelder (OXCARDNR/OXCARDCVC2) und keine modul-erweiterten
  Spalten.

Multishop:
- oxid_info.shops_seen / .multishop zeigen, ob mehrere OXSHOPID-Werte vorliegen.
  Searches filtern aktuell NICHT nach Shop — bei Multishop-EE manuell mit
  oxshop-spezifischen Folge-Queries kombinieren.
TXT;
}

// ---------------------------------------------------------------------------
// Tool Schemas
// ---------------------------------------------------------------------------

function pcmcp_tool_schemas(): array
{
    return [
        [
            'name'        => 'oxid_info',
            'description' => 'Zeigt Verbindungsinfo: Shop-Version, DB, aktive Theme. Smoke-Test der OXID-Bootstrap.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => new \stdClass(),
            ],
        ],
        [
            'name'        => 'oxid_article_create',
            'description' => 'Legt einen OXID-Artikel an (oxarticles + oxartextends + optionale Kategoriezuordnung). '
                           . 'Fehler bei doppelter OXARTNUM.',
            'inputSchema' => [
                'type'     => 'object',
                'required' => ['title', 'artnum', 'price'],
                'properties' => [
                    'title'            => ['type' => 'string'],
                    'artnum'           => ['type' => 'string'],
                    'price'            => ['type' => 'number'],
                    'shortdesc'        => ['type' => 'string'],
                    'longdesc'         => ['type' => 'string'],
                    'stock'            => ['type' => 'integer', 'default' => 0],
                    'active'           => ['type' => 'boolean', 'default' => true],
                    'tax'              => ['type' => 'number', 'description' => 'MwSt. in % (z.B. 19)'],
                    'weight'           => ['type' => 'number'],
                    'vendor_id'        => ['type' => 'string'],
                    'manufacturer_id'  => ['type' => 'string'],
                    'category_ids'     => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
            ],
        ],
        [
            'name'        => 'oxid_category_create',
            'description' => 'Legt eine OXID-Kategorie an. parent_id optional (default: oxrootid = Top-Level).',
            'inputSchema' => [
                'type'     => 'object',
                'required' => ['title'],
                'properties' => [
                    'title'     => ['type' => 'string'],
                    'parent_id' => ['type' => 'string', 'default' => 'oxrootid'],
                    'sort'      => ['type' => 'integer', 'default' => 0],
                    'active'    => ['type' => 'boolean', 'default' => true],
                    'shortdesc' => ['type' => 'string'],
                    'longdesc'  => ['type' => 'string'],
                ],
            ],
        ],
        [
            'name'        => 'oxid_user_create',
            'description' => 'Legt einen Kunden an (oxuser). Passwort wird OXID-konform gehasht. '
                           . 'Fehler bei doppelter E-Mail. Default-Land: Deutschland.',
            'inputSchema' => [
                'type'     => 'object',
                'required' => ['email', 'firstname', 'lastname'],
                'properties' => [
                    'email'           => ['type' => 'string'],
                    'firstname'       => ['type' => 'string'],
                    'lastname'        => ['type' => 'string'],
                    'password'        => ['type' => 'string', 'description' => 'Optional, sonst zufällig generiert.'],
                    'salutation'      => ['type' => 'string', 'enum' => ['MR', 'MRS'], 'default' => 'MR'],
                    'street'          => ['type' => 'string'],
                    'streetnr'        => ['type' => 'string'],
                    'zip'             => ['type' => 'string'],
                    'city'            => ['type' => 'string'],
                    'country_id'      => ['type' => 'string', 'description' => 'OXID der Country (default: DE)'],
                    'company'         => ['type' => 'string'],
                    'customer_number' => ['type' => 'integer'],
                ],
            ],
        ],
        [
            'name'        => 'oxid_user_search',
            'description' => 'Sucht Kunden (oxuser). Alle Filter sind optional und kombinierbar. '
                           . 'String-Felder nutzen LIKE (Teilstring), country_id ist exact match.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'email'           => ['type' => 'string'],
                    'firstname'       => ['type' => 'string'],
                    'lastname'        => ['type' => 'string'],
                    'company'         => ['type' => 'string'],
                    'customer_number' => ['type' => 'integer'],
                    'zip'             => ['type' => 'string', 'description' => 'PLZ Teilstring/Prefix, z.B. "9" fuer alle PLZ beginnend mit 9'],
                    'city'            => ['type' => 'string'],
                    'country_id'      => ['type' => 'string', 'description' => 'OXID der Country, exact match'],
                    'active'          => ['type' => 'boolean'],
                    'limit'           => ['type' => 'integer', 'default' => 25, 'maximum' => 500, 'description' => 'Default 25, Cap 500 (via PCMCP_MAX_LIMIT env ueberschreibbar)'],
                    'offset'          => ['type' => 'integer', 'default' => 0],
                ],
            ],
        ],
        [
            'name'        => 'oxid_article_search',
            'description' => 'Sucht Artikel (oxarticles). artnum/title nutzen LIKE. '
                           . 'category_id filtert über oxobject2category.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'artnum'      => ['type' => 'string'],
                    'title'       => ['type' => 'string'],
                    'active'      => ['type' => 'boolean'],
                    'category_id' => ['type' => 'string'],
                    'limit'       => ['type' => 'integer', 'default' => 25, 'maximum' => 500, 'description' => 'Default 25, Cap 500 (via PCMCP_MAX_LIMIT env ueberschreibbar)'],
                    'offset'      => ['type' => 'integer', 'default' => 0],
                ],
            ],
        ],
        [
            'name'        => 'oxid_category_search',
            'description' => 'Sucht Kategorien (oxcategories). title nutzt LIKE. '
                           . 'parent_id=oxrootid listet Top-Level-Kategorien.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'title'     => ['type' => 'string'],
                    'parent_id' => ['type' => 'string'],
                    'active'    => ['type' => 'boolean'],
                    'limit'     => ['type' => 'integer', 'default' => 25, 'maximum' => 500, 'description' => 'Default 25, Cap 500 (via PCMCP_MAX_LIMIT env ueberschreibbar)'],
                    'offset'    => ['type' => 'integer', 'default' => 0],
                ],
            ],
        ],
        [
            'name'        => 'oxid_order_search',
            'description' => 'Sucht Bestellungen (oxorder). email filtert auf OXBILLEMAIL. '
                           . 'date_from/date_to im Format YYYY-MM-DD HH:MM:SS oder YYYY-MM-DD (Tag inklusiv). '
                           . 'with_articles=true joint oxorderarticles als items[].articles[]. '
                           . 'Spalten-Whitelist — keine Legacy-Zahlungsfelder.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'user_id'       => ['type' => 'string'],
                    'email'         => ['type' => 'string'],
                    'ordernr'       => ['type' => 'integer'],
                    'folder'        => ['type' => 'string'],
                    'date_from'     => ['type' => 'string'],
                    'date_to'       => ['type' => 'string', 'description' => 'YYYY-MM-DD wird automatisch auf 23:59:59 erweitert.'],
                    'with_articles' => ['type' => 'boolean', 'default' => false, 'description' => 'Joint oxorderarticles per Bestellung (ein extra Query, batched).'],
                    'limit'         => ['type' => 'integer', 'default' => 25, 'maximum' => 500, 'description' => 'Default 25, Cap 500 (via PCMCP_MAX_LIMIT env ueberschreibbar)'],
                    'offset'        => ['type' => 'integer', 'default' => 0],
                ],
            ],
        ],
        [
            'name'        => 'oxid_order_get',
            'description' => 'Liefert eine einzelne Bestellung samt aller oxorderarticles. '
                           . 'order_id akzeptiert OXID (Hex/UUID) oder OXORDERNR (numerisch). '
                           . 'Spalten-Whitelist — keine Legacy-Zahlungsfelder.',
            'inputSchema' => [
                'type'     => 'object',
                'required' => ['order_id'],
                'properties' => [
                    'order_id' => ['type' => 'string', 'description' => 'OXID oder OXORDERNR.'],
                ],
            ],
        ],
        [
            'name'        => 'oxid_order_update',
            'description' => 'Aktualisiert eine Bestellung. Whitelist: folder, trackcode, paid, sent, transstatus, billnr. '
                           . 'Disabled bei PCMCP_READONLY=truthy. Mindestens ein Update-Feld erforderlich.',
            'inputSchema' => [
                'type'     => 'object',
                'required' => ['order_id'],
                'properties' => [
                    'order_id'    => ['type' => 'string', 'description' => 'OXID oder OXORDERNR.'],
                    'folder'      => ['type' => 'string', 'description' => 'z.B. ORDERFOLDER_NEW, ORDERFOLDER_FINISHED.'],
                    'trackcode'   => ['type' => 'string'],
                    'paid'        => ['type' => 'boolean', 'description' => 'true: setzt OXPAID auf NOW(); false: 0000-00-00 00:00:00.'],
                    'sent'        => ['type' => 'boolean', 'description' => 'true: setzt OXSENDDATE auf NOW(); false: 0000-00-00 00:00:00.'],
                    'transstatus' => ['type' => 'string', 'description' => 'z.B. OK, NOT_FINISHED, ERROR.'],
                    'billnr'      => ['type' => 'string'],
                ],
            ],
        ],
        [
            'name'        => 'oxid_order_create',
            'description' => 'Legt eine Bestellung an (oxorder + oxorderarticles). Stock wird NICHT reduziert, '
                           . 'keine Mails versendet, keine Discounts/Voucher berechnet. Billing-Adresse wird aus '
                           . 'dem User übernommen. Mixed-VAT-Warenkörbe werden abgelehnt (nur EIN VAT-Satz). '
                           . 'Disabled bei PCMCP_READONLY=truthy.',
            'inputSchema' => [
                'type'     => 'object',
                'required' => ['user_id', 'articles'],
                'properties' => [
                    'user_id'     => ['type' => 'string'],
                    'articles'    => [
                        'type'  => 'array',
                        'items' => [
                            'type' => 'object',
                            'required' => ['artnum'],
                            'properties' => [
                                'artnum' => ['type' => 'string'],
                                'amount' => ['type' => 'integer', 'default' => 1],
                            ],
                        ],
                    ],
                    'payment_id'  => ['type' => 'string', 'default' => 'oxidinvoice'],
                    'delivery_id' => ['type' => 'string', 'default' => 'oxidstandard'],
                    'ordernr'     => ['type' => 'integer', 'description' => 'Optional, sonst MAX+1'],
                    'folder'      => ['type' => 'string', 'default' => 'ORDERFOLDER_NEW'],
                ],
            ],
        ],
    ];
}

// ---------------------------------------------------------------------------
// MCP JSON-RPC stdio loop
// ---------------------------------------------------------------------------

class McpServer
{
    private array $cfg;
    private bool $debug;

    public function __construct(array $cfg)
    {
        $this->cfg   = $cfg;
        $this->debug = (getenv('PCMCP_DEBUG') === '1');
    }

    public function run(): void
    {
        $stdin = fopen('php://stdin', 'r');
        if ($stdin === false) {
            fwrite(STDERR, "pc-mcp-oxid: cannot open stdin\n");
            exit(1);
        }
        while (!feof($stdin)) {
            $line = fgets($stdin);
            if ($line === false) break;
            $line = trim($line);
            if ($line === '') continue;

            $msg = json_decode($line, true);
            if (!is_array($msg)) {
                // Don't log full payload — may contain PII/secrets.
                $bytes = strlen($line);
                fwrite(STDERR, "pc-mcp-oxid: malformed input ($bytes bytes) — skipped\n");
                continue;
            }
            $this->handle($msg);
        }
    }

    private function handle(array $msg): void
    {
        $method = (string) ($msg['method'] ?? '');
        $id     = $msg['id'] ?? null;
        $params = $msg['params'] ?? [];

        try {
            switch ($method) {
                case 'initialize':
                    $this->respond($id, [
                        'protocolVersion' => MCP_PROTO_VERSION,
                        'capabilities'    => ['tools' => new \stdClass()],
                        'serverInfo'      => [
                            'name'    => SERVER_NAME,
                            'version' => SERVER_VERSION,
                        ],
                        'instructions'    => pcmcp_server_instructions(),
                    ]);
                    return;

                case 'notifications/initialized':
                case 'initialized':
                    return; // notification, no response

                case 'tools/list':
                    $this->respond($id, ['tools' => pcmcp_tool_schemas()]);
                    return;

                case 'tools/call':
                    $name = (string) ($params['name'] ?? '');
                    $args = (array) ($params['arguments'] ?? []);
                    $this->dispatchToolCall($id, $name, $args);
                    return;

                case 'ping':
                    $this->respond($id, new \stdClass());
                    return;

                default:
                    if ($id !== null) {
                        $this->error($id, -32601, "Method not found: $method");
                    }
            }
        } catch (\Throwable $e) {
            $this->logException('handle', $e, $method);
            if ($id !== null) {
                $this->error($id, -32603, 'Internal error');
            }
        }
    }

    private function dispatchToolCall($id, string $name, array $args): void
    {
        try {
            switch ($name) {
                case 'oxid_info':
                    $result = tool_oxid_info($args, $this->cfg);
                    break;
                case 'oxid_article_create':
                    $result = tool_oxid_article_create($args);
                    break;
                case 'oxid_category_create':
                    $result = tool_oxid_category_create($args);
                    break;
                case 'oxid_user_create':
                    $result = tool_oxid_user_create($args);
                    break;
                case 'oxid_order_create':
                    $result = tool_oxid_order_create($args);
                    break;
                case 'oxid_user_search':
                    $result = tool_oxid_user_search($args);
                    break;
                case 'oxid_article_search':
                    $result = tool_oxid_article_search($args);
                    break;
                case 'oxid_category_search':
                    $result = tool_oxid_category_search($args);
                    break;
                case 'oxid_order_search':
                    $result = tool_oxid_order_search($args);
                    break;
                case 'oxid_order_get':
                    $result = tool_oxid_order_get($args);
                    break;
                case 'oxid_order_update':
                    $result = tool_oxid_order_update($args);
                    break;
                default:
                    // Unknown tools are a protocol error, not a tool-level error.
                    $this->error($id, -32602, "Unknown tool: $name");
                    return;
            }

            try {
                $text = json_encode(
                    $result,
                    JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE
                );
            } catch (\JsonException $je) {
                throw new \RuntimeException('Tool result is not JSON-encodable: ' . $je->getMessage(), 0, $je);
            }
            $this->respond($id, [
                'content' => [
                    ['type' => 'text', 'text' => $text],
                ],
            ]);
        } catch (\Throwable $e) {
            $this->logException("tool:$name", $e);
            // Symmetrische Redaction: STDERR-Log und MCP-Response erhalten gleiche
            // Behandlung. Bei PCMCP_DEBUG=1 unredigiert fuer Debugging.
            $msg = $this->debug ? $e->getMessage() : pcmcp_redact($e->getMessage());
            $this->toolError($id, $msg);
        }
    }

    /**
     * Structured exception logging with PII-safe defaults.
     * Messages are redacted (email addresses masked) unless PCMCP_DEBUG=1.
     * Stacktraces are only emitted when PCMCP_DEBUG=1.
     */
    private function logException(string $scope, \Throwable $e, string $extra = ''): void
    {
        $line = "pc-mcp-oxid[$scope]";
        if ($extra !== '') {
            $line .= ' (' . $this->redact($extra) . ')';
        }
        $msg = $this->debug ? $e->getMessage() : $this->redact($e->getMessage());
        $line .= ': ' . get_class($e) . ' — ' . $msg;
        fwrite(STDERR, $line . "\n");
        if ($this->debug) {
            fwrite(STDERR, $e->getTraceAsString() . "\n");
        }
    }

    /**
     * Redact common PII patterns from a free-form string (emails, password values).
     * Conservative — we only mask patterns that are highly likely to be sensitive.
     */
    private function redact(string $s): string
    {
        // Mask RFC-5322-ish email addresses
        $s = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '***@***', $s) ?? $s;
        // Mask "password=..." / "password: ..." style fragments (best-effort)
        $s = preg_replace('/(password\s*[:=]\s*)\S+/i', '$1***', $s) ?? $s;
        return $s;
    }

    private function toolError($id, string $message): void
    {
        // Tool errors are reported as result with isError=true (per MCP spec)
        $this->respond($id, [
            'isError' => true,
            'content' => [
                ['type' => 'text', 'text' => "Error: $message"],
            ],
        ]);
    }

    private function respond($id, $result): void
    {
        $msg = ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
        $this->writeMessage($msg, $id);
    }

    private function error($id, int $code, string $message): void
    {
        $msg = [
            'jsonrpc' => '2.0',
            'id'      => $id,
            'error'   => ['code' => $code, 'message' => $message],
        ];
        $this->writeMessage($msg, $id);
    }

    private function writeMessage(array $msg, $id): void
    {
        try {
            $json = json_encode(
                $msg,
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE
            );
        } catch (\JsonException $je) {
            fwrite(STDERR, "pc-mcp-oxid: json_encode failed: {$je->getMessage()}\n");
            $fallback = json_encode([
                'jsonrpc' => '2.0',
                'id'      => $id,
                'error'   => [
                    'code'    => -32603,
                    'message' => 'Internal error: response not JSON-encodable',
                ],
            ], JSON_UNESCAPED_UNICODE);
            echo $fallback . "\n";
            @fflush(STDOUT);
            return;
        }
        echo $json . "\n";
        @fflush(STDOUT);
    }
}

// ---------------------------------------------------------------------------
// Main
// ---------------------------------------------------------------------------

$cfg = pcmcp_load_config();
OxidBootstrap::configure($cfg);
(new McpServer($cfg))->run();
