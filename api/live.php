<?php
// Café Kolberg – Veranstaltungen und Neuigkeiten automatisch
// (29.12.2026). Dieses Programm läuft auf cafekolobrzeg.pl
// (OVH): Es holt Termine aus dem öffentlichen Kalender der
// Stadt (kolobrzeg.eu) und Überschriften – nur Titel und Link
// zur Quelle, keine fremden Texte – von kolobrzeg.eu und
// 24Kolobrzeg.pl. Der Stand wird als Datei api/cache/live.json
// auf dem Server gespeichert. Alle 6 Stunden prüft das
// Programm beim nächsten Besucher neu; geht eine Quelle
// gerade nicht, sehen Besucher den gespeicherten Stand.
// David muss dafür nichts hochladen oder pflegen.

declare(strict_types=1);

const CK_LIVE_EVENTS_URL = 'https://kolobrzeg.eu/wydarzenia';
const CK_LIVE_CALENDAR_URL = 'https://kolobrzeg.eu/4681-kolobrzeg-kalendarz-imprez';
const CK_LIVE_CITY_NEWS_URL = 'https://kolobrzeg.eu/aktualnosci1';
const CK_LIVE_RSS_URL = 'https://24kolobrzeg.pl/feed/';
const CK_LIVE_MAX_AGE = 6 * 60 * 60; // 6 Stunden

// Orte, die auf Café Kolberg nirgends erscheinen dürfen.
const CK_LIVE_EXCLUDED = [
    'colbergcoffee', 'café la mer', 'cafe la mer', 'jaremko soli',
    'omni kaiser', 'café fantasia', 'cafe fantasia', 'fantazja',
];

function ck_live_excluded(string $text): bool
{
    $lower = mb_strtolower($text, 'UTF-8');
    foreach (CK_LIVE_EXCLUDED as $name) {
        if (str_contains($lower, $name)) {
            return true;
        }
    }
    return false;
}

function ck_live_text(string $html): string
{
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return trim((string) preg_replace('/\s+/u', ' ', $text));
}

function ck_live_fetch(string $url): ?string
{
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 20,
            'header' => "User-Agent: CafeKolberg/1.0 (+https://cafekolobrzeg.pl)\r\nAccept: text/html,application/rss+xml\r\n",
            'ignore_errors' => true,
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $body = @file_get_contents($url, false, $context);
    if ($body === false || $body === '') {
        return null;
    }
    // Nur echte Antworten verwenden, keine Fehlerseiten.
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
            $status = (int) $m[1];
        }
    }
    return ($status >= 200 && $status < 300) ? $body : null;
}

function ck_live_iso(int $year, int $month, int $day): string
{
    return sprintf('%04d-%02d-%02d', $year, $month, $day);
}

// "29 gru 2026, 18:00-18:15" / "1 gru 2026 - 31 gru 2026" /
// "31 gru 2026, 21:00 - 1 sty 2027, 02:00"
function ck_live_card_date(string $raw): ?array
{
    $months = [
        'sty' => 1, 'lut' => 2, 'mar' => 3, 'kwi' => 4, 'maj' => 5,
        'cze' => 6, 'lip' => 7, 'sie' => 8, 'wrz' => 9, 'paź' => 10,
        'paz' => 10, 'lis' => 11, 'gru' => 12,
    ];
    if (!preg_match_all('/(\d{1,2})\s+([a-ząćęłńóśźż]{3})\s+(\d{4})/iu', $raw, $dates, PREG_SET_ORDER)) {
        return null;
    }
    $first = $dates[0];
    $month = $months[mb_strtolower($first[2], 'UTF-8')] ?? null;
    if ($month === null) {
        return null;
    }
    $end = null;
    if (isset($dates[1])) {
        $endMonth = $months[mb_strtolower($dates[1][2], 'UTF-8')] ?? null;
        if ($endMonth !== null) {
            $end = ck_live_iso((int) $dates[1][3], $endMonth, (int) $dates[1][1]);
        }
    }
    $time = preg_match('/(\d{1,2}:\d{2})/', $raw, $tm) ? $tm[1] : null;
    return [
        'start' => ck_live_iso((int) $first[3], $month, (int) $first[1]),
        'end' => $end,
        'time' => $time,
    ];
}

