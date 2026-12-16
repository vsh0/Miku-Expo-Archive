<?php
/**
 * dbseeder.php
 *
 * Seeds the database created by db_generator.php with the MIKU EXPO series
 * from VocaDB (https://vocadb.net/Es/82/miku-expo):
 *
 *   Expos            <- one row per VocaDB event in the series
 *   Venues           <- the event's venue (name, address, country, coordinates)
 *   Concerts         <- one row per show day (see concertDates())
 *   Songs            <- songs from the event's VocaDB song list
 *   Setlist_entries  <- the song list, attached to the event's first concert
 *
 * Users, Merchandise, Orders and Order_Items are not touched (VocaDB has no data for them).
 *
 * The VocaDB event page is rendered with JavaScript, so this script reads
 * VocaDB's public JSON API instead.
 *
 * Usage:
 *   Browser:  http://localhost/dbseeder.php          (add ?dry=1 for a dry run)
 *   CLI:      php dbseeder.php                       (add --dry for a dry run)
 *
 * A dry run fetches everything from VocaDB and prints what it found,
 * without connecting to MySQL. Run that first.
 *
 * Needs the curl and mbstring extensions. If cURL reports an SSL certificate
 * error, set the CA_BUNDLE environment variable (or $caBundle below) to the
 * path of a cacert.pem file.
 */

$dbname   = "miku_expo_db";               // same as db_generator.php
$seriesId = 82;                           // from https://vocadb.net/Es/82/miku-expo
$apiBase  = 'https://vocadb.net/api';
$caBundle = getenv('CA_BUNDLE') ?: '';    // e.g. C:\php\extras\cacert.pem
if ($caBundle === '' && is_file(__DIR__ . '/cacert.pem')) {
    $caBundle = __DIR__ . '/cacert.pem';  // or just drop cacert.pem next to this script
}

$isCli  = PHP_SAPI === 'cli';
$dryRun = isset($_GET['dry']) || ($isCli && in_array('--dry', $argv ?? [], true));

if (!$dryRun) {
    include 'dbconnect.php';              // defines $servername, $username, $password
    $dbname = "miku_expo_db";             // set again: dbconnect.php may define its own $dbname
}

if (!$isCli) {
    header('Content-Type: text/html; charset=utf-8');
    echo "<!DOCTYPE html>\n<html>\n<head>\n<meta charset=\"utf-8\">\n<title>Seeding Database</title>\n</head>\n<body>\n";
}

/* ------------------------------------------------------------------ */
/* Small helpers                                                      */
/* ------------------------------------------------------------------ */

function say(string $msg): void
{
    global $isCli;
    echo htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . ($isCli ? PHP_EOL : "<br>\n");
}

/** Trim, turn '' into null, and cut to the column length. */
function clip(?string $s, int $max): ?string
{
    if ($s === null) {
        return null;
    }
    $s = trim($s);
    if ($s === '') {
        return null;
    }
    return mb_strlen($s) > $max ? mb_substr($s, 0, $max) : $s;
}

/** "2024-04-04T00:00:00Z" -> "2024-04-04", or null if it isn't a date. */
function validDate($v): ?string
{
    if (!is_string($v) || !preg_match('/^(\d{4}-\d{2}-\d{2})/', $v, $m)) {
        return null;
    }
    [$y, $mo, $d] = array_map('intval', explode('-', $m[1]));
    return checkdate($mo, $d, $y) ? $m[1] : null;
}

/**
 * One concert per day for short events (up to 4 days). A longer span is a whole
 * tour listed as a single VocaDB event, so it becomes one concert on the start date.
 */
function concertDates(string $start, ?string $end): array
{
    if ($end === null || $end <= $start) {
        return [$start];
    }
    $d1 = new DateTimeImmutable($start);
    $d2 = new DateTimeImmutable($end);
    if ($d1->diff($d2)->days > 3) {
        return [$start];
    }
    $dates = [];
    for ($d = $d1; $d <= $d2; $d = $d->modify('+1 day')) {
        $dates[] = $d->format('Y-m-d');
    }
    return $dates;
}

