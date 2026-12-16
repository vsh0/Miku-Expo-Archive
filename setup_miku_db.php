<?php
declare(strict_types=1);

/**
 * setup_miku_db.php
 *
 * 1. Creates the database + all tables from the ER diagram
 *    (songs, setlist_entries, concerts, expos, venues, users, orders,
 *     order_items, merch_products).
 * 2. Scrapes https://mikuexpo.com/history.html and fills
 *    expos, venues and concerts.
 *
 * Run:   php setup_miku_db.php
 * Config (env vars, or edit the defaults below):
 *        DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS
 *
 * Safe to re-run: tables use CREATE IF NOT EXISTS and rows are de-duplicated.
 * Requires PHP 8.0+ with the pdo_mysql, curl, dom and mbstring extensions.
 */

const SOURCE_URL = 'https://mikuexpo.com/history.html';

// Also open each event's own page and store its meta description / og:image
// in expos.description and expos.image_url (slower: one extra request per event).
const FETCH_EXPO_PAGES = false;

function cfg(string $key, string $default): string
{
    $v = getenv($key);
    return ($v === false || $v === '') ? $default : $v;
}

function out(string $msg): void
{
    echo $msg . PHP_EOL;
}

/* ------------------------------------------------------------------ */
/* Database                                                           */
/* ------------------------------------------------------------------ */

function connect(): PDO
{
    $host = cfg('DB_HOST', '127.0.0.1');
    $port = cfg('DB_PORT', '3306');
    $name = cfg('DB_NAME', 'miku_expo');
    $user = cfg('DB_USER', 'root');
    $pass = cfg('DB_PASS', '');

    if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
        throw new InvalidArgumentException('DB_NAME may only contain letters, digits and underscores.');
    }

    $opts = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];

    // Connect without a database first so we can create it.
    $pdo = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $pass, $opts);
    $pdo->exec("CREATE DATABASE IF NOT EXISTS `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo->exec("USE `$name`");
    return $pdo;
}

