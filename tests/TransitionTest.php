<?php

declare(strict_types=1);

/**
 * Fixture tests for state transitions and link rewriting.
 * Exercises the core Must Have: atomic status + folder + link sync.
 */

// ── Basic transitions ────────────────────────────────────────────────────────

test('transition: start sets in_progress + started date', function (): void {
    $root = Fixture::board([
        'todo/TASK-tr-start.todo.md' => Fixture::taskFile('TASK-tr-start', 'Start'),
    ]);
    [$code, $out, $err] = Fixture::runBin('todo-md', ['start', 'TASK-tr-start', '--assignee=Test (pi)', '--root=' . $root, '--model=glm-5.3-flash', '--thinking=high']);
    expectEquals(0, $code, "start should succeed\n$err");

    $file = "$root/todo/TASK-tr-start.todo.md";
    expectEquals('in_progress', frontMatterField($file, 'status'), 'status');
    expect(null !== frontMatterField($file, 'started'), 'started date set');
});

test('transition: done moves to done/ and sets completed', function (): void {
    $root = Fixture::board([
        'todo/TASK-tr-done.todo.md' => Fixture::taskFile('TASK-tr-done', 'Done'),
    ]);
    [$code] = Fixture::runBin('todo-md', ['done', 'TASK-tr-done', '--root=' . $root]);
    expectEquals(0, $code, 'done should succeed');

    expectFileMissing("$root/todo/TASK-tr-done.todo.md", 'old path gone');
    $file = "$root/todo/done/TASK-tr-done.todo.md";
    expectFileExists($file, 'moved to done/');
    expectEquals('done', frontMatterField($file, 'status'), 'status done');
    expect(null !== frontMatterField($file, 'completed'), 'completed date set');
});

test('transition: cancel moves to cancelled/ and sets cancelled date', function (): void {
    $root = Fixture::board([
        'todo/TASK-tr-cancel.todo.md' => Fixture::taskFile('TASK-tr-cancel', 'Cancel'),
    ]);
    [$code] = Fixture::runBin('todo-md', ['cancel', 'TASK-tr-cancel', '--root=' . $root]);
    expectEquals(0, $code, 'cancel should succeed');

    $file = "$root/todo/cancelled/TASK-tr-cancel.todo.md";
    expectFileExists($file, 'moved to cancelled/');
    expectEquals('cancelled', frontMatterField($file, 'status'), 'status cancelled');
    expect(null !== frontMatterField($file, 'cancelled'), 'cancelled date set');
});

test('transition: backlog moves to backlog/', function (): void {
    $root = Fixture::board([
        'todo/TASK-tr-bl.todo.md' => Fixture::taskFile('TASK-tr-bl', 'BL'),
    ]);
    [$code] = Fixture::runBin('todo-md', ['backlog', 'TASK-tr-bl', '--root=' . $root]);
    expectEquals(0, $code, 'backlog should succeed');

    $file = "$root/todo/backlog/TASK-tr-bl.todo.md";
    expectFileExists($file, 'moved to backlog/');
    expectEquals('backlog', frontMatterField($file, 'status'), 'status backlog');
});

test('transition: review sets review status', function (): void {
    $root = Fixture::board([
        'todo/TASK-tr-rev.todo.md' => Fixture::taskFile('TASK-tr-rev', 'Rev'),
    ]);
    [$code] = Fixture::runBin('todo-md', ['review', 'TASK-tr-rev', '--root=' . $root]);
    expectEquals(0, $code, 'review should succeed');
    expectEquals('review', frontMatterField("$root/todo/TASK-tr-rev.todo.md", 'status'), 'status review');
});

// ── Assignee on non-start transitions ───────────────────────────────────────

test('transition: done with --assignee records assignee with model', function (): void {
    $root = Fixture::board([
        'todo/TASK-as-done.todo.md' => Fixture::taskFile('TASK-as-done', 'Done', ['assignee' => '']),
    ]);
    [$code, $out, $err] = Fixture::runBin('todo-md', [
        'done', 'TASK-as-done', '--assignee=Разработчик (pi)', '--model=glm-5.4', '--thinking=high', '--root=' . $root,
    ]);
    expectEquals(0, $code, "done with --assignee should succeed\n$err");
    expectEquals(
        'Разработчик (pi@glm-5.4~high)',
        frontMatterField("$root/todo/done/TASK-as-done.todo.md", 'assignee'),
        'assignee recorded on done',
    );
});

