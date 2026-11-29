<?php

namespace Sbpp\Tests;

/**
 * Renders the install/sql templates into the configured test DB and seeds
 * the same admin row docker/db-init does. Idempotent: install() drops and
 * recreates everything; reset() truncates between tests so each case
 * starts identical to a fresh `./sbpp.sh up`.
 */
class Fixture
{
    private static bool $installed = false;
    private static int $adminAid   = 0;

    /**
     * bcrypt hash of the seeded admin's password, `admin`, at cost 12
     * (PASSWORD_BCRYPT's default since PHP 8.4, so password_needs_rehash()
     * is false and a sign-in does not rewrite it). Precomputed because a
     * cost-12 hash takes 0.22 s (PHP 8.5.6, 29/11/2026) and the row is
     * seeded before every PHPUnit test, in every `#[RunInSeparateProcess]`
     * child and on every E2E reset (#115). Regenerate with
     * `php -r 'echo password_hash("admin", PASSWORD_BCRYPT);'`.
     */
    private const ADMIN_PASSWORD_HASH = '$2y$12$mm1PIatepE5AWCSuWDxTA.54hus8vCow75mk9.xMSde79SrvM3X0y';

    public static function install(): void
    {
        if (self::$installed) {
            return;
        }

        // Connect without a database so we can drop + recreate it.
        $dsn = sprintf('mysql:host=%s;port=%d;charset=%s', DB_HOST, DB_PORT, DB_CHARSET);
        try {
            $pdo = new \PDO($dsn, DB_USER, DB_PASS, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        } catch (\PDOException $e) {
            throw new \RuntimeException(
                "Cannot connect to test DB at {$dsn}: " . $e->getMessage()
                . "\nSet DB_HOST/DB_PORT/DB_USER/DB_PASS/DB_NAME env vars or run via ./sbpp.sh test."
            );
        }

        $pdo->exec(sprintf('DROP DATABASE IF EXISTS `%s`', DB_NAME));
        $pdo->exec(sprintf('CREATE DATABASE `%s` CHARACTER SET %s', DB_NAME, DB_CHARSET));
        $pdo->exec(sprintf('USE `%s`', DB_NAME));

        $struc = self::renderSql(ROOT . 'install/includes/sql/struc.sql');
        $data  = self::renderSql(ROOT . 'install/includes/sql/data.sql');

        self::executeBatch($pdo, $struc);
        self::executeBatch($pdo, $data);
        self::seedAdmin($pdo);

        // Wire the global PDO/Database wrapper the handlers rely on.
        $GLOBALS['PDO'] = new \Database(DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS, DB_PREFIX, DB_CHARSET);

        \Config::init($GLOBALS['PDO']);
        \Auth::init($GLOBALS['PDO']);
        \Log::init($GLOBALS['PDO'], new \CUserManager(null));

        \Api::bootstrap();
        self::$installed = true;
    }

    public static function reset(): void
    {
        self::install();
        self::truncateAndReseed();
    }

    /**
     * Truncate every table in the configured DB and re-seed defaults
     * + the admin row, WITHOUT going through install()'s DROP DATABASE +
     * CREATE DATABASE cycle.
     *
     * Used by the e2e DB shim (`web/tests/e2e/scripts/reset-e2e-db.php`),
     * which is invoked from a fresh PHP process per call. install()'s
     * static `$installed` flag is process-local, so calling reset()
     * from a fresh process (the shim does this every time) would try
     * to DROP+CREATE on every invocation and race with parallel
     * Playwright workers on the same DB. truncateOnly() opens a single
     * connection, truncates, re-seeds, and is safe to call multiple
     * times within one process.
     *
     * Caller responsibility: the schema must already exist (i.e.
     * Fixture::install() was run earlier — the e2e harness does this
     * once in `fixtures/global-setup.ts`).
     */
    public static function truncateOnly(): void
    {
        if (!isset($GLOBALS['PDO'])) {
            $GLOBALS['PDO'] = new \Database(DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS, DB_PREFIX, DB_CHARSET);
        }
        self::truncateAndReseed();
    }

    private static function truncateAndReseed(): void
    {
        $pdo = self::rawPdo();

        // Serialize truncate+reseed across parallel Playwright workers.
        // reset-e2e-db.php is invoked from a fresh PHP process per spec,
        // so two workers can race: A truncates, B truncates, A inserts,
        // B inserts -> 1062 Duplicate entry on the second insert. A MySQL
        // named lock makes the truncate->seed pair atomic across
        // processes (GET_LOCK is connection-scoped, so the lock is
        // released automatically when this PDO is destroyed even if we
        // throw mid-reseed). Lock name is DB-scoped so PHPUnit's
        // sourcebans_test and Playwright's sourcebans_e2e don't
        // needlessly serialize against each other.
        $lockName       = 'sbpp_truncate_' . DB_NAME;
        $lockNameQuoted = $pdo->quote($lockName);
        $acquired       = (int) $pdo->query(
            sprintf('SELECT GET_LOCK(%s, 30)', $lockNameQuoted)
        )->fetchColumn();
        if ($acquired !== 1) {
            throw new \RuntimeException(
                "Fixture::truncateAndReseed: could not acquire MySQL named "
                . "lock '$lockName' within 30s (another process is holding it)."
            );
        }

        try {
            $tables = $pdo->query(
                sprintf("SELECT table_name FROM information_schema.tables WHERE table_schema = '%s'", DB_NAME)
            )->fetchAll(\PDO::FETCH_COLUMN);

            // Browser sessions live in :prefix_login_tokens (#54). The
            // Playwright storage state is minted once per run and must
            // survive the per-spec reset, so that table is kept; tests
            // that count sessions clear it themselves.
            $keep = [DB_PREFIX . '_login_tokens'];

            // DELETE + AUTO_INCREMENT = 1 instead of TRUNCATE: same end
            // state (empty tables, ids restart at 1), but TRUNCATE is DDL
            // that recreates each tablespace, and reset() runs before
            // every test (#115). Measured on MariaDB 10.11 with a tmpfs
            // datadir (29/11/2026), per reset: TRUNCATE x27 65-125 ms,
            // DELETE + ALTER on all 18 auto-increment tables 20-41 ms,
            // DELETE + ALTER only where the counter moved (the code
            // below) 12 ms.
            // MySQL 8 caches information_schema AUTO_INCREMENT values;
            // the session setting turns that off there, MariaDB has no
            // such cache (and no such variable).
            try {
                $pdo->exec('SET SESSION information_schema_stats_expiry = 0');
            } catch (\PDOException) {
            }
            $movedCounters = $pdo->query(sprintf(
                "SELECT table_name FROM information_schema.tables
                 WHERE table_schema = '%s' AND auto_increment > 1",
                DB_NAME
            ))->fetchAll(\PDO::FETCH_COLUMN);

            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            foreach ($tables as $t) {
                if (in_array($t, $keep, true)) {
                    continue;
                }
                $pdo->exec("DELETE FROM `$t`");
                if (in_array($t, $movedCounters, true)) {
                    $pdo->exec("ALTER TABLE `$t` AUTO_INCREMENT = 1");
                }
            }
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

            // Re-seed the rows data.sql provides (settings, mods, ...) so
            // tests that read Config (auth.maxlife, config.enablesteamlogin,
            // ...) see the same defaults as a freshly-installed panel.
            $data = self::renderSql(ROOT . 'install/includes/sql/data.sql');
            self::executeBatch($pdo, $data);

            // And the admin row.
            self::seedAdmin($pdo);

            // Settings cache lives in Config's static array; re-read so
            // post-truncate tests see the re-seeded values.
            \Config::init($GLOBALS['PDO']);
        } finally {
            $pdo->exec(sprintf('DO RELEASE_LOCK(%s)', $lockNameQuoted));
        }
    }

    public static function rawPdo(): \PDO
    {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', DB_HOST, DB_PORT, DB_NAME, DB_CHARSET);
        return new \PDO($dsn, DB_USER, DB_PASS, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }

    public static function adminAid(): int { return self::$adminAid; }

    private static function renderSql(string $path): string
    {
        $sql = (string)@file_get_contents($path);
        if ($sql === '') {
            throw new \RuntimeException("Cannot read $path");
        }
        return strtr($sql, ['{prefix}' => DB_PREFIX, '{charset}' => DB_CHARSET]);
    }

    private static function executeBatch(\PDO $pdo, string $sql): void
    {
        // Naive splitter: SQL files in this repo are vanilla DDL with no
        // procedure bodies, so splitting on `;` followed by newline is safe.
        $stmts = preg_split('/;\s*\n/', $sql) ?: [];
        foreach ($stmts as $stmt) {
            // Strip any leading `-- …` line comments + blank lines. The
            // splitter groups a documentation block with the following
            // statement when no `;\n` separates them (e.g. the comment
            // above `:prefix_notes` in struc.sql). Without this strip,
            // `str_starts_with($stmt, '--')` below would skip the whole
            // chunk — table and all — and the e2e/PHPUnit DB would silently
            // be missing the table whose comment we wrote.
            $stmt = preg_replace('/^(?:\s*--[^\n]*\n)+/', '', $stmt) ?? $stmt;
            $stmt = trim($stmt);
            if ($stmt === '' || str_starts_with($stmt, '--') || str_starts_with($stmt, '/*')) continue;
            $pdo->exec($stmt);
        }
    }

    private static function seedAdmin(\PDO $pdo): void
    {
        $hash = self::ADMIN_PASSWORD_HASH;
        $stmt = $pdo->prepare(sprintf(
            'INSERT INTO `%s_admins` (user, authid, password, gid, email, validate, extraflags, immunity)
             VALUES (?, ?, ?, -1, ?, NULL, ?, 100)', DB_PREFIX
        ));
        $stmt->execute(['admin', 'STEAM_0:0:0', $hash, 'admin@example.test', 16777216]);
        self::$adminAid = (int)$pdo->lastInsertId();
    }
}
