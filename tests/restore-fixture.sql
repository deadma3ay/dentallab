INSERT INTO labs (id,name) VALUES
    ('10000000-0000-4000-8000-000000000001','Synthetic restore lab A'),
    ('10000000-0000-4000-8000-000000000002','Synthetic restore lab B');
INSERT INTO clinics (id,lab_id,name) VALUES
    ('20000000-0000-4000-8000-000000000001','10000000-0000-4000-8000-000000000001','Synthetic clinic A'),
    ('20000000-0000-4000-8000-000000000002','10000000-0000-4000-8000-000000000002','Synthetic clinic B');
INSERT INTO users (id,lab_id,name,email,password_hash,role) VALUES
    ('30000000-0000-4000-8000-000000000001','10000000-0000-4000-8000-000000000001',
     'Synthetic owner','restore@example.test','not-a-valid-password-hash','owner');
INSERT INTO users (id,lab_id,clinic_id,name,email,password_hash,role) VALUES
    ('30000000-0000-4000-8000-000000000002','10000000-0000-4000-8000-000000000002',
     '20000000-0000-4000-8000-000000000002','External actor','external@example.test','not-a-valid-password-hash','clinic');
INSERT INTO users (id,lab_id,clinic_id,name,email,password_hash,role,login_user_id) VALUES
    ('30000000-0000-4000-8000-000000000003','10000000-0000-4000-8000-000000000001',
     '20000000-0000-4000-8000-000000000001','Linked actor','linked@workspace.invalid','', 'clinic',
     '30000000-0000-4000-8000-000000000002');
INSERT INTO orders (id,lab_id,clinic_id,number,title,due_on,source,priority,status,total) VALUES
    ('40000000-0000-4000-8000-000000000001','10000000-0000-4000-8000-000000000001',
     '20000000-0000-4000-8000-000000000001',1,'Synthetic order A','2090-02-01','digital','urgent','delivered',25000),
    ('40000000-0000-4000-8000-000000000002','10000000-0000-4000-8000-000000000002',
     '20000000-0000-4000-8000-000000000002',1,'Synthetic order B','2090-02-02','physical','normal','new',0),
    ('40000000-0000-4000-8000-000000000003','10000000-0000-4000-8000-000000000001',
     '20000000-0000-4000-8000-000000000001',2,'Synthetic order with stock reservation','2090-02-02','digital','normal','production',0);
INSERT INTO documents (id,lab_id,order_id,kind,number,snapshot,total) VALUES
    ('50000000-0000-4000-8000-000000000001','10000000-0000-4000-8000-000000000001',
     '40000000-0000-4000-8000-000000000001','invoice',1,'{"title":"Synthetic snapshot"}',25000);
INSERT INTO document_revisions (lab_id,document_id,revision,snapshot,total,valid_from,replaced_by) VALUES
    ('10000000-0000-4000-8000-000000000001','50000000-0000-4000-8000-000000000001',
     1,'{"title":"Synthetic historical snapshot"}',22000,'2090-01-01T10:00:00Z','30000000-0000-4000-8000-000000000001');
UPDATE documents SET revision=2 WHERE id='50000000-0000-4000-8000-000000000001';
INSERT INTO payments (lab_id,document_id,amount,reference,author_id) VALUES
    ('10000000-0000-4000-8000-000000000001','50000000-0000-4000-8000-000000000001',
     10000,'Synthetic partial payment','30000000-0000-4000-8000-000000000001');
INSERT INTO cad_series (id,lab_id,order_id,title,format,current_version) VALUES
    ('70000000-0000-4000-8000-000000000001','10000000-0000-4000-8000-000000000001',
     '40000000-0000-4000-8000-000000000001','Synthetic model','obj',1),
    ('70000000-0000-4000-8000-000000000003','10000000-0000-4000-8000-000000000002',
     '40000000-0000-4000-8000-000000000002','Excluded model','obj',1);