function countryName(?string $code): ?string
{
    if ($code === null || trim($code) === '') {
        return null;
    }
    $code = strtoupper(trim($code));
    if (class_exists('Locale')) {
        $n = Locale::getDisplayRegion('-' . $code, 'en');
        if (is_string($n) && $n !== '' && $n !== $code && $n !== '-' . $code) {
            return $n;
        }
    }
    static $map = [
        'US' => 'United States', 'CA' => 'Canada', 'MX' => 'Mexico', 'JP' => 'Japan',
        'CN' => 'China', 'TW' => 'Taiwan', 'HK' => 'Hong Kong', 'KR' => 'South Korea',
        'ID' => 'Indonesia', 'MY' => 'Malaysia', 'SG' => 'Singapore', 'TH' => 'Thailand',
        'PH' => 'Philippines', 'AU' => 'Australia', 'NZ' => 'New Zealand',
        'GB' => 'United Kingdom', 'FR' => 'France', 'DE' => 'Germany', 'NL' => 'Netherlands',
        'BE' => 'Belgium', 'ES' => 'Spain',
    ];
    return $map[$code] ?? $code;
}

/* ------------------------------------------------------------------ */
/* VocaDB API                                                         */
/* ------------------------------------------------------------------ */

function vocadb(string $path, array $params = []): array
{
    global $apiBase, $caBundle;

    $url = $apiBase . $path . ($params ? '?' . http_build_query($params) : '');
    $ch  = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_ENCODING       => '',
        CURLOPT_USERAGENT      => 'MikuExpoSeeder/1.0 (school project)',
        CURLOPT_HTTPHEADER     => ['Accept: application/json'],
    ]);
    if ($caBundle !== '') {
        curl_setopt($ch, CURLOPT_CAINFO, $caBundle);
    }
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err  = curl_error($ch);

    if ($body === false || $code >= 400) {
        throw new RuntimeException("VocaDB request failed (HTTP $code) $err [$url]");
    }
    $data = json_decode((string) $body, true);
    if (!is_array($data)) {
        throw new RuntimeException("VocaDB returned something that is not JSON [$url]");
    }
    usleep(200000); // be polite to the public API
    return $data;
}

/** Follows VocaDB paging ("items" + "totalCount") and returns every item. */
function vocadbAll(string $path, array $params, int $page = 50): array
{
    $all   = [];
    $start = 0;
    do {
        $res   = vocadb($path, $params + ['start' => $start, 'maxResults' => $page, 'getTotalCount' => 'true']);
        $items = $res['items'] ?? [];
        $all   = array_merge($all, $items);
        $start += $page;
        $total = $res['totalCount'] ?? null;
    } while (count($items) === $page && ($total === null || $start < $total));
    return $all;
}

/** All events of the series, oldest first. */
function fetchEvents(int $seriesId): array
{
    $items = vocadbAll('/releaseEvents', [
        'query'  => 'MIKU EXPO',
        'fields' => 'Description,MainPicture,Series,SongList,Venue',
        'lang'   => 'English',
    ]);

    $events = [];
    foreach ($items as $e) {
        $sid       = $e['seriesId'] ?? ($e['series']['id'] ?? null);
        $nameMatch = preg_match('/miku\s*expo/i', (string) ($e['name'] ?? '')) === 1;
        if (($sid !== null && (int) $sid === $seriesId) || ($sid === null && $nameMatch)) {
            $events[] = $e;
        }
    }

    if (!$events && $items) {
        say('Search returned ' . count($items) . ' events but none belong to series ' . $seriesId . '. First names seen:');
        foreach (array_slice($items, 0, 5) as $e) {
            say('  - ' . ($e['name'] ?? '(no name)') . ' [seriesId=' . json_encode($e['seriesId'] ?? null) . ']');
        }
    }

    usort($events, static fn($a, $b) => strcmp((string) ($a['date'] ?? ''), (string) ($b['date'] ?? '')));
    return $events;
}

/** Entries of a VocaDB song list: [{order, notes, song:{id,name,artistString,artists}}...] */
function fetchSetlist(int $listId): array
{
    $path = "/songLists/$listId/songs";
    try {
        $items = vocadbAll($path, ['fields' => 'Artists', 'lang' => 'English']);
    } catch (RuntimeException $e) {
        // Retry without the optional fields in case the API rejects them.
        try {
            $items = vocadbAll($path, ['lang' => 'English']);
        } catch (RuntimeException $e2) {
            say("  Could not read song list $listId: " . $e2->getMessage());
            return [];
        }
    }
    usort($items, static fn($a, $b) => ($a['order'] ?? 0) <=> ($b['order'] ?? 0));
    return $items;
}

