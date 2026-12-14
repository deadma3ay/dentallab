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
UPDATE labs SET time_zone='Europe/Moscow',zone_revision=1 WHERE id='10000000-0000-4000-8000-000000000001';
INSERT INTO lab_zone_changes(lab_id,revision,previous_zone,time_zone,author_id)
    SELECT lab_id,1,'Asia/Yekaterinburg','Europe/Moscow',id FROM users WHERE role='owner';
INSERT INTO orders (id,lab_id,clinic_id,number,title,due_on,source,priority,status,total) VALUES
    ('40000000-0000-4000-8000-000000000001','10000000-0000-4000-8000-000000000001',
     '20000000-0000-4000-8000-000000000001',1,'Synthetic order A','2090-02-01','digital','urgent','delivered',25000),
    ('40000000-0000-4000-8000-000000000002','10000000-0000-4000-8000-000000000002',
     '20000000-0000-4000-8000-000000000002',1,'Synthetic order B','2090-02-02','physical','normal','new',0),
    ('40000000-0000-4000-8000-000000000003','10000000-0000-4000-8000-000000000001',
     '20000000-0000-4000-8000-000000000001',2,'Synthetic order with stock reservation','2090-02-02','digital','normal','production',0);
INSERT INTO pilot_observations(lab_id,observer_id,scenario,cohort,pair_no,step_no,participant,
    system_code,active_ms,file_ms,human_ms,search_ms,fields,repeated,switches,assists,corrections,actions,outcome)
    SELECT lab_id,id,'U03','regular',1,1,1,'baseline',100000,1200,500,13000,5,2,2,0,1,4,'ok'
    FROM users WHERE id IN ('30000000-0000-4000-8000-000000000001','30000000-0000-4000-8000-000000000002');
INSERT INTO pilot_observations(lab_id,observer_id,scenario,cohort,pair_no,step_no,participant,
    system_code,active_ms,file_ms,human_ms,search_ms,fields,repeated,switches,assists,corrections,actions,outcome)
    SELECT lab_id,id,'U03','regular',1,2,1,'dental',70000,0,0,8000,2,0,0,0,0,2,'ok'
    FROM users WHERE id='30000000-0000-4000-8000-000000000001';
-- Identical legacy keys in separate labs. Reverting the trial keeps both the
-- accepted live work and read-only originals in the selected lab's backup.
INSERT INTO trial_import_batches(lab_id,number,source,organization,as_of,file_sha256,report,author_id,reverted_by,reverted_at)
    SELECT lab_id,1,'ztl12','TEST','2025-04-30',encode(sha256(convert_to(name,'UTF8')),'hex'),
        jsonb_build_object('rows','[]'::jsonb,'fixture',name),id,id,now()
    FROM users WHERE id IN ('30000000-0000-4000-8000-000000000001','30000000-0000-4000-8000-000000000002');
INSERT INTO trial_archive_orders(lab_id,batch_number,external_key,legacy_number,case_code,title)
    SELECT lab_id,number,'O-01','0017','DL-017','Archive' FROM trial_import_batches
    UNION ALL SELECT lab_id,number,'O-02','0018','DL-018','Work' FROM trial_import_batches;
INSERT INTO trial_document_files(lab_id,batch_number,order_key,document_key,original_name,contents,sha256,author_id)
    SELECT lab_id,number,'O-01','D-01','qa.pdf',convert_to(report->>'fixture','UTF8'),
        encode(sha256(convert_to(report->>'fixture','UTF8')),'hex'),author_id FROM trial_import_batches;
INSERT INTO trial_work_transfers(lab_id,batch_number,source,organization,external_key,payer_key,
        clinic_id,prior_case,order_id,approved_by,version,plan)
    SELECT b.lab_id,b.number,b.source,b.organization,'O-02','K-01',o.clinic_id,'DL-018',o.id,
        b.author_id,b.file_sha256,jsonb_build_object('history',jsonb_build_array(o.title))
    FROM trial_import_batches b JOIN orders o ON o.lab_id=b.lab_id AND o.status IN ('new','production');
