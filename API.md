# Внутренний API Dental

Браузер обращается к `/api.php?action=…` на том же домене. Это внутренний интерфейс кабинета. Официальной схемы доступа для стороннего учёта здесь нет. Источник маршрутизации — [server/api.php](server/api.php), чтение и запись — [server/workspace.php](server/workspace.php). Имена полей конкретной команды проверяйте также в её обработчике и в [клиенте](src/api.js).

## Уточнения от 15 декабря 2026 года

- В ответах «clinic-overview» и «documents» с правами на финансовую сводку поле «work_totals» содержит «outstanding», «billed», «unbilled» и «available» в копейках. В «totals» остаются итоги отобранных счетов.
- Для «payment» форма передаёт «amount» в рублях, «reference», «received_on» в формате ГГГГ-ММ-ДД, «method» (bank, card, cash, other), «note», «invoice_revision», «expected_balance» и «confirmed_excess». Последние две суммы задаются целыми копейками. Для переплаты нужен также «overpayment_confirmed». Защита от повтора использует X-Request-Id и сохранённое основание. При конфликте версии или остатка HTTP 409 содержит «invoice_state» с «balance» и «revision». После сверки и нового согласия отправляется новый запрос. При утрате ответа повторяется исходный запрос с тем же ключом. Старый формат без даты допустим для обычного платежа в пределах долга. Для переплаты с одним флагом нужно обновить страницу.
- В обычной заявке «new-order» с «entry_units» поле позиции «partial_teeth» допускает часть номеров при большем количестве. Сразу принять такую заявку нельзя. В обычном черновике флаг «scan_issue» удерживает предупреждение о неполном комплекте после перезагрузки. Существующие заявки и документы не меняются.

## Начало сеанса

1. `GET /api.php?action=health` проверяет доступность БД. Успешный ответ содержит `{"ok":true}`. Он не гарантирует готовность почты, 3D или документов.
2. `GET /api.php?action=session` возвращает `user` и `csrf`. До входа пользователь равен `null`. При входе и переключении профиля обновите локальный контекст от сервера.
3. Для обычной записи передайте JSON, `Content-Type: application/json`, `X-CSRF-Token` и уникальный UUID в `X-Request-Id`. Активный кабинет передаётся в `X-Dental-Workspace`, редакция часов лаборатории в `X-Dental-Clock`. Приложение использует сеансовую cookie. Не пересылайте идентификаторы сеанса в ссылках.
4. На потерю ответа у команд с защитой от повтора повторяйте тот же запрос того же пользователя с тем же ключом и теми же байтами тела. При изменении данных сначала перечитайте состояние. Выдача приглашения, загрузка, предварительный расчёт, поддержка и авторизация имеют отдельные правила.

## Путь одного наряда

| Задача | Чтение GET | Действия POST | Где посмотреть проверку |
|---|---|---|---|
| Вход и выбор кабинета | `session`, `workspace-invite` | `login`, `logout`, `register`, `workspace-select`, `workspace-accept` | [Роли](tests/staff_roles.py) |
| Поиск и оформление | `orders`, `order`, `journal`, `catalog`, `clinic-doctors` | `new-order`, `order-catalog`, `status`, `order-cancel`, `order-delete` | [Ошибочный наряд](tests/order_removal.py) |
| Исходники | `cad-files`, `cad-download`, `dental-projects` | `cad-upload`, `cad-decision`, `dental-project-submit` | [Передача проекта](tests/project_handoff.py) |
| Цех | `production-queue`, `production-unplanned`, `quality-queue` | `production-template`, `production-start`, `production-task-pause`, `production-task-resume`, `production-finish` | [Смена](tests/mixed_shift.py) |
| Материалы | `purchase-workspace`, `purchase-batch` | `purchase-prepare`, `purchase-arrival`, `supplier-invoice`, `purchase-paid`, `purchase-check` | [Дефицит и приёмка](tests/office_supply_browser.py) |
| Курьер и самовывоз | `routing-inputs`, `courier-route`, `courier-receipt` | `routing-publish`, `courier-action`, `journal-handoff` | [Частичная доставка](tests/partial_delivery.py) |
| Документы | `documents`, `document`, `document-preview`, `billing-preparations`, `pdf` | `issue`, `document-revise`, `period-document-issue`, `invoice-correction` | [Групповой счёт](tests/group_billing.php) |
| Расчёты | `receipt-targets`, `receivables`, `reconciliation` | `receipt-plan`, `receipt-confirm`, `payment-refund`, `payment-transfer` | [Распределение](tests/receipt_allocation.php) |
| Переписка и помощь | `order-chat`, `clinic-chat`, `support-tickets`, `support-ticket` | `message`, `clinic-chat-send`, `support-create`, `support-reply` | [Поддержка](server/support.php) |

