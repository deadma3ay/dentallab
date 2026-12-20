CREATE TABLE IF NOT EXISTS labs (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    name text NOT NULL,
    legal_name text NOT NULL DEFAULT '',
    inn text NOT NULL DEFAULT '',
    bank_details text NOT NULL DEFAULT '',
    created_at timestamptz NOT NULL DEFAULT now()
);
ALTER TABLE labs ADD COLUMN IF NOT EXISTS time_zone text NOT NULL DEFAULT 'Asia/Yekaterinburg';
ALTER TABLE labs ADD COLUMN IF NOT EXISTS zone_revision integer NOT NULL DEFAULT 0;
CREATE OR REPLACE FUNCTION dental_zone(tenant uuid) RETURNS text
LANGUAGE sql STABLE STRICT AS $$
    SELECT time_zone FROM labs WHERE id=tenant
$$;
CREATE TABLE IF NOT EXISTS clinics (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL REFERENCES labs(id),
    name text NOT NULL,
    legal_name text NOT NULL DEFAULT '',
    inn text NOT NULL DEFAULT '',
    address text NOT NULL DEFAULT '',
    contact text NOT NULL DEFAULT '',
    UNIQUE (lab_id, id)
);
CREATE TABLE IF NOT EXISTS subscription_plan (
    singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton),
    price bigint CHECK (price BETWEEN 1 AND 1000000000),
    trial_days int NOT NULL DEFAULT 14 CHECK (trial_days BETWEEN 1 AND 180),
    billing_days int NOT NULL DEFAULT 30 CHECK (billing_days BETWEEN 1 AND 366),
    grace_days int NOT NULL DEFAULT 7 CHECK (grace_days BETWEEN 0 AND 30)
);
INSERT INTO subscription_plan(singleton) VALUES (true) ON CONFLICT DO NOTHING;
CREATE TABLE IF NOT EXISTS lab_subscriptions (
    lab_id uuid PRIMARY KEY REFERENCES labs(id),
    trial_until timestamptz NOT NULL,
    paid_until timestamptz,
    grace_until timestamptz,
    renewal_stopped_at timestamptz
);
CREATE OR REPLACE FUNCTION dental_subscription_state(p_lab uuid) RETURNS text
LANGUAGE sql STABLE AS $$
    SELECT COALESCE((SELECT CASE
        WHEN paid_until>now() THEN 'active'
        WHEN grace_until>now() THEN 'grace'
        WHEN paid_until IS NULL AND trial_until>now() THEN 'trial'
        ELSE 'expired' END FROM lab_subscriptions WHERE lab_id=p_lab),'pilot');
$$;
CREATE OR REPLACE FUNCTION dental_initialize_trial() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    INSERT INTO lab_subscriptions(lab_id,trial_until)
        SELECT NEW.id,NEW.created_at+make_interval(days=>trial_days) FROM subscription_plan;
    RETURN NEW;
END;
$$;
DROP TRIGGER IF EXISTS dental_initialize_trial ON labs;
CREATE TRIGGER dental_initialize_trial AFTER INSERT ON labs FOR EACH ROW EXECUTE FUNCTION dental_initialize_trial();
CREATE TABLE IF NOT EXISTS users (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL REFERENCES labs(id),
    clinic_id uuid,
    name text NOT NULL,
    email text NOT NULL UNIQUE,
    password_hash text NOT NULL,
    role text NOT NULL CHECK (role IN ('owner', 'clinic')),
    CHECK ((role = 'clinic') = (clinic_id IS NOT NULL)),
    FOREIGN KEY (lab_id, clinic_id) REFERENCES clinics(lab_id, id)
);
CREATE TABLE IF NOT EXISTS subscription_events (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    lab_id uuid NOT NULL REFERENCES lab_subscriptions(lab_id),
    kind text NOT NULL CHECK (kind IN ('payment','renewal_failed','renewal_stopped')),
    reference text NOT NULL,
    amount bigint CHECK (amount BETWEEN 1 AND 1000000000),
    cycle_reference text,
    paid_until timestamptz,
    author_id uuid REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (lab_id,kind,reference),
    CHECK ((kind='payment')=(amount IS NOT NULL AND paid_until IS NOT NULL)),
    CHECK ((kind='renewal_failed')=(cycle_reference IS NOT NULL))
);
CREATE UNIQUE INDEX IF NOT EXISTS subscription_payment_reference ON subscription_events(reference) WHERE kind='payment';
CREATE INDEX IF NOT EXISTS subscription_events_history ON subscription_events(lab_id,id DESC);
CREATE TABLE IF NOT EXISTS invitations (
    token_hash text PRIMARY KEY,
    lab_id uuid REFERENCES labs(id),
    clinic_id uuid,
    expires_at timestamptz NOT NULL DEFAULT now() + interval '1 day',
    used_at timestamptz,
    CHECK ((lab_id IS NULL) = (clinic_id IS NULL)),
    FOREIGN KEY (lab_id, clinic_id) REFERENCES clinics(lab_id, id)
);
ALTER TABLE users ADD COLUMN IF NOT EXISTS login_user_id uuid REFERENCES users(id);
CREATE UNIQUE INDEX IF NOT EXISTS users_clinic_workspace ON users(login_user_id,lab_id,clinic_id) WHERE login_user_id IS NOT NULL;
CREATE UNIQUE INDEX IF NOT EXISTS users_staff_profile ON users(login_user_id,lab_id,role)
    WHERE login_user_id IS NOT NULL AND clinic_id IS NULL;
CREATE TABLE IF NOT EXISTS clinic_workspace_invitations (
    token_hash text PRIMARY KEY,
    lab_id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    recipient_email text NOT NULL,
    created_by uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    expires_at timestamptz NOT NULL DEFAULT now() + interval '1 day',
    used_at timestamptz,
    used_by uuid REFERENCES users(id),
    revoked_at timestamptz,
    FOREIGN KEY (lab_id,clinic_id) REFERENCES clinics(lab_id,id)
);
CREATE INDEX IF NOT EXISTS clinic_workspace_invites_scope ON clinic_workspace_invitations(lab_id,clinic_id,created_at);
CREATE TABLE IF NOT EXISTS lab_export_audit (
    id bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    lab_id uuid NOT NULL REFERENCES labs(id),
    author_id uuid NOT NULL REFERENCES users(id),
    bytes bigint NOT NULL CHECK (bytes>0),
    summary jsonb NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE IF NOT EXISTS orders (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL REFERENCES labs(id),
    clinic_id uuid NOT NULL,
    number integer NOT NULL,
    title text NOT NULL,
    due_on date NOT NULL,
    doctor text NOT NULL DEFAULT '',
    case_code text NOT NULL DEFAULT '',
    source text NOT NULL CHECK (source IN ('digital','physical')),
    priority text NOT NULL CHECK (priority IN ('normal','urgent')),
    status text NOT NULL DEFAULT 'new' CHECK (status IN
        ('new','waiting','accepted','modeling','production','quality','ready','transferred','delivered','closed','canceled')),
    total bigint NOT NULL CHECK (total BETWEEN 0 AND 10000000000),
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (lab_id, clinic_id) REFERENCES clinics(lab_id, id),
    UNIQUE (lab_id, id),
    UNIQUE (lab_id, number)
);
CREATE INDEX IF NOT EXISTS orders_clinic ON orders(lab_id, clinic_id, number DESC);
CREATE INDEX IF NOT EXISTS orders_due ON orders(lab_id, status, due_on);
CREATE TABLE IF NOT EXISTS deleted_order_numbers (
    lab_id uuid NOT NULL REFERENCES labs(id),
    number integer NOT NULL,
    deleted_by uuid NOT NULL REFERENCES users(id),
    deleted_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lab_id, number)
);
CREATE TABLE IF NOT EXISTS order_items (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    name text NOT NULL,
    teeth text NOT NULL,
    material text NOT NULL,
    shade text NOT NULL,
    quantity int NOT NULL CHECK (quantity BETWEEN 1 AND 100),
    unit_price bigint NOT NULL CHECK (unit_price BETWEEN 0 AND 1000000000),
    FOREIGN KEY (lab_id, order_id) REFERENCES orders(lab_id, id)
);
CREATE TABLE IF NOT EXISTS order_events (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    status text NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (lab_id, order_id) REFERENCES orders(lab_id, id)
);
CREATE INDEX IF NOT EXISTS journal_order_closed ON order_events(lab_id,order_id,created_at DESC) WHERE status='closed';
ALTER TABLE order_events ADD COLUMN IF NOT EXISTS cancellation_reason text;
-- Edits are not status transitions. Keep their history internal to the laboratory.
CREATE TABLE IF NOT EXISTS order_edit_events (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    reason text NOT NULL CHECK (length(reason) BETWEEN 1 AND 300),
    changes jsonb NOT NULL CHECK (jsonb_typeof(changes)='array' AND jsonb_array_length(changes)>0),
    FOREIGN KEY (lab_id,order_id) REFERENCES orders(lab_id,id)
);
CREATE INDEX IF NOT EXISTS order_edits_by_order ON order_edit_events(lab_id,order_id,id DESC);
CREATE TABLE IF NOT EXISTS messages (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    body text NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (lab_id, order_id) REFERENCES orders(lab_id, id)
);
CREATE INDEX IF NOT EXISTS messages_order_latest ON messages(lab_id,order_id,id DESC);
-- Deliberately separate from client-facing messages and their attachments.
CREATE TABLE IF NOT EXISTS order_lab_notes (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    body text NOT NULL CHECK (char_length(btrim(body)) BETWEEN 1 AND 3000),
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (lab_id,order_id) REFERENCES orders(lab_id,id)
);
CREATE INDEX IF NOT EXISTS order_lab_notes_latest ON order_lab_notes(lab_id,order_id,id DESC);
CREATE TABLE IF NOT EXISTS operations (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    name text NOT NULL,
    minutes integer NOT NULL CHECK (minutes BETWEEN 1 AND 1440),
    rate bigint NOT NULL CHECK (rate BETWEEN 0 AND 1000000000),
    included boolean NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    FOREIGN KEY (lab_id, order_id) REFERENCES orders(lab_id, id)
);
CREATE TABLE IF NOT EXISTS documents (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    kind text NOT NULL CHECK (kind IN ('invoice','act','detail','work_order')),
    number int NOT NULL,
    snapshot jsonb NOT NULL,
    total bigint NOT NULL CHECK (total >= 0),
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (lab_id, id),
    UNIQUE (lab_id, order_id, kind),
    UNIQUE (lab_id, kind, number),
    FOREIGN KEY (lab_id, order_id) REFERENCES orders(lab_id, id)
);
ALTER TABLE documents DROP CONSTRAINT IF EXISTS documents_kind_check;
ALTER TABLE documents ADD CONSTRAINT documents_kind_check CHECK (kind IN ('invoice','act','detail','work_order'));
CREATE TABLE IF NOT EXISTS payments (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    lab_id uuid NOT NULL,
    document_id uuid NOT NULL,
    amount bigint NOT NULL CHECK (amount > 0),
    reference text NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (lab_id, document_id, reference),
    FOREIGN KEY (lab_id, document_id) REFERENCES documents(lab_id, id)
);
-- New receipts can precede their invoice. Old payments retain their document.
ALTER TABLE payments ADD COLUMN IF NOT EXISTS order_id uuid;
ALTER TABLE payments ADD COLUMN IF NOT EXISTS received_on date;
-- BEGIN office_payment_details
ALTER TABLE payments ADD COLUMN IF NOT EXISTS office_method text,
    ADD COLUMN IF NOT EXISTS office_note text;
-- END office_payment_details
DO $$ BEGIN
    IF NOT EXISTS(SELECT 1 FROM pg_constraint WHERE conrelid='payments'::regclass AND conname='payment_basis') THEN
        ALTER TABLE payments ADD CONSTRAINT payment_order FOREIGN KEY (lab_id,order_id) REFERENCES orders(lab_id,id);
        ALTER TABLE payments ADD CONSTRAINT payment_basis CHECK (document_id IS NOT NULL OR (order_id IS NOT NULL AND received_on IS NOT NULL));
        ALTER TABLE payments ALTER COLUMN document_id DROP NOT NULL;
    END IF;
END $$;
CREATE UNIQUE INDEX IF NOT EXISTS payment_order_reference ON payments(lab_id,order_id,reference) WHERE order_id IS NOT NULL;
CREATE TABLE IF NOT EXISTS payment_refunds (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    lab_id uuid NOT NULL,
    document_id uuid NOT NULL,
    amount bigint NOT NULL CHECK (amount BETWEEN 1 AND 10000000000),
    reference text NOT NULL,
    reason text NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (lab_id, document_id, reference),
    FOREIGN KEY (lab_id, document_id) REFERENCES documents(lab_id, id)
);
CREATE TABLE IF NOT EXISTS payment_transfers (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    lab_id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    source_id uuid NOT NULL,
    target_id uuid NOT NULL,
    amount bigint NOT NULL CHECK (amount BETWEEN 1 AND 10000000000),
    reason text NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    CHECK (source_id<>target_id),
    FOREIGN KEY (lab_id,clinic_id) REFERENCES clinics(lab_id,id),
    FOREIGN KEY (lab_id,source_id) REFERENCES documents(lab_id,id),
    FOREIGN KEY (lab_id,target_id) REFERENCES documents(lab_id,id)
);
CREATE INDEX IF NOT EXISTS payment_transfers_source ON payment_transfers(lab_id,source_id);
CREATE INDEX IF NOT EXISTS payment_transfers_target ON payment_transfers(lab_id,target_id);
-- The original transfer cannot change. A reversal must swap exactly the same two invoices and amount.
CREATE UNIQUE INDEX IF NOT EXISTS payment_transfer_original ON payment_transfers(lab_id,clinic_id,id,source_id,target_id,amount);
DO $$ BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid='payment_transfers'::regclass
            AND attname='reversal_of' AND NOT attisdropped) THEN
        ALTER TABLE payment_transfers ADD COLUMN reversal_of bigint UNIQUE;
        ALTER TABLE payment_transfers ADD FOREIGN KEY (lab_id,clinic_id,reversal_of,target_id,source_id,amount)
            REFERENCES payment_transfers(lab_id,clinic_id,id,source_id,target_id,amount);
    END IF;
END $$;
CREATE TABLE IF NOT EXISTS clinic_advances (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    amount bigint NOT NULL CHECK (amount BETWEEN 1 AND 1000000000),
    reference text NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (lab_id,clinic_id,id),
    UNIQUE (lab_id,clinic_id,reference),
    FOREIGN KEY (lab_id,clinic_id) REFERENCES clinics(lab_id,id)
);
CREATE TABLE IF NOT EXISTS clinic_advance_moves (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    lab_id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    advance_id uuid NOT NULL,
    invoice_id uuid,
    kind text NOT NULL CHECK (kind IN ('allocate','release','refund')),
    amount bigint NOT NULL CHECK (amount BETWEEN 1 AND 1000000000),
    reference text,
    reason text NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    CHECK ((kind='refund' AND invoice_id IS NULL AND reference IS NOT NULL)
        OR (kind IN ('allocate','release') AND invoice_id IS NOT NULL AND reference IS NULL)),
    FOREIGN KEY (lab_id,clinic_id,advance_id) REFERENCES clinic_advances(lab_id,clinic_id,id),
    FOREIGN KEY (lab_id,invoice_id) REFERENCES documents(lab_id,id)
);
CREATE INDEX IF NOT EXISTS clinic_advance_moves_advance ON clinic_advance_moves(lab_id,clinic_id,advance_id);
CREATE INDEX IF NOT EXISTS clinic_advance_moves_invoice ON clinic_advance_moves(lab_id,invoice_id);
CREATE UNIQUE INDEX IF NOT EXISTS clinic_advance_refund_reference ON clinic_advance_moves(lab_id,clinic_id,reference) WHERE kind='refund';
CREATE TABLE IF NOT EXISTS requests (
    user_id uuid NOT NULL REFERENCES users(id),
    key uuid NOT NULL,
    digest text NOT NULL,
    result jsonb NOT NULL,
    PRIMARY KEY (user_id, key)
);
CREATE TABLE IF NOT EXISTS access_limits (
    bucket text PRIMARY KEY,
    start_time timestamptz NOT NULL DEFAULT now(),
    attempts integer NOT NULL
);
CREATE TABLE IF NOT EXISTS logistics_requests (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL REFERENCES labs(id),
    clinic_id uuid NOT NULL,
    order_id uuid,
    kind text NOT NULL CHECK (kind IN ('pickup','delivery','return')),
    address text NOT NULL,
    contact text NOT NULL,
    visit_date date NOT NULL,
    window_from time NOT NULL,
    window_to time NOT NULL,
    comment text NOT NULL,
    courier text NOT NULL DEFAULT '',
    status text NOT NULL DEFAULT 'new' CHECK (status IN
        ('new','scheduled','on_way','picked_up','completed','failed','canceled')),
    created_at timestamptz NOT NULL DEFAULT now(),
    CHECK (window_to > window_from),
    UNIQUE (lab_id, id),
    FOREIGN KEY (lab_id, clinic_id) REFERENCES clinics(lab_id, id),
    FOREIGN KEY (lab_id, order_id) REFERENCES orders(lab_id, id)
);
CREATE INDEX IF NOT EXISTS logistics_visit ON logistics_requests(lab_id, visit_date, window_from);
CREATE TABLE IF NOT EXISTS logistics_shipments (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    request_id uuid NOT NULL,
    number integer NOT NULL CHECK (number BETWEEN 1 AND 20),
    contents text NOT NULL CHECK (length(contents) BETWEEN 1 AND 240),
    state text NOT NULL CHECK (state IN ('origin','courier','received','unknown')),
    holder_id uuid REFERENCES users(id),
    holder_name text NOT NULL DEFAULT '',
    UNIQUE (lab_id,request_id,number),
    UNIQUE (lab_id,request_id,id),
    FOREIGN KEY (lab_id,request_id) REFERENCES logistics_requests(lab_id,id)
);
CREATE TABLE IF NOT EXISTS logistics_shipment_events (
    id bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    lab_id uuid NOT NULL,
    request_id uuid NOT NULL,
    shipment_id uuid NOT NULL,
    action text NOT NULL CHECK (action IN ('dispatch','collect','deliver','accept','return_to_lab')),
    from_state text NOT NULL,
    to_state text NOT NULL,
    holder_name text NOT NULL DEFAULT '',
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (lab_id,request_id,shipment_id) REFERENCES logistics_shipments(lab_id,request_id,id)
);
CREATE INDEX IF NOT EXISTS logistics_shipment_events_request ON logistics_shipment_events(lab_id,request_id,id DESC);
ALTER TABLE logistics_shipments ADD COLUMN IF NOT EXISTS custody_revision integer NOT NULL DEFAULT 0;
CREATE TABLE IF NOT EXISTS shipment_incidents (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    request_id uuid NOT NULL,
    shipment_id uuid NOT NULL,
    custody_revision integer NOT NULL,
    kind text NOT NULL CHECK (kind IN ('lost','damaged')),
    reason text NOT NULL CHECK (length(trim(reason)) BETWEEN 1 AND 500),
    holder_id uuid REFERENCES users(id),
    holder_name text NOT NULL,
    reported_by uuid NOT NULL REFERENCES users(id),
    reported_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    closed_by uuid REFERENCES users(id),
    closed_at timestamptz,
    decision text CHECK (decision IN ('resume','return')),
    resolution text CHECK (length(trim(resolution)) BETWEEN 1 AND 500),
    FOREIGN KEY (lab_id,request_id,shipment_id) REFERENCES logistics_shipments(lab_id,request_id,id),
    UNIQUE (lab_id,request_id,shipment_id,custody_revision),
    CHECK (num_nonnulls(closed_by,closed_at,decision,resolution) IN (0,4))
);
CREATE UNIQUE INDEX IF NOT EXISTS shipment_incident_open ON shipment_incidents(lab_id,request_id,shipment_id)
    WHERE closed_at IS NULL;
CREATE TABLE IF NOT EXISTS logistics_events (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    lab_id uuid NOT NULL,
    request_id uuid NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    status text NOT NULL,
    note text NOT NULL DEFAULT '',
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (lab_id, request_id) REFERENCES logistics_requests(lab_id, id)
);
CREATE TABLE IF NOT EXISTS materials (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL REFERENCES labs(id),
    sku text NOT NULL,
    name text NOT NULL,
    unit text NOT NULL,
    minimum bigint NOT NULL CHECK (minimum >= 0),
    target bigint NOT NULL CHECK (target >= minimum),
    stock bigint NOT NULL DEFAULT 0 CHECK (stock >= 0),
    reserved bigint NOT NULL DEFAULT 0 CHECK (reserved >= 0 AND reserved <= stock),
    UNIQUE (lab_id, id),
    UNIQUE (lab_id, sku)
);
CREATE TABLE IF NOT EXISTS stock_reservations (
    lab_id uuid NOT NULL,
    material_id uuid NOT NULL,
    order_id uuid NOT NULL,
    quantity bigint NOT NULL CHECK (quantity >= 0),
    PRIMARY KEY (lab_id, material_id, order_id),
    FOREIGN KEY (lab_id, material_id) REFERENCES materials(lab_id, id),
    FOREIGN KEY (lab_id, order_id) REFERENCES orders(lab_id, id)
);
CREATE TABLE IF NOT EXISTS stock_movements (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    lab_id uuid NOT NULL,
    material_id uuid NOT NULL,
    order_id uuid,
    author_id uuid NOT NULL REFERENCES users(id),
    kind text NOT NULL CHECK (kind IN ('receipt','reserve','consume','release','purchase')),
    quantity bigint NOT NULL CHECK (quantity > 0),
    note text NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (lab_id, material_id) REFERENCES materials(lab_id, id),
    FOREIGN KEY (lab_id, order_id) REFERENCES orders(lab_id, id)
);
CREATE TABLE IF NOT EXISTS purchase_orders (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    material_id uuid NOT NULL,
    quantity bigint NOT NULL CHECK (quantity > 0),
    received bigint NOT NULL DEFAULT 0 CHECK (received BETWEEN 0 AND quantity),
    supplier text NOT NULL DEFAULT '',
    status text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','ordered','received','canceled')),
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (lab_id, material_id) REFERENCES materials(lab_id, id)
);
CREATE UNIQUE INDEX IF NOT EXISTS purchase_active_draft ON purchase_orders(lab_id,material_id) WHERE status='draft';
CREATE TABLE IF NOT EXISTS operation_timers (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    started_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    ended_at timestamptz,
    result text CHECK (result IN ('completed','canceled')),
    CHECK ((ended_at IS NULL) = (result IS NULL)),
    FOREIGN KEY (lab_id, order_id) REFERENCES orders(lab_id, id)
);
CREATE UNIQUE INDEX IF NOT EXISTS active_operation_timer ON operation_timers(lab_id,order_id) WHERE ended_at IS NULL;
ALTER TABLE operations ADD COLUMN IF NOT EXISTS timer_id uuid UNIQUE REFERENCES operation_timers(id);
CREATE TABLE IF NOT EXISTS catalog_items (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL REFERENCES labs(id),
    name text NOT NULL,
    sku text NOT NULL,
    unit text NOT NULL,
    material text NOT NULL DEFAULT '',
    price bigint NOT NULL CHECK (price BETWEEN 0 AND 1000000000),
    active boolean NOT NULL DEFAULT true,
    UNIQUE (lab_id, id),
    UNIQUE (lab_id, sku)
);
ALTER TABLE order_items ADD COLUMN IF NOT EXISTS catalog_item_id uuid REFERENCES catalog_items(id);
ALTER TABLE order_items ADD COLUMN IF NOT EXISTS sku text NOT NULL DEFAULT '';
ALTER TABLE order_items ADD COLUMN IF NOT EXISTS unit text NOT NULL DEFAULT 'шт.';
ALTER TABLE documents ADD COLUMN IF NOT EXISTS pay_due_on date;
ALTER TABLE clinics ADD COLUMN IF NOT EXISTS kpp text NOT NULL DEFAULT '';
ALTER TABLE clinics ADD COLUMN IF NOT EXISTS ogrn text NOT NULL DEFAULT '';
ALTER TABLE clinics ADD COLUMN IF NOT EXISTS bank_account text NOT NULL DEFAULT '';
ALTER TABLE clinics ADD COLUMN IF NOT EXISTS bik text NOT NULL DEFAULT '';
ALTER TABLE clinics ADD COLUMN IF NOT EXISTS bank_name text NOT NULL DEFAULT '';
ALTER TABLE clinics ADD COLUMN IF NOT EXISTS delivery_address text NOT NULL DEFAULT '';
ALTER TABLE clinics ADD COLUMN IF NOT EXISTS mailing_address text NOT NULL DEFAULT '';
ALTER TABLE clinics ADD COLUMN IF NOT EXISTS correspondent_account text NOT NULL DEFAULT '';
ALTER TABLE clinics ADD COLUMN IF NOT EXISTS phone text NOT NULL DEFAULT '';
ALTER TABLE clinics ADD COLUMN IF NOT EXISTS email text NOT NULL DEFAULT '';
ALTER TABLE clinics ADD COLUMN IF NOT EXISTS signer_position text NOT NULL DEFAULT '';
ALTER TABLE clinics ADD COLUMN IF NOT EXISTS signer_name text NOT NULL DEFAULT '';
ALTER TABLE clinics ADD COLUMN IF NOT EXISTS signer_authority text NOT NULL DEFAULT '';
ALTER TABLE labs ADD COLUMN IF NOT EXISTS address text NOT NULL DEFAULT '';
ALTER TABLE labs ADD COLUMN IF NOT EXISTS mailing_address text NOT NULL DEFAULT '';
ALTER TABLE labs ADD COLUMN IF NOT EXISTS delivery_address text NOT NULL DEFAULT '';
ALTER TABLE labs ADD COLUMN IF NOT EXISTS kpp text NOT NULL DEFAULT '';
ALTER TABLE labs ADD COLUMN IF NOT EXISTS ogrn text NOT NULL DEFAULT '';
ALTER TABLE labs ADD COLUMN IF NOT EXISTS bank_name text NOT NULL DEFAULT '';
ALTER TABLE labs ADD COLUMN IF NOT EXISTS bik text NOT NULL DEFAULT '';
ALTER TABLE labs ADD COLUMN IF NOT EXISTS bank_account text NOT NULL DEFAULT '';
ALTER TABLE labs ADD COLUMN IF NOT EXISTS correspondent_account text NOT NULL DEFAULT '';
ALTER TABLE labs ADD COLUMN IF NOT EXISTS phone text NOT NULL DEFAULT '';
ALTER TABLE labs ADD COLUMN IF NOT EXISTS email text NOT NULL DEFAULT '';
ALTER TABLE labs ADD COLUMN IF NOT EXISTS signer_position text NOT NULL DEFAULT '';
ALTER TABLE labs ADD COLUMN IF NOT EXISTS signer_name text NOT NULL DEFAULT '';
ALTER TABLE labs ADD COLUMN IF NOT EXISTS signer_authority text NOT NULL DEFAULT '';
CREATE TABLE IF NOT EXISTS suppliers (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL REFERENCES labs(id),
    name text NOT NULL,
    legal_name text NOT NULL,
    inn text NOT NULL,
    kpp text NOT NULL,
    ogrn text NOT NULL,
    address text NOT NULL,
    mailing_address text NOT NULL,
    delivery_address text NOT NULL,
    bank_name text NOT NULL,
    bik text NOT NULL,
    bank_account text NOT NULL,
    correspondent_account text NOT NULL,
    phone text NOT NULL,
    email text NOT NULL,
    signer_position text NOT NULL,
    signer_name text NOT NULL,
    signer_authority text NOT NULL,
    contact text NOT NULL,
    auto_email boolean NOT NULL DEFAULT false,
    auto_budget bigint NOT NULL DEFAULT 0 CHECK (auto_budget >= 0),
    UNIQUE (lab_id, id)
);
CREATE TABLE IF NOT EXISTS supplier_materials (
    lab_id uuid NOT NULL,
    material_id uuid NOT NULL,
    supplier_id uuid NOT NULL,
    supplier_sku text NOT NULL,
    unit_price bigint NOT NULL CHECK (unit_price BETWEEN 0 AND 1000000000),
    preferred boolean NOT NULL DEFAULT false,
    auto_limit bigint NOT NULL DEFAULT 0 CHECK (auto_limit >= 0),
    PRIMARY KEY (lab_id, material_id, supplier_id),
    FOREIGN KEY (lab_id, material_id) REFERENCES materials(lab_id, id),
    FOREIGN KEY (lab_id, supplier_id) REFERENCES suppliers(lab_id, id)
);
CREATE UNIQUE INDEX IF NOT EXISTS preferred_supplier ON supplier_materials(lab_id,material_id) WHERE preferred;
ALTER TABLE supplier_materials ADD COLUMN IF NOT EXISTS pack_quantity bigint CHECK (pack_quantity > 0);
CREATE TABLE IF NOT EXISTS stock_alerts (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    material_id uuid NOT NULL,
    opened_at timestamptz NOT NULL DEFAULT now(),
    resolved_at timestamptz,
    FOREIGN KEY (lab_id, material_id) REFERENCES materials(lab_id, id)
);
CREATE UNIQUE INDEX IF NOT EXISTS open_stock_alert ON stock_alerts(lab_id,material_id) WHERE resolved_at IS NULL;
INSERT INTO stock_alerts(lab_id,material_id) SELECT lab_id,id FROM materials WHERE stock-reserved<minimum
ON CONFLICT(lab_id,material_id) WHERE resolved_at IS NULL DO NOTHING;
CREATE TABLE IF NOT EXISTS purchase_batches (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    supplier_id uuid NOT NULL,
    number integer NOT NULL,
    supplier_name text NOT NULL,
    recipient text NOT NULL,
    amount bigint NOT NULL CHECK (amount >= 0),
    status text NOT NULL DEFAULT 'prepared' CHECK (status IN ('prepared','sent','invoiced','paid','partial','received','canceled')),
    automatic boolean NOT NULL DEFAULT false,
    invoice_number text NOT NULL DEFAULT '',
    invoice_date date,
    invoice_amount bigint CHECK (invoice_amount >= 0),
    invoice_source text NOT NULL DEFAULT '',
    paid_on date,
    payment_reference text NOT NULL DEFAULT '',
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (lab_id, id),
    UNIQUE (lab_id, number),
    FOREIGN KEY (lab_id, supplier_id) REFERENCES suppliers(lab_id, id)
);
ALTER TABLE purchase_batches ADD COLUMN IF NOT EXISTS party_snapshot jsonb;
ALTER TABLE purchase_batches ADD COLUMN IF NOT EXISTS expected_on date;
ALTER TABLE purchase_batches ADD COLUMN IF NOT EXISTS arrival_revision integer NOT NULL DEFAULT 0;
CREATE TABLE IF NOT EXISTS purchase_arrival_history (
    lab_id uuid NOT NULL,
    batch_id uuid NOT NULL,
    revision integer NOT NULL CHECK (revision > 0),
    expected_on date,
    note text NOT NULL,
    author_id uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lab_id,batch_id,revision),
    FOREIGN KEY (lab_id,batch_id) REFERENCES purchase_batches(lab_id,id),
    FOREIGN KEY (author_id) REFERENCES users(id)
);
ALTER TABLE purchase_batches DROP CONSTRAINT IF EXISTS purchase_batches_status_check;
ALTER TABLE purchase_batches ADD CONSTRAINT purchase_batches_status_check
    CHECK (status IN ('prepared','sent','invoiced','paid','partial','received','canceled','short_closed'));
