# Данные Dental

Точное описание таблиц, полей, функций, ограничений и индексов находится в [server/schema.sql](server/schema.sql). Схема применяется целиком внутри транзакции через [команду migrate](server/admin.php). Читайте также последующие ALTER TABLE в том же файле. Первая декларация таблицы может не содержать всех полей действующей версии.

## От клиники до расчётов

```mermaid
flowchart LR
   labs --> clinics
   clinics --> clinic_branches
   clinics --> clinic_doctors
   clinics --> orders
   orders --> order_items
   order_items --> production_tasks
   production_tasks --> production_task_supplies
   materials --> stock_lots
   materials --> stock_reservations
   materials --> stock_movements
   stock_movements --> stock_movement_lots
   stock_lots --> stock_movement_lots
   orders --> order_handoffs
   orders --> order_charges
   orders --> period_invoice_orders
   documents --> period_invoice_orders
   documents --> document_revisions
   payments --> order_payment_allocations
```

Стрелки показывают, откуда начать поиск связанной записи. Прямые внешние ключи и составные ключи сверяйте в SQL. Для группового счёта ищите состав через `period_invoice_orders`. По одному полю в заголовке документа состав не восстановить.

## Инварианты

- **Область доступа.** Номер заказа уникален в лаборатории, номер документа в лаборатории и виде документа. Для запроса из кабинета нужен контекст `lab_id` и ограничения роли. UUID сам по себе прав не даёт. Удалённые номера учитываются в `deleted_order_numbers`.
- **Точность.** Денежные суммы хранятся в целых копейках. `money()` принимает строку в рублях с точкой или запятой и до двух знаков после разделителя. Количества материалов нормируются в тысячные доли единицы материала. Не умножайте на тысячу количество конструкций или число минут.
- **Сроки.** Храните календарный срок отдельно от времени события. При записи учитываются часовой пояс и его ревизия в `labs`. История изменений находится в `lab_zone_changes`.
- **Запасы.** Различайте остаток, резерв и доступное количество. В учёт прихода включайте фактически принятые партии. Для проверки расхода сопоставляйте наряд, операцию, движение и распределение по партиям. Освобождение резерва не является возвратом уже потраченного материала.
- **Суммы.** Стоимость работ, начисление, окончательная стоимость документа, поступление и долг могут различаться. Для сверки используйте начисления, состав счета, распределения, переносы, зачтённые авансы и обратные записи. Суммирование всех PDF удваивает одни и те же услуги.
- **Повтор.** Ключ обычной записи связан с пользователем. На уровне `requests` сверяются действие и тело. Изменения статуса и финансов должны проходить через бизнес-команды. Ручная правка сумм в таблицах разрушает сверку.

## Диагностика на отдельной учебной базе

Следующий запрос читает каталоги PostgreSQL и не выводит данные людей или организаций. Отсутствие таблиц ядра означает, что следует проверить применённую версию схемы.

```sql
SELECT name, to_regclass('public.' || name) IS NOT NULL AS installed
FROM (VALUES ('labs'), ('orders'), ('order_items'), ('production_tasks'),
             ('stock_movements'), ('order_handoffs'), ('order_charges'),
             ('documents'), ('requests')) AS core(name)
ORDER BY name;
```

Наличие таблиц не подтверждает корректность данных. До переноса выполняйте [сквозные сценарии](TEST_PLAN.md) и [учебное восстановление](RECOVERY.md).

## Указатель таблиц

Список относится к декларациям в схеме репозитория. При изменении схемы проверка сверяет имена. Кэш PDF допускает пересоздание. Исходные документы и их редакции сохраняются отдельно.

