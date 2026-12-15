<?php
declare(strict_types=1);
require_once __DIR__.'/order-supplies.php';
require_once __DIR__.'/quality-queue.php';

// Shared by the two order registers. Self-service scanning tasks are
// intentionally unassigned until a technician scans the package.
const ORDER_VACANCY = "EXISTS (SELECT 1 FROM production_tasks t
    JOIN order_items oi ON oi.lab_id=t.lab_id AND oi.order_id=t.order_id AND oi.id=t.item_id
    LEFT JOIN piecework_codes w ON w.lab_id=t.lab_id AND w.id=t.work_code_id
    WHERE t.lab_id=o.lab_id AND t.order_id=o.id AND oi.canceled_at IS NULL
        AND NOT t.outsourced AND t.technician_id IS NULL AND t.assignee=''
        AND t.finished_at IS NULL AND t.started_at IS NULL AND w.dispatch IS DISTINCT FROM 'scan')";

const ORDER_OWNER_HELP = "EXISTS (SELECT 1 FROM dental_open_task_help h
    WHERE h.lab_id=o.lab_id AND h.order_id=o.id AND h.answered_at IS NULL)";

const NO_LINKED_DELIVERY = "NOT EXISTS (SELECT 1 FROM logistics_requests l
    WHERE l.lab_id=o.lab_id AND l.order_id=o.id AND l.kind='delivery' AND l.status<>'canceled')";
const CAN_DRAFT_LEGACY_DELIVERY = "(o.status='ready' AND NOT o.planned_production
    AND o.handover_mode IS NULL AND ".NO_LINKED_DELIVERY.")";
// One missing act per actual handoff, independently of invoice and payment state.
const MISSING_HANDOFF_ACT = "EXISTS (SELECT 1 FROM order_handoffs h
    WHERE h.lab_id=o.lab_id AND h.order_id=o.id AND NOT EXISTS (
        SELECT 1 FROM dental_current_documents a WHERE a.lab_id=h.lab_id AND a.order_id=h.order_id
            AND a.handoff_id=h.id AND a.kind='act'))";
const OFFICE_ACTION_FIELDS = 'o.lab_id,(o.delivery_draft IS NOT NULL OR '.CAN_DRAFT_LEGACY_DELIVERY.') AS draft_ready';

// Inspect the first finished piece, even if a different one is short of material.
// The same eligibility predicate protects the controller queue. No source or
// financial details from the other positions should travel with the shortcut.
function officePieceFields(bool $owner): string {
    $inspection=$owner?"CASE WHEN o.planned_production AND o.status IN ('production','quality')
        AND (o.handover_mode IS NULL OR o.allow_partial_handoff OR o.status='quality')
        THEN (SELECT jsonb_build_object('id',i.id::text,'teeth',i.teeth)
            FROM order_items i WHERE i.lab_id=o.lab_id AND i.order_id=o.id AND ".INSPECTABLE_ITEM."
            ORDER BY i.id LIMIT 1) END AS office_check,":"";
    // Older orders can dispatch checked items by courier. Self pickup belongs
    // only to a recorded agreement in a lab with the handoff register enabled.
    return $inspection."CASE WHEN o.planned_production AND o.production_paused_at IS NULL
        AND o.status IN ('production','quality','ready','transferred')
        AND ((o.delivery_draft IS NOT NULL AND o.handover_mode IS DISTINCT FROM 'self')
            OR (o.handover_mode='self' AND o.status<>'transferred' AND (SELECT journal_enabled FROM labs WHERE id=o.lab_id)))
        THEN (SELECT jsonb_build_object('teeth',string_agg(NULLIF(i.teeth,''),', ' ORDER BY i.id),
                'count',count(*),'amount',sum(i.quantity*i.unit_price+i.price_adjustment),
                'partial',count(*)<(SELECT count(*) FROM order_items p WHERE p.lab_id=o.lab_id AND p.order_id=o.id))
            FROM order_items i WHERE i.lab_id=o.lab_id AND i.order_id=o.id AND i.canceled_at IS NULL
                AND i.quality_checked_at IS NOT NULL
                AND NOT EXISTS (SELECT 1 FROM order_handoff_items h WHERE h.lab_id=i.lab_id AND h.order_id=i.order_id AND h.item_id=i.id)
                AND NOT EXISTS (SELECT 1 FROM delivery_items d WHERE d.lab_id=i.lab_id AND d.order_id=i.order_id
                    AND d.item_id=i.id AND d.released_at IS NULL)
                AND NOT (o.source='digital' AND COALESCE(i.input_kind,'digital') IN ('digital','both')
                    AND dental_cad_blocked(i.lab_id,i.order_id,i.id))
            HAVING count(*)>0 AND (o.handover_mode IS NULL OR o.allow_partial_handoff OR
                (o.status='ready' AND count(*)=(SELECT count(*) FROM order_items p WHERE p.lab_id=o.lab_id AND p.order_id=o.id))))
        END AS office_ready,";
}