CREATE TABLE IF NOT EXISTS supplier_invoice_files (
    lab_id uuid NOT NULL,
    batch_id uuid NOT NULL,
    original_name text NOT NULL CHECK (char_length(original_name) BETWEEN 1 AND 160),
    contents bytea NOT NULL CHECK (octet_length(contents) BETWEEN 1 AND 4194304),
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lab_id,batch_id),
    FOREIGN KEY (lab_id,batch_id) REFERENCES purchase_batches(lab_id,id)
);
ALTER TABLE materials ADD COLUMN IF NOT EXISTS block_expired boolean NOT NULL DEFAULT false;
CREATE UNIQUE INDEX IF NOT EXISTS stock_movement_scope ON stock_movements(lab_id,material_id,id);
CREATE TABLE IF NOT EXISTS stock_lots (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    lab_id uuid NOT NULL,
    material_id uuid NOT NULL,
    batch_id uuid,
    label text NOT NULL DEFAULT '',
    expires_on date,
    unit_cost bigint CHECK (unit_cost BETWEEN 0 AND 1000000000),
    quantity bigint NOT NULL CHECK (quantity>0),
    remaining bigint NOT NULL CHECK (remaining BETWEEN 0 AND quantity),
    received_at timestamptz NOT NULL DEFAULT now(),
    opening_balance boolean NOT NULL DEFAULT false,
    UNIQUE (lab_id,material_id,id),
    FOREIGN KEY (lab_id,material_id) REFERENCES materials(lab_id,id),
    FOREIGN KEY (lab_id,batch_id) REFERENCES purchase_batches(lab_id,id)
);
CREATE INDEX IF NOT EXISTS stock_lots_available ON stock_lots(lab_id,material_id,expires_on,received_at,id) WHERE remaining>0;
ALTER TABLE stock_lots ADD COLUMN IF NOT EXISTS quarantined boolean NOT NULL DEFAULT false;
ALTER TABLE stock_lots ADD COLUMN IF NOT EXISTS review_revision integer NOT NULL DEFAULT 0;
-- Set on the first return from production. Old lots keep the cumulative pricing rule.
ALTER TABLE stock_lots ADD COLUMN IF NOT EXISTS remaining_cost bigint CHECK (remaining_cost>=0);
CREATE TABLE IF NOT EXISTS stock_lot_reviews (
    lab_id uuid NOT NULL,
    material_id uuid NOT NULL,
    lot_id bigint NOT NULL,
    revision integer NOT NULL CHECK (revision>0),
    quarantined boolean NOT NULL,
    reason text NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lab_id,material_id,lot_id,revision),
    FOREIGN KEY (lab_id,material_id,lot_id) REFERENCES stock_lots(lab_id,material_id,id)
);
CREATE UNIQUE INDEX IF NOT EXISTS stock_lots_opening ON stock_lots(lab_id,material_id) WHERE opening_balance;
CREATE TABLE IF NOT EXISTS stock_movement_lots (
    lab_id uuid NOT NULL,
    material_id uuid NOT NULL,
    movement_id bigint NOT NULL,
    lot_id bigint NOT NULL,
    quantity bigint NOT NULL CHECK (quantity>0),
    cost bigint CHECK (cost>=0),
    PRIMARY KEY (movement_id,lot_id),
    FOREIGN KEY (lab_id,material_id,movement_id) REFERENCES stock_movements(lab_id,material_id,id),
    FOREIGN KEY (lab_id,material_id,lot_id) REFERENCES stock_lots(lab_id,material_id,id)
);
DO $$ BEGIN
    IF NOT EXISTS(SELECT 1 FROM pg_constraint WHERE conrelid='stock_movements'::regclass AND conname='stock_movement_types') THEN
        ALTER TABLE stock_movements DROP CONSTRAINT IF EXISTS stock_movements_kind_check;
        ALTER TABLE stock_movements ADD CONSTRAINT stock_movement_types
            CHECK (kind IN ('opening','receipt','reserve','consume','usage_return','release','purchase','count_in','count_out','waste','supplier_return','reversal_in','reversal_out'));
    END IF;
    IF EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='stock_movements'::regclass
            AND conname='stock_movement_types' AND pg_get_constraintdef(oid) NOT LIKE '%usage_return%') THEN
        ALTER TABLE stock_movements DROP CONSTRAINT stock_movement_types;
        ALTER TABLE stock_movements ADD CONSTRAINT stock_movement_types
            CHECK (kind IN ('opening','receipt','reserve','consume','usage_return','release','purchase','count_in','count_out','waste','supplier_return','reversal_in','reversal_out'));
    END IF;
END $$;
CREATE TABLE IF NOT EXISTS stock_lot_audits (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    lab_id uuid NOT NULL,
    material_id uuid NOT NULL,
    lot_id bigint NOT NULL,
    movement_id bigint,
    author_id uuid NOT NULL REFERENCES users(id),
    supplier_id uuid,
    kind text NOT NULL CHECK (kind IN ('count','waste','supplier_return','reverse')),
    before_quantity bigint NOT NULL CHECK (before_quantity>=0),
    after_quantity bigint NOT NULL CHECK (after_quantity>=0),
    reason text NOT NULL,
    reverses_id bigint UNIQUE,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (lab_id,material_id,lot_id,id),
    FOREIGN KEY (lab_id,material_id,lot_id) REFERENCES stock_lots(lab_id,material_id,id),
    FOREIGN KEY (lab_id,material_id,movement_id) REFERENCES stock_movements(lab_id,material_id,id),
    FOREIGN KEY (lab_id,supplier_id) REFERENCES suppliers(lab_id,id),
    FOREIGN KEY (lab_id,material_id,lot_id,reverses_id) REFERENCES stock_lot_audits(lab_id,material_id,lot_id,id)
);
CREATE INDEX IF NOT EXISTS stock_lot_audits_material ON stock_lot_audits(lab_id,material_id,id);
CREATE INDEX IF NOT EXISTS stock_movement_lots_history ON stock_movement_lots(lab_id,material_id,lot_id,movement_id);
CREATE INDEX IF NOT EXISTS stock_movements_order_consumption ON stock_movements(lab_id,order_id) WHERE kind='consume';
INSERT INTO stock_lots(lab_id,material_id,quantity,remaining,opening_balance)
SELECT m.lab_id,m.id,m.stock,m.stock,true FROM materials m WHERE m.stock>0
AND NOT EXISTS(SELECT 1 FROM stock_lots l WHERE l.lab_id=m.lab_id AND l.material_id=m.id)
ON CONFLICT DO NOTHING;
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS batch_id uuid REFERENCES purchase_batches(id);
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS item_snapshot jsonb;
CREATE INDEX IF NOT EXISTS purchase_lines_batch ON purchase_orders(lab_id,batch_id);
CREATE TABLE IF NOT EXISTS purchase_mail (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    batch_id uuid NOT NULL,
    recipient text NOT NULL,
    subject text NOT NULL,
    body text NOT NULL,
    state text NOT NULL DEFAULT 'queued' CHECK (state IN ('queued','sending','submitted','failed')),
    created_at timestamptz NOT NULL DEFAULT now(),
    handled_at timestamptz,
    UNIQUE (lab_id, batch_id),
    FOREIGN KEY (lab_id, batch_id) REFERENCES purchase_batches(lab_id, id)
);
ALTER TABLE purchase_mail ADD COLUMN IF NOT EXISTS attempt integer NOT NULL DEFAULT 1 CHECK (attempt>0);
ALTER TABLE purchase_mail ADD COLUMN IF NOT EXISTS claimed_at timestamptz;
ALTER TABLE purchase_mail ADD COLUMN IF NOT EXISTS last_error text NOT NULL DEFAULT '';
CREATE UNIQUE INDEX IF NOT EXISTS users_lab_identity ON users(lab_id,id);
CREATE TABLE IF NOT EXISTS purchase_mail_events (
    lab_id uuid NOT NULL,
    batch_id uuid NOT NULL,
    id bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    attempt integer NOT NULL CHECK (attempt>=0),
    kind text NOT NULL CHECK (kind IN ('queued','blocked','sending','submitted','failed','confirmed','not_sent','manual','canceled')),
    reason text NOT NULL DEFAULT '',
    actor_id uuid,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    FOREIGN KEY(lab_id,batch_id) REFERENCES purchase_batches(lab_id,id),
    FOREIGN KEY(lab_id,actor_id) REFERENCES users(lab_id,id)
);
CREATE INDEX IF NOT EXISTS purchase_mail_history ON purchase_mail_events(lab_id,batch_id,id DESC);
CREATE TABLE IF NOT EXISTS purchase_reply_reviews (
    lab_id uuid NOT NULL REFERENCES labs(id),
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    sender text NOT NULL,
    reason text NOT NULL CHECK (reason IN ('missing_ref','ambiguous','missing_pdf','address','pending','capacity')),
    digest text NOT NULL,
    original_name text,
    contents bytea CHECK (octet_length(contents)<=4194304),
    received_at timestamptz NOT NULL DEFAULT now(),
    resolved_by uuid,
    resolved_at timestamptz,
    batch_id uuid,
    note text NOT NULL DEFAULT '',
    UNIQUE(lab_id,digest),
    FOREIGN KEY(lab_id,batch_id) REFERENCES purchase_batches(lab_id,id),
    FOREIGN KEY(lab_id,resolved_by) REFERENCES users(lab_id,id),
    CHECK ((resolved_at IS NULL)=(resolved_by IS NULL)),
    CHECK (resolved_at IS NULL OR contents IS NULL)
);
CREATE INDEX IF NOT EXISTS purchase_reply_pending ON purchase_reply_reviews(lab_id,received_at DESC,id)
    WHERE resolved_at IS NULL;
CREATE TABLE IF NOT EXISTS purchase_invoice_inbox (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    batch_id uuid NOT NULL,
    sender text NOT NULL,
    original_name text NOT NULL,
    sha256 text NOT NULL CHECK (length(sha256)=64),
    contents bytea NOT NULL CHECK (octet_length(contents) BETWEEN 1 AND 4194304),
    received_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (lab_id,batch_id,sha256),
    FOREIGN KEY (lab_id,batch_id) REFERENCES purchase_batches(lab_id,id)
);
CREATE TABLE IF NOT EXISTS purchase_receipts (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    batch_id uuid NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    lines jsonb NOT NULL,
    note text NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (lab_id, batch_id) REFERENCES purchase_batches(lab_id, id)
);
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS invoice_unit_cost bigint CHECK (invoice_unit_cost BETWEEN 0 AND 1000000000);
ALTER TABLE purchase_batches ADD COLUMN IF NOT EXISTS invoice_extra bigint NOT NULL DEFAULT 0 CHECK (invoice_extra BETWEEN 0 AND 1000000000);
CREATE TABLE IF NOT EXISTS purchase_waybills (
    lab_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT gen_random_uuid(),
    author_id uuid NOT NULL REFERENCES users(id),
    supplier_id uuid,
    batch_id uuid,
    purchase_id uuid,
    number text NOT NULL CHECK (length(number) BETWEEN 1 AND 80),
    issued_on date NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lab_id,id),
    FOREIGN KEY (lab_id,supplier_id) REFERENCES suppliers(lab_id,id),
    FOREIGN KEY (lab_id,batch_id) REFERENCES purchase_batches(lab_id,id),
    FOREIGN KEY (purchase_id) REFERENCES purchase_orders(id),
    CHECK ((supplier_id IS NOT NULL AND batch_id IS NOT NULL AND purchase_id IS NULL)
        OR (supplier_id IS NULL AND batch_id IS NULL AND purchase_id IS NOT NULL))
);
-- A restore into a cluster using LC_CTYPE=C must preserve Cyrillic identifiers.
CREATE OR REPLACE FUNCTION dental_fold(text) RETURNS text
LANGUAGE sql IMMUTABLE STRICT PARALLEL SAFE AS $$
    SELECT lower(translate($1,
        'ABCDEFGHIJKLMNOPQRSTUVWXYZАБВГДЕЁЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯ',
        'abcdefghijklmnopqrstuvwxyzабвгдеёжзийклмнопрстуфхцчшщъыьэюя'))
$$;
CREATE UNIQUE INDEX IF NOT EXISTS waybill_supplier_folded ON purchase_waybills(lab_id,supplier_id,issued_on,dental_fold(ltrim(number,'№')))
    WHERE supplier_id IS NOT NULL;
CREATE UNIQUE INDEX IF NOT EXISTS waybill_purchase_folded ON purchase_waybills(lab_id,purchase_id,issued_on,dental_fold(ltrim(number,'№')))
    WHERE purchase_id IS NOT NULL;
-- Preserve the actual delivery for each split lot. A repeated supplier label
-- is not proof of which document a historical lot came from.
CREATE UNIQUE INDEX IF NOT EXISTS waybill_batch_identity ON purchase_waybills(lab_id,batch_id,id);
ALTER TABLE stock_lots ADD COLUMN IF NOT EXISTS waybill_id uuid;
DO $$ BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='stock_lots'::regclass AND conname='stock_lot_waybill') THEN
        ALTER TABLE stock_lots ADD CONSTRAINT stock_lot_waybill FOREIGN KEY (lab_id,batch_id,waybill_id)
            REFERENCES purchase_waybills(lab_id,batch_id,id);
    END IF;
END $$;
ALTER TABLE stock_lot_audits ADD COLUMN IF NOT EXISTS return_number text CHECK (
    return_number IS NULL OR (kind='supplier_return' AND length(return_number) BETWEEN 1 AND 80));
CREATE INDEX IF NOT EXISTS stock_supplier_returns ON stock_lot_audits(lab_id,lot_id,id) WHERE kind='supplier_return';
CREATE UNIQUE INDEX IF NOT EXISTS stock_lot_purchase_identity ON stock_lots(lab_id,batch_id,material_id,id);
CREATE TABLE IF NOT EXISTS purchase_return_settlements (
    lab_id uuid NOT NULL,
    batch_id uuid NOT NULL,
    material_id uuid NOT NULL,
    lot_id bigint NOT NULL,
    audit_id bigint NOT NULL,
    author_id uuid NOT NULL,
    method text NOT NULL CHECK (method IN ('refund','credit','no_compensation')),
    amount bigint NOT NULL CHECK (amount BETWEEN 0 AND 10000000000),
    settled_on date NOT NULL,
    reference text NOT NULL CHECK (length(reference) BETWEEN 1 AND 150),
    note text NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lab_id,audit_id),
    FOREIGN KEY (lab_id,author_id) REFERENCES users(lab_id,id),
    FOREIGN KEY (lab_id,batch_id,material_id,lot_id) REFERENCES stock_lots(lab_id,batch_id,material_id,id),
    FOREIGN KEY (lab_id,material_id,lot_id,audit_id) REFERENCES stock_lot_audits(lab_id,material_id,lot_id,id),
    CHECK ((method='no_compensation')=(amount=0))
);
CREATE INDEX IF NOT EXISTS purchase_return_batch ON purchase_return_settlements(lab_id,batch_id);
ALTER TABLE purchase_receipts ADD COLUMN IF NOT EXISTS waybill_id uuid;
ALTER TABLE purchase_receipts ADD COLUMN IF NOT EXISTS cost_review text NOT NULL DEFAULT '';
DO $$ BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='purchase_receipts'::regclass AND conname='receipt_waybill') THEN
        ALTER TABLE purchase_receipts ADD CONSTRAINT receipt_waybill FOREIGN KEY (lab_id,waybill_id)
            REFERENCES purchase_waybills(lab_id,id);
    END IF;
