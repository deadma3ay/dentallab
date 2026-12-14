<?php
declare(strict_types=1);
require_once __DIR__.'/cad-status.php';

// Work out the queue and totals first. Load detailed positions, staff and
// shipment history for the selected 30 orders only, in the same SQL snapshot.
function journalQueue(PDO $db,array $scope,bool $finance,bool $single,string $extra,string $where,int $offset,array $params,?string $viewer=null,bool $owner=false): array {
    [$day,$term,$lab]=$scope;
    // Choose the most urgent matching wait before pagination. A coordinator
    // keeps the case after the deadline, when their backup also sees it.
    $wait=$single?'':($params['wait']??'');
    $match=match($wait) {
        '','active'=>'true',
        'mine'=>'lead_id=viewer OR (overdue AND backup_id=viewer)',
        'overdue'=>'overdue',
        'question','cad','stock'=>"kind='$wait'",
        default=>throw new RequestError('Неизвестный фильтр ожиданий.',422),
    };
    $personal=$where==='attention';
    if ($personal) $where='personal';
    if ($wait!=='') $where="($where) AND wait_id IS NOT NULL";
    $money=$finance?'COALESCE(inv.due,charges.amount+COALESCE(adj.delta,0)-COALESCE(cash.paid,0)-COALESCE(credits.paid,0),0)':'NULL::bigint';
    $ledger=$finance?'LEFT JOIN (SELECT order_id,sum(amount) AS amount FROM order_charges
            WHERE lab_id=(SELECT lab FROM input) GROUP BY order_id) charges ON charges.order_id=o.id
        LEFT JOIN ('.journalInvoiceShares(false,$single||$term!=='').') inv ON inv.order_id=o.id
        LEFT JOIN dental_released_adjustments adj ON adj.lab_id=o.lab_id AND adj.order_id=o.id
        LEFT JOIN (SELECT order_id,sum(amount) AS paid FROM payments WHERE lab_id=? AND document_id IS NULL GROUP BY order_id)
            cash ON cash.order_id=o.id
        LEFT JOIN (SELECT order_id,sum(amount) AS paid FROM dental_open_allocations WHERE lab_id=? GROUP BY order_id)
            credits ON credits.order_id=o.id':'';
    $args=$scope;
    array_splice($args,3,0,[$viewer]);
    if ($finance) array_push($args,$lab,$lab,$lab);
    // Locate the active order only inside the same filtered, authorised result.
    // An order that has left the queue cannot reveal its neighbours.
    $start=(string)$offset;
    if (!$single&&isset($params['anchor'])) {
        $args[]=id($params['anchor']);
        $start="(SELECT COALESCE((SELECT ((row_no-1)/30)*30 FROM indexed WHERE id=?),$offset))";
    }

    $searchJoin=$searchWhere='';
    if ($term!=='') {
        // Use the UTF-8 ctype for Cyrillic even on a C-locale restore. Keep
        // the deterministic fallback on hosts without this system collation.
        $unicode=$db->query("SELECT to_regcollation('pg_catalog.\"C.utf8\"') IS NOT NULL")->fetchColumn();
        $fields="concat_ws(' ',o.case_code,o.clinic_reference,c.name,o.doctor,o.title,i.works,i.codes,lead.lead_name)";
        $haystack=$unicode?"lower($fields COLLATE pg_catalog.\"C.utf8\")":"dental_fold($fields)";
        // Match compound phrases across work names and SKUs as well as a single FDI number.
        $searchJoin="JOIN clinics c ON c.lab_id=o.lab_id AND c.id=o.clinic_id
            LEFT JOIN dental_order_leads lead ON lead.lab_id=o.lab_id AND lead.order_id=o.id
            LEFT JOIN (SELECT order_id,string_agg(DISTINCT name,', ') AS works,string_agg(sku,' ') AS codes,
                string_agg(NULLIF(teeth,''),', ' ORDER BY id) AS teeth FROM order_items
                WHERE lab_id=(SELECT lab FROM input) GROUP BY order_id) i ON i.order_id=o.id";
        $searchWhere="AND (o.number::text=inp.term OR strpos($haystack,inp.term)>0
            OR o.id IN (SELECT t.order_id FROM production_tasks t
                JOIN order_items line ON line.lab_id=t.lab_id AND line.order_id=t.order_id AND line.id=t.item_id
                WHERE t.lab_id=(SELECT lab FROM input) AND line.canceled_at IS NULL
                    AND NOT t.outsourced AND strpos(dental_fold(t.assignee),(SELECT term FROM input))>0)
            OR o.id IN (SELECT t.order_id FROM trial_work_transfers t JOIN trial_archive_orders a
                ON a.lab_id=t.lab_id AND a.batch_number=t.batch_number AND a.external_key=t.external_key
                WHERE t.lab_id=(SELECT lab FROM input)
                AND strpos(dental_fold(concat_ws(' ',a.legacy_number,t.prior_case,t.external_key)),(SELECT term FROM input))>0)
            OR (inp.term ~ '^[1-4][1-8]$' AND inp.term=ANY(regexp_split_to_array(i.teeth,'[ ,]+'))))";
    }
    $missingSource="CASE WHEN o.status IN ('accepted','production','modeling','quality') THEN
        CASE WHEN o.source='none' THEN false
            WHEN o.source='physical' AND EXISTS (SELECT 1 FROM order_items m WHERE m.lab_id=o.lab_id
                AND m.order_id=o.id AND m.input_kind IN ('physical','both')) THEN false
            WHEN o.source='digital' THEN CASE WHEN EXISTS (SELECT 1 FROM cad_series s WHERE s.lab_id=o.lab_id AND s.order_id=o.id)
                THEN NOT COALESCE(dental_source_ready(o.lab_id,o.id,o.digital_source_ref),false)
                ELSE COALESCE(o.digital_source_ref,'')='' END
            ELSE NOT EXISTS(SELECT 1 FROM logistics_requests l WHERE l.lab_id=o.lab_id AND l.order_id=o.id
                AND l.kind='pickup' AND l.status='completed') END ELSE false END";
    $unplanned="oi.canceled_at IS NULL AND NOT EXISTS(SELECT 1 FROM production_tasks pt
        WHERE pt.lab_id=oi.lab_id AND pt.order_id=oi.order_id AND pt.item_id=oi.id)";
    $missingSample="oi.input_kind IN ('physical','both') AND oi.canceled_at IS NULL
        AND NOT dental_samples_ready(oi.lab_id,oi.order_id,oi.id)";
    $pendingQuality="oi.quality_checked_at IS NULL AND NOT EXISTS(SELECT 1 FROM dental_open_fitting_items f
        WHERE f.lab_id=oi.lab_id AND f.item_id=oi.id) AND EXISTS (SELECT 1 FROM production_tasks t
        WHERE t.lab_id=oi.lab_id AND t.order_id=oi.order_id AND t.item_id=oi.id
        GROUP BY t.item_id HAVING bool_and(t.finished_at IS NOT NULL))";

    // The full journal is sorted by urgency for the lab. Only the action
    // filter narrows the queue to this workspace, before totals and paging.
    $mine='lead_id=viewer OR (overdue AND backup_id=viewer)';
    $vacancy="EXISTS (SELECT 1 FROM production_tasks t
        JOIN order_items oi ON oi.lab_id=t.lab_id AND oi.order_id=t.order_id AND oi.id=t.item_id
        LEFT JOIN piecework_codes w ON w.lab_id=t.lab_id AND w.id=t.work_code_id
        WHERE t.lab_id=o.lab_id AND t.order_id=o.id AND oi.canceled_at IS NULL
            AND NOT t.outsourced AND t.technician_id IS NULL AND t.assignee=''
            AND t.finished_at IS NULL AND t.started_at IS NULL AND w.dispatch IS DISTINCT FROM 'scan')";
    $prioritize=$personal?"($mine) DESC NULLS LAST,":'';
    $helpNeeded=$owner?"o.id IN (SELECT h.order_id FROM dental_open_task_help h WHERE h.lab_id=(SELECT lab FROM input)
        AND h.answered_at IS NULL)":"false";
    $workFilter='true';
    if ($personal) {
        $manager=$owner?'true':'false';
        // A payment does not close an outstanding handoff act. Check this
        // before paging, independently of access to the payment ledger.
        $papers="EXISTS (SELECT 1 FROM order_handoffs h
            WHERE h.lab_id=o.lab_id AND h.order_id=o.id AND NOT EXISTS (
                SELECT 1 FROM dental_current_documents a WHERE a.lab_id=h.lab_id AND a.order_id=h.order_id
                    AND a.handoff_id=h.id AND a.kind='act'))";
        if ($owner) $papers.=" OR (o.status IN ('delivered','closed') AND o.total>0
            AND charges.amount=o.total AND EXISTS (SELECT 1 FROM clinics c WHERE c.lab_id=o.lab_id
                AND c.id=o.clinic_id AND c.billing_mode IN ('per_order','monthly'))
            AND NOT EXISTS (SELECT 1 FROM dental_current_documents d
                WHERE d.lab_id=o.lab_id AND d.order_id=o.id AND d.kind='invoice')
            AND NOT EXISTS (SELECT 1 FROM dental_current_coverage b WHERE b.lab_id=o.lab_id AND b.order_id=o.id))";
        $workFilter="CASE
            WHEN o.help_needed THEN true
            WHEN sp.awaiting_receipt OR sp.need_return THEN true
            WHEN o.handover_mode IS NOT NULL AND NOT o.warranty AND ($papers) THEN true
            WHEN NOT o.active THEN o.handover_mode IS NOT NULL AND ($money)>0
            WHEN w.id IS NOT NULL THEN COALESCE(w.mine,false)
            WHEN o.paused THEN false
            WHEN o.status IN ('new','waiting') THEN NOT EXISTS (
                SELECT 1 FROM order_clarifications q WHERE q.lab_id=o.lab_id AND q.order_id=o.id AND q.state='waiting')
                AND ($manager OR NOT EXISTS (SELECT 1 FROM order_items oi WHERE oi.lab_id=o.lab_id AND oi.order_id=o.id
                    AND oi.canceled_at IS NULL AND oi.unit_price<=0 AND NOT oi.no_charge))
            WHEN sp.awaiting_review OR sp.rejected OR o.draft_ready THEN true
            WHEN o.status='ready' THEN o.handover_mode='self'
            WHEN o.allow_partial_handoff AND o.handover_mode='self' AND EXISTS (
                SELECT 1 FROM order_items oi WHERE oi.lab_id=o.lab_id AND oi.order_id=o.id
                    AND oi.quality_checked_at IS NOT NULL AND oi.canceled_at IS NULL
                    AND NOT EXISTS (SELECT 1 FROM order_handoff_items h WHERE h.lab_id=oi.lab_id AND h.order_id=oi.order_id AND h.item_id=oi.id)) THEN true
            WHEN fit.status IN ('packed','returning') THEN true
            WHEN fit.status='doctor' THEN false
            WHEN EXISTS (SELECT 1 FROM order_items oi WHERE oi.lab_id=o.lab_id AND oi.order_id=o.id AND ($missingSample))
                THEN sp.order_id IS NULL
            WHEN NOT $manager THEN false
            WHEN o.status='quality' OR fit.can_pack OR (o.source='digital' AND ($missingSource)) THEN true
            WHEN $vacancy THEN true
            ELSE EXISTS (SELECT 1 FROM order_items oi WHERE oi.lab_id=o.lab_id AND oi.order_id=o.id
                AND ((o.planned_production AND $unplanned) OR (o.allow_partial_handoff AND $pendingQuality)))
        END";
    }

    return journalPage($db,"WITH input AS (SELECT ?::date AS today,dental_fold(?::text) AS term,?::uuid AS lab,?::uuid AS viewer),
    candidates AS MATERIALIZED (
        SELECT o.lab_id,o.id,o.number,o.status,o.due_on,o.planned_production,o.allow_partial_handoff,
            o.handover_mode,o.clinic_id,o.warranty,o.total,o.delivery_draft IS NOT NULL AS draft_ready,
            o.source,o.digital_source_ref,o.production_paused_at IS NOT NULL AS paused,$helpNeeded AS help_needed,
            o.status NOT IN ('canceled','delivered','closed') AS active,inp.today,
            CASE WHEN inp.term='' THEN 0 WHEN o.number::text=inp.term THEN 3
                WHEN dental_fold(o.case_code)=inp.term THEN 2
                WHEN dental_fold(o.clinic_reference)=inp.term THEN 1 ELSE 0 END AS exact
        FROM orders o CROSS JOIN input inp $searchJoin
        WHERE o.lab_id=inp.lab $extra $searchWhere
    ), fittings AS (
        SELECT DISTINCT ON (f.order_id) f.order_id,f.visit_date,left(f.window_from::text,5) AS fitting_time,f.status,f.conflict,
            NOT EXISTS(SELECT 1 FROM fitting_items fi JOIN production_tasks t ON t.id=fi.checkpoint
                WHERE fi.lab_id=f.lab_id AND fi.fitting_id=f.id AND t.finished_at IS NULL) AS can_pack
        FROM order_fittings f WHERE f.lab_id=(SELECT lab FROM input) AND f.status NOT IN ('completed','canceled')
        ORDER BY f.order_id,f.visit_date,f.window_from,f.id
    ), samples AS (
        SELECT a.order_id,
            (array_agg(jsonb_build_object('id',p.id,'date',p.visit_date,'start',left(p.window_from::text,5),
                'end',left(p.window_to::text,5),'status',p.status,'assigned',p.courier<>'')
                ORDER BY p.visit_date,p.window_from,p.id) FILTER (WHERE s.state='origin' AND p.status NOT IN ('canceled','completed')))[1] AS next_pickup,
            bool_or(s.state='courier') AS awaiting_receipt,
            bool_or(s.state='received' AND v.shipment_id IS NULL) AS awaiting_review,
            bool_or((v.decision='rejected' OR p.status='canceled') AND EXISTS (SELECT 1 FROM sample_items b WHERE b.lab_id=a.lab_id
                AND b.order_id=a.order_id AND b.shipment_id=s.id AND b.replaced_at IS NULL)) AS rejected,
            bool_or((o.status='canceled' OR dental_sample_canceled(a.lab_id,a.order_id,s.id)) AND s.state='received' AND NOT EXISTS(
                SELECT 1 FROM logistics_shipments ret JOIN logistics_requests r ON r.lab_id=ret.lab_id AND r.id=ret.request_id
                WHERE ret.lab_id=a.lab_id AND ret.return_sample_id=s.id AND r.status<>'canceled')) AS need_return,
            bool_or(NOT p.local_intake AND p.visit_date=o.today AND p.status<>'canceled') AS visit_today
        FROM candidates o JOIN sample_assignments a ON a.lab_id=o.lab_id AND a.order_id=o.id
            JOIN logistics_shipments s ON a.shipment_id=s.id AND s.lab_id=a.lab_id
            JOIN logistics_requests p ON p.lab_id=a.lab_id AND p.id=a.request_id
            LEFT JOIN sample_reviews v ON v.lab_id=a.lab_id AND v.shipment_id=s.id
        WHERE a.withdrawn_at IS NULL GROUP BY a.order_id
    ), open_waits AS (
        SELECT w.id,w.order_id,w.lab_id,w.kind,w.opened_at,w.deadline,w.deadline<=statement_timestamp() AS overdue,
            r.lead_id,r.backup_id,inp.viewer,count(*) OVER (PARTITION BY w.order_id) AS total
        FROM input inp JOIN order_waits w ON w.lab_id=inp.lab AND w.closed_at IS NULL
        JOIN order_wait_rules r ON r.lab_id=w.lab_id AND r.kind=w.kind AND r.revision=w.revision
    ), first_wait AS (
        SELECT DISTINCT ON (order_id) order_id,id,deadline,overdue,($mine) AS mine
        FROM open_waits WHERE $match ORDER BY order_id,$prioritize deadline,opened_at,id
    ), flags AS (
        SELECT o.id,o.number,o.active,o.exact,o.today,o.due_on,fit.visit_date AS fitting_date,o.help_needed,
            least(o.due_on,fit.visit_date) AS control_date,$money AS balance,
            ($workFilter) AS personal,w.id AS wait_id,CASE WHEN w.overdue THEN w.deadline END AS wait_late,
            o.help_needed OR COALESCE(sp.awaiting_receipt OR sp.need_return,false) OR CASE
                WHEN NOT o.active THEN false
                WHEN w.id IS NOT NULL THEN true
                WHEN least(o.due_on,fit.visit_date)<o.today OR o.status IN ('new','waiting','quality','ready')
                    OR fit.conflict OR fit.can_pack OR o.paused THEN true
                WHEN $missingSource THEN true
                WHEN $vacancy OR EXISTS (SELECT 1 FROM dental_production_demands t WHERE t.lab_id=o.lab_id AND t.order_id=o.id
                    AND t.finished_at IS NULL AND t.required_quantity>t.reserved_quantity) THEN true
                WHEN EXISTS (SELECT 1 FROM order_items oi WHERE oi.lab_id=o.lab_id AND oi.order_id=o.id
                    AND ((o.planned_production AND $unplanned) OR ($missingSample)
                        OR (o.allow_partial_handoff AND $pendingQuality))) THEN true
                WHEN o.allow_partial_handoff THEN
                    (SELECT count(*) FROM order_items oi WHERE oi.lab_id=o.lab_id AND oi.order_id=o.id
                        AND oi.quality_checked_at IS NOT NULL)>
                    (SELECT count(*) FROM order_handoff_items h WHERE h.lab_id=o.lab_id AND h.order_id=o.id)
                ELSE false END AS attention,
            COALESCE(sp.visit_today,false) OR EXISTS (SELECT 1 FROM logistics_requests l WHERE l.lab_id=o.lab_id
                AND l.order_id=o.id AND l.status<>'canceled' AND l.visit_date=o.today) AS visit_today,
            o.id IN (SELECT h.order_id FROM order_handoffs h WHERE h.lab_id=(SELECT lab FROM input)
                GROUP BY h.order_id HAVING max(h.handed_on)=(SELECT today FROM input)) AS handed_today
        FROM candidates o LEFT JOIN fittings fit ON fit.order_id=o.id LEFT JOIN samples sp ON sp.order_id=o.id
        LEFT JOIN first_wait w ON w.order_id=o.id
        $ledger
    ), found AS (SELECT id,number,active,exact,today,control_date,balance,attention,visit_today,wait_id,wait_late,help_needed FROM flags WHERE $where),
    indexed AS (SELECT id,row_number() OVER queue AS row_no,lag(id) OVER queue AS prev_id,lead(id) OVER queue AS next_id
        FROM found WINDOW queue AS (ORDER BY exact DESC,attention DESC,wait_late NULLS LAST,active DESC,control_date,number DESC)),
    selection AS (SELECT * FROM indexed ORDER BY row_no LIMIT 30 OFFSET $start),
    details AS (
        SELECT f.*,s.row_no,s.prev_id,s.next_id,o.lab_id AS scope_lab,o.title,o.case_code,o.clinic_reference,
            o.reference_duplicate_of,o.clinic_id,c.name AS clinic,o.doctor,o.doctor_id,o.status,o.source,
            (o.created_at AT TIME ZONE dental_zone(o.lab_id))::date AS created_on,
            o.due_on,o.handover_mode,o.warranty,o.total,o.branch_snapshot->>'name' AS branch,o.planned_production,
            fit.visit_date AS fitting_date,fit.fitting_time,fit.status AS fitting_status,fit.conflict AS fitting_conflict,
            fit.can_pack AS fitting_ready,o.production_paused_at IS NOT NULL AS paused,o.delivery_draft IS NOT NULL AS draft_ready,
            o.allow_partial_handoff,o.accrual_basis,o.accrual_revision,h.handed_on,h.first_handed_on,
            charges.first_charged_on,charges.last_charged_on,c.billing_mode,h.handoff_count,h.act_count,
            inv.id AS invoice_id,inv.number AS invoice_number,
            COALESCE(charges.amount,CASE WHEN charges.handed_count>0 THEN 0 END) AS charged,
            charges.handed_count,i.item_count,i.checked_count,i.pending_quality,i.canceled_count,i.unpriced,
            i.cad_blocked_count,i.available_count,
            o.planned_production AND i.unplanned AS needs_plan,
            i.works,i.teeth,i.shades,t.shortage,t.assignee,o.branch_snapshot->>'id' AS branch_id,
            lead.technician_id AS lead_id,lead.lead_name,COALESCE(lead.revision,0) AS lead_revision,
            COALESCE(i.missing_sample,false) AS missing_sample,sp.next_pickup,
            COALESCE(i.missing_sample AND sp.order_id IS NULL,false) AS unassigned_samples,
            COALESCE(sp.awaiting_receipt,false) AS awaiting_receipt,COALESCE(sp.awaiting_review,false) AS awaiting_review,
            COALESCE(sp.rejected,false) AS rejected_sample,COALESCE(sp.need_return,false) AS need_return,
            EXISTS(SELECT 1 FROM cad_series x WHERE x.lab_id=o.lab_id AND x.order_id=o.id) AS has_files,
            ".ORDER_SCAN_STATE." AS scan_state,$missingSource AS missing_source
        FROM selection s JOIN found f ON f.id=s.id JOIN orders o ON o.id=s.id AND o.lab_id=(SELECT lab FROM input)
        LEFT JOIN dental_order_leads lead ON lead.lab_id=o.lab_id AND lead.order_id=o.id
        JOIN clinics c ON c.lab_id=o.lab_id AND c.id=o.clinic_id
        LEFT JOIN fittings fit ON fit.order_id=o.id LEFT JOIN samples sp ON sp.order_id=o.id
        LEFT JOIN dental_current_coverage cov ON cov.lab_id=o.lab_id AND cov.order_id=o.id
        LEFT JOIN dental_current_documents inv ON inv.lab_id=o.lab_id AND inv.order_id=COALESCE(cov.anchor_order_id,o.id)
            AND inv.kind='invoice' AND inv.handoff_id IS NULL
        LEFT JOIN LATERAL (SELECT min(r.handed_on) AS first_handed_on,max(r.handed_on) AS handed_on,
            count(*) AS handoff_count,count(a.id) AS act_count
            FROM order_handoffs r LEFT JOIN dental_current_documents a ON a.lab_id=r.lab_id AND a.order_id=r.order_id
                AND a.kind='act' AND a.handoff_id=r.id
            WHERE r.lab_id=o.lab_id AND r.order_id=o.id) h ON true
        LEFT JOIN LATERAL (SELECT sum(amount) AS amount,min(charged_on) AS first_charged_on,max(charged_on) AS last_charged_on,
            (SELECT count(*) FROM order_handoff_items handed WHERE handed.lab_id=o.lab_id AND handed.order_id=o.id) AS handed_count
            FROM dental_charge_events WHERE lab_id=o.lab_id AND order_id=o.id) charges ON true
        LEFT JOIN LATERAL (SELECT string_agg(DISTINCT name,', ') AS works,string_agg(sku,' ') AS codes,
            string_agg(NULLIF(teeth,''),', ' ORDER BY id) AS teeth,string_agg(DISTINCT NULLIF(shade,''),', ') AS shades,
            count(*) AS item_count,count(quality_checked_at) AS checked_count,count(canceled_at) AS canceled_count,
            bool_or(unit_price<=0 AND NOT no_charge AND canceled_at IS NULL) AS unpriced,
            bool_or($unplanned) AS unplanned,bool_or($missingSample) AS missing_sample,
            bool_or(oi.canceled_at IS NULL AND NOT gate.blocked AND ($pendingQuality)) AS pending_quality,
            count(*) FILTER(WHERE gate.blocked) AS cad_blocked_count,
            count(*) FILTER(WHERE NOT gate.blocked AND oi.canceled_at IS NULL AND oi.quality_checked_at IS NOT NULL
                AND NOT EXISTS(SELECT 1 FROM order_handoff_items h WHERE h.lab_id=oi.lab_id AND h.order_id=oi.order_id AND h.item_id=oi.id)
                AND NOT EXISTS(SELECT 1 FROM delivery_items d WHERE d.lab_id=oi.lab_id AND d.order_id=oi.order_id
                    AND d.item_id=oi.id AND d.released_at IS NULL)) AS available_count
            FROM order_items oi CROSS JOIN LATERAL (
                SELECT o.source='digital' AND COALESCE(oi.input_kind,'digital') IN ('digital','both') AND oi.canceled_at IS NULL
                    AND NOT EXISTS(SELECT 1 FROM order_handoff_items h WHERE h.lab_id=oi.lab_id AND h.order_id=oi.order_id AND h.item_id=oi.id)
                    AND dental_cad_blocked(oi.lab_id,oi.order_id,oi.id) AS blocked OFFSET 0
            ) gate WHERE lab_id=o.lab_id AND order_id=o.id) i ON true
        LEFT JOIN LATERAL (SELECT bool_or(required_quantity>reserved_quantity) AS shortage,
            string_agg(DISTINCT NULLIF(assignee,''),', ') AS assignee
            FROM dental_production_demands WHERE lab_id=o.lab_id AND order_id=o.id AND finished_at IS NULL) t ON true
    ), page AS (SELECT f.*,
        (SELECT jsonb_build_object('kind',w.kind,'total',w.total,'deadline',w.deadline,'overdue',w.overdue,
            'elapsed',greatest(0,floor(extract(epoch FROM statement_timestamp()-w.opened_at)/60))::int,
            'lead',aa.name,'backup',bb.name,'mine',w.lead_id=w.viewer OR (w.overdue AND w.backup_id=w.viewer))
            FROM open_waits w JOIN users a ON a.id=w.lead_id AND a.lab_id=w.lab_id
            JOIN users b ON b.id=w.backup_id AND b.lab_id=w.lab_id
            JOIN users aa ON aa.id=COALESCE(a.login_user_id,a.id) AND aa.lab_id=w.lab_id
            JOIN users bb ON bb.id=COALESCE(b.login_user_id,b.id) AND bb.lab_id=w.lab_id
            WHERE w.id=f.wait_id AND w.lab_id=f.scope_lab) AS wait,
        CASE WHEN f.status='closed' THEN (SELECT (max(e.created_at) AT TIME ZONE dental_zone(f.scope_lab))::date
            FROM order_events e WHERE e.lab_id=f.scope_lab AND e.order_id=f.id AND e.status='closed') END AS closed_on,
        (SELECT string_agg(DISTINCT NULLIF(t.assignee,''),', ' ORDER BY NULLIF(t.assignee,'')) FROM production_tasks t
            WHERE t.lab_id=f.scope_lab AND t.order_id=f.id) AS technicians,
        (SELECT jsonb_build_object('kind',l.kind,'status',l.status,'date',l.visit_date)
            FROM logistics_requests l WHERE l.lab_id=f.scope_lab AND l.order_id=f.id AND l.status<>'canceled'
            ORDER BY (l.status IN ('on_way','picked_up')) DESC,(l.status IN ('scheduled','new')) DESC,
                CASE WHEN l.status IN ('scheduled','new') THEN l.visit_date END,l.visit_date DESC,l.window_from DESC,l.id LIMIT 1) AS movement,
        tr.prior_case,archive.legacy_number
        FROM details f
        LEFT JOIN trial_work_transfers tr ON tr.lab_id=f.scope_lab AND tr.order_id=f.id
        LEFT JOIN trial_archive_orders archive ON archive.lab_id=tr.lab_id AND archive.batch_number=tr.batch_number
            AND archive.external_key=tr.external_key)
    SELECT count(*) AS count,COALESCE(sum(GREATEST(balance,0)),0) AS debt,
        EXISTS(SELECT 1 FROM open_waits) AS has_waits,
        (SELECT jsonb_agg(to_jsonb(p)-'scope_lab'-'wait_id'-'wait_late' ORDER BY row_no) FROM page p) AS rows FROM found",
        $args);
}
