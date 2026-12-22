<?php
declare(strict_types=1);

/*
 * The demo: visitors are logged in as an example member and see the real site, but every
 * database query goes to separate "demo_" tables full of example data. Real members,
 * listings and messages can never appear, because demo queries never touch the real tables.
 *
 * Nothing in the demo can be changed: form submissions are refused, and each demo page
 * runs inside a database transaction that is always rolled back, so even automatic
 * changes (like marking messages read) disappear. "Exit demo" returns to the real site.
 */

const DEMO_PREFIX = 'demo_';
const DEMO_SEED_VERSION = '19';      // bump to rebuild the demo data (12: the Booknook's books, loans and reading circle; 13-14: their covers; 15: Alex co-owns the reading circle; 16-17: Alex's ginger cat, Marmalade; 18: two years of history for the impact page, and the café takes drop-offs; 19: café opening hours, measurements on the jeans and binder)
const DEMO_RESEED_HOURS = 24;       // refresh daily so dates ("listed 3 hours ago") stay realistic

/** Pages that still accept form submissions in the demo (they don't change anything that lasts). */
const DEMO_ALLOWED_POSTS = ['demo', 'messages-poll', 'logout', 'announcement-dismiss', 'place-search', 'accessibility', 'session-ping', 'search-suggest', 'recently-viewed', 'unread-count', 'preference', 'typing', 'gif-search']; // GIF searches only read; logging out simply leaves the demo; dismissing only sets a cookie

/**
 * Settings the demo borrows from the real site rather than its own demo_settings: with a GIPHY key
 * saved, the demo's GIF button works too (searches still go through this server). Demo visitors are
 * never admins, so the key is never shown to them.
 */
const DEMO_SITE_SETTINGS = ['giphy_api_key', 'gif_rating', 'feature_gifs'];

/** The demo's settings, with DEMO_SITE_SETTINGS taken from the real site (used by setting()). */
function demo_with_site_settings(array $settings): array
{
    $pdo = db();
    if (!$pdo instanceof DemoPDO) {
        return $settings;
    }
    try {
        $site = $pdo->siteSettings(DEMO_SITE_SETTINGS);
    } catch (Throwable) {
        return $settings;
    }
    foreach (DEMO_SITE_SETTINGS as $name) {
        unset($settings[$name]);
        if (isset($site[$name])) {
            $settings[$name] = $site[$name];
        }
    }
    return $settings;
}

function demo_active(): bool
{
    return !empty($_SESSION['demo']);
}

/** The real table names, read from schema.sql (so new tables are covered automatically). */
function demo_table_names(): array
{
    static $tables = null;
    if ($tables === null) {
        preg_match_all('/CREATE TABLE IF NOT EXISTS\s+`?(\w+)`?/i', (string) file_get_contents(dirname(__DIR__, 2) . '/database/schema.sql'), $m);
        $tables = array_values(array_unique($m[1]));
        usort($tables, fn ($a, $b) => strlen($b) <=> strlen($a)); // longest first for the regex
    }
    return $tables;
}

/**
 * Rewrites SQL to use the demo tables: "FROM users" becomes "FROM demo_users". Names inside
 * longer words (listing_id, listings_user_fk) are left alone. Foreign key names must be unique
 * across the database, so they get the prefix too.
 */
function demo_sql(string $sql): string
{
    static $pattern = null;
    $pattern ??= '/(?<![\w.$])(' . implode('|', array_map('preg_quote', demo_table_names())) . ')(?!\w)/';
    $sql = (string) preg_replace($pattern, DEMO_PREFIX . '$1', $sql);
    return (string) preg_replace('/\bCONSTRAINT\s+(?!' . DEMO_PREFIX . ')(\w+)/i', 'CONSTRAINT ' . DEMO_PREFIX . '$1', $sql);
}

/**
 * A PDO connection that sends every query to the demo tables, and keeps all changes inside
 * one transaction that is rolled back at the end of the page. Code that starts its own
 * transactions gets savepoints inside it instead.
 */