END $$;
CREATE TABLE IF NOT EXISTS purchase_short_settlements (
    lab_id uuid NOT NULL,
    batch_id uuid NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    method text NOT NULL CHECK (method IN ('refund','credit','no_compensation')),
    amount bigint NOT NULL CHECK (amount BETWEEN 0 AND 10000000000),
    settled_on date NOT NULL,
    reference text NOT NULL,
    note text NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lab_id, batch_id),
    FOREIGN KEY (lab_id, batch_id) REFERENCES purchase_batches(lab_id, id),
    CHECK ((method='no_compensation')=(amount=0))
);
ALTER TABLE documents ADD COLUMN IF NOT EXISTS issued_on date;
ALTER TABLE documents ADD COLUMN IF NOT EXISTS revision integer NOT NULL DEFAULT 1;
ALTER TABLE documents ADD COLUMN IF NOT EXISTS revised_at timestamptz;
CREATE TABLE IF NOT EXISTS document_revisions (
    lab_id uuid NOT NULL,
    document_id uuid NOT NULL,
    revision integer NOT NULL,
    snapshot jsonb NOT NULL,
    total bigint NOT NULL CHECK (total >= 0),
    issued_on date,
    pay_due_on date,
    valid_from timestamptz NOT NULL,
    archived_at timestamptz NOT NULL DEFAULT now(),
    replaced_by uuid NOT NULL REFERENCES users(id),
    PRIMARY KEY (lab_id, document_id, revision),
    FOREIGN KEY (lab_id, document_id) REFERENCES documents(lab_id, id)
);
ALTER TABLE users DROP CONSTRAINT IF EXISTS users_role_check;
ALTER TABLE users ADD CONSTRAINT users_role_check CHECK (role IN ('owner','clinic','technician','courier','accountant','storekeeper','purchaser','administrator','controller','dispatcher'));
ALTER TABLE users ADD COLUMN IF NOT EXISTS disabled_at timestamptz;
ALTER TABLE users ADD COLUMN IF NOT EXISTS auth_revision integer NOT NULL DEFAULT 0;
ALTER TABLE invitations ADD COLUMN IF NOT EXISTS technician boolean NOT NULL DEFAULT false;
ALTER TABLE invitations ADD COLUMN IF NOT EXISTS courier boolean NOT NULL DEFAULT false;
ALTER TABLE invitations ADD COLUMN IF NOT EXISTS accountant_email text;
ALTER TABLE invitations ADD COLUMN IF NOT EXISTS staff_email text;
ALTER TABLE invitations ADD COLUMN IF NOT EXISTS staff_role text;
ALTER TABLE invitations ADD COLUMN IF NOT EXISTS invitation_id uuid NOT NULL DEFAULT gen_random_uuid();
CREATE UNIQUE INDEX IF NOT EXISTS invitations_id ON invitations(invitation_id);
ALTER TABLE invitations DROP CONSTRAINT IF EXISTS invitations_check;
ALTER TABLE invitations DROP CONSTRAINT IF EXISTS invitations_scope_check;
ALTER TABLE invitations ADD CONSTRAINT invitations_scope_check CHECK (
    ((staff_email IS NULL)=(staff_role IS NULL)) AND
    (staff_role IS NULL OR staff_role IN ('accountant','storekeeper','purchaser','administrator','controller','dispatcher')) AND
    (
        ((technician::int+courier::int+(accountant_email IS NOT NULL)::int+(staff_role IS NOT NULL)::int)=1
            AND lab_id IS NOT NULL AND clinic_id IS NULL) OR
        (NOT technician AND NOT courier AND accountant_email IS NULL AND staff_role IS NULL AND ((lab_id IS NULL)=(clinic_id IS NULL)))
    )
);
ALTER TABLE catalog_items ADD COLUMN IF NOT EXISTS production_template jsonb NOT NULL DEFAULT '[]';
ALTER TABLE catalog_items ADD COLUMN IF NOT EXISTS production_revision integer NOT NULL DEFAULT 0;
ALTER TABLE catalog_items ADD COLUMN IF NOT EXISTS quality_checks jsonb NOT NULL DEFAULT '[]' CHECK(jsonb_typeof(quality_checks)='array');
ALTER TABLE order_items ADD COLUMN IF NOT EXISTS quality_checks jsonb NOT NULL DEFAULT '[]' CHECK(jsonb_typeof(quality_checks)='array');
ALTER TABLE orders ADD COLUMN IF NOT EXISTS planned_production boolean NOT NULL DEFAULT false;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS production_paused_at timestamptz;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS production_pause_total interval NOT NULL DEFAULT interval '0 seconds';
ALTER TABLE operation_timers ADD COLUMN IF NOT EXISTS order_pause_offset interval NOT NULL DEFAULT interval '0 seconds';
CREATE TABLE IF NOT EXISTS order_pause_events (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    action text NOT NULL CHECK (action IN ('paused','resumed','canceled')),
    reason text NOT NULL DEFAULT '',
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (lab_id,order_id) REFERENCES orders(lab_id,id)
);
CREATE INDEX IF NOT EXISTS order_pause_events_order ON order_pause_events(lab_id,order_id,id DESC);
ALTER TABLE orders ADD COLUMN IF NOT EXISTS digital_source_ref text NOT NULL DEFAULT '';
ALTER TABLE orders ADD COLUMN IF NOT EXISTS quality_checked_at timestamptz;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS quality_checked_by uuid REFERENCES users(id);
ALTER TABLE orders ADD COLUMN IF NOT EXISTS delivery_draft jsonb;
ALTER TABLE order_items ADD COLUMN IF NOT EXISTS quality_checked_at timestamptz;
ALTER TABLE order_items ADD COLUMN IF NOT EXISTS quality_checked_by uuid REFERENCES users(id);
ALTER TABLE logistics_requests ADD COLUMN IF NOT EXISTS position_delivery boolean;
ALTER TABLE logistics_requests ADD COLUMN IF NOT EXISTS strict_handoff boolean NOT NULL DEFAULT false;
ALTER TABLE logistics_requests ALTER COLUMN position_delivery SET DEFAULT false;
CREATE UNIQUE INDEX IF NOT EXISTS delivery_request_order_scope ON logistics_requests(lab_id,id,order_id);
CREATE UNIQUE INDEX IF NOT EXISTS delivery_item_order_scope ON order_items(lab_id,order_id,id);
CREATE TABLE IF NOT EXISTS delivery_items (
    lab_id uuid NOT NULL,
    request_id uuid NOT NULL,
    order_id uuid NOT NULL,
    item_id bigint NOT NULL,
    released_at timestamptz,
    PRIMARY KEY (lab_id,request_id,item_id),
    FOREIGN KEY (lab_id,request_id,order_id) REFERENCES logistics_requests(lab_id,id,order_id),
    FOREIGN KEY (lab_id,order_id,item_id) REFERENCES order_items(lab_id,order_id,id)
);
CREATE UNIQUE INDEX IF NOT EXISTS delivery_item_active ON delivery_items(lab_id,item_id) WHERE released_at IS NULL;
CREATE INDEX IF NOT EXISTS delivery_items_order ON delivery_items(lab_id,order_id,item_id) WHERE released_at IS NULL;
WITH legacy AS (
    UPDATE logistics_requests r SET position_delivery=true
    FROM orders o WHERE o.lab_id=r.lab_id AND o.id=r.order_id AND o.planned_production
        AND r.kind='delivery' AND r.position_delivery IS NULL AND r.status<>'canceled'
    RETURNING r.lab_id,r.id,r.order_id
)
INSERT INTO delivery_items(lab_id,request_id,order_id,item_id)
SELECT l.lab_id,l.id,l.order_id,i.id FROM legacy l JOIN order_items i ON i.lab_id=l.lab_id AND i.order_id=l.order_id
ON CONFLICT DO NOTHING;
UPDATE logistics_requests SET position_delivery=false WHERE position_delivery IS NULL;
ALTER TABLE logistics_requests ALTER COLUMN position_delivery SET NOT NULL;
CREATE TABLE IF NOT EXISTS production_calendars (
    lab_id uuid PRIMARY KEY REFERENCES labs(id) ON DELETE CASCADE,
    revision integer NOT NULL CHECK (revision>0),
    configuration jsonb NOT NULL,
    changed_by uuid NOT NULL REFERENCES users(id),
    changed_at timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE IF NOT EXISTS production_tasks (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    item_id bigint NOT NULL REFERENCES order_items(id),
    position integer NOT NULL,
    name text NOT NULL,
    assignee text NOT NULL DEFAULT '',
    planned_minutes integer NOT NULL CHECK (planned_minutes>0),
    material_id uuid,
    required_quantity bigint NOT NULL DEFAULT 0 CHECK (required_quantity>=0),
    reserved_quantity bigint NOT NULL DEFAULT 0 CHECK (reserved_quantity BETWEEN 0 AND required_quantity),
    actual_quantity bigint CHECK (actual_quantity>=0),
    started_at timestamptz,
    finished_at timestamptz,
    actual_minutes integer CHECK (actual_minutes>0),
    FOREIGN KEY (lab_id,order_id) REFERENCES orders(lab_id,id),
    FOREIGN KEY (lab_id,material_id) REFERENCES materials(lab_id,id),
    UNIQUE (lab_id,item_id,position)
);
CREATE INDEX IF NOT EXISTS production_tasks_material ON production_tasks(lab_id,material_id,order_id) WHERE finished_at IS NULL;
CREATE INDEX IF NOT EXISTS production_tasks_order ON production_tasks(lab_id,order_id);
ALTER TABLE production_tasks ADD COLUMN IF NOT EXISTS order_pause_offset interval NOT NULL DEFAULT interval '0 seconds';
ALTER TABLE production_tasks ADD COLUMN IF NOT EXISTS technician_id uuid REFERENCES users(id);
ALTER TABLE production_tasks ADD COLUMN IF NOT EXISTS agreed_due_on date;
ALTER TABLE production_tasks ADD COLUMN IF NOT EXISTS billing_unit text NOT NULL DEFAULT 'minute'
    CHECK (billing_unit IN ('minute','hour','piece','gram','ml','fixed'));
ALTER TABLE production_tasks ADD COLUMN IF NOT EXISTS billing_rate bigint NOT NULL DEFAULT 0
    CHECK (billing_rate BETWEEN 0 AND 1000000000);
ALTER TABLE production_tasks ADD COLUMN IF NOT EXISTS billing_included boolean NOT NULL DEFAULT true;
ALTER TABLE production_tasks ADD COLUMN IF NOT EXISTS labor_cost_hour bigint CHECK (labor_cost_hour BETWEEN 0 AND 1000000000);
ALTER TABLE production_tasks ADD COLUMN IF NOT EXISTS equipment_cost_hour bigint CHECK (equipment_cost_hour BETWEEN 0 AND 1000000000);
ALTER TABLE production_tasks ADD COLUMN IF NOT EXISTS material_cost_unit bigint CHECK (material_cost_unit>=0);
ALTER TABLE production_tasks ADD COLUMN IF NOT EXISTS material_revision integer NOT NULL DEFAULT 0 CHECK (material_revision>=0);
CREATE TABLE IF NOT EXISTS production_material_changes (
    id bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    task_id uuid NOT NULL REFERENCES production_tasks(id),
    revision integer NOT NULL CHECK (revision>0),
    before_change jsonb NOT NULL,
    after_change jsonb NOT NULL,
    reason text NOT NULL CHECK (length(reason) BETWEEN 1 AND 300),
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (lab_id,order_id) REFERENCES orders(lab_id,id),
    UNIQUE (task_id,revision)
);
CREATE INDEX IF NOT EXISTS production_material_changes_order ON production_material_changes(lab_id,order_id,id DESC);
CREATE TABLE IF NOT EXISTS order_cost_entries (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    category text NOT NULL CHECK (category IN ('labor','equipment','contractor','other')),
    name text NOT NULL CHECK (length(name) BETWEEN 1 AND 120),
    planned bigint CHECK (planned BETWEEN 0 AND 1000000000),
    actual bigint CHECK (actual BETWEEN 0 AND 1000000000),
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    voided_at timestamptz,
    voided_by uuid REFERENCES users(id),
    void_reason text,
    CHECK (planned IS NOT NULL OR actual IS NOT NULL),
    FOREIGN KEY (lab_id,order_id) REFERENCES orders(lab_id,id)
);
CREATE INDEX IF NOT EXISTS order_cost_entries_order ON order_cost_entries(lab_id,order_id,created_at,id);
ALTER TABLE operations ADD COLUMN IF NOT EXISTS billing_unit text NOT NULL DEFAULT 'minute'
    CHECK (billing_unit IN ('minute','hour','piece','gram','ml','fixed'));
ALTER TABLE operations ADD COLUMN IF NOT EXISTS billing_quantity bigint NOT NULL DEFAULT 0 CHECK (billing_quantity>=0);
ALTER TABLE operations ADD COLUMN IF NOT EXISTS billing_amount bigint CHECK (billing_amount BETWEEN 0 AND 10000000000);
CREATE UNIQUE INDEX IF NOT EXISTS production_tasks_scope ON production_tasks(lab_id,order_id,id);

-- Prices charged to a clinic and remuneration of staff have different owners,
-- units and effective dates. Neither is derived from a production cost estimate.
CREATE TABLE IF NOT EXISTS piecework_codes (
    lab_id uuid NOT NULL REFERENCES labs(id),
    id uuid NOT NULL DEFAULT gen_random_uuid(),
    code text NOT NULL,
    title text NOT NULL,
    basis text NOT NULL CHECK(basis IN ('item','link','set','order')),
    dispatch text NOT NULL CHECK(dispatch IN ('assign','scan')),
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY(lab_id,id),
    UNIQUE(lab_id,code)
);
ALTER TABLE production_tasks ADD COLUMN IF NOT EXISTS work_code_id uuid;
ALTER TABLE production_tasks ADD COLUMN IF NOT EXISTS batch_task_id uuid;
ALTER TABLE production_tasks ADD COLUMN IF NOT EXISTS assignment_revision integer NOT NULL DEFAULT 0;
CREATE TABLE IF NOT EXISTS production_assignment_history (
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    task_id uuid NOT NULL,
    revision integer NOT NULL CHECK (revision>0),
    technician_id uuid NOT NULL REFERENCES users(id),
    technician_name text NOT NULL,
    method text NOT NULL CHECK (method IN ('rule','review')),
    changed_by uuid NOT NULL REFERENCES users(id),
    changed_at timestamptz NOT NULL DEFAULT now(),
    reason text NOT NULL DEFAULT '',
    snapshot jsonb NOT NULL,
    PRIMARY KEY (lab_id,task_id,revision),
    FOREIGN KEY (lab_id,order_id,task_id) REFERENCES production_tasks(lab_id,order_id,id) ON DELETE CASCADE
);
DO $$ BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='production_tasks'::regclass AND conname='production_work_code') THEN
        ALTER TABLE production_tasks ADD CONSTRAINT production_work_code FOREIGN KEY(lab_id,work_code_id)
            REFERENCES piecework_codes(lab_id,id);
        ALTER TABLE production_tasks ADD CONSTRAINT production_batch_task FOREIGN KEY(lab_id,order_id,batch_task_id)
            REFERENCES production_tasks(lab_id,order_id,id);
    END IF;
END $$;
CREATE TABLE IF NOT EXISTS piecework_rates (
    lab_id uuid NOT NULL,
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    work_code_id uuid NOT NULL,
    technician_id uuid NOT NULL REFERENCES users(id),
    category text NOT NULL,
    allowed boolean NOT NULL,
    amount bigint NOT NULL CHECK(amount BETWEEN 0 AND 1000000000),
    valid_from date NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY(lab_id,work_code_id) REFERENCES piecework_codes(lab_id,id),
    UNIQUE(lab_id,technician_id,id)
);
CREATE INDEX IF NOT EXISTS piecework_active_rates ON piecework_rates(lab_id,work_code_id,technician_id,valid_from DESC,id DESC);
CREATE TABLE IF NOT EXISTS piecework_sheets (
    lab_id uuid NOT NULL REFERENCES labs(id),
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    technician_id uuid NOT NULL REFERENCES users(id),
    month_start date NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    paid_at timestamptz,
    paid_amount bigint,
    paid_by uuid REFERENCES users(id),
    reference text,
    UNIQUE(lab_id,technician_id,id),
    UNIQUE(lab_id,reference),
    CHECK((paid_at IS NULL)=(paid_by IS NULL) AND (paid_at IS NULL)=(reference IS NULL)
        AND (paid_at IS NULL)=(paid_amount IS NULL))
);
CREATE UNIQUE INDEX IF NOT EXISTS piecework_open_sheet ON piecework_sheets(lab_id,technician_id,month_start) WHERE paid_at IS NULL;
CREATE TABLE IF NOT EXISTS piecework_decisions (
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    task_id uuid NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    accepted boolean NOT NULL,
    reason text NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY(lab_id,task_id),
    FOREIGN KEY(lab_id,order_id,task_id) REFERENCES production_tasks(lab_id,order_id,id)
);
CREATE TABLE IF NOT EXISTS piecework_credits (
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    task_id uuid NOT NULL,
    technician_id uuid NOT NULL REFERENCES users(id),
    rate_id bigint NOT NULL,
    units integer NOT NULL CHECK(units>0),
    share_bp integer NOT NULL CHECK(share_bp BETWEEN 1 AND 10000),
    amount bigint NOT NULL CHECK(amount>=0),
    completed_at timestamptz NOT NULL,
    recorded_by uuid NOT NULL REFERENCES users(id),
    review_required boolean NOT NULL,
    closed_at timestamptz,
    sheet_id bigint,
    included_at timestamptz,
    PRIMARY KEY(lab_id,task_id,technician_id),
    FOREIGN KEY(lab_id,order_id,task_id) REFERENCES production_tasks(lab_id,order_id,id),
    FOREIGN KEY(lab_id,technician_id,rate_id) REFERENCES piecework_rates(lab_id,technician_id,id),
    FOREIGN KEY(lab_id,technician_id,sheet_id) REFERENCES piecework_sheets(lab_id,technician_id,id),
    CHECK((sheet_id IS NULL)=(included_at IS NULL) AND (sheet_id IS NULL OR closed_at IS NOT NULL))
);
CREATE INDEX IF NOT EXISTS piecework_tech_completion ON piecework_credits(lab_id,technician_id,completed_at);
CREATE INDEX IF NOT EXISTS piecework_by_order ON piecework_credits(lab_id,order_id);
ALTER TABLE production_tasks ADD COLUMN IF NOT EXISTS rework_of uuid;
ALTER TABLE production_tasks ADD COLUMN IF NOT EXISTS rework_reason text NOT NULL DEFAULT '';
DO $$ BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='production_tasks'::regclass AND conname='rework_original_task') THEN
        ALTER TABLE production_tasks ADD CONSTRAINT rework_original_task FOREIGN KEY(lab_id,order_id,rework_of)
            REFERENCES production_tasks(lab_id,order_id,id);
    END IF;
END $$;
CREATE TABLE IF NOT EXISTS production_quality_events (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    item_id bigint NOT NULL REFERENCES order_items(id),
    checked_task uuid NOT NULL,
    repeat_task uuid,
    reason text NOT NULL DEFAULT '',
    prior_check timestamptz,
    prior_checker uuid REFERENCES users(id),
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY(lab_id,order_id,checked_task) REFERENCES production_tasks(lab_id,order_id,id),
    FOREIGN KEY(lab_id,order_id,repeat_task) REFERENCES production_tasks(lab_id,order_id,id),
    CHECK ((repeat_task IS NULL AND reason='') OR (repeat_task IS NOT NULL AND reason<>''))
);
CREATE INDEX IF NOT EXISTS quality_events_scope ON production_quality_events(lab_id,order_id,item_id,id);
ALTER TABLE production_quality_events ADD COLUMN IF NOT EXISTS source_snapshot jsonb;
ALTER TABLE stock_movements ADD COLUMN IF NOT EXISTS production_task_id uuid;
DO $$ BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='stock_movements'::regclass AND conname='stock_production_task') THEN
        ALTER TABLE stock_movements ADD CONSTRAINT stock_production_task FOREIGN KEY(lab_id,order_id,production_task_id)
            REFERENCES production_tasks(lab_id,order_id,id);
    END IF;
END $$;
CREATE INDEX IF NOT EXISTS production_stock_order ON stock_movements(lab_id,order_id,production_task_id)
    WHERE production_task_id IS NOT NULL;
CREATE TABLE IF NOT EXISTS production_usage_corrections (
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    task_id uuid NOT NULL,
    material_id uuid NOT NULL,
    revision integer NOT NULL CHECK (revision>0),
    before_usage jsonb NOT NULL,
    after_usage jsonb NOT NULL,
    returned bigint,
    consumed bigint,
    author_id uuid NOT NULL REFERENCES users(id),
    reason text NOT NULL CHECK (btrim(reason)<>''),
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lab_id,order_id,task_id,revision),
    FOREIGN KEY (lab_id,order_id,task_id) REFERENCES production_tasks(lab_id,order_id,id),
    FOREIGN KEY (lab_id,material_id,returned) REFERENCES stock_movements(lab_id,material_id,id),
    FOREIGN KEY (lab_id,material_id,consumed) REFERENCES stock_movements(lab_id,material_id,id),
    UNIQUE (lab_id,returned),
    UNIQUE (lab_id,consumed),
    CHECK (returned IS NOT NULL OR consumed IS NOT NULL)
);
CREATE INDEX IF NOT EXISTS stock_usage_return_order ON stock_movements(lab_id,order_id) WHERE kind='usage_return';
CREATE OR REPLACE VIEW dental_stock_usage AS
    SELECT id,lab_id,order_id,production_task_id,material_id,quantity,
        CASE WHEN kind='consume' THEN 1 ELSE -1 END AS direction
    FROM stock_movements WHERE kind IN ('consume','usage_return');
CREATE OR REPLACE VIEW dental_task_lots AS
    SELECT s.lab_id,s.order_id,s.production_task_id AS task_id,s.material_id,a.lot_id,
        sum(a.quantity*s.direction)::bigint AS quantity,sum(a.cost*s.direction)::bigint AS cost
    FROM dental_stock_usage s JOIN stock_movement_lots a
        ON a.lab_id=s.lab_id AND a.material_id=s.material_id AND a.movement_id=s.id
    WHERE s.production_task_id IS NOT NULL
    GROUP BY s.lab_id,s.order_id,s.production_task_id,s.material_id,a.lot_id
    HAVING sum(a.quantity*s.direction)>0;
ALTER TABLE labs ADD COLUMN IF NOT EXISTS production_reserve_allowance smallint NOT NULL DEFAULT 0
    CHECK (production_reserve_allowance BETWEEN 0 AND 100);
ALTER TABLE production_tasks ADD COLUMN IF NOT EXISTS base_material_quantity bigint CHECK (base_material_quantity>=0);
ALTER TABLE production_tasks ADD COLUMN IF NOT EXISTS timer_seconds bigint CHECK (timer_seconds>=0);
CREATE TABLE IF NOT EXISTS production_task_pauses (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    task_id uuid NOT NULL,
    reason text NOT NULL CHECK (length(reason) BETWEEN 1 AND 300),
    paused_by uuid NOT NULL REFERENCES users(id),
    paused_at timestamptz NOT NULL DEFAULT statement_timestamp(),
    order_pause_offset interval NOT NULL,
    ended_by uuid REFERENCES users(id),
    ended_at timestamptz,
    outcome text CHECK (outcome IN ('resumed','canceled')),
    excluded interval CHECK (excluded>=interval '0 seconds'),
    CHECK (ended_at IS NULL OR ended_at>=paused_at),
    CHECK (num_nonnulls(ended_at,ended_by,outcome,excluded) IN (0,4)),
    FOREIGN KEY (lab_id,order_id,task_id) REFERENCES production_tasks(lab_id,order_id,id)
);
CREATE UNIQUE INDEX IF NOT EXISTS one_active_task_pause ON production_task_pauses(task_id) WHERE ended_at IS NULL;
CREATE INDEX IF NOT EXISTS task_pause_history ON production_task_pauses(lab_id,order_id,task_id,paused_at DESC);
CREATE TABLE IF NOT EXISTS production_time_estimates (
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    task_id uuid NOT NULL,
    revision integer NOT NULL CHECK (revision>0),
    elapsed_seconds bigint NOT NULL CHECK (elapsed_seconds>=0),
    minutes integer NOT NULL CHECK (minutes BETWEEN 1 AND 480),
    reason text NOT NULL CHECK (char_length(reason) BETWEEN 1 AND 240),
    author_id uuid NOT NULL,
    recorded_at timestamptz NOT NULL DEFAULT statement_timestamp(),
    PRIMARY KEY (lab_id,task_id,revision),
    FOREIGN KEY (lab_id,order_id,task_id) REFERENCES production_tasks(lab_id,order_id,id) ON DELETE CASCADE,
    FOREIGN KEY (lab_id,author_id) REFERENCES users(lab_id,id)
);
CREATE TABLE IF NOT EXISTS production_reserve_requests (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    task_id uuid NOT NULL,
    quantity bigint NOT NULL CHECK (quantity>0),
    reason text NOT NULL CHECK (length(reason) BETWEEN 1 AND 300),
    requested_by uuid NOT NULL REFERENCES users(id),
    requested_at timestamptz NOT NULL DEFAULT now(),
    status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','rejected','canceled')),
    automatic boolean NOT NULL DEFAULT false,
    decided_by uuid REFERENCES users(id),
    decided_at timestamptz,
    decision_note text NOT NULL DEFAULT '',
    FOREIGN KEY (lab_id,order_id,task_id) REFERENCES production_tasks(lab_id,order_id,id)
);
-- Keep the billed material on the original task. Other materials share its
-- timer, output, source, quality gate and pay, but have independent balances.
CREATE TABLE IF NOT EXISTS production_task_supplies (
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    task_id uuid NOT NULL,
    material_id uuid NOT NULL,
    ordinal integer NOT NULL CHECK (ordinal>0),
    required_quantity bigint NOT NULL CHECK (required_quantity>0),
    reserved_quantity bigint NOT NULL DEFAULT 0 CHECK (reserved_quantity BETWEEN 0 AND required_quantity),
    base_material_quantity bigint CHECK (base_material_quantity>0),
    actual_quantity bigint CHECK (actual_quantity>=0),
    material_cost_unit bigint CHECK (material_cost_unit>=0),
    PRIMARY KEY (lab_id,task_id,material_id),
    UNIQUE (lab_id,task_id,ordinal),
    FOREIGN KEY(lab_id,order_id,task_id) REFERENCES production_tasks(lab_id,order_id,id),
    FOREIGN KEY(lab_id,material_id) REFERENCES materials(lab_id,id)
);
CREATE INDEX IF NOT EXISTS production_supply_demand ON production_task_supplies(lab_id,material_id,order_id);
-- NULL keeps pre-existing manual plans unrestricted. Restricted rows include
-- the original SKU and must retain an approved material through every edit.
ALTER TABLE production_tasks ADD COLUMN IF NOT EXISTS material_options jsonb
    CHECK (material_options IS NULL OR (material_id IS NOT NULL AND jsonb_typeof(material_options)='array'
        AND material_options @> jsonb_build_array(material_id)));
ALTER TABLE production_task_supplies ADD COLUMN IF NOT EXISTS material_options jsonb
    CHECK (material_options IS NULL OR (jsonb_typeof(material_options)='array'
        AND material_options @> jsonb_build_array(material_id)));
-- A finished operation can include several physical runs. The authorized
-- total remains stable as each confirmed run consumes part of its hold.
ALTER TABLE production_tasks ADD COLUMN IF NOT EXISTS run_quantity bigint NOT NULL DEFAULT 0
    CHECK (run_quantity BETWEEN 0 AND required_quantity);
ALTER TABLE production_tasks ADD COLUMN IF NOT EXISTS usage_origin text
    CHECK (usage_origin IN ('norm','declared','measured','runs'));

CREATE TABLE IF NOT EXISTS manufacturing_outputs (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    task_id uuid NOT NULL,
    revision integer NOT NULL CHECK (revision>0),
    sha256 text NOT NULL CHECK (sha256 ~ '^[0-9a-f]{64}$'),
    format text NOT NULL CHECK (format IN ('stl','ply','obj')),
    bytes bigint NOT NULL CHECK (bytes>0),
    source_snapshot jsonb,
    estimate bigint CHECK (estimate>=0),
    created_at timestamptz NOT NULL DEFAULT now(),
    author_id uuid NOT NULL REFERENCES users(id),
    FOREIGN KEY(lab_id,order_id,task_id) REFERENCES production_tasks(lab_id,order_id,id),
    UNIQUE(lab_id,task_id,revision), UNIQUE(lab_id,task_id,sha256), UNIQUE(lab_id,task_id,id)
);

-- Leave provenance empty for estimates saved before sources were recorded.
ALTER TABLE manufacturing_outputs ADD COLUMN IF NOT EXISTS estimate_basis text
    CHECK (estimate_basis IS NULL OR (estimate_basis IN ('software','manual') AND estimate IS NOT NULL));
ALTER TABLE manufacturing_outputs ADD COLUMN IF NOT EXISTS estimate_program text;
DO $$ BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='manufacturing_outputs'::regclass
        AND conname='manufacturing_estimate_program') THEN
        ALTER TABLE manufacturing_outputs ADD CONSTRAINT manufacturing_estimate_program CHECK (
            CASE WHEN estimate_basis='software' THEN estimate_program IS NOT NULL
                AND length(btrim(estimate_program)) BETWEEN 1 AND 100
            ELSE estimate_program IS NULL END);
    END IF;
END $$;
ALTER TABLE production_task_supplies ADD COLUMN IF NOT EXISTS usage_origin text
    CHECK (usage_origin IN ('norm','declared','measured'));

-- A milling blank is received as its own stock lot. All allocations and
-- the remainder use that lot's ledger, including any later corrections.
CREATE TABLE IF NOT EXISTS manufacturing_blanks (
    lab_id uuid NOT NULL,
    material_id uuid NOT NULL,
    lot_id bigint NOT NULL,
    code text NOT NULL,
    PRIMARY KEY (lab_id,code),
    UNIQUE (lab_id,material_id,lot_id),
    FOREIGN KEY (lab_id,material_id,lot_id) REFERENCES stock_lots(lab_id,material_id,id)
);
CREATE TABLE IF NOT EXISTS manufacturing_runs (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    item_id bigint NOT NULL REFERENCES order_items(id),
    task_id uuid NOT NULL,
    output_id uuid NOT NULL,
    material_id uuid NOT NULL,
    lot_id bigint NOT NULL,
    movement_id bigint NOT NULL,
    job text NOT NULL,
    run text NOT NULL,
    method text NOT NULL CHECK (method IN ('mill','print')),
    basis text NOT NULL CHECK (basis IN ('measured','report')),
    outcome text NOT NULL CHECK (outcome IN ('done','failed')),
    reason text NOT NULL,
    reference text NOT NULL,
    quantity bigint NOT NULL CHECK (quantity>0),
    loss bigint NOT NULL CHECK (loss>=0 AND loss<=quantity),
    product_ml bigint,
    supports_ml bigint,
    author_id uuid NOT NULL REFERENCES users(id),
    recorded_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    input_hash text NOT NULL,
    FOREIGN KEY(lab_id,order_id,task_id) REFERENCES production_tasks(lab_id,order_id,id),
    FOREIGN KEY(lab_id,task_id,output_id) REFERENCES manufacturing_outputs(lab_id,task_id,id),
    FOREIGN KEY(lab_id,material_id,lot_id) REFERENCES stock_lots(lab_id,material_id,id),
    FOREIGN KEY(lab_id,material_id,movement_id) REFERENCES stock_movements(lab_id,material_id,id),
    UNIQUE(lab_id,job,run,item_id), UNIQUE(lab_id,movement_id),
    CHECK ((method='mill' AND product_ml IS NULL AND supports_ml IS NULL) OR
           (method='print' AND product_ml IS NOT NULL AND supports_ml IS NOT NULL AND product_ml>=0 AND supports_ml>=0))
);
CREATE INDEX IF NOT EXISTS manufacturing_task_history ON manufacturing_runs(lab_id,task_id,recorded_at);