## Примеры для учебного окружения

Поиск по номеру через `GET /api.php?action=orders&q=125` возвращает видимую пользователю выборку. Для карточки используйте `GET /api.php?action=order&id=<UUID>`. Номер для поиска и UUID записи различаются.

Уведомление о дате поставки от поставщика учитывается командой `POST /api.php?action=purchase-arrival`. Пример формы тела приведён ниже. Вместо заполнителей передайте идентификатор закупки, актуальную редакцию и согласованную дату. Поле `arrival_revision` берут при чтении листа. Для снятия ранее установленного срока передайте пустую дату и укажите причину. Запись даты не увеличивает складской остаток.

```json
{
  "id": "<UUID закупки>",
  "revision": 0,
  "expected_on": "2030-01-15",
  "note": "Срок подтверждён поставщиком"
}
```

Команда `purchase-check` принимает фактически полученное количество по идентификаторам строк листа. Значение `"2.5"` означает 2,5 единицы материала. После приёмки обновите лист, очередь потребности и карточку материала. Полный пример проверяет [сценарий поставки](tests/office_supply_browser.py).

## Форматы и ошибки

- Успешные обычные ответы содержат JSON. Для PDF, исходников и архивов проверяйте фактический тип ответа до сохранения. Ошибка может прийти как JSON с полем `error`.
- Базовый предел JSON составляет 65 536 байт. В маршрутизаторе есть отдельные пределы импорта, вложений, счетов и фотографий. Загрузки `cad-upload`, `journal-scan-upload`, `office-draft-upload`, `clinic-scan-upload` принимают multipart. Для них используйте [transferMesh](src/api.js).
- 400, 413 или 415 требуют сверить формат, размер и тип запроса. Для 401 обновите сеанс, для 403 проверьте доступ и состояние формы. При 409 перечитайте запись и покажите причину конфликта. При 422 исправьте данные. При 500 сначала проверьте, произошла ли операция.
- Действия, доступные конкретной роли, определяются сервером. Этот указатель описывает основные сценарии. Не используйте его как перечень выданных полномочий.

## Пересчёт и отдельная закупка со склада

- Владелец и кладовщик получают партии через `GET stock&count=1`. В `POST stock-count` передают от 1 до 250 изменённых строк в `lines`. Поля каждой строки — `material`, `lot_id`, `revision`, `quantity` в единицах материала. При нулевом запасе без активной партии `lot_id` равен `null`. При конфликте версий или нарушении резерва все изменения отменяются.
- Владелец и закупщик получают варианты поставщиков через `GET stock&buy=<id>`. Ответ содержит ожидаемый объём `pending`, предложение `suggested` в тысячных долях единицы, поставщиков и `version`. Для отдельной закупки передают в `POST purchase-prepare` поля `material_id`, `version`, `quantity`, `unit_price` в рублях, `supplier_sku` и `supplier_id` либо `new_supplier` с необязательной почтой `email`. Лист формируется без отправки. Прежняя команда с одним `supplier_id` объединяет черновики поставщика.
