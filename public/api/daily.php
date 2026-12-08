<?php
/*
 * Morsify : classement du défi du jour.
 * Reçoit les temps des joueurs et renvoie leur position, séparément pour chaque langue.
 *
 *   GET  /api/daily.php?action=ping   -> vérifie que tout est bien installé
 *   GET  /api/daily.php?action=board&date=2026-12-04&lang=fr&pid=…  -> classement détaillé d'un jour
 *   POST /api/daily.php               -> enregistre un temps et renvoie le classement
 *                                        corps JSON : {"date":"2026-12-03","lang":"fr","ms":23400,"pid":"…"}
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function out(int $code, array $data): void
{
    http_response_code($code);
    echo json_encode($data);
    exit;
}

$config = require __DIR__ . '/config.php';

if (is_file(__DIR__ . '/auth_lib.php')) {
    require_once __DIR__ . '/auth_lib.php';
}

/* Joueur connecté avec Google : ses temps sont rangés sous son compte (« u<id> ») et non sous l'identifiant du navigateur. */
function player_id(PDO $pdo, string $fallback): string
{
    if (!function_exists('auth_current_user')) {
        return $fallback;
    }
    $user = auth_current_user($pdo);
    return $user !== null ? 'u' . $user['id'] : $fallback;
}

function connect(array $c): PDO
{
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ];
    if (($c['driver'] ?? 'mysql') === 'sqlite') {
        return new PDO('sqlite:' . $c['sqlite_path'], null, null, $options);
    }
    $dsn = 'mysql:host=' . $c['host'] . ';dbname=' . $c['name'] . ';charset=utf8mb4';
    return new PDO($dsn, $c['user'], $c['pass'], $options);
}

function createTable(PDO $pdo, array $c): void
{
    if (($c['driver'] ?? 'mysql') === 'sqlite') {
        $pdo->exec('CREATE TABLE IF NOT EXISTS attempts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            day TEXT NOT NULL,
            lang TEXT NOT NULL,
            pid TEXT NOT NULL,
            ms INTEGER NOT NULL,
            created_at TEXT NOT NULL
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_attempts ON attempts (day, lang, pid)');
        return;
    }
    $pdo->exec('CREATE TABLE IF NOT EXISTS attempts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        day CHAR(10) NOT NULL,
        lang CHAR(2) NOT NULL,
        pid VARCHAR(40) NOT NULL,
        ms INT UNSIGNED NOT NULL,
        created_at DATETIME NOT NULL,
        INDEX idx_attempts (day, lang, pid)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
}

/* Position du joueur d’après son meilleur temps du jour, parmi tous les joueurs de la même langue. */
function ranking(PDO $pdo, string $day, string $lang, string $pid): array
{
    $st = $pdo->prepare('SELECT MIN(ms) AS best FROM attempts WHERE day = ? AND lang = ? AND pid = ?');
    $st->execute([$day, $lang, $pid]);
    $best = (int) $st->fetch()['best'];

    $st = $pdo->prepare(
        'SELECT COUNT(*) AS total,
                SUM(CASE WHEN best < ? THEN 1 ELSE 0 END) AS better,
                MIN(best) AS fastest
         FROM (SELECT pid, MIN(ms) AS best FROM attempts WHERE day = ? AND lang = ? GROUP BY pid) AS t'
    );
    $st->execute([$best, $day, $lang]);
    $row = $st->fetch();

    $st = $pdo->prepare('SELECT COUNT(*) AS n FROM attempts WHERE day = ? AND lang = ?');
    $st->execute([$day, $lang]);
    $attempts = (int) $st->fetch()['n'];

    return [
        'rank' => (int) $row['better'] + 1,
        'total' => (int) $row['total'],
        'best' => $best,
        'fastest' => (int) $row['fastest'],
        'attempts' => $attempts,
    ];
}

/* Classement détaillé d'un jour : meilleurs temps, répartition, médiane, et position du joueur (si son identifiant est connu). */
function board(PDO $pdo, string $day, string $lang, string $pid): array
{
    $st = $pdo->prepare('SELECT pid, MIN(ms) AS best FROM attempts WHERE day = ? AND lang = ? GROUP BY pid ORDER BY best ASC');
    $st->execute([$day, $lang]);
    $rows = $st->fetchAll();
    $total = count($rows);

    $st = $pdo->prepare('SELECT COUNT(*) AS n FROM attempts WHERE day = ? AND lang = ?');
    $st->execute([$day, $lang]);
    $attempts = (int) $st->fetch()['n'];

    $res = ['total' => $total, 'attempts' => $attempts, 'top' => [], 'hist' => null, 'me' => null, 'fastest' => 0, 'median' => 0];
    if ($total === 0) {
        return $res;
    }

    $bests = [];
    foreach ($rows as $r) {
        $bests[] = (int) $r['best'];
    }
    $res['fastest'] = $bests[0];
    $res['median'] = $bests[intdiv($total, 2)];

    /* Les identifiants des autres joueurs ne sont jamais renvoyés : seulement les temps. */
    $mine = null;
    foreach ($rows as $i => $r) {
        $isMe = ($pid !== '' && (string) $r['pid'] === $pid);
        if ($i < 10) {
            $res['top'][] = ['ms' => $bests[$i], 'me' => $isMe];
        }
        if ($isMe) {
            $mine = $bests[$i];
        }
    }
    if ($mine !== null) {
        $better = 0;
        foreach ($bests as $b) {
            if ($b < $mine) {
                $better++;
            } else {
                break;
            }
        }
        $res['me'] = ['best' => $mine, 'rank' => $better + 1];
    }

    /* Répartition en 10 colonnes, du plus rapide jusqu'au 95e centile (les plus lents sont regroupés dans la dernière colonne). */
    $lo = $bests[0];
    $hi = $bests[(int) floor(0.95 * ($total - 1))];
    if ($hi <= $lo) {
        $hi = $lo + 1000;
    }
    $counts = array_fill(0, 10, 0);
    $width = ($hi - $lo) / 10;
    foreach ($bests as $b) {
        $k = (int) floor(($b - $lo) / $width);
        if ($k > 9) {
            $k = 9;
        }
        $counts[$k]++;
    }
    $res['hist'] = ['from' => $lo, 'to' => $hi, 'counts' => $counts];
    return $res;
}

function validDay(string $day, int $pastDays): bool
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        return false;
    }
    $dayTs = strtotime($day . ' 00:00:00 UTC');
    $todayTs = strtotime(gmdate('Y-m-d') . ' 00:00:00 UTC');
    return $dayTs !== false && $dayTs >= $todayTs - $pastDays * 86400 && $dayTs <= $todayTs + 2 * 86400;
}

