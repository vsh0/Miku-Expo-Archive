<?php
/**
 * dbfill.php
 *
 * Run after dbseeder.php. Using the show list on https://mikuexpo.com/history.html
 * it fills Venues.city and Expos.tour (the tour each show belongs to, e.g.
 * "HATSUNE MIKU EXPO 2026 North America"), so per-show expos can be grouped.
 * It also fills Venues.country from the city, for venues VocaDB gave no country.
 *
 * How it matches: each show on mikuexpo.com has a date, city and venue.
 * Every Concerts row with the same date is a candidate; if several concerts
 * share a date, the one whose venue name is most similar wins. The city is
 * written to that concert's venue, and only if the venue has no city yet.
 *
 * Usage:
 *   Browser:  http://localhost/dbfill.php            (add ?dry=1 for a dry run)
 *   CLI:      php dbfill.php                         (add --dry for a dry run)
 *
 * A dry run prints what would change and writes nothing.
 *
 * Needs the curl, dom and mbstring extensions. If cURL reports an SSL
 * certificate error, put cacert.pem next to this script (or set CA_BUNDLE).
 */

$dbname    = "miku_expo_db";
$sourceUrl = 'https://mikuexpo.com/history.html';
$caBundle  = getenv('CA_BUNDLE') ?: '';
if ($caBundle === '' && is_file(__DIR__ . '/cacert.pem')) {
    $caBundle = __DIR__ . '/cacert.pem';
}

$isCli  = PHP_SAPI === 'cli';
$dryRun = isset($_GET['dry']) || ($isCli && in_array('--dry', $argv ?? [], true));

include 'dbconnect.php';                  // defines $servername, $username, $password
$dbname = "miku_expo_db";                 // set again: dbconnect.php may define its own $dbname

if (!$isCli) {
    header('Content-Type: text/html; charset=utf-8');
    echo "<!DOCTYPE html>\n<html>\n<head>\n<meta charset=\"utf-8\">\n<title>Filling Venue Cities</title>\n</head>\n<body>\n";
}

/* ------------------------------------------------------------------ */
/* Helpers                                                            */
/* ------------------------------------------------------------------ */

function say(string $msg): void
{
    global $isCli;
    echo htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . ($isCli ? PHP_EOL : "<br>\n");
}

function httpGet(string $url): string
{
    global $caBundle;

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_ENCODING       => '',
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; MikuExpoFill/1.0)',
        CURLOPT_HTTPHEADER     => ['Accept-Language: en'],
    ]);
    if ($caBundle !== '') {
        curl_setopt($ch, CURLOPT_CAINFO, $caBundle);
    }
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err  = curl_error($ch);

    if ($body === false || $code >= 400) {
        throw new RuntimeException("GET $url failed (HTTP $code) $err");
    }
    return (string) $body;
}

function cleanText(string $s): string
{
    return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $s));
}

/** "Apr. 12-13, 2026" => ['2026-04-12','2026-04-13']; null if not a date. */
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
 * "Chicago, IL" -> "Chicago", "Sapporo (Online)" -> "Sapporo",
 * "Washington, DC" / "Washington, D.C." -> "Washington, D.C."
 */
function normalizeCity(string $raw): string
{
    $city = trim((string) preg_replace('/\s*\(online\)/i', '', $raw));
    if (preg_match('/^Washington,?\s*D\.?C\.?$/i', $city)) {
        return 'Washington, D.C.';
    }
    return trim((string) preg_replace('/,\s*[A-Z]{2}$/u', '', $city));
}