function createSchema(PDO $pdo): void
{
    $engine = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    // Order matters: parents before children.
    $tables = [
        'expos' => "CREATE TABLE IF NOT EXISTS expos (
            expo_id     INT NOT NULL AUTO_INCREMENT,
            name        VARCHAR(150) NOT NULL,
            `year`      SMALLINT NOT NULL,
            description TEXT NULL,
            image_url   VARCHAR(255) NULL,
            PRIMARY KEY (expo_id),
            UNIQUE KEY uq_expos_name_year (name, `year`)
        ) $engine",

        'venues' => "CREATE TABLE IF NOT EXISTS venues (
            venue_id  INT NOT NULL AUTO_INCREMENT,
            name      VARCHAR(150) NOT NULL,
            city      VARCHAR(100) NOT NULL,
            country   VARCHAR(100) NOT NULL,
            latitude  DECIMAL(9,6) NULL,
            longitude DECIMAL(9,6) NULL,
            PRIMARY KEY (venue_id),
            UNIQUE KEY uq_venues_name_city (name, city)
        ) $engine",

        'concerts' => "CREATE TABLE IF NOT EXISTS concerts (
            concert_id   INT NOT NULL AUTO_INCREMENT,
            expo_id      INT NOT NULL,
            venue_id     INT NOT NULL,
            concert_date DATE NOT NULL,
            notes        TEXT NULL,
            PRIMARY KEY (concert_id),
            UNIQUE KEY uq_concert (expo_id, venue_id, concert_date),
            KEY idx_concerts_venue (venue_id),
            CONSTRAINT fk_concerts_expo  FOREIGN KEY (expo_id)  REFERENCES expos (expo_id)   ON DELETE CASCADE,
            CONSTRAINT fk_concerts_venue FOREIGN KEY (venue_id) REFERENCES venues (venue_id) ON DELETE RESTRICT
        ) $engine",

        'songs' => "CREATE TABLE IF NOT EXISTS songs (
            song_id  INT NOT NULL AUTO_INCREMENT,
            title    VARCHAR(200) NOT NULL,
            producer VARCHAR(150) NULL,
            notes    VARCHAR(255) NULL,
            PRIMARY KEY (song_id)
        ) $engine",

        'setlist_entries' => "CREATE TABLE IF NOT EXISTS setlist_entries (
            entry_id   INT NOT NULL AUTO_INCREMENT,
            concert_id INT NOT NULL,
            song_id    INT NOT NULL,
            position   SMALLINT NOT NULL,
            is_encore  TINYINT(1) NOT NULL DEFAULT 0,
            notes      VARCHAR(255) NULL,
            PRIMARY KEY (entry_id),
            UNIQUE KEY uq_setlist_position (concert_id, position),
            KEY idx_setlist_song (song_id),
            CONSTRAINT fk_setlist_concert FOREIGN KEY (concert_id) REFERENCES concerts (concert_id) ON DELETE CASCADE,
            CONSTRAINT fk_setlist_song    FOREIGN KEY (song_id)    REFERENCES songs (song_id)       ON DELETE RESTRICT
        ) $engine",

        'users' => "CREATE TABLE IF NOT EXISTS users (
            user_id       INT NOT NULL AUTO_INCREMENT,
            username      VARCHAR(50)  NOT NULL,
            email         VARCHAR(255) NOT NULL,
            password_hash VARCHAR(255) NOT NULL,
            is_admin      TINYINT(1)   NOT NULL DEFAULT 0,
            created_at    TIMESTAMP    NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id),
            UNIQUE KEY uq_users_username (username),
            UNIQUE KEY uq_users_email (email)
        ) $engine",

        'merch_products' => "CREATE TABLE IF NOT EXISTS merch_products (
            product_id  INT NOT NULL AUTO_INCREMENT,
            expo_id     INT NULL,
            name        VARCHAR(150) NOT NULL,
            description TEXT NULL,
            category    ENUM('apparel','accessories','figures','posters','music','other') NOT NULL DEFAULT 'other',
            price       DECIMAL(8,2) NOT NULL,
            stock       INT NOT NULL DEFAULT 0,
            image_url   VARCHAR(255) NULL,
            is_active   TINYINT(1) NOT NULL DEFAULT 1,
            PRIMARY KEY (product_id),
            KEY idx_merch_expo (expo_id),
            CONSTRAINT fk_merch_expo FOREIGN KEY (expo_id) REFERENCES expos (expo_id) ON DELETE SET NULL
        ) $engine",

        'orders' => "CREATE TABLE IF NOT EXISTS orders (
            order_id         INT NOT NULL AUTO_INCREMENT,
            user_id          INT NOT NULL,
            total            DECIMAL(10,2) NOT NULL,
            status           ENUM('pending','paid','shipped','delivered','cancelled','refunded') NOT NULL DEFAULT 'pending',
            shipping_address VARCHAR(255) NOT NULL,
            ordered_at       TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (order_id),
            KEY idx_orders_user (user_id),
            CONSTRAINT fk_orders_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE RESTRICT
        ) $engine",

        'order_items' => "CREATE TABLE IF NOT EXISTS order_items (
            order_id   INT NOT NULL,
            product_id INT NOT NULL,
            quantity   INT NOT NULL,
            unit_price DECIMAL(8,2) NOT NULL,
            PRIMARY KEY (order_id, product_id),
            KEY idx_items_product (product_id),
            CONSTRAINT fk_items_order   FOREIGN KEY (order_id)   REFERENCES orders (order_id)          ON DELETE CASCADE,
            CONSTRAINT fk_items_product FOREIGN KEY (product_id) REFERENCES merch_products (product_id) ON DELETE RESTRICT
        ) $engine",
    ];

    foreach ($tables as $name => $sql) {
        $pdo->exec($sql);
        out("  table ready: $name");
    }
}

/* ------------------------------------------------------------------ */
/* HTTP + HTML helpers                                                */
/* ------------------------------------------------------------------ */

function httpGet(string $url): string
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_ENCODING       => '',
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; MikuExpoImporter/1.0)',
        CURLOPT_HTTPHEADER     => ['Accept-Language: en'],
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err  = curl_error($ch);

    if ($body === false || $code >= 400) {
        throw new RuntimeException("GET $url failed (HTTP $code) $err");
    }
    return (string) $body;
}

function loadDom(string $html): DOMDocument
{
    $dom = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    // The XML prefix forces libxml to treat the input as UTF-8.
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    return $dom;
}

function cleanText(string $s): string
{
    return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $s));
}

function absoluteUrl(string $href, string $base): string
{
    if (preg_match('#^https?://#i', $href)) {
        return $href;
    }
    $p = parse_url($base);
    $origin = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    if (str_starts_with($href, '//')) {
        return $p['scheme'] . ':' . $href;
    }
    if (str_starts_with($href, '/')) {
        return $origin . $href;
    }
    $dir = rtrim(dirname($p['path'] ?? '/'), '/');
    return $origin . $dir . '/' . $href;
}