test('transition: review with --assignee replaces previous assignee', function (): void {
    $root = Fixture::board([
        'todo/TASK-as-rev.todo.md' => Fixture::taskFile('TASK-as-rev', 'Rev', [
            'assignee' => 'Разработчик (pi@glm-5.4~high)',
        ]),
    ]);
    [$code, $out, $err] = Fixture::runBin('todo-md', [
        'review', 'TASK-as-rev', '--assignee=Аналитик (pi)', '--root=' . $root, '--model=glm-5.3-flash', '--thinking=high',
    ]);
    expectEquals(0, $code, "review with --assignee should succeed\n$err");
    expectEquals(
        'Аналитик (pi@glm-5.3-flash~high)',
        frontMatterField("$root/todo/TASK-as-rev.todo.md", 'assignee'),
        'assignee replaced',
    );
});

test('transition: review without --assignee keeps assignee untouched', function (): void {
    $root = Fixture::board([
        'todo/TASK-as-keep.todo.md' => Fixture::taskFile('TASK-as-keep', 'Keep', [
            'assignee' => 'Разработчик (pi)',
        ]),
    ]);
    [$code, $out, $err] = Fixture::runBin('todo-md', ['review', 'TASK-as-keep', '--root=' . $root]);
    expectEquals(0, $code, "review should succeed\n$err");
    expectEquals(
        'Разработчик (pi)',
        frontMatterField("$root/todo/TASK-as-keep.todo.md", 'assignee'),
        'assignee untouched',
    );
});

test('transition: cancel and backlog record --assignee', function (): void {
    $root = Fixture::board([
        'todo/TASK-as-cxl.todo.md' => Fixture::taskFile('TASK-as-cxl', 'Cxl'),
        'todo/TASK-as-bl.todo.md'  => Fixture::taskFile('TASK-as-bl', 'Bl'),
    ]);
    [$code, , $err] = Fixture::runBin('todo-md', [
        'cancel', 'TASK-as-cxl', '--assignee=Тимлид (pi)', '--root=' . $root, '--model=glm-5.3-flash', '--thinking=high',
    ]);
    expectEquals(0, $code, "cancel with --assignee should succeed\n$err");
    expectEquals(
        'Тимлид (pi@glm-5.3-flash~high)',
        frontMatterField("$root/todo/cancelled/TASK-as-cxl.todo.md", 'assignee'),
        'assignee recorded on cancel',
    );

    [$code, , $err] = Fixture::runBin('todo-md', [
        'backlog', 'TASK-as-bl', '--assignee=Аналитик (pi)', '--root=' . $root, '--model=glm-5.3-flash', '--thinking=high',
    ]);
    expectEquals(0, $code, "backlog with --assignee should succeed\n$err");
    expectEquals(
        'Аналитик (pi@glm-5.3-flash~high)',
        frontMatterField("$root/todo/backlog/TASK-as-bl.todo.md", 'assignee'),
        'assignee recorded on backlog',
    );
});

test('transition: assignee recording failure aborts the transition', function (): void {
    $root = Fixture::board([
        'todo/TASK-as-fail.todo.md' => Fixture::taskFile('TASK-as-fail', 'Fail'),
    ]);
    [$code, , $err] = Fixture::runBin('todo-md', [
        'review', 'TASK-as-fail', '--assignee=Test', '--model=glm-5.3-flash', '--thinking=high', '--root=' . $root,
    ]);
    expectEquals(1, $code, 'assignee recording failure must fail the command');
    expectContains('expected `Роль (агент)`', $err, 'withModel error surfaced');
    expectEquals('todo', frontMatterField("$root/todo/TASK-as-fail.todo.md", 'status'), 'status unchanged');
});

test('transition: reverse move done → start brings back to todo/', function (): void {
    $root = Fixture::board([
        'todo/TASK-tr-rev2.todo.md' => Fixture::taskFile('TASK-tr-rev2', 'Rev2'),
    ]);
    Fixture::runBin('todo-md', ['done', 'TASK-tr-rev2', '--root=' . $root]);
    Fixture::runBin('todo-md', ['start', 'TASK-tr-rev2', '--assignee=Test (pi)', '--root=' . $root, '--model=glm-5.3-flash', '--thinking=high']);

    expectFileExists("$root/todo/TASK-tr-rev2.todo.md", 'back in todo/');
    expectFileMissing("$root/todo/done/TASK-tr-rev2.todo.md", 'gone from done/');
    expectEquals('in_progress', frontMatterField("$root/todo/TASK-tr-rev2.todo.md", 'status'), 'status');
});