-- Same piecework code in two labs, different pay. Retain the completed
-- operation, effective rate, approval, statement and payout as a single chain.
INSERT INTO users(lab_id,name,email,password_hash,role)
    SELECT id,'Synthetic tech',id::text||'@example.test','invalid','technician' FROM labs;
UPDATE labs SET journal_enabled=true;
UPDATE labs SET production_reserve_allowance=25;
INSERT INTO production_reserve_rules(lab_id,revision,allowance,reviewer_id,member_revision,login_revision,changed_by)
    SELECT t.lab_id,1,25,u.id,u.auth_revision,u.auth_revision,t.approved_by
    FROM trial_work_transfers t JOIN users u ON u.lab_id=t.lab_id AND u.role='technician';
INSERT INTO users(lab_id,name,email,password_hash,role)
    SELECT id,'Synthetic administrator','admin-'||id::text||'@example.test','invalid','administrator' FROM labs;
INSERT INTO order_clarifications(lab_id,order_id,requested_by,recipient_id,recipient_name,
        question,required_fields,state,resolved_by,resolved_at,comment)
    SELECT t.lab_id,t.order_id,a.id,c.id,c.name,'Confirm shade','[]','answered',c.id,now(),'QA reply '||t.lab_id
    FROM trial_work_transfers t JOIN users a ON a.lab_id=t.lab_id AND a.role='administrator'
    JOIN users c ON c.lab_id=t.lab_id AND c.role='clinic';
INSERT INTO order_wait_rules(lab_id,kind,revision,lead_id,backup_id,minutes,changed_by)
    SELECT t.lab_id,'question',1,a.id,t.approved_by,60,t.approved_by
    FROM trial_work_transfers t JOIN users a ON a.lab_id=t.lab_id AND a.role='administrator';
INSERT INTO order_waits(lab_id,order_id,kind,source_id,revision,detail,opened_at,deadline,closed_at,closed_reason)
    SELECT lab_id,order_id,'question',id,1,'QA wait '||lab_id,now()-interval '2 hours',now()-interval '1 hour',now(),'ended'
    FROM order_clarifications;
INSERT INTO journal_receipt_access(lab_id,member_id,revision,member_revision,login_revision,enabled,author_id)
    SELECT u.lab_id,u.id,1,0,0,true,t.approved_by FROM users u JOIN trial_work_transfers t ON t.lab_id=u.lab_id
    WHERE u.role='administrator';
INSERT INTO journal_discount_access(lab_id,member_id,revision,member_revision,login_revision,max_discount,author_id)
    SELECT lab_id,member_id,1,member_revision,login_revision,750,author_id FROM journal_receipt_access;
INSERT INTO users(lab_id,name,email,password_hash,role)
    SELECT id,'Synthetic accountant','finance-'||id::text||'@example.test','invalid','accountant' FROM labs;
INSERT INTO accountant_access(lab_id,member_id,revision,member_revision,login_revision,issue,correction,refund,reversal,author_id)
    SELECT u.lab_id,u.id,r,u.auth_revision,u.auth_revision,true,false,r=1,r=2,t.approved_by
    FROM users u JOIN trial_work_transfers t ON t.lab_id=u.lab_id CROSS JOIN generate_series(1,2) r
    WHERE u.role='accountant';
INSERT INTO piecework_codes(lab_id,code,title,basis,dispatch,author_id)
    SELECT lab_id,'CAD','Modelling','item','assign',approved_by FROM trial_work_transfers;
INSERT INTO piecework_rates(lab_id,work_code_id,technician_id,category,allowed,amount,valid_from,author_id)
    SELECT c.lab_id,c.id,u.id,'A',true,CASE WHEN u.lab_id::text LIKE '%001' THEN 35000 ELSE 55555 END,'2025-01-01',c.author_id
    FROM piecework_codes c JOIN users u ON u.lab_id=c.lab_id AND u.role='technician';
INSERT INTO order_items(lab_id,order_id,name,teeth,material,shade,quantity,unit_price)
    SELECT lab_id,order_id,'QA crown','11','Zr','A2',1,450000 FROM trial_work_transfers;