/** Reads the page's visible text and returns [['dates'=>[...], 'city'=>..., 'venue'=>...], ...]. */
function scrapeShows(string $html): array
{
    $dom  = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html);   // forces UTF-8
    libxml_clear_errors();
    libxml_use_internal_errors($prev);

    $xp    = new DOMXPath($dom);
    $nodes = $xp->query('//body//text()[not(ancestor::script) and not(ancestor::style) and not(ancestor::noscript)]');

    $tokens = [];
    foreach ($nodes as $node) {
        $t = cleanText($node->nodeValue ?? '');
        if ($t !== '') {
            $tokens[] = $t;
        }
    }

    $shows = [];
    $tour  = null;
    $n     = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        // Tour heading, e.g. "HATSUNE MIKU EXPO 2026 North America"
        if (preg_match('/^HATSUNE MIKU EXPO\b/i', $tokens[$i]) && mb_strlen($tokens[$i]) > 17) {
            $tour = $tokens[$i];
            continue;
        }
        if ($i + 2 >= $n) {
            continue;
        }
        $dates = parseDateRange($tokens[$i]);
        if ($dates === null) {
            continue;
        }
        $city  = $tokens[$i + 1];
        $venue = $tokens[$i + 2];
        if (parseDateRange($city) !== null || preg_match('/^HATSUNE MIKU EXPO\b/i', $city)) {
            continue;
        }
        $shows[] = ['dates' => $dates, 'city' => normalizeCity($city), 'venue' => $venue, 'tour' => $tour];
        $i += 2;
    }
    return $shows;
}

/** Country for a city name, or null if the city isn't in the list. */
function countryForCity(string $city): ?string
{
    static $map = null;
    if ($map === null) {
        $groups = [
            'United States' => [
                'Chicago', 'Denver', 'Seattle', 'San Jose', 'Los Angeles', 'Glendale', 'Grand Prairie',
                'Cedar Park', 'Duluth', 'Washington', 'Washington, D.C.', 'Newark', 'Boston', 'Portland',
                'Phoenix', 'Dallas', 'Austin', 'Atlanta', 'Orlando', 'Detroit', 'Asbury Park',
                'New York City', 'New York', 'San Francisco', 'Houston', 'Las Vegas', 'Miami',
                'Philadelphia', 'Anaheim', 'Oakland', 'Minneapolis', 'Nashville',
            ],
            'Canada'         => ['Vancouver', 'Hamilton', 'Toronto', 'Montreal', 'Calgary', 'Edmonton', 'Ottawa'],
            'Mexico'         => ['Mexico City', 'Monterrey', 'Guadalajara'],
            'Brazil'         => ['São Paulo', 'Sao Paulo', 'Rio de Janeiro'],
            'Chile'          => ['Santiago'],
            'Argentina'      => ['Buenos Aires'],
            'Colombia'       => ['Bogotá', 'Bogota'],
            'Japan'          => ['Tokyo', 'Osaka', 'Nagoya', 'Fukuoka', 'Sapporo', 'Yokohama', 'Kyoto', 'Saitama', 'Chiba'],
            'China'          => ['Shanghai', 'Beijing', 'Guangzhou', 'Shenzhen', 'Chengdu'],
            'Taiwan'         => ['Taipei', 'New Taipei City', 'New Taipei'],
            'Hong Kong'      => ['Hong Kong'],
            'South Korea'    => ['Seoul'],
            'Thailand'       => ['Bangkok'],
            'Indonesia'      => ['Jakarta'],
            'Philippines'    => ['Manila'],
            'Singapore'      => ['Singapore'],
            'Malaysia'       => ['Kuala Lumpur'],
            'Australia'      => ['Brisbane', 'Sydney', 'Melbourne', 'Perth'],
            'New Zealand'    => ['Auckland'],
            'United Kingdom' => ['London', 'Manchester', 'Birmingham', 'Glasgow'],
            'France'         => ['Paris', 'Lyon'],
            'Germany'        => ['Berlin', 'Cologne', 'Düsseldorf', 'Dusseldorf', 'Munich', 'Hamburg', 'Frankfurt'],
            'Netherlands'    => ['Amsterdam'],
            'Belgium'        => ['Brussels'],
            'Spain'          => ['Madrid', 'Barcelona'],
            'Portugal'       => ['Lisbon'],
            'Italy'          => ['Milan', 'Rome'],
            'Ireland'        => ['Dublin'],
            'Austria'        => ['Vienna'],
            'Switzerland'    => ['Zurich'],
            'Poland'         => ['Warsaw'],
            'Sweden'         => ['Stockholm'],
            'Denmark'        => ['Copenhagen'],
        ];
        $map = [];
        foreach ($groups as $country => $cities) {
            foreach ($cities as $c) {
                $map[mb_strtolower($c)] = $country;
            }
        }
    }
    return $map[mb_strtolower(trim($city))] ?? null;
}