-- The contracted step stays in the item route, including its quality gate.
-- Its original internal requirements can be restored after cancellation.
ALTER TABLE production_tasks ADD COLUMN IF NOT EXISTS outsourced boolean NOT NULL DEFAULT false;
ALTER TABLE production_tasks ADD COLUMN IF NOT EXISTS contract_revision integer NOT NULL DEFAULT 0;
CREATE UNIQUE INDEX IF NOT EXISTS order_cost_scope ON order_cost_entries(lab_id,order_id,id);
CREATE TABLE IF NOT EXISTS contract_jobs (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    task_id uuid NOT NULL,
    supplier_id uuid NOT NULL,
    supplier_name text NOT NULL,
    reference text NOT NULL CHECK(length(reference) BETWEEN 1 AND 80),
    model_ref text NOT NULL,
    input_snapshot jsonb,
    due_on date NOT NULL,
    cost_id uuid NOT NULL UNIQUE,
    previous_assignment jsonb NOT NULL,
    placed_at timestamptz NOT NULL DEFAULT now(),
    placed_by uuid NOT NULL REFERENCES users(id),
    received_at timestamptz,
    received_by uuid REFERENCES users(id),
    receipt text,
    canceled_at timestamptz,
    canceled_by uuid REFERENCES users(id),
    reason text,
    FOREIGN KEY(lab_id,order_id,task_id) REFERENCES production_tasks(lab_id,order_id,id),
    FOREIGN KEY(lab_id,supplier_id) REFERENCES suppliers(lab_id,id),
    FOREIGN KEY(lab_id,order_id,cost_id) REFERENCES order_cost_entries(lab_id,order_id,id),
    CHECK (num_nonnulls(received_at,received_by,receipt) IN (0,3)),
    CHECK (num_nonnulls(canceled_at,canceled_by,reason) IN (0,3)),
    CHECK (received_at IS NULL OR canceled_at IS NULL)
);
CREATE UNIQUE INDEX IF NOT EXISTS one_contract_step ON contract_jobs(lab_id,task_id) WHERE canceled_at IS NULL;
CREATE INDEX IF NOT EXISTS contract_history ON contract_jobs(lab_id,order_id,task_id,placed_at);
CREATE INDEX IF NOT EXISTS contract_due ON contract_jobs(lab_id,due_on) WHERE canceled_at IS NULL AND received_at IS NULL;

ALTER TABLE order_items ADD COLUMN IF NOT EXISTS canceled_at timestamptz;
CREATE OR REPLACE VIEW dental_production_demands AS
    SELECT t.lab_id,t.order_id,t.id,t.item_id,t.position,t.technician_id,t.assignee,t.name,
        t.started_at,t.finished_at,t.agreed_due_on,t.material_revision,0 AS ordinal,
        CASE WHEN NOT t.outsourced THEN t.material_id END AS material_id,
        CASE WHEN t.outsourced THEN 0 WHEN t.finished_at IS NULL THEN t.required_quantity-t.run_quantity ELSE t.required_quantity END AS required_quantity,
        t.reserved_quantity,t.base_material_quantity,t.actual_quantity,
        CASE WHEN NOT t.outsourced THEN t.material_cost_unit END AS material_cost_unit,t.required_quantity AS authorized_quantity
    FROM production_tasks t
    JOIN order_items line ON line.lab_id=t.lab_id AND line.order_id=t.order_id AND line.id=t.item_id
        AND (line.canceled_at IS NULL OR t.started_at IS NOT NULL OR t.finished_at IS NOT NULL)
    UNION ALL
    SELECT t.lab_id,t.order_id,t.id,t.item_id,t.position,t.technician_id,t.assignee,t.name,
        t.started_at,t.finished_at,t.agreed_due_on,t.material_revision,s.ordinal,s.material_id,
        s.required_quantity,s.reserved_quantity,s.base_material_quantity,s.actual_quantity,s.material_cost_unit,s.required_quantity
    FROM production_task_supplies s JOIN production_tasks t
        ON t.lab_id=s.lab_id AND t.order_id=s.order_id AND t.id=s.task_id
    JOIN order_items line ON line.lab_id=t.lab_id AND line.order_id=t.order_id AND line.id=t.item_id
        AND (line.canceled_at IS NULL OR t.started_at IS NOT NULL OR t.finished_at IS NOT NULL)
    WHERE NOT t.outsourced;
ALTER TABLE production_reserve_requests ADD COLUMN IF NOT EXISTS material_id uuid REFERENCES materials(id);
UPDATE production_reserve_requests r SET material_id=t.material_id FROM production_tasks t
    WHERE t.lab_id=r.lab_id AND t.id=r.task_id AND r.material_id IS NULL AND t.material_id IS NOT NULL;
DROP INDEX IF EXISTS production_reserve_one_pending;
CREATE UNIQUE INDEX IF NOT EXISTS production_reserve_one_per_material ON production_reserve_requests(task_id,material_id) WHERE status='pending';
CREATE INDEX IF NOT EXISTS production_reserve_by_task ON production_reserve_requests(lab_id,task_id,requested_at DESC,id);
CREATE INDEX IF NOT EXISTS production_reserve_by_order ON production_reserve_requests(lab_id,order_id,requested_at DESC,id);
ALTER TABLE operations ADD COLUMN IF NOT EXISTS production_task_id uuid;
ALTER TABLE operations ADD COLUMN IF NOT EXISTS contract_job_id uuid REFERENCES contract_jobs(id);
CREATE UNIQUE INDEX IF NOT EXISTS operation_contract_job ON operations(contract_job_id) WHERE contract_job_id IS NOT NULL;
-- An included service has a fixed unit and consumes zero employee minutes.
DO $$ BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='operations'::regclass AND conname='operations_service_minutes') THEN
        ALTER TABLE operations ADD CONSTRAINT operations_service_minutes CHECK (
            minutes BETWEEN 1 AND 1440 OR (minutes=0 AND included AND billing_unit='fixed' AND rate=0
                AND billing_amount IS NOT DISTINCT FROM 0 AND production_task_id IS NOT NULL AND contract_job_id IS NOT NULL));
        ALTER TABLE operations DROP CONSTRAINT IF EXISTS operations_minutes_check;
    END IF;
END $$;
CREATE UNIQUE INDEX IF NOT EXISTS operations_production_task ON operations(production_task_id) WHERE production_task_id IS NOT NULL;
DO $$ BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='operations'::regclass AND conname='operations_production_task_scope') THEN
        ALTER TABLE operations ADD CONSTRAINT operations_production_task_scope
            FOREIGN KEY (lab_id,order_id,production_task_id) REFERENCES production_tasks(lab_id,order_id,id);
    END IF;
END $$;
CREATE UNIQUE INDEX IF NOT EXISTS operations_order_scope ON operations(lab_id,order_id,id);
CREATE TABLE IF NOT EXISTS operation_time_corrections (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    operation_id bigint NOT NULL,
    previous_minutes integer NOT NULL CHECK (previous_minutes BETWEEN 1 AND 1440),
    new_minutes integer NOT NULL CHECK (new_minutes BETWEEN 1 AND 1440),
    previous_amount bigint NOT NULL CHECK (previous_amount>=0),
    new_amount bigint NOT NULL CHECK (new_amount>=0),
    reason text NOT NULL CHECK (length(reason) BETWEEN 1 AND 300),
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (lab_id,order_id,operation_id) REFERENCES operations(lab_id,order_id,id)
);
CREATE INDEX IF NOT EXISTS operation_time_corrections_order ON operation_time_corrections(lab_id,order_id,id DESC);
CREATE INDEX IF NOT EXISTS production_tasks_technician ON production_tasks(lab_id,technician_id);
ALTER TABLE clinics ADD COLUMN IF NOT EXISTS billing_mode text NOT NULL DEFAULT 'manual'
    CHECK (billing_mode IN ('manual','per_order','monthly'));
CREATE TABLE IF NOT EXISTS billing_preparations (
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    mode text NOT NULL CHECK (mode IN ('per_order','monthly')),
    ready_on date NOT NULL,
    FOREIGN KEY (lab_id,order_id) REFERENCES orders(lab_id,id),
    PRIMARY KEY (lab_id,order_id)
);
ALTER TABLE billing_preparations ALTER COLUMN ready_on DROP DEFAULT;
CREATE OR REPLACE FUNCTION dental_billing_day() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.ready_on IS NULL THEN NEW.ready_on=(now() AT TIME ZONE dental_zone(NEW.lab_id))::date; END IF;
    RETURN NEW;
END $$;
DROP TRIGGER IF EXISTS dental_billing_day ON billing_preparations;
CREATE TRIGGER dental_billing_day BEFORE INSERT ON billing_preparations
    FOR EACH ROW EXECUTE FUNCTION dental_billing_day();
CREATE TABLE IF NOT EXISTS lab_zone_changes (
    lab_id uuid NOT NULL REFERENCES labs(id),revision integer NOT NULL CHECK (revision>0),
    previous_zone text NOT NULL,time_zone text NOT NULL,author_id uuid NOT NULL,
    changed_at timestamptz NOT NULL DEFAULT now(),PRIMARY KEY (lab_id,revision),
    FOREIGN KEY (lab_id,author_id) REFERENCES users(lab_id,id)
);
CREATE TABLE IF NOT EXISTS clinic_branches (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    name text NOT NULL,
    address text NOT NULL,
    contact text NOT NULL DEFAULT '',
    phone text NOT NULL DEFAULT '',
    opens_at time,
    closes_at time,
    courier_note text NOT NULL DEFAULT '',
    active boolean NOT NULL DEFAULT true,
    FOREIGN KEY (lab_id,clinic_id) REFERENCES clinics(lab_id,id),
    UNIQUE (lab_id,clinic_id,id),
    CHECK ((opens_at IS NULL AND closes_at IS NULL) OR
        (opens_at IS NOT NULL AND closes_at IS NOT NULL AND opens_at<closes_at))
);
ALTER TABLE orders ADD COLUMN IF NOT EXISTS branch_snapshot jsonb;
ALTER TABLE clinic_branches ADD COLUMN IF NOT EXISTS revision integer NOT NULL DEFAULT 1 CHECK (revision>0);
ALTER TABLE clinic_branches ADD COLUMN IF NOT EXISTS latitude numeric(10,7) CHECK (latitude BETWEEN -90 AND 90);
ALTER TABLE clinic_branches ADD COLUMN IF NOT EXISTS longitude numeric(10,7) CHECK (longitude BETWEEN -180 AND 180);
CREATE TABLE IF NOT EXISTS clinic_doctors (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    name text NOT NULL,
    specialty text NOT NULL DEFAULT '',
    active boolean NOT NULL DEFAULT true,
    FOREIGN KEY (lab_id,clinic_id) REFERENCES clinics(lab_id,id),
    UNIQUE (lab_id,clinic_id,id)
);
ALTER TABLE orders ADD COLUMN IF NOT EXISTS doctor_id uuid;
ALTER TABLE labs ADD COLUMN IF NOT EXISTS journal_enabled boolean NOT NULL DEFAULT false;
-- A senior technician may only decide pending extra-material requests.
-- Suspension of the role or its login invalidates this grant permanently.
CREATE TABLE IF NOT EXISTS production_reserve_rules (
    lab_id uuid NOT NULL REFERENCES labs(id),
    revision integer NOT NULL CHECK (revision>0),
    allowance smallint NOT NULL CHECK (allowance BETWEEN 0 AND 100),
    reviewer_id uuid,
    member_revision integer,
    login_revision integer,
    changed_by uuid NOT NULL,
    changed_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lab_id,revision),
    FOREIGN KEY (lab_id,reviewer_id) REFERENCES users(lab_id,id),
    FOREIGN KEY (lab_id,changed_by) REFERENCES users(lab_id,id),
    CHECK ((reviewer_id IS NULL AND member_revision IS NULL AND login_revision IS NULL)
        OR (reviewer_id IS NOT NULL AND member_revision IS NOT NULL AND login_revision IS NOT NULL))
);
ALTER TABLE production_reserve_requests ADD COLUMN IF NOT EXISTS norm_at_request bigint;
ALTER TABLE production_reserve_requests ADD COLUMN IF NOT EXISTS required_at_request bigint;
ALTER TABLE production_reserve_requests ADD COLUMN IF NOT EXISTS allowance_at_request smallint;
ALTER TABLE production_reserve_requests ADD COLUMN IF NOT EXISTS reviewed_under integer;
CREATE INDEX IF NOT EXISTS production_reserve_inbox ON production_reserve_requests(lab_id,requested_at,id) WHERE status='pending';
CREATE OR REPLACE VIEW dental_reserve_authority AS
    SELECT l.id AS lab_id,COALESCE(p.revision,0) AS revision,l.production_reserve_allowance AS allowance,
        CASE WHEN l.journal_enabled AND t.role='technician' AND t.disabled_at IS NULL AND root.disabled_at IS NULL
            AND t.auth_revision=p.member_revision AND root.auth_revision=p.login_revision THEN t.id END AS reviewer_id,
        root.id AS login_id
    FROM labs l LEFT JOIN LATERAL (SELECT * FROM production_reserve_rules WHERE lab_id=l.id ORDER BY revision DESC LIMIT 1) p ON true
    LEFT JOIN users t ON t.lab_id=l.id AND t.id=p.reviewer_id
    LEFT JOIN users root ON root.lab_id=l.id AND root.id=COALESCE(t.login_user_id,t.id);
-- BEGIN production_task_help
CREATE TABLE IF NOT EXISTS production_task_help (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    task_id uuid NOT NULL,
    assignment_revision integer NOT NULL,
    pause_id uuid REFERENCES production_task_pauses(id),
    author_id uuid NOT NULL,
    question text NOT NULL CHECK (length(btrim(question)) BETWEEN 1 AND 300),
    asked_at timestamptz NOT NULL DEFAULT statement_timestamp(),
    answered_by uuid,
    answer text CHECK (length(btrim(answer)) BETWEEN 1 AND 300),
    answered_at timestamptz,
    dismissed_at timestamptz,
    CHECK (num_nonnulls(answered_at,answered_by,answer) IN (0,3)),
    FOREIGN KEY (lab_id,order_id,task_id) REFERENCES production_tasks(lab_id,order_id,id),
    FOREIGN KEY (lab_id,author_id) REFERENCES users(lab_id,id),
    FOREIGN KEY (lab_id,answered_by) REFERENCES users(lab_id,id)
);
CREATE INDEX IF NOT EXISTS help_by_order ON production_task_help(lab_id,order_id,task_id,asked_at DESC);
CREATE UNIQUE INDEX IF NOT EXISTS one_help_per_task_phase ON production_task_help
    (task_id,assignment_revision,author_id,COALESCE(pause_id,task_id)) WHERE dismissed_at IS NULL;
-- A question belongs to one assignment and, once started, to one pause.
-- Resuming work, reassignment and cancellation retire both inbox entries.
CREATE OR REPLACE VIEW dental_open_task_help AS
    SELECT h.* FROM production_task_help h
    JOIN production_tasks t ON (t.lab_id,t.order_id,t.id)=(h.lab_id,h.order_id,h.task_id)
    JOIN order_items i ON (i.lab_id,i.order_id,i.id)=(t.lab_id,t.order_id,t.item_id)
    JOIN orders o ON o.lab_id=t.lab_id AND o.id=t.order_id
    WHERE h.dismissed_at IS NULL AND t.technician_id=h.author_id AND t.assignment_revision=h.assignment_revision
        AND t.finished_at IS NULL AND i.canceled_at IS NULL AND o.status IN ('accepted','production','quality')
        AND ((h.pause_id IS NULL AND t.started_at IS NULL) OR EXISTS (
            SELECT 1 FROM production_task_pauses p WHERE p.id=h.pause_id AND p.task_id=h.task_id
            AND p.lab_id=h.lab_id AND p.order_id=h.order_id AND p.ended_at IS NULL));
-- END production_task_help
CREATE OR REPLACE VIEW dental_reserve_inbox AS
    SELECT r.lab_id,r.order_id,r.task_id,r.material_id,r.id AS request_id,r.quantity,r.reason,r.requested_at,
        h.reviewer_id,h.revision AS rule_revision,d.material_revision,d.required_quantity,d.reserved_quantity,
        COALESCE(r.norm_at_request,d.base_material_quantity,d.required_quantity) AS norm,r.allowance_at_request,
        o.production_paused_at,o.number,o.priority,o.due_on,d.name AS operation,i.name AS item_name,i.teeth,
        u.name AS requester,m.name AS material,m.sku,m.unit,d.authorized_quantity
    FROM production_reserve_requests r
    JOIN dental_reserve_authority h ON h.lab_id=r.lab_id AND h.reviewer_id IS NOT NULL
    JOIN orders o ON o.lab_id=r.lab_id AND o.id=r.order_id AND o.planned_production
        AND o.status IN ('accepted','production','quality')
    JOIN dental_production_demands d ON d.lab_id=r.lab_id AND d.order_id=r.order_id AND d.id=r.task_id
        AND d.material_id=r.material_id AND d.started_at IS NOT NULL AND d.finished_at IS NULL
    JOIN order_items i ON i.lab_id=d.lab_id AND i.order_id=d.order_id AND i.id=d.item_id AND i.canceled_at IS NULL
    JOIN materials m ON m.lab_id=d.lab_id AND m.id=d.material_id
    JOIN users u ON u.lab_id=r.lab_id AND u.id=r.requested_by
    LEFT JOIN users t ON t.lab_id=d.lab_id AND t.id=d.technician_id
    WHERE r.status='pending' AND h.login_id<>COALESCE(u.login_user_id,u.id)
        AND h.login_id IS DISTINCT FROM COALESCE(t.login_user_id,t.id);
-- A grant belongs to one administrator workspace. Suspending it or its login
-- invalidates the grant even if the account is subsequently re-enabled.
-- A grant is bound to the exact accountant workspace and the login which opened it.
-- Suspension invalidates the entire grant, including an old owner settings form.
CREATE TABLE IF NOT EXISTS accountant_access (
    lab_id uuid NOT NULL REFERENCES labs(id),
    member_id uuid NOT NULL REFERENCES users(id),
    revision integer NOT NULL CHECK (revision>0),
    member_revision integer NOT NULL,
    login_revision integer NOT NULL,
    issue boolean NOT NULL,
    correction boolean NOT NULL,
    refund boolean NOT NULL,
    reversal boolean NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lab_id,member_id,revision)
);
CREATE OR REPLACE VIEW dental_accountant_access AS
    SELECT m.lab_id,m.id AS member_id,m.auth_revision AS member_revision,u.auth_revision AS login_revision,
        COALESCE(a.revision,0) AS revision,
        concat_ws(':',m.id,m.auth_revision,u.auth_revision,COALESCE(a.revision,0)) AS version,
        COALESCE(a.active AND a.issue,false) AS issue,COALESCE(a.active AND a.correction,false) AS correction,
        COALESCE(a.active AND a.refund,false) AS refund,COALESCE(a.active AND a.reversal,false) AS reversal
    FROM users m JOIN users u ON u.lab_id=m.lab_id AND u.id=COALESCE(m.login_user_id,m.id)
    LEFT JOIN LATERAL (SELECT r.*,r.member_revision=m.auth_revision AND r.login_revision=u.auth_revision AS active
        FROM accountant_access r WHERE r.lab_id=m.lab_id AND r.member_id=m.id
        ORDER BY r.revision DESC LIMIT 1) a ON true
    WHERE m.role='accountant' AND m.clinic_id IS NULL AND u.clinic_id IS NULL AND m.disabled_at IS NULL AND u.disabled_at IS NULL;

CREATE TABLE IF NOT EXISTS journal_receipt_access (
    lab_id uuid NOT NULL REFERENCES labs(id),
    member_id uuid NOT NULL REFERENCES users(id),
    revision integer NOT NULL CHECK (revision>0),
    member_revision integer NOT NULL,
    login_revision integer NOT NULL,
    enabled boolean NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lab_id,member_id,revision)
);
CREATE OR REPLACE VIEW dental_journal_receivers AS
    SELECT m.lab_id,m.id AS member_id,m.auth_revision AS member_revision,u.auth_revision AS login_revision,
        COALESCE(a.revision,0) AS revision,
        COALESCE(a.enabled AND a.member_revision=m.auth_revision AND a.login_revision=u.auth_revision,false) AS enabled
    FROM users m JOIN users u ON u.lab_id=m.lab_id AND u.id=COALESCE(m.login_user_id,m.id)
    JOIN labs l ON l.id=m.lab_id AND l.journal_enabled
    LEFT JOIN LATERAL (SELECT r.* FROM journal_receipt_access r
        WHERE r.lab_id=m.lab_id AND r.member_id=m.id ORDER BY r.revision DESC LIMIT 1) a ON true
    WHERE m.role='administrator' AND m.clinic_id IS NULL AND u.clinic_id IS NULL AND m.disabled_at IS NULL AND u.disabled_at IS NULL;
CREATE TABLE IF NOT EXISTS journal_discount_access (
    lab_id uuid NOT NULL REFERENCES labs(id),
    member_id uuid NOT NULL REFERENCES users(id),
    revision integer NOT NULL CHECK (revision>0),
    member_revision integer NOT NULL,
    login_revision integer NOT NULL,
    max_discount integer NOT NULL CHECK (max_discount BETWEEN 0 AND 9999),
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lab_id,member_id,revision)
);
-- Discounts are shared by both order forms. Payment access remains journal-only.
CREATE OR REPLACE VIEW dental_journal_discounts AS
    SELECT m.lab_id,m.id AS member_id,m.auth_revision AS member_revision,u.auth_revision AS login_revision,
        COALESCE(a.revision,0) AS revision,
        CASE WHEN a.member_revision=m.auth_revision AND a.login_revision=u.auth_revision THEN a.max_discount ELSE 0 END AS max_discount
    FROM users m JOIN users u ON u.lab_id=m.lab_id AND u.id=COALESCE(m.login_user_id,m.id)
    LEFT JOIN LATERAL (SELECT r.* FROM journal_discount_access r
        WHERE r.lab_id=m.lab_id AND r.member_id=m.id ORDER BY r.revision DESC LIMIT 1) a ON true
    WHERE m.role='administrator' AND m.clinic_id IS NULL AND u.clinic_id IS NULL AND m.disabled_at IS NULL AND u.disabled_at IS NULL;
-- A project is a technical proposal. Only final acceptance can bind one order
-- to a case across all its revisions. No patient XML or scan is stored here.
CREATE TABLE IF NOT EXISTS dental_projects (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL REFERENCES labs(id),
    clinic_id uuid NOT NULL REFERENCES clinics(id),
    guid uuid NOT NULL,
    revision integer NOT NULL CHECK (revision>0),
    source_hash text NOT NULL,
    teeth jsonb NOT NULL,
    created_by uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    technician_id uuid NOT NULL REFERENCES users(id),
    state text NOT NULL DEFAULT 'pending' CHECK (state IN ('pending','approved','rejected')),
    mapping jsonb,
    decision_at timestamptz,
    note text NOT NULL DEFAULT '',
    order_id uuid UNIQUE REFERENCES orders(id),
    UNIQUE(lab_id,clinic_id,guid,revision),
    CHECK (order_id IS NULL OR state='approved')
);
CREATE UNIQUE INDEX IF NOT EXISTS dental_project_once ON dental_projects(lab_id,clinic_id,guid) WHERE order_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS dental_project_queue ON dental_projects(lab_id,technician_id,created_at) WHERE state='pending';
ALTER TABLE dental_projects ADD COLUMN IF NOT EXISTS assignment_revision integer NOT NULL DEFAULT 0;
CREATE UNIQUE INDEX IF NOT EXISTS dental_project_lab ON dental_projects(lab_id,id);
CREATE TABLE IF NOT EXISTS dental_project_transfers (
    lab_id uuid NOT NULL,
    project_id uuid NOT NULL,
    revision integer NOT NULL CHECK (revision>0),
    previous_id uuid NOT NULL REFERENCES users(id),
    technician_id uuid NOT NULL REFERENCES users(id),
    author_id uuid NOT NULL REFERENCES users(id),
    reason text NOT NULL,
    changed_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lab_id,project_id,revision),
    FOREIGN KEY (lab_id,project_id) REFERENCES dental_projects(lab_id,id),
    CHECK (technician_id<>previous_id)
);
-- The same live assignment controls the inbox, counters and deep links.
CREATE OR REPLACE VIEW dental_current_reviews AS
SELECT p.lab_id,p.id,p.clinic_id,p.guid,p.revision,p.assignment_revision,p.technician_id,p.created_by,p.state,
       u.disabled_at IS NULL AND tech.disabled_at IS NULL AS technician_enabled,
       a.disabled_at IS NULL AND creator.disabled_at IS NULL AS creator_enabled,
       u.login_user_id AS technician_login,a.login_user_id AS creator_login,
       u.auth_revision AS tech_access,tech.auth_revision AS tech_login_access,
       a.auth_revision AS creator_access,creator.auth_revision AS creator_login_access
FROM dental_projects p
JOIN labs l ON l.id=p.lab_id AND l.journal_enabled
JOIN users u ON u.lab_id=p.lab_id AND u.id=p.technician_id
JOIN users tech ON tech.lab_id=u.lab_id AND tech.id=COALESCE(u.login_user_id,u.id)
JOIN users a ON a.lab_id=p.lab_id AND a.id=p.created_by
JOIN users creator ON creator.lab_id=a.lab_id AND creator.id=COALESCE(a.login_user_id,a.id)
WHERE NOT EXISTS (SELECT 1 FROM dental_projects n WHERE n.lab_id=p.lab_id
    AND n.clinic_id=p.clinic_id AND n.guid=p.guid AND n.revision>p.revision);
-- Unregistered orders in the ordinary office have no production or billing side effects.
CREATE TABLE IF NOT EXISTS office_drafts (
    lab_id uuid NOT NULL REFERENCES labs(id),
    author_id uuid NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    draft_id uuid NOT NULL DEFAULT gen_random_uuid(),
    revision uuid NOT NULL DEFAULT gen_random_uuid(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    body jsonb NOT NULL CHECK (jsonb_typeof(body)='object'),
    PRIMARY KEY (lab_id,author_id,draft_id)
);
CREATE INDEX IF NOT EXISTS office_drafts_recent ON office_drafts(lab_id,author_id,updated_at DESC,draft_id);

-- Private and temporary. Draft contents are backed up with PostgreSQL and
-- discarded atomically when the selection or the parent draft is removed.
CREATE TABLE IF NOT EXISTS office_draft_scans (
    lab_id uuid NOT NULL,
    author_id uuid NOT NULL,
    draft_id uuid NOT NULL,
    scan_key uuid NOT NULL,
    id uuid NOT NULL DEFAULT gen_random_uuid() UNIQUE,
    clinic_id uuid NOT NULL,
    title text NOT NULL,
    format text NOT NULL CHECK (format IN ('stl','ply','obj')),
    bytes integer NOT NULL CONSTRAINT office_draft_scans_file_size CHECK (bytes BETWEEN 1 AND 104857600),
    sha256 text NOT NULL,
    uploaded_at timestamptz NOT NULL DEFAULT now(),
    payload bytea NOT NULL CHECK (octet_length(payload)=bytes),
    PRIMARY KEY (lab_id,author_id,draft_id,scan_key),
    FOREIGN KEY (lab_id,author_id,draft_id) REFERENCES office_drafts(lab_id,author_id,draft_id) ON DELETE CASCADE
);
ALTER TABLE office_draft_scans DROP CONSTRAINT IF EXISTS office_draft_scans_bytes_check;
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='office_draft_scans'::regclass AND conname='office_draft_scans_file_size') THEN
        ALTER TABLE office_draft_scans ADD CONSTRAINT office_draft_scans_file_size CHECK (bytes BETWEEN 1 AND 104857600);
    END IF;