INSERT INTO production_tasks(lab_id,order_id,item_id,position,name,assignee,technician_id,planned_minutes,work_code_id,finished_at)
    SELECT i.lab_id,i.order_id,i.id,0,'Modelling','Synthetic tech',r.technician_id,10,r.work_code_id,now()
    FROM order_items i JOIN piecework_rates r ON r.lab_id=i.lab_id;
INSERT INTO production_time_estimates(lab_id,order_id,task_id,author_id,revision,elapsed_seconds,minutes,reason)
    SELECT t.lab_id,t.order_id,t.id,t.technician_id,v,v*600,15-v,'QA estimate'
    FROM production_tasks t CROSS JOIN generate_series(1,2) v;
INSERT INTO piecework_sheets(lab_id,technician_id,month_start,paid_at,paid_amount,paid_by,reference)
    SELECT lab_id,technician_id,date_trunc('month',now())::date,now(),amount,author_id,'QA' FROM piecework_rates;
INSERT INTO piecework_decisions(lab_id,order_id,task_id,author_id,accepted,reason)
    SELECT t.lab_id,t.order_id,t.id,r.author_id,true,'Validated' FROM production_tasks t JOIN piecework_rates r USING(lab_id);
INSERT INTO piecework_credits(lab_id,order_id,task_id,technician_id,rate_id,units,share_bp,amount,completed_at,
    recorded_by,review_required,closed_at,sheet_id,included_at)
    SELECT t.lab_id,t.order_id,t.id,r.technician_id,r.id,1,10000,r.amount,t.finished_at,r.technician_id,true,now(),s.id,now()
    FROM production_tasks t JOIN piecework_rates r USING(lab_id) JOIN piecework_sheets s USING(lab_id);
INSERT INTO clinic_openings(lab_id,clinic_id,batch_number,source,organization,payer_key,as_of,balance,version,snapshot,author_id,reason)
    SELECT t.lab_id,t.clinic_id,t.batch_number,t.source,t.organization,t.payer_key,b.as_of,550000,t.version,
        jsonb_build_object('fixture',b.report->>'fixture'),t.approved_by,'QA'
    FROM trial_work_transfers t JOIN trial_import_batches b ON b.lab_id=t.lab_id AND b.number=t.batch_number;
INSERT INTO clinic_advances(lab_id,clinic_id,amount,reference,author_id,request_hash)
    SELECT lab_id,clinic_id,50000,'Opening QA',author_id,version FROM clinic_openings;
INSERT INTO clinic_opening_lines(lab_id,clinic_id,external_key,legacy_number,title,balance,advance_id)
    SELECT lab_id,clinic_id,'O-01','0017','Test charge',600000,NULL::uuid FROM clinic_openings
    UNION ALL SELECT lab_id,clinic_id,'',NULL,'Credit',-amount,id FROM clinic_advances;
INSERT INTO clinic_opening_allocations(lab_id,clinic_id,line_id,advance_id,amount,author_id)
    SELECT l.lab_id,l.clinic_id,l.id,a.id,24005,a.author_id FROM clinic_opening_lines l
    JOIN clinic_advances a USING (lab_id,clinic_id) WHERE l.balance>0;
-- A synthetic bank receipt distinct from the opening credit. Keep its original designation.
INSERT INTO clinic_advances(lab_id,clinic_id,amount,reference,author_id,request_hash,received_on,method,payment_purpose)
    SELECT lab_id,clinic_id,1000,'Test bank receipt',author_id,md5(version||'QA receipt'),as_of+1,'bank',
        '{"text":"Долг № 0017","count":1,"assigned":1000,"matches":[{"kind":"opening","number":"0017","label":"Начальный долг № 0017","date":null,"orders":["0017"],"balance":575995,"applied":1000}]}'::jsonb
    FROM clinic_openings;
INSERT INTO clinic_opening_allocations(lab_id,clinic_id,line_id,advance_id,amount,author_id)
    SELECT l.lab_id,l.clinic_id,l.id,a.id,a.amount,a.author_id FROM clinic_opening_lines l
    JOIN clinic_advances a USING(lab_id,clinic_id) WHERE l.legacy_number='0017' AND a.method='bank';