try {
    if (($config['host'] ?? '') === 'REMPLACE_PAR_L_HOTE' && ($config['driver'] ?? 'mysql') === 'mysql') {
        out(503, ['ok' => false, 'error' => 'not_configured']);
    }

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        $action = (string) ($_GET['action'] ?? '');
        if ($action === 'ping') {
            $pdo = connect($config);
            createTable($pdo, $config);
            out(200, ['ok' => true, 'db' => true, 'php' => PHP_VERSION]);
        }
        if ($action === 'board') {
            $day = (string) ($_GET['date'] ?? '');
            $lang = (string) ($_GET['lang'] ?? '');
            $pid = (string) ($_GET['pid'] ?? '');
            if (!validDay($day, 30)) {
                out(400, ['ok' => false, 'error' => 'bad_date']);
            }
            if ($lang !== 'fr' && $lang !== 'en') {
                out(400, ['ok' => false, 'error' => 'bad_lang']);
            }
            if ($pid !== '' && !preg_match('/^[A-Za-z0-9_-]{8,40}$/', $pid)) {
                out(400, ['ok' => false, 'error' => 'bad_pid']);
            }
            $pdo = connect($config);
            createTable($pdo, $config);
            $pid = player_id($pdo, $pid);
            $res = board($pdo, $day, $lang, $pid);
            $res['ok'] = true;
            out(200, $res);
        }
        out(400, ['ok' => false, 'error' => 'bad_request']);
    }

    if ($method !== 'POST') {
        out(405, ['ok' => false, 'error' => 'method']);
    }

    $in = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($in)) {
        out(400, ['ok' => false, 'error' => 'bad_request']);
    }

    $day = (string) ($in['date'] ?? '');
    $lang = (string) ($in['lang'] ?? '');
    $pid = (string) ($in['pid'] ?? '');
    $ms = $in['ms'] ?? null;

    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        out(400, ['ok' => false, 'error' => 'bad_date']);
    }
    /* Le défi suit la date locale du joueur : on tolère jusqu’à 2 jours d’écart avec le serveur (fuseaux horaires). */
    $dayTs = strtotime($day . ' 00:00:00 UTC');
    $todayTs = strtotime(gmdate('Y-m-d') . ' 00:00:00 UTC');
    if ($dayTs === false || abs($dayTs - $todayTs) > 2 * 86400) {
        out(400, ['ok' => false, 'error' => 'bad_date']);
    }
    if ($lang !== 'fr' && $lang !== 'en') {
        out(400, ['ok' => false, 'error' => 'bad_lang']);
    }
    if (!preg_match('/^[A-Za-z0-9_-]{8,40}$/', $pid)) {
        out(400, ['ok' => false, 'error' => 'bad_pid']);
    }
    if (!is_int($ms) && !(is_float($ms) && floor($ms) === $ms)) {
        out(400, ['ok' => false, 'error' => 'bad_time']);
    }
    $ms = (int) $ms;
    $minMs = (int) ($config['min_ms'] ?? 2000);
    $maxMs = (int) ($config['max_ms'] ?? 3600000);
    if ($ms < $minMs || $ms > $maxMs) {
        out(400, ['ok' => false, 'error' => 'bad_time']);
    }

    $pdo = connect($config);
    createTable($pdo, $config);
    $pid = player_id($pdo, $pid);

    /* Garde-fous : pas plus de 60 essais par joueur et par jour, 50 000 essais par jour et par langue. */
    $st = $pdo->prepare('SELECT COUNT(*) AS n FROM attempts WHERE day = ? AND lang = ? AND pid = ?');
    $st->execute([$day, $lang, $pid]);
    if ((int) $st->fetch()['n'] >= 60) {
        out(429, ['ok' => false, 'error' => 'too_many']);
    }
    $st = $pdo->prepare('SELECT COUNT(*) AS n FROM attempts WHERE day = ? AND lang = ?');
    $st->execute([$day, $lang]);
    if ((int) $st->fetch()['n'] >= 50000) {
        out(503, ['ok' => false, 'error' => 'full']);
    }

    $st = $pdo->prepare('INSERT INTO attempts (day, lang, pid, ms, created_at) VALUES (?, ?, ?, ?, ?)');
    $st->execute([$day, $lang, $pid, $ms, gmdate('Y-m-d H:i:s')]);

    $res = ranking($pdo, $day, $lang, $pid);
    $res['ok'] = true;
    out(200, $res);
} catch (Throwable $e) {
    error_log('morsify daily: ' . $e->getMessage());
    out(500, ['ok' => false, 'error' => 'server']);
}
