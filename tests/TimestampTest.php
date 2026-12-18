<?php

declare(strict_types=1);

/**
 * Fixture tests for deterministic UTC timestamps: Board::nowTimestamp() /
 * todayDate() rendering and validator acceptance of the labeled
 * `YYYY-MM-DD HH:MM:SS <TZ> (unix_ts)` form (any zone label: `UTC`, `Z`,
 * `+HH:MM`/`-HH:MM`, with an optional space before the label; numeric
 * labels limited to real zone offsets) versus the unlabeled one. CLI
 * behaviour runs against the real binary via subprocess. The
 * timezone-independence invariant is covered twice: in-process via ini_set
 * (Board::nowTimestamp()/todayDate()) and e2e — the subprocess gets a
 * non-UTC zone through `php -d` ini options (Fixture::runBin $phpOptions).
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
    [$code, $out, $err] = Fixture::runBin('todo-md', ['create', 'TASK-ts-demo', '--type=feat', '--title=Demo', '--author=Test (pi)', '--model=glm-5.3-flash', '--thinking=high'], $root);
    expectEquals(0, $code, "create should succeed\n$out$err");

    $file = "$root/todo/TASK-ts-demo.todo.md";
    expectFileExists($file);
    expectMatches('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} UTC \(\d{1,10}\)$/', (string) frontMatterField($file, 'created'), 'created must use the labeled UTC format');

    $body = file_get_contents($file) ?: '';
    expectMatches('/^\| \d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} UTC \(\d{1,10}\) \| Test \(pi@glm-5.3-flash~high\) \| Создание задачи \|$/m', $body, 'history row must use the labeled UTC format');

    [$code, $out, $err] = Fixture::runBin('todo-md', ['validate', $root]);
    expectEquals(0, $code, "board with new-format stamps must validate\n$out$err");
});

test('timestamp: create renders labeled UTC under a non-UTC child ini (e2e)', function (): void {
    // Delivery control first: an ini option must actually reach the child.
    // An invalid zone makes PHP itself complain; the startup warning may
    // land on stderr or stdout (routing depends on the child's
    // display_errors ini), so both streams are scanned. The control fails
    // iff the `-d` plumbing is missing — without it the UTC assertions
    // below could pass vacuously on a machine whose ambient ini is UTC.
    $root = Fixture::board();
    [$ctrlCode, $ctrlOut, $ctrlErr] = Fixture::runBin(
        'todo-md',
        ['create', 'TASK-ts-ini-ctrl', '--type=feat', '--title=Control', '--author=Test (pi)', '--model=glm-5.3-flash', '--thinking=high'],
        $root,
        [],
        ['date.timezone' => 'Not/AZone'],
    );
    expectEquals(0, $ctrlCode, "control run must reach the CLI\n$ctrlOut$ctrlErr");
    expectContains("Invalid date.timezone value 'Not/AZone'", $ctrlErr . $ctrlOut, 'php ini options must reach the child process (-d delivery control)');

    // The invariant itself: a valid non-UTC child ini must not shift stamps.
    [$code, $out, $err] = Fixture::runBin(
        'todo-md',
        ['create', 'TASK-ts-ini-tz', '--type=feat', '--title=Ini Tz', '--author=Test (pi)', '--model=glm-5.3-flash', '--thinking=high'],
        $root,
        [],
        ['date.timezone' => 'Asia/Novosibirsk'],
    );
    expectEquals(0, $code, "create should succeed under Asia/Novosibirsk ini\n$out$err");
    expectNotContains('Invalid date.timezone', $err, 'a valid zone must not warn');

    $file = "$root/todo/TASK-ts-ini-tz.todo.md";
    expectFileExists($file);
    expectMatches('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} UTC \(\d{1,10}\)$/', (string) frontMatterField($file, 'created'), 'created must be labeled UTC even when the child ini sets Asia/Novosibirsk');

    $body = file_get_contents($file) ?: '';
    expectMatches('/^\| \d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} UTC \(\d{1,10}\) \| Test \(pi@glm-5.3-flash~high\) \| Создание задачи \|$/m', $body, 'history row must be labeled UTC even when the child ini sets Asia/Novosibirsk');

    [$code, $out, $err] = Fixture::runBin('todo-md', ['validate', $root]);
    expectEquals(0, $code, "board with stamps written under a non-UTC ini must validate\n$out$err");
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
    expectContains('is labeled UTC but the wall-clock time does not match the Unix timestamp (implied offset must equal the label offset)', $out, 'strict label error');
});

test('validate: +07:00 label with consistent wall clock passes', function (): void {
    // 18:05:13+07:00 is 11:05:13 UTC — implied offset 25200 = label offset.
    $content = Fixture::taskFile('TASK-ts-plus7-ok', 'Ts', ['created' => '2026-07-27 18:05:13+07:00 (1785150313)']);
    $root    = Fixture::board(['todo/TASK-ts-plus7-ok.todo.md' => $content]);
    [$code, $out, $err] = Fixture::runBin('todo-md', ['validate', $root]);
    expectEquals(0, $code, "labeled +07:00 with consistent time must validate\n$out$err");
});

test('validate: +07:00 label with mismatched wall clock fails', function (): void {
    // 14:05:13 labeled +07:00 implies 07:05:13 UTC, but unix_ts is 11:05:13 UTC.
    $content = Fixture::taskFile('TASK-ts-plus7-bad', 'Ts', ['created' => '2026-07-27 14:05:13+07:00 (1785150313)']);
    $root    = Fixture::board(['todo/TASK-ts-plus7-bad.todo.md' => $content]);
    [$code, $out] = Fixture::runBin('todo-md', ['validate', $root]);
    expectEquals(1, $code, 'labeled +07:00 with mismatched time must fail');
    expectContains('is labeled +07:00 but the wall-clock time does not match the Unix timestamp (implied offset must equal the label offset)', $out, 'strict label error with the label echoed');
});

test('validate: Z label with consistent wall clock passes', function (): void {
    $content = Fixture::taskFile('TASK-ts-z-ok', 'Ts', ['created' => '2026-07-27 11:05:13Z (1785150313)']);
    $root    = Fixture::board(['todo/TASK-ts-z-ok.todo.md' => $content]);
    [$code, $out, $err] = Fixture::runBin('todo-md', ['validate', $root]);
    expectEquals(0, $code, "labeled Z with consistent time must validate\n$out$err");
});

test('validate: negative -05:30 label with consistent wall clock passes', function (): void {
    // 05:35:13-05:30 is 11:05:13 UTC — implied offset -19800 = label offset.
    $content = Fixture::taskFile('TASK-ts-minus5-ok', 'Ts', ['created' => '2026-07-27 05:35:13-05:30 (1785150313)']);
    $root    = Fixture::board(['todo/TASK-ts-minus5-ok.todo.md' => $content]);
    [$code, $out, $err] = Fixture::runBin('todo-md', ['validate', $root]);
    expectEquals(0, $code, "labeled -05:30 with consistent time must validate\n$out$err");
});

test('validate: malformed zone labels fail as format errors', function (): void {
    // No colon, single hour digit, lowercase z — none of these is a label.
    foreach (['+0700', '+7', 'z'] as $label) {
        $id      = 'TASK-ts-' . preg_replace('/[^a-z0-9]+/', '', strtolower($label));
        $content = Fixture::taskFile($id, 'Ts', ['created' => "2026-07-27 11:05:13$label (1785150313)"]);
        $root    = Fixture::board(["todo/$id.todo.md" => $content]);
        [$code, $out] = Fixture::runBin('todo-md', ['validate', $root]);
        expectEquals(1, $code, "malformed label $label must fail");
        expectContains('must use YYYY-MM-DD, "YYYY-MM-DD HH:MM:SS (unix_ts)" or "YYYY-MM-DD HH:MM:SS TZ (unix_ts)" format with TZ being UTC, Z or +HH:MM/-HH:MM', $out, "malformed label $label is a format error");
    }
});

test('validate: spaced and adjacent label forms are equivalent', function (): void {
    // DATES.md shows the label after a single space; the parser also
    // accepts the adjacent form. Both must validate for every label kind.
    $stamps = [
        '2026-07-27 18:05:13 +07:00 (1785150313)',
        '2026-07-27 18:05:13+07:00 (1785150313)',
        '2026-07-27 11:05:13 Z (1785150313)',
        '2026-07-27 11:05:13Z (1785150313)',
        '2026-07-27 05:35:13 -05:30 (1785150313)',
        '2026-07-27 05:35:13-05:30 (1785150313)',
    ];
    foreach ($stamps as $i => $stamp) {
        $id      = sprintf('TASK-ts-sep-%d', $i);
        $content = Fixture::taskFile($id, 'Ts', ['created' => $stamp]);
        $root    = Fixture::board(["todo/$id.todo.md" => $content]);
        [$code, $out, $err] = Fixture::runBin('todo-md', ['validate', $root]);
        expectEquals(0, $code, "spaced and adjacent forms must both validate: $stamp\n$out$err");
    }
});

test('validate: numeric labels outside the real-zone range fail', function (): void {
    // The label must denote a real zone: +25:00 is beyond +14:00,
    // +07:75 has minutes above 59, +14:01 exceeds the range by a minute.
    foreach (['+25:00', '+07:75', '+14:01'] as $label) {
        $id      = 'TASK-ts-range-' . preg_replace('/[^a-z0-9]+/', '', strtolower($label));
        $content = Fixture::taskFile($id, 'Ts', ['created' => "2026-07-27 11:05:13$label (1785150313)"]);
        $root    = Fixture::board(["todo/$id.todo.md" => $content]);
        [$code, $out] = Fixture::runBin('todo-md', ['validate', $root]);
        expectEquals(1, $code, "out-of-range numeric label $label must fail");
        expectContains('is not a real zone offset', $out, "range error for $label");
    }
});

test('validate: numeric label off the 15-minute grid fails even with consistent wall clock', function (): void {
    // +07:20 encodes 26400s: within the real-zone range and with minutes
    // under 60, but no real zone sits off the :00/:15/:30/:45 grid. The
    // wall clock is consistent with the label (18:25:13+07:20 is exactly
    // 11:05:13 UTC), so only the 15-minute granularity check may reject it.
    $content = Fixture::taskFile('TASK-ts-grid-bad', 'Ts', ['created' => '2026-07-27 18:25:13+07:20 (1785150313)']);
    $root    = Fixture::board(['todo/TASK-ts-grid-bad.todo.md' => $content]);
    [$code, $out] = Fixture::runBin('todo-md', ['validate', $root]);
    expectEquals(1, $code, 'off-grid numeric label must fail');
    expectContains('is not a real zone offset', $out, 'off-grid label rejected by the granularity check');
});

test('validate: numeric labels at real-zone boundaries pass', function (): void {
    // +14:00 (easternmost), -12:00 (westernmost), +05:45 (15-minute
    // granularity) — wall clocks consistent with their labels.
    $cases = [
        '+14:00' => '2026-07-28 01:05:13',
        '-12:00' => '2026-07-26 23:05:13',
        '+05:45' => '2026-07-27 16:50:13',
    ];
    foreach ($cases as $label => $wall) {
        $id      = 'TASK-ts-bound-' . preg_replace('/[^a-z0-9]+/', '', strtolower($label));
        $content = Fixture::taskFile($id, 'Ts', ['created' => "$wall$label (1785150313)"]);
        $root    = Fixture::board(["todo/$id.todo.md" => $content]);
        [$code, $out, $err] = Fixture::runBin('todo-md', ['validate', $root]);
        expectEquals(0, $code, "boundary numeric label $label with consistent time must validate\n$out$err");
    }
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

test('validate: format error mentions the labeled form', function (): void {
    $content = Fixture::taskFile('TASK-ts-fmt-bad', 'Ts', ['created' => 'not a date']);
    $root    = Fixture::board(['todo/TASK-ts-fmt-bad.todo.md' => $content]);
    [$code, $out] = Fixture::runBin('todo-md', ['validate', $root]);
    expectEquals(1, $code, 'garbage value must fail');
    expectContains('must use YYYY-MM-DD, "YYYY-MM-DD HH:MM:SS (unix_ts)" or "YYYY-MM-DD HH:MM:SS TZ (unix_ts)" format with TZ being UTC, Z or +HH:MM/-HH:MM', $out, 'format hint');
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
    expectContains(' ?(?:UTC|Z|[+-]\\d{2}:\\d{2})?', $re, 'tsOf regex must allow any zone label: UTC, Z, ±HH:MM with an optional space');

    // PCRE semantics of this simple pattern are identical in JS and PHP;
    // proving the match here proves the browser-side tsOf accepts the label.
    foreach (
        [
            '2026-07-27 11:05:13 UTC (1785150313)'    => 'UTC label',
            '2026-07-27 11:05:13Z (1785150313)'       => 'Z label',
            '2026-07-27 18:05:13+07:00 (1785150313)'  => 'offset label',
            '2026-07-27 11:05:13 Z (1785150313)'      => 'spaced Z label',
            '2026-07-27 18:05:13 +07:00 (1785150313)' => 'spaced offset label',
            '2026-07-27 11:05:13 (1785150313)'        => 'unlabeled form',
        ] as $stamp => $kind
    ) {
        expect(1 === preg_match($re, $stamp, $hit), "tsOf regex must match the $kind");
        expectEquals('1785150313', $hit[4] ?? '', "tsOf must capture the unix timestamp of the $kind");
    }
});