/** Producer name(s) from the song's artist credits, else from "Producer feat. Vocalist". */
function producerFrom(array $song): ?string
{
    $names = [];
    foreach ($song['artists'] ?? [] as $a) {
        $cats = (string) ($a['categories'] ?? '');
        if (stripos($cats, 'Producer') !== false && empty($a['isSupport'])) {
            $n = $a['name'] ?? ($a['artist']['name'] ?? null);
            if (is_string($n) && $n !== '') {
                $names[] = $n;
            }
        }
    }
    if ($names) {
        return clip(implode(', ', array_unique($names)), 150);
    }
    $s   = (string) ($song['artistString'] ?? '');
    $pos = stripos($s, ' feat. ');
    return $pos !== false ? clip(substr($s, 0, $pos), 150) : null;
}

/* ------------------------------------------------------------------ */
/* Database helpers (mysqli, prepared statements)                     */
/* ------------------------------------------------------------------ */

function findId(mysqli $c, string $sql, string $types, array $params): ?int
{
    $st = $c->prepare($sql);
    $st->bind_param($types, ...$params);
    $st->execute();
    $st->bind_result($id);
    $found = $st->fetch();
    $st->close();
    return $found === true ? (int) $id : null;
}

function insertRow(mysqli $c, string $sql, string $types, array $params): int
{
    $st = $c->prepare($sql);
    $st->bind_param($types, ...$params);
    $st->execute();
    $id = (int) $c->insert_id;
    $st->close();
    return $id;
}

function importEvent(mysqli $c, array $e, array $songs, array &$stats): void
{
    $vid   = (int) ($e['id'] ?? 0);
    $name  = clip($e['name'] ?? null, 150) ?? "VocaDB event $vid";
    $start = validDate($e['date'] ?? null);
    $end   = validDate($e['endDate'] ?? null);

    if ($start === null) {
        say("  skipped (no date on VocaDB): $name");
        $stats['skipped']++;
        return;
    }

    // ---- Expos ----
    $year = (int) substr($start, 0, 4);
    $desc = isset($e['description']) && is_string($e['description']) && trim($e['description']) !== ''
        ? trim($e['description']) : null;
    $img  = $e['mainPicture']['urlOriginal'] ?? ($e['mainPicture']['urlThumb'] ?? null);
    $img  = (is_string($img) && strlen($img) <= 255) ? $img : null;

    $expoId = findId($c, 'SELECT expo_id FROM Expos WHERE vocadb_id = ?', 'i', [$vid]);
    if ($expoId === null) {
        $expoId = insertRow(
            $c,
            'INSERT INTO Expos (vocadb_id, name, `year`, description, image_url) VALUES (?, ?, ?, ?, ?)',
            'isiss',
            [$vid, $name, $year, $desc, $img]
        );
        $stats['expos']++;
    }

    // ---- Venues ----
    $v         = is_array($e['venue'] ?? null) ? $e['venue'] : [];
    $venueName = clip($v['name'] ?? ($e['venueName'] ?? null), 150) ?? 'Unknown venue';
    $venueVid  = isset($v['id']) ? (int) $v['id'] : null;
    $address   = clip($v['address'] ?? null, 255);
    $country   = clip(countryName($v['addressCountryCode'] ?? ($v['countryCode'] ?? null)), 100);
    $lat       = isset($v['coordinates']['latitude']) && is_numeric($v['coordinates']['latitude'])
        ? (float) $v['coordinates']['latitude'] : null;
    $lng       = isset($v['coordinates']['longitude']) && is_numeric($v['coordinates']['longitude'])
        ? (float) $v['coordinates']['longitude'] : null;

    if ($venueVid !== null) {
        $venueId = findId($c, 'SELECT venue_id FROM Venues WHERE vocadb_id = ?', 'i', [$venueVid]);
    } else {
        $venueId = findId($c, 'SELECT venue_id FROM Venues WHERE vocadb_id IS NULL AND name = ?', 's', [$venueName]);
    }
    if ($venueId === null) {
        $venueId = insertRow(
            $c,
            'INSERT INTO Venues (vocadb_id, name, address, country, latitude, longitude) VALUES (?, ?, ?, ?, ?, ?)',
            'isssdd',
            [$venueVid, $venueName, $address, $country, $lat, $lng]
        );
        $stats['venues']++;
    }

    // ---- Concerts ----
    $dates = concertDates($start, $end);
    $notes = count($dates) === 1 && $end !== null && $end > $start
        ? "VocaDB lists this whole event as running $start to $end" : null;

    $firstConcertId = null;
    foreach ($dates as $date) {
        $concertId = findId(
            $c,
            'SELECT concert_id FROM Concerts WHERE expo_id = ? AND venue_id = ? AND concert_date = ?',
            'iis',
            [$expoId, $venueId, $date]
        );
        if ($concertId === null) {
            $concertId = insertRow(
                $c,
                'INSERT INTO Concerts (expo_id, venue_id, concert_date, notes) VALUES (?, ?, ?, ?)',
                'iiss',
                [$expoId, $venueId, $date, $notes]
            );
            $stats['concerts']++;
        }
        $firstConcertId ??= $concertId;
    }

    // ---- Songs + Setlist_entries (attached to the first concert of the event) ----
    if (!$songs || $firstConcertId === null) {
        return;
    }
    $position = 0;
    foreach ($songs as $entry) {
        $song    = is_array($entry['song'] ?? null) ? $entry['song'] : [];
        $songVid = (int) ($song['id'] ?? 0);
        if ($songVid === 0) {
            continue;
        }
        $position++;

        $songId = findId($c, 'SELECT song_id FROM Songs WHERE vocadb_id = ?', 'i', [$songVid]);
        if ($songId === null) {
            $songId = insertRow(
                $c,
                'INSERT INTO Songs (vocadb_id, title, producer) VALUES (?, ?, ?)',
                'iss',
                [$songVid, clip($song['name'] ?? null, 200) ?? "Song $songVid", producerFrom($song)]
            );
            $stats['songs']++;
        }

        $entryNotes = clip($entry['notes'] ?? null, 255);
        $isEncore   = ($entryNotes !== null && stripos($entryNotes, 'encore') !== false) ? 1 : 0;

        $existing = findId(
            $c,
            'SELECT entry_id FROM Setlist_entries WHERE concert_id = ? AND position = ?',
            'ii',
            [$firstConcertId, $position]
        );
        if ($existing === null) {
            insertRow(
                $c,
                'INSERT INTO Setlist_entries (concert_id, song_id, position, is_encore, notes) VALUES (?, ?, ?, ?, ?)',
                'iiiis',
                [$firstConcertId, $songId, $position, $isEncore, $entryNotes]
            );
            $stats['entries']++;
        }
    }
}

