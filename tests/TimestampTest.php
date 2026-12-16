<?php

declare(strict_types=1);

/**
 * Fixture tests for deterministic UTC timestamps: Board::nowTimestamp() /
 * todayDate() rendering and validator acceptance of the canonical labeled
 * `YYYY-MM-DD HH:MM:SS UTC (unix_ts)` form versus the legacy unlabeled one.
 * CLI behaviour runs against the real binary via subprocess; the timezone-
 * independence check needs in-process ini_set (subprocess args are fixed).
 */

require_once __DIR__ . '/../src/TodoMd/Board.php';

use TodoMd\Board;

test('timestamp: nowTimestamp renders labeled UTC regardless of process timezone', function (): void {
    $original = ini_get('date.timezone');
    ini_set('date.timezone', 'Asia/Novosibirsk');
    try {
        $ts    = Board::nowTimestamp();
        $today = Board::todayDate();
    } finally {
        ini_set('date.timezone', (string) $original);
    }

    expectMatches('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} UTC \(\d{1,10}\)$/', $ts, 'lifecycle timestamp must carry an explicit UTC label');
    expectEquals(gmdate('Y-m-d'), $today, 'todayDate must render the UTC date');

    expectMatches('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2}) UTC \((\d{1,10})\)$/', $ts, 'timestamp shape for the strict check');
    preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2}) UTC \((\d{1,10})\)$/', $ts, $m);
    $local = gmmktime((int) $m[4], (int) $m[5], (int) $m[6], (int) $m[2], (int) $m[3], (int) $m[1]);
    expectEquals((int) $m[7], $local, 'wall-clock part must be exactly UTC (offset 0)');
});

test('timestamp: create writes labeled UTC lifecycle stamps', function (): void {
    $root = Fixture::board();
    [$code, $out, $err] = Fixture::runBin('todo-md', ['create', 'TASK-ts-demo', '--type=feat', '--title=Demo', '--author=Test (pi)'], $root);
    expectEquals(0, $code, "create should succeed\n$out$err");

    $file = "$root/todo/TASK-ts-demo.todo.md";
    expectFileExists($file);
    expectMatches('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} UTC \(\d{1,10}\)$/', (string) frontMatterField($file, 'created'), 'created must use the labeled UTC format');

    $body = file_get_contents($file) ?: '';
    expectMatches('/^\| \d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} UTC \(\d{1,10}\) \| Test \(pi\) \| Создание задачи \|$/m', $body, 'history row must use the labeled UTC format');

    [$code, $out, $err] = Fixture::runBin('todo-md', ['validate', $root]);
    expectEquals(0, $code, "board with new-format stamps must validate\n$out$err");
});

test('validate: labeled UTC timestamp passes', function (): void {
    $content = Fixture::taskFile('TASK-ts-utc-ok', 'Ts', ['created' => '2026-07-27 11:05:13 UTC (1785150313)']);
    $root    = Fixture::board(['todo/TASK-ts-utc-ok.todo.md' => $content]);
    [$code, $out, $err] = Fixture::runBin('todo-md', ['validate', $root]);
    expectEquals(0, $code, "labeled UTC timestamp must validate\n$out$err");
});

test('validate: legacy unlabeled timestamp passes', function (): void {
    $content = Fixture::taskFile('TASK-ts-legacy-ok', 'Ts', ['created' => '2026-07-27 14:05:13 (1785150313)']);
    $root    = Fixture::board(['todo/TASK-ts-legacy-ok.todo.md' => $content]);
    [$code, $out, $err] = Fixture::runBin('todo-md', ['validate', $root]);
    expectEquals(0, $code, "legacy unlabeled timestamp must still validate\n$out$err");
});

test('validate: labeled UTC with non-UTC time fails', function (): void {
    // 14:05:13 labeled UTC, but the unix_ts is 11:05:13 UTC — offset +3h.
    $content = Fixture::taskFile('TASK-ts-utc-bad', 'Ts', ['created' => '2026-07-27 14:05:13 UTC (1785150313)']);
    $root    = Fixture::board(['todo/TASK-ts-utc-bad.todo.md' => $content]);
    [$code, $out] = Fixture::runBin('todo-md', ['validate', $root]);
    expectEquals(1, $code, 'labeled UTC with non-UTC time must fail');
    expectContains('is labeled UTC but the wall-clock time does not match the Unix timestamp (offset must be exactly 0)', $out, 'strict UTC error');
});

