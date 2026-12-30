<?php
// Café Kolberg – Leser-Bewertungen ohne Anmeldung (OVH, PHP/MySQL).
//
//   GET  api/reviews.php?cafe=<slug>   Bewertungen eines Cafés
//   GET  api/reviews.php?summary=1     Durchschnitt + Anzahl je Café
//   POST api/reviews.php               Bewertung schreiben (JSON):
//        {cafeSlug, name, stars, text, website}  – website ist ein
//        unsichtbares Spam-Feld und muss leer bleiben. Antwort
//        enthält ein Lösch-Token für die eigene Bewertung.
//   POST api/reviews.php               Eigene Bewertung löschen:
//        {action: "delete", id, token}
//
// Alle Bewertungen löschen kann die Redaktion über admin.php.

declare(strict_types=1);

require __DIR__ . '/common.php';

$config = ck_load_config();
if ($config === null) {
    ck_json(['error' => 'not_configured'], 503);
}

try {
    $pdo = ck_connect($config);
    ck_ensure_table($pdo);
} catch (Throwable $e) {
    ck_json(['error' => 'db_unavailable'], 503);
}

$cafes = ck_cafes();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

function ck_review_out(array $row): array
{
    return [
        'id' => (int) $row['id'],
        'cafeSlug' => $row['cafe_slug'],
        'name' => $row['name'],
        'stars' => (int) $row['stars'],
        'text' => $row['text'],
        // In der Datenbank steht UTC; die Seite formatiert lokal.
        'createdAt' => str_replace(' ', 'T', $row['created_at']) . 'Z',
    ];
}

if ($method === 'GET') {
    if (isset($_GET['summary'])) {
        $stmt = $pdo->query(
            'SELECT cafe_slug, AVG(stars) AS avg_stars, COUNT(*) AS cnt
             FROM reviews GROUP BY cafe_slug'
        );
        // Bewertungen unter alten Namen (Japancake, Lodziarnia
        // Spaghetti) zählen bei den neuen Namen mit.
        $bySlug = [];
        foreach ($stmt->fetchAll() as $row) {
            $slug = ck_canonical_slug($row['cafe_slug']);
            if (!isset($cafes[$slug])) {
                continue;
            }
            $agg = $bySlug[$slug] ?? ['sum' => 0.0, 'cnt' => 0];
            $agg['sum'] += (float) $row['avg_stars'] * (int) $row['cnt'];
            $agg['cnt'] += (int) $row['cnt'];
            $bySlug[$slug] = $agg;
        }
        $summary = [];
        foreach ($bySlug as $slug => $agg) {
            $summary[] = [
                'cafeSlug' => $slug,
                'readerAvg' => round($agg['sum'] / $agg['cnt'], 1),
                'readerCount' => $agg['cnt'],
            ];
        }
        ck_json(['summary' => $summary]);
    }

    $slug = $_GET['cafe'] ?? '';
    if (!is_string($slug)) {
        ck_json(['error' => 'unknown_cafe'], 404);
    }
    $slug = ck_canonical_slug($slug);
    if (!isset($cafes[$slug])) {
        ck_json(['error' => 'unknown_cafe'], 404);
    }
    // Auch Bewertungen unter dem alten Namen anzeigen.
    $slugs = ck_slugs_for($slug);
    $placeholders = implode(',', array_fill(0, count($slugs), '?'));
    $stmt = $pdo->prepare(
        "SELECT id, cafe_slug, name, stars, text, created_at
         FROM reviews WHERE cafe_slug IN ($placeholders)
         ORDER BY id DESC LIMIT 100"
    );
    $stmt->execute($slugs);
    $reviews = array_map(
        static function (array $row) use ($slug): array {
            $out = ck_review_out($row);
            $out['cafeSlug'] = $slug;
            return $out;
        },
        $stmt->fetchAll()
    );
    ck_json(['reviews' => $reviews]);
}

if ($method !== 'POST') {
    ck_json(['error' => 'method_not_allowed'], 405);
}

$body = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($body)) {
    ck_json(['error' => 'bad_request'], 400);
}

