<?php
/*
 * Morsify : comptes via Google (Google Identity Services).
 *
 *   GET  /api/auth.php?action=me       -> utilisateur connecté (ou null) + ID client Google
 *   POST /api/auth.php?action=google   -> {"credential":"<jeton Google>","pid":"<ancien identifiant anonyme>"} : connexion
 *   POST /api/auth.php?action=logout   -> déconnexion
 *   POST /api/auth.php?action=profile  -> {"name":"Pseudo"} : change le pseudo
 *   POST /api/auth.php?action=delete   -> supprime le compte et ses temps
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function auth_out(int $code, array $data): void
{
    http_response_code($code);
    echo json_encode($data);
    exit;
}

$config = require __DIR__ . '/config.php';
$authConfig = is_file(__DIR__ . '/auth_config.php') ? require __DIR__ . '/auth_config.php' : [];
$clientId = trim((string) ($authConfig['google_client_id'] ?? ''));
require_once __DIR__ . '/auth_lib.php';

function auth_b64url_decode(string $s): string
{
    $r = strtr($s, '-_', '+/');
    $pad = strlen($r) % 4;
    if ($pad) {
        $r .= str_repeat('=', 4 - $pad);
    }
    $d = base64_decode($r, true);
    return $d === false ? '' : $d;
}

function auth_http_get(string $url): string
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_FOLLOWLOCATION => true]);
        $r = curl_exec($ch);
        curl_close($ch);
        if (is_string($r) && $r !== '') {
            return $r;
        }
    }
    $ctx = stream_context_create(['http' => ['timeout' => 8]]);
    $r = @file_get_contents($url, false, $ctx);
    return is_string($r) ? $r : '';
}

/* Certificats publics de Google (au format PEM, indexés par « kid »), gardés 1 heure dans le dossier temporaire. */
function auth_google_certs(): array
{
    $cache = sys_get_temp_dir() . '/morsify_google_certs.json';
    if (is_file($cache) && time() - (int) filemtime($cache) < 3600) {
        $c = json_decode((string) file_get_contents($cache), true);
        if (is_array($c) && $c) {
            return $c;
        }
    }
    $body = auth_http_get('https://www.googleapis.com/oauth2/v1/certs');
    $c = json_decode($body, true);
    if (!is_array($c) || !$c) {
        return [];
    }
    @file_put_contents($cache, $body);
    return $c;
}

/* Vérifie la signature et le contenu du jeton Google. Renvoie ses informations ou null s'il est invalide. */
function auth_verify_google(string $jwt, string $clientId): ?array
{
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) {
        return null;
    }
    [$h64, $p64, $s64] = $parts;
    $header = json_decode(auth_b64url_decode($h64), true);
    $payload = json_decode(auth_b64url_decode($p64), true);
    $sig = auth_b64url_decode($s64);
    if (!is_array($header) || !is_array($payload) || $sig === '') {
        return null;
    }
    if (($header['alg'] ?? '') !== 'RS256' || empty($header['kid'])) {
        return null;
    }
    $certs = auth_google_certs();
    $cert = $certs[$header['kid']] ?? null;
    if (!is_string($cert)) {
        return null;
    }
    if (openssl_verify($h64 . '.' . $p64, $sig, $cert, OPENSSL_ALGO_SHA256) !== 1) {
        return null;
    }
    $iss = $payload['iss'] ?? '';
    if ($iss !== 'accounts.google.com' && $iss !== 'https://accounts.google.com') {
        return null;
    }
    if (($payload['aud'] ?? '') !== $clientId) {
        return null;
    }
    if ((int) ($payload['exp'] ?? 0) < time()) {
        return null;
    }
    if (empty($payload['sub']) || !is_string($payload['sub'])) {
        return null;
    }
    return $payload;
}

function auth_clean_name(string $name): string
{
    $name = preg_replace('/[^\p{L}\p{N} \'’.\-]/u', '', $name);
    $name = trim((string) preg_replace('/\s+/', ' ', (string) $name));
    $name = function_exists('mb_substr') ? mb_substr($name, 0, 16) : substr($name, 0, 16);
    return $name;
}