function ck_live_event_cards(string $html): array
{
    $events = [];
    if (!preg_match_all('/<a class="card[^"]*" href="(\/[^"]+)">([\s\S]*?)<\/a>/', $html, $cards, PREG_SET_ORDER)) {
        return $events;
    }
    foreach ($cards as $card) {
        $body = $card[2];
        $title = preg_match('/<h3 class="title">([\s\S]*?)<\/h3>/', $body, $m) ? ck_live_text($m[1]) : '';
        $dateRaw = preg_match('/<span class="date">([\s\S]*?)<\/span>/', $body, $m) ? ck_live_text($m[1]) : '';
        $category = preg_match('/category-icon-subtitle">[\s\S]*?<span>([\s\S]*?)<\/span>/', $body, $m) ? ck_live_text($m[1]) : '';
        if ($title === '' || $dateRaw === '' || ck_live_excluded($title)) {
            continue;
        }
        // Die Kalender-Seite selbst ist kein Termin.
        if (str_contains($card[1], '4681-kolobrzeg-kalendarz-imprez') || $title === 'Kalendarz imprez') {
            continue;
        }
        $parsed = ck_live_card_date($dateRaw);
        if ($parsed === null) {
            continue;
        }
        $events[] = [
            'title' => $title,
            'titleDe' => null,
            'titleEn' => null,
            'category' => $category !== '' ? $category : null,
            'categoryDe' => null,
            'categoryEn' => null,
            'start' => $parsed['start'],
            'end' => $parsed['end'],
            'time' => $parsed['time'],
            'place' => null,
            'url' => 'https://kolobrzeg.eu' . $card[1],
            'source' => 'kolobrzeg.eu',
        ];
    }
    return $events;
}

function ck_live_calendar_lines(string $html): array
{
    $text = preg_replace('/<(script|style)[\s\S]*?<\/\1>/i', ' ', $html) ?? $html;
    $text = preg_replace('/<br[^>]*>|<\/p>|<\/li>|<\/div>|<\/tr>/i', "\n", $text) ?? $text;
    $events = [];
    foreach (explode("\n", $text) as $rawLine) {
        $line = ck_live_text($rawLine);
        if (!preg_match('/^(\d{2})\.(\d{2})\.(\d{4})(?:,\s*g\.\s*(\d{1,2}:\d{2})(?:\s*-\s*\d{1,2}:\d{2})?)?\s*-\s*(.+)$/u', $line, $m)) {
            continue;
        }
        $rest = trim($m[5]);
        if ($rest === '' || ck_live_excluded($rest)) {
            continue;
        }
        $comma = mb_strpos($rest, ', ', 0, 'UTF-8');
        $events[] = [
            'title' => $comma !== false && $comma > 0 ? mb_substr($rest, 0, $comma, 'UTF-8') : $rest,
            'titleDe' => null,
            'titleEn' => null,
            'category' => null,
            'categoryDe' => null,
            'categoryEn' => null,
            'start' => ck_live_iso((int) $m[3], (int) $m[2], (int) $m[1]),
            'end' => null,
            'time' => ($m[4] ?? '') !== '' ? $m[4] : null,
            'place' => $comma !== false && $comma > 0 ? mb_substr($rest, $comma + 2, null, 'UTF-8') : null,
            'url' => CK_LIVE_CALENDAR_URL,
            'source' => 'kolobrzeg.eu',
        ];
    }
    return $events;
}

function ck_live_city_news(string $html): array
{
    $news = [];
    if (!preg_match_all('/<h2[^>]*>\s*<a[^>]+href="([^"]+)"[^>]*>([\s\S]*?)<\/a>/', $html, $items, PREG_SET_ORDER)) {
        return $news;
    }
    foreach ($items as $item) {
        $title = ck_live_text($item[2]);
        if ($title === '' || ck_live_excluded($title)) {
            continue;
        }
        $news[] = [
            'title' => $title,
            'titleDe' => null,
            'titleEn' => null,
            'url' => str_starts_with($item[1], 'http') ? $item[1] : 'https://kolobrzeg.eu' . $item[1],
            'source' => 'kolobrzeg.eu',
            'publishedAt' => null,
        ];
        if (count($news) >= 8) {
            break;
        }
    }
    return $news;
}

