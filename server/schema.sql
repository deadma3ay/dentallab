CREATE TABLE IF NOT EXISTS labs (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    name text NOT NULL,
    legal_name text NOT NULL DEFAULT '',
    inn text NOT NULL DEFAULT '',
    bank_details text NOT NULL DEFAULT '',
    created_at timestamptz NOT NULL DEFAULT now()
);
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
            CHECK (kind IN ('receipt','reserve','consume','release','purchase','count_in','count_out','waste','supplier_return','reversal_in','reversal_out'));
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
ALTER TABLE users ADD CONSTRAINT users_role_check CHECK (role IN ('owner','clinic','technician','courier','accountant','storekeeper','purchaser','administrator'));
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
    (staff_role IS NULL OR staff_role IN ('accountant','storekeeper','purchaser','administrator')) AND
    (
        ((technician::int+courier::int+(accountant_email IS NOT NULL)::int+(staff_role IS NOT NULL)::int)=1
            AND lab_id IS NOT NULL AND clinic_id IS NULL) OR
        (NOT technician AND NOT courier AND accountant_email IS NULL AND staff_role IS NULL AND ((lab_id IS NULL)=(clinic_id IS NULL)))
    )
);
ALTER TABLE catalog_items ADD COLUMN IF NOT EXISTS production_template jsonb NOT NULL DEFAULT '[]';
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
ALTER TABLE operations ADD COLUMN IF NOT EXISTS production_task_id uuid;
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
    ready_on date NOT NULL DEFAULT ((now() AT TIME ZONE 'Asia/Yekaterinburg')::date),
    FOREIGN KEY (lab_id,order_id) REFERENCES orders(lab_id,id),
    PRIMARY KEY (lab_id,order_id)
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
DO $$ BEGIN
    IF NOT EXISTS(SELECT 1 FROM pg_constraint WHERE conrelid='orders'::regclass AND conname='orders_clinic_doctor') THEN
        ALTER TABLE orders ADD CONSTRAINT orders_clinic_doctor FOREIGN KEY (lab_id,clinic_id,doctor_id)
            REFERENCES clinic_doctors(lab_id,clinic_id,id);
    END IF;
END $$;
CREATE INDEX IF NOT EXISTS orders_doctor ON orders(lab_id,doctor_id) WHERE doctor_id IS NOT NULL;
ALTER TABLE logistics_requests ADD COLUMN IF NOT EXISTS branch_snapshot jsonb;
ALTER TABLE clinics ADD COLUMN IF NOT EXISTS catalog_discount integer NOT NULL DEFAULT 0 CHECK (catalog_discount BETWEEN 0 AND 10000);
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
    FOREIGN KEY (lab_id,order_id) REFERENCES period_invoice_orders(lab_id,order_id),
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
CREATE INDEX IF NOT EXISTS logistics_courier_day ON logistics_requests(lab_id,courier_id,visit_date,route_position);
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
CREATE TABLE IF NOT EXISTS cad_versions (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    lab_id uuid NOT NULL,
    series_id uuid NOT NULL,
    version integer NOT NULL CHECK (version BETWEEN 1 AND 20),
    bytes integer NOT NULL CHECK (bytes BETWEEN 1 AND 20971520),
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
CREATE OR REPLACE FUNCTION dental_source_ready(scope_lab uuid,target_order uuid,manual_reference text)
RETURNS boolean LANGUAGE sql STABLE AS $$
    SELECT CASE WHEN EXISTS(SELECT 1 FROM cad_series s WHERE s.lab_id=scope_lab AND s.order_id=target_order)
        THEN NOT EXISTS(
            SELECT 1 FROM cad_series s LEFT JOIN cad_versions v
                ON v.lab_id=s.lab_id AND v.series_id=s.id AND v.version=s.current_version
            WHERE s.lab_id=scope_lab AND s.order_id=target_order AND v.decision IS DISTINCT FROM 'approved'
        ) ELSE manual_reference<>'' END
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
        ((o.due_on+x.offset_days)+x.local_time) AT TIME ZONE 'Asia/Yekaterinburg'
    FROM orders o JOIN users u ON u.lab_id=o.lab_id AND (u.role='owner' OR u.clinic_id=o.clinic_id)
    CROSS JOIN (VALUES ('due',-1,time '09:00'),('overdue',1,time '00:00')) x(type,offset_days,local_time)
    WHERE o.status IN ('new','waiting','accepted','modeling','production','quality')
    ON CONFLICT(lab_id,user_id,event_key) DO NOTHING;
