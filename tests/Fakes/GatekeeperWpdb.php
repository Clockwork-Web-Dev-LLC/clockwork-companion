<?php

namespace ClockworkCompanion\Tests\Fakes;

/**
 * In-memory stand-in for the Gatekeeper lockout table(s).
 *
 * prepare() remembers the template and arguments behind every prepared
 * string, and query()/get_*() dispatch on the template, emulating the MySQL
 * semantics Store and Schema rely on: INSERT ... ON DUPLICATE KEY UPDATE with
 * LAST_INSERT_ID(expr), rows_affected/insert_id, left-to-right SET clauses,
 * INSERT IGNORE on the unique ip key. Anything else is delegated to the
 * shared \wpdb stub from tests/bootstrap.php. (Wrapped rather than extended:
 * a failed query has to be able to return false.)
 */
class GatekeeperWpdb
{
    public string $prefix = 'wp_';

    public string $options = 'wp_options';

    public string $sitemeta = 'wp_sitemeta';

    public string $last_error = '';

    /** @var list<string> */
    public array $queries = [];

    private \wpdb $inner;

    public function __construct()
    {
        $this->inner = new \wpdb();
    }

    /** @param array<int, mixed> $arguments */
    public function __call(string $name, array $arguments): mixed
    {
        return $this->inner->{$name}(...$arguments);
    }

    public function esc_like(string $text): string
    {
        return addcslashes($text, '_%\\');
    }

    public string $base_prefix = 'wp_';

    public int $rows_affected = 0;

    public int $insert_id = 0;

    /** @var array<string, array<string, array<string, mixed>>> table => ip => row */
    public array $lockoutTables = ['wp_clockwork_lockouts' => []];

    /** @var array<string, list<array<string, mixed>>> table => list of log rows */
    public array $logTables = ['wp_clockwork_lockout_log' => []];

    /** Simulate a database without LAST_INSERT_ID(expr) support. */
    public bool $rejectLastInsertId = false;

    /** @var array<string, array{0: string, 1: array<int, mixed>}> */
    private array $prepared = [];

    private int $nextId = 1;

    private int $nextLogId = 1;

    public function get_blog_prefix(?int $blogId = null): string
    {
        return ($blogId === null || $blogId === 1) ? $this->base_prefix : $this->base_prefix . $blogId . '_';
    }

    /** @return array<string, array<string, mixed>> */
    public function rows(string $table = 'wp_clockwork_lockouts'): array
    {
        return $this->lockoutTables[$table] ?? [];
    }

    /** @return list<array<string, mixed>> */
    public function logRows(string $table = 'wp_clockwork_lockout_log'): array
    {
        return $this->logTables[$table] ?? [];
    }

    public function insert(string $table, array $data, array|string $format = []): int|false
    {
        if (! str_ends_with($table, 'clockwork_lockout_log')) {
            return $this->inner->insert($table, $data, $format);
        }
        $this->logTables[$table] ??= [];
        $row = array_merge(['id' => $this->nextLogId++], $data);
        $this->logTables[$table][] = $row;
        $this->insert_id = (int) $row['id'];
        $this->rows_affected = 1;

        return 1;
    }

    public function prepare(string $query, mixed ...$args): string
    {
        $sql = $this->inner->prepare($query, ...$args);
        $this->prepared[$sql] = [$query, $args];

        return $sql;
    }