function ancestorHref(DOMNode $n): ?string
{
    for ($p = $n->parentNode; $p instanceof DOMElement; $p = $p->parentNode) {
        if (strtolower($p->nodeName) === 'a' && $p->hasAttribute('href')) {
            return $p->getAttribute('href');
        }
    }
    return null;
}

/* ------------------------------------------------------------------ */
/* Scraping                                                           */
/* ------------------------------------------------------------------ */

/**
 * "Apr. 12-13, 2026" => ['2026-04-12', '2026-04-13']
 * "June 5, 2022"     => ['2022-06-05']
 * Returns null if the text is not a date.
 */
function parseDateRange(string $s): ?array
{
    static $months = [
        'jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6,
        'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12,
    ];

    if (!preg_match('/^([A-Za-z]{3,9})\.?\s+(\d{1,2})(?:\s*[-–]\s*(\d{1,2}))?,\s*(\d{4})$/u', $s, $m)) {
        return null;
    }
    $mon = $months[strtolower(substr($m[1], 0, 3))] ?? null;
    $d1  = (int) $m[2];
    $d2  = ($m[3] ?? '') !== '' ? (int) $m[3] : $d1;
    $y   = (int) $m[4];

    if ($mon === null || $d2 < $d1 || !checkdate($mon, $d1, $y) || !checkdate($mon, $d2, $y)) {
        return null;
    }
    $dates = [];
    for ($d = $d1; $d <= $d2; $d++) {
        $dates[] = sprintf('%04d-%02d-%02d', $y, $mon, $d);
    }
    return $dates;
}

/**
 * "Chicago, IL" => ['Chicago', false]
 * "Sapporo (Online)" => ['Sapporo', true]
 * "Washington, D.C." => ['Washington', false]
 */
function normalizeCity(string $raw): array
{
    $online = (bool) preg_match('/\(online\)/i', $raw);
    $city   = trim((string) preg_replace('/\s*\(online\)/i', '', $raw));
    $city   = (string) preg_replace('/,\s*(?:[A-Z]{2}|D\.C\.)$/u', '', $city);
    return [$city, $online];
}

/** The history page only lists cities, so countries come from this lookup. */
function countryForCity(string $city): ?string
{
    static $map = [
        // United States
        'chicago' => 'United States', 'denver' => 'United States', 'seattle' => 'United States',
        'san jose' => 'United States', 'los angeles' => 'United States', 'glendale' => 'United States',
        'grand prairie' => 'United States', 'cedar park' => 'United States', 'duluth' => 'United States',
        'washington' => 'United States', 'newark' => 'United States', 'boston' => 'United States',
        'portland' => 'United States', 'phoenix' => 'United States', 'dallas' => 'United States',
        'austin' => 'United States', 'atlanta' => 'United States', 'orlando' => 'United States',
        'detroit' => 'United States', 'asbury park' => 'United States', 'new york city' => 'United States',
        'san francisco' => 'United States', 'houston' => 'United States',
        // Canada
        'vancouver' => 'Canada', 'hamilton' => 'Canada', 'toronto' => 'Canada', 'montreal' => 'Canada',
        // Mexico
        'mexico city' => 'Mexico', 'monterrey' => 'Mexico',
        // Asia
        'bangkok' => 'Thailand', 'hong kong' => 'Hong Kong', 'jakarta' => 'Indonesia',
        'manila' => 'Philippines', 'singapore' => 'Singapore', 'kuala lumpur' => 'Malaysia',
        'taipei' => 'Taiwan', 'new taipei city' => 'Taiwan', 'seoul' => 'South Korea',
        'shanghai' => 'China', 'beijing' => 'China',
        'fukuoka' => 'Japan', 'osaka' => 'Japan', 'nagoya' => 'Japan', 'sapporo' => 'Japan', 'tokyo' => 'Japan',
        // Oceania
        'auckland' => 'New Zealand', 'brisbane' => 'Australia', 'sydney' => 'Australia',
        'melbourne' => 'Australia', 'perth' => 'Australia',
        // Europe
        'london' => 'United Kingdom', 'brussels' => 'Belgium', 'paris' => 'France',
        'amsterdam' => 'Netherlands', 'düsseldorf' => 'Germany', 'berlin' => 'Germany',
        'cologne' => 'Germany', 'barcelona' => 'Spain',
    ];
    return $map[mb_strtolower($city)] ?? null;
}

