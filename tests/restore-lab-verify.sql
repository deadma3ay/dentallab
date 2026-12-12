DO $$ BEGIN
    IF (SELECT count(*) FROM labs)<>1
        OR (SELECT id FROM labs) IS DISTINCT FROM '10000000-0000-4000-8000-000000000001'::uuid
        OR (SELECT count(*) FROM orders)<>2 OR (SELECT count(*) FROM clinics)<>1
        OR (SELECT count(*) FROM trial_import_batches)<>1 OR (SELECT count(*) FROM trial_archive_orders)<>2
        OR (SELECT count(*) FROM trial_document_files)<>1 OR (SELECT count(*) FROM trial_work_transfers)<>1
        OR (SELECT count(*) FROM trial_stock_imports)<>1 OR (SELECT count(*) FROM stock_opening_materials)<>1
        OR (SELECT count(*) FROM clinic_openings)<>1 OR (SELECT count(*) FROM clinic_opening_lines)<>2
        OR (SELECT count(*) FROM clinic_opening_allocations)<>1 OR (SELECT count(*) FROM clinic_advances)<>1
        OR (SELECT count(*) FROM piecework_credits)<>1 OR (SELECT count(*) FROM piecework_rates)<>1
        OR (SELECT count(*) FROM piecework_decisions)<>1 OR (SELECT count(*) FROM piecework_sheets)<>1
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
        OR (SELECT count(*) FROM cad_versions)<>1 OR (SELECT count(*) FROM warranty_photos)<>1
        OR (SELECT count(*) FROM chat_photos)<>1 OR (SELECT sum(cost) FROM stock_movement_lots) IS DISTINCT FROM 2050
        OR (SELECT count(*) FROM support_tickets)<>1 OR (SELECT count(*) FROM support_photos)<>1
        OR (SELECT count(*) FROM support_messages)<>1 OR (SELECT count(*) FROM support_audit)<>1
        OR EXISTS(SELECT 1 FROM users WHERE email='external@example.test' OR login_user_id IS NOT NULL
            OR disabled_at IS NULL OR password_hash<>'disabled-isolated-recovery')
        OR EXISTS(SELECT 1 FROM support_messages m JOIN users u ON u.id=m.author_id
            WHERE u.email NOT LIKE '%@recovery.invalid')
        OR (SELECT body FROM support_messages) IS DISTINCT FROM 'Synthetic external operator reply'
        OR (SELECT count(*) FROM lab_subscriptions)<>1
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