    public function query(string $query): int|false
    {
        $this->queries[] = $query;
        [$template, $args] = $this->prepared[$query] ?? [$query, []];

        if (preg_match('/^DROP TABLE IF EXISTS `([^`]+)`/', $query, $m)) {
            unset($this->lockoutTables[$m[1]], $this->logTables[$m[1]]);

            return 1;
        }

        $logTable = $this->logTableIn($template);
        if ($logTable !== null) {
            return $this->queryLog($logTable, $template, $args);
        }

        $table = $this->tableIn($template);
        if ($table === null) {
            return (int) $this->inner->query($query);
        }

        $rows = &$this->lockoutTables[$table];
        $rows ??= [];

        if (str_contains($template, 'ON DUPLICATE KEY UPDATE')) {
            if ($this->rejectLastInsertId && str_contains($template, 'LAST_INSERT_ID')) {
                return false;
            }
            [$ip, $start, $created, $updated, $cutoffA, $cutoffB, $nowB, $nowC] = $args;
            if (! isset($rows[$ip])) {
                $rows[$ip] = [
                    'id' => $this->nextId++, 'ip' => $ip, 'unlock_at' => null, 'consecutive_lockouts' => 0,
                    'attempts' => 1, 'attempts_window_start' => $start, 'created_at' => $created, 'updated_at' => $updated,
                ];
                $this->rows_affected = 1;
                $this->insert_id = $rows[$ip]['id'];

                return 1;
            }
            $row = &$rows[$ip];
            $inWindow = $row['attempts_window_start'] !== null && $row['attempts_window_start'] > $cutoffA;
            $row['attempts'] = $inWindow ? $row['attempts'] + 1 : 1;
            $inWindowB = $row['attempts_window_start'] !== null && $row['attempts_window_start'] > $cutoffB;
            $row['attempts_window_start'] = $inWindowB ? $row['attempts_window_start'] : $nowB;
            $row['updated_at'] = $nowC;
            $this->rows_affected = 2;
            $this->insert_id = str_contains($template, 'LAST_INSERT_ID') ? $row['attempts'] : 0;

            return 2;
        }

        if (str_contains($template, 'SET attempts = attempts - 1')) {
            [$ip] = $args;
            if (isset($rows[$ip]) && $rows[$ip]['attempts'] > 0) {
                $rows[$ip]['attempts']--;

                return $this->rows_affected = 1;
            }

            return $this->rows_affected = 0;
        }

        if (str_contains($template, 'consecutive_lockouts = IF(')) {
            [$decayCutoff, $extendedAt, $extendedUntil, $normalUntil, $now, $ip, $nowB] = $args;
            if (! isset($rows[$ip]) || ($rows[$ip]['unlock_at'] !== null && $rows[$ip]['unlock_at'] > $nowB)) {
                return $this->rows_affected = 0;
            }
            $row = &$rows[$ip];
            $keep = $row['unlock_at'] !== null && $row['unlock_at'] > $decayCutoff;
            $row['consecutive_lockouts'] = ($keep ? (int) $row['consecutive_lockouts'] : 0) + 1;
            $row['unlock_at'] = $row['consecutive_lockouts'] >= (int) $extendedAt ? $extendedUntil : $normalUntil;
            $row['attempts'] = 0;
            $row['updated_at'] = $now;

            return $this->rows_affected = 1;
        }

        if (str_starts_with(ltrim($template), 'INSERT IGNORE INTO') && str_contains($template, 'SELECT ip, unlock_at')) {
            [$now] = $args;
            $source = $this->tableIn(substr($template, strpos($template, 'SELECT')));
            $copied = 0;
            foreach ($this->lockoutTables[$source] ?? [] as $ip => $row) {
                if ($row['unlock_at'] !== null && $row['unlock_at'] > $now && ! isset($rows[$ip])) {
                    $rows[$ip] = array_merge($row, ['id' => $this->nextId++, 'attempts' => 0, 'attempts_window_start' => null]);
                    $copied++;
                }
            }

            return $this->rows_affected = $copied;
        }

        if (str_starts_with(ltrim($template), 'INSERT IGNORE INTO')) {
            [$ip, $unlockAt, $created, $updated] = $args;
            if (isset($rows[$ip])) {
                return $this->rows_affected = 0;
            }
            $rows[$ip] = [
                'id' => $this->nextId++, 'ip' => $ip, 'unlock_at' => $unlockAt, 'consecutive_lockouts' => 1,
                'attempts' => 0, 'attempts_window_start' => null, 'created_at' => $created, 'updated_at' => $updated,
            ];

            return $this->rows_affected = 1;
        }

        if (str_starts_with(ltrim($template), 'DELETE FROM')) {
            [$now, $cutoff] = $args;
            $before = count($rows);
            $rows = array_filter($rows, fn (array $r): bool => ! (($r['unlock_at'] === null || $r['unlock_at'] < $now) && $r['updated_at'] < $cutoff));

            return $this->rows_affected = $before - count($rows);
        }

        if (str_starts_with(ltrim($template), 'TRUNCATE TABLE')) {
            $rows = [];

            return 1;
        }

        throw new \LogicException('GatekeeperWpdb does not emulate: ' . $template);
    }