/**
 * Reads the visible text of the page as a flat list of tokens and walks it:
 *   event title  ->  [*Tour cancelled]  ->  (date, city, venue)*  ->  next title ...
 * Working on text nodes instead of CSS classes keeps it tolerant of markup changes.
 *
 * @return array<int, array{title:string,url:?string,cancelled:bool,shows:array}>
 */
function parseHistory(string $html, string $baseUrl): array
{
    $dom = loadDom($html);
    $xp  = new DOMXPath($dom);
    $nodes = $xp->query('//body//text()[not(ancestor::script) and not(ancestor::style) and not(ancestor::noscript)]');

    $tokens = [];
    foreach ($nodes as $node) {
        $t = cleanText($node->nodeValue ?? '');
        if ($t === '') {
            continue;
        }
        $href = ancestorHref($node);
        $tokens[] = ['text' => $t, 'href' => $href !== null ? absoluteUrl($href, $baseUrl) : null];
    }

    $expos = [];
    $cur   = null;
    $flush = static function () use (&$cur, &$expos): void {
        if ($cur !== null && $cur['shows']) {
            $expos[] = $cur;
        }
        $cur = null;
    };

    $n = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        $t = $tokens[$i]['text'];

        // Event title (a bare "HATSUNE MIKU EXPO" site name is ignored; it never gets shows)
        if (preg_match('/^HATSUNE MIKU EXPO\b/i', $t) && mb_strlen($t) > 17) {
            $flush();
            $cur = ['title' => $t, 'url' => $tokens[$i]['href'], 'cancelled' => false, 'shows' => []];
            continue;
        }
        if ($cur === null) {
            continue;
        }
        if (preg_match('/tour\s+cancel/i', $t)) {
            $cur['cancelled'] = true;
            continue;
        }
        $dates = parseDateRange($t);
        if ($dates !== null && $i + 2 < $n) {
            [$city, $online] = normalizeCity($tokens[$i + 1]['text']);
            $cur['shows'][] = [
                'dates'  => $dates,
                'city'   => $city,
                'online' => $online,
                'venue'  => $tokens[$i + 2]['text'],
            ];
            $i += 2;
        }
    }
    $flush();

    return $expos;
}

function metaContent(DOMXPath $xp, string $key): ?string
{
    $nodes = $xp->query(sprintf('//meta[@property="%1$s" or @name="%1$s"]/@content', $key));
    if ($nodes && $nodes->length > 0) {
        $v = cleanText($nodes->item(0)->nodeValue ?? '');
        return $v !== '' ? $v : null;
    }
    return null;
}

/** @return array{0:?string,1:?string} [description, image_url] */
function fetchExpoMeta(string $url): array
{
    static $cache = [];
    if (isset($cache[$url])) {
        return $cache[$url];
    }
    try {
        $xp   = new DOMXPath(loadDom(httpGet($url)));
        $desc = metaContent($xp, 'og:description') ?? metaContent($xp, 'description');
        $img  = metaContent($xp, 'og:image');
        if ($img !== null) {
            $img = absoluteUrl($img, $url);
            if (strlen($img) > 255) {
                $img = null;
            }
        }
        return $cache[$url] = [$desc, $img];
    } catch (Throwable $e) {
        out("  (could not read $url: " . $e->getMessage() . ')');
        return $cache[$url] = [null, null];
    }
}

/* ------------------------------------------------------------------ */
/* Import                                                             */
/* ------------------------------------------------------------------ */

function getOrCreateExpo(PDO $pdo, string $name, int $year, ?string $desc, ?string $img): int
{
    $sel = $pdo->prepare('SELECT expo_id FROM expos WHERE name = ? AND `year` = ?');
    $sel->execute([$name, $year]);
    $id = $sel->fetchColumn();

    if ($id !== false) {
        if ($desc !== null || $img !== null) {
            $pdo->prepare('UPDATE expos SET description = COALESCE(description, ?), image_url = COALESCE(image_url, ?) WHERE expo_id = ?')
                ->execute([$desc, $img, $id]);
        }
        return (int) $id;
    }
    $pdo->prepare('INSERT INTO expos (name, `year`, description, image_url) VALUES (?, ?, ?, ?)')
        ->execute([$name, $year, $desc, $img]);
    return (int) $pdo->lastInsertId();
}