test('transition: not found fails', function (): void {
    $root = Fixture::board([]);
    [$code, $stdout, $stderr] = Fixture::runBin('todo-md', ['start', 'TASK-ghost', '--assignee=Test (pi)', '--root=' . $root, '--model=glm-5.3-flash', '--thinking=high']);
    expectEquals(1, $code, 'should fail');
    expectContains('not found', $stderr, 'error message');
});

// ── Link rewriting ──────────────────────────────────────────────────────────

/** Create docs/ dir and a reference file under <root>/docs/. */
function makeRef(string $root, string $name = 'ref.md'): string
{
    $dir = "$root/docs";
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $path = "$dir/$name";
    file_put_contents($path, '# Ref');

    return $path;
}

/** Inject a markdown link into the "## 4. План реализации (Implementation Plan)" section. */
function injectLink(string $root, string $file, string $markdown): void
{
    $content = file_get_contents("$root/$file");
    $content = preg_replace(
        '/^## 4\. План реализации \(Implementation Plan\)/m',
        "## 4. План реализации (Implementation Plan)\n\n$markdown",
        $content,
    );
    file_put_contents("$root/$file", $content);
}

test('links: outbound rebased when moving deeper', function (): void {
    $task = Fixture::taskFile('TASK-out-link', 'Out');
    $root = Fixture::board(['todo/TASK-out-link.todo.md' => $task]);
    makeRef($root); // creates <root>/docs/ref.md
    injectLink($root, 'todo/TASK-out-link.todo.md', '- [ref](../docs/ref.md)');

    Fixture::runBin('todo-md', ['done', 'TASK-out-link', '--root=' . $root]);

    $content = file_get_contents("$root/todo/done/TASK-out-link.todo.md");
    expectContains('](../../docs/ref.md)', $content, 'outbound link rebased one level deeper');
});

test('links: outbound rebased when moving shallower', function (): void {
    $task = Fixture::taskFile('TASK-out-link2', 'Out2', ['status' => 'done']);
    $root = Fixture::board(['todo/done/TASK-out-link2.todo.md' => $task]);
    makeRef($root);
    injectLink($root, 'todo/done/TASK-out-link2.todo.md', '- [ref](../../docs/ref.md)');

    Fixture::runBin('todo-md', ['start', 'TASK-out-link2', '--assignee=Test (pi)', '--root=' . $root, '--model=glm-5.3-flash', '--thinking=high']);

    $content = file_get_contents("$root/todo/TASK-out-link2.todo.md");
    expectContains('](../docs/ref.md)', $content, 'outbound link rebased one level shallower');
});

test('links: inbound updated in referencing files', function (): void {
    $root = Fixture::board([
        'todo/TASK-inbound.todo.md'  => Fixture::taskFile('TASK-inbound', 'In'),
        'todo/EPIC-has-link.todo.md' => Fixture::taskFile('EPIC-has-link', 'Epic', ['type' => 'epic']),
    ]);
    injectLink($root, 'todo/EPIC-has-link.todo.md', '- [ ] [TASK-inbound](TASK-inbound.todo.md)');

    Fixture::runBin('todo-md', ['done', 'TASK-inbound', '--root=' . $root]);

    $epicAfter = file_get_contents("$root/todo/EPIC-has-link.todo.md");
    expectContains('(done/TASK-inbound.todo.md)', $epicAfter, 'inbound link updated to done/');
    expectNotContains('](TASK-inbound.todo.md)', $epicAfter, 'old inbound link gone');
});

test('links: inbound updated on reverse move', function (): void {
    $root = Fixture::board([
        'todo/TASK-inb-rev.todo.md' => Fixture::taskFile('TASK-inb-rev', 'Rev'),
        'todo/EPIC-inb-rev.todo.md' => Fixture::taskFile('EPIC-inb-rev', 'Epic', ['type' => 'epic']),
    ]);
    injectLink($root, 'todo/EPIC-inb-rev.todo.md', '- [ ] [TASK-inb-rev](TASK-inb-rev.todo.md)');

    Fixture::runBin('todo-md', ['done', 'TASK-inb-rev', '--root=' . $root]);
    Fixture::runBin('todo-md', ['start', 'TASK-inb-rev', '--assignee=Test (pi)', '--root=' . $root, '--model=glm-5.3-flash', '--thinking=high']);

    $epicAfter = file_get_contents("$root/todo/EPIC-inb-rev.todo.md");
    expectContains('](TASK-inb-rev.todo.md)', $epicAfter, 'inbound link restored');
});