    public function get_var(?string $query = null, int $x = 0, int $y = 0): mixed
    {
        [$template, $args] = $this->prepared[(string) $query] ?? [(string) $query, []];

        if (str_starts_with($template, 'SHOW TABLES LIKE')) {
            $name = stripslashes((string) $args[0]);

            return isset($this->lockoutTables[$name]) ? $name : null;
        }

        $logTable = $this->logTableIn($template);
        if ($logTable !== null) {
            $rows = $this->filterLogRows($this->logTables[$logTable] ?? [], $template, $args);

            return count($rows);
        }

        $table = $this->tableIn($template);
        if ($table === null) {
            return $this->inner->get_var($query, $x, $y);
        }

        $row = $this->lockoutTables[$table][$args[0] ?? ''] ?? null;
        if ($row === null) {
            return null;
        }
        if (str_contains($template, 'SELECT attempts')) {
            return $row['attempts'];
        }
        if (str_contains($template, 'SELECT unlock_at')) {
            return $row['unlock_at'];
        }

        throw new \LogicException('GatekeeperWpdb does not emulate: ' . $template);
    }

    public function get_row(?string $query = null, string $output = 'ARRAY_A', int $y = 0): mixed
    {
        [$template, $args] = $this->prepared[(string) $query] ?? [(string) $query, []];
        $logTable = $this->logTableIn($template);
        if ($logTable !== null && str_contains($template, 'blocked_retries_24h')) {
            [$cut24h, $cut7d, $cut30d] = $args;
            $l24 = $l7 = $l30 = $retries24 = 0;
            foreach ($this->logTables[$logTable] ?? [] as $r) {
                $ts = (string) ($r['locked_at'] ?? '');
                if ($ts >= $cut24h) {
                    $l24++;
                    $retries24 += (int) ($r['blocked_attempts'] ?? 0);
                }
                if ($ts >= $cut7d) {
                    $l7++;
                }
                if ($ts >= $cut30d) {
                    $l30++;
                }
            }

            return [
                'last_24h' => $l24,
                'last_7d' => $l7,
                'last_30d' => $l30,
                'blocked_retries_24h' => $retries24,
            ];
        }

        $table = $this->tableIn($template);
        if ($table === null) {
            return $this->inner->get_row($query, $output, $y);
        }

        if (str_contains($template, 'SELECT unlock_at, consecutive_lockouts')) {
            $row = $this->lockoutTables[$table][$args[0] ?? ''] ?? null;
            if ($row === null) {
                return null;
            }

            return [
                'unlock_at' => $row['unlock_at'],
                'consecutive_lockouts' => $row['consecutive_lockouts'],
            ];
        }

        [$ip, $now] = $args;
        $row = $this->lockoutTables[$table][$ip] ?? null;
        if ($row === null || $row['unlock_at'] === null || $row['unlock_at'] <= $now) {
            return null;
        }

        return ['ip' => $row['ip'], 'unlock_at' => $row['unlock_at']];
    }

    public function get_results(?string $query = null, string $output = 'ARRAY_A'): array
    {
        [$template, $args] = $this->prepared[(string) $query] ?? [(string) $query, []];
        $logTable = $this->logTableIn($template);
        if ($logTable !== null) {
            $rows = $this->filterLogRows($this->logTables[$logTable] ?? [], $template, $args);
            usort($rows, static function (array $a, array $b): int {
                $cmp = strcmp((string) ($b['locked_at'] ?? ''), (string) ($a['locked_at'] ?? ''));

                return $cmp !== 0 ? $cmp : ((int) ($b['id'] ?? 0) <=> (int) ($a['id'] ?? 0));
            });
            $argCount = count($args);
            $limit = $argCount >= 2 ? (int) $args[$argCount - 2] : 25;
            $offset = $argCount >= 2 ? (int) $args[$argCount - 1] : 0;

            return array_slice($rows, $offset, $limit);
        }

        $table = $this->tableIn($template);
        if ($table === null) {
            return $this->inner->get_results($query, $output);
        }

        [$now] = $args;

        return array_values(array_map(
            fn (array $r): array => ['ip' => $r['ip'], 'unlock_at' => $r['unlock_at']],
            array_filter($this->lockoutTables[$table], fn (array $r): bool => $r['unlock_at'] !== null && $r['unlock_at'] > $now)
        ));
    }

    public function get_col(?string $query = null, int $x = 0): array
    {
        $table = $this->tableIn((string) $query);
        if ($table === null) {
            return $this->inner->get_col($query, $x);
        }

        return array_keys($this->lockoutTables[$table]);
    }