| Группа | Таблицы |
|---|---|
| Лаборатория, кабинеты, приглашения | `labs`, `clinics`, `users`, `invitations`, `clinic_workspace_invitations`, `lab_export_audit`, `requests`, `access_limits`, `lab_zone_changes`, `clinic_branches`, `clinic_doctors`, `accountant_access`, `journal_receipt_access`, `journal_discount_access` |
| Подписка | `subscription_plan`, `lab_subscriptions`, `subscription_events` |
| Наряды, черновики, ожидания | `orders`, `deleted_order_numbers`, `order_items`, `order_events`, `order_lab_notes`, `order_pause_events`, `office_drafts`, `office_draft_scans`, `journal_drafts`, `clinic_intake_rules`, `portal_intake_decisions`, `order_lead_history`, `order_clarifications`, `order_wait_rules`, `order_waits` |
| Справочники и тарифы | `catalog_items`, `doctor_rates`, `clinic_catalog_prices`, `catalog_tooth_pairs`, `clinic_price_history`, `order_price_events` |
| Этапы, время, контроль | `operations`, `operation_timers`, `production_calendars`, `production_tasks`, `production_material_changes`, `production_quality_events`, `production_usage_corrections`, `production_task_pauses`, `production_time_estimates`, `operation_time_corrections`, `production_task_help`, `production_shift_requests`, `equipment_intervals` |
| Назначение, выработка и себестоимость | `order_cost_entries`, `piecework_codes`, `production_assignment_history`, `piecework_rates`, `piecework_sheets`, `piecework_decisions`, `piecework_credits`, `contract_jobs` |
| Материалы и производство | `materials`, `stock_reservations`, `stock_movements`, `stock_alerts`, `stock_lots`, `stock_lot_reviews`, `stock_movement_lots`, `stock_lot_audits`, `production_reserve_requests`, `production_task_supplies`, `manufacturing_outputs`, `manufacturing_blanks`, `manufacturing_runs`, `production_reserve_rules` |
| Поставщики и закупки | `purchase_orders`, `suppliers`, `supplier_materials`, `purchase_batches`, `purchase_arrival_history`, `supplier_invoice_files`, `purchase_mail`, `purchase_mail_events`, `purchase_reply_reviews`, `purchase_invoice_inbox`, `purchase_receipts`, `purchase_waybills`, `purchase_return_settlements`, `purchase_short_settlements` |
| Файлы, слепки и примерка | `dental_projects`, `dental_project_transfers`, `sample_assignments`, `sample_items`, `sample_reviews`, `cad_series`, `scan_messages`, `scan_message_keys`, `cad_versions`, `cad_item_sources`, `order_fittings`, `fitting_items`, `fitting_events` |
| Перевозка, рейсы, упаковка | `logistics_requests`, `logistics_shipments`, `logistics_shipment_events`, `shipment_incidents`, `logistics_events`, `delivery_items`, `lab_routing_inputs`, `courier_shift_inputs`, `route_calculations`, `courier_route_versions`, `courier_marks`, `packing_lists`, `packing_places` |
| Заявки через бота | `pickup_bot_codes`, `pickup_bot_links`, `pickup_bot_updates`, `pickup_bot_receipts` |
| Передача и гарантия | `order_handoffs`, `warranty_claims`, `warranty_handoff_items`, `ready_handoff_items`, `free_handoff_items`, `warranty_photos` |
| Документы | `documents`, `document_revisions`, `billing_preparations`, `period_invoice_orders`, `invoice_corrections`, `invoice_cancellations`, `document_pdf_files`, `monthly_document_sets`, `monthly_pdf_cache`, `monthly_document_files` |
| Начисления и платежи | `payments`, `payment_refunds`, `payment_transfers`, `clinic_advances`, `clinic_advance_moves`, `clinic_accrual_rules`, `order_charges`, `finance_period_events`, `order_payment_allocations`, `charge_followups`, `order_allocation_reversals`, `clinic_receipt_voids` |
| Сообщения, уведомления и поддержка | `messages`, `notifications`, `support_operators`, `support_tickets`, `support_messages`, `support_photos`, `support_audit`, `clinic_messages`, `clinic_chat_reads`, `chat_photos` |
| Перенос и наблюдения пилота | `pilot_observations`, `trial_import_batches`, `clinic_openings`, `clinic_opening_lines`, `clinic_opening_allocations`, `trial_stock_imports`, `stock_opening_materials`, `trial_archive_orders`, `trial_work_transfers`, `trial_document_files` |