test('links: http links left untouched', function (): void {
    $task = Fixture::taskFile('TASK-http-link', 'Http');
    $root = Fixture::board(['todo/TASK-http-link.todo.md' => $task]);
    injectLink($root, 'todo/TASK-http-link.todo.md', '- [PR](https://github.com/foo/bar/pull/1)');

    Fixture::runBin('todo-md', ['done', 'TASK-http-link', '--root=' . $root]);

    $content = file_get_contents("$root/todo/done/TASK-http-link.todo.md");
    expectContains('https://github.com/foo/bar/pull/1', $content, 'http link untouched');
});

// ── Validation guard ─────────────────────────────────────────────────────────

test('guard: transition rolls back on validation failure', function (): void {
    $task = Fixture::taskFile('TASK-rb-test', 'RB');
    $root = Fixture::board(['todo/TASK-rb-test.todo.md' => $task]);
    $ref  = makeRef($root, 'exists.md');
    injectLink($root, 'todo/TASK-rb-test.todo.md', '- [ref](../docs/exists.md)');

    // Break the link target AFTER creating it
    unlink($ref);

    [$code, $stdout, $stderr] = Fixture::runBin('todo-md', ['done', 'TASK-rb-test', '--root=' . $root]);
    expectEquals(1, $code, 'should fail on broken link');
    expectContains('rolled back', $stderr, 'rollback message');

    expectFileExists("$root/todo/TASK-rb-test.todo.md", 'original file intact');
    expectFileMissing("$root/todo/done/TASK-rb-test.todo.md", 'no file in done/');
    expectEquals('todo', frontMatterField("$root/todo/TASK-rb-test.todo.md", 'status'), 'status unchanged');
});

// ── Set ──────────────────────────────────────────────────────────────────────

test('set: field updated in place', function (): void {
    $root = Fixture::board([
        'todo/TASK-set-test.todo.md' => Fixture::taskFile('TASK-set-test', 'Set'),
    ]);
    [$code] = Fixture::runBin('todo-md', ['set', 'TASK-set-test', 'priority=P0', '--root=' . $root]);
    expectEquals(0, $code, 'set should succeed');
    expectEquals('P0', frontMatterField("$root/todo/TASK-set-test.todo.md", 'priority'), 'priority changed');
});

test('set: status delegates to transition', function (): void {
    $root = Fixture::board([
        'todo/TASK-set-status.todo.md' => Fixture::taskFile('TASK-set-status', 'SS'),
    ]);
    [$code] = Fixture::runBin('todo-md', ['set', 'TASK-set-status', 'status=done', '--root=' . $root]);
    expectEquals(0, $code, 'set status should succeed');
    expectFileExists("$root/todo/done/TASK-set-status.todo.md", 'moved to done/');
    expectEquals('done', frontMatterField("$root/todo/done/TASK-set-status.todo.md", 'status'), 'status done');
});

test('set: branch field', function (): void {
    $root = Fixture::board([
        'todo/TASK-set-branch.todo.md' => Fixture::taskFile('TASK-set-branch', 'Branch'),
    ]);
    Fixture::runBin('todo-md', ['set', 'TASK-set-branch', 'branch=task/foo-bar', '--root=' . $root]);
    expectEquals('task/foo-bar', frontMatterField("$root/todo/TASK-set-branch.todo.md", 'branch'), 'branch set');
});

test('set: multiple assignments applied in one call', function (): void {
    $root = Fixture::board([
        'todo/TASK-set-multi.todo.md' => Fixture::taskFile('TASK-set-multi', 'Multi'),
    ]);
    [$code, $out, $err] = Fixture::runBin('todo-md', [
        'set', 'TASK-set-multi', 'branch=fix/multi', 'pr=https://github.com/test/repo/pull/7', '--root=' . $root,
    ]);
    expectEquals(0, $code, "multi-assignment set should succeed\n$err");
    expectEquals('fix/multi', frontMatterField("$root/todo/TASK-set-multi.todo.md", 'branch'), 'branch set');
    expectEquals('https://github.com/test/repo/pull/7', frontMatterField("$root/todo/TASK-set-multi.todo.md", 'pr'), 'pr set');
});

