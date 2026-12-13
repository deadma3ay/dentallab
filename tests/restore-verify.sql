DO $$ BEGIN
    IF (SELECT count(*) FROM labs)<>2 OR (SELECT count(*) FROM orders WHERE number=1)<>2
        OR (SELECT count(*) FROM lab_zone_changes)<>1
        OR NOT EXISTS(SELECT 1 FROM labs WHERE dental_zone(id)='Asia/Yekaterinburg' AND zone_revision=0)
        OR NOT EXISTS(SELECT 1 FROM labs WHERE dental_zone(id)='Europe/Moscow' AND zone_revision=1)
        OR (SELECT count(*) FROM catalog_items WHERE tariff_revision=3)<>2
        OR (SELECT count(*) FROM clinic_price_history)<>4
        OR (SELECT count(*) FROM dental_order_leads WHERE revision=1 AND lead_name='Synthetic tech')<>2
        OR (SELECT count(*) FROM packing_lists)<>2 OR (SELECT count(*) FROM packing_places)<>2
        OR (SELECT count(*) FROM clinic_price_history WHERE revision=2 AND new_price IS NULL)<>2
        OR (SELECT count(*) FROM documents)<>1 OR (SELECT sum(amount) FROM payments) IS DISTINCT FROM 10000
        OR (SELECT sum(total) FROM document_revisions) IS DISTINCT FROM 22000
        OR NOT EXISTS(SELECT 1 FROM scan_messages m JOIN scan_message_keys k ON k.message_id=m.id AND k.lab_id=m.lab_id
            JOIN cad_series s ON s.incoming_id=m.id AND s.lab_id=m.lab_id
            JOIN cad_versions v ON v.series_id=s.id AND v.lab_id=m.lab_id
            WHERE s.order_id IS NULL AND m.order_id IS NULL AND m.manifest=jsonb_build_array(v.sha256)
              AND m.assignment='Pending scan' AND k.source_key='sample-mail')
        OR (SELECT count(*) FROM cad_versions)<>3 OR (SELECT count(*) FROM warranty_photos)<>1
        OR (SELECT count(*) FROM chat_photos)<>1
        OR (SELECT count(*) FROM trial_work_transfers)<>2
        OR (SELECT count(*) FROM order_clarifications WHERE state='answered' AND resolved_by=recipient_id)<>2
        OR (SELECT count(*) FROM order_wait_rules)<>2 OR (SELECT count(*) FROM order_waits WHERE closed_at>deadline)<>2
        OR (SELECT count(*) FROM pilot_observations)<>3
        OR (SELECT count(*) FROM clinic_accrual_rules)<>2 OR (SELECT count(*) FROM ready_handoff_items)<>2
        OR (SELECT count(*) FROM dental_journal_receivers WHERE enabled)<>2
        OR (SELECT count(*) FROM dental_journal_discounts WHERE max_discount=750)<>2
        OR (SELECT count(*) FROM dental_accountant_access WHERE revision=2 AND issue AND reversal AND NOT correction AND NOT refund)<>2
        OR (SELECT count(*) FROM free_handoff_items)<>2 OR (SELECT count(*) FROM order_price_events WHERE no_charge)<>2
        OR (SELECT count(*) FROM order_handoff_items WHERE amount=0)<>2
        OR EXISTS(SELECT 1 FROM free_handoff_items JOIN dental_charge_events USING(lab_id,order_id,item_id))
        OR (SELECT count(*) FROM charge_followups WHERE disputed AND expected_amount=250000)<>2
        OR (SELECT count(*) FROM dental_charge_events WHERE charged_on='2025-01-31' AND kind='readiness')<>2
        OR (SELECT count(*) FROM trial_stock_imports)<>2
        OR (SELECT count(*) FROM clinic_openings)<>2 OR (SELECT count(*) FROM clinic_opening_lines)<>4
        OR (SELECT count(*) FROM clinic_opening_allocations)<>4
        OR (SELECT count(*) FROM clinic_advances WHERE payment_purpose->>'text'='Долг № 0017')<>2
        OR (SELECT count(*) FROM dental_reserve_authority WHERE reviewer_id IS NOT NULL AND allowance=25)<>2
        OR (SELECT sum(amount) FROM piecework_credits) IS DISTINCT FROM 90555
        OR (SELECT count(*) FROM production_time_estimates)<>4
        OR (SELECT count(*) FROM pickup_bot_receipts)<>2 OR (SELECT count(*) FROM pickup_bot_updates)<>2
        OR (SELECT count(*) FROM piecework_sheets WHERE paid_at IS NOT NULL)<>2
        OR (SELECT count(*) FROM stock_opening_materials)<>1
        OR (SELECT count(*) FROM trial_document_files WHERE encode(sha256(contents),'hex')=sha256)<>2
        OR (SELECT count(*) FROM stock_lot_audits WHERE kind='count')<>1
        OR (SELECT sum(cost) FROM stock_movement_lots) IS DISTINCT FROM 24550
        OR (SELECT count(*) FROM production_usage_corrections)<>2
        OR (SELECT count(*) FROM manufacturing_outputs)<>2
        OR (SELECT count(*) FROM manufacturing_outputs WHERE estimate=450 AND estimate_basis='software' AND estimate_program='CAM QA')<>1
        OR (SELECT count(*) FROM manufacturing_outputs WHERE estimate=450 AND estimate_basis IS NULL AND estimate_program IS NULL)<>1
        OR (SELECT count(*) FROM production_task_supplies WHERE usage_origin='declared')<>1
        OR (SELECT count(*) FROM manufacturing_runs)<>2
        OR (SELECT count(*) FROM contract_jobs WHERE received_at IS NOT NULL)<>2
        OR (SELECT count(*) FROM operations WHERE contract_job_id IS NOT NULL AND minutes=0)<>2
        OR (SELECT count(*) FROM manufacturing_blanks)<>2
        OR (SELECT count(*) FROM dental_production_demands WHERE ordinal=1)<>2
        OR (SELECT sum(quantity) FROM production_reserve_requests) IS DISTINCT FROM 2000
        OR (SELECT count(*) FROM shipment_incidents WHERE closed_at IS NULL)<>2
        OR (SELECT sum(cost) FROM dental_task_lots) IS DISTINCT FROM 7500
        OR (SELECT sum(remaining_cost) FROM stock_lots) IS DISTINCT FROM 22500
        OR EXISTS(SELECT 1 FROM materials m WHERE m.stock<>(SELECT COALESCE(sum(l.remaining),0)
            FROM stock_lots l WHERE l.lab_id=m.lab_id AND l.material_id=m.id))
        OR EXISTS(SELECT 1 FROM materials m WHERE m.reserved<>(SELECT COALESCE(sum(r.quantity),0)
            FROM stock_reservations r WHERE r.lab_id=m.lab_id AND r.material_id=m.id))
    THEN
        RAISE EXCEPTION 'Restored fixture invariants failed';
    END IF;
    BEGIN
        UPDATE orders SET clinic_id='20000000-0000-4000-8000-000000000002'
            WHERE id='40000000-0000-4000-8000-000000000001';
        RAISE EXCEPTION 'Restored schema accepted an order with a clinic from another lab';
    EXCEPTION WHEN foreign_key_violation THEN
        NULL;
    END;
