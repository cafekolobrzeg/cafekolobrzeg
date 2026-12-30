<?php
// Café Kolberg – gemeinsame Grundlagen für das Bewertungs-Programm
// auf dem OVH-Hosting (cafekolobrzeg.pl).
//
// Die Zugangsdaten zur MySQL-Datenbank stehen in config.local.php.
// Diese Datei wird einmalig von admin.php angelegt (Einrichtung) und
// gehört nicht ins Export-Paket – sie entsteht erst auf dem Server.

declare(strict_types=1);

function ck_config_path(): string
{
    return __DIR__ . '/config.local.php';
}

function ck_load_config(): ?array
{
    $path = ck_config_path();
    if (!is_file($path)) {
        return null;
    }
    $config = require $path;
    return is_array($config) ? $config : null;
}

function ck_cafes(): array
{
    return require __DIR__ . '/cafes.php';
}

// Namensänderung 27.12.2026: Kawiarnia Latarnia (Cicha 6a) ist das
// frühere Japancake, Kawiarnia Muzeum (Gierczak 40) die frühere
// Lodziarnia Spaghetti. Bewertungen, die noch unter den alten Slugs
// in der Datenbank stehen, gehören zu den neuen Namen.
function ck_slug_aliases(): array
{
    return [
        'japancake' => 'kawiarnia-latarnia',
        'lodziarnia-spaghetti' => 'kawiarnia-muzeum',
    ];
}

function ck_canonical_slug(string $slug): string
{
    $aliases = ck_slug_aliases();
    return $aliases[$slug] ?? $slug;
}

// Neuer Slug plus alle alten Slugs desselben Cafés.
function ck_slugs_for(string $slug): array
{
    $slugs = [$slug];
    foreach (ck_slug_aliases() as $old => $new) {
        if ($new === $slug) {
            $slugs[] = $old;
        }
    }
    return $slugs;
}

function ck_connect(array $config): PDO
{
    $dsn = 'mysql:host=' . $config['db_host']
        . ';dbname=' . $config['db_name']
        . ';charset=utf8mb4';
    $pdo = new PDO($dsn, $config['db_user'], $config['db_password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    // Zeiten immer in UTC speichern; die Seite zeigt sie lokal an.
    $pdo->exec("SET time_zone = '+00:00'");
    return $pdo;
}

function ck_ensure_table(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS reviews (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            cafe_slug VARCHAR(60) NOT NULL,
            name VARCHAR(40) NOT NULL,
            stars TINYINT UNSIGNED NOT NULL,
            text VARCHAR(600) NOT NULL,
            delete_token_hash CHAR(64) NULL,
            ip_hash CHAR(64) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            INDEX idx_cafe (cafe_slug, id),
            INDEX idx_ip (ip_hash, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

// Traffic-Zähler (27.12.2026): Besucher, Klicks, beliebte Seiten,
// Herkunft – anonym, ohne IP-Adresse. Gespeichert wird nur ein
// Hash einer zufälligen Besucher-ID aus dem Browser, die Seite,
// die Herkunft (nur der Hostname oder "direct") und die Sprache.
// Die Zahlen sieht nur der Inhaber in admin.php (mit Passwort).
function ck_ensure_traffic_table(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS traffic_events (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            kind VARCHAR(10) NOT NULL,
            page VARCHAR(80) NOT NULL,
            target VARCHAR(80) NULL,
            referrer VARCHAR(100) NOT NULL DEFAULT \'direct\',
            language VARCHAR(5) NOT NULL DEFAULT \'pl\',
            visitor_hash CHAR(64) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            INDEX idx_traffic_created (created_at),
            INDEX idx_traffic_visitor (visitor_hash, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

function ck_db(): ?PDO
{
    $config = ck_load_config();
    if ($config === null) {
        return null;
    }
    $pdo = ck_connect($config);
    ck_ensure_table($pdo);
    ck_ensure_traffic_table($pdo);
    return $pdo;
}

function ck_ip_hash(array $config): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $salt = $config['salt'] ?? 'cafe-kolberg';
    return hash('sha256', $salt . '|' . $ip);
}

function ck_json($data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