test('set: same value succeeds without touching the file', function (): void {
    $root = Fixture::board([
        'todo/TASK-set-same.todo.md' => Fixture::taskFile('TASK-set-same', 'Same'),
    ]);
    $file   = "$root/todo/TASK-set-same.todo.md";
    $before = file_get_contents($file);
    [$code, $out, $err] = Fixture::runBin('todo-md', [
        'set', 'TASK-set-same', 'pr=https://github.com/test/repo/pull/1', '--root=' . $root,
    ]);
    expectEquals(0, $code, "idempotent set should succeed\n$err");
    expectContains('unchanged', $out, 'output notes the unchanged value');
    expectEquals($before, file_get_contents($file), 'file untouched');
});

test('set: unchanged value among changed ones is reported, file updated', function (): void {
    $root = Fixture::board([
        'todo/TASK-set-mixed.todo.md' => Fixture::taskFile('TASK-set-mixed', 'Mixed'),
    ]);
    [$code, $out, $err] = Fixture::runBin('todo-md', [
        'set', 'TASK-set-mixed', 'priority=P2', 'branch=fix/mixed', '--root=' . $root,
    ]);
    expectEquals(0, $code, "mixed set should succeed\n$err");
    expectContains('unchanged: priority', $out, 'unchanged field reported');
    expectEquals('fix/mixed', frontMatterField("$root/todo/TASK-set-mixed.todo.md", 'branch'), 'changed field applied');
    expectEquals('P2', frontMatterField("$root/todo/TASK-set-mixed.todo.md", 'priority'), 'unchanged field intact');
});

test('set: all assignments unchanged is a successful no-op', function (): void {
    $root = Fixture::board([
        'todo/TASK-set-noop.todo.md' => Fixture::taskFile('TASK-set-noop', 'Noop'),
    ]);
    $file   = "$root/todo/TASK-set-noop.todo.md";
    $before = file_get_contents($file);
    [$code, $out, $err] = Fixture::runBin('todo-md', [
        'set', 'TASK-set-noop', 'branch=', 'pr=https://github.com/test/repo/pull/1', '--root=' . $root,
    ]);
    expectEquals(0, $code, "all-unchanged set should succeed\n$err");
    expectContains('(unchanged)', $out, 'output notes nothing changed');
    expectEquals($before, file_get_contents($file), 'file untouched');
});

test('set: non-assignment argument is an error, nothing applied', function (): void {
    $root = Fixture::board([
        'todo/TASK-set-junk.todo.md' => Fixture::taskFile('TASK-set-junk', 'Junk'),
    ]);
    [$code, $out, $err] = Fixture::runBin('todo-md', [
        'set', 'TASK-set-junk', 'branch=fix/junk', 'oops', '--root=' . $root,
    ]);
    expectEquals(1, $code, 'malformed assignment must fail');
    expectContains('must be <field>=<value>', $err, 'malformed assignment error');
    expectEquals(null, frontMatterField("$root/todo/TASK-set-junk.todo.md", 'branch'), 'nothing applied');
});

test('set: status cannot be combined with other fields', function (): void {
    $root = Fixture::board([
        'todo/TASK-set-mix.todo.md' => Fixture::taskFile('TASK-set-mix', 'Mix'),
    ]);
    [$code, $out, $err] = Fixture::runBin('todo-md', [
        'set', 'TASK-set-mix', 'status=done', 'branch=fix/mix', '--root=' . $root,
    ]);
    expectEquals(1, $code, 'status mixed with other fields must fail');
    expectContains('alone', $err, 'status-alone error');
    expectFileExists("$root/todo/TASK-set-mix.todo.md", 'file not moved');
    expectFileMissing("$root/todo/done/TASK-set-mix.todo.md", 'not in done/');
    expectEquals(null, frontMatterField("$root/todo/TASK-set-mix.todo.md", 'branch'), 'nothing applied');
});

// ── Model via explicit --model / --thinking keys on start ───────────────────