/** Region for a country name or ISO code, or null if unknown. */
function regionFor(string $country): ?string
{
    static $map = null;
    if ($map === null) {
        $groups = [
            'Europe' => [
                'United Kingdom', 'France', 'Germany', 'Netherlands', 'Belgium', 'Spain', 'Portugal',
                'Italy', 'Ireland', 'Austria', 'Switzerland', 'Poland', 'Sweden', 'Denmark', 'Norway',
                'Finland', 'Czechia', 'Czech Republic',
                'GB', 'FR', 'DE', 'NL', 'BE', 'ES', 'PT', 'IT', 'IE', 'AT', 'CH', 'PL', 'SE', 'DK', 'NO', 'FI', 'CZ',
            ],
            'North America' => ['United States', 'Canada', 'Mexico', 'US', 'CA', 'MX'],
            'Asia' => [
                'Japan', 'China', 'Taiwan', 'Hong Kong', 'South Korea', 'Indonesia', 'Malaysia',
                'Singapore', 'Thailand', 'Philippines',
                'JP', 'CN', 'TW', 'HK', 'KR', 'ID', 'MY', 'SG', 'TH', 'PH',
            ],
            'Oceania' => ['Australia', 'New Zealand', 'AU', 'NZ'],
        ];
        $map = [];
        foreach ($groups as $region => $names) {
            foreach ($names as $n) {
                $map[mb_strtolower($n)] = $region;
            }
        }
    }
    return $map[mb_strtolower(trim($country))] ?? null;
}

/** 0-100 similarity between two venue names, ignoring case and punctuation. */
function similarity(string $a, string $b): float
{
    $norm = static fn(string $s): string => (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower(
        iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) ?: $s
    ));
    $a = $norm($a);
    $b = $norm($b);
    if ($a === '' || $b === '') {
        return 0.0;
    }
    if (str_contains($a, $b) || str_contains($b, $a)) {
        return 100.0;
    }
    similar_text($a, $b, $pct);
    return $pct;
}

/* ------------------------------------------------------------------ */
/* Main                                                               */
/* ------------------------------------------------------------------ */

