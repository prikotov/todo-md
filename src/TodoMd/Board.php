<?php

declare(strict_types=1);

namespace TodoMd;

/**
 * Board operations: atomic state transitions, creation, and field editing.
 *
 * Every mutating operation:
 *  1. Reads affected files into memory.
 *  2. Computes changes (status, folder move, outbound + inbound link rewrite).
 *  3. Applies changes to disk.
 *  4. Runs the validator; on failure rolls back ALL touched files.
 *
 * Throws BoardException on any failure (after rollback).
 */
final class Board
{
    // ══════════════════════════════════════════════════════════════════════════
    //  Path helpers
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Resolve the project root containing a todo/ directory.
     * Walks up from $cwd until todo/ is found.
     */
    public static function resolveRoot(string $cwd): string
    {
        $cwd = realpath($cwd) ?: $cwd;
        if (is_dir($cwd . '/todo')) {
            return $cwd;
        }

        $dir = $cwd;
        while ($dir !== '/' && $dir !== '') {
            $parent = dirname($dir);
            if ($parent === $dir) {
                break;
            }
            if (is_dir($parent . '/todo')) {
                return $parent;
            }
            $dir = $parent;
        }

        throw new BoardException("no todo/ directory found in or above: $cwd");
    }

    /**
     * Normalise a relative path against a base, resolving . and .. without
     * requiring the target to exist on disk.
     */
    public static function resolvePath(string $base, string $relative): string
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $relative = str_replace('\\', '/', $relative);
            $base     = str_replace('\\', '/', $base);
        }

        if (str_starts_with($relative, '/')) {
            $absolute = $relative;
        } else {
            $absolute = rtrim($base, '/') . '/' . $relative;
        }

        $parts      = explode('/', $absolute);
        $normalized = [];
        foreach ($parts as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($normalized !== []) {
                    array_pop($normalized);
                }
                continue;
            }
            $normalized[] = $part;
        }

        $result = implode('/', $normalized);

        return str_starts_with($absolute, '/') ? '/' . $result : $result;
    }

    /**
     * Compute a relative path from $fromDir to $toAbs (both normalised absolute).
     */
    public static function makeRelative(string $fromDir, string $toAbs): string
    {
        $fromParts = explode('/', trim(self::resolvePath($fromDir, '.'), '/'));
        $toParts   = explode('/', trim($toAbs, '/'));

        // strip common prefix
        while ($fromParts !== [] && $toParts !== [] && $fromParts[0] === $toParts[0]) {
            array_shift($fromParts);
            array_shift($toParts);
        }

        $up      = count($fromParts);
        $result  = str_repeat('../', $up) . implode('/', $toParts);

        return $result === '' ? '.' : $result;
    }

    // ══════════════════════════════════════════════════════════════════════════
    //  Timestamp
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Deterministic lifecycle timestamp rendered in UTC with an explicit
     * timezone label: `YYYY-MM-DD HH:MM:SS UTC (unix_ts)`.
     *
     * The output never depends on the process `date.timezone` ini or the
     * machine locale, so files written on different machines carry an
     * unambiguous wall-clock part; the Unix timestamp stays the single
     * source of truth for all duration math (see DATES.md). Both parts come
     * from one DateTimeImmutable instant, so they can never disagree across
     * a second boundary.
     */
    public static function nowTimestamp(): string
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return $now->format('Y-m-d H:i:s') . ' UTC (' . $now->getTimestamp() . ')';
    }

    /**
     * Deterministic today date in UTC (`YYYY-MM-DD`) — same machine-
     * independence contract as {@see self::nowTimestamp()}.
     */
    public static function todayDate(): string
    {
        return gmdate('Y-m-d');
    }

    // ══════════════════════════════════════════════════════════════════════
    //  Participant model (explicit CLI keys)
    // ══════════════════════════════════════════════════════════════════════

    /**
     * Append `@model[~level]` to a participant from the explicit `--model` /
     * `--thinking` options.
     *
     * The CLI never reads the harness environment: values arrive as keys, so
     * the recording works for any agent and does not depend on PI_MODEL /
     * PI_REASONING_LEVEL being set (see MODELS.md).
     *
     * Rules: no keys → untouched; a bare `Роль (агент)` gets the model; an
     * existing model rejects `--model` but accepts `--thinking`; anything else
     * (malformed participant, bad id, value outside the project `models` /
     * `thinking_levels` lists) is an error — explicit input must not degrade
     * silently.
     *
     * @param array{model?: string|null, thinking?: string|null} $opts
     * @throws BoardException
     */
    public static function withModel(string $participant, string $root, array $opts): string
    {
        $model       = trim((string) ($opts['model'] ?? ''));
        $thinking    = trim((string) ($opts['thinking'] ?? ''));
        $participant = trim($participant);

        if ($model === '' && $thinking === '') {
            return $participant;
        }

        $config = Validator::loadConfig($root);
        $levels = $config['thinking_levels'] !== [] ? $config['thinking_levels'] : Parser::THINKING_LEVELS;

        // `Роль (агент@модель)` — the model is already there.
        if (preg_match('/^(.+) \(([a-z0-9][a-z0-9_-]*)@([^)]+)\)$/u', $participant, $m)) {
            if ($model !== '') {
                throw new BoardException(
                    "participant `$participant` already carries a model — drop --model or remove the model from the participant",
                );
            }
            $spec = $m[3];
            if (preg_match('/~([a-z]+)$/D', $spec, $tm) && in_array($tm[1], $levels, true)) {
                throw new BoardException(
                    "participant `$participant` already carries a thinking level — drop --thinking or remove `~{$tm[1]}` from the participant",
                );
            }
            self::assertThinking($thinking, $levels);

            return "{$m[1]} ({$m[2]}@$spec~$thinking)";
        }

        // `Роль (агент)` — bare participant, append the model.
        if (preg_match('/^(.+) \(([a-z0-9][a-z0-9_-]*)\)$/u', $participant, $m)) {
            if ($model === '') {
                throw new BoardException("--thinking requires --model — `$participant` has no model to attach the level to");
            }
            self::assertModel($model, $config, $levels);
            self::assertThinking($thinking, $levels);

            $enriched = "{$m[1]} ({$m[2]}@$model";
            if ($thinking !== '') {
                $enriched .= '~' . $thinking;
            }

            return $enriched . ')';
        }

        throw new BoardException(
            "cannot apply --model/--thinking to `$participant` — expected `Роль (агент)` or `Роль (агент@модель)`",
        );
    }

    /**
     * A recorded participant must carry the model and the thinking level:
     * explicit `--model` / `--thinking` keys are required, so a bare
     * `Роль (агент)` cannot be written from the CLI (owner directive
     * 2026-12-18; mirrors the `history` requirement). Legacy files with
     * bare participants stay valid — the validator is unchanged.
     *
     * @throws BoardException
     */
    private static function assertParticipantKeys(string $participant, string $model, string $thinking): void
    {
        if ($model === '') {
            throw new BoardException(
                "--model=<модель> is required — the participant `$participant` records who did the work and on which model (see MODELS.md)",
            );
        }
        if ($thinking === '') {
            throw new BoardException("--thinking=<уровень> is required for `$participant` (e.g. high)");
        }
    }

    /**
     * @param array{roles: list<string>, agents: list<string>, models: list<string>, thinking_levels: list<string>, strict: bool} $config
     * @param list<string> $levels
     */
    private static function assertModel(string $model, array $config, array $levels): void
    {
        if (!preg_match('/^[a-z0-9][a-z0-9.:_~-]*$/', $model)) {
            throw new BoardException("--model must be a lowercase id like `glm-5.3-flash` — got `$model`");
        }
        if (preg_match('/~([a-z]+)$/D', $model, $tm) && in_array($tm[1], $levels, true)) {
            throw new BoardException("--model must not carry a thinking level — pass `~{$tm[1]}` as --thinking");
        }
        if ($config['models'] !== [] && !in_array($model, $config['models'], true)) {
            throw new BoardException('--model `' . $model . '` is not in the project models list: ' . implode(', ', $config['models']));
        }
    }

    /**
     * @param list<string> $levels
     */
    private static function assertThinking(string $thinking, array $levels): void
    {
        if ($thinking === '') {
            return;
        }
        if (!preg_match('/^[a-z]+$/', $thinking) || !in_array($thinking, $levels, true)) {
            throw new BoardException('--thinking must be one of: ' . implode(', ', $levels) . " — got `$thinking`");
        }
    }

    // ══════════════════════════════════════════════════════════════════════════
    //  Front matter manipulation (line-surgical, preserves formatting)
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Set a front-matter field value in raw content. If the field exists,
     * replaces its value; otherwise inserts before the closing ---.
     */
    public static function setFieldInContent(string $content, string $field, string $value): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $content);
        if ($lines === false || $lines === [] || trim($lines[0]) !== '---') {
            return $content;
        }

        $closing = null;
        $count   = count($lines);
        for ($i = 1; $i < $count; $i++) {
            if (trim($lines[$i]) === '---') {
                $closing = $i;
                break;
            }
        }
        if ($closing === null) {
            return $content;
        }

        $pattern = '/^' . preg_quote($field, '/') . ':/';
        $found   = false;
        for ($i = 1; $i < $closing; $i++) {
            if (preg_match($pattern, $lines[$i])) {
                if (in_array($field, Parser::PARTICIPANT_LISTS, true)) {
                    $end = $i + 1;
                    while ($end < $closing && preg_match('/^(?:\s|#|$)/', $lines[$end])) {
                        $end++;
                    }
                    $comments = array_values(array_filter(
                        array_slice($lines, $i + 1, $end - $i - 1),
                        static fn(string $line): bool => trim($line) === '' || str_starts_with(ltrim($line), '#'),
                    ));
                    array_splice($lines, $i + 1, $end - $i - 1, $comments);
                }
                $lines[$i] = "$field: $value";
                $found     = true;
                break;
            }
        }

        if (!$found) {
            array_splice($lines, $closing, 0, "$field: $value");
        }

        $eol = str_contains($content, "\r\n") ? "\r\n" : "\n";

        return implode($eol, $lines);
    }

    /**
     * True when raw content starts with a closed front-matter block.
     */
    private static function hasFrontMatter(string $content): bool
    {
        $lines = preg_split('/\r\n|\r|\n/', $content);
        if ($lines === false || $lines === [] || trim($lines[0]) !== '---') {
            return false;
        }

        $count = count($lines);
        for ($i = 1; $i < $count; $i++) {
            if (trim($lines[$i]) === '---') {
                return true;
            }
        }

        return false;
    }

    /**
     * Read a front-matter field value from raw content (null if absent).
     */
    public static function getFieldFromContent(string $content, string $field): ?string
    {
        $parsed = Parser::parseFrontMatter(Parser::removeBom($content));
        if ($parsed['error'] !== null) {
            return null;
        }
        $warnings    = [];
        $frontMatter = Parser::parseSimpleYaml($parsed['frontMatter'], $warnings);
        $value       = $frontMatter[$field] ?? null;

        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }

        return $value === null || $value === '' ? null : $value;
    }

    // ══════════════════════════════════════════════════════════════════════════
    //  Link rewriting
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Rebase all relative markdown links in $content from $fromDir to $toDir.
     * Preserves fragments and query strings.
     */
    public static function rewriteOutboundLinks(string $content, string $fromDir, string $toDir): string
    {
        if ($fromDir === $toDir) {
            return $content;
        }

        // [text](target)  — capture the full match and the target group
        return preg_replace_callback(
            '/(!?)\[([^\]\n]*)]\(([^)\n]+)\)/',
            static function (array $m) use ($fromDir, $toDir): string {
                [$full, $bang, $text, $rawTarget] = $m;
                // skip images
                if ($bang === '!') {
                    return $full;
                }

                $target = Parser::normalizeMarkdownLinkTarget($rawTarget);
                if ($target === null || Parser::shouldSkipLinkTarget($target)) {
                    return $full;
                }

                // split fragment/query
                $hashPos = strpos($target, '#');
                $qPos    = strpos($target, '?');
                $cutPos  = min(
                    $hashPos === false ? PHP_INT_MAX : $hashPos,
                    $qPos === false ? PHP_INT_MAX : $qPos,
                );
                $suffix  = $cutPos === PHP_INT_MAX ? '' : substr($target, $cutPos);
                $path    = $cutPos === PHP_INT_MAX ? $target : substr($target, 0, $cutPos);

                if ($path === '') {
                    return $full;
                }

                // absolute path — leave as-is
                if (str_starts_with($path, '/')) {
                    return $full;
                }

                $absTarget = self::resolvePath($fromDir, $path);
                $newRel    = self::makeRelative($toDir, $absTarget);

                return "[$text]($newRel$suffix)";
            },
            $content,
        ) ?? $content;
    }

    /**
     * Update links in OTHER .todo.md files that point to $oldFile, so they
     * point to $newFile instead. Returns the list of files that were modified.
     *
     * @return list<string>
     */
    public static function computeInboundRewrites(string $root, string $oldFile, string $newFile): array
    {
        if (realpath($oldFile) === realpath($newFile)) {
            return [];
        }

        $todoDir  = $root . '/todo';
        $oldNorm  = self::resolvePath($todoDir, '.'); // base for normalisation

        $allFiles = Parser::findTodoFiles($root);
        $changes  = [];

        foreach ($allFiles as $linker) {
            if (realpath($linker) === realpath($oldFile)) {
                continue;
            }

            $content = file_get_contents($linker);
            if ($content === false) {
                continue;
            }

            $linkerDir = dirname($linker);
            $modified  = preg_replace_callback(
                '/(!?)\[([^\]\n]*)]\(([^)\n]+)\)/',
                static function (array $m) use ($linkerDir, $oldFile, $newFile): string {
                    [$full, $bang, $text, $rawTarget] = $m;
                    if ($bang === '!') {
                        return $full;
                    }
                    $target = Parser::normalizeMarkdownLinkTarget($rawTarget);
                    if ($target === null || Parser::shouldSkipLinkTarget($target)) {
                        return $full;
                    }

                    $path = explode('#', $target, 2)[0];
                    $path = explode('?', $path, 2)[0];
                    if ($path === '' || str_starts_with($path, '/')) {
                        return $full;
                    }

                    $resolved = self::resolvePath($linkerDir, $path);
                    $oldReal  = self::resolvePath(dirname($oldFile), basename($oldFile));
                    $newReal  = self::resolvePath(dirname($newFile), basename($newFile));

                    if ($resolved !== $oldReal) {
                        return $full;
                    }

                    $newRel = self::makeRelative($linkerDir, $newReal);

                    // preserve fragment/query
                    $suffix = '';
                    $hpos   = strpos($target, '#');
                    $qpos   = strpos($target, '?');
                    if ($hpos !== false || $qpos !== false) {
                        $cut  = min($hpos !== false ? $hpos : PHP_INT_MAX, $qpos !== false ? $qpos : PHP_INT_MAX);
                        $suffix = substr($target, $cut);
                    }

                    return "[$text]($newRel$suffix)";
                },
                $content,
            ) ?? $content;

            if ($modified !== $content) {
                $changes[$linker] = $modified;
            }
        }

        return $changes;
    }

    // ══════════════════════════════════════════════════════════════════════════
    //  Transition (start / review / done / cancel / backlog / todo)
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Resolve the single file for an ID, refusing ambiguous boards: two files
     * carrying the same ID are contradictory copies of one task, so ID
     * commands must fail instead of silently editing one of them.
     *
     * @return string absolute path
     * @throws BoardException when the ID is missing or duplicated
     */
    private static function requireFileById(string $root, string $id): string
    {
        $files = Parser::findAllFilesById($root, $id);
        if ($files === []) {
            throw new BoardException("task not found: $id");
        }
        if (count($files) > 1) {
            $entries = Parser::findDuplicateIds($files)[$id] ?? [];
            throw new BoardException("duplicate task ID `$id`: " . Parser::formatDuplicateEntries($entries, $root));
        }

        return $files[0];
    }

    /**
     * Atomically transition a task/epic to a new status.
     *
     * @param array $opts
     * @return string success message
     * @throws BoardException
     */
    public static function transition(string $root, string $id, string $newStatus, array $opts = []): string
    {
        if (!in_array($newStatus, Parser::STATUSES, true)) {
            throw new BoardException("unknown status: $newStatus");
        }

        $file = self::requireFileById($root, $id);

        $content   = file_get_contents($file);
        if ($content === false) {
            throw new BoardException("cannot read file: $file");
        }

        $oldStatus = self::getFieldFromContent($content, 'status');

        // 'done' requires a PR link
        if ($newStatus === 'done') {
            $pr = self::getFieldFromContent($content, 'pr');
            if ($pr === null || trim($pr) === '') {
                throw new BoardException("field `pr` must be set before done — use: todo-md set $id pr=<url>");
            }
        }

        // A recorded participant must carry the model and the thinking level
        // (owner directive 2026-12-18, mirrors the `history` requirement):
        // `in_progress` always records the assignee; other statuses record it
        // only when --assignee is passed. Keys without an assignee are a
        // silent no-op today — make that an explicit error instead.
        $assignee = trim((string) ($opts['assignee'] ?? ''));
        $model    = trim((string) ($opts['model'] ?? ''));
        $thinking = trim((string) ($opts['thinking'] ?? ''));

        if ($newStatus === 'in_progress' && $assignee === '') {
            throw new BoardException('--assignee=<role> is required when moving to in_progress — the record captures who does the work');
        }

        if ($assignee !== '') {
            self::assertParticipantKeys($assignee, $model, $thinking);
        } elseif ($model !== '' || $thinking !== '') {
            throw new BoardException('--model/--thinking apply to --assignee — pass --assignee=<role> or drop the keys');
        }

        // ── Compute new content ──────────────────────────────────────────────
        $newContent = $content;
        $newContent = self::setFieldInContent($newContent, 'status', $newStatus);

        $lifecycleField = Parser::LIFECYCLE_FIELD[$newStatus] ?? null;
        if ($lifecycleField !== null) {
            $newContent = self::setFieldInContent($newContent, $lifecycleField, self::nowTimestamp());
        }

        if (($opts['assignee'] ?? null) !== null) {
            $assignee = self::withModel((string) $opts['assignee'], $root, $opts);
            $newContent = self::setFieldInContent($newContent, 'assignee', $assignee);
        }

        // ── Compute new path ─────────────────────────────────────────────────
        $subfolder  = Parser::folderForStatus($newStatus);
        $todoDir    = $root . '/todo';
        $newDir     = $subfolder === '' ? $todoDir : "$todoDir/$subfolder";
        $newPath    = "$newDir/" . basename($file);
        $oldDir     = dirname($file);
        $moved      = realpath($file) !== realpath($newPath);

        // ── Rewrite outbound links ───────────────────────────────────────────
        if ($moved) {
            $newContent = self::rewriteOutboundLinks($newContent, $oldDir, $newDir);
        }

        // ── Compute inbound rewrites ─────────────────────────────────────────
        $inbound = $moved ? self::computeInboundRewrites($root, $file, $newPath) : [];

        // ── Snapshot for rollback ────────────────────────────────────────────
        $snapshot = [
            $file => $content,
        ];
        foreach (array_keys($inbound) as $inboundFile) {
            $snapshot[$inboundFile] = file_get_contents($inboundFile) ?: '';
        }

        // ── Apply ────────────────────────────────────────────────────────────
        self::applyTransition($file, $newPath, $newContent, $inbound);

        // ── Validate ─────────────────────────────────────────────────────────
        $result = Validator::checkOnBoard($root, $newPath);
        if ($result['errors'] !== []) {
            self::rollback($snapshot, $newPath);
            throw new BoardException(
                "validation failed after transition — rolled back:\n  "
                . implode("\n  ", $result['errors']),
            );
        }

        $verb = self::statusVerb($newStatus);
        $rel  = Parser::makeRelativePath($newPath, $root);
        $extra = $result['warnings'] !== []
            ? ' (' . count($result['warnings']) . ' warning(s))'
            : '';

        return "$verb $id → $newStatus ($rel)$extra";
    }

    // ══════════════════════════════════════════════════════════════════════════
    //  Create
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * @param array{
     *   type?: string, title?: string, value?: string, complexity?: string,
     *   priority?: string, author?: string, status?: string, epic?: string,
     *   depends_on?: string, model?: string|null, thinking?: string|null
     * } $opts
     * @return string success message
     * @throws BoardException
     */
    public static function create(string $root, string $id, array $opts = []): string
    {
        $kind = Parser::detectKind($id);
        if ($kind === null) {
            throw new BoardException("ID must start with TASK- or EPIC- and be kebab-case: $id");
        }
        if (!preg_match('/^(TASK|EPIC)-[a-z0-9][a-z0-9-]*$/', $id)) {
            throw new BoardException("ID must be kebab-case (lowercase, hyphens): $id");
        }

        // collision check
        $existing = Parser::findFileById($root, $id);
        if ($existing !== null) {
            throw new BoardException("already exists: $id (" . Parser::makeRelativePath($existing, $root) . ')');
        }

        $status = $opts['status'] ?? 'todo';
        if (!in_array($status, Parser::STATUSES, true)) {
            throw new BoardException("unknown status: $status");
        }

        // The author is a recorded participant: model and thinking keys are
        // required (owner directive 2026-12-18; mirrors `history` and `start`).
        self::assertParticipantKeys(
            (string) ($opts['author'] ?? ''),
            trim((string) ($opts['model'] ?? '')),
            trim((string) ($opts['thinking'] ?? '')),
        );

        $title = $opts['title'] ?? self::defaultTitle($id);

        $opts['author'] = self::withModel($opts['author'] ?? 'Исполнитель (pi)', $root, $opts);

        $isEpic = $kind === 'epic';
        $type   = $isEpic ? 'epic' : ($opts['type'] ?? null);
        if (!$isEpic && ($type === null || !in_array($type, Parser::TASK_TYPES, true))) {
            throw new BoardException(
                '--type is required for tasks, one of: ' . implode(', ', Parser::TASK_TYPES),
            );
        }

        $content = $isEpic
            ? self::renderEpicSkeleton($id, $title, $opts)
            : self::renderTaskSkeleton($id, $title, $type, $opts, $status);

        // ── Write to canonical folder ────────────────────────────────────────
        $subfolder = Parser::folderForStatus($status);
        $todoDir   = $root . '/todo';
        $dir       = $subfolder === '' ? $todoDir : "$todoDir/$subfolder";
        $newPath   = "$dir/$id.todo.md";

        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }


        file_put_contents($newPath, $content);

        // ── Validate ─────────────────────────────────────────────────────────
        $result = Validator::checkOnBoard($root, $newPath);
        if ($result['errors'] !== []) {
            @unlink($newPath);
            throw new BoardException(
                "validation failed after create — file removed:\n  "
                . implode("\n  ", $result['errors']),
            );
        }

        $rel = Parser::makeRelativePath($newPath, $root);

        return "created $id ($rel)";
    }

    // ══════════════════════════════════════════════════════════════════════════
    //  Set field
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * Point-edit a front-matter field. If the field is `status`, delegates to
     * transition() so folder + links stay in sync.
     *
     * @param array $opts
     * @return string success message
     * @throws BoardException
     */
    public static function setField(string $root, string $id, string $field, string $value, array $opts = []): string
    {
        if ($field === 'status') {
            return self::transition($root, $id, $value, $opts);
        }

        $file = self::requireFileById($root, $id);

        $content    = file_get_contents($file) ?: '';
        $newContent = self::setFieldInContent($content, $field, $value);
        if ($newContent === $content) {
            if (self::hasFrontMatter($content)) {
                // The field already carries this value — nothing to write,
                // the call still succeeds (idempotent set).
                $rel = Parser::makeRelativePath($file, $root);

                return "set $id.$field = $value (unchanged) ($rel)";
            }
            throw new BoardException("could not set field (no front matter?): $field");
        }

        $snapshot = [$file => $content];


        file_put_contents($file, $newContent);

        $result = Validator::checkOnBoard($root, $file);
        if ($result['errors'] !== []) {
            self::rollback($snapshot, null);
            throw new BoardException(
                "validation failed after set — rolled back:\n  "
                . implode("\n  ", $result['errors']),
            );
        }

        $rel = Parser::makeRelativePath($file, $root);

        return "set $id.$field = $value ($rel)";
    }

    /**
     * Point-edit several front-matter fields in a single atomic write.
     * All fields are applied in memory first; the file is written and
     * validated only if every assignment succeeded. `status` is not allowed
     * here — it delegates to transition() via setField().
     *
     * @param array<string, string> $fields  field => value, insertion order kept
     * @param array $opts
     * @return string success message
     * @throws BoardException
     */
    public static function setFields(string $root, string $id, array $fields, array $opts = []): string
    {
        if ($fields === []) {
            throw new BoardException('no fields to set');
        }
        if (array_key_exists('status', $fields)) {
            throw new BoardException('`status` cannot be combined with other fields — set it alone: set ' . $id . ' status=<value>');
        }

        $file = self::requireFileById($root, $id);

        $content = file_get_contents($file) ?: '';
        if (!self::hasFrontMatter($content)) {
            throw new BoardException('could not set field (no front matter?): ' . array_key_first($fields));
        }

        // Apply every assignment in memory before touching the disk
        // (all-or-nothing). An assignment that leaves the value as-is is
        // not an error — it is reported in the result message.
        $newContent = $content;
        $unchanged  = [];
        foreach ($fields as $field => $value) {
            $updated = self::setFieldInContent($newContent, $field, $value);
            if ($updated === $newContent) {
                $unchanged[] = $field;
                continue;
            }
            $newContent = $updated;
        }

        $applied = [];
        foreach ($fields as $field => $value) {
            $applied[] = "$field = $value";
        }

        $rel = Parser::makeRelativePath($file, $root);

        if ($newContent === $content) {
            return 'set ' . $id . ': ' . implode(', ', $applied) . " (unchanged) ($rel)";
        }

        $snapshot = [$file => $content];

        file_put_contents($file, $newContent);

        $result = Validator::checkOnBoard($root, $file);
        if ($result['errors'] !== []) {
            self::rollback($snapshot, null);
            throw new BoardException(
                "validation failed after set — rolled back:\n  "
                . implode("\n  ", $result['errors']),
            );
        }

        $note = $unchanged === [] ? '' : ' (unchanged: ' . implode(', ', $unchanged) . ')';

        return 'set ' . $id . ': ' . implode(', ', $applied) . "$note ($rel)";
    }

    // ══════════════════════════════════════════════════════════════════════
    //  Change history
    // ══════════════════════════════════════════════════════════════════════

    /**
     * Append a row to the «История изменений (Change History)» table of a
     * task/epic. The date comes from the CLI clock in the lifecycle format
     * (`YYYY-MM-DD HH:MM:SS UTC (unix_ts)` — deterministic UTC with an
     * explicit zone label); the participant is built from the
     * explicit `role` opt with `withModel` — same rules as create/start.
     *
     * The row is inserted after the last table row of the section; the
     * file's newline style and trailing-newline state are preserved. The
     * file is validated BEFORE the write: a broken file is never modified,
     * so there is nothing to roll back. The added row itself is valid by
     * construction (CLI date, withModel participant, pipe-free text).
     *
     * @param array{role?: string|null, agent?: string|null, model?: string|null, thinking?: string|null} $opts
     * @return string the added table row
     * @throws BoardException
     */
    public static function appendHistory(string $root, string $id, string $change, array $opts = []): string
    {
        $file = self::requireFileById($root, $id);

        $content = file_get_contents($file);
        if ($content === false) {
            throw new BoardException("cannot read file: $file");
        }

        $change = trim($change);
        if ($change === '') {
            throw new BoardException('history change text must not be empty');
        }
        if (str_contains($change, '|')) {
            throw new BoardException('history change text must not contain `|`');
        }
        if (str_contains($change, "\n") || str_contains($change, "\r")) {
            throw new BoardException('history change text must not contain a line break');
        }

        $role  = trim((string) ($opts['role'] ?? ''));
        $agent = trim((string) ($opts['agent'] ?? ''));
        if ($role === '' || $agent === '') {
            throw new BoardException('both role and agent are required to record a history participant');
        }

        $pre = Validator::checkOnBoard($root, $file);
        if ($pre['errors'] !== []) {
            throw new BoardException(
                "file has validation errors — fix them before appending history:\n  "
                . implode("\n  ", $pre['errors']),
            );
        }

        $participant = self::withModel("{$role} ({$agent})", $root, $opts);
        $row         = '| ' . self::nowTimestamp() . ' | ' . $participant . ' | ' . $change . ' |';

        file_put_contents($file, self::insertHistoryRow($content, $row));

        return $row;
    }

    /**
     * Insert a history row after the last table row of the
     * «История изменений (Change History)» section (same heading anchor as
     * the validator). Throws when the section or its table is missing.
     */
    private static function insertHistoryRow(string $content, string $row): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $content);
        if ($lines === false) {
            throw new BoardException('cannot split file content into lines');
        }

        $count        = count($lines);
        $sectionStart = null;
        for ($i = 0; $i < $count; $i++) {
            if (preg_match('/^##\s+.*Change History/i', $lines[$i])) {
                $sectionStart = $i;
                break;
            }
        }
        if ($sectionStart === null) {
            throw new BoardException('change history section not found — expected a `## … Change History` heading');
        }

        $sectionEnd = $count;
        for ($i = $sectionStart + 1; $i < $count; $i++) {
            if (preg_match('/^##\s+/', $lines[$i])) {
                $sectionEnd = $i;
                break;
            }
        }

        $lastRow = null;
        for ($i = $sectionStart + 1; $i < $sectionEnd; $i++) {
            if (str_starts_with(trim($lines[$i]), '|')) {
                $lastRow = $i;
            }
        }
        if ($lastRow === null) {
            throw new BoardException('change history table not found — no `|` rows under the section heading');
        }

        array_splice($lines, $lastRow + 1, 0, $row);

        $eol = str_contains($content, "\r\n") ? "\r\n" : "\n";

        return implode($eol, $lines);
    }

    // ══════════════════════════════════════════════════════════════════════════
    //  Skeleton rendering
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * @param array<string, string> $opts
     */
    private static function renderTaskSkeleton(string $id, string $title, string $type, array $opts, string $status): string
    {
        $author     = $opts['author'] ?? 'Исполнитель (pi)';
        $now        = self::nowTimestamp();
        $dependsOn  = $opts['depends_on'] ?? '';
        $epic       = $opts['epic'] ?? '';

        $fm = [
            'type'       => $type,
            'created'    => $now,
            'due'        => '',
            'started'    => '',
            'completed'  => '',
            'cancelled'  => '',
            'value'      => $opts['value'] ?? 'V2',
            'complexity' => $opts['complexity'] ?? 'C2',
            'priority'   => $opts['priority'] ?? 'P2',
            'cost_plan'  => '',
            'cost_fact'  => '',
            'depends_on' => $dependsOn,
            'epic'       => $epic,
            'author'     => $author,
            'assignee'   => '',
            'consultants' => '[]',
            'reviewer'    => '',
            'approver'    => '',
            'informed'    => '[]',
            'branch'     => '',
            'pr'         => '',
            'status'     => $status,
        ];

        $lines = ['---'];
        foreach ($fm as $k => $v) {
            $lines[] = "$k: $v";
        }
        $lines[] = '---';
        $lines[] = '';
        $lines[] = "# $id: $title";
        $lines[] = '';
        $lines[] = '## 0. Простое описание (Human Brief)';
        $lines[] = '';
        $lines[] = '### Проблема простыми словами (Problem)';
        $lines[] = '- (заполнить)';
        $lines[] = '';
        $lines[] = '### Варианты или путь решения (Solution Sketch)';
        $lines[] = '- (заполнить)';
        $lines[] = '';
        $lines[] = '### Ожидаемый результат (Expected Result)';
        $lines[] = '- (заполнить)';
        $lines[] = '';
        $lines[] = '## 1. Концепция и Цель (Concept and Goal)';
        $lines[] = '';
        $lines[] = '### История (User Story)';
        $lines[] = '> (заполнить)';
        $lines[] = '';
        $lines[] = '### Цель по SMART (Goal)';
        $lines[] = '- (заполнить)';
        $lines[] = '';
        $lines[] = '## 2. Контекст и Границы (Context and Scope)';
        $lines[] = '';
        $lines[] = '## 3. Требования, MoSCoW (Requirements)';
        $lines[] = '### 🔴 Обязательно (Must Have)';
        $lines[] = '- [ ] (заполнить)';
        $lines[] = '### ⚫ Won\'t Have (Не будем делать)';
        $lines[] = '- (заполнить)';
        $lines[] = '';
        $lines[] = '## 4. План реализации (Implementation Plan)';
        $lines[] = '1. [ ] (заполнить)';
        $lines[] = '';
        $lines[] = '## 5. Критерии приёмки (Definition of Done)';
        $lines[] = '- [ ] (заполнить)';
        $lines[] = '';
        $lines[] = '## 6. Самопроверка (Verification)';
        $lines[] = '```bash';
        $lines[] = 'php vendor/bin/todo-md validate';
        $lines[] = '```';
        $lines[] = '';
        $lines[] = '## 7. Риски и зависимости (Risks and Dependencies)';
        $lines[] = '- (заполнить)';
        $lines[] = '';
        $lines[] = '## 8. Источники (Sources)';
        $lines[] = '';
        $lines[] = '## 9. Комментарии (Comments)';
        $lines[] = '';
        $lines[] = '## История изменений (Change History)';
        $lines[] = '| Дата | Автор | Изменение |';
        $lines[] = '| :--- | :--- | :--- |';
        $lines[] = "| $now | $author | Создание задачи |";
        $lines[] = '';

        return implode(PHP_EOL, $lines);
    }

    /**
     * @param array<string, string> $opts
     */
    private static function renderEpicSkeleton(string $id, string $title, array $opts): string
    {
        $author = $opts['author'] ?? 'Исполнитель (pi)';
        $status = $opts['status'] ?? 'todo';
        $now    = self::nowTimestamp();

        $fm = [
            'type'       => 'epic',
            'created'    => $now,
            'due'        => '',
            'started'    => '',
            'completed'  => '',
            'cancelled'  => '',
            'value'      => $opts['value'] ?? 'V2',
            'complexity' => $opts['complexity'] ?? 'C2',
            'priority'   => $opts['priority'] ?? 'P2',
            'cost_plan'  => '',
            'cost_fact'  => '',
            'author'     => $author,
            'assignee'   => '',
            'consultants' => '[]',
            'reviewer'    => '',
            'approver'    => '',
            'informed'    => '[]',
            'status'     => $status,
            'pr'         => '',
        ];

        $lines = ['---'];
        foreach ($fm as $k => $v) {
            $lines[] = "$k: $v";
        }
        $lines[] = '---';
        $lines[] = '';
        $lines[] = "# $id: $title";
        $lines[] = '';
        $lines[] = '## 0. Простое описание (Human Brief)';
        $lines[] = '';
        $lines[] = '### Проблема простыми словами (Problem)';
        $lines[] = '- (заполнить)';
        $lines[] = '';
        $lines[] = '### Варианты или путь решения (Solution Sketch)';
        $lines[] = '- (заполнить)';
        $lines[] = '';
        $lines[] = '### Ожидаемый результат (Expected Result)';
        $lines[] = '- (заполнить)';
        $lines[] = '';
        $lines[] = '## 1. Концепция и цель (Concept and Goal)';
        $lines[] = '';
        $lines[] = '## 2. Контекст и границы (Context and Scope)';
        $lines[] = '';
        $lines[] = '## 3. Требования, MoSCoW (Requirements)';
        $lines[] = '### 🔴 Блокирующие требования (Must Have)';
        $lines[] = '- [ ] (заполнить)';
        $lines[] = '### ⚫ Won\'t Have (Не в этот раз)';
        $lines[] = '- (заполнить)';
        $lines[] = '';
        $lines[] = '## 4. Техническое решение (Solution Design)';
        $lines[] = '';
        $lines[] = '## 5. План реализации (Implementation Plan)';
        $lines[] = '';
        $lines[] = '## 6. Критерии приёмки эпика (Definition of Done)';
        $lines[] = '- [ ] (заполнить)';
        $lines[] = '';
        $lines[] = '## История изменений (Change History)';
        $lines[] = '| Дата | Автор | Изменение |';
        $lines[] = '| :--- | :--- | :--- |';
        $lines[] = "| $now | $author | Создание эпика |";
        $lines[] = '';

        return implode(PHP_EOL, $lines);
    }

    private static function defaultTitle(string $id): string
    {
        $rest  = preg_replace('/^(TASK|EPIC)-/', '', $id) ?? $id;
        $parts = explode('-', $rest);
        $parts = array_map('ucfirst', $parts);

        return implode(' ', $parts);
    }

    // ══════════════════════════════════════════════════════════════════════════
    //  Rollback
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * @param array<string, string> $snapshot  path => original content
     */
    private static function rollback(array $snapshot, ?string $newPath): void
    {
        foreach ($snapshot as $path => $content) {
            file_put_contents($path, $content);
        }
        // remove the newly created file if it differs from any snapshot key
        if ($newPath !== null && !array_key_exists($newPath, $snapshot) && file_exists($newPath)) {
            @unlink($newPath);
        }
    }

    // ══════════════════════════════════════════════════════════════════════════
    //  Apply (write changes to disk)
    // ══════════════════════════════════════════════════════════════════════════

    /**
     * @param array<string, string> $inbound  linker-path => new content
     */
    private static function applyTransition(string $oldFile, string $newPath, string $newContent, array $inbound): void
    {
        // write inbound changes first
        foreach ($inbound as $linker => $content) {
            file_put_contents($linker, $content);
        }

        // write moved file
        $dir = dirname($newPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents($newPath, $newContent);

        // remove old file if path changed
        if (realpath($oldFile) !== realpath($newPath) && file_exists($oldFile)) {
            unlink($oldFile);
        }
    }

    // ══════════════════════════════════════════════════════════════════════════
    //  Helpers
    // ══════════════════════════════════════════════════════════════════════════

    private static function statusVerb(string $status): string
    {
        return match ($status) {
            'todo'        => 'started',
            'in_progress' => 'started',
            'review'      => 'moved',
            'done'        => 'completed',
            'cancelled'   => 'cancelled',
            'backlog'     => 'moved',
            default       => 'transitioned',
        };
    }

    private static function rmrf(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                self::rmrf("$path/$item");
            }
            @rmdir($path);
        } else {
            @unlink($path);
        }
    }
}

class BoardException extends \RuntimeException
{
}