END $$;
CREATE UNIQUE INDEX IF NOT EXISTS office_draft_scan_name ON office_draft_scans(lab_id,author_id,draft_id,lower(title),format);

CREATE TABLE IF NOT EXISTS journal_drafts (
    lab_id uuid NOT NULL REFERENCES labs(id),
    author_id uuid NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    draft_id uuid NOT NULL DEFAULT gen_random_uuid(),
    revision uuid NOT NULL DEFAULT gen_random_uuid(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    body jsonb NOT NULL CHECK (jsonb_typeof(body)='object'),
    PRIMARY KEY (lab_id,author_id,draft_id)
);
-- Give existing personal drafts a stable address without changing their revision or contents.
ALTER TABLE journal_drafts ADD COLUMN IF NOT EXISTS draft_id uuid NOT NULL DEFAULT gen_random_uuid();
DO $$ BEGIN
    IF EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='journal_drafts'::regclass
            AND conname='journal_drafts_pkey' AND array_length(conkey,1)=2) THEN
        ALTER TABLE journal_drafts DROP CONSTRAINT journal_drafts_pkey, ADD PRIMARY KEY (lab_id,author_id,draft_id);
    END IF;
END $$;
CREATE INDEX IF NOT EXISTS journal_drafts_recent ON journal_drafts(lab_id,author_id,updated_at DESC,draft_id);
CREATE UNIQUE INDEX IF NOT EXISTS journal_drafts_revision ON journal_drafts(lab_id,author_id,revision);
CREATE UNIQUE INDEX IF NOT EXISTS journal_drafts_scan ON journal_drafts(lab_id,author_id,(body->>'incoming_id'));
CREATE UNIQUE INDEX IF NOT EXISTS journal_drafts_project ON journal_drafts(lab_id,author_id,(body->>'project_id'));
CREATE UNIQUE INDEX IF NOT EXISTS journal_drafts_pickup ON journal_drafts(lab_id,author_id,(NULLIF(body->>'pickup','')));
ALTER TABLE labs ADD COLUMN IF NOT EXISTS viewer_enabled boolean NOT NULL DEFAULT false;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS handover_mode text CHECK (handover_mode='self');
ALTER TABLE orders ADD COLUMN IF NOT EXISTS result_destination jsonb CHECK (result_destination IS NULL OR
    (handover_mode IS NOT DISTINCT FROM 'delivery' AND jsonb_typeof(result_destination)='object'
     AND result_destination ?& ARRAY['point','confirmed_by','confirmed_at']
     AND jsonb_typeof(result_destination->'point')='object' AND length(coalesce(result_destination#>>'{point,address}',''))>0));
DO $$ BEGIN
    IF NOT EXISTS(SELECT 1 FROM pg_constraint WHERE conrelid='orders'::regclass AND conname='journal_handover_modes') THEN
        ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_handover_mode_check;
        ALTER TABLE orders ADD CONSTRAINT journal_handover_modes CHECK (handover_mode IN ('self','delivery'));
        ALTER TABLE delivery_items ADD COLUMN shipment_id uuid;
        ALTER TABLE delivery_items ADD CONSTRAINT delivery_item_shipment FOREIGN KEY (lab_id,request_id,shipment_id)
            REFERENCES logistics_shipments(lab_id,request_id,id);
        CREATE UNIQUE INDEX delivery_package_item ON delivery_items(lab_id,request_id,shipment_id) WHERE shipment_id IS NOT NULL;
    END IF;
END $$;
ALTER TABLE clinics ADD COLUMN IF NOT EXISTS allow_partial_handoff boolean NOT NULL DEFAULT false;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS allow_partial_handoff boolean NOT NULL DEFAULT false;
-- Revision zero is the original pilot policy. No previously accepted job is revalued.
ALTER TABLE clinics ADD COLUMN IF NOT EXISTS accrual_basis text NOT NULL DEFAULT 'handoff'
    CHECK (accrual_basis IN ('handoff','ready','review'));
ALTER TABLE clinics ADD COLUMN IF NOT EXISTS accrual_revision integer NOT NULL DEFAULT 0 CHECK (accrual_revision>=0);
ALTER TABLE orders ADD COLUMN IF NOT EXISTS accrual_basis text NOT NULL DEFAULT 'handoff'
    CHECK (accrual_basis IN ('handoff','ready'));
ALTER TABLE orders ADD COLUMN IF NOT EXISTS accrual_revision integer NOT NULL DEFAULT 0 CHECK (accrual_revision>=0);
CREATE TABLE IF NOT EXISTS clinic_accrual_rules (
    lab_id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    revision integer NOT NULL CHECK (revision>0),
    basis text NOT NULL CHECK (basis IN ('handoff','ready','review')),
    author_id uuid NOT NULL REFERENCES users(id),
    recorded_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lab_id,clinic_id,revision),
    FOREIGN KEY (lab_id,clinic_id) REFERENCES clinics(lab_id,id)
);
-- A new version supersedes the last decision, including a switch back to manual intake.
CREATE TABLE IF NOT EXISTS clinic_intake_rules (
    lab_id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    revision integer NOT NULL CHECK (revision>0),
    mode text NOT NULL CHECK (mode IN ('manual','self','delivery')),
    accrual_revision integer NOT NULL,
    partial_handoff boolean NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    recorded_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lab_id,clinic_id,revision),
    FOREIGN KEY (lab_id,clinic_id) REFERENCES clinics(lab_id,id)
);
CREATE TABLE IF NOT EXISTS portal_intake_decisions (
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    revision integer,
    outcome text NOT NULL,
    collection jsonb,
    recorded_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lab_id,order_id),
    FOREIGN KEY (lab_id,order_id) REFERENCES orders(lab_id,id),
    FOREIGN KEY (lab_id,clinic_id,revision) REFERENCES clinic_intake_rules(lab_id,clinic_id,revision)
);
ALTER TABLE order_items ADD COLUMN IF NOT EXISTS price_snapshot jsonb;
ALTER TABLE order_items ADD COLUMN IF NOT EXISTS entry_kind text CHECK (entry_kind IN ('single','bridge','model'));
ALTER TABLE order_items ADD COLUMN IF NOT EXISTS price_adjustment bigint NOT NULL DEFAULT 0
    CHECK (price_adjustment=0 OR (price_snapshot IS NOT NULL AND quantity*unit_price+price_adjustment>0));
-- A zero catalogue price alone is never permission to waive a charge.
ALTER TABLE order_items ADD COLUMN IF NOT EXISTS no_charge boolean NOT NULL DEFAULT false
    CHECK (NOT no_charge OR unit_price=0);
ALTER TABLE order_items ADD COLUMN IF NOT EXISTS technical_note text NOT NULL DEFAULT '';
ALTER TABLE order_items ADD COLUMN IF NOT EXISTS work_content text NOT NULL DEFAULT '' CHECK (length(work_content)<=300);
ALTER TABLE order_items ADD COLUMN IF NOT EXISTS implant_system text NOT NULL DEFAULT '' CHECK (length(implant_system)<=100);
ALTER TABLE catalog_items ADD COLUMN IF NOT EXISTS journal_kind text NOT NULL DEFAULT 'ask';
ALTER TABLE catalog_items DROP CONSTRAINT IF EXISTS catalog_items_journal_kind_check;
ALTER TABLE catalog_items ADD CONSTRAINT catalog_items_journal_kind_check
    CHECK (journal_kind IN ('ask','single','bridge','model','repair','kit'));
ALTER TABLE catalog_items ADD COLUMN IF NOT EXISTS implant_required boolean NOT NULL DEFAULT false;
ALTER TABLE catalog_items ADD COLUMN IF NOT EXISTS implant_hidden boolean NOT NULL DEFAULT false
    CHECK (NOT (implant_required AND implant_hidden));
ALTER TABLE catalog_items ADD COLUMN IF NOT EXISTS shade_rule text NOT NULL DEFAULT 'auto'
    CHECK (shade_rule IN ('auto','optional','required','hidden'));
ALTER TABLE catalog_items ADD COLUMN IF NOT EXISTS material_rule text NOT NULL DEFAULT 'optional'
    CHECK (material_rule IN ('optional','required','hidden') AND (material_rule<>'hidden' OR material=''));
ALTER TABLE order_items ADD COLUMN IF NOT EXISTS canceled_by uuid REFERENCES users(id);
ALTER TABLE order_items ADD COLUMN IF NOT EXISTS cancel_reason text;
ALTER TABLE catalog_items ADD COLUMN IF NOT EXISTS no_input_reason text NOT NULL DEFAULT '' CHECK (length(no_input_reason)<=240);
ALTER TABLE order_items ADD COLUMN IF NOT EXISTS input_kind text;
ALTER TABLE order_items ADD COLUMN IF NOT EXISTS no_input_reason text NOT NULL DEFAULT '';
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='order_items'::regclass AND conname='order_items_input_policy_check') THEN
        ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_source_check;
        ALTER TABLE orders ADD CONSTRAINT orders_source_check CHECK (source IN ('digital','physical','none'));
        ALTER TABLE order_items DROP CONSTRAINT IF EXISTS order_items_input_kind_check;
        ALTER TABLE order_items ADD CONSTRAINT order_items_input_policy_check CHECK (
            CASE WHEN input_kind='none' THEN length(btrim(no_input_reason)) BETWEEN 1 AND 240
                 ELSE (input_kind IS NULL OR input_kind IN ('physical','digital','both')) AND no_input_reason='' END);
    END IF;
END $$;
ALTER TABLE logistics_requests ADD COLUMN IF NOT EXISTS local_intake boolean NOT NULL DEFAULT false;
DO $$ BEGIN
    IF NOT EXISTS(SELECT 1 FROM pg_constraint WHERE conrelid='logistics_requests'::regclass AND conname='pickup_requesting_doctor') THEN
        ALTER TABLE logistics_requests ADD COLUMN requested_doctor_id uuid;
        ALTER TABLE logistics_requests ADD CONSTRAINT pickup_requesting_doctor
            FOREIGN KEY (lab_id,clinic_id,requested_doctor_id) REFERENCES clinic_doctors(lab_id,clinic_id,id);
        ALTER TABLE logistics_requests ADD CHECK (requested_doctor_id IS NULL OR kind='pickup');
    END IF;
END $$;
CREATE TABLE IF NOT EXISTS sample_assignments (
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    request_id uuid NOT NULL,
    shipment_id uuid NOT NULL,
    linked_at timestamptz NOT NULL DEFAULT now(),
    linked_by uuid NOT NULL REFERENCES users(id),
    withdrawn_at timestamptz,
    PRIMARY KEY (lab_id,shipment_id),
    UNIQUE (lab_id,order_id,shipment_id),
    FOREIGN KEY (lab_id,order_id) REFERENCES orders(lab_id,id),
    FOREIGN KEY (lab_id,request_id,shipment_id) REFERENCES logistics_shipments(lab_id,request_id,id)
);
CREATE INDEX IF NOT EXISTS sample_request ON sample_assignments(lab_id,request_id);
CREATE TABLE IF NOT EXISTS sample_items (
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    item_id bigint NOT NULL,
    shipment_id uuid NOT NULL,
    replaced_at timestamptz,
    PRIMARY KEY (lab_id,order_id,item_id,shipment_id),
    FOREIGN KEY (lab_id,order_id,item_id) REFERENCES order_items(lab_id,order_id,id),
    FOREIGN KEY (lab_id,order_id,shipment_id) REFERENCES sample_assignments(lab_id,order_id,shipment_id)
);
CREATE TABLE IF NOT EXISTS sample_reviews (
    lab_id uuid NOT NULL,
    shipment_id uuid NOT NULL,
    decision text NOT NULL CHECK (decision IN ('approved','rejected')),
    reason text NOT NULL,
    checked_at timestamptz NOT NULL DEFAULT now(),
    checked_by uuid NOT NULL REFERENCES users(id),
    PRIMARY KEY (lab_id,shipment_id),
    FOREIGN KEY (lab_id,shipment_id) REFERENCES sample_assignments(lab_id,shipment_id),
    CHECK (decision='approved' OR length(trim(reason))>0)
);
ALTER TABLE logistics_shipments ADD COLUMN IF NOT EXISTS return_sample_id uuid;
DO $$ BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='logistics_shipments'::regclass AND conname='returned_sample') THEN
        ALTER TABLE logistics_shipments ADD CONSTRAINT returned_sample FOREIGN KEY (lab_id,return_sample_id)
            REFERENCES sample_assignments(lab_id,shipment_id);
    END IF;
END $$;
CREATE INDEX IF NOT EXISTS shipment_sample_return ON logistics_shipments(lab_id,return_sample_id) WHERE return_sample_id IS NOT NULL;
CREATE OR REPLACE FUNCTION dental_sample_canceled(scope_lab uuid,target_order uuid,target_shipment uuid)
RETURNS boolean LANGUAGE sql STABLE AS $$
    SELECT COALESCE(bool_and(i.canceled_at IS NOT NULL),false)
    FROM sample_items b JOIN order_items i ON i.lab_id=b.lab_id AND i.order_id=b.order_id AND i.id=b.item_id
    WHERE b.lab_id=scope_lab AND b.order_id=target_order AND b.shipment_id=target_shipment
$$;
CREATE OR REPLACE FUNCTION dental_samples_ready(scope_lab uuid,target_order uuid,target_item bigint)
RETURNS boolean LANGUAGE sql STABLE AS $$
    SELECT COALESCE(bool_and(s.state='received' AND a.withdrawn_at IS NULL AND v.decision IS NOT DISTINCT FROM 'approved'),false)
    FROM sample_items b JOIN sample_assignments a USING(lab_id,order_id,shipment_id)
    JOIN logistics_shipments s ON s.lab_id=a.lab_id AND s.id=a.shipment_id AND s.request_id=a.request_id
    LEFT JOIN sample_reviews v ON v.lab_id=a.lab_id AND v.shipment_id=a.shipment_id
    WHERE b.lab_id=scope_lab AND b.order_id=target_order AND b.item_id=target_item AND b.replaced_at IS NULL
$$;
CREATE UNIQUE INDEX IF NOT EXISTS journal_case_code ON orders(lab_id,case_code) WHERE handover_mode IS NOT NULL;
ALTER TABLE orders ADD COLUMN IF NOT EXISTS clinic_reference text NOT NULL DEFAULT '' CHECK (length(clinic_reference)<=80);
ALTER TABLE orders ADD COLUMN IF NOT EXISTS reference_duplicate_of uuid;
DO $$ BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='orders'::regclass AND conname='journal_reference_previous') THEN
        ALTER TABLE orders ADD CONSTRAINT journal_reference_previous FOREIGN KEY (lab_id,reference_duplicate_of)
            REFERENCES orders(lab_id,id);
    END IF;
END $$;
CREATE INDEX IF NOT EXISTS journal_clinic_reference_folded ON orders(lab_id,clinic_id,dental_fold(clinic_reference),number DESC)
    WHERE clinic_reference<>'';
CREATE TABLE IF NOT EXISTS doctor_rates (
    lab_id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    doctor_id uuid NOT NULL,
    catalog_item_id uuid NOT NULL,
    valid_from date NOT NULL,
    valid_to date CHECK (valid_to>=valid_from),
    revision integer NOT NULL DEFAULT 1,
    price bigint NOT NULL CHECK (price BETWEEN 1 AND 1000000000),
    author_id uuid NOT NULL REFERENCES users(id),
    PRIMARY KEY (lab_id,doctor_id,catalog_item_id),
    FOREIGN KEY (lab_id,clinic_id,doctor_id) REFERENCES clinic_doctors(lab_id,clinic_id,id),
    FOREIGN KEY (lab_id,catalog_item_id) REFERENCES catalog_items(lab_id,id)
);
CREATE TABLE IF NOT EXISTS order_handoffs (
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT gen_random_uuid(),
    recipient text NOT NULL CHECK (length(trim(recipient))>0),
    handed_on date NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lab_id,order_id,id),
    FOREIGN KEY (lab_id,order_id) REFERENCES orders(lab_id,id)
);
ALTER TABLE order_handoffs ADD COLUMN IF NOT EXISTS id uuid NOT NULL DEFAULT gen_random_uuid();
CREATE TABLE IF NOT EXISTS order_charges (
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    item_id bigint NOT NULL,
    amount bigint NOT NULL CHECK (amount>0),
    PRIMARY KEY (lab_id,order_id,item_id),
    FOREIGN KEY (lab_id,order_id,item_id) REFERENCES order_items(lab_id,order_id,id)
);
-- The original one-receipt key guarantees an unambiguous in-place upgrade.
DO $$ BEGIN
    IF NOT EXISTS(SELECT 1 FROM pg_attribute WHERE attrelid='order_charges'::regclass
            AND attname='handoff_id' AND NOT attisdropped) THEN
        ALTER TABLE order_charges ADD COLUMN handoff_id uuid;
        UPDATE order_charges c SET handoff_id=h.id FROM order_handoffs h
            WHERE h.lab_id=c.lab_id AND h.order_id=c.order_id;
        ALTER TABLE order_charges ALTER COLUMN handoff_id SET NOT NULL;
        ALTER TABLE order_charges DROP CONSTRAINT IF EXISTS order_charges_lab_id_order_id_fkey;
        ALTER TABLE order_handoffs DROP CONSTRAINT order_handoffs_pkey;
        ALTER TABLE order_handoffs ADD PRIMARY KEY (lab_id,order_id,id);
        ALTER TABLE order_charges ADD CONSTRAINT charge_receipt FOREIGN KEY (lab_id,order_id,handoff_id)
            REFERENCES order_handoffs(lab_id,order_id,id);
        ALTER TABLE documents ADD COLUMN handoff_id uuid CHECK (handoff_id IS NULL OR kind='act');
        ALTER TABLE documents ADD CONSTRAINT act_receipt FOREIGN KEY (lab_id,order_id,handoff_id)
            REFERENCES order_handoffs(lab_id,order_id,id);
        UPDATE documents d SET handoff_id=h.id FROM order_handoffs h
            WHERE d.kind='act' AND h.lab_id=d.lab_id AND h.order_id=d.order_id;
        ALTER TABLE documents DROP CONSTRAINT documents_lab_id_order_id_kind_key;
        CREATE UNIQUE INDEX documents_order_kind ON documents(lab_id,order_id,kind) WHERE handoff_id IS NULL;
        CREATE UNIQUE INDEX documents_receipt_act ON documents(lab_id,order_id,handoff_id) WHERE handoff_id IS NOT NULL;
    END IF;
END $$;
DO $$ BEGIN
    IF NOT EXISTS(SELECT 1 FROM pg_constraint WHERE conrelid='orders'::regclass AND conname='orders_clinic_doctor') THEN
        ALTER TABLE orders ADD CONSTRAINT orders_clinic_doctor FOREIGN KEY (lab_id,clinic_id,doctor_id)
            REFERENCES clinic_doctors(lab_id,clinic_id,id);
    END IF;
END $$;
CREATE INDEX IF NOT EXISTS orders_doctor ON orders(lab_id,doctor_id) WHERE doctor_id IS NOT NULL;
ALTER TABLE users ADD COLUMN IF NOT EXISTS clinic_doctor_id uuid;
ALTER TABLE invitations ADD COLUMN IF NOT EXISTS clinic_doctor_id uuid;
ALTER TABLE clinic_workspace_invitations ADD COLUMN IF NOT EXISTS clinic_doctor_id uuid;
DO $$ BEGIN
    IF NOT EXISTS(SELECT 1 FROM pg_constraint WHERE conrelid='users'::regclass AND conname='users_clinic_doctor') THEN
        ALTER TABLE users ADD CONSTRAINT users_clinic_doctor FOREIGN KEY (lab_id,clinic_id,clinic_doctor_id)
            REFERENCES clinic_doctors(lab_id,clinic_id,id);
        ALTER TABLE users ADD CONSTRAINT users_doctor_has_clinic CHECK (clinic_doctor_id IS NULL OR role='clinic');
        ALTER TABLE invitations ADD CONSTRAINT invitations_clinic_doctor FOREIGN KEY (lab_id,clinic_id,clinic_doctor_id)
            REFERENCES clinic_doctors(lab_id,clinic_id,id);
        ALTER TABLE clinic_workspace_invitations ADD CONSTRAINT workspace_invitations_clinic_doctor
            FOREIGN KEY (lab_id,clinic_id,clinic_doctor_id) REFERENCES clinic_doctors(lab_id,clinic_id,id);
    END IF;
END $$;
ALTER TABLE logistics_requests ADD COLUMN IF NOT EXISTS branch_snapshot jsonb;
-- A manual exception applies only to the reviewed branch revision and visit window.
-- Include visits made later from an order with an older branch snapshot.
ALTER TABLE logistics_requests ADD COLUMN IF NOT EXISTS branch_confirmation jsonb;
CREATE OR REPLACE VIEW dental_branch_visit_checks AS
    SELECT r.lab_id,r.clinic_id,r.id AS request_id,b.id AS branch_id,b.revision,
        jsonb_build_array(b.revision,r.visit_date,r.window_from,r.window_to) AS confirmation
    FROM logistics_requests r JOIN clinic_branches b ON b.lab_id=r.lab_id AND b.clinic_id=r.clinic_id
        AND b.id::text=r.branch_snapshot->>'id'
    WHERE NOT r.local_intake AND r.status IN ('new','scheduled','on_way','failed')
        -- A fitting can be booked at its own agreed address. Detect a change
        -- to the underlying branch, not a difference from that custom address.
        AND (NOT b.active OR b.address<>COALESCE(r.branch_snapshot->>'address',r.address) OR
            (r.branch_snapshot ? 'contact' AND b.contact IS DISTINCT FROM r.branch_snapshot->>'contact') OR
            (r.branch_snapshot ? 'phone' AND b.phone IS DISTINCT FROM r.branch_snapshot->>'phone') OR
            (r.branch_snapshot ? 'courier_note' AND b.courier_note IS DISTINCT FROM r.branch_snapshot->>'courier_note') OR
            (r.branch_snapshot ? 'opens_at' AND left(b.opens_at::text,5) IS DISTINCT FROM left(r.branch_snapshot->>'opens_at',5)) OR
            (r.branch_snapshot ? 'closes_at' AND left(b.closes_at::text,5) IS DISTINCT FROM left(r.branch_snapshot->>'closes_at',5)))
        AND r.branch_confirmation IS DISTINCT FROM jsonb_build_array(b.revision,r.visit_date,r.window_from,r.window_to);
ALTER TABLE clinics ADD COLUMN IF NOT EXISTS catalog_discount integer NOT NULL DEFAULT 0 CHECK (catalog_discount BETWEEN 0 AND 10000);
ALTER TABLE clinics ADD COLUMN IF NOT EXISTS catalog_markup integer NOT NULL DEFAULT 0
    CHECK (catalog_markup>=0 AND (catalog_markup=0 OR catalog_discount=0));
ALTER TABLE clinics ADD COLUMN IF NOT EXISTS pricing_revision integer NOT NULL DEFAULT 0;
ALTER TABLE order_items ADD COLUMN IF NOT EXISTS pricing_source text NOT NULL DEFAULT 'legacy'
    CHECK (pricing_source IN ('legacy','catalog','discount','contract','manual','override'));
CREATE TABLE IF NOT EXISTS clinic_catalog_prices (
    lab_id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    catalog_item_id uuid NOT NULL,
    price bigint NOT NULL CHECK (price BETWEEN 0 AND 1000000000),
    FOREIGN KEY (lab_id,clinic_id) REFERENCES clinics(lab_id,id),
    FOREIGN KEY (lab_id,catalog_item_id) REFERENCES catalog_items(lab_id,id),
    PRIMARY KEY (lab_id,clinic_id,catalog_item_id)
);
-- The clinic entry can be removed and reintroduced at exactly the same price.
-- Retain a revision even while the general tariff applies.
ALTER TABLE catalog_items ADD COLUMN IF NOT EXISTS tariff_revision integer NOT NULL DEFAULT 0;
ALTER TABLE catalog_items ADD COLUMN IF NOT EXISTS tooth_revision integer NOT NULL DEFAULT 0;
CREATE TABLE IF NOT EXISTS catalog_tooth_pairs (
    lab_id uuid NOT NULL,
    item_a uuid NOT NULL,
    item_b uuid NOT NULL,
    author_id uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lab_id,item_a,item_b),
    CHECK (item_a<item_b),
    FOREIGN KEY (lab_id,item_a) REFERENCES catalog_items(lab_id,id),
    FOREIGN KEY (lab_id,item_b) REFERENCES catalog_items(lab_id,id),
    FOREIGN KEY (lab_id,author_id) REFERENCES users(lab_id,id)
);
CREATE INDEX IF NOT EXISTS tooth_pair_peer ON catalog_tooth_pairs(lab_id,item_b);
CREATE TABLE IF NOT EXISTS clinic_price_history (
    lab_id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    catalog_item_id uuid NOT NULL,
    revision integer NOT NULL CHECK (revision>0),
    previous_price bigint,
    new_price bigint CHECK (new_price BETWEEN 0 AND 1000000000),
    changed_by uuid NOT NULL REFERENCES users(id),
    changed_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    FOREIGN KEY (lab_id,clinic_id) REFERENCES clinics(lab_id,id),
    FOREIGN KEY (lab_id,catalog_item_id) REFERENCES catalog_items(lab_id,id),
    PRIMARY KEY (lab_id,clinic_id,catalog_item_id,revision)
);
CREATE TABLE IF NOT EXISTS order_price_events (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    item_id bigint NOT NULL REFERENCES order_items(id),
    author_id uuid NOT NULL REFERENCES users(id),
    previous_price bigint NOT NULL,
    new_price bigint NOT NULL,
    reason text NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (lab_id,order_id) REFERENCES orders(lab_id,id)
);
CREATE INDEX IF NOT EXISTS order_price_events_order ON order_price_events(lab_id,order_id,id DESC);
ALTER TABLE order_price_events ADD COLUMN IF NOT EXISTS no_charge boolean NOT NULL DEFAULT false
    CHECK (NOT no_charge OR (new_price=0 AND length(btrim(reason))>0));
