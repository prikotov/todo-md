---
type: fix
created: 2026-12-15 14:23:33 (1797344613)
due: 
started: 2026-12-15 14:23:33 (1797344613)
completed: 2026-12-15 14:28:34 (1797344914)
cancelled: 
value: V2
complexity: C2
priority: P2
cost_plan: 
cost_fact: 
depends_on: 
epic: 
author: Тимлид Алекс (pi@glm-5.3-flash~high)
assignee: Тимлид Алекс (pi@glm-5.3-flash~high)
consultants: []
reviewer: 
approver: 
informed: []
branch: 
pr: https://github.com/prikotov/todo-md/pull/62
status: done
---

# TASK-require-model-in-history: history: модель участника обязательна

## 0. Простое описание (Human Brief)

### Проблема простыми словами (Problem)
- (заполнить)

### Варианты или путь решения (Solution Sketch)
- (заполнить)

### Ожидаемый результат (Expected Result)
- (заполнить)

## 1. Концепция и Цель (Concept and Goal)

### История (User Story)
> (заполнить)

### Цель по SMART (Goal)
- (заполнить)

## 2. Контекст и Границы (Context and Scope)

## 3. Требования, MoSCoW (Requirements)
### 🔴 Обязательно (Must Have)
- [ ] (заполнить)
### ⚫ Won't Have (Не будем делать)
- (заполнить)

## 4. План реализации (Implementation Plan)
1. [ ] (заполнить)

## 5. Критерии приёмки (Definition of Done)
- [ ] (заполнить)

## 6. Самопроверка (Verification)
```bash
php vendor/bin/todo-md validate
```

## 7. Риски и зависимости (Risks and Dependencies)
- (заполнить)

## 8. Источники (Sources)

## 9. Комментарии (Comments)

## История изменений (Change History)
| Дата | Автор | Изменение |
| :--- | :--- | :--- |
| 2026-12-15 14:23:33 (1797344613) | Тимлид Алекс (pi@glm-5.3-flash~high) | Создание задачи |
| 2026-12-15 14:26:43 (1797344803) | Тимлид Алекс (pi@glm-5.3-flash~high) | Реализация: cli_history требует --model (без неё — отказ, файл не изменяется), help и правила (todo/AGENTS.md), README, AGENTS_TASK_WRITING_GUIDE синхронизированы; тест на отказ + обновлены 8 тестов под новый контракт; make check 147/147 |
| 2026-12-15 14:28:34 (1797344914) | Тимлид Алекс (pi@glm-5.3-flash~high) | Задача завершена: make check 147/147, CI зелёный; PR #62 ждёт апрува владельца |
| 2026-12-15 14:52:10 (1797346330) | Тимлид Алекс (pi@glm-5.3-flash~high) | Правка отозвана: изменения AGENTS_TASK_WRITING_GUIDE.md убраны по решению владельца (файл возвращён к исходному виду, упоминание в CHANGELOG скорректировано) |
| 2026-12-15 15:00:49 (1797346849) | Тимлид Алекс (pi@glm-5.3-flash~high) | Директива владельца: --thinking тоже обязателен (CLI и help — required); из правил todo/AGENTS.md убраны объяснения про «передавайте явно» и ошибку — шаблон без скобок выражает обязательность сам; README и CHANGELOG синхронизированы; тесты обновлены, make check 147/147 |
