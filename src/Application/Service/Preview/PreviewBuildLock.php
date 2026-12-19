<?php

declare(strict_types=1);

namespace Semitexa\Orm\Application\Service\Preview;

use Semitexa\Orm\Adapter\SqlDialect;
use Semitexa\Orm\OrmManager;

/**
 * One preview:database build at a time on a database, from the check before the reset to the
 * mark (review, orm#157). The build table names who builds, but a run that only paused could
 * resume after another took the database over and drop or reseed what that one had marked. The
 * lock is held by this process, not by a row: it outlives the ORM shutdowns between the build's
 * steps, and ends with the process, so a build that died frees it and the next run takes the
 * database over, while a live one keeps every other run out.
 *
 * A server database (MySQL): GET_LOCK on a session taken out of a manager of its own and held
 * until release(), which the build's steps never close. A file database (SQLite): an flock
 * beside the file.
 */
final class PreviewBuildLock
{
    private ?PinnedConnectionPool $pinned = null;

    /** @param resource|null $file */
    private function __construct(private ?OrmManager $holder, private ?\PDO $session, private $file, private string $database = '') {}

    /**
     * The lock, or null when another run holds it.
     *
     * @param \Closure(): OrmManager $connect a manager of its own for the database, used only to hold the lock
     * @phpstan-impure
     */
    public static function acquire(SqlDialect $dialect, string $database, \Closure $connect): ?self
    {
        if (!$dialect->usesConnectionPool()) { // one file handle, no server to hold a lock
            // Beside the file itself: a symlink or a relative path to the same database is one lock (review, orm#157).
            $real = realpath($database);
            $dir = $real === false ? realpath(dirname($database)) : false;
            $path = $real !== false ? $real : ($dir !== false ? $dir . '/' . basename($database) : $database);
            $file = @fopen($path . '.preview-build.lock', 'c');
            if ($file === false) {
                throw new \RuntimeException(sprintf('preview:database cannot open its build lock beside %s', $database));
            }
            if (!flock($file, LOCK_EX | LOCK_NB)) {
                fclose($file);

                return null;
            }

            return new self(null, null, $file);
        }
        $holder = $connect();
        // The session itself, kept out of the pool: a connection pushed back may be closed, and
        // its lock with it (as SchemaSyncLock holds its own).
        $session = $holder->getPool()->pop();
        // Idle while the build's steps run on other connections: a short wait_timeout would end the
        // session and free the lock under a live build (review, orm#157). A year, MySQL's maximum.
        $session->exec('SET SESSION wait_timeout = 31536000');
        // The build writes on this session: on the database it builds, whatever the lock's manager
        // was configured with.
        $session->exec('USE `' . str_replace('`', '``', $database) . '`');
        $statement = $session->prepare('SELECT GET_LOCK(:name, 0)');
        $statement->execute(['name' => self::lockName($database)]);
        $got = $statement->fetchColumn();
        if (!is_scalar($got) || (string) $got !== '1') {
            $holder->getPool()->push($session);
            $holder->shutdown();

            return null;
        }

        return new self($holder, $session, null, $database);
    }

    /**
     * Whether this run still holds the lock: asked before every step that writes, so a build whose
     * lock session was ended (KILL, a server restart) stops instead of writing beside the run
     * that took the database over (review, orm#157).
     *
     * @phpstan-impure
     */
    public function holds(): bool
    {
        if ($this->file !== null) {
            return is_resource($this->file);
        }
        if ($this->session === null) {
            return false;
        }
        try {
            $statement = $this->session->prepare('SELECT IS_USED_LOCK(:name) = CONNECTION_ID()');
            $statement->execute(['name' => self::lockName($this->database)]);
            $held = $statement->fetchColumn();

            return is_scalar($held) && (string) $held === '1';
        } catch (\PDOException) {
            return false; // the session is gone, and its lock with it
        }
    }

    /**
     * Where the build writes on a server database: the lock's own session, never replaced, so a
     * build whose lock session ended can write nothing more (review, orm#157). Null on a file
     * database, whose flock only its process's end lets go.
     */
    public function writePool(): ?PinnedConnectionPool
    {
        return $this->session !== null ? ($this->pinned ??= new PinnedConnectionPool($this->session)) : null;
    }

    /** A lock name is server-wide and at most 64 characters: the database's, hashed. */
    private static function lockName(string $database): string
    {
        return 'semitexa_preview_build_' . substr(hash('sha256', $database), 0, 32);
    }

    public function release(): void
    {
        // The session's end releases a GET_LOCK, as closing the handle releases an flock.
        if ($this->holder !== null && $this->session !== null) {
            $this->holder->getPool()->push($this->session);
        }
        $this->pinned?->close();
        $this->session = null;
        $this->holder?->shutdown();
        $this->holder = null;
        if (is_resource($this->file)) {
            flock($this->file, LOCK_UN);
            fclose($this->file);
        }
        $this->file = null;
    }
}
