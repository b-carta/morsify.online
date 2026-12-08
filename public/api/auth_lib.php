<?php
/*
 * Morsify : fonctions communes pour les comptes (session par cookie).
 * Utilisé par auth.php (connexion / déconnexion) et daily.php (pour relier un temps au compte connecté).
 */
declare(strict_types=1);

const AUTH_COOKIE = 'morsify_session';

function auth_connect(array $c): PDO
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

function auth_create_tables(PDO $pdo, array $c): void
{
    if (($c['driver'] ?? 'mysql') === 'sqlite') {
        $pdo->exec('CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            google_sub TEXT NOT NULL UNIQUE,
            name TEXT NOT NULL,
            created_at TEXT NOT NULL,
            last_login TEXT NOT NULL
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS sessions (
            token_hash TEXT PRIMARY KEY,
            user_id INTEGER NOT NULL,
            expires_at TEXT NOT NULL,
            created_at TEXT NOT NULL
        )');
        return;
    }
    $pdo->exec('CREATE TABLE IF NOT EXISTS users (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        google_sub VARCHAR(64) NOT NULL,
        name VARCHAR(40) NOT NULL,
        created_at DATETIME NOT NULL,
        last_login DATETIME NOT NULL,
        UNIQUE KEY uq_google_sub (google_sub)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $pdo->exec('CREATE TABLE IF NOT EXISTS sessions (
        token_hash CHAR(64) NOT NULL PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        expires_at DATETIME NOT NULL,
        created_at DATETIME NOT NULL,
        INDEX idx_sessions_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
}

/* Renvoie l'utilisateur connecté (['id' => …, 'name' => …]) ou null. Ne plante jamais : en cas de doute, on est « déconnecté ». */
function auth_current_user(PDO $pdo): ?array
{
    $token = $_COOKIE[AUTH_COOKIE] ?? '';
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    try {
        $st = $pdo->prepare(
            'SELECT u.id AS id, u.name AS name FROM sessions s JOIN users u ON u.id = s.user_id
             WHERE s.token_hash = ? AND s.expires_at > ?'
        );
        $st->execute([hash('sha256', $token), gmdate('Y-m-d H:i:s')]);
        $row = $st->fetch();
        return $row ? ['id' => (int) $row['id'], 'name' => (string) $row['name']] : null;
    } catch (Throwable $e) {
        return null;
    }
}