function main(): void
{
    global $dbname, $servername, $username, $password, $sourceUrl, $dryRun;

    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $conn = new mysqli($servername, $username, $password, $dbname);
    $conn->set_charset('utf8mb4');

    // 1. Make sure Venues has a city column.
    $hasCity = $conn->query("SHOW COLUMNS FROM Venues LIKE 'city'")->num_rows > 0;
    if (!$hasCity) {
        if ($dryRun) {
            say('Venues has no city column yet (it would be added).');
        } else {
            $conn->query('ALTER TABLE Venues ADD COLUMN city VARCHAR(100) NULL AFTER address');
            say('Added Venues.city column.');
            $hasCity = true;
        }
    }

    // 1b. Make sure Expos has a tour column (groups per-show expos into tours).
    $hasTour = $conn->query("SHOW COLUMNS FROM Expos LIKE 'tour'")->num_rows > 0;
    if (!$hasTour) {
        if ($dryRun) {
            say('Expos has no tour column yet (it would be added).');
        } else {
            $conn->query('ALTER TABLE Expos ADD COLUMN tour VARCHAR(150) NULL AFTER name');
            say('Added Expos.tour column.');
            $hasTour = true;
        }
    }

    // 2. Scrape the show list.
    say("Fetching $sourceUrl ...");
    $shows = scrapeShows(httpGet($sourceUrl));
    if (!$shows) {
        throw new RuntimeException('No shows found on the page. Its layout may have changed.');
    }
    say('Found ' . count($shows) . ' show lines.');

    // 3. Load concerts grouped by date.
    $cityCol = $hasCity ? 'v.city' : 'NULL';
    $res = $conn->query(
        "SELECT c.concert_date, c.expo_id, e.name AS expo_name, v.venue_id, v.name, $cityCol AS city
           FROM Concerts c
           JOIN Expos  e ON e.expo_id  = c.expo_id
           JOIN Venues v ON v.venue_id = c.venue_id"
    );
    $byDate = [];
    foreach ($res as $row) {
        $byDate[$row['concert_date']][$row['venue_id']] = $row;
    }

    // 4. Match each scraped show to a venue.
    $assign   = [];   // venue_id => city
    $names    = [];   // venue_id => venue name (for the report)
    $conflict = [];
    $review   = [];
    $noMatch  = 0;
    $tourFor      = [];   // expo_id => tour name
    $expoNames    = [];   // expo_id => expo name (for the report)
    $tourConflict = [];

    foreach ($shows as $s) {
        foreach ($s['dates'] as $date) {
            $cands = $byDate[$date] ?? [];
            $best  = null;
            $bestScore = -1.0;
            foreach ($cands as $c) {
                if ($c['name'] === 'Unknown venue') {
                    continue;
                }
                $score = similarity($c['name'], $s['venue']);
                if ($score > $bestScore) {
                    $best      = $c;
                    $bestScore = $score;
                }
            }
            if ($best === null || (count($cands) > 1 && $bestScore < 60)) {
                $noMatch++;
                continue;
            }
            if ($bestScore < 50) {
                $review[] = "$date: '{$best['name']}' <- {$s['city']} ('{$s['venue']}' on mikuexpo.com)";
            }

            // Tour: the heading this show sits under on mikuexpo.com
            if ($s['tour'] !== null) {
                $eid = (int) $best['expo_id'];
                if (isset($tourFor[$eid]) && $tourFor[$eid] !== $s['tour']) {
                    $tourConflict[] = "{$best['expo_name']}: kept '{$tourFor[$eid]}', ignored '{$s['tour']}'";
                } else {
                    $tourFor[$eid]      = $s['tour'];
                    $expoNames[$eid]    = $best['expo_name'];
                }
            }

            $vid = (int) $best['venue_id'];
            if (isset($assign[$vid]) && $assign[$vid] !== $s['city']) {
                $conflict[] = "{$best['name']}: kept '{$assign[$vid]}', ignored '{$s['city']}'";
                continue;
            }
            $assign[$vid] = $s['city'];
            $names[$vid]  = $best['name'];
        }
    }

    // 5. Write the cities (only where the venue has none yet).
    $updated = 0;
    $kept    = 0;
    $current = [];
    foreach ($byDate as $rows) {
        foreach ($rows as $r) {
            $current[(int) $r['venue_id']] = $r['city'];
        }
    }
    $st = $hasCity ? $conn->prepare('UPDATE Venues SET city = ? WHERE venue_id = ? AND city IS NULL') : null;

    foreach ($assign as $vid => $city) {
        if (($current[$vid] ?? null) !== null) {
            $kept++;
            continue;
        }
        say(($dryRun ? 'would set' : 'set') . ": {$names[$vid]} -> $city");
        if (!$dryRun && $st !== null) {
            $st->bind_param('si', $city, $vid);
            $st->execute();
        }
        $updated++;
    }
    if ($st !== null) {
        $st->close();
    }

    // 5b. Write tour names to Expos (only where the expo has none yet).
    $currentTour = [];
    if ($hasTour) {
        foreach ($conn->query('SELECT expo_id, tour FROM Expos') as $r) {
            $currentTour[(int) $r['expo_id']] = $r['tour'];
        }
    }
    $tourUpdated = 0;
    $tourKept    = 0;
    $stTour = $hasTour ? $conn->prepare('UPDATE Expos SET tour = ? WHERE expo_id = ? AND tour IS NULL') : null;
    foreach ($tourFor as $eid => $tour) {
        if (($currentTour[$eid] ?? null) !== null) {
            $tourKept++;
            continue;
        }
        say(($dryRun ? 'would set tour' : 'set tour') . ": {$expoNames[$eid]} -> $tour");
        if (!$dryRun && $stTour !== null) {
            $stTour->bind_param('si', $tour, $eid);
            $stTour->execute();
        }
        $tourUpdated++;
    }
    if ($stTour !== null) {
        $stTour->close();
    }
    // 5c. Expos that mikuexpo.com doesn't list (e.g. a newer tour split into one VocaDB
    //     event per city, like "MIKU EXPO 2026 Amsterdam"): group them by year + region,
    //     taking the region from their venues' countries -> "MIKU EXPO 2026 Europe".
    $regionUpdated = 0;
    $regionTours   = [];
    if ($hasTour || $dryRun) {
        $tourCol = $hasTour ? 'e.tour' : 'NULL';
        $res = $conn->query(
            "SELECT e.expo_id, e.name, $tourCol AS tour,
                    GROUP_CONCAT(DISTINCT v.country SEPARATOR '|') AS countries
               FROM Expos e
               JOIN Concerts c ON c.expo_id  = e.expo_id
               JOIN Venues   v ON v.venue_id = c.venue_id
              GROUP BY e.expo_id, e.name" . ($hasTour ? ', e.tour' : '')
        );
        foreach ($res as $r) {
            $eid = (int) $r['expo_id'];
            if ($r['tour'] !== null || isset($tourFor[$eid])) {
                continue;
            }
            // Only names like "MIKU EXPO 2026 <something>" (a bare "HATSUNE MIKU EXPO 2025" is left alone)
            if (!preg_match('/^(?:HATSUNE\s+)?MIKU\s+EXPO\s+((?:19|20)\d{2})\s+\S/i', $r['name'], $m)) {
                continue;
            }
            $regions = [];
            foreach (explode('|', (string) $r['countries']) as $country) {
                $region = regionFor($country);
                if ($region === null) {
                    $regions = [];
                    break;
                }
                $regions[$region] = true;
            }
            if (count($regions) === 1) {
                $regionTours[$eid] = ['name' => $r['name'], 'tour' => "MIKU EXPO {$m[1]} " . array_key_first($regions)];
            }
        }
        $stRegion = $hasTour ? $conn->prepare('UPDATE Expos SET tour = ? WHERE expo_id = ? AND tour IS NULL') : null;
        foreach ($regionTours as $eid => $info) {
            say(($dryRun ? 'would set tour (by region)' : 'set tour (by region)') . ": {$info['name']} -> {$info['tour']}");
            if (!$dryRun && $stRegion !== null) {
                $stRegion->bind_param('si', $info['tour'], $eid);
                $stRegion->execute();
            }
            $regionUpdated++;
        }
        if ($stRegion !== null) {
            $stRegion->close();
        }
    }

    // 5d. Fill Venues.country from the city. If a venue has no city yet, take it from an
    //     expo name like "MIKU EXPO 2026 Amsterdam" (only when that ending is a known city).
    $countryUpdated    = 0;
    $countryUnresolved = [];
    $res = $conn->query(
        'SELECT v.venue_id, v.name, ' . ($hasCity ? 'v.city' : 'NULL') . " AS city,
                GROUP_CONCAT(DISTINCT e.name SEPARATOR '|') AS expo_names
           FROM Venues v
           LEFT JOIN Concerts c ON c.venue_id = v.venue_id
           LEFT JOIN Expos    e ON e.expo_id  = c.expo_id
          WHERE v.country IS NULL OR v.country = ''
          GROUP BY v.venue_id, v.name" . ($hasCity ? ', v.city' : '')
    );
    $stCountry = $conn->prepare(
        $hasCity
            ? "UPDATE Venues SET country = ?, city = COALESCE(city, ?) WHERE venue_id = ? AND (country IS NULL OR country = '')"
            : "UPDATE Venues SET country = ? WHERE venue_id = ? AND (country IS NULL OR country = '')"
    );
    foreach ($res as $r) {
        $vid = (int) $r['venue_id'];
        if ($r['name'] === 'Unknown venue') {
            continue;
        }
        $city = $r['city'] ?? ($assign[$vid] ?? null);
        if ($city === null) {
            $cands = [];
            foreach (explode('|', (string) $r['expo_names']) as $expoName) {
                if (preg_match('/^(?:HATSUNE\s+)?MIKU\s+EXPO\s+(?:19|20)\d{2}\s+(.+)$/i', $expoName, $m)) {
                    $ending = trim((string) preg_replace('/\s*\(.*\)\s*$/u', '', $m[1]));   // drop "(New Jersey)" etc.
                    if (countryForCity($ending) !== null) {
                        $cands[$ending] = true;
                    }
                }
            }
            if (count($cands) === 1) {
                $city = (string) array_key_first($cands);
            }
        }
        $country = $city !== null ? countryForCity($city) : null;
        if ($country === null) {
            $countryUnresolved[] = $r['name'] . ($city !== null ? " ($city)" : '');
            continue;
        }
        say(($dryRun ? 'would set country' : 'set country') . ": {$r['name']} -> $country");
        if (!$dryRun) {
            if ($hasCity) {
                $stCountry->bind_param('ssi', $country, $city, $vid);
            } else {
                $stCountry->bind_param('si', $country, $vid);
            }
            $stCountry->execute();
        }
        $countryUpdated++;
    }
    $stCountry->close();

    $totalExpos = (int) $conn->query('SELECT COUNT(*) FROM Expos')->fetch_row()[0];
    $haveTour   = count(array_filter($currentTour, static fn($t) => $t !== null)) + $tourUpdated + $regionUpdated;

    // 6. Report.
    $totalVenues = (int) $conn->query('SELECT COUNT(*) FROM Venues')->fetch_row()[0];
    say('');
    say(($dryRun ? 'Dry run: ' : '') . "$tourUpdated expos " . ($dryRun ? 'would get' : 'got') . " a tour name"
        . ($tourKept ? " ($tourKept already had one)" : '') . ". $haveTour of $totalExpos expos now have a tour;"
        . ' the rest will be listed under their own name.');
    if ($regionUpdated) {
        say("$regionUpdated of those " . ($dryRun ? 'would be' : 'were') . ' grouped by year and region because mikuexpo.com does not list them.');
    }
    say("$countryUpdated venues " . ($dryRun ? 'would get' : 'got') . ' a country from their city.');
    if ($countryUnresolved) {
        say(count($countryUnresolved) . ' venues still have no country: '
            . implode('; ', array_slice($countryUnresolved, 0, 15)) . (count($countryUnresolved) > 15 ? ' ...' : ''));
    }
    foreach ($tourConflict as $line) {
        say("tour conflict: $line");
    }
    say(($dryRun ? 'Dry run: ' : '') . "$updated venues " . ($dryRun ? 'would get' : 'got') . " a city"
        . ($kept ? " ($kept already had one)" : '') . " out of $totalVenues venues.");
    say("$noMatch show dates on mikuexpo.com matched no concert in the database.");
    foreach ($review as $line) {
        say("check: $line");
    }
    foreach ($conflict as $line) {
        say("conflict: $line");
    }
    $conn->close();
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