INSERT INTO documents (id,lab_id,order_id,kind,number,snapshot,total) VALUES
    ('50000000-0000-4000-8000-000000000001','10000000-0000-4000-8000-000000000001',
     '40000000-0000-4000-8000-000000000001','invoice',1,'{"title":"Synthetic snapshot"}',25000);
INSERT INTO document_revisions (lab_id,document_id,revision,snapshot,total,valid_from,replaced_by) VALUES
    ('10000000-0000-4000-8000-000000000001','50000000-0000-4000-8000-000000000001',
     1,'{"title":"Synthetic historical snapshot"}',22000,'2090-01-01T10:00:00Z','30000000-0000-4000-8000-000000000001');
UPDATE documents SET revision=2 WHERE id='50000000-0000-4000-8000-000000000001';
INSERT INTO payments (lab_id,document_id,amount,reference,author_id,order_id,received_on,office_method,office_note) VALUES
    ('10000000-0000-4000-8000-000000000001','50000000-0000-4000-8000-000000000001',
     10000,'Synthetic partial payment','30000000-0000-4000-8000-000000000001',
     '40000000-0000-4000-8000-000000000001','2090-01-03','card','Synthetic receipt note');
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
INSERT INTO trial_stock_imports(lab_id,batch_number,revision,file_sha256,snapshot,author_id,applied_at,applied_by,decision)
    SELECT lab_id,number,1,file_sha256,report,author_id,now(),author_id,jsonb_build_object('reason',report->>'fixture')
        FROM trial_import_batches;
INSERT INTO stock_opening_materials(lab_id,material_id,batch_number,revision,source,organization,external_key)
    SELECT m.lab_id,m.id,b.number,1,b.source,b.organization,'M-01'
        FROM materials m JOIN trial_import_batches b ON b.lab_id=m.lab_id WHERE m.sku='RESTORE-QA';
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

-- A correction in each laboratory with identical lot labels and revision,
-- but different costs. Only the chosen lab's balance may survive a scoped restore.
INSERT INTO materials(lab_id,sku,name,unit,minimum,target,stock,reserved)
    SELECT id,'CORR','Corrected material','г',0,0,750,0 FROM labs;

-- One open transit hold per lab. The same label and date must not conflate carriers.
INSERT INTO users(lab_id,name,email,password_hash,role)
    SELECT id,'Courier',id::text||'@courier.invalid','!','courier' FROM labs;
INSERT INTO logistics_requests(lab_id,clinic_id,kind,address,contact,visit_date,window_from,window_to,comment,
        courier,courier_id,status)
    SELECT c.lab_id,c.id,'pickup','QA','QA','2090-02-01','09:00','11:00','','Courier',u.id,'picked_up'
    FROM clinics c JOIN users u ON u.lab_id=c.lab_id AND u.role='courier';
INSERT INTO pickup_bot_receipts(lab_id,request_id,channel,event_key,state,attempt,issue,decision,reviewed_by,reviewed_at)
    SELECT r.lab_id,r.id,'telegram',repeat(md5(r.id::text),2),'unknown',1,'uncertain','informed',u.id,now()
    FROM logistics_requests r JOIN users u ON u.lab_id=r.lab_id AND u.role='administrator';
INSERT INTO pickup_bot_updates(channel,event_key,reply_state)
    SELECT channel,event_key,'unknown' FROM pickup_bot_receipts;
INSERT INTO logistics_shipments(lab_id,request_id,number,contents,state,holder_id,holder_name,custody_revision)
    SELECT lab_id,id,1,'Box','courier',courier_id,courier,2 FROM logistics_requests;
INSERT INTO logistics_shipment_events(lab_id,request_id,shipment_id,action,from_state,to_state,holder_name,author_id)
    SELECT lab_id,request_id,id,'collect','origin','courier',holder_name,holder_id FROM logistics_shipments;
