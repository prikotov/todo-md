<?php

declare(strict_types=1);

/**
 * Fixture tests for bin/todo-md-export-jsonl — lock current behavior.
 */

test('export: produces valid JSONL', function (): void {
    $root = Fixture::board([
        'todo/TASK-exp-one.todo.md'     => Fixture::taskFile('TASK-exp-one', 'One'),
        'todo/done/TASK-exp-done.todo.md' => Fixture::taskFile('TASK-exp-done', 'Done', ['status' => 'done']),
        'todo/backlog/TASK-exp-bl.todo.md' => Fixture::taskFile('TASK-exp-bl', 'BL', ['status' => 'backlog']),
    ]);
    [$code, $out, $err] = Fixture::runBin('todo-md', ['export-jsonl', $root]);
    expectEquals(0, $code, "export should succeed\n$err");

    $lines = array_filter(explode("\n", trim($out)));
    expectEquals(3, count($lines), 'should produce 3 records');

    $records = array_map('json_decode', $lines);
    foreach ($records as $r) {
        expect($r !== null, 'each line is valid JSON');
    }
});

test('export: record fields', function (): void {
    $root = Fixture::board([
        'todo/TASK-exp-fields.todo.md' => Fixture::taskFile('TASK-exp-fields', 'Fields', ['priority' => 'P1', 'assignee' => 'Бэкендер (pi@glm-5.3-flash)']),
    ]);
    [$code, $out] = Fixture::runBin('todo-md', ['export-jsonl', $root]);
    expectEquals(0, $code, 'export ok');

    $rec = json_decode(trim($out), true);
    expectEquals('TASK-exp-fields', $rec['id'], 'id');
    expectEquals('Fields', $rec['title'], 'title');
    expectEquals('TASK', $rec['kind'], 'kind uppercase');
    expectEquals('todo', $rec['status'], 'status');
    expectEquals('P1', $rec['priority'], 'priority');
    expectEquals('active', $rec['folder'], 'folder=active for todo/');
    expectEquals('Бэкендер (pi@glm-5.3-flash)', $rec['assignee'], 'assignee exported with model');
    expect(!array_key_exists('model', $rec), 'no separate model key');
});

test('export: folder detection', function (): void {
    $root = Fixture::board([
        'todo/done/TASK-fd-done.todo.md'     => Fixture::taskFile('TASK-fd-done', 'D', ['status' => 'done']),
        'todo/cancelled/TASK-fd-can.todo.md' => Fixture::taskFile('TASK-fd-can', 'C', ['status' => 'cancelled']),
        'todo/backlog/TASK-fd-bl.todo.md'    => Fixture::taskFile('TASK-fd-bl', 'B', ['status' => 'backlog']),
    ]);
    [$code, $out] = Fixture::runBin('todo-md', ['export-jsonl', $root]);
    expectEquals(0, $code, 'export ok');

    $folders = [];
    foreach (explode("\n", trim($out)) as $line) {
        $r = json_decode($line, true);
        $folders[$r['folder']] = true;
    }
    expect($folders['done'] ?? false, 'folder done detected');
    expect($folders['cancelled'] ?? false, 'folder cancelled detected');
    expect($folders['backlog'] ?? false, 'folder backlog detected');
});

test('export: labeled history rows produce first_change/last_change in a mixed table', function (): void {
    // Mixed history: legacy unlabeled row + new labeled UTC rows.
    $content = Fixture::taskFile('TASK-exp-mixed-hist', 'Mixed');
    $content = str_replace(
        '| 2026-07-01 | Test (pi) | Создание задачи |',
        "| 2026-07-01 | Test (pi) | Создание задачи |\n"
        . "| 2026-07-27 11:05:13 UTC (1785150313) | Levsha (pi@glm-5.3-flash~high) | Правка UTC |\n"
        . '| 2026-07-28 10:30:00 UTC (1785234600) | Levsha (pi@glm-5.3-flash~high) | Доработка UTC |',
        $content,
    );
    $root = Fixture::board(['todo/TASK-exp-mixed-hist.todo.md' => $content]);
    [$code, $out, $err] = Fixture::runBin('todo-md', ['export-jsonl', $root]);
    expectEquals(0, $code, "export ok\n$err");

    $rec = json_decode(trim($out), true);
    expectEquals('2026-07-01', $rec['first_change'], 'legacy unlabeled row must still be picked up');
    expectEquals('2026-07-28', $rec['last_change'], 'newest labeled UTC row must be picked up');
});