class DemoPDO extends PDO
{
    private bool $outer = false;
    private int $depth = 0;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(demo_sql($query), $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        return $fetchMode === null
            ? parent::query(demo_sql($query))
            : parent::query(demo_sql($query), $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        return parent::exec(demo_sql($statement));
    }

    /** Some of the real site's settings (not the demo's), read without the demo_ rewrite. */
    public function siteSettings(array $names): array
    {
        $stmt = parent::prepare('SELECT name, value FROM settings WHERE name IN (' . implode(', ', array_fill(0, count($names), '?')) . ')');
        $stmt->execute(array_values($names));
        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** Starts the transaction that will be thrown away when the page ends. */
    public function beginThrowawayTransaction(): void
    {
        if (!$this->outer) {
            parent::beginTransaction();
            $this->outer = true;
            register_shutdown_function(function (): void {
                if ($this->outer) {
                    try {
                        parent::rollBack();
                    } catch (Throwable) {
                    }
                    $this->outer = false;
                }
            });
        }
    }

    public function beginTransaction(): bool
    {
        if (!$this->outer) {
            return parent::beginTransaction();
        }
        $this->depth++;
        parent::exec('SAVEPOINT demo_sp' . $this->depth);
        return true;
    }

    public function commit(): bool
    {
        if (!$this->outer) {
            return parent::commit();
        }
        if ($this->depth > 0) {
            parent::exec('RELEASE SAVEPOINT demo_sp' . $this->depth);
            $this->depth--;
        }
        return true; // the outer transaction is still rolled back at the end
    }

    public function rollBack(): bool
    {
        if (!$this->outer) {
            return parent::rollBack();
        }
        if ($this->depth > 0) {
            parent::exec('ROLLBACK TO SAVEPOINT demo_sp' . $this->depth);
            $this->depth--;
        }
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->outer ? $this->depth > 0 : parent::inTransaction();
    }
}

/**
 * Makes sure the demo tables exist and hold fresh example data. Rebuilt when the seed version
 * changes or once a day. Runs before the throwaway transaction starts.
 */
function demo_ensure_seeded(DemoPDO $pdo): void
{
    try {
        $seeded = $pdo->query("SELECT value FROM settings WHERE name = 'demo_seeded'")->fetchColumn();
    } catch (Throwable) {
        $seeded = false;
    }
    [$version, $at] = array_pad(explode('|', (string) $seeded), 2, '0');
    if ($version === DEMO_SEED_VERSION && (int) $at > time() - DEMO_RESEED_HOURS * 3600) {
        return;
    }
    if ((int) $pdo->query("SELECT GET_LOCK('euphoria-demo-seed', 10)")->fetchColumn() !== 1) {
        return;
    }
    try {
        // A rebuild may fetch the books' covers from Open Library (a few seconds at most).
        @ignore_user_abort(true);
        @set_time_limit(120);
        require_once __DIR__ . '/demo_seed.php';
        // GIFs fetched for the last demo (stored as uploads); removed once the new demo is in place.
        try {
            $oldUploads = $pdo->query('SELECT file FROM message_photos')->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable) {
            $oldUploads = [];
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (demo_table_names() as $table) {
            $pdo->exec("DELETE FROM {$table}"); // rewritten to the demo_ table
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        foreach (demo_table_names() as $table) {
            try {
                $pdo->exec("ALTER TABLE {$table} AUTO_INCREMENT = 1");
            } catch (Throwable) {
                // tables without an auto-increment column
            }
        }
        demo_seed($pdo);
        $pdo->prepare('INSERT INTO settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)')
            ->execute(['demo_seeded', DEMO_SEED_VERSION . '|' . time()]);
        setting(''); // the demo's settings were just rebuilt
        foreach ($oldUploads as $file) {
            delete_photo((string) $file); // only ever uploaded names, never the demo's own images
        }
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('euphoria-demo-seed')");
    }
}

/**
 * GIFs for the demo's conversations: [key => [file, description]]. With a GIPHY key (borrowed from
 * the real site, see DEMO_SITE_SETTINGS) it fetches real ones, stored like any GIF a member sends;
 * otherwise, or if GIPHY can't be reached, the demo's own (images/demo/demo-gif-*.gif).
 */
function demo_gifs(): array
{
    $gifs = [
        'party' => ['demo-gif-confetti.gif', 'GIF: confetti falling', 'yay celebrate'],
        'hearts' => ['demo-gif-hearts.gif', 'GIF: a pink heart beating', 'love heart'],
    ];
    if (function_exists('gifs_ready') && gifs_ready()) {
        foreach ($gifs as $key => [, , $search]) {
            try {
                $found = gif_search($search)[0] ?? null;
                if ($found !== null) {
                    $gifs[$key] = [store_gif_photo($found['id']), 'GIF' . ($found['title'] !== '' ? ': ' . $found['title'] : ''), $search];
                }
            } catch (Throwable) {
                // keep the demo's own
            }
        }
    }
    return array_map(static fn (array $gif): array => [$gif[0], $gif[1]], $gifs);
}

/**
 * The demo books' real covers, from Open Library by ISBN, stored like uploads: [ISBN => stored file].
 * Kept between rebuilds (a list of ISBN => file in the uploads folder), so each is fetched once. The
 * missing ones are fetched all at once, within a few seconds, so a rebuild never hangs the page;
 * any not fetched in time (or with no cover) show their spine colour, and are tried at the next rebuild.
 */
function demo_book_covers(array $isbns): array
{
    $dir = (string) config('upload_dir');
    $path = $dir . '/.demo-covers.json';
    $cache = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];
    $cache = is_array($cache) ? $cache : [];
    $covers = [];
    $missing = [];
    foreach (array_unique($isbns) as $isbn) {
        $file = $cache[$isbn] ?? null;
        if (is_string($file) && preg_match('/^[A-Za-z0-9._-]+$/', $file) && is_file($dir . '/' . $file)) {
            $covers[$isbn] = $file;
        } elseif (isbn_valid((string) $isbn)) {
            $missing[] = (string) $isbn;
        }
    }
    if ($missing) {
        // The editions first (they say which cover), then the covers themselves.
        $editionUrls = [];
        foreach ($missing as $isbn) {
            $editionUrls[$isbn] = OPEN_LIBRARY_ISBN_API . $isbn . '.json';
        }
        $editions = book_http_get_many(array_values($editionUrls), 256 * 1024, 6);
        $coverUrls = [];
        foreach ($editionUrls as $isbn => $url) {
            $edition = json_decode((string) ($editions[$url] ?? ''), true);
            $coverId = is_array($edition) && is_array($edition['covers'] ?? null) ? (int) ($edition['covers'][0] ?? 0) : 0;
            if ($coverId > 0) {
                $coverUrls[$isbn] = 'https://covers.openlibrary.org/b/id/' . $coverId . '-L.jpg';
            }
        }
        $images = book_http_get_many(array_values($coverUrls), 4 * 1024 * 1024, 8);
        foreach ($coverUrls as $isbn => $url) {
            $stored = book_store_cover_bytes($images[$url] ?? null);
            if ($stored !== null) {
                $covers[$isbn] = $cache[$isbn] = $stored;
            }
        }
        @file_put_contents($path, json_encode($cache), LOCK_EX);
    }
    return $covers;
}

/**
 * In the demo, refuse form submissions (except the few that change nothing lasting) with a
 * friendly message. JSON endpoints get a JSON answer.
 */
function demo_refuse_changes(): void
{
    if (!demo_active() || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return;
    }
    $page = basename($_SERVER['SCRIPT_NAME'] ?? '', '.php');
    if (in_array($page, DEMO_ALLOWED_POSTS, true)) {
        return;
    }
    $message = 'This is a demo, so nothing can be changed. Join for real to do this.';
    $wantsJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') || ($_POST['ajax'] ?? '') === '1';
    if ($wantsJson) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => $message]);
        exit;
    }
    flash('info', $message);
    $back = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    $host = strtolower((string) parse_url($back, PHP_URL_HOST));
    $ourHost = strtolower(explode(':', (string) ($_SERVER['HTTP_HOST'] ?? ''))[0]);
    redirect($back !== '' && $host !== '' && $host === $ourHost ? $back : './');
}
