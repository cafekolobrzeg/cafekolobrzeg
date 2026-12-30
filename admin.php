<?php
// Café Kolberg – Bewertungen verwalten (cafekolobrzeg.pl/admin.php)
//
// Erster Aufruf: Einrichtung. Die Zugangsdaten der MySQL-Datenbank
// (aus dem OVH-Kundenbereich) eintragen und ein eigenes Passwort
// wählen. Danach: mit diesem Passwort anmelden, alle Bewertungen
// sehen und löschen.

declare(strict_types=1);

require __DIR__ . '/api/common.php';

$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => $isHttps,
]);
session_start();

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(24));
}
$csrf = $_SESSION['csrf'];

function ck_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function ck_csrf_ok(): bool
{
    return isset($_POST['csrf']) && is_string($_POST['csrf'])
        && hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf']);
}

$config = ck_load_config();
$message = '';
$error = '';

// ---- Einrichtung (nur solange es keine config.local.php gibt) ----
if ($config === null && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!ck_csrf_ok()) {
        $error = 'Bitte die Seite neu laden und noch einmal versuchen.';
    } else {
        $newConfig = [
            'db_host' => trim((string) ($_POST['db_host'] ?? '')),
            'db_name' => trim((string) ($_POST['db_name'] ?? '')),
            'db_user' => trim((string) ($_POST['db_user'] ?? '')),
            'db_password' => (string) ($_POST['db_password'] ?? ''),
        ];
        $adminPassword = (string) ($_POST['admin_password'] ?? '');
        $adminPassword2 = (string) ($_POST['admin_password2'] ?? '');
        if ($newConfig['db_host'] === '' || $newConfig['db_name'] === ''
            || $newConfig['db_user'] === '' || $newConfig['db_password'] === '') {
            $error = 'Bitte alle Datenbank-Felder ausfüllen.';
        } elseif (mb_strlen($adminPassword) < 8) {
            $error = 'Das eigene Passwort braucht mindestens 8 Zeichen.';
        } elseif ($adminPassword !== $adminPassword2) {
            $error = 'Die beiden eigenen Passwörter sind nicht gleich.';
        } else {
            try {
                $pdo = ck_connect($newConfig);
                ck_ensure_table($pdo);
                ck_ensure_traffic_table($pdo);
                $newConfig['admin_password_hash'] =
                    password_hash($adminPassword, PASSWORD_DEFAULT);
                $newConfig['salt'] = bin2hex(random_bytes(16));
                $fileContent = "<?php\n// Café Kolberg – Zugangsdaten, von admin.php angelegt.\n"
                    . "// Nicht weitergeben und nicht löschen.\nreturn "
                    . var_export($newConfig, true) . ";\n";
                if (file_put_contents(ck_config_path(), $fileContent, LOCK_EX) === false) {
                    $error = 'Die Einstellungsdatei konnte nicht gespeichert werden. '
                        . 'Bitte in FileZilla beim Ordner api die Berechtigung 755 setzen '
                        . 'und noch einmal versuchen.';
                } else {
                    @chmod(ck_config_path(), 0640);
                    $config = $newConfig;
                    $message = 'Fertig eingerichtet. Jetzt mit dem eigenen Passwort anmelden.';
                }
            } catch (Throwable $e) {
                $error = 'Die Datenbank hat die Zugangsdaten nicht angenommen. '
                    . 'Bitte Server, Datenbankname, Benutzer und Passwort genau so '
                    . 'eintragen wie im OVH-Kundenbereich angezeigt.';
            }
        }
    }
}

// ---- Anmelden / Abmelden ----
if ($config !== null && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && ($_POST['action'] ?? '') === 'login') {
    if (!ck_csrf_ok()) {
        $error = 'Bitte die Seite neu laden und noch einmal versuchen.';
    } elseif (($_SESSION['login_fails'] ?? 0) >= 5
        && time() - ($_SESSION['login_fail_time'] ?? 0) < 300) {
        $error = 'Zu viele falsche Versuche. Bitte 5 Minuten warten.';
    } elseif (password_verify((string) ($_POST['password'] ?? ''),
        $config['admin_password_hash'] ?? '')) {
        session_regenerate_id(true);
        $_SESSION['admin'] = true;
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
        $csrf = $_SESSION['csrf'];
        $_SESSION['login_fails'] = 0;
    } else {
        $_SESSION['login_fails'] = ($_SESSION['login_fails'] ?? 0) + 1;
        $_SESSION['login_fail_time'] = time();
        sleep(2);
        $error = 'Falsches Passwort.';
    }
}
if (($_POST['action'] ?? '') === 'logout' && ck_csrf_ok()) {
    $_SESSION = [];
    session_destroy();
    header('Location: admin.php');
    exit;
}

