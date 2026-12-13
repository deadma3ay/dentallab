<?php
declare(strict_types=1);

// Whole-order inbox, using the same previous-version fallback as
// dental_resolved_cad_sources. Item readiness still uses the scoped CAD gate.
const ORDER_SCAN_STATE = "CASE WHEN o.source='digital'
    AND o.status IN ('new','waiting','accepted','modeling','production','quality','ready') THEN (
    SELECT CASE
        WHEN bool_or(v.decision='pending') THEN 'review'
        WHEN bool_or(v.decision='rejected' AND NOT EXISTS (
            SELECT 1 FROM cad_versions prev WHERE prev.lab_id=s.lab_id AND prev.series_id=s.id
            AND prev.version<v.version AND prev.decision='approved')) THEN 'replace'
        WHEN count(*)>0 OR COALESCE(o.digital_source_ref,'')<>'' THEN 'verified'
        WHEN o.status<>'ready' THEN 'missing'
        END
    FROM cad_series s JOIN cad_versions v ON v.lab_id=s.lab_id AND v.series_id=s.id AND v.version=s.current_version
    WHERE s.lab_id=o.lab_id AND s.order_id=o.id
) END";

function scanFilter(array $user,array $params,array &$scope,string &$filter): void {
    $state=text($params,'scan_state','Состояние скана',12);
    if ($state==='') return;
    manageClinic($user);
    requireValue(in_array($state,['missing','review','replace','verified'],true),'Неизвестное состояние скана.');
    $filter.=' AND ('.ORDER_SCAN_STATE.')=?';
    $scope[]=$state;
}

// A scan is one prerequisite. Do not start a timer or promise that materials,
// equipment, a physical sample or a previous operation are ready.
const SCAN_ASSIGNEES = "FROM production_tasks t
    JOIN orders o ON o.lab_id=t.lab_id AND o.id=t.order_id
    JOIN order_items i ON i.lab_id=t.lab_id AND i.order_id=t.order_id AND i.id=t.item_id
    JOIN users u ON u.lab_id=t.lab_id AND u.id=t.technician_id AND u.role='technician' AND u.disabled_at IS NULL
    WHERE t.finished_at IS NULL AND t.started_at IS NULL AND NOT t.outsourced AND i.canceled_at IS NULL
        AND o.status IN ('accepted','modeling','production','quality') AND o.source='digital'
        AND COALESCE(i.input_kind,'digital') IN ('digital','both')
        AND dental_item_source_ready(o.lab_id,o.id,i.id,o.digital_source_ref)";

function notifyScanVerified(PDO $db,array $order,?array $targets=null): void {
    if ($order['source']!=='digital'||!$order['planned_production']||$targets===[]) return;
    $args=[$order['lab_id'],$order['id']];
    $items='';
    if ($targets!==null) {
        $items=' AND t.item_id=ANY(?::bigint[])';
        $args[]='{'.implode(',',$targets).'}';
    }
    // At most one current notice per technician and order, including multi-unit jobs.
    query($db,"INSERT INTO notifications(lab_id,user_id,type,event_key,target,reference_id)
        SELECT DISTINCT t.lab_id,t.technician_id,'scan_verified','scan-verified:'||t.order_id,'production',t.order_id
        ".SCAN_ASSIGNEES." AND t.lab_id=? AND t.order_id=? $items
        ON CONFLICT(lab_id,user_id,event_key) DO UPDATE SET read_at=NULL,deliver_at=now(),id=gen_random_uuid()", $args);
}