test('export: labeled-only history rows produce non-null first_change/last_change', function (): void {
    $content = Fixture::taskFile('TASK-exp-labeled-hist', 'Labeled');
    $content = str_replace(
        '| 2026-07-01 | Test (pi) | Создание задачи |',
        "| 2026-07-27 11:05:13 UTC (1785150313) | Levsha (pi@glm-5.3-flash~high) | Создание задачи UTC |\n"
        . '| 2026-07-28 10:30:00 UTC (1785234600) | Levsha (pi@glm-5.3-flash~high) | Правка UTC |',
        $content,
    );
    $root = Fixture::board(['todo/TASK-exp-labeled-hist.todo.md' => $content]);
    [$code, $out, $err] = Fixture::runBin('todo-md', ['export-jsonl', $root]);
    expectEquals(0, $code, "export ok\n$err");

    $rec = json_decode(trim($out), true);
    expectEquals('2026-07-27', $rec['first_change'], 'oldest labeled UTC row is first_change');
    expectEquals('2026-07-28', $rec['last_change'], 'newest labeled UTC row is last_change');
});

test('export: arbitrary zone labels in history rows are picked up', function (): void {
    // Non-UTC zone labels (Z, +07:00) must not drop rows from the aggregates.
    $content = Fixture::taskFile('TASK-exp-zone-hist', 'Zones');
    $content = str_replace(
        '| 2026-07-01 | Test (pi) | Создание задачи |',
        "| 2026-07-27 11:05:13Z (1785150313) | Levsha (pi@glm-5.3-flash~high) | Правка Z |\n"
        . '| 2026-07-28 17:30:00+07:00 (1785234600) | Levsha (pi@glm-5.3-flash~high) | Правка +07:00 |',
        $content,
    );
    $root = Fixture::board(['todo/TASK-exp-zone-hist.todo.md' => $content]);
    [$code, $out, $err] = Fixture::runBin('todo-md', ['export-jsonl', $root]);
    expectEquals(0, $code, "export ok\n$err");

    $rec = json_decode(trim($out), true);
    expectEquals('2026-07-27', $rec['first_change'], 'Z-labeled row is first_change');
    expectEquals('2026-07-28', $rec['last_change'], '+07:00-labeled row is last_change');
});

test('export: spaced zone labels in history rows are picked up', function (): void {
    // DATES.md documents the label after a space; such rows must reach
    // the aggregates exactly like the adjacent form.
    $content = Fixture::taskFile('TASK-exp-space-hist', 'Spaced');
    $content = str_replace(
        '| 2026-07-01 | Test (pi) | Создание задачи |',
        "| 2026-07-27 18:05:13 +07:00 (1785150313) | Levsha (pi@glm-5.3-flash~high) | Правка +07:00 с пробелом |\n"
        . '| 2026-07-28 11:05:13 Z (1785236713) | Levsha (pi@glm-5.3-flash~high) | Правка Z с пробелом |',
        $content,
    );
    $root = Fixture::board(['todo/TASK-exp-space-hist.todo.md' => $content]);
    [$code, $out, $err] = Fixture::runBin('todo-md', ['export-jsonl', $root]);
    expectEquals(0, $code, "export ok\n$err");

    $rec = json_decode(trim($out), true);
    expectEquals('2026-07-27', $rec['first_change'], 'spaced +07:00 row is first_change');
    expectEquals('2026-07-28', $rec['last_change'], 'spaced Z row is last_change');
});

test('export: --help works', function (): void {
    [$code, $out] = Fixture::runBin('todo-md', ['export-jsonl', '--help']);
    expectEquals(0, $code, '--help exit 0');
    expectContains('todo-md export-jsonl', $out, 'help banner');
});