CREATE TABLE IF NOT EXISTS period_invoice_orders (
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    anchor_order_id uuid NOT NULL,
    amount bigint NOT NULL CHECK (amount>=0),
    FOREIGN KEY (lab_id,order_id) REFERENCES orders(lab_id,id),
    FOREIGN KEY (lab_id,anchor_order_id) REFERENCES orders(lab_id,id),
    PRIMARY KEY (lab_id,order_id)
);
CREATE INDEX IF NOT EXISTS period_invoice_orders_anchor ON period_invoice_orders(lab_id,anchor_order_id);
CREATE TABLE IF NOT EXISTS invoice_corrections (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    invoice_id uuid NOT NULL,
    order_id uuid NOT NULL,
    number integer NOT NULL,
    delta bigint NOT NULL CHECK (delta<>0 AND delta BETWEEN -10000000000 AND 10000000000),
    order_before bigint NOT NULL CHECK (order_before>=0),
    invoice_before bigint NOT NULL CHECK (invoice_before>=0),
    reason text NOT NULL,
    snapshot jsonb NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (lab_id,number),
    FOREIGN KEY (lab_id,invoice_id) REFERENCES documents(lab_id,id),
    FOREIGN KEY (lab_id,order_id) REFERENCES orders(lab_id,id),
    CHECK (order_before+delta BETWEEN 0 AND 10000000000),
    CHECK (invoice_before+delta BETWEEN 0 AND 10000000000)
);
CREATE INDEX IF NOT EXISTS invoice_corrections_invoice ON invoice_corrections(lab_id,invoice_id,number);
CREATE INDEX IF NOT EXISTS invoice_corrections_order ON invoice_corrections(lab_id,order_id);
ALTER TABLE orders ADD COLUMN IF NOT EXISTS warranty boolean NOT NULL DEFAULT false CHECK (NOT warranty OR total=0);
CREATE TABLE IF NOT EXISTS warranty_claims (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    original_order_id uuid NOT NULL,
    child_order_id uuid,
    reason text NOT NULL,
    items jsonb NOT NULL,
    state text NOT NULL DEFAULT 'reported' CHECK (state IN ('reported','approved','declined')),
    responsibility text NOT NULL DEFAULT 'undetermined' CHECK (responsibility IN ('lab','clinic','undetermined')),
    resolution_note text NOT NULL DEFAULT '',
    reported_by uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    resolved_by uuid REFERENCES users(id),
    resolved_at timestamptz,
    FOREIGN KEY (lab_id,original_order_id) REFERENCES orders(lab_id,id),
    FOREIGN KEY (lab_id,child_order_id) REFERENCES orders(lab_id,id),
    UNIQUE (lab_id,id),
    UNIQUE (lab_id,child_order_id),
    CHECK ((state='approved')=(child_order_id IS NOT NULL))
);
CREATE INDEX IF NOT EXISTS warranty_claims_source ON warranty_claims(lab_id,original_order_id,created_at DESC);
-- The warranty FK is also the accounting link for zero-charge handoffs.
-- A separate order link keeps paid work out of warranty costs and privileges.
ALTER TABLE warranty_claims ADD COLUMN IF NOT EXISTS billable_order_id uuid;
DO $$ BEGIN
    IF NOT EXISTS(SELECT 1 FROM pg_constraint WHERE conrelid='warranty_claims'::regclass AND conname='claim_billable_link') THEN
        ALTER TABLE warranty_claims DROP CONSTRAINT IF EXISTS warranty_claims_state_check;
        ALTER TABLE warranty_claims ADD CONSTRAINT warranty_claims_state_check
            CHECK (state IN ('reported','approved','declined','billable')),
            ADD CONSTRAINT claim_billable_link CHECK ((state='billable')=(billable_order_id IS NOT NULL)
                AND billable_order_id IS DISTINCT FROM original_order_id),
            ADD FOREIGN KEY (lab_id,billable_order_id) REFERENCES orders(lab_id,id),
            ADD UNIQUE (lab_id,billable_order_id);
    END IF;
END $$;
-- Warranty deliveries transfer custody without creating even a zero-value charge.
CREATE TABLE IF NOT EXISTS warranty_handoff_items (
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    item_id bigint NOT NULL,
    handoff_id uuid NOT NULL,
    PRIMARY KEY (lab_id,order_id,item_id),
    FOREIGN KEY (lab_id,order_id,item_id) REFERENCES order_items(lab_id,order_id,id),
    FOREIGN KEY (lab_id,order_id,handoff_id) REFERENCES order_handoffs(lab_id,order_id,id),
    FOREIGN KEY (lab_id,order_id) REFERENCES warranty_claims(lab_id,child_order_id)
);
-- Under a readiness contract there may be a partial handoff before final QC,
-- or an invoice before any custody change. Store the two facts independently.
CREATE TABLE IF NOT EXISTS ready_handoff_items (
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    item_id bigint NOT NULL,
    handoff_id uuid NOT NULL,
    amount bigint NOT NULL CHECK (amount>0),
    PRIMARY KEY (lab_id,order_id,item_id),
    FOREIGN KEY (lab_id,order_id,item_id) REFERENCES order_items(lab_id,order_id,id),
    FOREIGN KEY (lab_id,order_id,handoff_id) REFERENCES order_handoffs(lab_id,order_id,id)
);
ALTER TABLE order_charges ADD COLUMN IF NOT EXISTS ready_at timestamptz;
ALTER TABLE order_charges ADD COLUMN IF NOT EXISTS ready_by uuid REFERENCES users(id);
ALTER TABLE order_charges ALTER COLUMN handoff_id DROP NOT NULL;
DO $$ BEGIN
    IF NOT EXISTS(SELECT 1 FROM pg_constraint WHERE conrelid='order_charges'::regclass
            AND conname='charge_origin') THEN
        ALTER TABLE order_charges ADD CONSTRAINT charge_origin CHECK (
            (handoff_id IS NOT NULL AND ready_at IS NULL AND ready_by IS NULL) OR
            (handoff_id IS NULL AND ready_at IS NOT NULL AND ready_by IS NOT NULL));
    END IF;
END $$;
CREATE OR REPLACE VIEW dental_charge_events AS
    SELECT c.lab_id,c.order_id,c.item_id,c.amount,c.handoff_id,
        COALESCE((c.ready_at AT TIME ZONE dental_zone(c.lab_id))::date,h.handed_on) AS charged_on,
        COALESCE(c.ready_at,h.created_at) AS entered_at,COALESCE(c.ready_by,h.author_id) AS author_id,
        CASE WHEN c.ready_at IS NULL THEN 'handoff' ELSE 'readiness' END AS kind
    FROM order_charges c LEFT JOIN order_handoffs h ON h.lab_id=c.lab_id AND h.order_id=c.order_id AND h.id=c.handoff_id;
CREATE TABLE IF NOT EXISTS free_handoff_items (
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    item_id bigint NOT NULL,
    handoff_id uuid NOT NULL,
    PRIMARY KEY (lab_id,order_id,item_id),
    FOREIGN KEY (lab_id,order_id,item_id) REFERENCES order_items(lab_id,order_id,id),
    FOREIGN KEY (lab_id,order_id,handoff_id) REFERENCES order_handoffs(lab_id,order_id,id)
);
CREATE OR REPLACE VIEW order_handoff_items AS
    SELECT lab_id,order_id,item_id,handoff_id,amount FROM order_charges WHERE handoff_id IS NOT NULL
    UNION ALL
    SELECT lab_id,order_id,item_id,handoff_id,amount FROM ready_handoff_items
    UNION ALL
    SELECT lab_id,order_id,item_id,handoff_id,0::bigint FROM warranty_handoff_items
    UNION ALL
    SELECT lab_id,order_id,item_id,handoff_id,0::bigint FROM free_handoff_items;
CREATE TABLE IF NOT EXISTS warranty_photos (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    claim_id uuid NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    jpeg_base64 text NOT NULL CHECK (length(jpeg_base64)<=1000000),
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (lab_id,claim_id) REFERENCES warranty_claims(lab_id,id)
);
CREATE INDEX IF NOT EXISTS warranty_photos_claim ON warranty_photos(lab_id,claim_id);
ALTER TABLE logistics_requests ADD COLUMN IF NOT EXISTS courier_id uuid REFERENCES users(id);
ALTER TABLE logistics_requests ADD COLUMN IF NOT EXISTS route_position integer CHECK (route_position>0);
ALTER TABLE logistics_requests ADD COLUMN IF NOT EXISTS arrived_at timestamptz;
ALTER TABLE logistics_requests ADD COLUMN IF NOT EXISTS route_stop_id uuid;
ALTER TABLE logistics_requests ADD COLUMN IF NOT EXISTS route_stop_from time;
ALTER TABLE logistics_requests ADD COLUMN IF NOT EXISTS route_stop_to time;
ALTER TABLE logistics_requests ADD COLUMN IF NOT EXISTS route_latitude numeric(10,7) CHECK (route_latitude BETWEEN -90 AND 90);
ALTER TABLE logistics_requests ADD COLUMN IF NOT EXISTS route_longitude numeric(10,7) CHECK (route_longitude BETWEEN -180 AND 180);
ALTER TABLE logistics_requests ADD COLUMN IF NOT EXISTS route_service_minutes integer CHECK (route_service_minutes BETWEEN 1 AND 120);
ALTER TABLE logistics_requests ADD COLUMN IF NOT EXISTS route_urgent boolean NOT NULL DEFAULT false;
ALTER TABLE logistics_requests ADD COLUMN IF NOT EXISTS route_confirmed_at timestamptz;
ALTER TABLE logistics_requests ADD COLUMN IF NOT EXISTS route_confirmed_by uuid REFERENCES users(id);
CREATE TABLE IF NOT EXISTS lab_routing_inputs (
    lab_id uuid PRIMARY KEY REFERENCES labs(id),
    latitude numeric(10,7) NOT NULL CHECK (latitude BETWEEN -90 AND 90),
    longitude numeric(10,7) NOT NULL CHECK (longitude BETWEEN -180 AND 180),
    service_minutes integer NOT NULL CHECK (service_minutes BETWEEN 1 AND 120),
    author_id uuid NOT NULL REFERENCES users(id),
    updated_at timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE IF NOT EXISTS courier_shift_inputs (
    lab_id uuid NOT NULL REFERENCES labs(id),
    courier_id uuid NOT NULL REFERENCES users(id),
    route_date date NOT NULL,
    window_from time NOT NULL,
    window_to time NOT NULL CHECK (window_to>window_from),
    start_latitude numeric(10,7) CHECK (start_latitude BETWEEN -90 AND 90),
    start_longitude numeric(10,7) CHECK (start_longitude BETWEEN -180 AND 180),
    finish_latitude numeric(10,7) CHECK (finish_latitude BETWEEN -90 AND 90),
    finish_longitude numeric(10,7) CHECK (finish_longitude BETWEEN -180 AND 180),
    author_id uuid NOT NULL REFERENCES users(id),
    updated_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lab_id,courier_id,route_date)
);
ALTER TABLE courier_shift_inputs ADD COLUMN IF NOT EXISTS capacity_units integer
    CHECK (capacity_units BETWEEN 1 AND 999999);
CREATE INDEX IF NOT EXISTS shipments_courier_load ON logistics_shipments(lab_id,holder_id) WHERE state='courier';
CREATE TABLE IF NOT EXISTS route_calculations (
    sequence bigserial PRIMARY KEY,
    id uuid NOT NULL UNIQUE DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL REFERENCES labs(id),
    courier_id uuid REFERENCES users(id),
    route_date date NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    fingerprint char(64) NOT NULL,
    state text NOT NULL DEFAULT 'queued' CHECK (state IN ('queued','running','ready','failed','stale')),
    result jsonb,
    lease_until timestamptz,
    created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS route_calculations_scope ON route_calculations(lab_id,route_date,courier_id,sequence DESC);
CREATE INDEX IF NOT EXISTS route_calculations_queue ON route_calculations(sequence) WHERE state='queued';
ALTER TABLE route_calculations ADD COLUMN IF NOT EXISTS provider_id text;
ALTER TABLE route_calculations ADD COLUMN IF NOT EXISTS provider_dispatches integer NOT NULL DEFAULT 0;
ALTER TABLE route_calculations ADD COLUMN IF NOT EXISTS provider_next_poll_at timestamptz;
ALTER TABLE route_calculations ADD COLUMN IF NOT EXISTS provider_token text;
ALTER TABLE route_calculations ADD COLUMN IF NOT EXISTS provider_attempts jsonb NOT NULL DEFAULT '[]'
    CHECK (jsonb_typeof(provider_attempts)='array');
ALTER TABLE route_calculations ADD COLUMN IF NOT EXISTS provider_review jsonb
    CHECK (jsonb_typeof(provider_review)='object');
CREATE INDEX IF NOT EXISTS route_unconfirmed_day ON route_calculations(lab_id,route_date)
    WHERE provider_dispatches>0 AND provider_id IS NULL AND provider_review IS NULL;
ALTER TABLE route_calculations ADD COLUMN IF NOT EXISTS published_revisions jsonb;
ALTER TABLE route_calculations ADD COLUMN IF NOT EXISTS replan_reasons jsonb NOT NULL DEFAULT '[]';
ALTER TABLE route_calculations ADD COLUMN IF NOT EXISTS available_at timestamptz NOT NULL DEFAULT now();
ALTER TABLE route_calculations ADD COLUMN IF NOT EXISTS input_ready boolean NOT NULL DEFAULT true;
ALTER TABLE route_calculations ADD COLUMN IF NOT EXISTS morning boolean NOT NULL DEFAULT false;
ALTER TABLE labs ADD COLUMN IF NOT EXISTS route_day_enabled boolean NOT NULL DEFAULT false;
ALTER TABLE labs ADD COLUMN IF NOT EXISTS route_day_revision integer NOT NULL DEFAULT 0;
ALTER TABLE labs ADD COLUMN IF NOT EXISTS route_day_changed_by uuid;
ALTER TABLE labs ADD COLUMN IF NOT EXISTS route_day_changed_at timestamptz;
ALTER TABLE labs ADD COLUMN IF NOT EXISTS route_day_result jsonb;
CREATE INDEX IF NOT EXISTS route_auto_days ON labs(id) WHERE route_day_enabled;
ALTER TABLE route_calculations ADD COLUMN IF NOT EXISTS input_exclusions jsonb NOT NULL DEFAULT '[]'
    CHECK (jsonb_typeof(input_exclusions)='array');
ALTER TABLE logistics_requests ADD COLUMN IF NOT EXISTS route_delay_until timestamptz;
INSERT INTO logistics_shipments(lab_id,request_id,number,contents,state,holder_id,holder_name)
SELECT r.lab_id,r.id,1,CASE r.kind WHEN 'pickup' THEN 'Слепок или модель' WHEN 'return' THEN 'Образцы' ELSE 'Изделия' END,
    CASE WHEN r.status='completed' THEN 'received'
        WHEN r.status='picked_up' OR (r.status='on_way' AND r.kind<>'pickup') THEN 'courier'
        WHEN r.status IN ('failed','canceled') THEN 'unknown' ELSE 'origin' END,
    CASE WHEN r.status='picked_up' OR (r.status='on_way' AND r.kind<>'pickup') THEN r.courier_id END,
    CASE WHEN r.status='picked_up' OR (r.status='on_way' AND r.kind<>'pickup') THEN r.courier ELSE '' END
FROM logistics_requests r WHERE NOT EXISTS(SELECT 1 FROM logistics_shipments s WHERE s.lab_id=r.lab_id AND s.request_id=r.id)
ON CONFLICT DO NOTHING;
CREATE INDEX IF NOT EXISTS logistics_courier_day ON logistics_requests(lab_id,courier_id,visit_date,route_position);
ALTER TABLE logistics_requests ADD COLUMN IF NOT EXISTS pickup_channel text CHECK (pickup_channel IN ('telegram','max'));
CREATE TABLE IF NOT EXISTS pickup_bot_codes (
    token_hash char(64) PRIMARY KEY,
    channel text NOT NULL CHECK (channel IN ('telegram','max')),
    root_id uuid NOT NULL REFERENCES users(id),
    expires_at timestamptz NOT NULL DEFAULT (now()+interval '10 minutes')
);
CREATE INDEX IF NOT EXISTS pickup_bot_codes_account ON pickup_bot_codes(root_id,channel);
CREATE TABLE IF NOT EXISTS pickup_bot_links (
    channel text NOT NULL CHECK (channel IN ('telegram','max')),
    external_id text NOT NULL,
    root_id uuid NOT NULL REFERENCES users(id),
    draft jsonb NOT NULL DEFAULT '{}',
    draft_expires_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (channel,external_id),
    UNIQUE(channel,root_id)
);
CREATE TABLE IF NOT EXISTS pickup_bot_updates (
    channel text NOT NULL CHECK (channel IN ('telegram','max')),
    event_key char(64) NOT NULL,
    reply text,
    reply_state text NOT NULL DEFAULT 'pending' CHECK (reply_state IN ('pending','sending','sent','unknown')),
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (channel,event_key)
);
ALTER TABLE pickup_bot_links ADD COLUMN IF NOT EXISTS last_event char(64);
ALTER TABLE pickup_bot_updates ADD COLUMN IF NOT EXISTS reply_context char(64);
ALTER TABLE pickup_bot_updates ADD COLUMN IF NOT EXISTS claimed_at timestamptz;
-- Preserve the delivery evidence for a request without the message, account or bot credentials.
CREATE TABLE IF NOT EXISTS pickup_bot_receipts (
    lab_id uuid NOT NULL,
    request_id uuid NOT NULL,
    channel text NOT NULL CHECK (channel IN ('telegram','max')),
    event_key char(64) NOT NULL,
    state text NOT NULL DEFAULT 'pending' CHECK (state IN ('pending','sending','sent','failed','unknown')),
    attempt integer NOT NULL DEFAULT 0 CHECK (attempt BETWEEN 0 AND 2),
    created_at timestamptz NOT NULL DEFAULT statement_timestamp(),
    changed_at timestamptz NOT NULL DEFAULT statement_timestamp(),
    issue text CHECK (issue IN ('obsolete','connect','uncertain','disabled')),
    reviewed_at timestamptz,
    reviewed_by uuid,
    decision text CHECK (decision IN ('received','informed')),
    PRIMARY KEY (lab_id,request_id),
    UNIQUE(channel,event_key),
    FOREIGN KEY (lab_id,request_id) REFERENCES logistics_requests(lab_id,id),
    FOREIGN KEY (lab_id,reviewed_by) REFERENCES users(lab_id,id),
    CHECK ((decision IS NULL)=(reviewed_at IS NULL) AND (reviewed_at IS NULL)=(reviewed_by IS NULL))
);
CREATE INDEX IF NOT EXISTS pickup_bot_receipts_recency ON pickup_bot_receipts(lab_id,changed_at DESC);
CREATE TABLE IF NOT EXISTS courier_route_versions (
    lab_id uuid NOT NULL REFERENCES labs(id),
    courier_id uuid NOT NULL REFERENCES users(id),
    visit_date date NOT NULL,
    revision integer NOT NULL CHECK (revision>0),
    points jsonb NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lab_id,courier_id,visit_date,revision)
);
ALTER TABLE courier_route_versions ADD COLUMN IF NOT EXISTS courier_name text NOT NULL DEFAULT '';
ALTER TABLE courier_route_versions ADD COLUMN IF NOT EXISTS forecast jsonb;
ALTER TABLE courier_route_versions ADD COLUMN IF NOT EXISTS load_plan jsonb;
CREATE TABLE IF NOT EXISTS courier_marks (
    lab_id uuid NOT NULL,
    courier_id uuid NOT NULL,
    request_key uuid NOT NULL,
    visit_id uuid NOT NULL,
    visit_date date NOT NULL,
    revision integer NOT NULL,
    step text NOT NULL CHECK (step IN ('depart','arrive','deliver','collect','problem','delay')),
    marked_at timestamptz NOT NULL,
    received_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    details jsonb NOT NULL,
    conflict text,
    closed_by uuid REFERENCES users(id),
    closed_at timestamptz,
    resolution text,
    PRIMARY KEY (courier_id,request_key),
    FOREIGN KEY (lab_id,visit_id) REFERENCES logistics_requests(lab_id,id),
    FOREIGN KEY (lab_id,courier_id,visit_date,revision)
        REFERENCES courier_route_versions(lab_id,courier_id,visit_date,revision),
    CHECK ((closed_at IS NULL AND closed_by IS NULL AND resolution IS NULL)
        OR (conflict IS NOT NULL AND closed_at IS NOT NULL AND closed_by IS NOT NULL AND resolution IS NOT NULL))
);
CREATE INDEX IF NOT EXISTS courier_marks_review ON courier_marks(lab_id,received_at)
    WHERE conflict IS NOT NULL AND closed_at IS NULL;
CREATE INDEX IF NOT EXISTS courier_marks_visit ON courier_marks(lab_id,visit_id,received_at);
DO $$ BEGIN
    IF EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='courier_marks'::regclass
            AND conname='courier_marks_step_check' AND pg_get_constraintdef(oid) NOT LIKE '%incident%') THEN
        ALTER TABLE courier_marks DROP CONSTRAINT courier_marks_step_check;
        ALTER TABLE courier_marks ADD CONSTRAINT courier_marks_step_check
            CHECK (step IN ('depart','arrive','deliver','collect','problem','delay','incident'));
    END IF;
END $$;
CREATE TABLE IF NOT EXISTS finance_period_events (
    id bigserial PRIMARY KEY,
    lab_id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    through_on date NOT NULL,
    reopens_id bigint UNIQUE,
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    reason text NOT NULL CHECK (length(trim(reason)) BETWEEN 1 AND 500),
    snapshot jsonb NOT NULL,
    UNIQUE (lab_id,clinic_id,id),
    FOREIGN KEY (lab_id,clinic_id) REFERENCES clinics(lab_id,id),
    FOREIGN KEY (lab_id,clinic_id,reopens_id) REFERENCES finance_period_events(lab_id,clinic_id,id),
    CHECK (extract(day FROM through_on+1)=1)
);
CREATE INDEX IF NOT EXISTS finance_period_history ON finance_period_events(lab_id,clinic_id,id DESC);
CREATE INDEX IF NOT EXISTS logistics_events_request_sequence ON logistics_events(lab_id,request_id,id);
CREATE TABLE IF NOT EXISTS cad_series (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    title text NOT NULL,
    format text NOT NULL CHECK (format IN ('stl','ply','obj')),
    current_version integer NOT NULL DEFAULT 0 CHECK (current_version BETWEEN 0 AND 20),
    FOREIGN KEY (lab_id,order_id) REFERENCES orders(lab_id,id),
    UNIQUE (lab_id,id)
);
CREATE UNIQUE INDEX IF NOT EXISTS cad_series_title ON cad_series(lab_id,order_id,lower(title),format);
-- One incoming set can predate an order. Originals stay in the same private
-- version store, with the same quota and the same backup manifest.
CREATE TABLE IF NOT EXISTS scan_messages (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL REFERENCES labs(id),
    clinic_id uuid NOT NULL,
    branch_id uuid,
    doctor_id uuid,
    channel text NOT NULL CHECK (channel IN ('mail','whatsapp','manual')),
    sender text NOT NULL,
    assignment text NOT NULL DEFAULT '',
    source_url text NOT NULL DEFAULT '',
    expired boolean NOT NULL DEFAULT false,
    manifest jsonb NOT NULL CHECK (jsonb_typeof(manifest)='array' AND jsonb_array_length(manifest)<=20),
    fingerprint text,
    revision uuid NOT NULL DEFAULT gen_random_uuid(),
    created_at timestamptz NOT NULL DEFAULT now(),
    author_id uuid NOT NULL REFERENCES users(id),
    order_id uuid,
    accepted_by uuid REFERENCES users(id),
    accepted_at timestamptz,
    FOREIGN KEY (lab_id,clinic_id) REFERENCES clinics(lab_id,id),
    FOREIGN KEY (lab_id,clinic_id,branch_id) REFERENCES clinic_branches(lab_id,clinic_id,id),
    FOREIGN KEY (lab_id,clinic_id,doctor_id) REFERENCES clinic_doctors(lab_id,clinic_id,id),
    FOREIGN KEY (lab_id,order_id) REFERENCES orders(lab_id,id),
    UNIQUE(lab_id,id), UNIQUE(lab_id,order_id), UNIQUE(lab_id,fingerprint),
    CHECK ((order_id IS NULL)=(accepted_by IS NULL) AND (order_id IS NULL)=(accepted_at IS NULL))
);
CREATE INDEX IF NOT EXISTS scan_messages_queue ON scan_messages(lab_id,created_at DESC);
CREATE TABLE IF NOT EXISTS scan_message_keys (
    lab_id uuid NOT NULL,
    message_id uuid NOT NULL,
    channel text NOT NULL,
    source_key text NOT NULL,
    PRIMARY KEY (lab_id,channel,source_key),
    FOREIGN KEY (lab_id,message_id) REFERENCES scan_messages(lab_id,id)
);
ALTER TABLE cad_series ADD COLUMN IF NOT EXISTS incoming_id uuid;
DO $$ BEGIN
    IF NOT EXISTS(SELECT 1 FROM pg_constraint WHERE conrelid='cad_series'::regclass AND conname='cad_series_incoming_scope') THEN
        ALTER TABLE cad_series ADD CONSTRAINT cad_series_incoming_scope FOREIGN KEY (lab_id,incoming_id) REFERENCES scan_messages(lab_id,id);
        ALTER TABLE cad_series ADD CONSTRAINT cad_series_source CHECK (order_id IS NOT NULL OR incoming_id IS NOT NULL);
        ALTER TABLE cad_series ALTER COLUMN order_id DROP NOT NULL;
    END IF;
END $$;
CREATE UNIQUE INDEX IF NOT EXISTS cad_incoming_title ON cad_series(lab_id,incoming_id,lower(title),format) WHERE incoming_id IS NOT NULL;
CREATE TABLE IF NOT EXISTS cad_versions (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    series_id uuid NOT NULL,
    version integer NOT NULL CHECK (version BETWEEN 1 AND 20),
    bytes integer NOT NULL CONSTRAINT cad_versions_file_size CHECK (bytes BETWEEN 1 AND 104857600),
    sha256 text NOT NULL,
    decision text NOT NULL DEFAULT 'pending' CHECK (decision IN ('pending','approved','rejected')),
    decision_note text NOT NULL DEFAULT '',
    uploaded_at timestamptz NOT NULL DEFAULT now(),
    author_id uuid NOT NULL REFERENCES users(id),
    decided_at timestamptz,
    decided_by uuid REFERENCES users(id),
    FOREIGN KEY (lab_id,series_id) REFERENCES cad_series(lab_id,id),
    UNIQUE (lab_id,series_id,version),
    UNIQUE (lab_id,series_id,sha256)
);
ALTER TABLE cad_versions DROP CONSTRAINT IF EXISTS cad_versions_bytes_check;
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='cad_versions'::regclass AND conname='cad_versions_file_size') THEN
        ALTER TABLE cad_versions ADD CONSTRAINT cad_versions_file_size CHECK (bytes BETWEEN 1 AND 104857600);
    END IF;