function auth_set_cookie(string $value, int $expires): void
{
    setcookie(AUTH_COOKIE, $value, [
        'expires' => $expires,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $action = (string) ($_GET['action'] ?? '');

    $pdo = auth_connect($config);
    auth_create_tables($pdo, $config);

    if ($method === 'GET') {
        if ($action !== 'me') {
            auth_out(400, ['ok' => false, 'error' => 'bad_request']);
        }
        $user = auth_current_user($pdo);
        auth_out(200, ['ok' => true, 'user' => $user ? ['name' => $user['name']] : null, 'clientId' => $clientId]);
    }

    if ($method !== 'POST') {
        auth_out(405, ['ok' => false, 'error' => 'method']);
    }
    /* Un navigateur ne peut envoyer ce type de contenu depuis un autre site sans autorisation : protège contre les requêtes forgées. */
    if (stripos((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== 0) {
        auth_out(415, ['ok' => false, 'error' => 'content_type']);
    }
    $in = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($in)) {
        auth_out(400, ['ok' => false, 'error' => 'bad_request']);
    }

    if ($action === 'google') {
        if ($clientId === '') {
            auth_out(503, ['ok' => false, 'error' => 'not_configured']);
        }
        $credential = (string) ($in['credential'] ?? '');
        if ($credential === '' || strlen($credential) > 4096) {
            auth_out(400, ['ok' => false, 'error' => 'bad_credential']);
        }
        $payload = auth_verify_google($credential, $clientId);
        if ($payload === null) {
            auth_out(401, ['ok' => false, 'error' => 'invalid_token']);
        }
        $sub = $payload['sub'];
        $now = gmdate('Y-m-d H:i:s');

        $st = $pdo->prepare('SELECT id, name FROM users WHERE google_sub = ?');
        $st->execute([$sub]);
        $row = $st->fetch();
        if ($row) {
            $uid = (int) $row['id'];
            $name = (string) $row['name'];
            $pdo->prepare('UPDATE users SET last_login = ? WHERE id = ?')->execute([$now, $uid]);
        } else {
            $name = auth_clean_name((string) ($payload['given_name'] ?? $payload['name'] ?? ''));
            if (strlen($name) < 2) {
                $name = 'Joueur';
            }
            $pdo->prepare('INSERT INTO users (google_sub, name, created_at, last_login) VALUES (?, ?, ?, ?)')->execute([$sub, $name, $now, $now]);
            $uid = (int) $pdo->lastInsertId();
        }

        /* On rattache à ce compte les temps déjà joués sur cet appareil avant la connexion. */
        $pid = (string) ($in['pid'] ?? '');
        if (preg_match('/^[A-Za-z0-9_-]{8,40}$/', $pid) && !preg_match('/^u\d+$/', $pid)) {
            try {
                $pdo->prepare('UPDATE attempts SET pid = ? WHERE pid = ?')->execute(['u' . $uid, $pid]);
            } catch (Throwable $e) {
                /* la table des temps n'existe pas encore : rien à rattacher */
            }
        }

        $token = bin2hex(random_bytes(32));
        $expires = time() + 30 * 86400;
        $pdo->prepare('INSERT INTO sessions (token_hash, user_id, expires_at, created_at) VALUES (?, ?, ?, ?)')
            ->execute([hash('sha256', $token), $uid, gmdate('Y-m-d H:i:s', $expires), $now]);
        /* nettoyage des sessions expirées */
        $pdo->prepare('DELETE FROM sessions WHERE expires_at < ?')->execute([$now]);
        auth_set_cookie($token, $expires);
        auth_out(200, ['ok' => true, 'user' => ['name' => $name]]);
    }

    $user = auth_current_user($pdo);

    if ($action === 'logout') {
        $token = $_COOKIE[AUTH_COOKIE] ?? '';
        if (is_string($token) && preg_match('/^[a-f0-9]{64}$/', $token)) {
            $pdo->prepare('DELETE FROM sessions WHERE token_hash = ?')->execute([hash('sha256', $token)]);
        }
        auth_set_cookie('', time() - 3600);
        auth_out(200, ['ok' => true, 'user' => null]);
    }

    if ($user === null) {
        auth_out(401, ['ok' => false, 'error' => 'not_logged_in']);
    }

    if ($action === 'profile') {
        $name = auth_clean_name((string) ($in['name'] ?? ''));
        if (strlen($name) < 2) {
            auth_out(400, ['ok' => false, 'error' => 'bad_name']);
        }
        $pdo->prepare('UPDATE users SET name = ? WHERE id = ?')->execute([$name, $user['id']]);
        auth_out(200, ['ok' => true, 'user' => ['name' => $name]]);
    }

    if ($action === 'delete') {
        try {
            $pdo->prepare('DELETE FROM attempts WHERE pid = ?')->execute(['u' . $user['id']]);
        } catch (Throwable $e) {
            /* pas de table des temps : rien à supprimer */
        }
        $pdo->prepare('DELETE FROM sessions WHERE user_id = ?')->execute([$user['id']]);
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$user['id']]);
        auth_set_cookie('', time() - 3600);
        auth_out(200, ['ok' => true, 'user' => null]);
    }

    auth_out(400, ['ok' => false, 'error' => 'bad_request']);
} catch (Throwable $e) {
    error_log('morsify auth: ' . $e->getMessage());
    auth_out(500, ['ok' => false, 'error' => 'server']);
}