INSERT INTO shipment_incidents(lab_id,request_id,shipment_id,custody_revision,kind,reason,holder_id,holder_name,reported_by)
    SELECT lab_id,request_id,id,1,CASE WHEN lab_id::text LIKE '%001' THEN 'lost' ELSE 'damaged' END,
        'Label check',holder_id,holder_name,holder_id FROM logistics_shipments;
INSERT INTO stock_lots(lab_id,material_id,label,unit_cost,quantity,remaining,remaining_cost)
    SELECT lab_id,id,'QA-LOT',CASE WHEN lab_id::text LIKE '%001' THEN 10000 ELSE 20000 END,
        1000,750,CASE WHEN lab_id::text LIKE '%001' THEN 7500 ELSE 15000 END
    FROM materials WHERE sku='CORR';
UPDATE production_tasks t SET material_id=m.id,required_quantity=500,actual_quantity=250,run_quantity=500,usage_origin='runs',
    started_at=t.finished_at-interval '15 minutes'
    FROM materials m WHERE m.lab_id=t.lab_id AND m.sku='CORR';
INSERT INTO materials(lab_id,sku,name,unit,minimum,target,stock,reserved)
    SELECT id,'SECOND','Secondary supply','мл',0,0,0,0 FROM labs;
INSERT INTO production_task_supplies(lab_id,order_id,task_id,material_id,ordinal,
        required_quantity,base_material_quantity,actual_quantity,material_cost_unit)
    SELECT t.lab_id,t.order_id,t.id,m.id,1,CASE WHEN t.lab_id::text LIKE '%001' THEN 1500 ELSE 2500 END,
        1000,0,2000 FROM production_tasks t JOIN materials m ON m.lab_id=t.lab_id AND m.sku='SECOND';
UPDATE production_task_supplies SET usage_origin='declared' WHERE lab_id::text LIKE '%001';
INSERT INTO production_reserve_requests(lab_id,order_id,task_id,material_id,quantity,reason,requested_by,
        status,decided_by,decided_at,decision_note)
    SELECT s.lab_id,s.order_id,s.task_id,s.material_id,s.required_quantity-s.base_material_quantity,
        'Test',t.technician_id,'approved',r.author_id,now(),'Test'
    FROM production_task_supplies s JOIN production_tasks t ON t.id=s.task_id JOIN piecework_rates r ON r.lab_id=s.lab_id;
INSERT INTO stock_movements(lab_id,material_id,order_id,production_task_id,author_id,kind,quantity,note)
    SELECT t.lab_id,t.material_id,t.order_id,t.id,r.author_id,m.kind,m.amount,'Label check'
    FROM production_tasks t JOIN piecework_rates r ON r.lab_id=t.lab_id
    CROSS JOIN (VALUES('consume',500),('usage_return',250)) m(kind,amount);
INSERT INTO stock_movement_lots(lab_id,material_id,lot_id,movement_id,quantity,cost)
    SELECT s.lab_id,s.material_id,l.id,s.id,s.quantity,l.unit_cost*s.quantity/1000
    FROM stock_movements s JOIN stock_lots l USING(lab_id,material_id)
    WHERE s.production_task_id IS NOT NULL;
INSERT INTO manufacturing_outputs(lab_id,order_id,task_id,revision,sha256,format,bytes,estimate,author_id)
    SELECT t.lab_id,t.order_id,t.id,1,repeat('a',64),'stl',134,450,t.technician_id FROM production_tasks t;
-- One historic estimate without a source must survive next to the named estimate.
UPDATE manufacturing_outputs SET estimate_basis='software',estimate_program='CAM QA' WHERE lab_id::text LIKE '%001';
INSERT INTO manufacturing_blanks(lab_id,material_id,lot_id,code)
    SELECT lab_id,material_id,lot_id,'DISK-A' FROM dental_task_lots;
