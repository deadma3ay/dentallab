<?php
declare(strict_types=1);

// Each open package can need a different action. Keep the labels independent
// of the task timer and of each other. Both the list and the count filter
// use this expression, scoped to the current order o, before pagination.
const OFFICE_SAMPLE_STATES = "CASE WHEN o.source='physical' AND o.handover_mode IS NULL AND NOT o.warranty
    AND o.status IN ('new','waiting','accepted','modeling','production','quality') THEN COALESCE((
    SELECT jsonb_agg(DISTINCT CASE
        WHEN s.state='unknown' OR EXISTS (SELECT 1 FROM shipment_incidents e
            WHERE e.lab_id=s.lab_id AND e.shipment_id=s.id AND e.closed_at IS NULL) THEN 'incident'
        WHEN s.state='courier' THEN 'receive'
        WHEN v.decision='rejected' OR p.status='canceled' THEN 'replace'
        WHEN v.decision='approved' THEN 'checked'
        WHEN s.state='received' THEN CASE WHEN o.status IN ('new','waiting') THEN 'received' ELSE 'review' END
        WHEN p.status='failed' OR EXISTS (SELECT 1 FROM dental_branch_visit_checks c
            WHERE c.lab_id=p.lab_id AND c.request_id=p.id) THEN 'reschedule'
        ELSE 'pickup' END)
    FROM sample_assignments a JOIN logistics_shipments s ON s.lab_id=a.lab_id AND s.id=a.shipment_id
    JOIN logistics_requests p ON p.lab_id=a.lab_id AND p.id=a.request_id
    LEFT JOIN sample_reviews v ON v.lab_id=a.lab_id AND v.shipment_id=a.shipment_id
    WHERE a.lab_id=o.lab_id AND a.order_id=o.id AND a.withdrawn_at IS NULL
      AND EXISTS (SELECT 1 FROM sample_items b JOIN order_items i
        ON i.lab_id=b.lab_id AND i.order_id=b.order_id AND i.id=b.item_id
        WHERE b.lab_id=a.lab_id AND b.order_id=a.order_id AND b.shipment_id=a.shipment_id
            AND b.replaced_at IS NULL AND i.canceled_at IS NULL)
    ), CASE
        WHEN EXISTS (SELECT 1 FROM logistics_requests l WHERE l.lab_id=o.lab_id AND l.order_id=o.id
            AND l.kind='pickup' AND l.status='completed') THEN jsonb_build_array('legacy_received')
        WHEN EXISTS (SELECT 1 FROM logistics_requests l WHERE l.lab_id=o.lab_id AND l.order_id=o.id
            AND l.kind='pickup' AND l.status<>'canceled') THEN jsonb_build_array('legacy_pickup')
        WHEN o.status IN ('new','waiting','accepted') AND NOT (SELECT journal_enabled FROM labs WHERE id=o.lab_id)
            AND NOT EXISTS (SELECT 1 FROM production_tasks t WHERE t.lab_id=o.lab_id AND t.order_id=o.id AND t.started_at IS NOT NULL)
            AND NOT EXISTS (SELECT 1 FROM operations a WHERE a.lab_id=o.lab_id AND a.order_id=o.id)
            THEN jsonb_build_array('link') END) END";

function officeSampleFilter(array $user,array $params,array &$scope,string &$filter): void {
    $state=text($params,'sample_state','Состояние слепка',16);
    if ($state==='') return;
    manageClinic($user);
    requireValue(in_array($state,['link','pickup','receive','received','review','replace','incident','reschedule','checked',
        'legacy_received','legacy_pickup'],true),'Неизвестное состояние слепка.');
    // One approved package does not clear an outstanding check on another.
    $operator=$state==='checked'?'=':'@>';
    $filter.=" AND o.source='physical' AND (".OFFICE_SAMPLE_STATES.") $operator jsonb_build_array(?::text)";
    $scope[]=$state;
}