function getOrCreateVenue(PDO $pdo, string $name, string $city, string $country): int
{
    $sel = $pdo->prepare('SELECT venue_id FROM venues WHERE name = ? AND city = ?');
    $sel->execute([$name, $city]);
    $id = $sel->fetchColumn();
    if ($id !== false) {
        return (int) $id;
    }
    $pdo->prepare('INSERT INTO venues (name, city, country) VALUES (?, ?, ?)')
        ->execute([$name, $city, $country]);
    return (int) $pdo->lastInsertId();
}

function importExpos(PDO $pdo, array $expos): void
{
    $counts = ['expos' => 0, 'venues' => 0, 'concerts' => 0, 'skipped' => 0];
    $unknownCountries = [];

    $countExpos  = static fn() => (int) $pdo->query('SELECT COUNT(*) FROM expos')->fetchColumn();
    $countVenues = static fn() => (int) $pdo->query('SELECT COUNT(*) FROM venues')->fetchColumn();
    $expos0  = $countExpos();
    $venues0 = $countVenues();

    $findConcert = $pdo->prepare('SELECT concert_id FROM concerts WHERE expo_id = ? AND venue_id = ? AND concert_date = ?');
    $addConcert  = $pdo->prepare('INSERT INTO concerts (expo_id, venue_id, concert_date, notes) VALUES (?, ?, ?, ?)');

    $pdo->beginTransaction();
    try {
        foreach ($expos as $e) {
            $firstDate = $e['shows'][0]['dates'][0];
            $year = preg_match('/\b((?:19|20)\d{2})\b/', $e['title'], $m) ? (int) $m[1] : (int) substr($firstDate, 0, 4);

            [$desc, $img] = [null, null];
            if (FETCH_EXPO_PAGES && $e['url'] !== null) {
                [$desc, $img] = fetchExpoMeta($e['url']);
            }
            $expoId = getOrCreateExpo($pdo, $e['title'], $year, $desc, $img);

            foreach ($e['shows'] as $show) {
                $country = countryForCity($show['city']);
                if ($country === null) {
                    $unknownCountries[$show['city']] = true;
                    $country = 'Unknown';
                }
                $venueId = getOrCreateVenue($pdo, $show['venue'], $show['city'], $country);

                $notes = [];
                if ($show['online']) {
                    $notes[] = 'Online event';
                }
                if ($e['cancelled']) {
                    $notes[] = 'Tour cancelled';
                }
                $notes = $notes ? implode('; ', $notes) : null;

                foreach ($show['dates'] as $date) {
                    $findConcert->execute([$expoId, $venueId, $date]);
                    if ($findConcert->fetchColumn() !== false) {
                        $counts['skipped']++;
                        continue;
                    }
                    $addConcert->execute([$expoId, $venueId, $date, $notes]);
                    $counts['concerts']++;
                }
            }
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }

    $counts['expos']  = $countExpos() - $expos0;
    $counts['venues'] = $countVenues() - $venues0;

    out('');
    out("Inserted: {$counts['expos']} expos, {$counts['venues']} venues, {$counts['concerts']} concerts"
        . " ({$counts['skipped']} already present).");
    if ($unknownCountries) {
        out('No country known for: ' . implode(', ', array_keys($unknownCountries))
            . " (stored as 'Unknown'; add them to countryForCity()).");
    }
}

/* ------------------------------------------------------------------ */
/* Main                                                               */
/* ------------------------------------------------------------------ */

function main(): void
{
    if (PHP_SAPI !== 'cli') {
        header('Content-Type: text/plain; charset=utf-8');
    }

    out('Connecting to MySQL...');
    $pdo = connect();

    out('Creating tables...');
    createSchema($pdo);

    out('Fetching ' . SOURCE_URL . ' ...');
    $expos = parseHistory(httpGet(SOURCE_URL), SOURCE_URL);
    if (!$expos) {
        throw new RuntimeException('No events found on the page. The layout may have changed.');
    }
    $shows = array_sum(array_map(static fn($e) => count($e['shows']), $expos));
    out('Found ' . count($expos) . " events, $shows show lines.");

    importExpos($pdo, $expos);
    out('Done.');
}

if (!defined('MIKU_LIB')) {
    try {
        main();
    } catch (Throwable $e) {
        out('ERROR: ' . $e->getMessage());
        exit(1);
    }
}
