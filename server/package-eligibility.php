<?php
declare(strict_types=1);

const PACKAGE_ELIGIBLE="o.handover_mode IS NULL AND NOT o.warranty AND o.status<>'canceled' AND o.total>0
    AND NOT EXISTS(SELECT 1 FROM order_items i WHERE i.lab_id=o.lab_id AND i.order_id=o.id
        AND i.canceled_at IS NULL AND i.unit_price=0 AND NOT i.no_charge)
    AND NOT EXISTS(SELECT 1 FROM dental_current_documents d WHERE d.lab_id=o.lab_id AND d.order_id=o.id AND d.kind NOT IN ('work_order','act'))
    AND NOT EXISTS(SELECT 1 FROM dental_current_coverage b WHERE b.lab_id=o.lab_id AND b.order_id=o.id)";