// Eigene Bewertung löschen (Token aus der Antwort beim Schreiben).
if (($body['action'] ?? '') === 'delete') {
    $id = (int) ($body['id'] ?? 0);
    $token = $body['token'] ?? '';
    if ($id <= 0 || !is_string($token) || $token === '') {
        ck_json(['error' => 'bad_request'], 400);
    }
    $stmt = $pdo->prepare('SELECT delete_token_hash FROM reviews WHERE id = :id');
    $stmt->execute(['id' => $id]);
    $row = $stmt->fetch();
    if ($row === false) {
        ck_json(['error' => 'not_found'], 404);
    }
    $expected = $row['delete_token_hash'] ?? '';
    if (!is_string($expected) || $expected === ''
        || !hash_equals($expected, hash('sha256', $token))) {
        ck_json(['error' => 'forbidden'], 403);
    }
    $del = $pdo->prepare('DELETE FROM reviews WHERE id = :id');
    $del->execute(['id' => $id]);
    ck_json(['ok' => true]);
}

// Bewertung schreiben – ohne Anmeldung, nur Name, Sterne und Text.
if (!empty($body['website'])) {
    // Spam-Feld ausgefüllt: kein Mensch, nichts speichern.
    ck_json(['error' => 'bad_request'], 400);
}

$slug = $body['cafeSlug'] ?? '';
$name = trim((string) ($body['name'] ?? ''));
$text = trim((string) ($body['text'] ?? ''));
$stars = $body['stars'] ?? 0;

if (!is_string($slug)) {
    ck_json(['error' => 'unknown_cafe'], 404);
}
$slug = ck_canonical_slug($slug);
if (!isset($cafes[$slug])) {
    ck_json(['error' => 'unknown_cafe'], 404);
}
if ($name === '' || mb_strlen($name) > 40) {
    ck_json(['error' => 'bad_name'], 422);
}
if (!is_int($stars) || $stars < 1 || $stars > 5) {
    ck_json(['error' => 'bad_stars'], 422);
}
if ($text === '' || mb_strlen($text) > 600) {
    ck_json(['error' => 'bad_text'], 422);
}
if (preg_match_all('#https?://#i', $text) > 2) {
    ck_json(['error' => 'too_many_links'], 422);
}

$ipHash = ck_ip_hash($config);

// Höchstens 5 Bewertungen pro Stunde von derselben Adresse.
$stmt = $pdo->prepare(
    'SELECT COUNT(*) AS cnt FROM reviews
     WHERE ip_hash = :ip AND created_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR'
);
$stmt->execute(['ip' => $ipHash]);
if ((int) $stmt->fetch()['cnt'] >= 5) {
    ck_json(['error' => 'too_many'], 429);
}

// Dieselbe Bewertung nicht doppelt (z. B. Doppelklick).
$stmt = $pdo->prepare(
    'SELECT COUNT(*) AS cnt FROM reviews
     WHERE cafe_slug = :slug AND ip_hash = :ip AND text = :text
       AND created_at > UTC_TIMESTAMP() - INTERVAL 10 MINUTE'
);
$stmt->execute(['slug' => $slug, 'ip' => $ipHash, 'text' => $text]);
if ((int) $stmt->fetch()['cnt'] > 0) {
    ck_json(['error' => 'duplicate'], 409);
}

$token = bin2hex(random_bytes(24));
$stmt = $pdo->prepare(
    'INSERT INTO reviews (cafe_slug, name, stars, text, delete_token_hash, ip_hash)
     VALUES (:slug, :name, :stars, :text, :token_hash, :ip)'
);
$stmt->execute([
    'slug' => $slug,
    'name' => $name,
    'stars' => $stars,
    'text' => $text,
    'token_hash' => hash('sha256', $token),
    'ip' => $ipHash,
]);
$id = (int) $pdo->lastInsertId();

$stmt = $pdo->prepare(
    'SELECT id, cafe_slug, name, stars, text, created_at FROM reviews WHERE id = :id'
);
$stmt->execute(['id' => $id]);
ck_json(['review' => ck_review_out($stmt->fetch()), 'deleteToken' => $token], 201);
