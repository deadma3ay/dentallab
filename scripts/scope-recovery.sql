SELECT set_config('dental.restore_lab', :'lab', true);

-- This transaction runs before post-data constraints and triggers in a disposable database.
DO $$
DECLARE
    lab uuid := current_setting('dental.restore_lab')::uuid;
    relation record;
    external_author uuid;
BEGIN
    IF NOT EXISTS (SELECT 1 FROM labs WHERE id=lab) THEN
        RAISE EXCEPTION 'Requested lab was not found in the backup';
    END IF;

    DELETE FROM support_photos p WHERE NOT EXISTS (
        SELECT 1 FROM support_messages m JOIN support_tickets t ON t.id=m.ticket_id
        WHERE m.id=p.message_id AND t.lab_id=lab
    );
    DELETE FROM support_messages m WHERE NOT EXISTS (
        SELECT 1 FROM support_tickets t WHERE t.id=m.ticket_id AND t.lab_id=lab
    );
    DELETE FROM support_audit a WHERE NOT EXISTS (
        SELECT 1 FROM support_tickets t WHERE t.id=a.ticket_id AND t.lab_id=lab
    );
    DELETE FROM requests;
    DELETE FROM access_limits;
    DELETE FROM pickup_bot_codes;
    DELETE FROM pickup_bot_links;
    DELETE FROM pickup_bot_updates;
    DELETE FROM invitations;
    DELETE FROM clinic_workspace_invitations;
    DELETE FROM support_operators;

    FOR relation IN SELECT c.table_name, bool_or(c.column_name='lab_id') AS scoped
        FROM information_schema.columns c
        JOIN information_schema.tables t ON t.table_schema=c.table_schema AND t.table_name=c.table_name
        WHERE c.table_schema='public' AND t.table_type='BASE TABLE' GROUP BY c.table_name
    LOOP
        IF relation.scoped THEN
            EXECUTE format('DELETE FROM public.%I WHERE lab_id IS DISTINCT FROM $1',relation.table_name) USING lab;
        ELSIF relation.table_name NOT IN ('labs','subscription_plan','support_audit','support_messages','support_photos',
            'requests','access_limits','pickup_bot_codes','pickup_bot_links','pickup_bot_updates','support_operators') THEN
            RAISE EXCEPTION 'No recovery scope rule for %',relation.table_name;
        END IF;
    END LOOP;
    DELETE FROM labs WHERE id<>lab;
    UPDATE users SET password_hash='disabled-isolated-recovery',login_user_id=NULL,
        disabled_at=COALESCE(disabled_at,now()),auth_revision=auth_revision+1;
    IF EXISTS (SELECT 1 FROM support_messages m WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.id=m.author_id))
        OR EXISTS (SELECT 1 FROM support_audit a WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.id=a.operator_id)) THEN
        INSERT INTO users(lab_id,name,email,password_hash,role,disabled_at)
            VALUES (lab,'Оператор Dental',gen_random_uuid()::text||'@recovery.invalid','disabled-isolated-recovery','owner',now())
            RETURNING id INTO external_author;
        UPDATE support_messages m SET author_id=external_author WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.id=m.author_id);
        UPDATE support_audit a SET operator_id=external_author WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.id=a.operator_id);
    END IF;
END $$;
