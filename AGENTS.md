# DLTK server test project

## Каноническая локальная ветка

Если текущая ветка `codex/local-canonical`, начни с [быстрого старта ЛК ДЛТК](../ЛК-ДЛТК%20V3/project-hub/QUICK_START.md). Там указаны локальный запуск, текущая серверная версия, результаты проверок и открытые вопросы. Этот worktree запускает канонический локальный стенд на портах MySQL 33614, PHP 33615 и WebSocket 33616. Для серверной выкладки используй отдельный worktree от свежего `origin/main`.

Read README.md and docs/HANDOFF.md first. This repository is a separate server copy of the local ЛК-ДЛТК V3 app. Never modify or restart other server projects, including /srv/ip_ya. Only /srv/dltk-v3-test and its own database/services belong to this test deployment. Google integration is disabled and must not be included. Account and directory permissions follow the current scoped roles. All errors/warnings use PlanexNotifications; selects use VitrineSelect/cs-*. Maintain docs/HANDOFF.md and deployment receipts. Never commit runtime config, SQL backups, real customer data, passwords, tokens, SSH private keys or cookies. Server data transfer is separate from Git. Keep known hosts pinned.

17 November 2026, latest user decision: use the existing shared Apache, PHP-FPM and MySQL services. This authorizes adding a dedicated Apache site/listener, a dedicated PHP-FPM pool, required PHP modules and graceful configuration reloads of Apache/PHP-FPM. Preserve every existing site/pool/database and do not restart MySQL. Use a separate dltk_v3_test schema and narrowly scoped database account through the existing Unix socket. WebSocket remains a dedicated service. The earlier proposed separate MySQL/Apache processes are superseded; do not execute provision_native.py for this deployment.

17 November 2026, public access completed at https://89.208.213.14/dltk-v3/. User declined port/firewall changes. One reviewed IncludeOptional mounts only this prefix in the existing HTTPS443 vhost; preserve all other routes. APP_BASE_PATH=/dltk-v3 is required; the old8443 address and request to open its port are superseded. See current docs/HANDOFF.md before changes.

17 November 2026: user requested GitHub automatic deployment. Push to main now deploys after checks through the restricted root-owned receiver. Read docs/AUTODEPLOY.md first; do not reset/import the DB or modify runtime config during release. Root receiver outside releases is not self-updated from an archive. Record actual running SHA from the public version marker and Actions.

## Заливка ячеек

В справочниках выбирается системная цветовая группа. Оттенок ячеек и образцов берётся из активного пресета Витрины. Это относится ко всем колонкам, в том числе к B «Клиент», E «Постановка» и AL «Менеджер». Канонический контракт — `app/local-admin/VITRINE.md`.

## Согласованный интерфейс

Применяй [контракт Витрины](app/local-admin/VITRINE.md) и единственный общий CSS `app/local-admin/public/assets/vitrine.css`. Общие компоненты используются целиком. Добавление компонента, визуальные изменения, изменения подписей, состояний и управления, исключения и корректировка проверки CSS требуют явного предварительного согласования с владельцем. Правку и согласование зафиксируй в карточке и PR. Настройки отображения суперадминистратора задают системные значения, а пользователь переопределяет их личными настройками.

## Данные и маппинг полей

Если стандарта поля нет или оно не покрывает фактические значения, сначала изучи данные рабочей БД или актуального снимка в режиме чтения. Сделай обратимый локальный вариант и сообщи владельцу «Я не нашёл стандарта. По данным базы проверил … Локально сделал … Согласовано?». После подтверждения закрепи правило в общем контракте. Для согласованных полей переиспользуй правила ввода, хранения, отображения, вставки, Excel и маппинга. Применяй согласованный формат типа в ячейке и в попапе, включая открытие редактора и форматирование по мере ввода. [Контракты полей](app/local-admin/DATA_FIELDS.md).

## Независимая приёмка перед показом

После правки кода и до показа владельцу вызови отдельного субагента для независимой приёмки. Передай ему эталон Витрины, ссылку на локальный пример, список изменённых сценариев и критерии. Для UI субагент проверяет в браузере оформление, общие компоненты, клавиатуру и ошибки. Если интерфейс не затронут, субагент проверяет код и контракты. Исправь замечания и верни результат на повторную проверку. Представляй работу владельцу и закрывай задачу только после явного «Принято» от субагента. Итог проверки запиши в карточке и PR. Ответственность за задачу остаётся у основного агента.
