<?php

declare(strict_types=1);

namespace TodoMd;

/**
 * Validation logic shared by the validator binary and the state commands
 * (post-write check). Pure: returns errors/warnings, never mutates.
 */
final class Validator
{
    private const ASSIGNEE_REQUIRED_STATUSES = [
        'in_progress',
        'paused',
        'blocked',
        'review',
        'done',
    ];

    /**
     * @param array<string, array{kind: string, status: string, file?: string}> $idIndex
     * @param array{roles: list<string>, agents: list<string>, models: list<string>, thinking_levels: list<string>, exclude: list<string>, strict: bool} $config
     * @return array{errors: list<string>, warnings: list<string>}
     */
    public static function validateFile(string $file, array $idIndex, array $config = []): array
    {
        $errors   = [];
        $warnings = [];

        $content = file_get_contents($file);
        if ($content === false) {
            return ['errors' => ['cannot read file'], 'warnings' => []];
        }

        $content     = Parser::removeBom($content);
        $parsed      = Parser::parseFrontMatter($content);
        if ($parsed['error'] !== null) {
            return ['errors' => [$parsed['error']], 'warnings' => []];
        }

        $frontMatter = Parser::parseSimpleYaml($parsed['frontMatter'], $warnings, $errors);
        $body        = $parsed['body'];
        $id          = Parser::fileId($file);
        $kind        = Parser::detectKind($id);

        if ($kind === null) {
            $errors[] = 'file name must start with TASK- or EPIC- and end with .todo.md';
        }

        self::validateFrontMatter($frontMatter, $kind, $errors, $warnings, $config);
        self::validateDependencies($frontMatter, $idIndex, $errors, $warnings);
        self::validateTitle($body, $id, $errors);
        self::validateSections($body, $kind, $errors);
        self::validateChangeHistory($body, $errors, $warnings, $config);
        self::validateFolderStatus($file, $frontMatter['status'] ?? '', $errors);
        self::validateMarkdownLinks($file, $body, $errors);
        self::validateNoTemplatePlaceholders($content, $errors);

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * Validate a single file against the whole board (builds index on the fly).
     * Used by state commands for the post-write check. Loads the project config
     * (.todo-md.php) from the board root.
     *
     * @return array{errors: list<string>, warnings: list<string>}
     */
    public static function checkOnBoard(string $root, string $file): array
    {
        $allFiles = Parser::findTodoFiles($root);
        $idIndex  = Parser::buildIdIndex($allFiles);

        $result = self::validateFile($file, $idIndex, self::loadConfig($root));

        // Duplicated IDs make ID commands ambiguous — surface them on every
        // post-write check so the agent sees the problem immediately.
        foreach (Parser::findDuplicateIds($allFiles) as $dupId => $entries) {
            $result['errors'][] = "duplicate task ID `$dupId` — keep one file: "
                . Parser::formatDuplicateEntries($entries, $root);
        }

        return $result;
    }

    // ── Front matter ─────────────────────────────────────────────────────────

    /**
     * @param array<string, string|list<string>> $frontMatter
     * @param list<string> $errors
     * @param list<string> $warnings
     */
    private static function validateFrontMatter(array $frontMatter, ?string $kind, array &$errors, array &$warnings, array $config = []): void
    {
        $required = ['type', 'created', 'value', 'complexity', 'priority', 'author', 'assignee', 'status'];
        if ($kind === 'task') {
            $required = array_merge($required, ['depends_on', 'epic', 'branch', 'pr']);
        } elseif ($kind === 'epic') {
            $required[] = 'pr';
        }

        foreach ($required as $key) {
            if (!array_key_exists($key, $frontMatter)) {
                $errors[] = "missing front matter field `$key`";
            }
        }

        $type = $frontMatter['type'] ?? '';
        if ($kind === 'epic') {
            if ($type !== 'epic') {
                $errors[] = 'EPIC file must have `type: epic`';
            }
        } elseif ($kind === 'task' && !in_array($type, Parser::TASK_TYPES, true)) {
            $errors[] = '`type` must be one of: ' . implode(', ', Parser::TASK_TYPES);
        }

        self::validateDate('created', $frontMatter['created'] ?? '', $errors);
        self::validateEnum('value', $frontMatter['value'] ?? '', Parser::VALUES, $errors);
        self::validateEnum('complexity', $frontMatter['complexity'] ?? '', Parser::COMPLEXITIES, $errors);
        self::validateEnum('priority', $frontMatter['priority'] ?? '', Parser::PRIORITIES, $errors);
        self::validateEnum('status', $frontMatter['status'] ?? '', Parser::STATUSES, $errors);
        self::validateOptionalInteger('cost_plan', $frontMatter['cost_plan'] ?? '', $errors);
        self::validateOptionalInteger('cost_fact', $frontMatter['cost_fact'] ?? '', $errors);
        self::validateOptionalDate('due', $frontMatter['due'] ?? '', $errors);
        self::validateOptionalDate('started', $frontMatter['started'] ?? '', $errors);
        self::validateOptionalDate('completed', $frontMatter['completed'] ?? '', $errors);
        self::validateOptionalDate('cancelled', $frontMatter['cancelled'] ?? '', $errors);
        self::validateActor('author', $frontMatter['author'] ?? '', $config, $errors, $warnings);
        self::validateAssignee(
            $frontMatter['assignee'] ?? '',
            $frontMatter['status'] ?? '',
            $config,
            $errors,
            $warnings,
        );

        foreach (Parser::PARTICIPANT_FIELDS as $field) {
            if (!array_key_exists($field, $frontMatter)) {
                continue;
            }
            $value = $frontMatter[$field];
            if (is_array($value)) {
                if (count($value) !== count(array_unique($value))) {
                    $errors[] = "`$field` must not contain duplicate participants";
                }
                foreach ($value as $index => $actor) {
                    self::validateActor($field . '[' . $index . ']', $actor, $config, $errors, $warnings);
                }
            } elseif ($value !== '') {
                self::validateActor($field, $value, $config, $errors, $warnings);
            }
        }

        if (($frontMatter['depends_on'] ?? '') !== '') {
            foreach (explode(',', $frontMatter['depends_on']) as $dependency) {
                $dependency = trim($dependency);
                if (!preg_match('/^(TASK|EPIC)-[A-Za-z0-9][A-Za-z0-9_-]*$/', $dependency)) {
                    $errors[] = "`depends_on` contains invalid plain ID: $dependency";
                }
            }
        }

        if (($frontMatter['epic'] ?? '') !== '' && !preg_match('/^EPIC-[A-Za-z0-9][A-Za-z0-9_-]*$/', $frontMatter['epic'])) {
            $errors[] = '`epic` must be a plain EPIC-* ID or empty';
        }

        if (($frontMatter['pr'] ?? '') !== '' && !preg_match('#^https?://#', $frontMatter['pr'])) {
            $warnings[] = '`pr` is not an http(s) URL';
        }
    }

    /**
     * @param array<string, string|list<string>> $frontMatter
     * @param array<string, array{kind: string, status: string}> $idIndex
     * @param list<string> $errors
     * @param list<string> $warnings
     */
    private static function validateDependencies(array $frontMatter, array $idIndex, array &$errors, array &$warnings): void
    {
        $idPattern = '/^(TASK|EPIC)-[A-Za-z0-9][A-Za-z0-9_-]*$/';

        foreach (explode(',', $frontMatter['depends_on'] ?? '') as $dependency) {
            $dependency = trim($dependency);
            if ($dependency === '' || preg_match($idPattern, $dependency) !== 1) {
                continue;
            }

            if (!array_key_exists($dependency, $idIndex)) {
                $errors[] = "`depends_on` references unknown ID: $dependency";
                continue;
            }

            if ($idIndex[$dependency]['status'] === 'cancelled') {
                $warnings[] = "`depends_on` references a cancelled task: $dependency";
            }
        }

        $epic = $frontMatter['epic'] ?? '';
        if ($epic !== '' && preg_match('/^EPIC-[A-Za-z0-9][A-Za-z0-9_-]*$/', $epic) === 1) {
            if (!array_key_exists($epic, $idIndex)) {
                $errors[] = "`epic` references unknown ID: $epic";
            }
        }
    }

    // ── Dates ────────────────────────────────────────────────────────────────

    /**
     * Validate a lifecycle date value against DATES.md.
     *
     * Two timestamp forms are accepted. The labeled form
     * `YYYY-MM-DD HH:MM:SS <TZ> (unix_ts)` carries an explicit timezone
     * label — `UTC`, `Z` or `+HH:MM`/`-HH:MM` (an optional single space
     * may precede the label) — the writer's actual zone (the CLI happens
     * to render `UTC`): the wall-clock part is strictly checked —
     * gmmktime(rendered) minus unix_ts must equal the label offset
     * exactly (0 for `UTC`/`Z`), and a numeric label must denote a real
     * zone offset ([-12:00, +14:00], a multiple of 15 minutes). The
     * unlabeled `YYYY-MM-DD HH:MM:SS (unix_ts)` keeps the plausibility
     * check: the implied timezone offset must lie within [-12:00, +14:00]
     * and be a multiple of 900 seconds. A bare `YYYY-MM-DD` is format- and
     * calendar-checked (`checkdate`).
     *
     * @param list<string> $errors
     */
    private static function validateDate(string $field, string $value, array &$errors): void
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}):(\d{2}) ?(?<tz>UTC|Z|[+-]\d{2}:\d{2})?\s*\((?<ts>\d{1,10})\))?$/', $value, $m)) {
            $errors[] = sprintf('`%s` must use YYYY-MM-DD, "YYYY-MM-DD HH:MM:SS (unix_ts)" or "YYYY-MM-DD HH:MM:SS TZ (unix_ts)" format with TZ being UTC, Z or +HH:MM/-HH:MM', $field);
            return;
        }

        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            $errors[] = sprintf('`%s` contains an invalid date', $field);
            return;
        }

        // Unmatched optional groups may be absent or '' depending on the
        // PHP version, so "did the group match" is checked by value: the
        // alternation alternatives are never legitimately empty.
        $time = static fn (int $i): string => (string) ($m[$i] ?? '');

        if ($time(4) !== '' && ((int) $m[4] > 23 || (int) $m[5] > 59 || (int) $m[6] > 59)) {
            $errors[] = sprintf('`%s` contains an invalid time', $field);
            return;
        }

        $tz = (string) ($m['tz'] ?? '');
        $ts = (string) ($m['ts'] ?? '');

        if ($ts === '') {
            return;
        }

        $local = gmmktime((int) $m[4], (int) $m[5], (int) $m[6], (int) $m[2], (int) $m[3], (int) $m[1]);

        if ($tz !== '') {
            // Explicit zone label: only real-world zone offsets qualify;
            // then the wall clock read in the labeled zone must land
            // exactly on the Unix timestamp.
            if (!self::tzLabelIsPlausible($tz)) {
                $errors[] = sprintf('`%s` timezone label %s is not a real zone offset (minutes 00-59, offset within [-12:00, +14:00], a multiple of 15 minutes)', $field, $tz);
                return;
            }

            if ($local - $ts !== self::tzLabelOffset($tz)) {
                $errors[] = sprintf('`%s` is labeled %s but the wall-clock time does not match the Unix timestamp (implied offset must equal the label offset)', $field, $tz);
            }

            return;
        }

        // Unlabeled form: only plausibility of the implied offset.
        $offset = $local - $ts;
        if ($offset < -12 * 3600 || $offset > 14 * 3600 || $offset % 900 !== 0) {
            $errors[] = sprintf('`%s` local time does not match the Unix timestamp (implied timezone offset is not plausible)', $field);
        }
    }

    /**
     * Whether a timezone label denotes a real-world zone offset.
     * `UTC`/`Z` are always plausible (offset 0). A numeric `+HH:MM`/
     * `-HH:MM` label must have minutes 00-59 and encode a total offset
     * within [-12:00, +14:00] that is a multiple of 15 minutes — the
     * same plausibility argument as for the unlabeled form (real zones,
     * including `:30`/`:45`).
     */
    private static function tzLabelIsPlausible(string $label): bool
    {
        if ($label === 'UTC' || $label === 'Z') {
            return true;
        }

        [$hours, $minutes] = explode(':', substr($label, 1));
        if ((int) $minutes > 59) {
            return false;
        }

        $offset = ($label[0] === '-' ? -1 : 1) * ((int) $hours * 3600 + (int) $minutes * 60);

        return $offset >= -12 * 3600 && $offset <= 14 * 3600 && $offset % 900 === 0;
    }

    /**
     * Offset in seconds encoded by a timezone label: `UTC`/`Z` → 0,
     * `+HH:MM`/`-HH:MM` → signed seconds (e.g. `+07:30` → 27000).
     * Precondition: the label passed `tzLabelIsPlausible()`.
     */
    private static function tzLabelOffset(string $label): int
    {
        if ($label === 'UTC' || $label === 'Z') {
            return 0;
        }

        [$hours, $minutes] = explode(':', substr($label, 1));

        return ($label[0] === '-' ? -1 : 1) * ((int) $hours * 3600 + (int) $minutes * 60);
    }

    /**
     * @param list<string> $errors
     */
    private static function validateOptionalDate(string $field, string $value, array &$errors): void
    {
        if ($value === '') {
            return;
        }

        self::validateDate($field, $value, $errors);
    }

    /**
     * Validate the change history table: dates in the lifecycle format and
     * the author column against the participant rule. The author column is
     * an append-only log: old rows cannot be rewritten by design, so a
     * non-conforming cell is always a warning — even in strict mode —
     * unlike curable front-matter actor fields.
     *
     * @param list<string> $errors
     * @param list<string> $warnings
     * @param array{roles: list<string>, agents: list<string>, models: list<string>, thinking_levels: list<string>, exclude: list<string>, strict: bool} $config
     */
    private static function validateChangeHistory(string $body, array &$errors, array &$warnings, array $config = []): void
    {
        if (!preg_match('/^##\s+.*Change History/im', $body, $m, PREG_OFFSET_CAPTURE)) {
            return;
        }

        $rest = substr($body, $m[0][1] + strlen($m[0][0]));
        if (preg_match('/^##\s+/m', $rest, $next, PREG_OFFSET_CAPTURE)) {
            $rest = substr($rest, 0, $next[0][1]);
        }

        $headerSeen = false;
        foreach (preg_split('/\r\n|\r|\n/', $rest) as $line) {
            $trimmed = trim($line);
            if (!str_starts_with($trimmed, '|')) {
                continue;
            }

            if (preg_match('/^\|[\s:|-]+\|\s*$/u', $trimmed)) {
                continue;
            }

            $cells = array_map('trim', explode('|', trim($trimmed, '|')));
            if (!$headerSeen) {
                $headerSeen = true;
                continue;
            }

            $date = $cells[0] ?? '';
            if ($date !== '') {
                self::validateDate('change history date', $date, $errors);
            }

            $author = $cells[1] ?? '';
            if ($author !== '') {
                // Append-only log: the full participant rule with warning
                // severity — strict mode never escalates it to an error.
                $logConfig      = $config;
                $logConfig['strict'] = false;
                self::validateActor('change history author', $author, $logConfig, $errors, $warnings);
            }
        }
    }

    // ── Enums / scalars ──────────────────────────────────────────────────────

    /**
     * @param list<string> $allowed
     * @param list<string> $errors
     */
    private static function validateEnum(string $field, string $value, array $allowed, array &$errors): void
    {
        if (!in_array($value, $allowed, true)) {
            $errors[] = sprintf('`%s` must be one of: %s', $field, implode(', ', $allowed));
        }
    }

    /**
     * @param list<string> $errors
     */
    private static function validateOptionalInteger(string $field, string $value, array &$errors): void
    {
        if ($value === '') {
            return;
        }

        if (!preg_match('/^\d+$/', $value)) {
            $errors[] = sprintf('`%s` must be an integer token count or empty', $field);
        }
    }

    // ── Body structure ───────────────────────────────────────────────────────

    /**
     * @param list<string> $errors
     */
    private static function validateTitle(string $body, string $id, array &$errors): void
    {
        if (!preg_match('/^#\s+([^:\n]+):\s+.+$/m', $body, $matches)) {
            $errors[] = 'missing H1 title in format `# ID: title`';
            return;
        }

        if (trim($matches[1]) !== $id) {
            $errors[] = sprintf('H1 ID `%s` does not match file ID `%s`', trim($matches[1]), $id);
        }
    }

    /**
     * @param list<string> $errors
     */
    private static function validateSections(string $body, ?string $kind, array &$errors): void
    {
        $requiredSections = [
            'Human Brief'       => '/^##\s+0\.\s+Простое описание \(Human Brief\)/m',
            'Problem'           => '/^###\s+Проблема простыми словами \(Problem\)/m',
            'Solution Sketch'   => '/^###\s+Варианты или путь решения \(Solution Sketch\)/m',
            'Expected Result'   => '/^###\s+Ожидаемый результат \(Expected Result\)/m',
            'Concept and Goal'  => '/^##\s+\d+\.\s+.*Concept and Goal/m',
            'Context and Scope' => '/^##\s+\d+\.\s+.*Context and Scope/m',
            'Requirements'      => '/^##\s+\d+\.\s+.*Requirements/m',
            'Implementation Plan' => '/^##\s+\d+\.\s+.*Implementation Plan/m',
            'Definition of Done'  => '/^##\s+\d+\.\s+.*Definition of Done/m',
        ];

        if ($kind === 'task') {
            $requiredSections['Verification'] = '/^##\s+\d+\.\s+.*Verification/m';
        }

        foreach ($requiredSections as $section => $pattern) {
            if (!preg_match($pattern, $body)) {
                $errors[] = "missing section: $section";
            }
        }

        if (!preg_match('/^###\s+.*Must Have/m', $body)) {
            $errors[] = 'missing Must Have requirements subsection';
        }

        if (!preg_match('/^###\s+.*Won[’\']?t Have/m', $body)) {
            $errors[] = "missing Won't Have requirements subsection";
        }
    }

    // ── Folder / status ──────────────────────────────────────────────────────

    /**
     * @param list<string> $errors
     */
    private static function validateFolderStatus(string $file, string $status, array &$errors): void
    {
        $path = str_replace('\\', '/', $file);

        if (str_contains($path, '/todo/done/')) {
            if ($status !== 'done') {
                $errors[] = 'files in todo/done/ must have `status: done`';
            }
            return;
        }

        if (str_contains($path, '/todo/cancelled/')) {
            if ($status !== 'cancelled') {
                $errors[] = 'files in todo/cancelled/ must have `status: cancelled`';
            }
            return;
        }

        if (str_contains($path, '/todo/backlog/')) {
            if ($status !== 'backlog') {
                $errors[] = 'files in todo/backlog/ must have `status: backlog`';
            }
            return;
        }

        if ($status !== '' && !in_array($status, Parser::ACTIVE_STATUSES, true)) {
            $errors[] = 'active todo/ files must have one of statuses: ' . implode(', ', Parser::ACTIVE_STATUSES);
        }
    }

    // ── Links ────────────────────────────────────────────────────────────────

    /**
     * @param list<string> $errors
     */
    private static function validateMarkdownLinks(string $file, string $body, array &$errors): void
    {
        $links = Parser::extractMarkdownLinks($body);

        foreach ($links as [$fullMatch, $target]) {
            $path = self::stripLinkFragmentAndQuery($target);
            if ($path === '') {
                continue;
            }

            $decodedPath = rawurldecode($path);
            $candidate   = str_starts_with($decodedPath, '/')
                ? $decodedPath
                : dirname($file) . DIRECTORY_SEPARATOR . $decodedPath;

            if (!file_exists($candidate)) {
                $errors[] = sprintf('broken local markdown link `%s`', $target);
            }
        }
    }

    private static function stripLinkFragmentAndQuery(string $target): string
    {
        $withoutFragment = explode('#', $target, 2)[0];

        return explode('?', $withoutFragment, 2)[0];
    }

    // ── Placeholders ─────────────────────────────────────────────────────────

    /**
     * @param list<string> $errors
     */
    private static function validateNoTemplatePlaceholders(string $content, array &$errors): void
    {
        $placeholderPattern = '/<('
            . 'роль|имя агента|YYYY-MM-DD|ссылка на PR|тип задачи|статус|категория|'
            . 'название задачи|краткое название задачи|краткое-название|Название эпика|'
            . 'действие|ценность|ситуация\\/триггер|решение|результат'
            . ')[^>\n]*>/u';

        if (preg_match($placeholderPattern, $content, $matches)) {
            $errors[] = 'template placeholder found: ' . $matches[0];
        }

        if (preg_match('/^\s*[A-Za-z_][A-Za-z0-9_-]*:\s*<[^>\n]+>/m', $content, $matches)) {
            $errors[] = 'template placeholder found: ' . trim($matches[0]);
        }

        if (preg_match('/^\s*(?:[-*]|\d+\.)\s*(?:\[[ xX]\]\s*)?<[^>\n]+>\.?\s*$/m', $content, $matches)) {
            $errors[] = 'template placeholder found: ' . trim($matches[0]);
        }

        if (preg_match('/^\s*-\s*\[\s*]\s*\.\.\.\s*$/m', $content)) {
            $errors[] = 'unfinished checklist placeholder found: `- [ ] ...`';
        }

        if (preg_match('/^\s*-\s*\.\.\.\s*$/m', $content)) {
            $errors[] = 'unfinished list placeholder found: `- ...`';
        }
    }
    // ── Project config (.todo-md.php) ────────────────────────────────────────

    /**
     * Load the project config from <root>/.todo-md.php (missing file → defaults).
     *
     * @return array{roles: list<string>, agents: list<string>, models: list<string>, thinking_levels: list<string>, exclude: list<string>, strict: bool}
     */
    public static function loadConfig(string $root): array
    {
        return self::loadConfigFile(rtrim($root, '/') . '/.todo-md.php');
    }

    /**
     * Load and normalise a config file. Missing or malformed file → safe defaults.
     *
     * @return array{roles: list<string>, agents: list<string>, models: list<string>, thinking_levels: list<string>, exclude: list<string>, strict: bool}
     */
    public static function loadConfigFile(string $file): array
    {
        $config = ['roles' => [], 'agents' => [], 'models' => [], 'thinking_levels' => [], 'exclude' => [], 'strict' => false];
        if (!is_file($file)) {
            return $config;
        }

        $loaded = require $file;
        if (!is_array($loaded)) {
            return $config;
        }

        if (isset($loaded['roles']) && is_array($loaded['roles'])) {
            $config['roles'] = array_values(array_filter($loaded['roles'], 'is_string'));
        }
        if (isset($loaded['agents']) && is_array($loaded['agents'])) {
            $config['agents'] = array_values(array_filter($loaded['agents'], 'is_string'));
        }
        if (isset($loaded['models']) && is_array($loaded['models'])) {
            $config['models'] = array_values(array_filter($loaded['models'], 'is_string'));
        }
        if (isset($loaded['thinking_levels']) && is_array($loaded['thinking_levels'])) {
            $config['thinking_levels'] = array_values(array_filter($loaded['thinking_levels'], 'is_string'));
        }
        if (isset($loaded['exclude']) && is_array($loaded['exclude'])) {
            $config['exclude'] = array_values(array_filter($loaded['exclude'], 'is_string'));
        }
        if (isset($loaded['strict']) && is_bool($loaded['strict'])) {
            $config['strict'] = $loaded['strict'];
        }

        return $config;
    }

    // ── Author / assignee ────────────────────────────────────────────────────

    /**
     * Allow an empty assignee before work starts or when cancelled, and require
     * one for statuses that represent actual or completed work.
     *
     * @param array{roles: list<string>, agents: list<string>, models: list<string>, thinking_levels: list<string>, exclude: list<string>, strict: bool} $config
     * @param list<string> $errors
     * @param list<string> $warnings
     */
    private static function validateAssignee(
        string $value,
        string $status,
        array $config,
        array &$errors,
        array &$warnings,
    ): void {
        if (trim($value) === '') {
            if (!in_array($status, self::ASSIGNEE_REQUIRED_STATUSES, true)) {
                return;
            }

            $strict = (bool) ($config['strict'] ?? false);
            self::actorIssue(
                $errors,
                $warnings,
                $strict,
                "`assignee` must not be empty for status `$status` — expected `<роль> (<агент>)`, e.g. `Бэкендер (codex-cli)`",
            );
            return;
        }

        self::validateActor('assignee', $value, $config, $errors, $warnings);
    }

    /**
     * Validate an actor against the canonical `<роль> (<агент>)` format and,
     * when lists are available, the known roles, agents and models.
     *
     * Format: `<роль> (<агент>[@<модель>[~<thinking>]])` — model and thinking parts are optional.
     *
     * @param array{roles: list<string>, agents: list<string>, models: list<string>, thinking_levels: list<string>, exclude: list<string>, strict: bool} $config
     * @param list<string> $errors
     * @param list<string> $warnings
     */
    private static function validateActor(string $field, string $value, array $config, array &$errors, array &$warnings): void
    {
        $strict = (bool) ($config['strict'] ?? false);
        $value  = trim($value);

        if ($value === '') {
            self::actorIssue($errors, $warnings, $strict, "`$field` must not be empty — expected `<роль> (<агент>)`, e.g. `Бэкендер (codex-cli)`");
            return;
        }

        if (!preg_match('/^(.+) \(([a-z0-9][a-z0-9_-]*)(?:@([a-z0-9][a-z0-9.:_~-]*(?:~[a-z]+)*))?\)\s*$/u', $value, $m)) {
            self::actorIssue($errors, $warnings, $strict, "`$field` must use format `<роль> (<агент>[@<модель>[~<уровень_мышления>]])` with a lowercase agent id and optional model/thinking, e.g. `Бэкендер (codex-cli)` or `Бэкендер (pi@glm-5.3-flash~high)` — got `$value`");
            return;
        }

        $role     = trim($m[1]);
        $agent    = $m[2];
        $spec     = $m[3] ?? '';
        // Model ids change too often for a package-level canonical list: models are
        // validated against config['models'] only, when the project defines one.
        // Without a project list only the format is checked.
        $models   = $config['models'] ?? [];
        $levels   = !empty($config['thinking_levels']) ? $config['thinking_levels'] : Parser::THINKING_LEVELS;

        // Split "model[~thinking]" by meaning, not by syntax: a trailing ~suffix is a
        // thinking level only when it names a known level; otherwise the whole token
        // is a model id (tildes are allowed inside model ids). If the prefix is a
        // known model, an unknown suffix is reported as a mistyped thinking level.
        $model    = $spec;
        $thinking = '';
        if ($spec !== '' && preg_match('#~([a-z]+)$#D', $spec, $tm)) {
            $prefix = substr($spec, 0, -strlen($tm[0]));
            if (in_array($tm[1], $levels, true)) {
                $model    = $prefix;
                $thinking = $tm[1];
            } elseif (in_array($prefix, $models, true)) {
                self::actorIssue($errors, $warnings, $strict, "`$field` thinking level `{$tm[1]}` is not a known level: " . implode(', ', $levels));
                $model = $prefix;
            }
        }

        $agents = !empty($config['agents']) ? $config['agents'] : Parser::AI_AGENTS;
        if (!in_array($agent, $agents, true)) {
            self::actorIssue($errors, $warnings, $strict, "`$field` agent `$agent` is not a known agent: " . implode(', ', $agents));
        }

        if ($model !== '' && $models !== [] && !in_array($model, $models, true)) {
            self::actorIssue($errors, $warnings, $strict, "`$field` model `$model` is not in the project models list: " . implode(', ', $models));
        }

        if (!empty($config['roles']) && !in_array($role, $config['roles'], true)) {
            self::actorIssue($errors, $warnings, $strict, "`$field` role `$role` is not in the project roles list");
        }
    }

    /**
     * @param list<string> $errors
     * @param list<string> $warnings
     */
    private static function actorIssue(array &$errors, array &$warnings, bool $strict, string $message): void
    {
        if ($strict) {
            $errors[] = $message;
        } else {
            $warnings[] = $message;
        }
    }
}