END $$;
ALTER TABLE production_tasks ADD COLUMN IF NOT EXISTS source_snapshot jsonb;
ALTER TABLE cad_versions ADD COLUMN IF NOT EXISTS applied_items jsonb;
ALTER TABLE cad_versions ADD COLUMN IF NOT EXISTS review_items jsonb
    CHECK (review_items IS NULL OR (jsonb_typeof(review_items)='array' AND jsonb_array_length(review_items)>0));
ALTER TABLE cad_versions ADD COLUMN IF NOT EXISTS scoped_by uuid REFERENCES users(id);
ALTER TABLE cad_versions ADD COLUMN IF NOT EXISTS scoped_at timestamptz;
ALTER TABLE cad_versions ADD COLUMN IF NOT EXISTS scope_note text;
CREATE UNIQUE INDEX IF NOT EXISTS cad_series_order_scope ON cad_series(lab_id,order_id,id);
CREATE UNIQUE INDEX IF NOT EXISTS cad_version_series_scope ON cad_versions(lab_id,series_id,id);
CREATE TABLE IF NOT EXISTS cad_item_sources (
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    item_id bigint NOT NULL,
    series_id uuid NOT NULL,
    version_id uuid,
    PRIMARY KEY (lab_id,item_id,series_id),
    FOREIGN KEY (lab_id,order_id,item_id) REFERENCES order_items(lab_id,order_id,id) ON DELETE CASCADE,
    FOREIGN KEY (lab_id,order_id,series_id) REFERENCES cad_series(lab_id,order_id,id),
    FOREIGN KEY (lab_id,series_id,version_id) REFERENCES cad_versions(lab_id,series_id,id)
);
CREATE OR REPLACE FUNCTION dental_resolved_cad_sources(scope_lab uuid,target_order uuid,target_item bigint)
RETURNS TABLE(series_id uuid,version_id uuid) LANGUAGE sql STABLE AS $$
    SELECT s.id,approved.id FROM cad_series s
    LEFT JOIN cad_versions latest
        ON latest.lab_id=s.lab_id AND latest.series_id=s.id AND latest.version=s.current_version
    LEFT JOIN LATERAL (
        SELECT v.id FROM cad_versions v
        WHERE v.lab_id=s.lab_id AND v.series_id=s.id AND v.version<=s.current_version AND v.decision='approved'
        ORDER BY v.version DESC LIMIT 1
    ) approved ON latest.decision IN ('approved','rejected') OR (
        target_item IS NOT NULL AND latest.decision='pending' AND latest.review_items IS NOT NULL
        AND NOT (latest.review_items @> jsonb_build_array(target_item::text)))
    WHERE s.lab_id=scope_lab AND s.order_id=target_order
$$;
-- Whole-order actions still need every series to be resolved.
CREATE OR REPLACE FUNCTION dental_cad_series_sources(scope_lab uuid,target_order uuid)
RETURNS TABLE(series_id uuid,version_id uuid) LANGUAGE sql STABLE AS $$
    SELECT * FROM dental_resolved_cad_sources(scope_lab,target_order,NULL)
$$;
CREATE OR REPLACE FUNCTION dental_cad_blocked(scope_lab uuid,target_order uuid,target_item bigint)
RETURNS boolean LANGUAGE sql STABLE AS $$
    SELECT EXISTS(SELECT 1 FROM dental_resolved_cad_sources(scope_lab,target_order,target_item) s WHERE s.version_id IS NULL)
$$;
CREATE OR REPLACE FUNCTION dental_source_ready(scope_lab uuid,target_order uuid,manual_reference text)
RETURNS boolean LANGUAGE sql STABLE AS $$
    SELECT COALESCE(bool_and(source.version_id IS NOT NULL),manual_reference<>'')
    FROM dental_cad_series_sources(scope_lab,target_order) source
$$;
CREATE OR REPLACE FUNCTION dental_item_cad_versions(scope_lab uuid,target_order uuid,target_item bigint)
RETURNS TABLE(id uuid,title text,format text,version integer) LANGUAGE sql STABLE AS $$
    SELECT v.id,s.title,s.format,v.version FROM dental_resolved_cad_sources(scope_lab,target_order,target_item) source
    JOIN cad_series s ON s.id=source.series_id AND s.lab_id=scope_lab AND s.order_id=target_order
    LEFT JOIN cad_item_sources a
        ON a.lab_id=s.lab_id AND a.order_id=s.order_id AND a.series_id=s.id AND a.item_id=target_item
    JOIN cad_versions v ON v.lab_id=s.lab_id AND v.series_id=s.id AND v.decision='approved'
        AND v.id=CASE WHEN a.item_id IS NULL THEN source.version_id ELSE a.version_id END
    ORDER BY s.title,s.id
$$;
CREATE OR REPLACE FUNCTION dental_item_source_ready(scope_lab uuid,target_order uuid,target_item bigint,manual_reference text)
RETURNS boolean LANGUAGE sql STABLE AS $$
    SELECT NOT dental_cad_blocked(scope_lab,target_order,target_item)
        AND (COALESCE(manual_reference,'')<>'' OR EXISTS(SELECT 1 FROM dental_item_cad_versions(scope_lab,target_order,target_item)))
$$;
ALTER TABLE users ADD COLUMN IF NOT EXISTS notify_messages boolean NOT NULL DEFAULT true;
CREATE TABLE IF NOT EXISTS notifications (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL REFERENCES labs(id),
    user_id uuid NOT NULL REFERENCES users(id),
    type text NOT NULL,
    event_key text NOT NULL,
    target text NOT NULL,
    reference_id uuid NOT NULL,
    route_date date,
    deliver_at timestamptz NOT NULL DEFAULT now(),
    read_at timestamptz,
    UNIQUE (lab_id,user_id,event_key)
);
CREATE INDEX IF NOT EXISTS notifications_user_date ON notifications(lab_id,user_id,deliver_at DESC,id DESC);
CREATE INDEX IF NOT EXISTS notifications_unread ON notifications(lab_id,user_id,deliver_at) WHERE read_at IS NULL;

-- A lead follows the entire case. Task assignment and pay are independent.

-- A shift ends only on acceptance. Each boundary stores the total active
-- timer reading so adjacent intervals telescope even across overlapping pauses.
CREATE TABLE IF NOT EXISTS production_shift_requests (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    task_id uuid NOT NULL,
    from_id uuid NOT NULL,
    to_id uuid NOT NULL,
    from_name text NOT NULL,
    to_name text NOT NULL,
    revision integer NOT NULL,
    note text NOT NULL CHECK (length(note) BETWEEN 1 AND 300),
    share_bp integer CHECK (share_bp BETWEEN 1 AND 9999),
    rate_id bigint,
    requested_by uuid NOT NULL,
    requested_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    outcome text NOT NULL DEFAULT 'pending' CHECK (outcome IN ('pending','accepted','declined','withdrawn')),
    resolved_by uuid,
    resolved_at timestamptz,
    response text NOT NULL DEFAULT '',
    elapsed_seconds bigint CHECK (elapsed_seconds>=0),
    CHECK (from_id<>to_id AND (share_bp IS NULL)=(rate_id IS NULL)),
    CHECK ((outcome='pending')=(resolved_at IS NULL) AND (resolved_at IS NULL)=(resolved_by IS NULL)),
    CHECK ((outcome='accepted')=(elapsed_seconds IS NOT NULL)),
    FOREIGN KEY(lab_id,order_id,task_id) REFERENCES production_tasks(lab_id,order_id,id),
    FOREIGN KEY(lab_id,from_id) REFERENCES users(lab_id,id),
    FOREIGN KEY(lab_id,to_id) REFERENCES users(lab_id,id),
    FOREIGN KEY(lab_id,requested_by) REFERENCES users(lab_id,id),
    FOREIGN KEY(lab_id,resolved_by) REFERENCES users(lab_id,id),
    FOREIGN KEY(lab_id,from_id,rate_id) REFERENCES piecework_rates(lab_id,technician_id,id)
);
CREATE UNIQUE INDEX IF NOT EXISTS production_shift_open ON production_shift_requests(lab_id,task_id) WHERE outcome='pending';
CREATE UNIQUE INDEX IF NOT EXISTS production_shift_once ON production_shift_requests(lab_id,task_id,revision) WHERE outcome='accepted';
CREATE INDEX IF NOT EXISTS production_shift_inbox ON production_shift_requests(lab_id,to_id) WHERE outcome='pending';
CREATE INDEX IF NOT EXISTS production_shift_history ON production_shift_requests(lab_id,task_id,requested_at);

-- A machine can keep working while its technician is waiting. The name
-- and the cost basis are pinned at start, independently of later rule edits.
ALTER TABLE production_tasks ADD COLUMN IF NOT EXISTS equipment_name text;
ALTER TABLE production_tasks ADD COLUMN IF NOT EXISTS equipment_seconds bigint CHECK (equipment_seconds>=0);
CREATE TABLE IF NOT EXISTS equipment_intervals (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    task_id uuid NOT NULL,
    station_key text NOT NULL CHECK(length(station_key)>0),
    started_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    started_by uuid NOT NULL,
    start_kind text NOT NULL CHECK(start_kind IN ('start','resume','shift','manual')),
    ended_at timestamptz,
    ended_by uuid,
    end_kind text CHECK(end_kind IN ('finish','release','pause','cancel')),
    CHECK (ended_at IS NULL OR ended_at>=started_at),
    CHECK ((ended_at IS NULL)=(ended_by IS NULL) AND (ended_at IS NULL)=(end_kind IS NULL)),
    FOREIGN KEY(lab_id,order_id,task_id) REFERENCES production_tasks(lab_id,order_id,id),
    FOREIGN KEY(lab_id,started_by) REFERENCES users(lab_id,id),
    FOREIGN KEY(lab_id,ended_by) REFERENCES users(lab_id,id)
);
CREATE UNIQUE INDEX IF NOT EXISTS equipment_station_busy ON equipment_intervals(lab_id,station_key) WHERE ended_at IS NULL;
CREATE UNIQUE INDEX IF NOT EXISTS equipment_task_busy ON equipment_intervals(lab_id,task_id) WHERE ended_at IS NULL;
CREATE INDEX IF NOT EXISTS equipment_history ON equipment_intervals(lab_id,task_id,started_at DESC);

-- A packing list does not transfer custody or create a receivable.
CREATE TABLE IF NOT EXISTS packing_lists (
    lab_id uuid NOT NULL REFERENCES labs(id),
    id uuid NOT NULL DEFAULT gen_random_uuid(),
    number integer NOT NULL CHECK (number>0),
    author_id uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (lab_id,id),
    UNIQUE (lab_id,number),
    FOREIGN KEY (lab_id,author_id) REFERENCES users(lab_id,id)
);
CREATE TABLE IF NOT EXISTS packing_places (
    lab_id uuid NOT NULL,
    list_id uuid NOT NULL,
    position integer NOT NULL CHECK (position>0),
    id uuid NOT NULL DEFAULT gen_random_uuid(),
    order_id uuid NOT NULL,
    item_id bigint NOT NULL,
    checked_at timestamptz NOT NULL,
    request_id uuid,
    removed_at timestamptz,
    removed_by uuid,
    PRIMARY KEY (lab_id,id),
    UNIQUE (lab_id,list_id,position),
    UNIQUE (lab_id,list_id,item_id),
    FOREIGN KEY (lab_id,list_id) REFERENCES packing_lists(lab_id,id),
    FOREIGN KEY (lab_id,order_id,item_id) REFERENCES order_items(lab_id,order_id,id),
    FOREIGN KEY (lab_id,request_id,order_id) REFERENCES logistics_requests(lab_id,id,order_id),
    FOREIGN KEY (lab_id,request_id,id) REFERENCES logistics_shipments(lab_id,request_id,id),
    FOREIGN KEY (lab_id,removed_by) REFERENCES users(lab_id,id),
    CHECK ((removed_at IS NULL)=(removed_by IS NULL) AND (removed_at IS NULL OR request_id IS NULL))
);
CREATE UNIQUE INDEX IF NOT EXISTS current_pickup_place ON packing_places(lab_id,item_id,checked_at)
    WHERE removed_at IS NULL AND request_id IS NULL;
CREATE INDEX IF NOT EXISTS packing_places_order ON packing_places(lab_id,order_id,item_id);
CREATE OR REPLACE VIEW dental_pickup_places AS
    SELECT p.* FROM packing_places p JOIN order_items i ON i.lab_id=p.lab_id AND i.order_id=p.order_id AND i.id=p.item_id
    JOIN orders o ON o.lab_id=p.lab_id AND o.id=p.order_id
    WHERE p.request_id IS NULL AND p.removed_at IS NULL AND i.quality_checked_at=p.checked_at
        AND i.canceled_at IS NULL AND o.status IN ('production','quality','ready') AND o.handover_mode='self'
        AND NOT EXISTS(SELECT 1 FROM order_handoff_items h WHERE h.lab_id=p.lab_id AND h.order_id=p.order_id AND h.item_id=p.item_id);
CREATE TABLE IF NOT EXISTS order_lead_history (
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    revision integer NOT NULL CHECK (revision>0),
    technician_id uuid,
    lead_name text,
    changed_by uuid NOT NULL,
    changed_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    reason text NOT NULL DEFAULT '',
    CHECK ((technician_id IS NULL)=(lead_name IS NULL)),
    PRIMARY KEY (lab_id,order_id,revision),
    FOREIGN KEY (lab_id,order_id) REFERENCES orders(lab_id,id),
    FOREIGN KEY (lab_id,technician_id) REFERENCES users(lab_id,id),
    FOREIGN KEY (lab_id,changed_by) REFERENCES users(lab_id,id)
);
CREATE INDEX IF NOT EXISTS order_leads_by_technician ON order_lead_history(lab_id,technician_id,order_id,revision);
CREATE OR REPLACE VIEW dental_order_leads AS
    SELECT h.* FROM order_lead_history h WHERE NOT EXISTS(
        SELECT 1 FROM order_lead_history n WHERE n.lab_id=h.lab_id AND n.order_id=h.order_id AND n.revision>h.revision);

-- A question belongs to one order and one authorised clinic profile. General
-- chat messages and file uploads are never treated as a response to it.
CREATE TABLE IF NOT EXISTS order_clarifications (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    requested_by uuid NOT NULL REFERENCES users(id),
    recipient_id uuid REFERENCES users(id),
    recipient_name text NOT NULL,
    question text NOT NULL CHECK (length(question) BETWEEN 1 AND 1000),
    required_fields jsonb NOT NULL CHECK (jsonb_typeof(required_fields)='array'),
    requested_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    state text NOT NULL DEFAULT 'waiting' CHECK (state IN ('waiting','answered','recorded','withdrawn')),
    resolved_by uuid REFERENCES users(id),
    resolved_at timestamptz,
    comment text NOT NULL DEFAULT '' CHECK (length(comment)<=1000),
    answers jsonb NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(answers)='array'),
    FOREIGN KEY(lab_id,order_id) REFERENCES orders(lab_id,id),
    CHECK ((state='waiting' AND resolved_at IS NULL AND resolved_by IS NULL)
        OR (state<>'waiting' AND resolved_at IS NOT NULL AND resolved_by IS NOT NULL)),
    CHECK (state='recorded' OR recipient_id IS NOT NULL),
    CHECK (state<>'answered' OR recipient_id=resolved_by)
);
CREATE UNIQUE INDEX IF NOT EXISTS order_clarifications_pending ON order_clarifications(lab_id,order_id) WHERE state='waiting';
CREATE INDEX IF NOT EXISTS order_clarifications_history ON order_clarifications(lab_id,order_id,requested_at DESC,id DESC);

-- Rules are opt-in. A wait keeps the rule under which it started.
CREATE TABLE IF NOT EXISTS order_wait_rules (
    lab_id uuid NOT NULL REFERENCES labs(id),
    kind text NOT NULL CHECK (kind IN ('question','cad','stock')),
    revision integer NOT NULL CHECK (revision>0),
    lead_id uuid REFERENCES users(id),
    backup_id uuid REFERENCES users(id),
    minutes integer CHECK (minutes BETWEEN 1 AND 43200),
    changed_by uuid NOT NULL REFERENCES users(id),
    changed_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (lab_id,kind,revision),
    CHECK ((lead_id IS NULL AND backup_id IS NULL AND minutes IS NULL) OR
        (lead_id IS NOT NULL AND backup_id IS NOT NULL AND minutes IS NOT NULL AND lead_id<>backup_id))
);
CREATE TABLE IF NOT EXISTS order_waits (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    kind text NOT NULL,
    source_id uuid NOT NULL,
    revision integer NOT NULL,
    detail text NOT NULL,
    opened_at timestamptz NOT NULL,
    deadline timestamptz NOT NULL,
    closed_at timestamptz,
    closed_reason text,
    FOREIGN KEY (lab_id,order_id) REFERENCES orders(lab_id,id),
    FOREIGN KEY (lab_id,kind,revision) REFERENCES order_wait_rules(lab_id,kind,revision),
    CHECK (deadline>opened_at AND (closed_at IS NULL)=(closed_reason IS NULL))
);
CREATE UNIQUE INDEX IF NOT EXISTS order_wait_one ON order_waits(lab_id,order_id,kind,source_id) WHERE closed_at IS NULL;
CREATE INDEX IF NOT EXISTS order_wait_history ON order_waits(lab_id,order_id,opened_at DESC);
ALTER TABLE notifications ADD COLUMN IF NOT EXISTS wait_id uuid;
CREATE INDEX IF NOT EXISTS order_wait_extra_material ON production_task_supplies(lab_id,order_id)
    WHERE reserved_quantity<required_quantity;
CREATE INDEX IF NOT EXISTS order_wait_base_material ON production_tasks(lab_id,order_id)
    WHERE finished_at IS NULL AND reserved_quantity<required_quantity;
CREATE INDEX IF NOT EXISTS order_wait_pending_version ON cad_versions(lab_id,series_id,version) WHERE decision='pending';
CREATE TABLE IF NOT EXISTS support_operators (
    user_id uuid PRIMARY KEY REFERENCES users(id),
    granted_at timestamptz NOT NULL DEFAULT now(),
    revoked_at timestamptz
);
CREATE TABLE IF NOT EXISTS support_tickets (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL REFERENCES labs(id),
    requester_id uuid NOT NULL REFERENCES users(id),
    subject text NOT NULL CHECK (length(subject) BETWEEN 1 AND 160),
    state text NOT NULL DEFAULT 'open' CHECK (state IN ('open','answered','closed')),
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS support_tickets_requester ON support_tickets(lab_id,requester_id,updated_at DESC,id);
CREATE INDEX IF NOT EXISTS support_tickets_queue ON support_tickets(state,updated_at DESC,id);
CREATE TABLE IF NOT EXISTS support_messages (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    ticket_id uuid NOT NULL REFERENCES support_tickets(id),
    author_id uuid NOT NULL REFERENCES users(id),
    side text NOT NULL CHECK (side IN ('requester','operator')),
    body text NOT NULL CHECK (length(body)<=3000),
    created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS support_messages_ticket ON support_messages(ticket_id,id DESC);
CREATE TABLE IF NOT EXISTS support_photos (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    message_id bigint NOT NULL REFERENCES support_messages(id),
    position smallint NOT NULL CHECK (position BETWEEN 0 AND 2),
    jpeg_base64 text NOT NULL CHECK (length(jpeg_base64)<=1000000),
    UNIQUE (message_id,position)
);
CREATE TABLE IF NOT EXISTS support_audit (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    operator_id uuid NOT NULL REFERENCES users(id),
    ticket_id uuid REFERENCES support_tickets(id),
    action text NOT NULL CHECK (action IN ('grant','revoke','queue','read','photo','reply','close','reopen')),
    occurred_at timestamptz NOT NULL DEFAULT now()
);
ALTER TABLE support_audit DROP CONSTRAINT IF EXISTS support_audit_action_check;
ALTER TABLE support_audit ADD CONSTRAINT support_audit_action_check CHECK (action IN (
    'grant','revoke','queue','read','photo','reply','close','reopen',
    'operations_overview','operations_labs','operations_audit'
));
CREATE UNIQUE INDEX IF NOT EXISTS orders_clinic_scope ON orders(lab_id,clinic_id,id);
CREATE TABLE IF NOT EXISTS clinic_messages (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    lab_id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    order_id uuid,
    body text NOT NULL CHECK (length(body) BETWEEN 1 AND 3000),
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (lab_id,clinic_id,id),
    FOREIGN KEY (lab_id,clinic_id) REFERENCES clinics(lab_id,id),
    FOREIGN KEY (lab_id,clinic_id,order_id) REFERENCES orders(lab_id,clinic_id,id)
);
CREATE TABLE IF NOT EXISTS clinic_chat_reads (
    lab_id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    user_id uuid NOT NULL REFERENCES users(id),
    last_read_id bigint NOT NULL,
    PRIMARY KEY (lab_id,clinic_id,user_id),
    FOREIGN KEY (lab_id,clinic_id,last_read_id) REFERENCES clinic_messages(lab_id,clinic_id,id)
);
DO $$ BEGIN
    IF NOT EXISTS(SELECT 1 FROM pg_constraint WHERE conrelid='clinic_messages'::regclass AND conname='clinic_message_text_length') THEN
        ALTER TABLE clinic_messages DROP CONSTRAINT IF EXISTS clinic_messages_body_check;
        ALTER TABLE clinic_messages ADD CONSTRAINT clinic_message_text_length CHECK (length(body)<=3000);
    END IF;
END $$;
CREATE UNIQUE INDEX IF NOT EXISTS messages_lab_scope ON messages(lab_id,id);
CREATE UNIQUE INDEX IF NOT EXISTS clinic_messages_lab_scope ON clinic_messages(lab_id,id);
-- A bank receipt remains one credit even when it pays several handed-over items.
ALTER TABLE clinic_advances ADD COLUMN IF NOT EXISTS received_on date;
ALTER TABLE clinic_advances ADD COLUMN IF NOT EXISTS method text;
ALTER TABLE clinic_advances ADD COLUMN IF NOT EXISTS note text;
ALTER TABLE clinic_advances ADD COLUMN IF NOT EXISTS payment_purpose jsonb;
ALTER TABLE clinic_advances ADD COLUMN IF NOT EXISTS request_hash text;
CREATE UNIQUE INDEX IF NOT EXISTS receipt_order_payer ON orders(lab_id,clinic_id,id);
CREATE TABLE IF NOT EXISTS order_payment_allocations (
    lab_id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    advance_id uuid NOT NULL,
    order_id uuid NOT NULL,
    item_id bigint NOT NULL,
    id uuid NOT NULL DEFAULT gen_random_uuid(),
    amount bigint NOT NULL CHECK (amount BETWEEN 1 AND 1000000000),
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lab_id,clinic_id,id),
    FOREIGN KEY (lab_id,clinic_id,advance_id) REFERENCES clinic_advances(lab_id,clinic_id,id),
    FOREIGN KEY (lab_id,clinic_id,order_id) REFERENCES orders(lab_id,clinic_id,id),
    FOREIGN KEY (lab_id,order_id,item_id) REFERENCES order_charges(lab_id,order_id,item_id)
);
CREATE INDEX IF NOT EXISTS receipt_by_charge ON order_payment_allocations(lab_id,order_id,item_id);
CREATE INDEX IF NOT EXISTS receipt_by_advance ON order_payment_allocations(lab_id,clinic_id,advance_id);
-- Internal collection history, deliberately separate from receipts and ledger events.
CREATE TABLE IF NOT EXISTS charge_followups (
    lab_id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    order_id uuid NOT NULL,
    item_id bigint NOT NULL,
    revision integer NOT NULL CHECK (revision>0),
    disputed boolean NOT NULL,
    expectation text NOT NULL CHECK (expectation IN ('none','promised','transit')),
    expected_on date,
    expected_amount bigint,
    outstanding bigint NOT NULL CHECK (outstanding>=0),
    effective bigint NOT NULL CHECK (effective>=0),
    note text NOT NULL CHECK (length(trim(note)) BETWEEN 1 AND 600),
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lab_id,order_id,item_id,revision),
    FOREIGN KEY (lab_id,clinic_id,order_id) REFERENCES orders(lab_id,clinic_id,id),
    FOREIGN KEY (lab_id,order_id,item_id) REFERENCES order_charges(lab_id,order_id,item_id),
    CHECK ((expectation='none' AND expected_on IS NULL AND expected_amount IS NULL)
        OR (expectation<>'none' AND expected_on IS NOT NULL AND expected_amount IS NOT NULL
            AND expected_amount BETWEEN 1 AND outstanding))
);
CREATE TABLE IF NOT EXISTS order_allocation_reversals (
    lab_id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    allocation_id uuid NOT NULL,
    reason text NOT NULL CHECK (length(trim(reason))>0),
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lab_id,clinic_id,allocation_id),
    FOREIGN KEY (lab_id,clinic_id,allocation_id) REFERENCES order_payment_allocations(lab_id,clinic_id,id)
);
CREATE TABLE IF NOT EXISTS clinic_receipt_voids (
    lab_id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    advance_id uuid NOT NULL,
    reason text NOT NULL CHECK (length(trim(reason))>0),
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lab_id,clinic_id,advance_id),
    FOREIGN KEY (lab_id,clinic_id,advance_id) REFERENCES clinic_advances(lab_id,clinic_id,id)
);
CREATE OR REPLACE VIEW dental_open_allocations AS
    SELECT x.* FROM order_payment_allocations x
    WHERE NOT EXISTS (SELECT 1 FROM order_allocation_reversals r
        WHERE r.lab_id=x.lab_id AND r.clinic_id=x.clinic_id AND r.allocation_id=x.id);
-- A released coverage row is still part of the issued document's history.
-- Only active coverage has to be unique. Keep every correction tied to its
-- original invoice and order, even after the order is billed again.
DO $$ BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid='documents'::regclass
            AND attname='cancelled_at' AND NOT attisdropped) THEN
        ALTER TABLE documents ADD COLUMN cancelled_at timestamptz;
        CREATE UNIQUE INDEX documents_active_kind ON documents(lab_id,order_id,kind)
            WHERE handoff_id IS NULL AND cancelled_at IS NULL;
        DROP INDEX documents_order_kind;
        ALTER TABLE period_invoice_orders ADD COLUMN retired_by uuid;
        ALTER TABLE period_invoice_orders ADD FOREIGN KEY (lab_id,retired_by) REFERENCES documents(lab_id,id);
        ALTER TABLE invoice_corrections DROP CONSTRAINT IF EXISTS invoice_corrections_lab_id_order_id_fkey;
        ALTER TABLE invoice_corrections ADD CONSTRAINT correction_order FOREIGN KEY (lab_id,order_id) REFERENCES orders(lab_id,id);
        CREATE UNIQUE INDEX invoice_current_order ON period_invoice_orders(lab_id,order_id) WHERE retired_by IS NULL;
        ALTER TABLE period_invoice_orders DROP CONSTRAINT period_invoice_orders_pkey;
        CREATE UNIQUE INDEX invoice_prior_order ON period_invoice_orders(lab_id,order_id,retired_by) WHERE retired_by IS NOT NULL;
        ALTER TABLE clinic_advances ADD COLUMN origin_invoice uuid;
        ALTER TABLE clinic_advances ADD FOREIGN KEY (lab_id,origin_invoice) REFERENCES documents(lab_id,id);
    END IF;
