DO $$ BEGIN
    IF (SELECT count(*) FROM labs)<>1
        OR (SELECT id FROM labs) IS DISTINCT FROM '10000000-0000-4000-8000-000000000001'::uuid
        OR (SELECT count(*) FROM orders)<>2 OR (SELECT count(*) FROM clinics)<>1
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