// Only return the next operation, never the private question or its author.
// Check the recipient of a material request even for an owner.
function officeNextAction(bool $owner): string {
    $production=$owner?"WHEN o.scan_state='review' THEN 'scan'
            WHEN o.status IN ('accepted','production','modeling','quality') THEN CASE
                WHEN EXISTS (SELECT 1 FROM dental_reserve_inbox r
                    WHERE r.lab_id=o.lab_id AND r.order_id=o.id AND r.reviewer_id=inp.viewer) THEN 'reserve'
                WHEN o.needs_plan THEN 'plan'
                WHEN o.office_check IS NOT NULL THEN 'check'
                WHEN o.scan_state IN ('missing','replace') THEN 'source'
                WHEN o.status='quality' THEN 'quality'
                WHEN ".ORDER_SHORT_MATERIAL." THEN 'stock'
                WHEN ".ORDER_VACANCY." THEN 'assign' END":'';
    $intake=$owner?"WHEN o.unpriced THEN 'price'":"WHEN o.unpriced THEN NULL";
    $help=$owner?"WHEN o.help_needed THEN 'help'":'';
    return "COALESCE(CASE
        WHEN o.status IN ('closed','canceled') THEN NULL
        WHEN o.status='transferred' THEN CASE WHEN o.draft_ready THEN 'delivery' END
        $help
        WHEN o.status='delivered' AND o.handover_mode IS NULL THEN 'close'
        WHEN o.status='delivered' THEN NULL
        WHEN jsonb_exists(o.sample_states,'receive') THEN 'receive'
        WHEN jsonb_exists(o.sample_states,'incident') THEN 'incident'
        WHEN o.production_paused_at IS NOT NULL THEN NULL
        WHEN o.status IN ('new','waiting') THEN CASE
            WHEN EXISTS (SELECT 1 FROM order_clarifications q
                WHERE q.lab_id=o.lab_id AND q.order_id=o.id AND q.state='waiting') THEN NULL
            $intake
            ELSE 'intake' END
        WHEN jsonb_exists(o.sample_states,'review') THEN 'review'
        WHEN jsonb_exists(o.sample_states,'link') THEN 'link'
        WHEN jsonb_exists(o.sample_states,'reschedule') THEN 'reschedule'
        WHEN jsonb_exists(o.sample_states,'replace') THEN 'replace'
        WHEN o.handover_mode='self' AND o.office_ready IS NOT NULL THEN 'handoff'
        WHEN o.draft_ready THEN 'delivery'
        $production
    END,CASE WHEN o.handover_mode IS NOT NULL AND NOT o.warranty AND o.status<>'canceled'
        AND ".MISSING_HANDOFF_ACT." THEN 'act' END)";
}

// Only the action queue must classify *all* candidates before pagination.
// In other tabs use the same rule on the twenty visible rows, with the
// authorised viewer from the same statement. Never expose the draft itself.
function officePageRows(bool $owner,string $sort,bool $classified=false): string {
    $action=$classified?'':" || jsonb_build_object('office_action',".officeNextAction($owner).")";
    return "jsonb_agg(to_jsonb(o)-'lab_id'-'draft_ready'$action ORDER BY $sort)";
}

// One order can have several visits and operations on the same local day.
// Give the row one reason without multiplying it by the number of matches.
const OFFICE_TODAY = "CASE
    WHEN o.due_on=inp.today THEN 'due'
    WHEN EXISTS (SELECT 1 FROM order_fittings f WHERE f.lab_id=o.lab_id AND f.order_id=o.id
        AND f.status<>'canceled' AND f.visit_date=inp.today) THEN 'fitting'
    WHEN EXISTS (SELECT 1 FROM logistics_requests l WHERE l.lab_id=o.lab_id AND l.order_id=o.id
        AND l.status<>'canceled' AND l.visit_date=inp.today AND NOT l.local_intake) THEN 'visit'
    WHEN EXISTS (SELECT 1 FROM order_handoffs h WHERE h.lab_id=o.lab_id AND h.order_id=o.id
        AND h.handed_on=inp.today) OR EXISTS (SELECT 1 FROM order_events e
        WHERE e.lab_id=o.lab_id AND e.order_id=o.id AND e.status='delivered'
        AND (e.created_at AT TIME ZONE inp.zone)::date=inp.today) THEN 'handed'
    WHEN EXISTS (SELECT 1 FROM production_tasks t JOIN order_items i
        ON i.lab_id=t.lab_id AND i.order_id=t.order_id AND i.id=t.item_id
        WHERE t.lab_id=o.lab_id AND t.order_id=o.id AND t.agreed_due_on=inp.today
        AND t.finished_at IS NULL AND i.canceled_at IS NULL) THEN 'task'
END";

function officeQueuePage(PDO $db,array $user,string $status,string $fields,string $where,array $scope,string $sort,int $offset,string $exact): array {
    $attention=$status==='attention';
    $field=$attention?'office_action':'today_reason';
    $reason=$attention?officeNextAction($user['role']==='owner'):OFFICE_TODAY;
    $first=$exact.($attention?"(o.office_action='help') DESC,":'');
    $eligible=$attention?"o.status<>'canceled' AND (o.status<>'closed' OR (o.handover_mode IS NOT NULL AND NOT o.warranty))":"o.status<>'canceled'";
    $rows=officePageRows($user['role']==='owner',$first.$sort,$attention);
    // Apply the authorised search scope first. Derive and count the queue
    // before LIMIT, in the same snapshot even when the last row disappears.
    $sql="WITH input AS MATERIALIZED (
            SELECT ?::uuid AS viewer,zone,(now() AT TIME ZONE zone)::date AS today
            FROM (SELECT dental_zone(?::uuid) AS zone) z
        ), candidates AS (
            SELECT $fields
            $where AND $eligible
        ), classified AS MATERIALIZED (
            SELECT o.*,$reason AS $field FROM candidates o CROSS JOIN input inp
        ), found AS (SELECT * FROM classified WHERE $field IS NOT NULL),
        page AS (SELECT * FROM found o ORDER BY $first $sort LIMIT 20 OFFSET $offset)
        SELECT (SELECT count(*) FROM found) AS count,$rows AS rows FROM page o CROSS JOIN input inp";
    $result=journalPage($db,$sql,[$user['id'],$user['lab_id'],...$scope]);
    return [json_decode($result['rows']??'[]',true,8,JSON_THROW_ON_ERROR),(int)$result['count']];
}