INSERT INTO manufacturing_runs(lab_id,order_id,task_id,item_id,output_id,material_id,lot_id,movement_id,
        job,run,method,basis,outcome,reason,reference,quantity,loss,author_id,input_hash)
    SELECT t.lab_id,t.order_id,t.id,t.item_id,v.id,t.material_id,a.lot_id,m.id,
        'CAM-01','1','mill','report','done','','QA',500,0,t.technician_id,repeat('b',64)
    FROM production_tasks t JOIN manufacturing_outputs v ON v.task_id=t.id
    JOIN stock_movements m ON m.production_task_id=t.id AND m.kind='consume'
    JOIN stock_movement_lots a ON a.movement_id=m.id;
INSERT INTO production_usage_corrections(lab_id,order_id,task_id,material_id,revision,before_usage,after_usage,returned,author_id,reason)
    SELECT s.lab_id,s.order_id,s.production_task_id,s.material_id,1,
        jsonb_build_array(jsonb_build_object('id',l.id::text,'label',l.label,'quantity',500,'cost',l.unit_cost/2)),
        jsonb_build_array(jsonb_build_object('id',l.id::text,'label',l.label,'quantity',250,'cost',l.unit_cost/4)),
        s.id,s.author_id,s.note FROM stock_movements s JOIN stock_lots l USING(lab_id,material_id)
    WHERE s.kind='usage_return';

-- A completed service is linked to both the vendor's cost and the included operation.
INSERT INTO suppliers(lab_id,name,legal_name,inn,kpp,ogrn,address,mailing_address,delivery_address,bank_name,bik,
    bank_account,correspondent_account,phone,email,signer_position,signer_name,signer_authority,contact)
    SELECT lab_id,'Service','QA','','','','','','','','','','','','qa@example.test','','','','' FROM piecework_rates;
INSERT INTO production_tasks(lab_id,order_id,item_id,position,name,planned_minutes,billing_unit,outsourced,contract_revision,finished_at)
    SELECT lab_id,order_id,item_id,1,'External',2880,'fixed',true,2,now() FROM production_tasks WHERE position=0;
INSERT INTO order_cost_entries(lab_id,order_id,category,name,planned,actual,author_id)
    SELECT t.lab_id,t.order_id,'contractor','External',85000,80000,r.author_id FROM production_tasks t
    JOIN piecework_rates r ON r.lab_id=t.lab_id WHERE t.outsourced;
INSERT INTO contract_jobs(lab_id,order_id,task_id,supplier_id,supplier_name,reference,model_ref,due_on,cost_id,
    previous_assignment,placed_by,received_at,received_by,receipt)
    SELECT t.lab_id,t.order_id,t.id,s.id,s.name,'TEST-A','Version 1',CURRENT_DATE,e.id,
        '{"external":true}',e.author_id,now(),e.author_id,'QA receipt'
    FROM production_tasks t JOIN suppliers s ON s.lab_id=t.lab_id
    JOIN order_cost_entries e ON e.lab_id=t.lab_id AND e.order_id=t.order_id WHERE t.outsourced;
INSERT INTO operations(lab_id,order_id,name,minutes,rate,included,author_id,billing_unit,billing_amount,production_task_id,contract_job_id)
    SELECT lab_id,order_id,'External',0,0,true,received_by,'fixed',0,task_id,id FROM contract_jobs;

-- Delivery and accrual are separate facts on a readiness contract.
INSERT INTO clinic_accrual_rules(lab_id,clinic_id,revision,basis,author_id)
    SELECT lab_id,clinic_id,1,'ready',approved_by FROM trial_work_transfers;
UPDATE clinics SET accrual_basis='ready',accrual_revision=1;
INSERT INTO orders(lab_id,clinic_id,number,title,case_code,doctor,source,priority,status,due_on,total,
    handover_mode,accrual_basis,accrual_revision,quality_checked_at,quality_checked_by)
    SELECT lab_id,clinic_id,7,'QC invoice','DL-102030405060','QA','digital','normal','delivered',
        '2025-02-01',450000,'self','ready',1,'2025-01-31 16:00+05',author_id FROM clinic_accrual_rules;
INSERT INTO order_items(lab_id,order_id,name,teeth,material,shade,quantity,unit_price,quality_checked_at,quality_checked_by)
    SELECT lab_id,id,'Crown','21','Zr','A2',1,450000,quality_checked_at,quality_checked_by FROM orders WHERE number=7;