/* ------------------------------------------------------------------ */
/* Main                                                               */
/* ------------------------------------------------------------------ */

function main(): void
{
    global $dbname, $seriesId, $dryRun, $servername, $username, $password;

    say("Fetching MIKU EXPO events from VocaDB (series $seriesId)...");
    $events = fetchEvents($seriesId);
    if (!$events) {
        throw new RuntimeException("No events found for series $seriesId. Run with ?dry=1 (or --dry) and check the names listed above.");
    }
    say('Found ' . count($events) . ' events.');

    $plan = [];
    foreach ($events as $e) {
        $songs  = [];
        $listId = $e['songList']['id'] ?? null;
        if ($listId !== null) {
            $songs = fetchSetlist((int) $listId);
        }
        $plan[] = ['event' => $e, 'songs' => $songs];
    }

    if ($dryRun) {
        say('');
        say('DRY RUN: nothing will be written to MySQL.');
        foreach ($plan as $p) {
            $e = $p['event'];
            say(sprintf(
                '%s  %s  | venue: %s | songs: %d',
                substr((string) ($e['date'] ?? '????-??-??'), 0, 10),
                $e['name'] ?? '(no name)',
                $e['venue']['name'] ?? ($e['venueName'] ?? '-'),
                count($p['songs'])
            ));
        }
        return;
    }

    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $conn = new mysqli($servername, $username, $password, $dbname);
    $conn->set_charset('utf8mb4');

    $stats = ['expos' => 0, 'venues' => 0, 'concerts' => 0, 'songs' => 0, 'entries' => 0, 'skipped' => 0];

    $conn->begin_transaction();
    try {
        foreach ($plan as $p) {
            importEvent($conn, $p['event'], $p['songs'], $stats);
        }
        $conn->commit();
    } catch (Throwable $ex) {
        $conn->rollback();
        throw $ex;
    }
    $conn->close();

    say('');
    say("Inserted: {$stats['expos']} expos, {$stats['venues']} venues, {$stats['concerts']} concerts, "
        . "{$stats['songs']} songs, {$stats['entries']} setlist entries ({$stats['skipped']} events skipped).");
    say('Done.');
}

try {
    main();
} catch (Throwable $e) {
    say('ERROR: ' . $e->getMessage());
    if ($isCli) {
        exit(1);
    }
}

if (!$isCli) {
    echo "\n</body>\n</html>\n";
}