$isAdmin = !empty($_SESSION['admin']);
$reviews = [];
$cafes = ck_cafes();

// ---- Bewertung löschen ----
if ($config !== null && $isAdmin && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && ($_POST['action'] ?? '') === 'delete') {
    if (!ck_csrf_ok()) {
        $error = 'Bitte die Seite neu laden und noch einmal versuchen.';
    } else {
        try {
            $pdo = ck_connect($config);
            ck_ensure_table($pdo);
            $stmt = $pdo->prepare('DELETE FROM reviews WHERE id = :id');
            $stmt->execute(['id' => (int) ($_POST['id'] ?? 0)]);
            $message = 'Bewertung gelöscht.';
        } catch (Throwable $e) {
            $error = 'Löschen hat nicht geklappt. Bitte noch einmal versuchen.';
        }
    }
}

if ($config !== null && $isAdmin) {
    try {
        $pdo = ck_connect($config);
        ck_ensure_table($pdo);
        $reviews = $pdo->query(
            'SELECT id, cafe_slug, name, stars, text, created_at
             FROM reviews ORDER BY id DESC LIMIT 500'
        )->fetchAll();
    } catch (Throwable $e) {
        $error = 'Die Datenbank ist gerade nicht erreichbar.';
    }
}

// ---- Traffic-Zahlen (nur hier, hinter dem Passwort) ----
// Besucher, Klicks, beliebte Seiten, Herkunft. Die eigenen
// Besuche des Inhabers werden nicht gezählt, solange er hier
// angemeldet ist (siehe api/traffic.php).
$traffic = null;
if ($config !== null && $isAdmin) {
    try {
        $pdo = ck_connect($config);
        ck_ensure_traffic_table($pdo);
        $days = in_array((int) ($_GET['days'] ?? 30), [7, 30, 90], true)
            ? (int) $_GET['days'] : 30;
        $since = 'UTC_TIMESTAMP() - INTERVAL ' . $days . ' DAY';
        $one = static function (string $sql) use ($pdo): int {
            return (int) $pdo->query($sql)->fetch()['cnt'];
        };
        $list = static function (string $sql) use ($pdo): array {
            return $pdo->query($sql)->fetchAll();
        };
        $traffic = [
            'days' => $days,
            'visitors' => $one(
                "SELECT COUNT(DISTINCT visitor_hash) AS cnt FROM traffic_events
                 WHERE created_at > $since"
            ),
            'visits' => $one(
                "SELECT COUNT(*) AS cnt FROM traffic_events
                 WHERE kind = 'visit' AND created_at > $since"
            ),
            'pageViews' => $one(
                "SELECT COUNT(*) AS cnt FROM traffic_events
                 WHERE kind = 'page' AND created_at > $since"
            ),
            'clicks' => $one(
                "SELECT COUNT(*) AS cnt FROM traffic_events
                 WHERE kind = 'click' AND created_at > $since"
            ),
            'todayVisitors' => $one(
                'SELECT COUNT(DISTINCT visitor_hash) AS cnt FROM traffic_events
                 WHERE created_at >= UTC_DATE()'
            ),
            'todayPageViews' => $one(
                "SELECT COUNT(*) AS cnt FROM traffic_events
                 WHERE kind = 'page' AND created_at >= UTC_DATE()"
            ),
            'todayClicks' => $one(
                "SELECT COUNT(*) AS cnt FROM traffic_events
                 WHERE kind = 'click' AND created_at >= UTC_DATE()"
            ),
            'topPages' => $list(
                "SELECT page AS k, COUNT(*) AS cnt FROM traffic_events
                 WHERE kind = 'page' AND created_at > $since
                 GROUP BY page ORDER BY cnt DESC LIMIT 15"
            ),
            'topClicks' => $list(
                "SELECT target AS k, COUNT(*) AS cnt FROM traffic_events
                 WHERE kind = 'click' AND target IS NOT NULL
                   AND created_at > $since
                 GROUP BY target ORDER BY cnt DESC LIMIT 15"
            ),
            'referrers' => $list(
                "SELECT referrer AS k, COUNT(*) AS cnt FROM traffic_events
                 WHERE kind = 'visit' AND created_at > $since
                 GROUP BY referrer ORDER BY cnt DESC LIMIT 15"
            ),
            'languages' => $list(
                "SELECT language AS k, COUNT(*) AS cnt FROM traffic_events
                 WHERE kind = 'visit' AND created_at > $since
                 GROUP BY language ORDER BY cnt DESC LIMIT 5"
            ),
            'perDay' => $list(
                "SELECT DATE(created_at) AS day,
                        COUNT(DISTINCT visitor_hash) AS visitors,
                        SUM(kind = 'page') AS page_views,
                        SUM(kind = 'click') AS clicks
                 FROM traffic_events WHERE created_at > $since
                 GROUP BY DATE(created_at) ORDER BY day DESC LIMIT 31"
            ),
        ];
    } catch (Throwable $e) {
        $traffic = null;
    }
}