INSERT INTO order_charges(lab_id,order_id,item_id,amount,ready_at,ready_by)
    SELECT i.lab_id,i.order_id,i.id,i.unit_price,i.quality_checked_at,i.quality_checked_by
    FROM order_items i JOIN orders o ON o.lab_id=i.lab_id AND o.id=i.order_id WHERE o.number=7;
INSERT INTO order_handoffs(lab_id,order_id,recipient,handed_on,author_id)
    SELECT lab_id,id,'QA','2025-02-01',quality_checked_by FROM orders WHERE number=7;
INSERT INTO ready_handoff_items(lab_id,order_id,item_id,handoff_id,amount)
    SELECT c.lab_id,c.order_id,c.item_id,h.id,c.amount FROM order_charges c JOIN order_handoffs h USING(lab_id,order_id);
-- The same receipt includes a free item, with a different private reason in each lab.
INSERT INTO order_items(lab_id,order_id,name,teeth,material,shade,quantity,unit_price,quality_checked_at,quality_checked_by,no_charge,pricing_source)
    SELECT lab_id,id,'Sample','22','Zr','A2',1,0,quality_checked_at,quality_checked_by,true,'override' FROM orders WHERE number=7;
INSERT INTO order_price_events(lab_id,order_id,item_id,author_id,previous_price,new_price,reason,no_charge)
    SELECT lab_id,order_id,id,quality_checked_by,450000,0,'QA sample '||lab_id,true FROM order_items WHERE no_charge;
INSERT INTO free_handoff_items(lab_id,order_id,item_id,handoff_id)
    SELECT i.lab_id,i.order_id,i.id,h.id FROM order_items i JOIN order_handoffs h USING(lab_id,order_id) WHERE i.no_charge;
INSERT INTO charge_followups(lab_id,clinic_id,order_id,item_id,revision,disputed,expectation,
    expected_on,expected_amount,outstanding,effective,note,author_id)
    SELECT c.lab_id,o.clinic_id,c.order_id,c.item_id,1,true,'promised','2025-02-15',250000,
        c.amount,c.amount,'QA note',c.ready_by FROM order_charges c JOIN orders o ON o.lab_id=c.lab_id AND o.id=c.order_id;
-- The clinic has reverted to the general price. Its next edit must use revision 2.
INSERT INTO catalog_items(lab_id,name,sku,unit,price,tariff_revision)
    SELECT id,'Crown','RESTORE-ZR','шт.',450000,3 FROM labs;
INSERT INTO clinic_price_history(lab_id,clinic_id,catalog_item_id,revision,previous_price,new_price,changed_by)
    SELECT i.lab_id,o.clinic_id,i.id,v.rev,v.before_price,v.after_price,o.quality_checked_by
    FROM catalog_items i JOIN orders o USING(lab_id)
    CROSS JOIN (VALUES (1,NULL,420000),(2,420000,NULL)) AS v(rev,before_price,after_price)
    WHERE i.sku='RESTORE-ZR' AND o.number=7;
INSERT INTO order_lead_history(lab_id,order_id,revision,technician_id,lead_name,changed_by)
    SELECT o.lab_id,o.id,1,t.id,t.name,a.id FROM orders o
    JOIN users t ON t.lab_id=o.lab_id AND t.role='technician'
    JOIN users a ON a.lab_id=o.lab_id AND a.role='administrator'
    WHERE o.number=7;
INSERT INTO packing_lists(lab_id,number,author_id)
    SELECT lab_id,1,changed_by FROM order_lead_history WHERE revision=1;
INSERT INTO packing_places(lab_id,list_id,position,order_id,item_id,checked_at)
    SELECT o.lab_id,b.id,1,o.id,i.id,i.quality_checked_at FROM orders o
    JOIN packing_lists b ON b.lab_id=o.lab_id JOIN order_items i ON i.lab_id=o.lab_id AND i.order_id=o.id
    WHERE o.number=7 AND i.teeth='21';