test('transition: start --model/--thinking enrich the assignee', function (): void {
    $root = Fixture::board([
        'todo/TASK-tr-key.todo.md' => Fixture::taskFile('TASK-tr-key', 'Key'),
    ]);
    [$code, , $err] = Fixture::runBin('todo-md', [
        'start', 'TASK-tr-key', '--assignee=Тест (pi)', '--root=' . $root,
        '--model=glm-5.3-flash', '--thinking=max',
    ]);
    expectEquals(0, $code, "start should succeed\n$err");
    expectEquals('Тест (pi@glm-5.3-flash~max)', frontMatterField("$root/todo/TASK-tr-key.todo.md", 'assignee'), 'assignee enriched');
});

test('transition: start without keys fails even with harness env set', function (): void {
    $root = Fixture::board([
        'todo/TASK-tr-key-raw.todo.md' => Fixture::taskFile('TASK-tr-key-raw', 'Key raw'),
    ]);
    [$code, , $err] = Fixture::runBin('todo-md', [
        'start', 'TASK-tr-key-raw', '--assignee=Тест (pi)', '--root=' . $root,
    ], null, ['PI_MODEL' => 'glm-5.3-flash', 'PI_REASONING_LEVEL' => 'max']);
    expectEquals(1, $code, 'missing --model must fail the start');
    expectContains('--model=<модель> is required', $err, 'message');
    expectEquals('todo', frontMatterField("$root/todo/TASK-tr-key-raw.todo.md", 'status'), 'failed start must not change status');
    expectEquals('Test (pi)', frontMatterField("$root/todo/TASK-tr-key-raw.todo.md", 'assignee'), 'assignee untouched');
});

test('transition: start --thinking without --model fails', function (): void {
    $root = Fixture::board([
        'todo/TASK-tr-key-level.todo.md' => Fixture::taskFile('TASK-tr-key-level', 'Key level'),
    ]);
    [$code, , $err] = Fixture::runBin('todo-md', [
        'start', 'TASK-tr-key-level', '--assignee=Тест (pi)', '--root=' . $root, '--thinking=high',
    ]);
    expectEquals(1, $code, '--thinking without --model should fail');
    expectContains('--model=<модель> is required', $err, 'the missing-model check fires first');
    expectEquals('todo', frontMatterField("$root/todo/TASK-tr-key-level.todo.md", 'status'), 'failed start must not change status');
});

// ── Required keys on recorded participants (owner directive 2026-12-18) ─────

test('transition: review --assignee without keys fails', function (): void {
    $root = Fixture::board([
        'todo/TASK-tr-nk.todo.md' => Fixture::taskFile('TASK-tr-nk', 'No keys'),
    ]);
    [$code, , $err] = Fixture::runBin('todo-md', [
        'review', 'TASK-tr-nk', '--assignee=Тест (pi)', '--root=' . $root,
    ]);
    expectEquals(1, $code, 'assignee without --model must fail');
    expectContains('--model=<модель> is required', $err, 'message');
    expectEquals('todo', frontMatterField("$root/todo/TASK-tr-nk.todo.md", 'status'), 'status unchanged');
});

test('transition: review --model/--thinking without --assignee fails', function (): void {
    $root = Fixture::board([
        'todo/TASK-tr-nk2.todo.md' => Fixture::taskFile('TASK-tr-nk2', 'No assignee'),
    ]);
    [$code, , $err] = Fixture::runBin('todo-md', [
        'review', 'TASK-tr-nk2', '--root=' . $root, '--model=glm-5.3-flash', '--thinking=high',
    ]);
    expectEquals(1, $code, 'keys without --assignee must not be a silent no-op');
    expectContains('--model/--thinking apply to --assignee', $err, 'message');
    expectEquals('todo', frontMatterField("$root/todo/TASK-tr-nk2.todo.md", 'status'), 'status unchanged');
});

test('transition: set status=in_progress without assignee fails', function (): void {
    $root = Fixture::board([
        'todo/TASK-tr-nk3.todo.md' => Fixture::taskFile('TASK-tr-nk3', 'Set path'),
    ]);
    [$code, , $err] = Fixture::runBin('todo-md', [
        'set', 'TASK-tr-nk3', 'status=in_progress', '--root=' . $root,
    ]);
    expectEquals(1, $code, 'set status=in_progress follows the same rule as start');
    expectContains('--assignee=<role> is required when moving to in_progress', $err, 'message');
    expectEquals('todo', frontMatterField("$root/todo/TASK-tr-nk3.todo.md", 'status'), 'status unchanged');
});