// Seiten-Schlüssel in lesbare Namen übersetzen.
function ck_traffic_page_label(string $page, array $cafes): string
{
    $labels = [
        'cafes' => 'Café-Liste',
        'ranking' => 'Café-Ranking',
        'ice' => 'Eis-Ranking',
        'restaurants' => 'Restaurants (Liste)',
        'restaurant-ranking' => 'Restaurant-Ranking',
        'ice-list' => 'Eiscafés (Liste)',
        'posts' => 'Beiträge',
        'guides' => 'Ratgeber',
        'directory' => 'Seitenübersicht',
    ];
    if (isset($labels[$page])) {
        return $labels[$page];
    }
    if (str_starts_with($page, 'profile:')) {
        $slug = ck_canonical_slug(substr($page, strlen('profile:')));
        return 'Profil: ' . ($cafes[$slug] ?? $slug);
    }
    if (str_starts_with($page, 'article:')) {
        return 'Beitrag: ' . substr($page, strlen('article:'));
    }
    if (str_starts_with($page, 'guide:')) {
        return 'Ratgeber: ' . substr($page, strlen('guide:'));
    }
    return $page;
}
?>
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Café Kolberg – Bewertungen verwalten</title>
<style>
  body { font-family: system-ui, -apple-system, "Segoe UI", sans-serif;
         background: #fff9f0; color: #3d2b1f; margin: 0; padding: 20px; }
  main { max-width: 760px; margin: 0 auto; }
  h1 { font-size: 28px; margin: 8px 0 4px; }
  p { line-height: 1.5; }
  .card { background: #fff; border: 1px solid #ecdcc8; border-radius: 14px;
          padding: 18px; margin: 16px 0; }
  label { display: block; font-weight: 600; margin: 14px 0 4px; }
  input { width: 100%; box-sizing: border-box; padding: 11px 12px; font-size: 16px;
          border: 1px solid #ecdcc8; border-radius: 10px; }
  button { background: #177245; color: #fff; border: 0; border-radius: 999px;
           padding: 12px 26px; font-size: 16px; font-weight: 700; cursor: pointer;
           margin-top: 18px; }
  button.delete { background: #fff; color: #b3261e; border: 1px solid #e5c4c0;
                  padding: 8px 18px; font-size: 14px; margin-top: 10px; }
  button.plain { background: #fff; color: #3d2b1f; border: 1px solid #ecdcc8;
                 padding: 8px 18px; font-size: 14px; margin-top: 0; }
  .ok { background: #eaf4ec; border: 1px solid #bcd8c2; border-radius: 10px;
        padding: 12px 14px; font-weight: 600; }
  .err { background: #fdecea; border: 1px solid #f0c6c2; border-radius: 10px;
         padding: 12px 14px; font-weight: 600; }
  .stars { color: #e39a12; letter-spacing: 2px; }
  .meta { color: #75604f; font-size: 14px; }
  .top { display: flex; justify-content: space-between; align-items: center; gap: 12px; }
  a { color: #177245; }
  .nums { display: grid; grid-template-columns: repeat(2, 1fr); gap: 10px; margin: 12px 0; }
  @media (min-width: 560px) { .nums { grid-template-columns: repeat(4, 1fr); } }
  .num { background: #eaf4ec; border-radius: 12px; padding: 12px; text-align: center; }
  .num strong { display: block; font-size: 28px; }
  .num span { color: #75604f; font-size: 14px; }
  table { width: 100%; border-collapse: collapse; font-size: 15px; }
  td, th { padding: 6px 4px; border-bottom: 1px solid #ecdcc8; text-align: left; }
  td.n, th.n { text-align: right; font-weight: 700; }
  .days a { margin-right: 10px; font-weight: 700; }
</style>
</head>
<body>
<main>
  <h1>Café Kolberg</h1>
  <p>Bewertungen verwalten · <a href="/">Zur Seite</a></p>

  <?php if ($message !== ''): ?><p class="ok"><?= ck_h($message) ?></p><?php endif; ?>
  <?php if ($error !== ''): ?><p class="err"><?= ck_h($error) ?></p><?php endif; ?>

  <?php if ($config === null): ?>
    <div class="card">
      <h2>Einrichtung – nur einmal</h2>
      <p>Hier die Zugangsdaten der MySQL-Datenbank eintragen.
         Sie stehen im OVH-Kundenbereich bei der Datenbank:
         Server, Datenbankname, Benutzer und Passwort.
         Danach ein eigenes Passwort wählen – damit meldest du dich
         hier an, um Bewertungen zu löschen. Passwort aufschreiben!</p>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= ck_h($csrf) ?>">
        <label for="db_host">Server der Datenbank</label>
        <input id="db_host" name="db_host" required
               placeholder="z. B. cafekoz.mysql.db" autocomplete="off">
        <label for="db_name">Datenbankname</label>
        <input id="db_name" name="db_name" required autocomplete="off">
        <label for="db_user">Benutzer</label>
        <input id="db_user" name="db_user" required autocomplete="off">
        <label for="db_password">Passwort der Datenbank</label>
        <input id="db_password" name="db_password" type="password" required>
        <label for="admin_password">Eigenes Passwort wählen (mind. 8 Zeichen)</label>
        <input id="admin_password" name="admin_password" type="password" required>
        <label for="admin_password2">Eigenes Passwort noch einmal</label>
        <input id="admin_password2" name="admin_password2" type="password" required>
        <button type="submit">Einrichten</button>
      </form>
    </div>
  <?php elseif (!$isAdmin): ?>
    <div class="card">
      <h2>Anmelden</h2>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= ck_h($csrf) ?>">
        <input type="hidden" name="action" value="login">
        <label for="password">Passwort</label>
        <input id="password" name="password" type="password" required autofocus>
        <button type="submit">Anmelden</button>
      </form>
    </div>
  <?php else: ?>
    <div class="top">
      <h2>Alle Bewertungen (<?= count($reviews) ?>)</h2>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= ck_h($csrf) ?>">
        <input type="hidden" name="action" value="logout">
        <button type="submit" class="plain">Abmelden</button>
      </form>
    </div>
    <?php if ($reviews === []): ?>
      <div class="card"><p>Noch keine Bewertungen. Besucher können auf der
        Seite bei jedem Café eine Bewertung schreiben – ohne Anmeldung.</p></div>
    <?php endif; ?>
    <?php foreach ($reviews as $review): ?>
      <div class="card">
        <strong><?= ck_h($cafes[ck_canonical_slug($review['cafe_slug'])] ?? $review['cafe_slug']) ?></strong><br>
        <span class="stars"><?= str_repeat('★', (int) $review['stars']) ?><?= str_repeat('☆', 5 - (int) $review['stars']) ?></span>
        <span class="meta">· <?= ck_h($review['name']) ?> ·
          <?= ck_h(date('d.m.Y', strtotime($review['created_at'] . ' UTC'))) ?></span>
        <p><?= nl2br(ck_h($review['text'])) ?></p>
        <form method="post" onsubmit="return confirm('Diese Bewertung wirklich löschen?');">
          <input type="hidden" name="csrf" value="<?= ck_h($csrf) ?>">
          <input type="hidden" name="action" value="delete">
          <input type="hidden" name="id" value="<?= (int) $review['id'] ?>">
          <button type="submit" class="delete">Löschen</button>
        </form>
      </div>
    <?php endforeach; ?>

    <h2 style="margin-top:36px">Besucherzahlen (Traffic)</h2>
    <p class="meta">Diese Zahlen siehst nur du hier nach der Anmeldung.
      Deine eigenen Besuche werden nicht gezählt, solange du hier
      angemeldet bist.</p>
    <?php if ($traffic === null): ?>
      <div class="card"><p>Die Besucherzahlen sind gerade nicht erreichbar.</p></div>
    <?php else: ?>
      <p class="days">
        <?php foreach ([7, 30, 90] as $d): ?>
          <?php if ($d === $traffic['days']): ?>
            <strong>Letzte <?= $d ?> Tage</strong>
          <?php else: ?>
            <a href="admin.php?days=<?= $d ?>">Letzte <?= $d ?> Tage</a>
          <?php endif; ?>
        <?php endforeach; ?>
      </p>
      <?php if ($traffic['visits'] === 0 && $traffic['pageViews'] === 0): ?>
        <div class="card"><p>Noch keine Besuche gezählt. Die Zahlen erscheinen
          hier, sobald die ersten Besucher auf der Seite waren.</p></div>
      <?php else: ?>
        <div class="nums">
          <div class="num"><strong><?= $traffic['visitors'] ?></strong><span>Besucher</span></div>
          <div class="num"><strong><?= $traffic['visits'] ?></strong><span>Besuche</span></div>
          <div class="num"><strong><?= $traffic['pageViews'] ?></strong><span>Seitenaufrufe</span></div>
          <div class="num"><strong><?= $traffic['clicks'] ?></strong><span>Klicks</span></div>
        </div>
        <p class="meta">Heute: <?= $traffic['todayVisitors'] ?> Besucher ·
          <?= $traffic['todayPageViews'] ?> Seitenaufrufe ·
          <?= $traffic['todayClicks'] ?> Klicks</p>

        <?php
        $sections = [
            'Beliebte Seiten' => [$traffic['topPages'],
                static fn ($k) => ck_traffic_page_label((string) $k, $cafes)],
            'Meistgeklickte Buttons' => [$traffic['topClicks'],
                static fn ($k) => (string) $k],
            'Herkunft der Besucher' => [$traffic['referrers'],
                static fn ($k) => $k === 'direct' ? 'Direkt (ohne Herkunft)' : (string) $k],
            'Sprachen' => [$traffic['languages'],
                static fn ($k) => ['pl' => 'Polski (PL)', 'de' => 'Deutsch (DE)',
                    'en' => 'English (EN)'][$k] ?? (string) $k],
        ];
        ?>
        <?php foreach ($sections as $title => [$rows, $label]): ?>
          <div class="card">
            <h3 style="margin-top:0"><?= ck_h($title) ?></h3>
            <?php if ($rows === []): ?><p class="meta">–</p><?php endif; ?>
            <table>
              <?php foreach ($rows as $row): ?>
                <tr><td><?= ck_h($label($row['k'])) ?></td>
                    <td class="n"><?= (int) $row['cnt'] ?></td></tr>
              <?php endforeach; ?>
            </table>
          </div>
        <?php endforeach; ?>

        <div class="card">
          <h3 style="margin-top:0">Pro Tag</h3>
          <table>
            <tr><th>Tag</th><th class="n">Besucher</th>
                <th class="n">Seitenaufrufe</th><th class="n">Klicks</th></tr>
            <?php foreach ($traffic['perDay'] as $row): ?>
              <tr>
                <td><?= ck_h(date('d.m.Y', strtotime($row['day']))) ?></td>
                <td class="n"><?= (int) $row['visitors'] ?></td>
                <td class="n"><?= (int) $row['page_views'] ?></td>
                <td class="n"><?= (int) $row['clicks'] ?></td>
              </tr>
            <?php endforeach; ?>
          </table>
        </div>
      <?php endif; ?>
    <?php endif; ?>
  <?php endif; ?>
</main>
</body>
</html>