function ck_live_rss_news(string $xml): array
{
    $news = [];
    if (!preg_match_all('/<item>([\s\S]*?)<\/item>/', $xml, $items, PREG_SET_ORDER)) {
        return $news;
    }
    foreach ($items as $item) {
        $body = $item[1];
        $title = preg_match('/<title>(?:<!\[CDATA\[)?([\s\S]*?)(?:\]\]>)?<\/title>/', $body, $m) ? ck_live_text($m[1]) : '';
        $link = preg_match('/<link>([\s\S]*?)<\/link>/', $body, $m) ? ck_live_text($m[1]) : '';
        $pubDate = preg_match('/<pubDate>([\s\S]*?)<\/pubDate>/', $body, $m) ? ck_live_text($m[1]) : '';
        if ($title === '' || !str_starts_with($link, 'https://24kolobrzeg.pl/') || ck_live_excluded($title)) {
            continue;
        }
        $stamp = $pubDate !== '' ? strtotime($pubDate) : false;
        $news[] = [
            'title' => $title,
            'titleDe' => null,
            'titleEn' => null,
            'url' => $link,
            'source' => '24Kolobrzeg.pl',
            'publishedAt' => $stamp !== false ? gmdate('Y-m-d\TH:i:s\Z', $stamp) : null,
        ];
        if (count($news) >= 12) {
            break;
        }
    }
    return $news;
}


// Überschriften automatisch übersetzen (30.12.2026, Inhaber:
// auf Deutsch/Englisch darf unten nichts Polnisch stehen).
// Die Quellen sind polnisch; übersetzt wird gesammelt beim
// Abholen (alle 6 Stunden, Ergebnis in live.json), nicht bei
// jedem Besucher. Geht der Dienst nicht, bleibt der polnische
// Originaltitel stehen statt einer leeren Zeile.
function ck_live_translate_batch(array $texts, string $target): array
{
    $result = [];
    $unique = [];
    foreach ($texts as $text) {
        if (trim($text) !== '') {
            $unique[$text] = true;
        }
    }
    $chunks = [];
    $chunk = [];
    $chunkLength = 0;
    foreach (array_keys($unique) as $text) {
        if ($chunk !== [] && $chunkLength + mb_strlen($text, 'UTF-8') > 1200) {
            $chunks[] = $chunk;
            $chunk = [];
            $chunkLength = 0;
        }
        $chunk[] = $text;
        $chunkLength += mb_strlen($text, 'UTF-8') + 1;
    }
    if ($chunk !== []) {
        $chunks[] = $chunk;
    }
    foreach ($chunks as $part) {
        $url = 'https://translate.googleapis.com/translate_a/single?client=gtx&sl=pl&tl='
            . $target . '&dt=t&q=' . rawurlencode(implode("\n", $part));
        $body = ck_live_fetch($url);
        if ($body === null) {
            continue;
        }
        $data = json_decode($body, true);
        if (!is_array($data) || !isset($data[0]) || !is_array($data[0])) {
            continue;
        }
        $joined = '';
        foreach ($data[0] as $segment) {
            if (is_array($segment) && isset($segment[0]) && is_string($segment[0])) {
                $joined .= $segment[0];
            }
        }
        $lines = array_map('trim', explode("\n", $joined));
        // Nur übernehmen, wenn jede Zeile zu einem Titel gehört.
        if (count($lines) !== count($part)) {
            continue;
        }
        foreach ($part as $index => $text) {
            if (($lines[$index] ?? '') !== '') {
                $result[$text] = $lines[$index];
            }
        }
    }
    return $result;
}

function ck_live_translate(array &$events, array &$news): void
{
    $texts = [];
    foreach ($news as $item) {
        $texts[] = $item['title'];
    }
    foreach ($events as $event) {
        $texts[] = $event['title'];
        if (($event['category'] ?? null) !== null) {
            $texts[] = $event['category'];
        }
    }
    $de = ck_live_translate_batch($texts, 'de');
    $en = ck_live_translate_batch($texts, 'en');
    foreach ($news as &$item) {
        $item['titleDe'] = $de[$item['title']] ?? null;
        $item['titleEn'] = $en[$item['title']] ?? null;
    }
    unset($item);
    foreach ($events as &$event) {
        $event['titleDe'] = $de[$event['title']] ?? null;
        $event['titleEn'] = $en[$event['title']] ?? null;
        if (($event['category'] ?? null) !== null) {
            $event['categoryDe'] = $de[$event['category']] ?? null;
            $event['categoryEn'] = $en[$event['category']] ?? null;
        }
    }
    unset($event);
}

