---
type: feat
created: 2026-12-18 05:13:46 UTC (1797570826)
due: 
started: 2026-12-18 05:14:16 UTC (1797570856)
completed: 2026-12-18 05:29:32 UTC (1797571772)
cancelled: 
value: V2
complexity: C2
priority: P2
cost_plan: 
cost_fact: 
depends_on: 
epic: 
author: Тимлид Алекс (pi@glm-5.3-flash~high)
assignee: Бэкендер Тони (pi@glm-5.3-flash~high)
consultants: []
reviewer: 
approver: 
informed: []
branch: task/cli-model-thinking-required
pr: https://github.com/prikotov/todo-md/pull/68
status: done
---

# TASK-cli-model-thinking-required: Обязательные ключи --model и --thinking в create/start

## 0. Простое описание (Human Brief)

### Проблема простыми словами (Problem)
- Ключи `--model` и `--thinking` у команд `create` и `start` опциональны: CLI отрабатывает «успешно» и записывает голого участника `Роль (агент)` без модели. В проекте-потребителе (task-orchestrator) это дважды привело к задачам с незаполненной моделью исполнителя/ревьювера — информацию пришлось восстанавливать по журналам запусков. Прецедент строгого режима уже есть в пакете: команда `history` требует оба ключа с мотивирующей ошибкой (v0.8.0).

### Варианты или путь решения (Solution Sketch)
- На уровне CLI (bootstrap.php, паттерн «CLI forces correct behaviour», как с `--assignee` у `start`): `start` требует `--model` и `--thinking`; `create` требует `--model` и `--thinking` (для автора); остальные переходы (`review`/`done`/`cancel`/`backlog`) при передаче `--assignee` требуют оба ключа, а без `--assignee` отвергают `--model`/`--thinking` (сейчас они молча игнорируются).
- Валидатор (`validate`) не меняется: модель в формате участника остаётся опциональной, легаси-файлы задач продолжают валидироваться (решение владельца 2026-12-18: старые документы не перепроставляем, требование только для новых значений).

### Ожидаемый результат (Expected Result)
- `todo-md start` без `--model`/`--thinking` завершается ошибкой с подсказкой, файл не изменяется.
- `todo-md create` без `--model`/`--thinking` завершается ошибкой с подсказкой, файл не создаётся.
- Переход с `--assignee` без ключей — ошибка; ключи без `--assignee` — ошибка (не тихий no-op).
- `validate` не изменился: голые участники легаси-файлов валидируются как раньше.
- Тесты и документация пакета (`todo/AGENTS.md`, `README.md`, гайд, `--help`) синхронизированы.

## 1. Концепция и Цель (Concept and Goal)

### История (User Story)
> Как владелец проекта-потребителя, я хочу, чтобы CLI не позволял записать участника без модели и уровня мышления, чтобы метаданные задач были полными и воспроизводимыми.

### Цель по SMART (Goal)
- **S:** `create`/`start` (и переходы с `--assignee`) требуют `--model` и `--thinking`, ошибки CLI мотивирующие.
- **M:** fixture-тесты: негативные (без ключей — exit 1, файл не изменён) и позитивные (с ключами — записано `Роль (агент@модель~уровень)`); `make check` зелёный.
- **A:** паттерн уже реализован в `cli_history` (v0.8.0) — копируется в `cli_transition`/`cli_create`.
- **R:** закрывает повторяющийся промах агентов в проекте-потребителе техническим ограничением вместо дисциплины.
- **T:** одна итерация, один PR.

## 2. Контекст и Границы (Context and Scope)

* **Где делаем:** `src/bootstrap.php` (`cli_transition()`, `transitionHelp()`, `cli_create()`, `createHelp()`); тесты `tests/TransitionTest.php`, `tests/CreateTest.php`, `tests/TimestampTest.php`, `tests/ParticipantsTest.php`; документация `todo/AGENTS.md`, `README.md`, `docs/todo-md/AGENTS_TASK_WRITING_GUIDE.md`; `CHANGELOG.md`.
* **Вне границ:** `src/TodoMd/Validator.php` (формат участника и валидация не меняются), `src/TodoMd/Board.php` (`withModel()` остаётся как есть), команда `set` (пишет сырые значения без ключей — известный обход, фиксируется как follow-up), команда `init`.

