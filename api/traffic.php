<?php
// Café Kolberg – Traffic-Zähler (OVH, PHP/MySQL).
//
//   POST api/traffic.php   Ein anonymes Ereignis zählen (JSON):
//        {kind: "visit"|"page"|"click", page, target, referrer,
//         language, visitorId}
//        Besucher, Seitenaufrufe und Klicks, beliebte Seiten und
//        Herkunft (nur der Hostname der verweisenden Seite).
//        Kein Name, keine IP-Adresse – nur ein Hash der zufälligen
//        Besucher-ID aus dem Browser. Wer in admin.php angemeldet
//        ist (der Inhaber), wird nicht mitgezählt.
//
// Die Zahlen stehen nur in admin.php, hinter dem Passwort.

declare(strict_types=1);

require __DIR__ . '/common.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    ck_json(['error' => 'method_not_allowed'], 405);
}

$config = ck_load_config();
if ($config === null) {
    ck_json(['error' => 'not_configured'], 503);
}

$body = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($body)) {
    ck_json(['error' => 'bad_request'], 400);
}

$kind = $body['kind'] ?? '';
$page = $body['page'] ?? '';
$language = $body['language'] ?? 'pl';
$visitorId = $body['visitorId'] ?? '';

if (!in_array($kind, ['visit', 'page', 'click'], true)
    || !is_string($page)
    || preg_match('/^(cafes|ranking|ice|ice-list|restaurant-ranking|restaurants|posts|guides|directory|profile:[a-z0-9-]{1,60}|article:[a-z0-9-]{1,60}|guide:[a-z0-9-]{1,90})$/', $page) !== 1
    || !in_array($language, ['pl', 'de', 'en'], true)
    || !is_string($visitorId)
    || strlen($visitorId) < 8 || strlen($visitorId) > 80) {
    ck_json(['error' => 'bad_request'], 400);
}

// Café-Profile nur für Cafés, die es auf der Seite gibt.
if (str_starts_with($page, 'profile:')) {
    $slug = ck_canonical_slug(substr($page, strlen('profile:')));
    if (!isset(ck_cafes()[$slug])) {
        ck_json(['error' => 'bad_request'], 400);
    }
}

// Der Inhaber selbst wird nicht gezählt: Wer in admin.php
// angemeldet ist, taucht in den Zahlen nicht auf.
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => $isHttps,
]);
session_start();
if (!empty($_SESSION['admin'])) {
    ck_json(['ok' => true, 'counted' => false]);
}

$target = null;
if ($kind === 'click' && isset($body['target']) && is_string($body['target'])) {
    $cleaned = trim((string) preg_replace('/\s+/u', ' ', $body['target']));
    $target = $cleaned === '' ? null : mb_substr($cleaned, 0, 80);
}

$referrer = 'direct';
if (isset($body['referrer']) && is_string($body['referrer'])) {
    $host = strtolower(trim($body['referrer']));
    if (preg_match('/^[a-z0-9.-]{1,100}$/', $host) === 1 && str_contains($host, '.')) {
        $referrer = $host;
    }
}

$salt = $config['salt'] ?? 'cafe-kolberg';
$visitorHash = hash('sha256', $salt . '|' . $visitorId);

try {
    $pdo = ck_connect($config);
    ck_ensure_traffic_table($pdo);

    // Missbrauchs-Bremse: höchstens 180 Ereignisse pro Minute und
    // Besucher – ein Mensch klickt nicht schneller.
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) AS cnt FROM traffic_events
         WHERE visitor_hash = :visitor
           AND created_at > UTC_TIMESTAMP() - INTERVAL 1 MINUTE'
    );
    $stmt->execute(['visitor' => $visitorHash]);
    if ((int) $stmt->fetch()['cnt'] > 180) {
        ck_json(['ok' => false], 429);
    }

    $stmt = $pdo->prepare(
        'INSERT INTO traffic_events
            (kind, page, target, referrer, language, visitor_hash)
         VALUES (:kind, :page, :target, :referrer, :language, :visitor)'
    );
    $stmt->execute([
        'kind' => $kind,
        'page' => $page,
        'target' => $target,
        'referrer' => $referrer,
        'language' => $language,
        'visitor' => $visitorHash,
    ]);
} catch (Throwable $e) {
    ck_json(['error' => 'db_unavailable'], 503);
}

ck_json(['ok' => true, 'counted' => true]);