test('validate: unlabeled timestamp with implausible offset fails as before', function (): void {
    // 02:05:13 next day vs 11:05:13 UTC — implied offset +15h: out of range.
    $content = Fixture::taskFile('TASK-ts-legacy-bad', 'Ts', ['created' => '2026-07-28 02:05:13 (1785150313)']);
    $root    = Fixture::board(['todo/TASK-ts-legacy-bad.todo.md' => $content]);
    [$code, $out] = Fixture::runBin('todo-md', ['validate', $root]);
    expectEquals(1, $code, 'unlabeled implausible offset must still fail');
    expectContains('implied timezone offset is not plausible', $out, 'legacy plausibility error');
});

test('validate: labeled UTC history row passes', function (): void {
    $content = Fixture::taskFile('TASK-ts-hist-ok', 'Ts');
    $content = str_replace('| 2026-07-01 | Test (pi) | Создание задачи |', '| 2026-07-27 11:05:13 UTC (1785150313) | Test (pi) | Создание задачи |', $content);
    $root    = Fixture::board(['todo/TASK-ts-hist-ok.todo.md' => $content]);
    [$code, $out, $err] = Fixture::runBin('todo-md', ['validate', $root]);
    expectEquals(0, $code, "labeled UTC history row must validate\n$out$err");
});

test('validate: labeled UTC history row with wrong time fails', function (): void {
    $content = Fixture::taskFile('TASK-ts-hist-bad', 'Ts');
    $content = str_replace('| 2026-07-01 | Test (pi) | Создание задачи |', '| 2026-07-27 11:05:14 UTC (1785150313) | Test (pi) | Создание задачи |', $content);
    $root    = Fixture::board(['todo/TASK-ts-hist-bad.todo.md' => $content]);
    [$code, $out] = Fixture::runBin('todo-md', ['validate', $root]);
    expectEquals(1, $code, 'labeled UTC history row with non-UTC time must fail');
    expectContains('is labeled UTC but the wall-clock time does not match', $out, 'strict UTC error in history row');
});

test('validate: format error mentions the labeled UTC form', function (): void {
    $content = Fixture::taskFile('TASK-ts-fmt-bad', 'Ts', ['created' => 'not a date']);
    $root    = Fixture::board(['todo/TASK-ts-fmt-bad.todo.md' => $content]);
    [$code, $out] = Fixture::runBin('todo-md', ['validate', $root]);
    expectEquals(1, $code, 'garbage value must fail');
    expectContains('must use YYYY-MM-DD or "YYYY-MM-DD HH:MM:SS[ UTC] (unix_ts)" format', $out, 'format hint');
});

test('dashboard: tsOf regex accepts labeled UTC timestamps', function (): void {
    $root = Fixture::board([
        'todo/TASK-ts-dash.todo.md' => Fixture::taskFile('TASK-ts-dash', 'Dash', ['created' => '2026-07-27 11:05:13 UTC (1785150313)']),
    ]);
    $htmlPath = sys_get_temp_dir() . '/todomd-ts-dash-' . bin2hex(random_bytes(4)) . '.html';
    [$code, , $err] = Fixture::runBin('todo-md', ['dashboard', $root, '-o', $htmlPath]);
    expectEquals(0, $code, "dashboard should succeed\n$err");

    $html = file_get_contents($htmlPath) ?: '';
    unlink($htmlPath);

    // The labeled timestamp must reach the dashboard data at all.
    expectContains('2026-07-27 11:05:13 UTC (1785150313)', $html, 'labeled created must be embedded in the dashboard data');

    // Extract the tsOf regex literal and verify it matches the labeled form.
    expectMatches('/const m = s\\.match\\((\\/.+\\/)\\);/', $html, 'tsOf regex literal present');
    preg_match('/const m = s\\.match\\((\\/.+\\/)\\);/', $html, $rm);
    $re = $rm[1];
    expectContains('(?: UTC)?', $re, 'tsOf regex must allow the explicit UTC label');

    // PCRE semantics of this simple pattern are identical in JS and PHP;
    // proving the match here proves the browser-side tsOf accepts the label.
    expect(1 === preg_match($re, '2026-07-27 11:05:13 UTC (1785150313)', $labeled), 'tsOf regex must match the labeled UTC form');
    expectEquals('1785150313', $labeled[4] ?? '', 'tsOf must capture the unix timestamp of a labeled stamp');

    // Legacy unlabeled form must keep matching too.
    expect(1 === preg_match($re, '2026-07-27 11:05:13 (1785150313)', $legacy), 'tsOf regex must still match the legacy unlabeled form');
    expectEquals('1785150313', $legacy[4] ?? '', 'tsOf must capture the unix timestamp of a legacy stamp');
});
