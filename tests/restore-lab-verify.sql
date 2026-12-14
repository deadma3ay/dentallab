DO $$ BEGIN
    IF (SELECT count(*) FROM labs)<>1
        OR NOT EXISTS(SELECT 1 FROM lab_zone_changes c JOIN labs l ON l.id=c.lab_id
            JOIN users u ON u.id=c.author_id AND u.lab_id=l.id
            WHERE l.zone_revision=c.revision AND c.previous_zone='Asia/Yekaterinburg'
            AND dental_zone(l.id)='Europe/Moscow' AND c.time_zone=l.time_zone AND u.role='owner')
        OR (SELECT count(*) FROM catalog_items)<>1 OR (SELECT count(*) FROM clinic_price_history)<>2
        OR NOT EXISTS(SELECT 1 FROM clinic_price_history h JOIN catalog_items i ON i.id=h.catalog_item_id AND i.lab_id=h.lab_id
            JOIN users u ON u.id=h.changed_by AND u.lab_id=h.lab_id
            WHERE h.revision=2 AND h.previous_price=420000 AND h.new_price IS NULL AND i.tariff_revision=3)
        OR EXISTS(SELECT 1 FROM clinic_catalog_prices)
        OR (SELECT count(*) FROM order_lead_history)<>1
        OR (SELECT count(*) FROM packing_lists)<>1 OR (SELECT count(*) FROM packing_places)<>1
        OR NOT EXISTS(SELECT 1 FROM packing_places p JOIN packing_lists b ON b.id=p.list_id AND p.lab_id=b.lab_id
            JOIN order_items i ON i.lab_id=p.lab_id AND i.id=p.item_id AND i.order_id=p.order_id
            WHERE i.quality_checked_at=p.checked_at AND b.number=1 AND i.teeth='21')
        OR NOT EXISTS(SELECT 1 FROM dental_order_leads h
            JOIN users t ON t.id=h.technician_id AND t.lab_id=h.lab_id AND t.role='technician'
            JOIN users a ON a.id=h.changed_by AND a.lab_id=h.lab_id AND a.role='administrator'
            WHERE h.lead_name=t.name AND h.revision=1)
        OR (SELECT count(*) FROM order_clarifications)<>1
        OR (SELECT count(*) FROM order_wait_rules)<>1 OR (SELECT count(*) FROM order_waits)<>1
        OR NOT EXISTS(SELECT 1 FROM order_waits w JOIN order_wait_rules r USING(lab_id,kind,revision)
            JOIN order_clarifications c ON c.lab_id=w.lab_id AND c.order_id=w.order_id AND c.id=w.source_id
            WHERE w.closed_at>w.deadline AND w.detail='QA wait '||w.lab_id AND r.lead_id=c.requested_by)
        OR NOT EXISTS(SELECT 1 FROM order_clarifications q JOIN orders o ON o.id=q.order_id AND o.lab_id=q.lab_id
            JOIN users r ON r.lab_id=q.lab_id AND r.id=q.recipient_id AND r.clinic_id=o.clinic_id
            WHERE q.state='answered' AND q.resolved_by=r.id AND q.comment='QA reply '||q.lab_id)
        OR (SELECT id FROM labs) IS DISTINCT FROM '10000000-0000-4000-8000-000000000001'::uuid
        OR (SELECT count(*) FROM orders)<>3 OR (SELECT count(*) FROM clinics)<>1
        OR (SELECT count(*) FROM clinic_accrual_rules)<>1
        OR (SELECT count(*) FROM dental_charge_events)<>1
        OR (SELECT count(*) FROM charge_followups)<>1
        OR NOT EXISTS(SELECT 1 FROM charge_followups WHERE disputed AND expected_amount=250000 AND outstanding=450000)
        OR (SELECT count(*) FROM ready_handoff_items)<>1
        OR (SELECT count(*) FROM journal_receipt_access)<>1 OR EXISTS(SELECT 1 FROM dental_journal_receivers)
        OR (SELECT count(*) FROM journal_discount_access WHERE max_discount=750)<>1 OR EXISTS(SELECT 1 FROM dental_journal_discounts)
        OR (SELECT count(*) FROM accountant_access)<>2 OR EXISTS(SELECT 1 FROM dental_accountant_access)
        OR (SELECT count(*) FROM accountant_access a JOIN users u ON a.member_id=u.id AND a.lab_id=u.lab_id
            WHERE a.issue AND u.auth_revision>a.member_revision AND u.disabled_at IS NOT NULL)<>2
        OR NOT EXISTS(SELECT 1 FROM journal_receipt_access a JOIN users u ON a.member_id=u.id AND a.lab_id=u.lab_id
            WHERE a.enabled AND u.auth_revision>a.member_revision AND u.disabled_at IS NOT NULL)
        OR (SELECT count(*) FROM free_handoff_items)<>1 OR (SELECT count(*) FROM order_price_events)<>1
        OR NOT EXISTS(SELECT 1 FROM free_handoff_items f
            JOIN order_price_events p USING(lab_id,order_id,item_id)
            JOIN order_items i ON i.lab_id=f.lab_id AND i.order_id=f.order_id AND i.id=f.item_id
            JOIN order_handoffs h ON h.lab_id=f.lab_id AND h.order_id=f.order_id AND h.id=f.handoff_id
            WHERE i.no_charge AND i.unit_price=0 AND p.no_charge AND p.new_price=0 AND p.previous_price=450000
                AND p.reason='QA sample 10000000-0000-4000-8000-000000000001' AND p.author_id=h.author_id
                AND NOT EXISTS(SELECT 1 FROM order_charges c WHERE c.lab_id=f.lab_id AND c.item_id=f.item_id))
        OR NOT EXISTS(SELECT 1 FROM dental_charge_events c JOIN order_handoff_items i USING(lab_id,order_id,item_id)
            JOIN order_handoffs h ON h.lab_id=i.lab_id AND h.order_id=i.order_id AND h.id=i.handoff_id
            WHERE c.kind='readiness' AND c.charged_on='2025-01-31' AND h.handed_on='2025-02-01'
                AND c.amount=450000 AND i.amount=c.amount)
        OR (SELECT count(*) FROM trial_import_batches)<>1 OR (SELECT count(*) FROM trial_archive_orders)<>2
        OR (SELECT count(*) FROM trial_document_files)<>1 OR (SELECT count(*) FROM trial_work_transfers)<>1
        OR (SELECT count(*) FROM trial_stock_imports)<>1 OR (SELECT count(*) FROM stock_opening_materials)<>1
        OR (SELECT count(*) FROM clinic_openings)<>1 OR (SELECT count(*) FROM clinic_opening_lines)<>2
        OR (SELECT count(*) FROM clinic_opening_allocations)<>2 OR (SELECT count(*) FROM clinic_advances)<>2
        OR (SELECT sum(balance) FROM clinic_opening_lines WHERE balance>0)
            -(SELECT sum(amount) FROM clinic_opening_allocations) IS DISTINCT FROM 574995
        OR (SELECT sum(balance) FROM clinic_opening_lines)
            -(SELECT sum(amount) FROM clinic_advances WHERE method='bank') IS DISTINCT FROM 549000
        OR NOT EXISTS (SELECT 1 FROM clinic_advances a JOIN clinic_opening_allocations x
            ON x.lab_id=a.lab_id AND x.clinic_id=a.clinic_id AND x.advance_id=a.id
            JOIN clinic_opening_lines l ON l.lab_id=x.lab_id AND l.clinic_id=x.clinic_id AND l.id=x.line_id
            WHERE a.payment_purpose->>'text'='Долг № 0017' AND a.payment_purpose#>>'{matches,0,number}'=l.legacy_number
            AND a.payment_purpose#>>'{matches,0,applied}'=x.amount::text AND x.amount=a.amount AND a.amount=1000)
        OR (SELECT count(*) FROM production_reserve_rules)<>1
        OR NOT EXISTS(SELECT 1 FROM production_reserve_rules r JOIN users u ON u.lab_id=r.lab_id AND u.id=r.reviewer_id
            WHERE u.disabled_at IS NOT NULL AND r.allowance=25 AND r.revision=1)
        OR EXISTS(SELECT 1 FROM dental_reserve_authority WHERE reviewer_id IS NOT NULL)
        OR (SELECT count(*) FROM piecework_credits)<>1 OR (SELECT count(*) FROM piecework_rates)<>1
        OR (SELECT count(*) FROM production_time_estimates)<>2
        OR (SELECT count(*) FROM pickup_bot_receipts)<>1 OR EXISTS(SELECT 1 FROM pickup_bot_updates)
        OR NOT EXISTS(SELECT 1 FROM pickup_bot_receipts b JOIN users u ON u.id=b.reviewed_by AND u.lab_id=b.lab_id
            JOIN logistics_requests l ON l.lab_id=b.lab_id AND l.id=b.request_id
            WHERE b.decision='informed' AND b.state='unknown' AND b.issue='uncertain' AND u.disabled_at IS NOT NULL)
        OR NOT EXISTS(SELECT 1 FROM production_time_estimates v JOIN users u ON u.lab_id=v.lab_id AND u.id=v.author_id
            WHERE v.revision=2 AND v.elapsed_seconds=1200 AND v.minutes=13 AND v.reason='QA estimate')
        OR (SELECT count(*) FROM piecework_decisions)<>1 OR (SELECT count(*) FROM piecework_sheets)<>1
        OR (SELECT count(*) FROM production_usage_corrections)<>1
        OR (SELECT count(*) FROM manufacturing_runs)<>1
        OR (SELECT count(*) FROM contract_jobs)<>1
        OR NOT EXISTS (SELECT 1 FROM contract_jobs j JOIN production_tasks t ON t.id=j.task_id AND t.lab_id=j.lab_id
            JOIN suppliers s ON s.lab_id=j.lab_id AND s.id=j.supplier_id
            JOIN order_cost_entries e ON e.id=j.cost_id AND e.order_id=j.order_id
            JOIN operations o ON o.contract_job_id=j.id AND o.production_task_id=t.id
            WHERE t.outsourced AND e.actual=80000 AND j.receipt='QA receipt' AND o.minutes=0 AND o.included)
        OR (SELECT count(*) FROM manufacturing_blanks)<>1
        OR (SELECT count(*) FROM manufacturing_outputs)<>1
        OR (SELECT count(*) FROM production_task_supplies WHERE usage_origin='declared')<>1
        OR NOT EXISTS (SELECT 1 FROM manufacturing_runs r
            JOIN manufacturing_outputs v ON v.lab_id=r.lab_id AND v.task_id=r.task_id AND v.id=r.output_id
            JOIN manufacturing_blanks b ON b.lab_id=r.lab_id AND b.lot_id=r.lot_id
            JOIN production_tasks t ON t.lab_id=r.lab_id AND t.id=r.task_id
            WHERE b.code='DISK-A' AND v.estimate=450 AND t.usage_origin='runs'
                AND v.estimate_basis='software' AND v.estimate_program='CAM QA'
                AND t.actual_quantity=250 AND r.quantity=500 AND t.run_quantity=500)
        OR (SELECT count(*) FROM dental_production_demands WHERE material_id IS NOT NULL)<>2
        OR (SELECT count(*) FROM dental_production_demands d JOIN production_tasks t ON t.id=d.id
            WHERE t.outsourced AND d.material_id IS NULL AND d.required_quantity=0)<>1
        OR (SELECT count(*) FROM production_reserve_requests)<>1
        OR NOT EXISTS (SELECT 1 FROM dental_production_demands d
            JOIN production_reserve_requests r ON r.lab_id=d.lab_id AND r.task_id=d.id AND r.material_id=d.material_id
            JOIN materials m ON m.lab_id=d.lab_id AND m.id=d.material_id
            WHERE d.ordinal=1 AND m.sku='SECOND' AND d.required_quantity=1500 AND d.actual_quantity=0
                AND d.base_material_quantity=1000 AND r.quantity=500 AND r.status='approved')
        OR (SELECT count(*) FROM shipment_incidents)<>1 OR (SELECT count(*) FROM logistics_shipments)<>1
        OR NOT EXISTS (SELECT 1 FROM shipment_incidents i
            JOIN logistics_shipments s ON s.lab_id=i.lab_id AND s.id=i.shipment_id AND s.request_id=i.request_id
            JOIN logistics_shipment_events e ON e.lab_id=i.lab_id AND e.shipment_id=i.shipment_id
            JOIN users u ON u.lab_id=i.lab_id AND u.id=i.reported_by
            WHERE i.closed_at IS NULL AND i.kind='lost' AND i.reason='Label check' AND s.state='courier'
                AND s.custody_revision=i.custody_revision+1 AND u.id=i.holder_id AND u.id=s.holder_id
                AND u.role='courier' AND e.author_id=u.id AND e.action='collect')
        OR (SELECT count(*) FROM dental_task_lots)<>1
        OR NOT EXISTS (SELECT 1 FROM production_usage_corrections c
            JOIN dental_task_lots a USING(lab_id,order_id,task_id,material_id)
            JOIN stock_lots l ON l.lab_id=c.lab_id AND l.material_id=c.material_id AND l.id=a.lot_id
            JOIN stock_movements s ON s.lab_id=c.lab_id AND s.id=c.returned AND s.production_task_id=c.task_id
            WHERE a.quantity=250 AND a.cost=2500 AND l.remaining=750 AND l.remaining_cost=7500
                AND s.quantity=250 AND s.kind='usage_return' AND c.reason='Label check'
                AND c.before_usage->0->>'cost'='5000' AND c.after_usage->0->>'cost'='2500')
        OR NOT EXISTS (SELECT 1 FROM piecework_credits p
            JOIN piecework_rates r ON r.lab_id=p.lab_id AND r.technician_id=p.technician_id AND r.id=p.rate_id
            JOIN piecework_codes c ON c.lab_id=r.lab_id AND c.id=r.work_code_id
            JOIN piecework_sheets s ON s.lab_id=p.lab_id AND s.id=p.sheet_id AND s.technician_id=p.technician_id
            JOIN piecework_decisions d ON d.lab_id=p.lab_id AND d.task_id=p.task_id
            WHERE c.code='CAD' AND r.amount=p.amount AND s.paid_amount=p.amount AND d.accepted AND p.amount=35000)
        OR NOT EXISTS (SELECT 1 FROM clinic_opening_allocations x JOIN clinic_opening_lines l
            ON l.lab_id=x.lab_id AND l.clinic_id=x.clinic_id AND l.id=x.line_id
            JOIN clinic_advances a ON a.lab_id=x.lab_id AND a.clinic_id=x.clinic_id AND a.id=x.advance_id
            WHERE l.legacy_number='0017' AND l.balance-x.amount=575995 AND a.amount-x.amount=25995)
        OR NOT EXISTS (SELECT 1 FROM stock_opening_materials sm JOIN trial_stock_imports s
            USING(lab_id,batch_number,revision) JOIN materials m ON sm.lab_id=m.lab_id AND sm.material_id=m.id
            WHERE sm.external_key='M-01' AND m.sku='RESTORE-QA' AND m.stock=750 AND m.reserved=250
                AND s.decision->>'reason'='Synthetic owner' AND s.applied_at IS NOT NULL)
        OR NOT EXISTS (SELECT 1 FROM trial_import_batches b JOIN trial_work_transfers tr
            ON tr.lab_id=b.lab_id AND tr.batch_number=b.number
            JOIN orders o ON o.lab_id=tr.lab_id AND o.id=tr.order_id AND o.clinic_id=tr.clinic_id
            WHERE b.reverted_at IS NOT NULL AND o.number=2 AND tr.external_key='O-02'
                AND tr.plan->'history'->>0=o.title AND tr.approved_by=b.author_id)
        OR NOT EXISTS (SELECT 1 FROM trial_document_files WHERE order_key='O-01' AND document_key='D-01'
            AND contents=convert_to('Synthetic owner','UTF8') AND encode(sha256(contents),'hex')=sha256)
        OR (SELECT sum(total) FROM document_revisions) IS DISTINCT FROM 22000
        OR (SELECT sum(amount) FROM payments) IS DISTINCT FROM 10000
        OR NOT EXISTS(SELECT 1 FROM payments p JOIN documents d ON d.id=p.document_id AND d.lab_id=p.lab_id
            WHERE p.order_id=d.order_id AND p.received_on='2090-01-03' AND p.office_method='card'
                AND p.office_note='Synthetic receipt note')
        OR NOT EXISTS(SELECT 1 FROM scan_messages m JOIN scan_message_keys k ON k.message_id=m.id AND k.lab_id=m.lab_id
            JOIN cad_series s ON s.incoming_id=m.id AND s.lab_id=m.lab_id
            JOIN cad_versions v ON v.series_id=s.id AND v.lab_id=m.lab_id
            WHERE s.order_id IS NULL AND m.order_id IS NULL AND m.manifest=jsonb_build_array(v.sha256)
              AND m.assignment='Pending scan' AND k.source_key='sample-mail')
        OR (SELECT count(*) FROM cad_versions)<>2 OR (SELECT count(*) FROM warranty_photos)<>1
        OR (SELECT count(*) FROM chat_photos)<>1
        OR (SELECT sum(cost) FROM stock_movement_lots l JOIN materials m
            ON m.lab_id=l.lab_id AND m.id=l.material_id WHERE m.sku='RESTORE-QA') IS DISTINCT FROM 2050
        OR (SELECT sum(cost) FROM stock_movement_lots) IS DISTINCT FROM 9550
        OR (SELECT sum(cost) FROM dental_task_lots) IS DISTINCT FROM 2500
        OR (SELECT count(*) FROM support_tickets)<>1 OR (SELECT count(*) FROM support_photos)<>1
        OR (SELECT count(*) FROM support_messages)<>1 OR (SELECT count(*) FROM support_audit)<>1
        OR EXISTS(SELECT 1 FROM users WHERE email='external@example.test' OR login_user_id IS NOT NULL
            OR disabled_at IS NULL OR password_hash<>'disabled-isolated-recovery')
        OR EXISTS(SELECT 1 FROM support_messages m JOIN users u ON u.id=m.author_id
            WHERE u.email NOT LIKE '%@recovery.invalid')
        OR (SELECT body FROM support_messages) IS DISTINCT FROM 'Synthetic external operator reply'
        OR (SELECT count(*) FROM lab_subscriptions)<>1
        OR (SELECT count(*) FROM pilot_observations)<>2
        OR (SELECT sum(active_ms) FROM pilot_observations) IS DISTINCT FROM 170000
        OR EXISTS(SELECT 1 FROM pilot_observations WHERE observer_id<>'30000000-0000-4000-8000-000000000001')
    THEN
        RAISE EXCEPTION 'Isolated recovery did not retain the expected tenant-only data';
    END IF;
    BEGIN
        UPDATE orders SET clinic_id='20000000-0000-4000-8000-000000000002'
            WHERE id='40000000-0000-4000-8000-000000000001';
        RAISE EXCEPTION 'Recovery did not restore tenant foreign keys';
    EXCEPTION WHEN foreign_key_violation THEN
        NULL;
    END;
END $$;