END $$;
CREATE TABLE IF NOT EXISTS invoice_cancellations (
    lab_id uuid NOT NULL,
    invoice_id uuid NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    reason text NOT NULL CHECK (length(trim(reason)) BETWEEN 1 AND 400),
    created_at timestamptz NOT NULL DEFAULT now(),
    version text NOT NULL,
    snapshot jsonb NOT NULL,
    PRIMARY KEY (lab_id,invoice_id),
    FOREIGN KEY (lab_id,invoice_id) REFERENCES documents(lab_id,id)
);
DO $$
DECLARE old_check text;
BEGIN
    SELECT conname INTO old_check FROM pg_constraint
    WHERE conrelid='documents'::regclass AND contype='c'
        AND pg_get_constraintdef(oid)='CHECK (((cancelled_at IS NULL) OR (kind = ''invoice''::text)))';
    IF old_check IS NOT NULL THEN
        EXECUTE format('ALTER TABLE documents DROP CONSTRAINT %I',old_check);
    END IF;
END $$;
CREATE TABLE IF NOT EXISTS document_withdrawals (
    lab_id uuid NOT NULL,
    document_id uuid NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    reason text NOT NULL CHECK (length(trim(reason)) BETWEEN 1 AND 400),
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lab_id,document_id),
    FOREIGN KEY (lab_id,document_id) REFERENCES documents(lab_id,id)
);
CREATE OR REPLACE VIEW dental_current_documents AS SELECT * FROM documents WHERE cancelled_at IS NULL;
CREATE TABLE IF NOT EXISTS document_pdf_files (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    document_id uuid NOT NULL,
    revision integer NOT NULL CHECK (revision>0),
    filename text NOT NULL,
    sha256 text NOT NULL CHECK (sha256 ~ '^[0-9a-f]{64}$'),
    contents bytea NOT NULL CHECK (octet_length(contents)>0),
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY (lab_id,document_id) REFERENCES documents(lab_id,id),
    UNIQUE (lab_id,document_id,revision)
);
CREATE OR REPLACE VIEW dental_current_coverage AS SELECT * FROM period_invoice_orders WHERE retired_by IS NULL;
CREATE TABLE IF NOT EXISTS monthly_document_sets (
    lab_id uuid NOT NULL,
    id uuid NOT NULL DEFAULT gen_random_uuid(),
    clinic_id uuid NOT NULL,
    period date NOT NULL CHECK (extract(day FROM period)=1),
    doctor_id uuid,
    author_id uuid NOT NULL REFERENCES users(id),
    preview_hash text NOT NULL CHECK (preview_hash ~ '^[0-9a-f]{64}$'),
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lab_id,id),
    FOREIGN KEY (lab_id,clinic_id,doctor_id) REFERENCES clinic_doctors(lab_id,clinic_id,id),
    FOREIGN KEY (lab_id,clinic_id) REFERENCES clinics(lab_id,id)
);
CREATE INDEX IF NOT EXISTS monthly_documents_clinic ON monthly_document_sets(lab_id,clinic_id,period);
-- Unissued PDFs are not financial records. A cache miss requires a fresh
-- preview, never substituting different bytes for the selected documents.
CREATE UNLOGGED TABLE IF NOT EXISTS monthly_pdf_cache (
    lab_id uuid NOT NULL REFERENCES labs(id) ON DELETE CASCADE,
    source_hash text NOT NULL,
    sha256 text NOT NULL,
    contents bytea NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lab_id,source_hash)
);
CREATE TABLE IF NOT EXISTS monthly_document_files (
    lab_id uuid NOT NULL,
    set_id uuid NOT NULL,
    document_id uuid NOT NULL,
    revision integer NOT NULL,
    position integer NOT NULL CHECK (position>0),
    PRIMARY KEY (lab_id,set_id,position),
    FOREIGN KEY (lab_id,set_id) REFERENCES monthly_document_sets(lab_id,id),
    FOREIGN KEY (lab_id,document_id,revision) REFERENCES document_pdf_files(lab_id,document_id,revision),
    UNIQUE (lab_id,document_id)
);
-- A later breakdown can depend on an invoice from a different set. The link
-- belongs to the lab's archive, never to the doctor's printable snapshot.
ALTER TABLE monthly_document_files ADD COLUMN IF NOT EXISTS source_invoice_id uuid;
DO $$ BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='monthly_document_files'::regclass
        AND conname='monthly_files_invoice_fk') THEN
        ALTER TABLE monthly_document_files ADD CONSTRAINT monthly_files_invoice_fk
            FOREIGN KEY (lab_id,source_invoice_id) REFERENCES documents(lab_id,id);
    END IF;
END $$;
CREATE TABLE IF NOT EXISTS pilot_observations (
    lab_id uuid NOT NULL REFERENCES labs(id),
    id uuid NOT NULL DEFAULT gen_random_uuid(),
    observer_id uuid NOT NULL REFERENCES users(id),
    scenario text NOT NULL CHECK (scenario IN ('U01','U02','U03','U04','U05','U06','U07')),
    cohort text NOT NULL CHECK (cohort IN ('regular','exception')),
    pair_no integer NOT NULL CHECK (pair_no>0),
    step_no smallint NOT NULL CHECK (step_no IN (1,2)),
    participant integer NOT NULL CHECK (participant BETWEEN 1 AND 9999),
    system_code text NOT NULL CHECK (system_code IN ('baseline','dental')),
    active_ms integer NOT NULL CHECK (active_ms BETWEEN 1 AND 86400000),
    file_ms integer NOT NULL CHECK (file_ms BETWEEN 0 AND 86400000),
    human_ms integer NOT NULL CHECK (human_ms BETWEEN 0 AND 86400000),
    search_ms integer CHECK (search_ms BETWEEN 1 AND active_ms),
    fields integer NOT NULL CHECK (fields BETWEEN 0 AND 999),
    repeated integer NOT NULL CHECK (repeated BETWEEN 0 AND fields),
    switches integer NOT NULL CHECK (switches BETWEEN 0 AND 999),
    assists integer NOT NULL CHECK (assists BETWEEN 0 AND 999),
    corrections integer NOT NULL CHECK (corrections BETWEEN 0 AND 999),
    actions integer NOT NULL CHECK (actions BETWEEN 0 AND 999),
    outcome text NOT NULL CHECK (outcome IN ('ok','incorrect','clinic')),
    recorded_at timestamptz NOT NULL DEFAULT now(),
    excluded_at timestamptz,
    excluded_by uuid REFERENCES users(id),
    exclusion text CHECK (exclusion IN ('timing','input','interrupted')),
    CHECK ((excluded_at IS NULL)=(excluded_by IS NULL) AND (excluded_at IS NULL)=(exclusion IS NULL)),
    CHECK ((scenario='U03')=(search_ms IS NOT NULL)),
    PRIMARY KEY (lab_id,id),
    UNIQUE (lab_id,scenario,cohort,pair_no,step_no),
    UNIQUE (lab_id,scenario,cohort,pair_no,system_code)
);
-- Seeing the Dental form ends the first-attempt condition even if the stopwatch failed.
CREATE UNIQUE INDEX IF NOT EXISTS pilot_first_attempt ON pilot_observations(lab_id,participant)
    WHERE scenario='U01' AND system_code='dental';

-- One active trial snapshot. Only an explicit, reviewed transfer can start live work.
CREATE TABLE IF NOT EXISTS trial_import_batches (
    lab_id uuid NOT NULL REFERENCES labs(id),
    number integer NOT NULL CHECK (number>0),
    source text NOT NULL CHECK (source IN ('ztl12','expert','manual')),
    organization text NOT NULL,
    as_of date NOT NULL,
    file_sha256 text NOT NULL,
    report jsonb NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    reverted_by uuid REFERENCES users(id),
    reverted_at timestamptz,
    PRIMARY KEY (lab_id,number),
    CHECK ((reverted_by IS NULL)=(reverted_at IS NULL))
);
CREATE UNIQUE INDEX IF NOT EXISTS trial_import_active ON trial_import_batches(lab_id) WHERE reverted_at IS NULL;

-- One immutable cutover per payer. Do not mix the pre-cutover turnover with
-- opening debt or treat a carried credit as a new cash receipt.
CREATE TABLE IF NOT EXISTS clinic_openings (
    lab_id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    batch_number integer NOT NULL,
    source text NOT NULL,
    organization text NOT NULL,
    payer_key text NOT NULL,
    as_of date NOT NULL,
    balance bigint NOT NULL,
    version text NOT NULL,
    snapshot jsonb NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    reason text NOT NULL CHECK (btrim(reason)<>''),
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (lab_id,clinic_id),
    UNIQUE (lab_id,source,organization,payer_key),
    FOREIGN KEY (lab_id,clinic_id) REFERENCES clinics(lab_id,id),
    FOREIGN KEY (lab_id,batch_number) REFERENCES trial_import_batches(lab_id,number)
);
CREATE TABLE IF NOT EXISTS clinic_opening_lines (
    lab_id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    external_key text NOT NULL,
    legacy_number text,
    title text NOT NULL,
    balance bigint NOT NULL CHECK (balance<>0),
    advance_id uuid,
    CHECK ((balance<0)=(advance_id IS NOT NULL)),
    UNIQUE (lab_id,clinic_id,id),
    UNIQUE (lab_id,clinic_id,external_key),
    UNIQUE (lab_id,clinic_id,advance_id),
    FOREIGN KEY (lab_id,clinic_id) REFERENCES clinic_openings(lab_id,clinic_id),
    FOREIGN KEY (lab_id,clinic_id,advance_id) REFERENCES clinic_advances(lab_id,clinic_id,id)
);
CREATE TABLE IF NOT EXISTS clinic_opening_allocations (
    lab_id uuid NOT NULL,
    clinic_id uuid NOT NULL,
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    line_id bigint NOT NULL,
    advance_id uuid NOT NULL,
    amount bigint NOT NULL CHECK (amount>0),
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    reversed_at timestamptz,
    reversed_by uuid REFERENCES users(id),
    reason text,
    CHECK ((reversed_at IS NULL)=(reversed_by IS NULL) AND (reason IS NULL)=(reversed_at IS NULL)),
    FOREIGN KEY (lab_id,clinic_id,line_id) REFERENCES clinic_opening_lines(lab_id,clinic_id,id),
    FOREIGN KEY (lab_id,clinic_id,advance_id) REFERENCES clinic_advances(lab_id,clinic_id,id)
);
CREATE INDEX IF NOT EXISTS opening_line_paid ON clinic_opening_allocations(lab_id,clinic_id,line_id);
CREATE INDEX IF NOT EXISTS opening_advance_used ON clinic_opening_allocations(lab_id,clinic_id,advance_id);

CREATE TABLE IF NOT EXISTS trial_stock_imports (
    lab_id uuid NOT NULL,
    batch_number integer NOT NULL,
    revision integer NOT NULL CHECK (revision>0),
    file_sha256 text NOT NULL,
    snapshot jsonb NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    discarded_at timestamptz,
    discarded_by uuid REFERENCES users(id),
    applied_at timestamptz,
    applied_by uuid REFERENCES users(id),
    decision jsonb,
    PRIMARY KEY (lab_id,batch_number,revision),
    FOREIGN KEY (lab_id,batch_number) REFERENCES trial_import_batches(lab_id,number),
    CHECK ((discarded_at IS NULL)=(discarded_by IS NULL)),
    CHECK ((applied_at IS NULL)=(applied_by IS NULL) AND (applied_at IS NULL)=(decision IS NULL)),
    CHECK (applied_at IS NULL OR discarded_at IS NULL)
);
CREATE UNIQUE INDEX IF NOT EXISTS trial_stock_current ON trial_stock_imports(lab_id,batch_number) WHERE discarded_at IS NULL;
CREATE TABLE IF NOT EXISTS stock_opening_materials (
    lab_id uuid NOT NULL,
    material_id uuid NOT NULL,
    batch_number integer NOT NULL,
    revision integer NOT NULL,
    source text NOT NULL,
    organization text NOT NULL,
    external_key text NOT NULL,
    PRIMARY KEY (lab_id,material_id),
    UNIQUE (lab_id,source,organization,external_key),
    FOREIGN KEY (lab_id,material_id) REFERENCES materials(lab_id,id),
    FOREIGN KEY (lab_id,batch_number,revision) REFERENCES trial_stock_imports(lab_id,batch_number,revision)
);
ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS legacy_reference text;
CREATE TABLE IF NOT EXISTS trial_archive_orders (
    lab_id uuid NOT NULL,
    batch_number integer NOT NULL,
    external_key text NOT NULL,
    legacy_number text NOT NULL,
    case_code text NOT NULL,
    title text NOT NULL,
    PRIMARY KEY (lab_id,batch_number,external_key),
    FOREIGN KEY (lab_id,batch_number) REFERENCES trial_import_batches(lab_id,number)
);
CREATE INDEX IF NOT EXISTS trial_archive_number_folded ON trial_archive_orders(lab_id,batch_number,dental_fold(legacy_number));
-- A reverted trial batch must never detach a live case or make it importable again.
CREATE TABLE IF NOT EXISTS trial_work_transfers (
    lab_id uuid NOT NULL,
    batch_number integer NOT NULL,
    source text NOT NULL,
    organization text NOT NULL,
    external_key text NOT NULL,
    payer_key text NOT NULL,
    clinic_id uuid NOT NULL,
    prior_case text NOT NULL,
    order_id uuid NOT NULL,
    approved_by uuid NOT NULL REFERENCES users(id),
    approved_at timestamptz NOT NULL DEFAULT now(),
    version text NOT NULL,
    plan jsonb NOT NULL,
    PRIMARY KEY (lab_id,source,organization,external_key),
    UNIQUE (lab_id,order_id),
    FOREIGN KEY (lab_id,batch_number,external_key) REFERENCES trial_archive_orders(lab_id,batch_number,external_key),
    FOREIGN KEY (lab_id,clinic_id) REFERENCES clinics(lab_id,id),
    FOREIGN KEY (lab_id,order_id) REFERENCES orders(lab_id,id)
);
CREATE TABLE IF NOT EXISTS trial_document_files (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    batch_number integer NOT NULL,
    order_key text NOT NULL,
    document_key text NOT NULL,
    original_name text NOT NULL,
    sha256 text NOT NULL CHECK (sha256 ~ '^[0-9a-f]{64}$'),
    contents bytea NOT NULL CHECK (octet_length(contents) BETWEEN 1 AND 4194304),
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (lab_id,batch_number,document_key),
    FOREIGN KEY (lab_id,batch_number,order_key) REFERENCES trial_archive_orders(lab_id,batch_number,external_key)
);
-- Include active copies saved by older versions without touching live orders.
INSERT INTO trial_archive_orders(lab_id,batch_number,external_key,legacy_number,case_code,title)
    SELECT b.lab_id,b.number,v->>'key',v->>'number',v->>'case',v->>'name'
    FROM trial_import_batches b CROSS JOIN LATERAL jsonb_array_elements(b.report->'rows') row_data
    CROSS JOIN LATERAL (SELECT row_data->'values' AS v) data
    WHERE b.reverted_at IS NULL AND v->>'type'='order'
    ON CONFLICT DO NOTHING;

CREATE TABLE IF NOT EXISTS order_fittings (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    visit_date date NOT NULL,
    window_from time NOT NULL,
    window_to time NOT NULL CHECK(window_to>window_from),
    mode text NOT NULL CHECK(mode IN ('delivery','self','digital')),
    address text NOT NULL,
    contact text NOT NULL,
    status text NOT NULL DEFAULT 'planned' CHECK(status IN ('planned','packed','doctor','returning','completed','canceled')),
    revision integer NOT NULL DEFAULT 1,
    conflict boolean NOT NULL DEFAULT false,
    recipient text,
    decision text CHECK(decision IN ('fits','adjust')),
    comment text NOT NULL DEFAULT '',
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE(lab_id,order_id,id),
    FOREIGN KEY(lab_id,order_id) REFERENCES orders(lab_id,id)
);
CREATE INDEX IF NOT EXISTS fitting_dates ON order_fittings(lab_id,order_id,visit_date,window_from)
    WHERE status NOT IN ('completed','canceled');
CREATE TABLE IF NOT EXISTS fitting_items (
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    fitting_id uuid NOT NULL,
    item_id bigint NOT NULL,
    checkpoint uuid NOT NULL,
    source_snapshot jsonb,
    correction boolean NOT NULL DEFAULT false,
    repeat_task uuid,
    PRIMARY KEY (lab_id,fitting_id,item_id),
    FOREIGN KEY(lab_id,order_id,fitting_id) REFERENCES order_fittings(lab_id,order_id,id),
    FOREIGN KEY(lab_id,order_id,item_id) REFERENCES order_items(lab_id,order_id,id),
    FOREIGN KEY(lab_id,order_id,checkpoint) REFERENCES production_tasks(lab_id,order_id,id),
    FOREIGN KEY(lab_id,order_id,repeat_task) REFERENCES production_tasks(lab_id,order_id,id)
);
CREATE INDEX IF NOT EXISTS fitting_item_lookup ON fitting_items(lab_id,order_id,item_id);
CREATE TABLE IF NOT EXISTS fitting_events (
    id bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    fitting_id uuid NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    action text NOT NULL,
    visit_date date NOT NULL,
    window_from time NOT NULL,
    window_to time NOT NULL,
    note text NOT NULL DEFAULT '',
    created_at timestamptz NOT NULL DEFAULT now(),
    FOREIGN KEY(lab_id,order_id,fitting_id) REFERENCES order_fittings(lab_id,order_id,id)
);
CREATE INDEX IF NOT EXISTS fitting_audit ON fitting_events(lab_id,order_id,fitting_id,id);
ALTER TABLE logistics_requests ADD COLUMN IF NOT EXISTS fitting_id uuid;
DO $$ BEGIN
    IF NOT EXISTS(SELECT 1 FROM pg_constraint WHERE conrelid='logistics_requests'::regclass AND conname='fitting_scope') THEN
        ALTER TABLE logistics_requests ADD CONSTRAINT fitting_scope FOREIGN KEY(lab_id,order_id,fitting_id)
            REFERENCES order_fittings(lab_id,order_id,id);
        ALTER TABLE logistics_requests ADD CHECK(fitting_id IS NULL OR (order_id IS NOT NULL AND kind IN ('pickup','delivery')
            AND NOT position_delivery AND strict_handoff));
    END IF;
END $$;
CREATE UNIQUE INDEX IF NOT EXISTS fitting_leg ON logistics_requests(lab_id,fitting_id,kind) WHERE fitting_id IS NOT NULL;
CREATE OR REPLACE VIEW dental_open_fitting_items AS
    SELECT i.lab_id,i.order_id,i.item_id,i.fitting_id,i.checkpoint,t.position,f.status,f.mode,f.visit_date,f.window_from,f.window_to
    FROM fitting_items i JOIN order_fittings f ON f.lab_id=i.lab_id AND f.order_id=i.order_id AND f.id=i.fitting_id
    JOIN production_tasks t ON t.lab_id=i.lab_id AND t.order_id=i.order_id AND t.item_id=i.item_id AND t.id=i.checkpoint
    WHERE f.status NOT IN ('completed','canceled');
CREATE OR REPLACE VIEW dental_fitting_tasks AS
    SELECT t.lab_id,t.id AS task_id,f.fitting_id,f.status,f.visit_date,
        t.position>f.position AS blocked,
        CASE WHEN t.position<=f.position THEN (f.visit_date+f.window_from)-
            make_interval(mins=>COALESCE(sum(t.planned_minutes) FILTER(WHERE t.position<=f.position AND t.finished_at IS NULL)
            OVER(PARTITION BY t.lab_id,t.item_id ORDER BY t.position DESC ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING),0)::int)
        END AS finish_by
    FROM production_tasks t JOIN dental_open_fitting_items f ON f.lab_id=t.lab_id AND f.order_id=t.order_id AND f.item_id=t.item_id;
CREATE OR REPLACE VIEW dental_released_adjustments AS
    SELECT c.lab_id,c.order_id,sum(c.delta)::bigint AS delta FROM invoice_corrections c
    JOIN invoice_cancellations v ON v.lab_id=c.lab_id AND v.invoice_id=c.invoice_id
    GROUP BY c.lab_id,c.order_id;
CREATE TABLE IF NOT EXISTS chat_photos (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    order_message_id bigint,
    clinic_message_id bigint,
    position smallint NOT NULL CHECK (position BETWEEN 0 AND 2),
    jpeg_base64 text NOT NULL CHECK (length(jpeg_base64) BETWEEN 1 AND 1000000),
    CHECK ((order_message_id IS NOT NULL)<>(clinic_message_id IS NOT NULL)),
    UNIQUE (lab_id,order_message_id,position),
    UNIQUE (lab_id,clinic_message_id,position),
    FOREIGN KEY (lab_id,order_message_id) REFERENCES messages(lab_id,id),
    FOREIGN KEY (lab_id,clinic_message_id) REFERENCES clinic_messages(lab_id,id)
);
INSERT INTO notifications(lab_id,user_id,type,event_key,target,reference_id,deliver_at)
    SELECT o.lab_id,u.id,x.type,x.type || ':' || o.id,'order',o.id,
        ((o.due_on+x.offset_days)+x.local_time) AT TIME ZONE dental_zone(o.lab_id)
    FROM orders o JOIN users u ON u.lab_id=o.lab_id AND (u.role='owner' OR u.clinic_id=o.clinic_id)
    CROSS JOIN (VALUES ('due',-1,time '09:00'),('overdue',1,time '00:00')) x(type,offset_days,local_time)
    WHERE o.status IN ('new','waiting','accepted','modeling','production','quality')
    ON CONFLICT(lab_id,user_id,event_key) DO NOTHING;

CREATE TABLE IF NOT EXISTS purchase_mailboxes (
    lab_id uuid PRIMARY KEY REFERENCES labs(id) ON DELETE CASCADE,
    connection_id uuid NOT NULL DEFAULT gen_random_uuid(),
    address text NOT NULL,
    provider text NOT NULL,
    secret text NOT NULL,
    uid_validity bigint NOT NULL,
    last_uid bigint NOT NULL,
    checked_at timestamptz NOT NULL DEFAULT now(),
    problem text NOT NULL DEFAULT '',
    test_id uuid,
    tested_at timestamptz,
    test_state text NOT NULL DEFAULT ''
);

-- Technician compensation is independent of the customer catalogue.
ALTER TABLE users ADD COLUMN IF NOT EXISTS technician_grade text
    CHECK (technician_grade IN ('jun','mid','senior'));
CREATE TABLE IF NOT EXISTS piecework_grade_rates (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    lab_id uuid NOT NULL,
    work_code_id uuid NOT NULL,
    grade text NOT NULL CHECK (grade IN ('jun','mid','senior')),
    amount bigint NOT NULL CHECK (amount BETWEEN 0 AND 1000000000),
    valid_from date NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    FOREIGN KEY(lab_id,work_code_id) REFERENCES piecework_codes(lab_id,id)
);
CREATE INDEX IF NOT EXISTS piecework_grade_lookup
    ON piecework_grade_rates(lab_id,work_code_id,grade,valid_from DESC,id DESC);
ALTER TABLE piecework_rates ADD COLUMN IF NOT EXISTS grade_rate_id bigint REFERENCES piecework_grade_rates(id);
CREATE UNIQUE INDEX IF NOT EXISTS piecework_grade_snapshot
    ON piecework_rates(lab_id,technician_id,grade_rate_id) WHERE grade_rate_id IS NOT NULL;

CREATE TABLE IF NOT EXISTS order_constructions (
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    design uuid NOT NULL,
    parts jsonb NOT NULL CHECK (jsonb_typeof(parts)='array'),
    author_id uuid NOT NULL REFERENCES users(id),
    imported_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY(lab_id,order_id,design),
    FOREIGN KEY(lab_id,order_id) REFERENCES orders(lab_id,id)
);

ALTER TABLE production_tasks ADD COLUMN IF NOT EXISTS untimed boolean NOT NULL DEFAULT false;

-- Finished designs are separate from clinic source scans. Their original
-- meshes use the same private CAD storage, quotas and backup manifest.
CREATE TABLE IF NOT EXISTS quality_model_sets (
    id uuid PRIMARY KEY,
    lab_id uuid NOT NULL,
    order_id uuid NOT NULL,
    item_id bigint NOT NULL,
    author_id uuid NOT NULL REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    published_at timestamptz,
    design uuid,
    basis_task uuid,
    UNIQUE (lab_id,id),
    FOREIGN KEY (lab_id,order_id,item_id) REFERENCES order_items(lab_id,order_id,id),
    CHECK ((published_at IS NULL) = (design IS NULL))
);
CREATE INDEX IF NOT EXISTS quality_model_item ON quality_model_sets(lab_id,order_id,item_id,published_at DESC);
ALTER TABLE cad_series ADD COLUMN IF NOT EXISTS quality_set_id uuid;
ALTER TABLE cad_series ADD COLUMN IF NOT EXISTS quality_layer jsonb;
DO $$ BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conrelid='cad_series'::regclass AND conname='cad_series_quality_scope') THEN
        ALTER TABLE cad_series ADD CONSTRAINT cad_series_quality_scope FOREIGN KEY (lab_id,quality_set_id) REFERENCES quality_model_sets(lab_id,id);
        ALTER TABLE cad_series DROP CONSTRAINT cad_series_source;
        ALTER TABLE cad_series ADD CONSTRAINT cad_series_source CHECK
            ((quality_set_id IS NULL AND (order_id IS NOT NULL OR incoming_id IS NOT NULL) AND quality_layer IS NULL)
            OR (quality_set_id IS NOT NULL AND order_id IS NULL AND incoming_id IS NULL AND jsonb_typeof(quality_layer)='object'));
    END IF;
END $$;
CREATE UNIQUE INDEX IF NOT EXISTS cad_quality_title ON cad_series(lab_id,quality_set_id,lower(title),format) WHERE quality_set_id IS NOT NULL;
