<?php

namespace ClockworkCompanion\Tests\Fakes;

/**
 * In-memory stand-in for the wp_clockwork_abuse_counters table.
 *
 * prepare() remembers the template and arguments behind every prepared
 * string, and query()/get_*() dispatch on the template, emulating the MySQL
 * semantics Store relies on: INSERT ... ON DUPLICATE KEY UPDATE, a
 * conditional UPDATE guarded by "flagged_at IS NULL", and plain SELECT/DELETE.
 * Anything else is delegated to the shared \wpdb stub from tests/bootstrap.php.
 */
class AbuseDetectorWpdb
{
    public string $prefix = 'wp_';

    public string $last_error = '';

    private \wpdb $inner;

    /** @var array<int, array<string, mixed>> user_id => row */
    public array $rows = [];

    /** Rows written via $wpdb->insert() — ActionLog's writer uses this, not raw SQL. */
    public array $inserted = [];

    /** @var array<string, array{0: string, 1: array<int, mixed>}> */
    private array $prepared = [];

    public function __construct()
    {
        $this->inner = new \wpdb();
    }

    /** @param array<int, mixed> $arguments */
    public function __call(string $name, array $arguments): mixed
    {
        return $this->inner->{$name}(...$arguments);
    }

    public function prepare(string $query, mixed ...$args): string
    {
        $sql = $this->inner->prepare($query, ...$args);
        $this->prepared[$sql] = [$query, $args];

        return $sql;
    }

    private function isOurTable(string $sql): bool
    {
        return (bool) preg_match('/`([a-z0-9_]*clockwork_abuse_counters)`/i', $sql);
    }

    public function get_row(?string $query = null, string $output = 'ARRAY_A', int $y = 0): mixed
    {
        [$template, $args] = $this->prepared[(string) $query] ?? [(string) $query, []];
        if (! $this->isOurTable($template)) {
            return $this->inner->get_row($query, $output, $y);
        }

        [$userId] = $args;
        $row = $this->rows[(int) $userId] ?? null;

        if ($row === null) {
            return null;
        }

        return [
            'routes_seen' => $row['routes_seen'],
            'error_paths' => $row['error_paths'],
            'window_start' => $row['window_start'],
            'flagged_at' => $row['flagged_at'],
        ];
    }

    public function get_var(?string $query = null, int $x = 0, int $y = 0): mixed
    {
        [$template, $args] = $this->prepared[(string) $query] ?? [(string) $query, []];
        if (! $this->isOurTable($template)) {
            return $this->inner->get_var($query, $x, $y);
        }

        [$userId] = $args;

        return $this->rows[(int) $userId]['flagged_at'] ?? null;
    }

    public function get_results(?string $query = null, string $output = 'ARRAY_A'): array
    {
        if (! $this->isOurTable((string) $query)) {
            return $this->inner->get_results($query, $output);
        }

        $flagged = array_values(array_filter($this->rows, fn (array $r): bool => ! empty($r['flagged_at'])));
        usort($flagged, fn (array $a, array $b) => strcmp((string) $b['flagged_at'], (string) $a['flagged_at']));

        return array_map(fn (array $r): array => [
            'user_id' => $r['user_id'],
            'flagged_at' => $r['flagged_at'],
            'flagged_reason' => $r['flagged_reason'],
        ], $flagged);
    }

    public function query(string $query): int|false
    {
        [$template, $args] = $this->prepared[$query] ?? [$query, []];

        if (! $this->isOurTable($template)) {
            return $this->inner->query($query);
        }

        if (str_contains($template, 'ON DUPLICATE KEY UPDATE')) {
            [$userId, $errorCount, $routesSeen, $errorPaths, $windowStart, $created, $updated] = $args;
            $userId = (int) $userId;
            $this->rows[$userId] = [
                'user_id' => $userId,
                'error_count' => $errorCount,
                'routes_seen' => $routesSeen,
                'error_paths' => $errorPaths,
                'window_start' => $windowStart,
                'flagged_at' => $this->rows[$userId]['flagged_at'] ?? null,
                'flagged_reason' => $this->rows[$userId]['flagged_reason'] ?? null,
                'created_at' => $this->rows[$userId]['created_at'] ?? $created,
                'updated_at' => $updated,
            ];

            return 1;
        }

        if (str_starts_with(ltrim($template), 'UPDATE') && str_contains($template, 'flagged_at = %s')) {
            [$now, $reason, $updated, $userId] = $args;
            $userId = (int) $userId;
            if (! isset($this->rows[$userId]) || ! empty($this->rows[$userId]['flagged_at'])) {
                return 0;
            }
            $this->rows[$userId]['flagged_at'] = $now;
            $this->rows[$userId]['flagged_reason'] = $reason;
            $this->rows[$userId]['updated_at'] = $updated;

            return 1;
        }

        if (str_starts_with(ltrim($template), 'DELETE FROM') && str_contains($template, 'flagged_at IS NULL')) {
            [$cutoff] = $args;
            $before = count($this->rows);
            $this->rows = array_filter(
                $this->rows,
                fn (array $r): bool => ! (empty($r['flagged_at']) && $r['updated_at'] < $cutoff)
            );

            return $before - count($this->rows);
        }

        throw new \LogicException('AbuseDetectorWpdb does not emulate: '.$template);
    }

    public function delete(string $table, array $where, array|string $where_format = []): int|false
    {
        if (! str_contains($table, 'clockwork_abuse_counters')) {
            return $this->inner->delete($table, $where, $where_format);
        }

        $userId = (int) ($where['user_id'] ?? 0);
        $existed = isset($this->rows[$userId]);
        unset($this->rows[$userId]);

        return $existed ? 1 : 0;
    }

    public function insert(string $table, array $data, array|string $format = []): int|false
    {
        $this->inserted[] = $data;

        return 1;
    }

    public function get_charset_collate(): string
    {
        return '';
    }

    public function suppress_errors(bool $suppress = true): bool
    {
        return true;
    }
}