## 3. Требования, MoSCoW (Requirements)
### 🔴 Обязательно (Must Have)
- [ ] `start` без `--model` или без `--thinking` — ошибка CLI с подсказкой, файл не изменяется.
- [ ] `create` без `--model` или без `--thinking` — ошибка CLI с подсказкой, файл не создаётся.
- [x] Переход (`review`/`done`/`cancel`/`backlog`) с `--assignee` без `--model`/`--thinking` — ошибка; `--model`/`--thinking` без `--assignee` — ошибка.
- [x] Существующие вызовы с ключами работают как раньше (`Роль (агент)` → `Роль (агент@модель~уровень)`).
- [x] `validate` не изменён; легаси-файлы с голыми участниками валидируются.
- [x] Fixture-тесты покрывают все новые ветки; `make check` зелёный.
- [x] Документация синхронизирована: `todo/AGENTS.md`, `README.md`, гайд, тексты `--help`.
### ⚫ Won't Have (Не будем делать)
- Не требуем модель в валидаторе и не трогаем формат участника (легаси-совместимость).
- Не трогаем команду `set` (отдельный follow-up).
- Не читаем переменные окружения харнесса (правило MODELS.md сохраняется).

## 4. План реализации (Implementation Plan)
1. [x] `bootstrap.php`: проверки ключей в `cli_transition()` (start — всегда; прочие переходы — при `--assignee`; запрет ключей без `--assignee`) и `cli_create()`; тексты ошибок по образцу `cli_history`.
2. [x] Обновить `transitionHelp()`, `createHelp()` и справку в `todo/AGENTS.md`, `README.md`, гайде.
3. [x] Дописать `--model=glm-test --thinking=high` в существующие fixture-вызовы `start`/`create`; добавить негативные тесты.
4. [x] `make check` — зелёный; CHANGELOG в «Unreleased».
5. [ ] Ветка `task/cli-model-thinking-required` → PR в `master`; merge после апрува владельца.

## 5. Критерии приёмки (Definition of Done)
- [x] Все пункты Must Have выполнены.
- [x] `make check` (lint + validate + тесты) зелёный (180 тестов OK).
- [ ] Задача в `done/` со ссылкой на PR, строка в «Истории изменений».

## 6. Самопроверка (Verification)
```bash
php bin/todo-md validate .
php tests/run.php
make check
```

## 7. Риски и зависимости (Risks and Dependencies)
- Обратная несовместимость CLI для скриптов, вызывающих `start`/`create` без ключей — сознательное решение владельца (2026-12-18); в CHANGELOG отразить в «Changed».
- Проекты-потребители с агентскими сценариями (как task-orchestrator) должны обновить промпты/скиллы при апгрейде — заметка в CHANGELOG.
- Зависимости: нет.

## 8. Источники (Sources)
- Прецедент: команда `history` (v0.8.0, «Команда history требует --model и --thinking») — `src/bootstrap.php` (`cli_history`), CHANGELOG v0.8.0.
- Решение владельца 2026-12-18 (сессия task-orchestrator): ключи обязательны, валидация не меняется, легаси не перепроставляется.

## 9. Комментарии (Comments)
- Приоритет P2/ценность V2 — авторская оценка; сложность C2 (несколько команд CLI + тесты + документация).

## История изменений (Change History)
| Дата | Автор | Изменение |
| :--- | :--- | :--- |
| 2026-12-18 05:13:46 UTC (1797570826) | Тимлид Алекс (pi@glm-5.3-flash~high) | Создание задачи |
| 2026-12-18 05:20:36 UTC (1797571236) | Бэкендер Тони (pi@glm-5.3-flash~high) | Реализация: ключи --model/--thinking обязательны в create и start, переходы с --assignee требуют те же ключи, ключи без --assignee — ошибка; валидатор и легаси не тронуты; тесты (180 OK) и документация синхронизированы |
| 2026-12-18 05:29:32 UTC (1797571772) | Тимлид Алекс (pi@glm-5.3-flash~high) | Завершение: PR #68 создан и слит в master после подтверждения владельца |