function ck_live_build(): ?array
{
    $today = (new DateTimeImmutable('now', new DateTimeZone('Europe/Warsaw')))->format('Y-m-d');
    $horizon = (new DateTimeImmutable($today))->modify('+90 days')->format('Y-m-d');

    $events = [];
    $cardsHtml = ck_live_fetch(CK_LIVE_EVENTS_URL);
    if ($cardsHtml !== null) {
        $events = array_merge($events, ck_live_event_cards($cardsHtml));
    }
    $calendarHtml = ck_live_fetch(CK_LIVE_CALENDAR_URL);
    if ($calendarHtml !== null) {
        $events = array_merge($events, ck_live_calendar_lines($calendarHtml));
    }
    $events = array_values(array_filter($events, static function (array $event) use ($today, $horizon): bool {
        return ($event['end'] ?? $event['start']) >= $today && $event['start'] <= $horizon;
    }));
    usort($events, static function (array $a, array $b) use ($today): int {
        $ka = ($a['start'] < $today ? $today : $a['start']) . ' ' . ($a['time'] ?? '');
        $kb = ($b['start'] < $today ? $today : $b['start']) . ' ' . ($b['time'] ?? '');
        return strcmp($ka, $kb);
    });
    $seen = [];
    $unique = [];
    foreach ($events as $event) {
        $key = $event['start'] . '|' . mb_substr(mb_strtolower($event['title'], 'UTF-8'), 0, 40, 'UTF-8');
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $unique[] = $event;
        if (count($unique) >= 40) {
            break;
        }
    }

    $news = [];
    $cityHtml = ck_live_fetch(CK_LIVE_CITY_NEWS_URL);
    if ($cityHtml !== null) {
        $news = array_merge($news, ck_live_city_news($cityHtml));
    }
    $rssXml = ck_live_fetch(CK_LIVE_RSS_URL);
    if ($rssXml !== null) {
        $news = array_merge($news, ck_live_rss_news($rssXml));
    }

    if ($unique === [] && $news === []) {
        return null;
    }
    ck_live_translate($unique, $news);
    return [
        'fetchedAt' => gmdate('Y-m-d\TH:i:s\Z'),
        'stale' => false,
        'events' => $unique,
        'news' => $news,
    ];
}

// --- Ausgabe mit Zwischenspeicher auf dem Server ----------------

$cacheDir = __DIR__ . '/cache';
$cacheFile = $cacheDir . '/live.json';
$cached = null;
$cachedAt = 0;
if (is_file($cacheFile)) {
    $decoded = json_decode((string) file_get_contents($cacheFile), true);
    if (is_array($decoded) && isset($decoded['events'], $decoded['news'])) {
        $cached = $decoded;
        $cachedAt = (int) filemtime($cacheFile);
        // Alter Stand ohne Übersetzungen (vor 30.12.2026) wird
        // sofort neu geholt, damit Deutsch/Englisch nicht noch
        // stundenlang Polnisch zeigen.
        if (($cached['news'][0] ?? null) !== null && !array_key_exists('titleDe', $cached['news'][0])) {
            $cachedAt = 0;
        }
    }
}

$feed = null;
if ($cached !== null && time() - $cachedAt < CK_LIVE_MAX_AGE) {
    $feed = $cached;
} else {
    // Nur ein Besucher gleichzeitig holt neue Daten; alle anderen
    // bekommen sofort den gespeicherten Stand.
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0775, true);
    }
    $lock = @fopen($cacheDir . '/live.lock', 'c');
    $locked = $lock !== false && flock($lock, LOCK_EX | LOCK_NB);
    if ($locked) {
        // Nach dem Warten kann ein anderer Besucher schon frische
        // Daten gespeichert haben.
        clearstatcache(true, $cacheFile);
        if (is_file($cacheFile) && time() - (int) filemtime($cacheFile) < CK_LIVE_MAX_AGE) {
            $decoded = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($decoded)) {
                $feed = $decoded;
            }
        }
        if ($feed === null) {
            $fresh = ck_live_build();
            if ($fresh !== null) {
                $feed = $fresh;
                @file_put_contents(
                    $cacheFile,
                    json_encode($fresh, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    LOCK_EX
                );
            }
        }
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    if ($feed === null) {
        $feed = $cached;
        if ($feed !== null) {
            $feed['stale'] = true;
        }
    }
}

if ($feed === null) {
    $feed = [
        'fetchedAt' => gmdate('Y-m-d\TH:i:s\Z'),
        'stale' => true,
        'events' => [],
        'news' => [],
    ];
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=900');
header('X-Content-Type-Options: nosniff');
echo json_encode($feed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