INSERT INTO support_tickets(id,lab_id,requester_id,subject) VALUES
    ('90000000-0000-4000-8000-000000000001','10000000-0000-4000-8000-000000000001',
      '30000000-0000-4000-8000-000000000001','Synthetic ticket A'),
    ('90000000-0000-4000-8000-000000000002','10000000-0000-4000-8000-000000000002',
      '30000000-0000-4000-8000-000000000002','Excluded ticket B');
INSERT INTO support_messages(ticket_id,author_id,side,body) VALUES
    ('90000000-0000-4000-8000-000000000001','30000000-0000-4000-8000-000000000002','operator','Synthetic external operator reply'),
    ('90000000-0000-4000-8000-000000000002','30000000-0000-4000-8000-000000000002','requester','Excluded message');
INSERT INTO support_audit(operator_id,ticket_id,action) VALUES
    ('30000000-0000-4000-8000-000000000002','90000000-0000-4000-8000-000000000001','reply'),
    ('30000000-0000-4000-8000-000000000002',NULL,'operations_overview');
INSERT INTO support_photos(message_id,position,jpeg_base64)
    SELECT id,0,'/9j/2Q==' FROM support_messages;
INSERT INTO warranty_claims (id,lab_id,original_order_id,reason,items,reported_by) VALUES
    ('80000000-0000-4000-8000-000000000001','10000000-0000-4000-8000-000000000001',
     '40000000-0000-4000-8000-000000000001','Synthetic claim','[]','30000000-0000-4000-8000-000000000001');
INSERT INTO warranty_photos (lab_id,claim_id,author_id,jpeg_base64) VALUES
    ('10000000-0000-4000-8000-000000000001','80000000-0000-4000-8000-000000000001',
     '30000000-0000-4000-8000-000000000001','/9j/2Q==');
WITH posted AS (
    INSERT INTO clinic_messages(lab_id,clinic_id,author_id,order_id,body) VALUES (
        '10000000-0000-4000-8000-000000000001','20000000-0000-4000-8000-000000000001',
        '30000000-0000-4000-8000-000000000001','40000000-0000-4000-8000-000000000001','Synthetic attachment'
    ) RETURNING id,lab_id
)
INSERT INTO chat_photos(lab_id,clinic_message_id,position,jpeg_base64)
    SELECT lab_id,id,0,'/9j/2Q==' FROM posted;
INSERT INTO materials (id,lab_id,sku,name,unit,minimum,target,stock,reserved) VALUES
    ('60000000-0000-4000-8000-000000000001','10000000-0000-4000-8000-000000000001',
     'RESTORE-QA','Synthetic material','g',0,0,750,250);
INSERT INTO stock_reservations (lab_id,material_id,order_id,quantity) VALUES
    ('10000000-0000-4000-8000-000000000001','60000000-0000-4000-8000-000000000001',
     '40000000-0000-4000-8000-000000000003',250);
WITH lot AS (
    INSERT INTO stock_lots (lab_id,material_id,label,unit_cost,quantity,remaining) VALUES
        ('10000000-0000-4000-8000-000000000001','60000000-0000-4000-8000-000000000001',
         'Synthetic lot',8200,1000,750) RETURNING id,lab_id,material_id
), movement AS (
    INSERT INTO stock_movements (lab_id,material_id,author_id,kind,quantity,note) VALUES
        ('10000000-0000-4000-8000-000000000001','60000000-0000-4000-8000-000000000001',
         '30000000-0000-4000-8000-000000000001','count_out',250,'Synthetic inventory delta') RETURNING id
), link AS (
    INSERT INTO stock_movement_lots (lab_id,material_id,lot_id,movement_id,quantity,cost)
        SELECT lot.lab_id,lot.material_id,lot.id,movement.id,250,2050 FROM lot,movement
)
INSERT INTO stock_lot_audits (lab_id,material_id,lot_id,movement_id,author_id,kind,before_quantity,after_quantity,reason)
    SELECT lot.lab_id,lot.material_id,lot.id,movement.id,'30000000-0000-4000-8000-000000000001',
        'count',1000,750,'Synthetic inventory' FROM lot,movement;
