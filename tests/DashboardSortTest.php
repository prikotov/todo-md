<?php

declare(strict_types=1);

/**
 * Fixture tests for the dashboard board sort: sortByCreatedDesc /
 * sortByClosedDesc must order tasks by the true unix timestamp (via tsOf()),
 * not by raw date strings — otherwise mixed zone labels (none / UTC / +07:00)
 * sort wrongly and undated rows can jump to the top.
 *
 * The comparators are browser JS embedded in the generated dashboard, so the
 * tests run the real binary to produce an HTML dashboard and then execute the
 * extracted comparators against the embedded TASKS data with Node.js. When
 * node is unavailable the tests are skipped (they still run in CI, where
 * Node.js is preinstalled on ubuntu runners).
 */

require_once __DIR__ . '/Support/Fixture.php';

/**
 * Check that Node.js can execute the harness (absent on bare PHP-only boxes).
 */
function dashboardSortNodeAvailable(): bool
{
    exec('node --version 2>/dev/null', $out, $code);

    return $code === 0;
}

/**
 * Build a dashboard from JSONL rows (or from a fixture board's files) and
 * return the task ids in the order the given board comparator sorts them.
 *
 * @param list<array<string, mixed>> $rows       JSONL records; [] reads the $boardDir files
 * @param string                     $comparator sortByCreatedDesc | sortByClosedDesc
 * @param ?string                    $boardDir   fixture board root; when set, dashboard
 *                                               reads .todo.md files instead of JSONL
 * @return list<string>
 */
function dashboardSortedIds(array $rows, string $comparator, ?string $boardDir = null): array
{
    if (!dashboardSortNodeAvailable()) {
        throw new TestSkipped('node is not available on PATH');
    }

    $suffix = bin2hex(random_bytes(4));
    $html   = sys_get_temp_dir() . '/todomd-sort-' . $suffix . '.html';

    $args = $boardDir !== null
        ? [$boardDir, '-o', $html]
        : [dashboardSortWriteJsonl($rows, $suffix), '-o', $html];
    [$code, , $err] = Fixture::runBin('todo-md', ['dashboard', ...$args]);
    expectEquals(0, $code, "dashboard should succeed\n$err");

    $harness = __DIR__ . '/Support/dashboard-sort-harness.js';
    $cmd     = 'node ' . escapeshellarg($harness) . ' ' . escapeshellarg($html) . ' ' . escapeshellarg($comparator);
    exec($cmd, $out, $nodeCode);
    unlink($html);
    if ($boardDir === null) {
        unlink($args[0]);
    }
    expectEquals(0, $nodeCode, "node harness should succeed:\n" . implode("\n", $out));

    /** @var mixed $ids */
    $ids = json_decode((string) ($out[0] ?? ''), true);
    expect(is_array($ids), 'harness must print a JSON array of ids');

    /** @var list<string> $ids */
    return $ids;
}

/**
 * Write JSONL rows to a temp file and return its path.
 *
 * @param list<array<string, mixed>> $rows
 */
function dashboardSortWriteJsonl(array $rows, string $suffix): string
{
    $path  = sys_get_temp_dir() . '/todomd-sort-' . $suffix . '.jsonl';
    $lines = array_map(
        static fn (array $row): string => (string) json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        $rows,
    );
    file_put_contents($path, implode("\n", $lines));

    return $path;
}

test('dashboard: created sort orders mixed zone labels by unix-ts (node)', function (): void {
    // All stamps are validator-consistent. Instants (UTC):
    //   2026-07-27 11:05:13 UTC (1785150313)
    //   2026-07-28 17:05:13 (1785247513)          — unlabeled legacy, implied offset +3h
    //   2026-07-29 02:05:13+07:00 (1785265513)    — 2026-07-28 19:05:13 UTC
    //   2026-07-28 23:05:13 UTC (1785279913)
    // Raw-string descending (the old buggy order) puts the +07:00 row first;
    // the true instant order puts it second — the assertion tells them apart.
    // The garbage-date row comes FIRST in the input, so the "garbage last"
    // assertion proves the undated fallback, not just sort stability.
    $ids = dashboardSortedIds([
        ['id' => 'TASK-sort-garbage', 'created' => 'не дата'],
        ['id' => 'TASK-sort-old', 'created' => '2026-07-27 11:05:13 UTC (1785150313)'],
        ['id' => 'TASK-sort-plus7', 'created' => '2026-07-29 02:05:13+07:00 (1785265513)'],
        ['id' => 'TASK-sort-legacy', 'created' => '2026-07-28 17:05:13 (1785247513)'],
        ['id' => 'TASK-sort-utc-late', 'created' => '2026-07-28 23:05:13 UTC (1785279913)'],
    ], 'sortByCreatedDesc');

    expectEquals(
        ['TASK-sort-utc-late', 'TASK-sort-plus7', 'TASK-sort-legacy', 'TASK-sort-old', 'TASK-sort-garbage'],
        $ids,
        'created sort must follow unix-ts desc, garbage date last',
    );
});