    public function delete(string $table, array $where, array|string $where_format = []): int|false
    {
        if (! isset($this->lockoutTables[$table])) {
            return $this->inner->delete($table, $where, $where_format);
        }
        $ip = (string) ($where['ip'] ?? '');
        $existed = isset($this->lockoutTables[$table][$ip]);
        unset($this->lockoutTables[$table][$ip]);

        return $existed ? 1 : 0;
    }

    public function get_charset_collate(): string
    {
        return '';
    }

    public function suppress_errors(bool $suppress = true): bool
    {
        return true;
    }

    /** Name of the lockout log table a statement targets, or null. */
    private function logTableIn(string $sql): ?string
    {
        if (preg_match('/`([a-z0-9_]*clockwork_lockout_log)`/i', $sql, $m)) {
            $this->logTables[$m[1]] ??= [];

            return $m[1];
        }

        return null;
    }

    /**
     * @param  array<int, mixed>  $args
     */
    private function queryLog(string $table, string $template, array $args): int
    {
        $rows = &$this->logTables[$table];
        $rows ??= [];

        if (str_contains($template, 'SET blocked_attempts = blocked_attempts + 1')) {
            [$nowA, $bucket, $nowB] = $args;
            $targetIdx = null;
            foreach ($rows as $idx => $r) {
                if (($r['bucket'] ?? '') === $bucket && ($r['unlock_at'] ?? '') > $nowB) {
                    if ($targetIdx === null || (int) $r['id'] > (int) $rows[$targetIdx]['id']) {
                        $targetIdx = $idx;
                    }
                }
            }
            if ($targetIdx !== null) {
                $rows[$targetIdx]['blocked_attempts'] = (int) ($rows[$targetIdx]['blocked_attempts'] ?? 0) + 1;
                $rows[$targetIdx]['last_blocked_at'] = $nowA;

                return $this->rows_affected = 1;
            }

            return $this->rows_affected = 0;
        }

        if (str_starts_with(ltrim($template), 'TRUNCATE TABLE')) {
            $rows = [];

            return 1;
        }

        if (str_starts_with(ltrim($template), 'DELETE FROM') && str_contains($template, 'WHERE locked_at < %s')) {
            [$cutoff] = $args;
            $before = count($rows);
            $rows = array_values(array_filter($rows, static fn (array $r): bool => (string) ($r['locked_at'] ?? '') >= (string) $cutoff));

            return $this->rows_affected = $before - count($rows);
        }

        if (str_starts_with(ltrim($template), 'DELETE FROM') && str_contains($template, 'ORDER BY locked_at ASC, id ASC LIMIT %d')) {
            [$excess] = $args;
            $excess = max(0, (int) $excess);
            usort($rows, static function (array $a, array $b): int {
                $cmp = strcmp((string) ($a['locked_at'] ?? ''), (string) ($b['locked_at'] ?? ''));

                return $cmp !== 0 ? $cmp : ((int) ($a['id'] ?? 0) <=> (int) ($b['id'] ?? 0));
            });
            $removed = min($excess, count($rows));
            $rows = array_values(array_slice($rows, $removed));

            return $this->rows_affected = $removed;
        }

        throw new \LogicException('GatekeeperWpdb does not emulate log query: ' . $template);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<int, mixed>  $args
     * @return list<array<string, mixed>>
     */
    private function filterLogRows(array $rows, string $template, array $args): array
    {
        if (! str_contains($template, 'WHERE ip LIKE %s')) {
            return $rows;
        }

        $needle = strtolower(trim((string) ($args[0] ?? ''), '%'));
        $needle = stripslashes($needle);

        return array_values(array_filter($rows, static function (array $r) use ($needle): bool {
            return str_contains(strtolower((string) ($r['ip'] ?? '')), $needle)
                || str_contains(strtolower((string) ($r['username'] ?? '')), $needle)
                || str_contains(strtolower((string) ($r['gateway'] ?? '')), $needle);
        }));
    }

    /** Name of the lockout table a statement targets, or null. */
    private function tableIn(string $sql): ?string
    {
        if (preg_match('/`([a-z0-9_]*clockwork_lockouts)`/i', $sql, $m)) {
            $this->lockoutTables[$m[1]] ??= [];

            return $m[1];
        }

        return null;
    }
}
