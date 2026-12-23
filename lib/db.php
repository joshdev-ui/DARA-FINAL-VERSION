<?php
// Opens a connection to PostgreSQL.
function db_connect(): PDO
{
    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', DB_HOST, DB_PORT, DB_NAME);
    if (defined('DB_SSLMODE') && DB_SSLMODE !== '') {
        $dsn .= ';sslmode=' . DB_SSLMODE;
    }
    return new PDO(
        $dsn,
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false, // values never become part of the SQL text
        ]
    );
}

// The single shared connection of a page.
function db(): PDO
{
    static $pdo = null;
    return $pdo ??= db_connect();
}