END $$;

SELECT jsonb_build_object(
    'services',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM contract_jobs t),
    'models',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM manufacturing_outputs t),
    'runs',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM manufacturing_runs t),
    'blanks',(SELECT jsonb_agg(to_jsonb(t) ORDER BY lot_id) FROM manufacturing_blanks t),
    'pickup_confirmations',(SELECT jsonb_agg(to_jsonb(t) ORDER BY request_id) FROM pickup_bot_receipts t),
    'estimates',(SELECT jsonb_agg(to_jsonb(t) ORDER BY task_id,revision) FROM production_time_estimates t),
    'labs',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM labs t),
    'clinics',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM clinics t),
    'users',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM users t),
    'clarifications',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM order_clarifications t),
    'wait_rules',(SELECT jsonb_agg(to_jsonb(t) ORDER BY lab_id,kind,revision) FROM order_wait_rules t),
    'reserve_rules',(SELECT jsonb_agg(to_jsonb(t) ORDER BY lab_id,revision) FROM production_reserve_rules t),
    'waits',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM order_waits t),
    'receipt_access',(SELECT jsonb_agg(to_jsonb(t) ORDER BY member_id,revision) FROM journal_receipt_access t),
    'accountant_access',(SELECT jsonb_agg(to_jsonb(t) ORDER BY member_id,revision) FROM accountant_access t),
    'discount_access',(SELECT jsonb_agg(to_jsonb(t) ORDER BY member_id,revision) FROM journal_discount_access t)
) || jsonb_build_object(
    'shipments',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM logistics_shipments t),
    'incidents',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM shipment_incidents t),
    'orders',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM orders t),
    'rules',(SELECT jsonb_agg(to_jsonb(t) ORDER BY lab_id) FROM clinic_accrual_rules t),
    'charges',(SELECT jsonb_agg(to_jsonb(t) ORDER BY item_id) FROM order_charges t),
    'followups',(SELECT jsonb_agg(to_jsonb(t) ORDER BY item_id,revision) FROM charge_followups t),
    'deliveries',(SELECT jsonb_agg(to_jsonb(t) ORDER BY item_id) FROM ready_handoff_items t),
    'no_charge',(SELECT jsonb_agg(to_jsonb(t) ORDER BY item_id) FROM free_handoff_items t),
    'prices',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM order_price_events t),
    'items',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM order_items t),
    'trial_import_batches',(SELECT jsonb_agg(to_jsonb(t) ORDER BY lab_id,number) FROM trial_import_batches t),
    'trial_archive_orders',(SELECT jsonb_agg(to_jsonb(t) ORDER BY lab_id,batch_number,external_key) FROM trial_archive_orders t),
    'trial_document_files',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM trial_document_files t),
    'trial_work_transfers',(SELECT jsonb_agg(to_jsonb(t) ORDER BY lab_id,order_id) FROM trial_work_transfers t),
    'clinic_openings',(SELECT jsonb_agg(to_jsonb(t) ORDER BY lab_id,clinic_id) FROM clinic_openings t),
    'piecework_codes',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM piecework_codes t),
    'piecework_rates',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM piecework_rates t),
    'piecework_credits',(SELECT jsonb_agg(to_jsonb(t) ORDER BY task_id) FROM piecework_credits t),
    'piecework_decisions',(SELECT jsonb_agg(to_jsonb(t) ORDER BY task_id) FROM piecework_decisions t),
    'piecework_sheets',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM piecework_sheets t),
    'clinic_advances',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM clinic_advances t),
    'clinic_opening_lines',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM clinic_opening_lines t),
    'clinic_opening_allocations',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM clinic_opening_allocations t),
    'trial_stock_imports',(SELECT jsonb_agg(to_jsonb(t) ORDER BY lab_id,batch_number,revision) FROM trial_stock_imports t),
    'stock_opening_materials',(SELECT jsonb_agg(to_jsonb(t) ORDER BY lab_id,material_id) FROM stock_opening_materials t),
    'documents',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM documents t),
    'document_revisions',(SELECT jsonb_agg(to_jsonb(t) ORDER BY document_id,revision) FROM document_revisions t),
    'payments',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM payments t),
    'cad_series',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM cad_series t),
    'cad_versions',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM cad_versions t),
    'warranty_claims',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM warranty_claims t),
    'warranty_photos',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM warranty_photos t),
    'clinic_messages',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM clinic_messages t),
    'chat_photos',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM chat_photos t),
    'materials',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM materials t),
    'reservations',(SELECT jsonb_agg(to_jsonb(t) ORDER BY material_id,order_id) FROM stock_reservations t),
    'lots',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM stock_lots t),
    'usage',(SELECT jsonb_agg(to_jsonb(t) ORDER BY task_id,revision) FROM production_usage_corrections t),
    'observations',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM pilot_observations t),
    'supplies',(SELECT jsonb_agg(to_jsonb(t) ORDER BY task_id,ordinal) FROM production_task_supplies t),
    'supplement',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM production_reserve_requests t),
    'movements',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM stock_movements t),
    'links',(SELECT jsonb_agg(to_jsonb(t) ORDER BY movement_id,lot_id) FROM stock_movement_lots t),
    'audits',(SELECT jsonb_agg(to_jsonb(t) ORDER BY id) FROM stock_lot_audits t),
    'payment_sequence',(SELECT last_value FROM payments_id_seq),
    'audit_sequence',(SELECT last_value FROM stock_lot_audits_id_seq)
);