test('dashboard: closed sort orders mixed zone labels by unix-ts (node)', function (): void {
    $ids = dashboardSortedIds([
        ['id' => 'TASK-close-old', 'status' => 'done', 'completed' => '2026-07-27 11:05:13 UTC (1785150313)'],
        ['id' => 'TASK-close-plus7', 'status' => 'done', 'completed' => '2026-07-29 02:05:13+07:00 (1785265513)'],
        ['id' => 'TASK-close-utc-late', 'status' => 'done', 'completed' => '2026-07-28 23:05:13 UTC (1785279913)'],
        // Empty completed falls back to last_change (date-only legacy form).
        ['id' => 'TASK-close-histonly', 'status' => 'done', 'completed' => '', 'last_change' => '2026-07-20'],
        ['id' => 'TASK-close-nodate', 'status' => 'done', 'completed' => ''],
    ], 'sortByClosedDesc');

    expectEquals(
        ['TASK-close-utc-late', 'TASK-close-plus7', 'TASK-close-old', 'TASK-close-histonly', 'TASK-close-nodate'],
        $ids,
        'closed sort must follow unix-ts desc, last_change fallback, undated last',
    );
});

test('dashboard: undated created falls back to history dates, bare rows last (node)', function (): void {
    // Board-file route: exercises exportExtractRecord fields — created from
    // front matter, first_change derived from the history table dates.
    $histRow = '| 2026-07-01 | Test (pi) | Создание задачи |';
    $root    = Fixture::board([
        'todo/TASK-fb-dated.todo.md' => Fixture::taskFile('TASK-fb-dated', 'Dated', [
            'created' => '2026-07-28 11:05:13 UTC (1785236713)',
        ]),
        'todo/TASK-fb-hist.todo.md' => str_replace($histRow, '| 2026-07-26 | Test (pi) | Создание задачи |', Fixture::taskFile('TASK-fb-hist', 'Hist', ['created' => ''])),
        'todo/TASK-fb-plain.todo.md' => Fixture::taskFile('TASK-fb-plain', 'Plain', ['created' => '']),
        'todo/TASK-fb-bare.todo.md' => str_replace($histRow, '', Fixture::taskFile('TASK-fb-bare', 'Bare', ['created' => ''])),
    ]);

    $ids = dashboardSortedIds([], 'sortByCreatedDesc', $root);

    expectEquals(
        ['TASK-fb-dated', 'TASK-fb-hist', 'TASK-fb-plain', 'TASK-fb-bare'],
        $ids,
        'created sort must use tsOf(created) ?? tsOf(first_change), undated last',
    );
});

test('dashboard: legacy labelless board keeps deterministic id tie-break (node)', function (): void {
    // Old boards with date-only created values all resolve to the same
    // midnight timestamp; the raw string then the id must keep the legacy
    // ascending id order regardless of the input row order.
    $ids = dashboardSortedIds([
        ['id' => 'TASK-legacy-c', 'created' => '2026-07-01'],
        ['id' => 'TASK-legacy-a', 'created' => '2026-07-01'],
        ['id' => 'TASK-legacy-b', 'created' => '2026-07-01'],
    ], 'sortByCreatedDesc');

    expectEquals(
        ['TASK-legacy-a', 'TASK-legacy-b', 'TASK-legacy-c'],
        $ids,
        'labelless board must keep the legacy id tie-break',
    );
});

test('dashboard: equal unix-ts with different zone labels orders raw string descending (node)', function (): void {
    // Same instant: 2026-07-28 23:05:13 UTC = 2026-07-29 06:05:13+07:00 — with
    // equal unix-ts the legacy rule applies: raw string descending, then id.
    // The id is a decoy: id-ascending (or raw-string ascending, the reviewed
    // bug) would both put the UTC row first.
    $ids = dashboardSortedIds([
        ['id' => 'TASK-tie-a-utc', 'created' => '2026-07-28 23:05:13 UTC (1785279913)'],
        ['id' => 'TASK-tie-b-plus7', 'created' => '2026-07-29 06:05:13+07:00 (1785279913)'],
    ], 'sortByCreatedDesc');
    expectEquals(
        ['TASK-tie-b-plus7', 'TASK-tie-a-utc'],
        $ids,
        'created sort must break equal unix-ts by raw string descending',
    );

    $closedIds = dashboardSortedIds([
        ['id' => 'TASK-close-tie-a-utc', 'status' => 'done', 'completed' => '2026-07-28 23:05:13 UTC (1785279913)'],
        ['id' => 'TASK-close-tie-b-plus7', 'status' => 'done', 'completed' => '2026-07-29 06:05:13+07:00 (1785279913)'],
    ], 'sortByClosedDesc');
    expectEquals(
        ['TASK-close-tie-b-plus7', 'TASK-close-tie-a-utc'],
        $closedIds,
        'closed sort must break equal unix-ts by raw string descending',
    );
});

test('dashboard: two garbage created rows order by raw string descending (node)', function (): void {
    // Both created values are unparseable by tsOf(), so the "both ts unknown"
    // branch of tsDescCompare applies: raw string descending, then id.
    // 'мусор' sorts after 'битая дата', so descending puts TASK-garb-b first;
    // flipping this branch to ascending (or ordering by id, the decoy) would
    // both put TASK-garb-a first.
    $ids = dashboardSortedIds([
        ['id' => 'TASK-garb-a', 'created' => 'битая дата'],
        ['id' => 'TASK-garb-b', 'created' => 'мусор'],
    ], 'sortByCreatedDesc');

    expectEquals(
        ['TASK-garb-b', 'TASK-garb-a'],
        $ids,
        'created sort must order two undated rows by raw string descending, then id',
    );
});
