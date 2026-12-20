<?php
declare(strict_types=1);
require_once __DIR__.'/package-eligibility.php';
require_once __DIR__.'/usage-corrections.php';
require_once __DIR__.'/cad-status.php';
require_once __DIR__.'/order-sample-status.php';
require_once __DIR__.'/order-actions.php';
require_once __DIR__.'/order-constructions.php';
require_once __DIR__.'/order-search.php';
require_once __DIR__.'/order-balances.php';
require_once __DIR__.'/office-draft.php';
require_once __DIR__.'/blank-allocation.php';
require_once __DIR__.'/contract-work.php';
require_once __DIR__.'/pilot-observations.php';
require_once __DIR__.'/accrual.php';
require_once __DIR__.'/receivables.php';
require_once __DIR__.'/billable-claim.php';
require_once __DIR__.'/dispatch.php';
require_once __DIR__.'/route-pickup.php';

const STAGES = [
    'new'=>['waiting','accepted','canceled'],
    'waiting'=>['accepted','canceled'],
    'accepted'=>['modeling','production','canceled'],
    'modeling'=>['production','canceled'],
    'production'=>['quality','canceled'],
    'quality'=>['production','ready','canceled'],
    'ready'=>['transferred'],
    'transferred'=>['delivered'],
    'delivered'=>['closed'],
    'closed'=>[],
    'canceled'=>[],
];
const ADMIN_ORDER_STAGES = [
    'new'=>['waiting','accepted','canceled'],
    'waiting'=>['accepted','canceled'],
    'delivered'=>['closed'],
];
const EFFECTIVE_DOCUMENT_TOTAL = '(d.total+COALESCE(correction.delta,0))';
const APPLIED_DOCUMENT_CASH = '(COALESCE(paid.sum,0)-COALESCE(refunded.sum,0)+COALESCE(incoming.sum,0)-COALESCE(outgoing.sum,0))';
const APPLIED_DOCUMENT_PAYMENTS = '('.APPLIED_DOCUMENT_CASH.'+COALESCE(advances.sum,0))';
const REFUNDABLE_DOCUMENT_PAYMENTS = 'GREATEST(0,LEAST(COALESCE(paid.sum,0)-COALESCE(refunded.sum,0),'.APPLIED_DOCUMENT_CASH.'))';

function readWorkspace(PDO $db, array $user, string $action, array $params): array {
    if (in_array($user['role'],['owner','dispatcher'],true)&&(($action==='notifications'&&($params['summary']??null)==='1')||$action==='routing-inputs')) {
        try {
            checkRoutingDay($db,$user['lab_id'],$action==='routing-inputs');
        } catch (Throwable $e) {
            if ($action==='routing-inputs') throw $e;
            error_log('Dental automatic route preparation failed: '.get_class($e).' '.$e->getCode());
        }
    }
    if ($action==='dental-projects') return dentalProjectList($db,$user,$params);
    if ($action==='office-draft') return readOfficeDraft($db,$user,$params);
    if ($action==='office-repeat-preview') return officeRepeatReview($db,$user,$params);
    if ($action==='order-reference') return journalReference($db,$user,$params);
    if ($action==='quality-models') return ['current'=>qualityModelCurrent($db,qualityModelScope($db,$user,$params))];
    if ($action==='quality-queue') return qualityQueue($db,$user,$params);
    if ($action==='pilot-observations') return pilotObservations($db,$user,$params);
    if ($action==='usage-options') return usageOptions($db,$user,$params);
    if ($action==='blank-allocation') return blankAllocation($db,$user,$params);
    if ($action==='fittings') return fittingDetail($db,$user,fittingScope($db,$user,$params['order_id']??null));
    if ($action==='trial-import') return trialInfo($db,$user,$params);
    if ($action==='trial-stock') return openingInfo($db,$user,$params);
    if ($action==='trial-balance') return balanceInfo($db,$user,$params);
    if ($action==='trial-resume-options') return resumeOptions($db,$user,$params);
    if (str_starts_with($action,'journal')) return journalRead($db,$user,$action,$params);
    if ($action==='order-sample-options') {
        manageClinic($user);
        return sampleOptions($db,$user,$params,true);
    }
    if ($action==='subscription') return readSubscription($db,$user);
    if ($action==='notifications') return readNotifications($db,$user,$params);
    if ($action==='pickup-bot-settings') return pickupBotSettings($db,$user);
    if ($action==='pickup-receipts') return pickupReceiptQueue($db,$user,$params);
    $lab = $user['lab_id'];
    $clinic = $user['clinic_id'];
    if (in_array($action, ['logistics','logistics-item'], true)) return logisticsRead($db,$user,$action,$params);
    if (in_array($action, ['stock','stock-units','material','purchases'], true)) return stockRead($db,$user,$action,$params);
    if ($action==='catalog') return catalogRead($db,$user,$params);
    if ($action==='piecework') return pieceworkReport($db,$user,$params);
    if ($action==='production-coordination') return orderLeadBoard($db,$user,$params)+reserveReviewInbox($db,$user,$params);
    if (in_array($action,['production-dispatch','production-advice'],true)) {
        $db->beginTransaction();
        try {
            $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            return $action==='production-advice'?coordinatorAdvice($db,$user,$params):taskDecision($db,$user,$params);
        } finally {
            $db->rollBack();
        }
    }
    if ($action==='piecework-settings') return pieceworkSettings($db,$user);
    if ($action==='production-shifts') return incomingShifts($db,$user,$params);
    if ($action==='production-queue') {
        $tasks=productionTasks($db,$user,empty($params['order'])?null:id($params['order']),true,
            text($params,'tag','Код бирки',87),($params['needs_estimate']??'')==='1',
            worker:text($params,'worker','Исполнитель',32),search:text($params,'q','Поиск',160));
        if ($user['role']==='technician') {
            foreach($tasks as &$task) unset($task['billing_rate'],$task['billing_included'],
                $task['labor_cost_hour'],$task['equipment_cost_hour'],$task['material_cost_unit']);
            unset($task);
        }
        return $tasks;
    }
    if ($action==='production-unplanned') return unplannedProductionOrders($db,$user);
    if ($action==='billing-preparations') return billingPreparations($db,$user,$params);
    if ($action==='reconciliation') return reconciliation($db,$user,$params);
    if ($action==='receivables') return receivables($db,$user,$params);
    if ($action==='charge-history') return chargeHistory($db,$user,$params);
    if ($action==='analytics') {
        owner($user);
        require_once __DIR__.'/analytics.php';
        $db->beginTransaction();
        try {
            $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            return laboratoryAnalytics($db,$user,$params);
        } finally {
            $db->rollBack();
        }
    }
    if ($action==='profitability') return profitability($db,$user,$params);
    if ($action==='payment-transfer-targets') return paymentTransferTargets($db,$user,$params);
    if ($action==='clinic-advances') return clinicAdvances($db,$user,$params)+
        ($user['role']==='accountant'?['finance_access'=>accountantAccess($db,$user)]:[]);
    if ($action==='receipt-targets') return receiptTargets($db,$user,$params);
    if ($action==='document-withdrawal-preview') return documentWithdrawalPreview($db,$user,$params);
    if ($action==='invoice-cancellation-preview') return invoiceCancellationPreview($db,$user,$params);
    if ($action==='advance-moves') return advanceMoves($db,$user,$params);
    if ($action==='advance-options') return advanceOptions($db,$user,$params);
    if (in_array($action,['staff','accounting-staff'],true)) return officeStaff($db,$user,$action==='accounting-staff');
    if ($action==='finance-clinics') {
        financeAccess($user);
        return query($db,'SELECT c.id,c.name,l.journal_enabled FROM clinics c JOIN labs l ON l.id=c.lab_id
            WHERE c.lab_id=? ORDER BY c.name,c.id',[$lab])->fetchAll();
    }
    if ($action==='period-document-preview') {
        $grant=invoiceReadAccess($db,$user,($params['mode']??'')==='handoff');
        $draft=periodBillingDraft($db,$user,$params);
        if ($grant) $draft['snapshot']=accountantInvoice($draft['snapshot']);
        return $draft+$grant+invoiceBankNotice($user,$draft['snapshot']['seller']);
    }
    if ($action==='warranty-claims') return warrantyClaims($db,$user,$params);
    if ($action==='warranty-quote') return billableClaimQuote($db,$user,$params);
    if ($action==='clinic-branches') return clinicBranches($db,$user,$params);
    if ($action==='clinic-doctors') return clinicDoctors($db,$user,$params);
    if ($action==='clinic-doctor-review') return clinicDoctorReview($db,$user,$params);
    if ($action==='order-constructions') return readOrderConstructions($db,$user,$params);
    if ($action==='order-filter-doctors') {
        manageClinic($user);
        return query($db,'SELECT d.id,d.name,d.clinic_id,c.name AS clinic FROM clinic_doctors d
            JOIN clinics c ON c.lab_id=d.lab_id AND c.id=d.clinic_id
            WHERE d.lab_id=? ORDER BY d.name,c.name,d.id',[$lab])->fetchAll();
    }
    if ($action==='order-chat'||$action==='order-notes') return orderThread($db,$user,$params,$action==='order-notes');
    if ($action==='clinic-chat') return readClinicChat($db,$user,$params);
    if ($action==='clinic-chat-threads') return clinicChatThreads($db,$user,$params);
    if ($action==='clinic-pricing') return clinicPricing($db,$user,$action,$params);
    if ($action==='clinic-workspace-members') return readClinicMemberships($db,$user,$params);
    if ($action==='technicians') {
        manageClinic($user);
        return query($db,"SELECT id,name FROM users WHERE lab_id=? AND role='technician' AND disabled_at IS NULL
            ORDER BY name,id",[$lab])->fetchAll();
    }
    if ($action==='dispatch-visit') return dispatchVisit($db,$user,$params);
    if ($action==='couriers') {
        routePlanner($user);
        $active=$user['role']==='dispatcher'?' AND disabled_at IS NULL':'';
        return query($db,"SELECT id,name FROM users WHERE lab_id=? AND role='courier' $active ORDER BY name,id",[$lab])->fetchAll();
    }
    if ($action==='routing-pickup-options') return routePickupOptions($db,$user);
    if ($action==='courier-route') {
        $plan=courierRoute($db,$user,$params);
        if (($params['suggest']??'')==='1'&&in_array($user['role'],['owner','dispatcher'],true)) {
            try { $plan['suggestion']=localRouteSuggestion($db,$user,$plan); }
            catch (RequestError $error) { $plan['suggestion']=['issue'=>$error->getMessage()]; }
        }
        return $plan;
    }
    if ($action==='courier-receipt') return courierReceipt($db,$user,$params);
    if ($action==='courier-reviews') return courierReviews($db,$user,$params);
    if ($action==='routing-inputs') {
        $snapshot=readRoutingInputs($db,$user,$params);
        return $snapshot+($user['role']==='owner'?['morning'=>routingDayInfo($db,$user['lab_id'])]:
            ['labels'=>dispatchLabels($db,$user,$snapshot)]);
    }
    if ($action==='routing-calculation') return readRouteCalculation($db,$user,$params);
    if ($action==='cad-files') return readCadFiles($db,$user,$params);
    if (in_array($action,['suppliers','supplier','purchase-workspace','purchase-batch'],true)) return procurementRead($db,$user,$action,$params);
    if ($action === 'clinics') {
        manageClinic($user);
        return query($db,'SELECT * FROM clinics WHERE lab_id=? ORDER BY name,id',[$lab])->fetchAll();
    }
    if (in_array($action,['clinic-info','clinic-overview'],true)) {
        manageClinic($user);
        $scope=clinicScope($db,$user,$params['clinic']??null);
        if ($action==='clinic-info') return query($db,'SELECT id,name FROM clinics WHERE lab_id=? AND id=?',$scope)->fetch();
        $party=query($db,'SELECT * FROM clinics WHERE lab_id=? AND id=?',$scope)->fetch();
        $party['party_version']=clinicEditVersion($party);
        $overview=['party'=>$party,'orders'=>orderCounts($db,$scope,' AND o.clinic_id=?')];
        if ($user['role']==='owner') $overview+=financeTotals($db,$user,$scope,
            documentScopeSql(" AND o.clinic_id=? AND d.kind='invoice'"),$scope);
        return $overview;
    }
    if ($action==='lab-mail-status') {
        owner($user);
        return labMailStatus($db,$lab)??[];
    }
    if ($action === 'settings') {
        owner($user);
        $seller=query($db,'SELECT ' . partyColumns('lab') . ',production_reserve_allowance,viewer_enabled FROM labs WHERE id=?',[$lab])->fetch();
        return $seller+reserveRuleSettings($db,$lab)+['mailbox'=>labMailStatus($db,$lab),'bank_version'=>labBankVersion($lab,$seller)];
    }
    if ($action === 'order') {
        require_once __DIR__.'/samples.php';
        $order = visibleOrder($db,$user,$params['id'] ?? null);
        if (($params['timeline']??'')==='1') {
            // Same order visibility as the card, without its files, chats or amounts.
            $history=query($db,'SELECT status,created_at FROM order_events
                WHERE lab_id=? AND order_id=? ORDER BY id',[$lab,$order['id']])->fetchAll();
            return ['status'=>$order['status'],'created_at'=>$order['created_at'],'history'=>$history];
        }
        $page=[$order];
        attachOrderTeam($db,$user,$page);
        $order=$page[0];
        $scope = [$lab,$order['id']];
        unset($order['production_pause_total']);
        if (!canManageClinic($user)) unset($order['reference_duplicate_of']);
        if ($user['role']==='owner') $order['pause_history']=query($db,'SELECT e.id,e.action,e.reason,e.created_at,u.name AS author
            FROM order_pause_events e JOIN users u ON u.id=e.author_id WHERE e.lab_id=? AND e.order_id=? ORDER BY e.id DESC',$scope)->fetchAll();
        $order['has_cad_files']=hasCadFiles($db,$order);
        $order['scan_state']=query($db,'SELECT '.ORDER_SCAN_STATE.' FROM orders o WHERE o.lab_id=? AND o.id=?',$scope)->fetchColumn();
        $order['branch']=$order['branch_snapshot']?json_decode($order['branch_snapshot'],true,8,JSON_THROW_ON_ERROR):null;
        $order['result_point']=resultPoint($order);
        if (!$clinic&&$order['delivery_draft']) $order['delivery_draft']=json_decode($order['delivery_draft'],true,8,JSON_THROW_ON_ERROR);
        elseif (canManageClinic($user)&&$order['status']==='ready'
            &&!$order['planned_production']&&!$order['handover_mode']&&
            query($db,"SELECT 1 FROM orders o WHERE o.lab_id=? AND o.id=? AND ".CAN_DRAFT_LEGACY_DELIVERY,$scope)->fetchColumn())
            $order['delivery_draft']=deliveryDraftDetails($db,$order);
        unset($order['branch_snapshot'],$order['result_destination']);
        // A template added after acceptance can fill an empty route. Existing tasks keep their snapshot.
        $preview=canManageClinic($user)&&in_array($order['status'],['new','waiting','accepted','production'],true)
            ?'CASE WHEN NOT EXISTS (SELECT 1 FROM production_tasks t WHERE t.lab_id=order_items.lab_id
                AND t.order_id=order_items.order_id AND t.item_id=order_items.id)
                THEN COALESCE((SELECT jsonb_array_length(c.production_template) FROM catalog_items c
                WHERE c.lab_id=order_items.lab_id AND c.id=order_items.catalog_item_id),0) END AS template_steps,':'';
        $order['items'] = query($db,'SELECT '.$preview.'id,name,teeth,material,shade,implant_system,work_content,input_kind,no_input_reason,quantity,unit_price,price_adjustment,no_charge,catalog_item_id,sku,unit,pricing_source,quality_checked_at,canceled_at,
            price_snapshot->>\'source\' AS price_source,COALESCE(entry_kind,price_snapshot->>\'kind\') AS construction,
            (price_snapshot->>\'applied_bp\')::integer AS applied_bp,
            (SELECT fitting_id FROM dental_open_fitting_items f WHERE f.lab_id=order_items.lab_id AND f.item_id=order_items.id) AS fitting_id
            FROM order_items
            WHERE lab_id=? AND order_id=? '.($order['handover_mode']?'':'AND canceled_at IS NULL').' ORDER BY id',$scope)->fetchAll();
        attachOrderLabels($db,$user,$order);
        if (canManageClinic($user)&&officePhysicalOrder($order)) $order['office_samples']=officeSampleCard($db,$order);
        $reasonColumn=$clinic?'':'e.cancellation_reason,';
        $order['history'] = query($db,"SELECT e.status,e.created_at,$reasonColumn
            CASE WHEN e.status='accepted' AND d.outcome='accepted' THEN 'Автоприём · правило № '||d.revision
                 ELSE u.name END AS author FROM order_events e JOIN users u ON e.author_id=u.id
            LEFT JOIN portal_intake_decisions d ON d.lab_id=e.lab_id AND d.order_id=e.order_id
            WHERE e.lab_id=? AND e.order_id=? ORDER BY e.id DESC",$scope)->fetchAll();
        $order['messages'] = decodeChatPhotos(query($db,'SELECT m.id,m.body,m.created_at,u.name AS author,'.chatPhotoSql(false).' FROM messages m
            JOIN users u ON m.author_id=u.id WHERE m.lab_id=? AND m.order_id=? ORDER BY m.id DESC LIMIT 100',$scope)->fetchAll());
        $operationId=$user['role']==='owner'?'id::text,':'';
        $order['operations'] = query($db,'SELECT '.$operationId.'name,minutes,rate,included,'.OPERATION_AMOUNT_FIELDS.' FROM operations
            WHERE lab_id=? AND order_id=? ORDER BY id',$scope)->fetchAll();
        $order['next'] = $clinic ? [] : STAGES[$order['status']];
        if ($order['production_paused_at']) $order['next']=array_values(array_intersect($order['next'],['canceled']));
        $origin=claimOrigin($db,$scope);
        if ($origin) $order['original_order']=$origin;
        if ($order['warranty']) {
            $order['next']=array_values(array_diff($order['next'],['transferred','delivered']));
            if ($user['role']==='owner') $order['warranty_source_ready']=warrantySourceReady($db,$order);
        }
        if (!$clinic&&$order['status']==='canceled') {
            $order['return_draft']=query($db,"SELECT p.address,p.contact FROM logistics_requests p
                WHERE p.lab_id=? AND p.order_id=? AND p.kind='pickup' AND p.status IN ('picked_up','completed')
                AND NOT EXISTS(SELECT 1 FROM logistics_requests r WHERE r.lab_id=p.lab_id AND r.order_id=p.order_id
                    AND r.kind='return' AND r.status<>'canceled')
                ORDER BY p.created_at DESC LIMIT 1",$scope)->fetch()?:null;
        }
        if (!$clinic&&($order['handover_mode']||officePhysicalOrder($order))&&in_array($order['status'],['canceled','delivered','closed'],true)) {
            $samples=orderSamples($db,$order);
            if ($samples) $order['return_draft']=null;
            if ($samples&&!array_filter($samples,fn($s)=>$s['state']==='courier')&&($returns=pendingSampleReturns($db,$order))) {
                $order['return_draft']=['address'=>$returns[0]['local_intake']?'':$returns[0]['address'],
                    'contact'=>$returns[0]['local_intake']?'':$returns[0]['contact'],
                    'sample_ids'=>array_slice(array_column($returns,'id'),0,20)];
            }
        }
        $included=query($db,"SELECT d.id,b.amount,COALESCE((SELECT sum(c.delta) FROM invoice_corrections c
            WHERE c.lab_id=b.lab_id AND c.order_id=b.order_id AND c.invoice_id=d.id),0) AS delta
            FROM dental_current_coverage b JOIN dental_current_documents d ON d.lab_id=b.lab_id AND d.order_id=b.anchor_order_id
            AND d.kind='invoice' WHERE b.lab_id=? AND b.order_id=?",$scope)->fetch();
        $order['period_billed']=(bool)$included;
        $invoice=$included?false:query($db,"SELECT id,total,snapshot->'billing' AS billing FROM dental_current_documents
            WHERE lab_id=? AND order_id=? AND kind='invoice'",$scope)->fetch();
        $order['invoice_total']=$included?(int)$included['amount']+(int)$included['delta']:($invoice['total']??false);
        if ($included) {
            $order['invoice_id']=$included['id'];
            $order['invoice_adjustment']=(int)$included['delta'];
        }
        if ($invoice) {
            $order['invoice_id']=$invoice['id'];
            $order['invoice_breakdown']=$invoice['billing']?json_decode($invoice['billing'],true,8,JSON_THROW_ON_ERROR):null;
        }
        if (canManageClinic($user)&&($included||$invoice||$order['handover_mode'])) {
            $balances=officeVisibleBalances($db,$user,[$order]);
            if (isset($balances[$order['id']])) $order['settlement']=$balances[$order['id']];
        }
        if ($order['invoice_id']??false) {
            $doctor=$user['clinic_doctor_id']??null;
            if ($doctor&&!query($db,'SELECT 1 FROM documents d WHERE d.lab_id=? AND d.id=? AND '.doctorDocumentVisibility(),
                [$lab,$order['invoice_id'],$doctor])->fetchColumn()) {
                unset($order['invoice_id'],$order['invoice_breakdown'],$order['invoice_adjustment']);
                $order['invoice_total']=false;
            }
        }
        $positions=$order['items'];
        if ($order['planned_production']) {
            $order['next']=array_values(array_diff($order['next'],['modeling','production','quality','ready','transferred','delivered']));
            if (canManageClinic($user)) {
                $order['tasks']=productionTasks($db,$user,$order['id']);
                if ($user['role']==='administrator') {
                    $fields=array_flip(['id','order_id','item_id','name','item_name','item_teeth','started_at','finished_at',
                        'outsourced','technician_id','assignee','assignment_revision','prior_open','item_canceled_at']);
                    $order['tasks']=array_map(static fn(array $task): array=>array_intersect_key($task,$fields),$order['tasks']);
                }
            }
            if (canManageClinic($user)&&in_array($order['status'],['accepted','modeling','production','quality'],true)) {
                $order['team_progress']=$user['role']==='owner'?productionProgress($order['tasks']):
                    productionTasks($db,$user,$order['id'],progressOnly:true);
            }
            if (canManageClinic($user)) attachQualityReviews($db,$scope,$order['items']);
            $positions=orderPositionDelivery($db,$order);
            $delivering=array_column($positions,'delivery_status','id');
            $cadHolds=array_column($positions,'cad_blocked','id');
            if (!$clinic) $order['delivery_positions']=in_array($order['status'],['delivered','closed','canceled'],true)
                ?[]:orderDeliveryChoices($order,$positions);
            if (array_intersect($delivering,['on_way','completed','failed']))
                $order['next']=array_values(array_diff($order['next'],['canceled']));
            $states=query($db,"SELECT item_id,CASE
                WHEN bool_and(finished_at IS NOT NULL) THEN 'finished'
                WHEN bool_or(finished_at IS NULL AND (reserved_quantity<required_quantity
                    OR (m.stock-".STOCK_UNAVAILABLE_QUANTITY."<required_quantity))) THEN 'blocked'
                WHEN bool_or(started_at IS NOT NULL OR finished_at IS NOT NULL) THEN 'active'
                ELSE 'queued' END AS state FROM dental_production_demands production_tasks
                LEFT JOIN materials m ON m.lab_id=production_tasks.lab_id AND m.id=production_tasks.material_id
                WHERE production_tasks.lab_id=? AND order_id=? GROUP BY item_id",$scope)->fetchAll(PDO::FETCH_KEY_PAIR);
            foreach($order['items'] as &$item) {
                $state=$states[$item['id']]??'unplanned';
                $item['cad_blocked']=empty($delivering[$item['id']])&&!$item['canceled_at']&&($cadHolds[$item['id']]??false);
                $item['production_state']=$order['status']==='canceled'||$item['canceled_at']?'canceled':match($delivering[$item['id']]??null) {
                    'new','scheduled'=>'delivery_scheduled','on_way'=>'transferred',
                    'failed'=>'delivery_failed','completed'=>'delivered',
                    default=>in_array($order['status'],['delivered','closed'],true)?'delivered':
                        ($state==='finished'&&($item['quality_checked_at']||$order['quality_checked_at'])?'ready':$state),
                };
            }
            unset($item);
        }
        if ($user['role']!=='administrator') $order['warranty_item_ids']=array_map('strval',
            array_column(warrantyEligibleLines($order,$positions),'id'));
        if ($user['role']==='owner') {
            $order['operation_time_history']=readOperationTimeCorrections($db,$scope);
            $order['office_adjustments']=query($db,"SELECT DISTINCT (i.price_snapshot->>'office_bp')::integer AS bp,
                (i.price_snapshot->>'clinic_bp')::integer AS clinic_bp,i.price_snapshot->>'adjustment_reason' AS reason,
                u.name AS author,o.created_at FROM order_items i JOIN orders o ON o.lab_id=i.lab_id AND o.id=i.order_id
                JOIN users u ON u.lab_id=i.lab_id AND u.id::text=i.price_snapshot->>'adjusted_by'
                WHERE i.lab_id=? AND i.order_id=? AND i.price_snapshot->>'office_bp' IS NOT NULL",$scope)->fetchAll();
            $order['usage_history']=usageHistory($db,$scope);
            $order['material_change_history']=readProductionMaterialChanges($db,$scope);
            $order['reserve_request_history']=productionReserveHistory($db,$scope);
            $order['price_history']=query($db,'SELECT p.id,p.previous_price,p.new_price,p.no_charge,p.reason,p.created_at,i.name,i.teeth,u.name AS author
                FROM order_price_events p JOIN order_items i ON i.id=p.item_id JOIN users u ON u.id=p.author_id
                WHERE p.lab_id=? AND p.order_id=? ORDER BY p.id DESC LIMIT 100',$scope)->fetchAll();
            $order['reserves'] = query($db,'SELECT m.id,m.name,m.unit,r.quantity FROM stock_reservations r
                JOIN materials m ON m.lab_id=r.lab_id AND m.id=r.material_id
                WHERE r.lab_id=? AND r.order_id=? AND r.quantity>0 ORDER BY m.name',$scope)->fetchAll();
            $order['material_costs']=orderStockCost($db,$lab,$order['id']);
            $order['costs']=orderCosts($db,$lab,$order);
            $order['timer'] = activeTimer($db,$lab,$order['id']) ?: null;
        } else unset($order['digital_source_ref'],$order['quality_checked_by']);
        if ($clinic) unset($order['delivery_draft']);
        if ($user['role']==='administrator') {
            $order['next']=array_values(array_intersect($order['next'],ADMIN_ORDER_STAGES[$order['status']]??[]));
        }
        $order['intake']=portalIntake($db,$user,$order);
        if (!$order['intake']&&($inquiry=ordinaryInquiry($db,$user,$order))) {
            $order['inquiry']=$inquiry;
            if ($inquiry['pending']||$inquiry['missing']||$inquiry['tooth_conflict']||!$inquiry['priced'])
                $order['next']=array_values(array_diff($order['next'],['accepted']));
        }
        if ($user['role']==='owner'&&!$order['intake']&&!$order['handover_mode']&&!$order['warranty']&&
            in_array($order['status'],['new','waiting'],true)) {
            $order['price_version']=orderPriceVersion($order,$order['items'],
                isset($order['price_history'][0])?(string)$order['price_history'][0]['id']:null);
        }
        if (journalEnabled($db,$user)) $order['intake_decision']=portalDecision($db,$scope);
        $order['clarifications']=($clinic||canManageClinic($user))?clarificationHistory($db,$scope,$clinic?$user['id']:null):[];
        $order['clarification_pending']=$order['status']==='waiting'&&(bool)openClarification($db,$scope);
        if ($order['intake']) $order['next']=array_values(array_diff($order['next'],['waiting']));
        if (canManageClinic($user)&&!$order['handover_mode']&&$order['status']==='ready') $order['next']=['closed'];
        if (canManageClinic($user)) $order['comment']=query($db,'SELECT body FROM order_lab_notes WHERE lab_id=? AND order_id=? ORDER BY id DESC LIMIT 1',
            [$lab,$order['id']])->fetchColumn()?:'';
        $order['unpriced']=!$order['warranty']&&in_array($order['status'],['new','waiting'],true)&&
            (bool)array_filter($order['items'],fn($i)=>!$i['unit_price']&&!$i['no_charge']&&!$i['canceled_at']);
        if ($order['intake']&&(!$order['intake']['priced']||$order['intake']['pending']||$order['intake']['missing']||$order['intake']['tooth_conflict']))
            $order['next']=array_values(array_diff($order['next'],['accepted']));
        if (canManageClinic($user)) {
            require_once __DIR__.'/order-edit.php';
            attachOrderEdits($db,$user,$order);
        }
        $card=[$order];
        orderRemovalOptions($db,$user,$card);
        return $card[0];
    }
    if ($action === 'document') {
        $scope=[$lab,id($params['id']??null)];
        $doctor=$user['clinic_doctor_id']??null;
        if ($doctor) $scope[]=$doctor;
        $doc = query($db,'SELECT d.* FROM documents d WHERE d.lab_id=? AND d.id=?'.
            ($doctor?' AND '.doctorDocumentVisibility():''),$scope)->fetch();
        $accountant=$user['role']==='accountant';
        requireValue((bool)$doc&&(!$accountant||$doc['kind']==='invoice'),'Документ не найден.',404);
        $order=visibleOrder($db,$user,$doc['order_id']);
        $doc = archivedDocument($db,$lab,$doc,$params);
        $doc['clinic_id']=$order['clinic_id'];
        $doc['can_withdraw']=$user['role']==='owner'&&!$order['handover_mode']&&!$doc['handoff_id']
            &&!$doc['cancelled_at']&&empty($doc['archived']);
        if ($order['handover_mode']&&$doc['kind']!=='work_order') {
            $doc['edit_scope']='details';
            $doc['editable']=canManageClinic($user)&&!$doc['cancelled_at']&&empty($doc['archived']);
        }
        if ($doc['kind']==='work_order') $doc['editable']=in_array($order['status'],WORK_ORDER_STATUSES,true);
        $doc['snapshot'] = json_decode($doc['snapshot'],true,16,JSON_THROW_ON_ERROR);
        if ($doc['kind']==='invoice'&&empty($doc['archived'])&&isset($doc['snapshot']['period'])) {
            $doc['corrections']=invoiceCorrections($db,$user,$doc);
            $doc['effective_total']=(int)$doc['total']+array_sum(array_column($doc['corrections'],'delta'));
        }
        // Reception may prepare and print an invoice without reading receipts.
        if (!canReadDocumentPayments($db,$user)) {
            $doc['can_view_payments']=false;
            $doc['payments']=[];
            $doc['can_cancel']=false;
            if ($doc['cancelled_at']) {
                $doc['editable']=false;
                $doc['cancellation']=['total'=>$doc['total']];
            }
            $doc['related']=relatedDocuments($db,$doc);
            return $doc;
        }
        $receiptInfo=$accountant||$user['role']==='owner'?
            ',p.received_on,p.office_method,p.office_note,(SELECT o.number FROM orders o WHERE o.lab_id=p.lab_id AND o.id=p.order_id) AS order_number':'';
        $doc['payments'] = query($db,"SELECT p.amount,p.reference,p.created_at $receiptInfo FROM payments p
            WHERE p.lab_id=? AND p.document_id=? ORDER BY p.id",[$lab,$doc['id']])->fetchAll();
        $doc['can_cancel']=$user['role']==='owner'&&$doc['kind']==='invoice'&&$order['handover_mode']
            &&!$doc['cancelled_at']&&empty($doc['archived']);
        if ($doc['cancelled_at']) {
            $doc['editable']=false;
            $withdrawal=query($db,'SELECT w.reason,u.name AS author FROM document_withdrawals w JOIN users u ON u.id=w.author_id
                WHERE w.lab_id=? AND w.document_id=?',[$lab,$doc['id']])->fetch();
            if ($withdrawal) {
                $doc['withdrawn']=true;
                if ($user['role']==='owner') $doc['withdrawal']=$withdrawal;
            } else {
                $doc['cancellation']=invoiceCancellationRecord($db,$user,$doc['id']);
                $doc['applied_paid']=$doc['cancellation']['paid'];
            }
        } elseif ($doc['kind']==='invoice'&&empty($doc['archived'])) {
            $doc['payment_transfers']=invoicePaymentTransfers($db,$lab,$doc['id']);
            $doc['payment_refunds']=query($db,'SELECT amount,reference,reason,created_at FROM payment_refunds
                WHERE lab_id=? AND document_id=? ORDER BY id DESC',[$lab,$doc['id']])->fetchAll();
            $netReceived=array_sum(array_column($doc['payments'],'amount'))-array_sum(array_column($doc['payment_refunds'],'amount'));
            $doc['advance_moves']=invoiceAdvanceMoves($db,$lab,$doc['id']);
            $appliedCash=$netReceived+array_sum(array_column($doc['payment_transfers'],'delta'));
            $allocations=invoiceOrderAllocations($db,$lab,$doc['order_id']);
            if (!$doctor) $doc['order_allocations']=$allocations;
            $doc['applied_paid']=$appliedCash+array_sum(array_column($doc['advance_moves'],'delta'))+array_sum(array_column($allocations,'amount'));
            $doc['refundable']=max(0,min($netReceived,$appliedCash));
            $doc['transferable']=max(0,min($appliedCash,$doc['applied_paid']-($doc['effective_total']??$doc['total'])));
        }
        if ($doctor) unset($doc['payment_transfers']);
        $doc['related'] = $accountant?[]:relatedDocuments($db,$doc,$doctor);
        if ($accountant) {
            $doc['snapshot']=accountantInvoice($doc['snapshot']);
            $doc['finance_access']=accountantAccess($db,$user);
        }
        return $doc;
    }
    if ($action==='document-preview') {
        $grant=invoiceReadAccess($db,$user,($params['kind']??'invoice')==='invoice'&&($params['with_act']??'')!=='1'&&!isset($params['handoff_id']));
        $order = visibleOrder($db,$user,$params['id'] ?? null);
        if (($params['kind']??'')==='work_order') {
            return ($params['copy']??'')==='1'?workOrderWorkingCopy($db,$order):workOrderPreview($db,$order);
        }
        requireValue(!$order['warranty'],'Гарантийная переделка не выставляется к оплате.',409);
        if ($order['handover_mode']&&($params['kind']??'')==='act') return handoffDraft($db,$order,$params);
        requireValue(($params['kind']??'invoice')==='act'||!officeFreeOrder($db,$order),
            'Наряд без оплаты. Выберите акт.',409);
        requireValue(!$order['handover_mode']||$order['total']>0,'Бесплатный наряд можно закрыть актом выдачи без счёта.',409);
        requireValue(!periodBilled($db,$order),'Заказ уже включён в комплект за период.',409);
        requireValue(billableAfterAcceptance($db,$order),
            'Для частичной выдачи откройте акт в журнале. Счёт доступен после полного начисления.',409);
        requireValue(regularDocumentStage($db,$order),'Проверьте состав и цены наряда перед выпуском.',409);
        if ($order['status']==='ready'&&$order['source']==='digital') requireReviewedCad($db,$order);
        $snapshot = documentDraftSnapshot($db,$order,$params['kind']??'invoice',$newInvoice);
        $total=documentTotalForOrder($db,$order);
        $multiple=$order['handover_mode']&&query($db,'SELECT count(*) FROM order_handoffs WHERE lab_id=? AND order_id=?',
            [$lab,$order['id']])->fetchColumn()>1;
        $act=$order['handover_mode']&&!$multiple&&($params['with_act']??'')==='1'?handoffDraft($db,$order,$params):null;
        $bank=$newInvoice?invoiceBankNotice($user,$snapshot['seller']):[];
        return ['snapshot'=>$grant?accountantInvoice($snapshot):$snapshot,'total'=>$total,'preview_hash'=>documentVersion($snapshot,$total),
            'multiple_handoffs'=>$multiple,'act'=>$act]+$bank+$grant;
    }
    if ($action==='document-package-orders') return packageOrders($db,$user,$params);
    if ($action==='document-orders') {
        $grant=invoiceReadAccess($db,$user,($params['kind']??'invoice')==='invoice');
        $scope=[$lab];
        $clinicFilter='';
        if (($params['clinic']??'')!=='') {
            $scope=clinicScope($db,$user,$params['clinic']);
            $clinicFilter=' AND o.clinic_id=?';
        }
        $eligible=($params['kind']??'')==='work_order'
            ? "o.status IN ('".implode("','",WORK_ORDER_STATUSES)."')"
            : "NOT o.warranty AND (o.handover_mode IS NULL OR o.total>0) AND (o.status IN ('ready','transferred','delivered','closed') OR
                (o.handover_mode IS NULL AND o.status<>'canceled' AND NOT EXISTS(SELECT 1 FROM order_items i WHERE i.lab_id=o.lab_id
                    AND i.order_id=o.id AND i.canceled_at IS NULL AND i.unit_price=0 AND NOT i.no_charge)))
                AND (o.handover_mode IS NULL OR o.status IN ('delivered','closed') OR
                    (o.accrual_basis='ready' AND EXISTS (SELECT 1 FROM order_charges rc WHERE rc.lab_id=o.lab_id AND rc.order_id=o.id AND rc.ready_at IS NOT NULL)))
                AND NOT EXISTS(SELECT 1 FROM dental_current_coverage b WHERE b.lab_id=o.lab_id AND b.order_id=o.id)";
        // An act belongs to a receipt. It may still be missing before full accrual
        // or after the order has been included in a period invoice.
        $includeActs=!$grant&&($params['with_handoffs']??'')==='1'&&($params['kind']??'')!=='work_order';
        if ($includeActs) $eligible="($eligible) OR (NOT o.warranty AND o.handover_mode IS NOT NULL AND ".MISSING_HANDOFF_ACT.")";
        if ($grant) $eligible.=" AND NOT ".OFFICE_FREE_ORDER." AND NOT EXISTS(SELECT 1 FROM dental_current_documents d WHERE d.lab_id=o.lab_id AND d.order_id=o.id AND d.kind='invoice')";
        $actOnly=($params['kind']??'')==='work_order'?'false':OFFICE_FREE_ORDER;
        $info=$grant?"'' AS title,'' AS doctor,'' AS case_code,'' AS clinic_reference":'o.title,o.doctor,o.case_code,o.clinic_reference';
        if ($includeActs) $info.=',o.handover_mode IS NOT NULL AS by_handoff';
        return billingSearch($db,"SELECT o.id,o.number,c.name AS clinic,$info,$actOnly AS act_only,
            (o.accrual_basis='ready' AND o.status IN ('ready','transferred')) AS separate_act
            FROM orders o JOIN clinics c ON c.lab_id=o.lab_id AND c.id=o.clinic_id
            WHERE o.lab_id=? $clinicFilter AND ($eligible)",$scope,$params,false);
    }
    if ($action === 'order-documents') {
        $withHandoffs=($params['with_handoffs']??'')==='1';
        if ($withHandoffs) manageClinic($user);
        $order = visibleOrder($db,$user,$params['id'] ?? null);
        $scope=[$lab,$order['id'],documentBillingAnchor($db,$lab,$order['id'])];
        $doctor=$user['clinic_doctor_id']??null;
        if ($doctor) $scope[]=$doctor;
        $documents=query($db,"SELECT id,kind,number FROM dental_current_documents d WHERE lab_id=? AND
            (order_id=? OR (order_id=? AND kind<>'work_order' AND snapshot->>'period' IS NOT NULL))
            ".($doctor?' AND '.doctorDocumentVisibility():'').' ORDER BY created_at DESC',$scope)->fetchAll();
        if (!$withHandoffs) return $documents;
        requireValue($order['handover_mode']&&!$order['warranty'],'Для этого наряда нет актов по выдачам.',409);
        $handoffs=query($db,"SELECT h.id,h.handed_on,h.recipient,a.id AS act_id,a.number AS act_number,
            sum(c.amount)::bigint AS total,
            string_agg(concat_ws(' · ',i.name,NULLIF(i.teeth,''),CASE WHEN i.quantity>1 THEN i.quantity||' '||i.unit END),
                ', ' ORDER BY i.id) AS contents
            FROM order_handoffs h
            JOIN order_handoff_items c ON c.lab_id=h.lab_id AND c.order_id=h.order_id AND c.handoff_id=h.id
            JOIN order_items i ON i.lab_id=c.lab_id AND i.order_id=c.order_id AND i.id=c.item_id
            LEFT JOIN dental_current_documents a ON a.lab_id=h.lab_id AND a.order_id=h.order_id AND a.kind='act' AND a.handoff_id=h.id
            WHERE h.lab_id=? AND h.order_id=?
            GROUP BY h.id,h.handed_on,h.recipient,h.created_at,a.id,a.number ORDER BY h.handed_on,h.created_at,h.id",
            [$lab,$order['id']])->fetchAll();
        $covered=periodBilled($db,$order);
        return ['documents'=>$documents,'handoffs'=>$handoffs,'covered'=>$covered,
            'can_bill'=>!$covered&&in_array($order['status'],['ready','transferred','delivered','closed'],true)
                &&billableAfterAcceptance($db,$order),'free'=>(int)$order['total']===0];
    }
    $scope = $clinic ? [$lab,$clinic] : [$lab];
    $filter = $clinic ? ' AND o.clinic_id=?' : '';
    if (in_array($action,['orders','documents','inbox'],true)&&($params['clinic']??'')!=='') {
        $scope=clinicScope($db,$user,$params['clinic']);
        $filter=' AND o.clinic_id=?';
    }
    if ($assigned=$user['clinic_doctor_id']??null) {
        $filter.=' AND '.($action==='documents'?doctorDocumentVisibility():'o.doctor_id=?');
        $scope[]=$assigned;
    }
    if ($action === 'inbox') {
        return query($db,"SELECT o.id,o.number,o.title,c.name AS clinic,CASE WHEN m.body='' THEN 'Фото' ELSE m.body END AS body,
            m.created_at,u.name AS author
            FROM orders o JOIN clinics c ON c.lab_id=o.lab_id AND c.id=o.clinic_id
            JOIN LATERAL (SELECT body,created_at,author_id,id FROM messages
                WHERE lab_id=o.lab_id AND order_id=o.id ORDER BY id DESC LIMIT 1) m ON true
            JOIN users u ON u.id=m.author_id
            WHERE o.lab_id=? $filter ORDER BY m.id DESC LIMIT 100",$scope)->fetchAll();
    }
    if ($action === 'documents') {
        return documentRegister($db,$user,$params,$scope,$filter);
    }
    if ($action==='dashboard') {
        requireValue($user['role']!=='administrator'||!journalPilot($db,$user),'Сводка доступна владельцу.',403);
        return orderCounts($db,$scope,$filter);
    }
    requireValue($action === 'orders','Раздел не найден.',404);
    if (isset($params['workload'])) return orderWorkload($db,$user);
    if (isset($params['worker_options'])) {
        manageClinic($user);
        $active=orderTeamSql(true);
        return query($db,"SELECT worker, max(assignee) AS name, count(DISTINCT order_id) AS orders,max(number) AS example
            FROM ($active) jobs WHERE worker IS NOT NULL GROUP BY worker ORDER BY name,worker",[$lab,$lab])->fetchAll();
    }
    $worker=orderAssignmentFilter($user,$params,$scope,$filter);
    scanFilter($user,$params,$scope,$filter);
    officeSampleFilter($user,$params,$scope,$filter);
    $doctor=null;
    if (($params['doctor_id']??'')!=='') {
        $doctorId=id($params['doctor_id']);
        requireValue(!$assigned||$assigned===$doctorId,'Врач не найден.',404);
        $doctor=query($db,'SELECT name FROM clinic_doctors WHERE lab_id=? AND id=?'
            .($clinic?' AND clinic_id=?':''),$clinic?[$lab,$doctorId,$clinic]:[$lab,$doctorId])->fetchColumn();
        requireValue(is_string($doctor),'Врач не найден.',404);
        $filter.=' AND o.doctor_id=?';
        $scope[]=$doctorId;
    }
    $search = text($params,'q','Поиск',100);
    $filter.=orderSearchFilter($db,$lab,$search,canManageClinic($user),$scope);
    $status = text($params,'status','Статус',20);
    $shift=in_array($status,['attention','today'],true);
    if ($shift) manageClinic($user);
    if ($status==='debt') owner($user);
    if (isset(STAGES[$status])) {
        $filter .= ' AND o.status=?';
        $scope[] = $status;
    }
    if ($status === 'active') $filter .= " AND o.status NOT IN ('closed','canceled','delivered')";
    if ($status === 'overdue') $filter .= " AND o.status NOT IN ('ready','transferred','delivered','closed','canceled')
        AND o.due_on < (now() AT TIME ZONE dental_zone(o.lab_id))::date";
    if ($status === 'work') $filter .= " AND o.status IN ('accepted','modeling','production','quality')";
    // Include catalogue requests while the owner can still fix the route.
    // A one-off line has no catalogue template and is planned after intake.
    $missingPlan="(o.planned_production AND o.status IN ('accepted','production') AND EXISTS (
        SELECT 1 FROM order_items i WHERE i.lab_id=o.lab_id AND i.order_id=o.id AND i.canceled_at IS NULL
        AND NOT EXISTS (SELECT 1 FROM production_tasks t
            WHERE t.lab_id=i.lab_id AND t.order_id=i.order_id AND t.item_id=i.id)))
        OR (o.status IN ('new','waiting') AND NOT o.warranty AND o.handover_mode IS NULL AND EXISTS (
            SELECT 1 FROM order_items i JOIN catalog_items ci ON ci.lab_id=i.lab_id AND ci.id=i.catalog_item_id
            WHERE i.lab_id=o.lab_id AND i.order_id=o.id AND i.canceled_at IS NULL AND ci.production_template='[]'::jsonb))";
    if ($status==='unplanned') {
        manageClinic($user);
        $filter.=" AND ($missingPlan)";
    }
    $office=canManageClinic($user);
    $planField=$office?OFFICE_ACTION_FIELDS.",($missingPlan) AS needs_plan,o.handover_mode,o.warranty,".OFFICE_SAMPLE_STATES." AS sample_states,":'';
    if ($office) $planField.=officePieceFields($user['role']==='owner');
    if ($user['role']==='owner') $planField.=ORDER_OWNER_HELP.' AS help_needed,';
    if ($clinic) $planField="EXISTS(SELECT 1 FROM order_clarifications q WHERE q.lab_id=o.lab_id AND q.order_id=o.id
        AND q.recipient_id=? AND q.state='waiting') AS reply_requested,";
    $page = min(100000,max(1,(int)($params['page'] ?? 1)));
    $offset = ($page-1)*20;
    $sort = ($params['sort'] ?? '') === 'due' ? 'o.due_on,o.number DESC' : 'o.number DESC';
    $exact=preg_match('/^[0-9]{1,10}$/D',$search)?'(o.number='.(int)$search.') DESC,':'';
    $where = "FROM orders o JOIN clinics c ON c.lab_id=o.lab_id AND c.id=o.clinic_id WHERE o.lab_id=? $filter";
    $fields="o.id,o.number,o.title,o.status,o.source,o.total,o.priority,o.created_at,o.due_on,o.doctor,
            ".ORDER_SCAN_STATE." AS scan_state,
            o.production_paused_at,c.name AS clinic,$planField
            NOT o.warranty AND o.status IN ('new','waiting') AND EXISTS(SELECT 1 FROM order_items i WHERE i.lab_id=o.lab_id
                AND i.order_id=o.id AND i.unit_price=0 AND NOT i.no_charge AND i.canceled_at IS NULL) AS unpriced,
            o.total=0 AND EXISTS(SELECT 1 FROM order_items i WHERE i.lab_id=o.lab_id AND i.order_id=o.id
                AND i.no_charge AND i.canceled_at IS NULL) AS no_charge";
    if ($office) $fields.=", o.clinic_id AS package_clinic_id, (".PACKAGE_ELIGIBLE.") AS can_package";
    if ($status==='debt') {
        [$rows,$count,$debt]=officeDebtPage($db,$user,$fields,$where,$scope,$exact.$sort,$offset);
    } elseif ($shift) {
        [$rows,$count]=officeQueuePage($db,$user,$status,$fields,$where,$scope,$sort,$offset,$exact);
    } else {
        // Compute the count and page from a single authorised set. On the last
        // page, skip only keys, never thousands of scan and production checks.
        $aggregate=$office?officePageRows($user['role']==='owner',$exact.$sort):"jsonb_agg(o ORDER BY $exact $sort)";
        $viewer=$office?'CROSS JOIN (SELECT ?::uuid AS viewer) inp':'';
        $sql="WITH found AS MATERIALIZED (SELECT o.lab_id,o.id,o.number,o.due_on $where),
            page AS MATERIALIZED (SELECT * FROM found o ORDER BY $exact $sort LIMIT 20 OFFSET $offset),
            details AS (SELECT $fields FROM page p
                JOIN orders o ON o.lab_id=p.lab_id AND o.id=p.id
                JOIN clinics c ON c.lab_id=o.lab_id AND c.id=o.clinic_id)
            SELECT (SELECT count(*) FROM found) AS count,$aggregate AS rows FROM details o $viewer";
        $result=journalPage($db,$sql,($clinic||$office)?[...$scope,$user['id']]:$scope);
        $rows=json_decode($result['rows']??'[]',true,8,JSON_THROW_ON_ERROR);
        $count=(int)$result['count'];
    }
    if ($office&&$status!=='debt'&&$rows) {
        $balances=officeVisibleBalances($db,$user,$rows);
        foreach ($rows as &$row) if (isset($balances[$row['id']])) $row['settlement']=$balances[$row['id']];
        unset($row);
    }
    if ($office) {
        attachOrderWork($db,$lab,$search,$rows);
        attachIntakeFlags($db,$user['lab_id'],$rows);
        foreach ($rows as &$row) {
            if (!isset($row['sample_states'])) unset($row['sample_states']);
            elseif (is_string($row['sample_states'])) $row['sample_states']=json_decode($row['sample_states'],true,4,JSON_THROW_ON_ERROR);
            unset($row['handover_mode'],$row['warranty']);
            if ($row['office_action']!=='check') unset($row['office_check']);
            if (!isset($row['office_ready'])||!in_array($row['office_action'],['delivery','handoff'],true))
                unset($row['office_ready']);
        }
        unset($row);
    }
    attachOrderTeam($db,$user,$rows);
    orderRemovalOptions($db,$user,$rows);
    return [
        'rows'=>$rows,
        'count'=>$count,'doctor'=>$doctor,
        ...(isset($debt)?['debt'=>$debt]:[]),
        ...($worker?['worker_name'=>orderWorkerName($db,$lab,$worker)]:[]),
    ];
}

function orderAssignmentFilter(array $user,array $params,array &$scope,string &$filter): ?string {
    $lab=$user['lab_id'];
    $worker=text($params,'worker','Исполнитель',32);
    $assignment=text($params,'assignment','Состояние задания',12);
    if ($worker!==''||$assignment!=='') {
        manageClinic($user);
        $active=orderTeamSql(true);
        requireValue($worker===''||preg_match('/^[a-f0-9]{32}$/D',$worker)===1,'Неизвестный исполнитель.');
        requireValue(in_array($assignment,['','assigned','free','scan','started','paused'],true),'Неизвестное состояние задания.');
        // All conditions must match one open step, before counting and paging.
        $filter.=" AND o.id IN (SELECT order_id FROM ($active) jobs WHERE true";
        array_push($scope,$lab,$lab);
        if ($worker!=='') {
            $filter.=' AND worker=?';
            $scope[]=$worker;
        }
        if ($assignment!=='') {
            $filter.=' AND state=?';
            $scope[]=$assignment;
        }
        $filter.=')';
    }
    return $worker!==''?$worker:null;
}

function orderWorkerName(PDO $db,string $lab,string $worker): ?string {
    $active=orderTeamSql(true);
    return query($db,"SELECT max(assignee) FROM ($active) jobs WHERE worker=?",[$lab,$lab,$worker])->fetchColumn()?:null;
}

// One definition for the office list, its filters and the journal. Keep people
// with the same name separate. A typed label is not a technician account.
function orderTeamSql(bool $active,bool $workload=false): string {
    $where=$active?"AND o.status IN ('accepted','modeling','production','quality')":'AND t.order_id=ANY(?::uuid[])';
    $unfinished=$active?'AND t.finished_at IS NULL':'';
    // Keep the normal list small. For the workload use the order and task
    // already in scope, and only inspect timer history after a task starts.
    $timing=$legacy=$fitting='';
    if (!$active) {
        // Only the current stop is needed by the front desk. Keep closed
        // intervals, authors and the payroll clock out of the team projection.
        $timing=",CASE WHEN t.started_at IS NOT NULL AND t.finished_at IS NULL THEN
            (SELECT p.reason FROM production_task_pauses p WHERE p.lab_id=t.lab_id AND p.order_id=t.order_id
                AND p.task_id=t.id AND p.ended_at IS NULL) END AS pause_reason,
            t.position AS step_number,i.teeth AS item_teeth,
            t.started_at IS NULL AND t.finished_at IS NULL AND EXISTS(
                SELECT 1 FROM production_tasks prev WHERE prev.lab_id=t.lab_id AND prev.order_id=t.order_id
                    AND prev.finished_at IS NULL AND ((prev.item_id=t.item_id AND prev.position<t.position)
                        OR prev.id=t.batch_task_id)) AS prior_open";
        $legacy=',NULL::text,NULL::int,NULL::text,false';
    }
    if ($workload) {
        $elapsed=ACTIVE_TASK_SECONDS;
        $target=TASK_TARGET_SECONDS;
        $estimateJoin=TASK_ESTIMATE_JOIN;
        $timing=",least(o.due_on,t.agreed_due_on,f.finish_by::date) AS due,
            CASE WHEN t.started_at IS NULL THEN t.planned_minutes ELSE (
                SELECT ceil(($target-floor($elapsed))/60.0)::int
                FROM (SELECT max(a.paused_at) FILTER(WHERE a.ended_at IS NULL) AS paused_at,
                    max(a.order_pause_offset) FILTER(WHERE a.ended_at IS NULL) AS order_offset,sum(a.excluded) AS excluded
                    FROM production_task_pauses a WHERE a.lab_id=t.lab_id AND a.order_id=t.order_id AND a.task_id=t.id) p
                $estimateJoin
            ) END AS minutes";
        $fitting="LEFT JOIN dental_fitting_tasks f ON f.lab_id=t.lab_id AND f.task_id=t.id";
        $legacy=',o.due_on,NULL::int';
    }
    return "SELECT t.order_id,o.number,t.item_id::text AS item_id,t.id AS task_id,t.name AS step,t.assignee,
        CASE WHEN t.technician_id IS NOT NULL THEN md5('user:'||t.technician_id::text)
            WHEN t.assignee<>'' THEN md5('manual:'||t.assignee) END AS worker,
        CASE WHEN t.finished_at IS NOT NULL THEN 'done'
            WHEN t.assignee='' AND w.dispatch='scan' THEN 'scan'
            WHEN t.assignee='' THEN 'free'
            WHEN t.started_at IS NOT NULL AND (o.production_paused_at IS NOT NULL OR EXISTS(
                SELECT 1 FROM production_task_pauses p WHERE p.lab_id=t.lab_id AND p.task_id=t.id AND p.ended_at IS NULL)) THEN 'paused'
            WHEN t.started_at IS NOT NULL THEN 'started' ELSE 'assigned' END AS state $timing
        FROM production_tasks t
        JOIN orders o ON o.lab_id=t.lab_id AND o.id=t.order_id
        JOIN order_items i ON i.lab_id=t.lab_id AND i.order_id=t.order_id AND i.id=t.item_id
        LEFT JOIN piecework_codes w ON w.lab_id=t.lab_id AND w.id=t.work_code_id
        $fitting
        WHERE t.lab_id=? $where $unfinished
            AND NOT t.outsourced AND i.canceled_at IS NULL
        UNION ALL
        SELECT t.order_id,o.number,NULL::text,NULL,'Таймер',u.name,md5('user:'||u.id::text),
            CASE WHEN o.production_paused_at IS NOT NULL THEN 'paused' ELSE 'started' END $legacy
        FROM operation_timers t
        JOIN orders o ON o.lab_id=t.lab_id AND o.id=t.order_id
        JOIN users u ON u.lab_id=t.lab_id AND u.id=t.author_id
        WHERE t.lab_id=? $where AND t.ended_at IS NULL";
}

// Use the very same open steps as the order filters, including timers without
// a task. Keep job counts separate from distinct orders and from shift capacity.
function orderWorkload(PDO $db,array $user): array {
    manageClinic($user);
    $lab=$user['lab_id'];
    $active=orderTeamSql(true,workload:true);
    return query($db,"WITH roster AS (
        SELECT md5('user:'||u.id::text) AS worker,root.name
        FROM users u JOIN users root ON root.lab_id=u.lab_id AND root.id=COALESCE(u.login_user_id,u.id)
        WHERE u.lab_id=? AND u.role='technician' AND u.disabled_at IS NULL AND root.disabled_at IS NULL
    ), jobs AS (
        SELECT j.*,CASE WHEN j.worker IS NULL THEN j.state END AS pool FROM ($active) j
    ), groups AS (
        SELECT worker,pool,max(assignee) AS name,count(DISTINCT order_id) AS orders,count(*) AS tasks,
            count(*) FILTER(WHERE state='started') AS started,count(*) FILTER(WHERE state='assigned') AS assigned,
            count(*) FILTER(WHERE state='paused') AS paused,
            (array_agg('№ '||number||' · '||step ORDER BY due,number,step,order_id)
                FILTER(WHERE state='started'))[1] AS current_step,
            (array_agg(order_id ORDER BY due,number,step,order_id)
                FILTER(WHERE state='started'))[1] AS current_id,
            sum(minutes) FILTER(WHERE minutes>0) AS remaining,
            count(*) FILTER(WHERE minutes IS NULL OR minutes<=0) AS unknown,
            min(due) AS due,(array_agg(number ORDER BY due,number,order_id))[1] AS nearest,
            (array_agg(order_id ORDER BY due,number,order_id))[1] AS nearest_id
        FROM jobs GROUP BY worker,pool
    )
    SELECT COALESCE(r.worker,g.worker) AS worker,COALESCE(r.name,g.name) AS name,g.pool,
        r.worker IS NOT NULL AS technician,COALESCE(g.orders,0) AS orders,COALESCE(g.tasks,0) AS tasks,
        g.started,g.assigned,g.paused,g.current_step,g.current_id,g.remaining,g.unknown,g.due,g.nearest,g.nearest_id,
        g.due<(now() AT TIME ZONE dental_zone(?))::date AS overdue
    FROM groups g FULL JOIN roster r ON r.worker=g.worker
    ORDER BY g.due NULLS LAST,g.started DESC,name,worker,g.pool",[$lab,$lab,$lab,$lab])->fetchAll();
}

function attachOrderTeam(PDO $db,array $user,array &$rows): void {
    if (!$rows||!canManageClinic($user)) return;
    $lab=$user['lab_id'];
    $scope=[$lab,'{'.implode(',',array_column($rows,'id')).'}'];
    $tasks=query($db,orderTeamSql(false).' ORDER BY order_id,prior_open,step_number,item_id,assignee,step',[...$scope,...$scope]);
    $teams=[];
    $open=[];
    foreach ($tasks as $task) {
        $id=$task['order_id'];
        if ($task['task_id']&&$task['state']!=='done') $open[$id]=$id;
        unset($task['order_id'],$task['number']);
        $teams[$id][]=$task;
    }
    $gaps=orderSupplyGaps($db,$user,$open);
    $paused=[];
    foreach ($rows as &$row) {
        $row['team']=array_values(array_filter($teams[$row['id']]??[],
            static fn($task)=>$row['status']!=='canceled'||$task['state']==='done'));
        if ($gaps) {
            foreach ($row['team'] as &$step) {
                if (isset($gaps[$step['task_id']])) $step['supply_gaps']=$gaps[$step['task_id']];
            }
            unset($step);
        }
        if (!empty($row['paused'])||!empty($row['production_paused_at'])) $paused[]=$row['id'];
    }
    unset($row);
    if ($paused) {
        $reasons=query($db,"SELECT DISTINCT ON (order_id) order_id,reason FROM order_pause_events
            WHERE lab_id=? AND order_id=ANY(?::uuid[]) AND action='paused' ORDER BY order_id,id DESC",
            [$lab,'{'.implode(',',$paused).'}'])->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($rows as &$row) if (isset($reasons[$row['id']])) $row['pause_reason']=$reasons[$row['id']];
        unset($row);
    }
}

function orderCounts(PDO $db,array $scope,string $filter): array {
    return query($db,"SELECT count(*) FILTER(WHERE o.status NOT IN ('closed','canceled','delivered')) AS active,
        count(*) FILTER(WHERE o.status NOT IN ('ready','transferred','delivered','closed','canceled')
            AND o.due_on < (now() AT TIME ZONE dental_zone(o.lab_id))::date) AS overdue,
        count(*) FILTER(WHERE o.status='ready') AS ready,
        count(*) FILTER(WHERE o.status IN ('accepted','modeling','production','quality')) AS production
        FROM orders o WHERE o.lab_id=? $filter",$scope)->fetch();
}

function documentScopeSql(string $filter,bool $withHistory=false,bool $selectInvoicesFirst=false): string {
    if (!$withHistory) $filter=' AND d.cancelled_at IS NULL '.$filter;
    $from='FROM documents d JOIN orders o ON o.id=d.order_id AND o.lab_id=d.lab_id';
    $where="WHERE d.lab_id=? $filter";
    if ($selectInvoicesFirst) {
        // Keep the candidate semi-join ahead of the per-document payment sums.
        // OFFSET 0 prevents PostgreSQL from flattening this subquery. The
        // candidate is a whole invoice, including non-visible period members.
        $from="FROM (SELECT d.lab_id,d.order_id,d.id,d.kind,d.number,d.revision,d.pay_due_on,d.total
            $from $where OFFSET 0) d";
        $where='';
    }
    return "$from
        LEFT JOIN LATERAL (SELECT sum(p.amount) FROM payments p WHERE p.lab_id=d.lab_id AND p.document_id=d.id) paid ON true
        LEFT JOIN LATERAL (SELECT sum(r.amount) FROM payment_refunds r WHERE r.lab_id=d.lab_id AND r.document_id=d.id) refunded ON true
        LEFT JOIN LATERAL (SELECT sum(t.amount) FROM payment_transfers t WHERE t.lab_id=d.lab_id AND t.target_id=d.id) incoming ON true
        LEFT JOIN LATERAL (SELECT sum(t.amount) FROM payment_transfers t WHERE t.lab_id=d.lab_id AND t.source_id=d.id) outgoing ON true
        LEFT JOIN LATERAL (SELECT sum(value) FROM (
            SELECT CASE WHEN m.kind='allocate' THEN m.amount ELSE -m.amount END AS value
            FROM clinic_advance_moves m WHERE m.lab_id=d.lab_id AND m.invoice_id=d.id
            UNION ALL
            SELECT x.amount FROM dental_open_allocations x
            LEFT JOIN dental_current_coverage b ON b.lab_id=x.lab_id AND b.order_id=x.order_id
            WHERE x.lab_id=d.lab_id AND COALESCE(b.anchor_order_id,x.order_id)=d.order_id AND d.kind='invoice'
        ) credits) advances ON true
        LEFT JOIN LATERAL (SELECT sum(c.delta) AS delta FROM invoice_corrections c WHERE c.lab_id=d.lab_id AND c.invoice_id=d.id) correction ON true
        $where";
}

// The register filters refer to invoices only. Keep the current order balance
// and unallocated money independent of those filters, in the same SQL snapshot.
function financeTotals(PDO $db,array $user,array $scope,string $base,array $invoiceArgs): array {
    financeAccess($user);
    $lab=$user['lab_id'];
    $oneClinic=isset($scope[1]);
    $clinic=$oneClinic?' AND o.clinic_id=?':'';
    $advances=clinicAdvanceScope(oneClinic:$oneClinic);
    $firstCharge=$oneClinic?'(SELECT min(e.charged_on) FROM dental_charge_events e
        JOIN candidates c ON c.lab_id=e.lab_id AND c.id=e.order_id WHERE c.journal_enabled AND c.by_work)':'NULL';
    $effective=EFFECTIVE_DOCUMENT_TOTAL;
    $applied=APPLIED_DOCUMENT_PAYMENTS;
    // officeOrderLedger uses the invoice share *instead of* the original
    // charge when billed. Never offset other orders with an overpayment.
    $row=journalPage($db,'WITH candidates AS MATERIALIZED (SELECT '.OFFICE_BALANCE_KEYS."
        FROM orders o WHERE o.lab_id=?$clinic), ledger AS (".officeOrderLedger()."),
        balances AS (SELECT COALESCE(sum(balance) FILTER (WHERE invoice_id IS NOT NULL),0) AS billed,
            COALESCE(sum(balance) FILTER (WHERE invoice_id IS NULL),0) AS unbilled,
            bool_or(by_work AND basis='ready') AS on_ready,
            bool_or(by_work AND basis IS DISTINCT FROM 'ready') AS on_handoff,
            bool_or(NOT by_work) AS on_invoice
            FROM ledger WHERE balance>0)
        SELECT (SELECT jsonb_build_object('outstanding',billed+unbilled,'billed',billed,'unbilled',unbilled,
            'available',(SELECT COALESCE(sum(a.amount-moves.used),0) $advances),
            'on_ready',on_ready,'on_handoff',on_handoff,'on_invoice',on_invoice,
            'first_charge',$firstCharge,'today',(now() AT TIME ZONE dental_zone(?))::date) FROM balances) AS work_totals,
        COALESCE(sum($effective),0) AS total,COALESCE(sum(paid.sum),0) AS paid,
        COALESCE(sum(refunded.sum),0) AS refunded,
        COALESCE(sum($applied),0) AS applied,COALESCE(sum(GREATEST(0,$effective-$applied)),0) AS due,
        COALESCE(sum(GREATEST(0,$applied-$effective)),0) AS overpaid $base",
        [...$scope,$lab,$lab,$lab,$lab,...$scope,$lab,...$invoiceArgs]);
    $work=json_decode($row['work_totals'],true,4,JSON_THROW_ON_ERROR);
    unset($row['work_totals']);
    return ['totals'=>$row,'work_totals'=>$work];
}

function canReadDocumentPayments(PDO $db,array $user): bool {
    return $user['role']!=='administrator'||!journalPilot($db,$user)||journalReceiptRevision($db,$user)>0;
}

function documentRegister(PDO $db,array $user,array $params,array $scope,string $filter): array {
    $balanceScope=$scope;
    $accountant=$user['role']==='accountant';
    $finance = $accountant||($params['finance'] ?? '')==='1';
    if (isset($params['order'])) {
        requireValue(!$finance,'Для наряда откройте список документов.');
        $order=visibleOrder($db,$user,$params['order']);
        // Include only this order and the period papers that actually cover
        // it. Never pull the anchor order's private work-order form.
        $filter.=" AND (d.order_id=? OR (d.order_id=? AND d.kind<>'work_order' AND d.snapshot->>'period' IS NOT NULL))";
        $scope[]=$order['id'];
        $scope[]=documentBillingAnchor($db,$user['lab_id'],$order['id']);
    }
    if ($finance) {
        financeAccess($user);
        $filter .= " AND d.kind='invoice'";
    }
    $today = "(now() AT TIME ZONE dental_zone(d.lab_id))::date";
    $created = "(d.created_at AT TIME ZONE dental_zone(d.lab_id))::date";
    $paid = APPLIED_DOCUMENT_PAYMENTS;
    $effective=EFFECTIVE_DOCUMENT_TOTAL;
    $payState = "CASE WHEN d.cancelled_at IS NOT NULL THEN 'cancelled' WHEN d.kind<>'invoice' THEN 'none' WHEN $paid>$effective THEN 'overpaid' WHEN $paid=$effective THEN 'paid'
        WHEN d.pay_due_on<$today THEN 'overdue' WHEN $paid>0 THEN 'partial' ELSE 'unpaid' END";
    $showWithdrawn=($params['payment']??'')==='cancelled';
    $filter.=$showWithdrawn?' AND d.cancelled_at IS NOT NULL':' AND d.cancelled_at IS NULL';
    $base = documentScopeSql($filter,true);
    $all = (int)query($db,"SELECT count(*) $base",$scope)->fetchColumn();
    $where = '';
    $kind = text($params,'kind','Тип документа',12);
    if (!$finance && in_array($kind,['invoice','act','detail','work_order'],true)) {
        $where .= ' AND d.kind=?';
        $scope[] = $kind;
    }
    $keyword = text($params,'q','Поиск',100);
    if ($keyword!=='') {
        $orderTitle=$accountant?"''":'o.title';
        $snapshotTitle=$accountant?"''":"entry->>'title'";
        $where .= " AND (strpos(dental_fold(concat_ws(' ',d.number,o.number,$orderTitle,d.snapshot->>'period',d.snapshot->'client'->>'name',
            d.snapshot->'client'->>'inn',to_char($created,'DD.MM.YYYY'),(d.total::numeric/100)::numeric(14,2)::text,
            ($effective::numeric/100)::numeric(14,2)::text)),dental_fold(?))>0";
        $where .= " OR EXISTS(SELECT 1 FROM jsonb_array_elements(COALESCE(d.snapshot->'orders','[]'::jsonb)) entry
            WHERE strpos(dental_fold(concat_ws(' ',entry->>'number',$snapshotTitle)),dental_fold(?))>0))";
        $scope[]=str_replace(',','.',$keyword);
        $scope[]=$keyword;
    }
    $period = text($params,'period','Период',12);
    if (in_array($period,['quarter','year'],true)) {
        $where .= " AND date_trunc(?, $created::timestamp)=date_trunc(?, $today::timestamp)";
        array_push($scope,$period,$period);
    }
    $from = optionalDate($params,'from','С');
    $to = optionalDate($params,'to','По');
    requireValue(!$from || !$to || $from<=$to,'Дата «По» должна быть не раньше даты «С».');
    if ($from) { $where .= " AND $created>=?::date"; $scope[]=$from; }
    if ($to) { $where .= " AND $created<=?::date"; $scope[]=$to; }
    $canReadPayments=canReadDocumentPayments($db,$user);
    $payment = text($params,'payment','Оплата',12);
    if (!$canReadPayments) {
        requireValue(in_array($payment,['','all'],true),'Нет доступа к статусам оплаты.',403);
        $paid='NULL::bigint';
        $payState='NULL::text';
    }
    if (in_array($payment,['paid','partial','overdue','unpaid','overpaid','cancelled','none'],true)) {
        $where .= " AND ($payState)=?";
        $scope[] = $payment;
    }
    $page = min(100000,max(1,(int)($params['page'] ?? 1)));
    $offset = ($page-1)*20;
    $base .= $where;
    // A personal act or breakdown may be attached to a multi-doctor invoice.
    $doctor=$user['clinic_doctor_id']??null;
    $parentVisible=$doctor?' AND '.doctorDocumentVisibility('parent'):'';
    $result = [
        'rows'=>query($db,"SELECT d.id,d.kind,d.number,d.total,$effective AS effective_total,d.created_at,d.issued_on,d.revision,o.number AS order_number,
            d.snapshot->>'period' AS billing_period,o.status='canceled' AS order_canceled,d.cancelled_at,
            d.cancelled_at IS NULL AND ".(canManageClinic($user)?'true':'false')." AS editable,
            d.cancelled_at IS NULL AND o.handover_mode IS NULL AND d.handoff_id IS NULL
                AND ".($user['role']==='owner'?'true':'false')." AS can_withdraw,
            d.snapshot->'client'->>'name' AS clinic,d.snapshot->'client'->>'inn' AS clinic_inn,
            (SELECT parent.number FROM dental_current_documents parent WHERE parent.lab_id=d.lab_id AND parent.order_id=COALESCE(
                (SELECT anchor_order_id FROM dental_current_coverage b WHERE b.lab_id=d.lab_id AND b.order_id=d.order_id),d.order_id)
                AND parent.kind='invoice'$parentVisible) AS invoice_number,
            CASE WHEN d.cancelled_at IS NULL THEN $paid END AS paid,$payState AS payment_state $base ORDER BY d.created_at DESC,d.id DESC LIMIT 20 OFFSET $offset",
            $doctor?[$doctor,...$scope]:$scope)->fetchAll(),
        'count'=>(int)query($db,"SELECT count(*) $base",$scope)->fetchColumn(),
        'all'=>$all,
    ];
    if (!$canReadPayments) {
        $result['can_view_payments']=false;
        foreach ($result['rows'] as &$row) unset($row['paid'],$row['payment_state']);
        unset($row);
    }
    if ($finance) $result+=financeTotals($db,$user,$balanceScope,$base,$scope);
    if ($accountant) $result['finance_access']=accountantAccess($db,$user);
    return $result;
}

function writeWorkspace(PDO $db, array $user, string $action, array $data, string $raw): array {
    $lab = $user['lab_id'];
    $key = id($_SERVER['HTTP_X_REQUEST_ID'] ?? null);
    $digest = hash('sha256',$action . "\n" . $raw);
    $written=[];
    $db->beginTransaction();
    try {
        if (in_array($action,['pickup-bot-connect','pickup-bot-disconnect'],true))
            lockPickupBotAccount($db,pickupBotRoot($db,$user));
        // The lab row serializes numbering and financial changes in this small pilot.
        $clock=query($db,'SELECT time_zone,zone_revision FROM labs WHERE id=? FOR UPDATE',[$lab])->fetch();
        LabClock::select($clock['time_zone']);
        if (in_array($user['role'],STAFF_ROLES,true)) account($db);
        if ($user['role']==='clinic') {
            if (isset($_SESSION['user'])) account($db);
            $current=query($db,"SELECT u.clinic_doctor_id FROM users u WHERE u.id=? AND u.lab_id=?
                AND u.disabled_at IS NULL AND ".DOCTOR_WORKSPACE_ACTIVE,[$user['id'],$lab])->fetch();
            requireValue($current&&$current['clinic_doctor_id']===($user['clinic_doctor_id']??null),
                'Доступ к кабинету изменился. Обновите страницу.',409);
        }
        // Check the grant after taking the lab lock, including idempotent replays.
        if ($user['role']==='accountant'&&isset(ACCOUNTANT_COMMANDS[$action])) requireAccountantCommand($db,$user,$action,$data);
        if ($user['role']==='administrator'&&in_array($action,['receipt-plan','receipt-confirm'],true))
            receiptAuthority($db,$user,$data);
        if ($action==='production-reserve-senior') checkReserveAuthority($db,$user,$data);
        $prior = query($db,'SELECT digest,result FROM requests WHERE user_id=? AND key=?',[$user['id'],$key])->fetch();
        if ($prior) {
            requireValue(hash_equals($prior['digest'],$digest),'Ключ операции уже использован для другого запроса.',409);
            requireValue(!in_array($action,['invite','clinic-workspace-invite'],true),
                'Ссылка уже создана. Если она потеряна, отмените приглашение в подключённых кабинетах и создайте новое.',409);
            $result = json_decode($prior['result'],true,16,JSON_THROW_ON_ERROR);
        } else {
            $expected=$_SERVER['HTTP_X_DENTAL_CLOCK']??'';
            requireValue(($expected===''||$expected===(string)$clock['zone_revision'])&&
                (!isset($user['zone_revision'])||$user['zone_revision']===$clock['zone_revision']),
                'Часовой пояс лаборатории изменился. Обновите страницу и проверьте даты.',409);
            requireSubscriptionWrite($db,$user,$action,$data);
            $result = applyChange($db,$user,$action,$data,$written);
            if (!str_starts_with($action,'quality-model-')&&!str_starts_with($action,'notification-')&&!in_array($action,['journal-batch-review','receipt-plan','office-draft-save','office-draft-clear','office-repeat','clinic-scan-prepare','clinic-scan-clear','settings-viewer'],true)) syncOrderWaits($db,$lab);
            // Invitations contain a one-time credential. Its plaintext is never persisted.
            if (!in_array($action,['journal-batch-review','trial-columns','trial-preview','trial-balance-preview','trial-resume-preview','trial-stock-preview','trial-stock-review','receipt-plan','invite-technician','invite-courier','invite-accountant','invite-staff','pickup-bot-connect'],true)) {
                $stored=in_array($action,['invite','clinic-workspace-invite'],true)?['issued'=>true]:$result;
                query($db,'INSERT INTO requests(user_id,key,digest,result) VALUES (?,?,?,?)',
                    [$user['id'],$key,$digest,json_encode($stored,JSON_THROW_ON_ERROR)]);
            }
        }
        $db->commit();
        if ($action==='quality-model-discard') removeQualityMeshFiles($lab,$result['files']);
        if ($action==='cad-delete') {
            $path=cadPrivatePath().'/'.$lab.'/'.$result['id'];
            if (is_file($path)&&!@unlink($path)) error_log('Dental could not remove a retired CAD upload');
        }
        return $result;
    } catch (Throwable $e) {
        // Never unlink files if the outcome of COMMIT is unknown.
        if ($db->inTransaction()) {
            $db->rollBack();
            foreach ($written as $path) if (is_file($path)) unlink($path);
        }
        throw $e;
    }
}

function recordOrderEvent(PDO $db, array $user, string $order, string $status, ?string $reason=null): string {
    $event=query($db,'INSERT INTO order_events(lab_id,order_id,author_id,status,cancellation_reason) VALUES (?,?,?,?,?) RETURNING id',
        [$user['lab_id'],$order,$user['id'],$status,$reason])->fetchColumn();
    if ($status==='new') scheduleOrderNotices($db,$user['lab_id'],$order);
    return 'order-event:'.$event;
}

function addEvent(PDO $db, array $user, string $order, string $status, ?string $reason=null): void {
    $key=recordOrderEvent($db,$user,$order,$status,$reason);
    if (in_array($status,['new','waiting','accepted','ready','delivered','canceled'],true))
        notifyOrder($db,$user,$order,'order_'.$status,$key);
}

function activeTimer(PDO $db, string $lab, string $order): array|false {
    $elapsed=ACTIVE_PRODUCTION_SECONDS;
    return query($db,"SELECT t.id,t.started_at,floor($elapsed)::bigint AS seconds,ceil($elapsed/60)::bigint AS minutes,
        o.production_paused_at IS NOT NULL AS paused
        FROM operation_timers t JOIN orders o ON o.lab_id=t.lab_id AND o.id=t.order_id
        WHERE t.lab_id=? AND t.order_id=? AND t.ended_at IS NULL",[$lab,$order])->fetch();
}

function finishTimer(PDO $db, string $lab, string $order, string $result): void {
    query($db,'UPDATE operation_timers SET ended_at=clock_timestamp(),result=?
        WHERE lab_id=? AND order_id=? AND ended_at IS NULL',[$result,$lab,$order]);
}

function nextOrderNumber(PDO $db,string $lab): int {
    return (int)query($db,'SELECT GREATEST(
        (SELECT COALESCE(max(number),0) FROM orders WHERE lab_id=?),
        (SELECT COALESCE(max(number),0) FROM deleted_order_numbers WHERE lab_id=?)
        )+1',[$lab,$lab])->fetchColumn();
}

function orderRemovalOptions(PDO $db,array $user,array &$rows): void {
    if (!$rows||!canManageClinic($user)) return;
    $stages=$user['role']==='owner'?STAGES:ADMIN_ORDER_STAGES;
    $candidates=[];
    foreach ($rows as &$row) {
        $row['can_cancel']=in_array('canceled',$row['next']??($stages[$row['status']]??[]),true);
        $row['can_delete']=false;
        if ($row['status']==='canceled'||($row['can_cancel']&&in_array($row['status'],['new','waiting','accepted'],true))) {
            $candidates[]=$row['id'];
        }
    }
    unset($row);
    if (!$candidates) return;
    $checks=[];
    foreach (['production_tasks','operation_timers','operations','stock_reservations','stock_movements',
        'documents','payments','logistics_requests','cad_series','scan_messages','messages','clinic_messages',
        'order_lab_notes','order_edit_events','order_clarifications','portal_intake_decisions','order_price_events','order_charges',
        'order_handoffs','order_fittings','order_pause_events','trial_work_transfers','dental_projects'] as $table) {
        $checks[]="NOT EXISTS (SELECT 1 FROM $table x WHERE x.lab_id=o.lab_id AND x.order_id=o.id)";
    }
    $checks[]='NOT EXISTS (SELECT 1 FROM orders x WHERE x.lab_id=o.lab_id AND x.reference_duplicate_of=o.id)';
    $checks[]="NOT EXISTS (SELECT 1 FROM order_events e WHERE e.lab_id=o.lab_id AND e.order_id=o.id
        AND e.status IN ('modeling','production','quality','ready','transferred','delivered','closed'))";
    $allowed=query($db,"SELECT o.id FROM orders o WHERE o.lab_id=? AND o.id=ANY(?::uuid[])
        AND NOT o.warranty AND ".implode(' AND ',$checks),[$user['lab_id'],'{'.implode(',',$candidates).'}'])->fetchAll(PDO::FETCH_COLUMN);
    $allowed=array_fill_keys($allowed,true);
    foreach ($rows as &$row) $row['can_delete']=isset($allowed[$row['id']]);
}

function deleteMistakenOrder(PDO $db,array $user,array $order): array {
    manageClinic($user);
    $rows=[$order];
    orderRemovalOptions($db,$user,$rows);
    $blocked=$order['status']==='canceled'?'Отменённый наряд связан с рабочей историей. Удалить его нельзя.':
        'У наряда есть связанные записи. Используйте отмену наряда.';
    requireValue($rows[0]['can_delete'],$blocked,409);
    $scope=[$user['lab_id'],$order['id']];
    try {
        query($db,'INSERT INTO deleted_order_numbers(lab_id,number,deleted_by) VALUES (?,?,?)',
            [$user['lab_id'],$order['number'],$user['id']]);
        query($db,"DELETE FROM notifications WHERE lab_id=? AND target='order' AND reference_id=?",$scope);
        query($db,'DELETE FROM order_waits WHERE lab_id=? AND order_id=?',$scope);
        query($db,'DELETE FROM order_items WHERE lab_id=? AND order_id=?',$scope);
        query($db,'DELETE FROM order_events WHERE lab_id=? AND order_id=?',$scope);
        query($db,'DELETE FROM orders WHERE lab_id=? AND id=?',$scope);
    } catch (PDOException $e) {
        if ($e->getCode()==='23503') throw new RequestError($blocked,409);
        throw $e;
    }
    return ['ok'=>true];
}

function applyChange(PDO $db, array $user, string $action, array $data,array &$written=[]): array {
    if ($action==='quality-model-publish') return publishQualityModels($db,$user,$data);
    if ($action==='quality-model-discard') return discardQualityModels($db,$user,$data);
    require_once __DIR__.'/samples.php';
    if ($action==='dispatch-assign') return dispatchAssign($db,$user,$data);
    if ($action==='routing-pickup') return addRoutePickup($db,$user,$data);
    if ($user['role']==='dispatcher'&&in_array($action,['routing-visit','logistics-reschedule','logistics-branch-review'],true)) {
        $visit=checkDispatchVisit($db,$user,$data);
        if ($action==='routing-visit') requireValue($visit['can_edit'],'Визит нельзя изменить.',409);
    }
    if ($action==='dental-project-submit') return submitDentalProject($db,$user,$data);
    if ($action==='dental-project-transfer') return transferDentalProject($db,$user,$data);
    if ($action==='dental-project-open') return openDentalProject($db,$user,$data);
    if ($action==='dental-project-review') return reviewDentalProject($db,$user,$data);
    if (in_array($action,['pilot-observe','pilot-exclude'],true)) return recordPilotObservation($db,$user,$action,$data);
    if (str_starts_with($action,'piecework-')) return pieceworkWrite($db,$user,$action,$data);
    if (str_starts_with($action,'fitting-')) return fittingWrite($db,$user,$action,$data);
    if (str_starts_with($action,'trial-')) return trialAction($db,$user,$action,$data);
    if (str_starts_with($action,'journal-')) return journalWrite($db,$user,$action,$data);
    if (in_array($action,['order-sample-link','order-sample-accept','order-sample-review','order-sample-replace'],true))
        return officeSampleAction($db,$user,$action,$data);
    if ($action==='subscription-stop-renewal') return subscriptionStopRenewal($db,$user);
    if (in_array($action,['pickup-bot-connect','pickup-bot-disconnect'],true)) return writePickupBotSettings($db,$user,$action,$data);
    if ($action==='pickup-receipt-review') return reviewPickupReceipt($db,$user,$data);
    if ($action==='production-reserve-allowance') return setProductionReserveAllowance($db,$user,$data);
    if ($action==='production-reserve-senior') return reviewExtraReserve($db,$user,$data);
    if (in_array($action,SUPPORT_WRITE_ACTIONS,true)) return writeSupport($db,$user,$action,$data);
    if (in_array($action,['notification-read','notification-read-all','notification-settings'],true))
        return writeNotifications($db,$user,$action,$data);
    $lab = $user['lab_id'];
    if (in_array($action, ['logistics-new','logistics-status','logistics-shipment-accept','logistics-shipment-return','logistics-shipment-dispatch'], true))
        return logisticsWrite($db,$user,$action,$data);
    if ($action==='logistics-reschedule') return rescheduleVisit($db,$user,$data);
    if ($action==='logistics-branch-review') return confirmVisitBranch($db,$user,$data);
    if ($action==='shipment-incident') {
        manageClinic($user);
        return reportShipmentIncident($db,$user,logisticsRecord($db,$user,id($data['id']??null)),$data);
    }
    if ($action==='shipment-incident-close') return closeShipmentIncident($db,$user,$data);
    if ($action==='courier-action') return isset($data['offline'])?
        recordedCourierAction($db,$user,$data):courierAction($db,$user,$data);
    if ($action==='courier-review-close') return closeCourierReview($db,$user,$data);
    if ($action==='courier-publish') return publishCourierRoute($db,$user,$data);
    if (in_array($action,['routing-depot','routing-shift','routing-visit'],true)) return writeRouteInputs($db,$user,$action,$data);
    if ($action==='routing-optimize') return calculateLocalDay($db,$user,$data);
    if ($action==='routing-calculate') return queueRouteCalculation($db,$user,$data);
    if ($action==='routing-day-save') return saveRoutingDay($db,$user,$data);
    if ($action==='routing-reconcile') return reconcileRoutingSubmission($db,$user,$data);
    if ($action==='routing-publish') return publishRouteCalculation($db,$user,$data);
    if ($action==='order-wait-rule') return setWaitRule($db,$user,$data);
    if ($action==='cad-scope') return scopeCadReview($db,$user,$data);
    if ($action==='cad-decision') return decideCadVersion($db,$user,$data);
    if ($action==='cad-approve-set') return approveFirstCadSet($db,$user,$data);
    if ($action==='cad-delete') return deleteCadUpload($db,$user,$data);
    if ($action==='stock-lot-audit') return stockLotAudit($db,$user,$data);
    if ($action==='stock-count') return saveStockCount($db,$user,$data);
    if ($action==='stock-lot-quarantine') return stockLotQuarantine($db,$user,$data);
    if ($action==='operation-time-correct') return correctOperationTime($db,$user,$data);
    if ($action==='usage-correct') return correctUsage($db,$user,$data);
    if (in_array($action,['order-cost-add','order-cost-void'],true)) return writeOrderCost($db,$user,$action,$data);
    if (in_array($action, ['material','stock-receipt','stock-reserve','stock-release','stock-expiry-policy','purchase-order','purchase-receive'], true)) {
        return stockWrite($db,$user,$action,$data);
    }
    if (in_array($action,['catalog-item','catalog-active'],true)) return catalogWrite($db,$user,$action,$data);
    if ($action==='production-template') return saveProductionTemplate($db,$user,$data);
    if (in_array($action,['production-pause','production-resume'],true)) return writeProductionPause($db,$user,$action,$data);
    if ($action==='clinic-billing') return saveBillingMode($db,$user,$data);
    if ($action==='clinic-branch') return saveClinicBranch($db,$user,$data);
    if ($action==='clinic-branch-active') return archiveClinicBranch($db,$user,$data);
    if (in_array($action,['clinic-doctor','clinic-doctor-active'],true)) return writeClinicDoctor($db,$user,$action,$data);
    if (in_array($action,['clinic-chat-send','clinic-chat-read'],true)) return writeClinicChat($db,$user,$action,$data);
    if (in_array($action,['message-delete','order-note-delete','clinic-chat-delete'],true)) return deleteChatEntry($db,$user,$action,$data);
    if (in_array($action,['clinic-discount','clinic-catalog-price'],true)) return clinicPricing($db,$user,$action,$data);
    if ($action==='clinic-doctor-rate') return saveDoctorRate($db,$user,$data);
    if (in_array($action,['invite-technician','invite-courier'],true)) {
        owner($user);
        return ['token'=>newToken($db,$lab,null,$action==='invite-technician'?'technician':'courier')];
    }
    if (in_array($action,['invite-accountant','accountant-invite-revoke','accountant-access','invite-staff','staff-invite-revoke','staff-access','staff-role-add','staff-receipt-access','staff-discount-access','staff-finance-access'],true))
        return officeAccessWrite($db,$user,$action,$data);
    if (in_array($action,[...TECH_TASK_COMMANDS,...CONTRACT_COMMANDS,'production-help-reply','production-plan','production-plan-position','production-source','production-assign',
        'production-quality','production-rework','production-material-change','production-reserve-review'],true))
        return productionWrite($db,$user,$action,$data);
    if ($action==='purchase-reply-review') return resolvePurchaseReply($db,$user,$data);
    if (in_array($action,['supplier','supplier-auto','supplier-material','purchase-prepare','purchase-arrival','purchase-mail-queue',
        'purchase-mail-reconcile','purchase-sent','supplier-invoice','supplier-invoice-attachment','purchase-paid','purchase-check','purchase-cancel',
        'purchase-short-close','purchase-return-close'],true)) return procurementWrite($db,$user,$action,$data);
    if (in_array($action,['clinic-workspace-invite','clinic-workspace-invite-revoke','clinic-workspace-revoke','clinic-workspace-restore','clinic-workspace-profile'],true))
        return writeClinicMembership($db,$user,$action,$data);
    if ($action === 'clinic') {
        return saveParty($db,$user,'clinic',$data);
    }
    if ($action === 'invite') {
        owner($user);
        $clinic = id($data['id'] ?? null);
        requireValue((bool)query($db,'SELECT 1 FROM clinics WHERE lab_id=? AND id=?',[$lab,$clinic])->fetchColumn(),
            'Клиника не найдена.',404);
        $doctor=assignedClinicAccess($db,[$lab,$clinic],$data,true);
        return ['token'=>newToken($db,$lab,$clinic,null,$doctor)];
    }
    if ($action==='settings-start') return saveLabStart($db,$user,$data);
    if ($action==='settings-bank') return saveInvoiceBank($db,$user,$data);
    if ($action==='settings-viewer') {
        owner($user);
        requireValue(is_bool($data['enabled']??null),'Укажите, нужен ли просмотр сканов.');
        $enabled=query($db,'UPDATE labs SET viewer_enabled=? WHERE id=? RETURNING viewer_enabled',
            [$data['enabled']?'true':'false',$lab])->fetchColumn();
        return ['viewer_enabled'=>$enabled];
    }
    if ($action === 'settings') {
        $saved=saveParty($db,$user,'lab',$data);
        return ['ok'=>true,'bank_version'=>$saved['bank_version']];
    }
    if ($action==='office-draft-save') return saveOfficeDraft($db,$user,$data);
    if ($action==='office-repeat') return repeatOfficeComposition($db,$user,$data);
    if ($action==='office-draft-clear') return clearOfficeDraft($db,$user,$data);
    if ($action==='clinic-scan-prepare') return prepareClinicScans($db,$user,$data);
    if ($action==='clinic-scan-clear') return clearClinicScans($db,$user,$data);
    if ($action==='order-construction-remove') return removeOrderConstruction($db,$user,$data);
    if ($action==='order-construction-import') return importOrderConstruction($db,$user,$data);
    if ($action === 'new-order') {
        if (array_key_exists('clinic_scans',$data)) return registerClinicOrder($db,$user,$data,$written);
        // Consume once in the same transaction. A rejected registration leaves the draft intact.
        if (isset($data['draft_id'])||isset($data['draft_revision'])) {
            $scans=officeRegistrationScans($db,$user,$data);
            $order=createOrder($db,$user,$data);
            if ($scans) $order['scan_count']=attachOfficeScans($db,$user,$order['id'],$scans,$written);
            clearOfficeDraft($db,$user,['draft_id'=>$data['draft_id']??null,'revision'=>$data['draft_revision']??null],$data);
            return $order;
        }
        return createOrder($db,$user,$data);
    }
    if ($action === 'warranty-report') return warrantyReport($db,$user,$data);
    if ($action === 'warranty-decision') return warrantyDecision($db,$user,$data);
    if ($action === 'warranty-photo-add') return warrantyPhotoAdd($db,$user,$data);
    if ($action === 'office-order-payment') return officeOrderPayment($db,$user,$data);
    if ($action === 'payment') return addPayment($db,$user,$data);
    if ($action==='payment-transfer') return transferInvoicePayment($db,$user,$data);
    if ($action==='payment-transfer-reverse') return reverseInvoiceTransfer($db,$user,$data);
    if ($action==='document-withdraw') return withdrawDocument($db,$user,$data);
    if ($action==='invoice-cancel') return cancelInvoice($db,$user,$data);
    if ($action==='payment-refund') return registerInvoiceRefund($db,$user,$data);
    if ($action==='advance-receive') return receiveClinicAdvance($db,$user,$data);
    if ($action==='charge-followup') return chargeFollowup($db,$user,$data);
    if ($action==='receipt-plan'||$action==='receipt-confirm') return planReceipt($db,$user,$data,$action==='receipt-confirm');
    if ($action==='finance-period-close'||$action==='finance-period-reopen')
        return changeFinancePeriod($db,$user,$data,$action==='finance-period-reopen');
    if ($action==='allocation-reverse'||$action==='receipt-void') return reverseReceipt($db,$user,$data,$action);
    if (in_array($action,['advance-allocate','advance-release','advance-refund'],true)) return moveClinicAdvance($db,$user,$action,$data);
    if ($action==='invoice-correction') return issueInvoiceCorrection($db,$user,$data);
    if ($action === 'document-revise') return reviseDocument($db,$user,$data);
    if ($action === 'period-document-issue') return issuePeriodDocuments($db,$user,$data);
    $order = visibleOrder($db,$user,$data['id'] ?? null);
    if ($action==='order-edit') {
        require_once __DIR__.'/order-edit.php';
        return editOrder($db,$user,$order,$data);
    }
    if ($action==='order-delete') return deleteMistakenOrder($db,$user,$order);
    $cancellationReason=null;
    if ($action==='order-cancel') {
        $cancellationReason=text($data,'reason','Причина отмены',500,true);
        $action='status';
        $data['status']='canceled';
    }
    if (in_array($action,['order-clarify','order-clarification-record','order-clarification-answer','order-clarification-withdraw'],true))
        return writeClarification($db,$user,$order,$action,$data);
    if ($action==='order-catalog') {
        requireValue(!openClarification($db,[$lab,$order['id']]),'Дождитесь ответа на запрос перед изменением состава.',409);
        requireValue(!$order['warranty'],'Позиции переделки берутся из рекламации.',409);
        requireValue(in_array($order['status'],['new','waiting'],true),'Позиции фиксируются при приёмке.',409);
        $items = $data['items'] ?? null;
        $count = (int)query($db,'SELECT count(*) FROM order_items WHERE lab_id=? AND order_id=? AND canceled_at IS NULL',[$lab,$order['id']])->fetchColumn();
        requireValue(is_array($items) && array_is_list($items) && count($items)>=1 && count($items)+$count<=20,
            'В заказе может быть до 20 позиций.');
        $sampleIds=officeAppendSamples($db,$user,$order,$data);
        if (journalPilot($db,$user)||isset($data['basket_version'])) {
            requireValue(!$order['handover_mode'],'Состав наряда уже зафиксирован.',409);
            $doctor=portalDoctor($db,$user,$order['clinic_id'],['doctor_id'=>$order['doctor_id']??'']);
            $basket=portalBasket($db,$user,$order['clinic_id'],$doctor,$items,$order['id']);
            checkPortalBasket($data,$basket);
            insertPortalItems($db,$lab,$order['id'],$basket['lines'],$sampleIds);
            query($db,'UPDATE orders SET total=? WHERE lab_id=? AND id=?',[$basket['total'],$lab,$order['id']]);
            return ['ok'=>true,'total'=>$basket['total']];
        }
        requireValue(!isset($data['basket_version']),'Порядок расчёта изменился. Обновите заявку.',409);
        $total = (int)$order['total'];
        $positions=portalExisting($db,[$lab,$order['id']]);
        foreach ($items as $item) {
            requireValue(is_array($item) && isset($item['catalog_id']),'Выберите позицию из каталога.');
            $line = orderLine($db,$user,$order['clinic_id'],$item);
            $positions[]=['teeth'=>$line[1],'catalog_item_id'=>$line[6]];
            $total += $line[4]*$line[5];
            $itemId=insertOrderLine($db,$lab,$order['id'],$line,null,text($item,'implant_system','Система импланта',100),text($item,'work_content','Состав работы',300));
            if ($sampleIds) attachAddedSamples($db,$lab,$order['id'],$itemId,$sampleIds);
        }
        $conflict=toothConflict($db,$lab,$positions);
        requireValue(!$conflict,$conflict??'');
        requireValue($total<=10000000000,'Сумма заказа превышает допустимый предел.');
        query($db,'UPDATE orders SET total=? WHERE lab_id=? AND id=?',[$total,$lab,$order['id']]);
        return ['ok'=>true];
    }
    if ($action==='order-note') {
        manageClinic($user);
        $note=text($data,'note','Заметка',3000,true);
        $saved=query($db,'INSERT INTO order_lab_notes(lab_id,order_id,author_id,body) VALUES (?,?,?,?) RETURNING id::text',
            [$lab,$order['id'],$user['id'],$note])->fetchColumn();
        return ['id'=>$saved];
    }
    if ($action === 'message') {
        requireValue(!array_key_exists('note',$data),'Для заметки откройте внутренний раздел.');
        [$body,$photos]=chatMessageContent($data);
        $message=query($db,'INSERT INTO messages(lab_id,order_id,author_id,body) VALUES (?,?,?,?) RETURNING id',
            [$lab,$order['id'],$user['id'],$body])->fetchColumn();
        insertChatPhotos($db,$lab,$message,$photos,false);
        notifyOrder($db,$user,$order['id'],'message','message:'.$message);
        return ['ok'=>true];
    }
    if ($action==='issue') requireAccountantCommand($db,$user,$action,$data);
    elseif ($action==='status') manageClinic($user);
    else owner($user);
    if ($action === 'status') {
        $next = text($data,'status','Статус',20,true);
        if ($next==='waiting') requireValue(!portalIntake($db,$user,$order),'Укажите получателя и вопрос в журнале.',409);
        if ($order['status']==='waiting'&&in_array($next,['accepted','canceled'],true)) {
            $open=openClarification($db,[$lab,$order['id']]);
            if ($open) {
                requireValue($next==='canceled','Дождитесь ответа на запрос или отзовите его.',409);
                withdrawClarification($db,$user,$order,$open['id'],'Заказ отменён');
            }
        }
        $directClose=$next==='closed'&&$order['status']==='ready'&&!$order['handover_mode'];
        if (!$directClose&&$user['role']==='administrator') requireValue(in_array($next,ADMIN_ORDER_STAGES[$order['status']]??[],true),
            'Этот переход доступен ответственному за этап.',403);
        requireValue($directClose||in_array($next,STAGES[$order['status']],true),'Этот переход статуса недоступен.',409);
        if ($next!=='canceled'&&!$directClose) requireActiveProduction($order);
        elseif ($order['handover_mode']) noOpenFitting($db,[$lab,$order['id']]);
        if ($next==='canceled') ensureNoPendingContract($db,[$lab,$order['id']]);
        if ($next==='canceled' && $order['handover_mode']) requireValue(!hasReadyAccrual($db,$order)
            && !query($db,'SELECT 1 FROM order_handoffs WHERE lab_id=? AND order_id=? LIMIT 1',[$lab,$order['id']])->fetchColumn(),
            'У наряда есть выдача или начисление. Проверьте остаток и расчёты в журнале.',409);
        if ($next==='canceled'&&$order['planned_production']) requireValue(!array_intersect(
            array_column(orderPositionDelivery($db,$order),'delivery_status'),['on_way','completed','failed']),
            'Часть заказа уже передана в доставку. Сначала разберите связанные визиты.',409);
        requireValue(!$order['planned_production'] || !in_array($next,['modeling','production','quality','ready','transferred','delivered'],true),
            'Статус определяется по заданиям, контролю и доставке.',409);
        if ($order['source']==='digital'&&in_array($next,['modeling','production','quality','ready'],true))
            requireReviewedCad($db,$order);
        if ($order['warranty']) {
            requireValue(!in_array($next,['transferred','delivered'],true),'Завершите этап в заявке повторной доставки.',409);
            if (in_array($next,['modeling','production','quality','ready'],true))
                requireValue(warrantySourceReady($db,$order),'Подтвердите получение исходных данных.',409);
        }
        if ($next==='ready') {
            requireValue((bool)query($db,'SELECT 1 FROM operations WHERE lab_id=? AND order_id=? LIMIT 1',[$lab,$order['id']])->fetchColumn(),
                'Зафиксируйте фактическую работу перед контролем качества.',409);
            requireValue(!activeTimer($db,$lab,$order['id']),'Сначала завершите операцию с работающим таймером.',409);
        }
        $portal=$next==='accepted'&&confirmPortalIntake($db,$user,$order,$data,true);
        if ($next==='accepted'&&!$portal&&!$order['warranty']&&!$order['handover_mode']) {
            $review=ordinaryInquiry($db,$user,$order);
            requireValue(!$review['tooth_conflict'],$review['tooth_conflict']??'',409);
            requireValue($review['priced'],'Владелец должен назначить цену каждой позиции до приёмки.',409);
            requireValue(!$review['missing'],'Сначала уточните обязательные параметры изделий.',409);
            if ($review['question']||isset($data['inquiry_version'])) {
                requireValue(($data['inquiry_version']??null)===$review['version'],
                    'Данные заказа изменились. Обновите заявку и проверьте ответ перед приёмкой.',409);
            }
        }
        if ($portal) $order=visibleOrder($db,$user,$order['id']);
        query($db,'UPDATE orders SET status=? WHERE lab_id=? AND id=?',[$next,$lab,$order['id']]);
        if ($next==='accepted') {
            buildProductionPlan($db,$user,$order);
            // A missing template is an outstanding planning decision, not a way
            // to bypass per-item production and QC. Keep earlier manual jobs intact.
            query($db,'UPDATE orders SET planned_production=true WHERE lab_id=? AND id=? AND NOT planned_production',
                [$lab,$order['id']]);
        }
        if ($next==='ready') {
            prepareBilling($db,$order);
            if ($order['warranty']||query($db,"SELECT 1 FROM orders o WHERE o.lab_id=? AND o.id=? AND ".CAN_DRAFT_LEGACY_DELIVERY,
                [$lab,$order['id']])->fetchColumn()) prepareDeliveryDraft($db,$order);
        }
        if (in_array($next,['transferred','delivered','closed'],true)&&$order['delivery_draft'])
            query($db,'UPDATE orders SET delivery_draft=NULL WHERE lab_id=? AND id=?',[$lab,$order['id']]);
        if (in_array($next,['canceled','ready'],true)) {
            if ($next==='canceled') finishTimer($db,$lab,$order['id'],'canceled');
            releaseOrderStock($db,$user,$order['id']);
            if ($next==='canceled') {
                if ($order['handover_mode']||officePhysicalOrder($order)) withdrawUncollectedSamples($db,$user,$order['id']);
                endProductionPause($db,$user,$order,'canceled');
                closeTaskPauses($db,$user,$order['id']);
                finishEquipment($db,$user,$order['id'],null);
                query($db,"UPDATE production_shift_requests SET outcome='withdrawn',resolved_by=?,resolved_at=statement_timestamp(),
                    response='Заказ отменён' WHERE lab_id=? AND order_id=? AND outcome='pending'",[$user['id'],$lab,$order['id']]);
                cancelPendingOrderVisits($db,$user,$order['id']);
                query($db,'UPDATE orders SET delivery_draft=NULL WHERE lab_id=? AND id=?',[$lab,$order['id']]);
            }
            if ($next==='canceled'&&$order['planned_production']) {
                $materials=clearTaskReserves($db,[$lab,$order['id']]);
                cancelPendingProductionReserve($db,$user,$order['id'],null,'Заказ отменён.');
                foreach($materials as $material) allocateProductionMaterial($db,$user,$material);
            }
        }
        addEvent($db,$user,$order['id'],$next,$cancellationReason);
    } elseif (in_array($action,['quote','order-price-override'],true)) {
        requireValue(!$order['handover_mode']||isJournalRequest($db,$order),'Тариф зафиксирован при приёмке наряда.',409);
        requireValue(!$order['warranty'],'Гарантийная переделка не выставляется к оплате.',409);
        $hasIntake=confirmPortalIntake($db,$user,$order,$data,false);
        return updateOrderPrices($db,$user,$order,$data,$action==='order-price-override',$hasIntake);
    } elseif ($action === 'timer-start' || $action==='timer-cancel') {
        requireActiveProduction($order);
        requireValue(!$order['planned_production'],'Таймер запускается в производственном задании.',409);
        if ($order['warranty']&&$action==='timer-start') requireValue(warrantySourceReady($db,$order),'Подтвердите получение исходных данных.',409);
        if ($order['source']==='digital'&&$action==='timer-start') requireReviewedCad($db,$order);
        requireValue(in_array($order['status'],['accepted','modeling','production','quality'],true),'Таймер доступен во время производства.',409);
        if ($action==='timer-start') {
            query($db,"INSERT INTO operation_timers(lab_id,order_id,author_id,order_pause_offset)
                SELECT lab_id,id,?,production_pause_total FROM orders WHERE lab_id=? AND id=?
                ON CONFLICT(lab_id,order_id) WHERE ended_at IS NULL DO NOTHING",[$user['id'],$lab,$order['id']]);
        } else {
            finishTimer($db,$lab,$order['id'],'canceled');
        }
    } elseif ($action === 'operation') {
        requireActiveProduction($order);
        requireValue(!$order['planned_production'],'Используйте производственные задания заказа.',409);
        if ($order['warranty']) requireValue(warrantySourceReady($db,$order),'Подтвердите получение исходных данных.',409);
        if ($order['source']==='digital') requireReviewedCad($db,$order);
        requireValue(in_array($order['status'],['accepted','modeling','production','quality'],true),
            'Операции добавляются после приёмки и до готовности.',409);
        $timer = null;
        if (($data['use_timer'] ?? false)===true) {
            $timer = activeTimer($db,$lab,$order['id']);
            requireValue((bool)$timer,'Таймер уже завершён.',409);
            $minutes = max(1,(int)$timer['minutes']);
            requireValue($minutes<=1440,'Таймер превысил 24 часа. Сбросьте его и укажите фактические минуты.',409);
            finishTimer($db,$lab,$order['id'],'completed');
        } else {
            $minutes = countValue($data['minutes'] ?? null,1440);
        }
        $rate = money($data['rate'] ?? null);
        $included = $order['warranty'] || ($data['included'] ?? false) === true;
        $unit = operationBillingUnit($data);
        $quantity = in_array($unit,['piece','gram','ml'],true)?milliQuantity($data['billing_quantity']??null):0;
        $amount = operationBillingAmount($unit,$minutes,$quantity,$rate,$included);
        $total = (int)$order['total'] + $amount;
        requireValue($total <= 10000000000,'Сумма заказа превышает допустимый предел.');
        $material = text($data,'material','Материал',36);
        if ($material !== '' && $material !== 'none') {
            stockMovement($db,$user,id($material),$order['id'],'consume',milliQuantity($data['quantity']??null),
                text($data,'name','Операция',120,true));
        }
        query($db,'INSERT INTO operations(lab_id,order_id,name,minutes,rate,included,author_id,timer_id,billing_unit,billing_quantity,billing_amount)
            VALUES (?,?,?,?,?,?,?,?,?,?,?)',[$lab,$order['id'],text($data,'name','Операция',120,true),$minutes,$rate,
                $included ? 'true' : 'false',$user['id'],$timer['id']??null,$unit,$quantity,$amount]);
        query($db,'UPDATE orders SET total=? WHERE lab_id=? AND id=?',[$total,$lab,$order['id']]);
    } elseif ($action === 'issue') {
        return issueDocument($db,$order,$data);
    } else {
        throw new RequestError('Операция не найдена.',404);
    }
    return ['ok'=>true];
}

function createOrder(PDO $db, array $user, array $data, ?array $acceptance=null): array {
    $lab = $user['lab_id'];
    // Only an explicit office action can register and accept an ordinary order
    // in the same transaction. The portal and journal have separate rules.
    $acceptNow=!$acceptance&&($data['accept_now']??false)===true;
    if ($acceptNow) {
        manageClinic($user);
        requireValue(!journalPilot($db,$user)&&($data['entry_units']??false)===true,
            'Изменился порядок приёмки. Откройте форму заново.',409);
        requireSubscriptionWrite($db,$user,'status',['status'=>'accepted']);
    }
    $pickup=($data['pickup']??'')===''?null:logisticsRecord($db,$user,id($data['pickup']));
    if ($pickup) {
        requireValue(!query($db,'SELECT 1 FROM sample_assignments WHERE lab_id=? AND request_id=? LIMIT 1',
            [$lab,$pickup['id']])->fetchColumn(),'Места этой заявки уже связаны с нарядами. Используйте журнал.',409);
        requireValue($pickup['kind']==='pickup'&&!$pickup['order_id']&&!in_array($pickup['status'],['failed','canceled'],true),
            'Эта заявка недоступна для нового заказа.',409);
        requireValue((($data['clinic']??'')===''||$data['clinic']===$pickup['clinic_id'])
            &&(($data['branch']??'')===''||$data['branch']===($pickup['branch']['id']??null)),
            'Клиника или филиал не совпадают с заявкой на забор. Откройте нужную заявку заново.',409);
    }
    $clinic = $user['clinic_id'] ?? ($pickup['clinic_id']??id($data['clinic']??null));
    requireValue((bool)query($db,'SELECT 1 FROM clinics WHERE lab_id=? AND id=?',[$lab,$clinic])->fetchColumn(),
        'Клиника не найдена.',404);
    $source = text($data,'source','Источник',20,true);
    if (array_key_exists('office_samples',$data)) {
        manageClinic($user);
        requireValue(!$acceptance&&!$pickup&&!isset($data['collection'])&&$source==='physical'
            &&!journalPilot($db,$user)&&($data['entry_units']??false)===true,
            'Привязать слепок можно в обычном наряде без другого забора.',409);
    }
    requireValue(!$pickup||$source==='physical','Создайте физический заказ из заявки на забор.',409);
    $branch=$pickup?$pickup['branch']:selectClinicBranch($db,$lab,$clinic,$data['branch']??null);
    if ($assigned=$user['clinic_doctor_id']??null) {
        requireValue(($data['doctor_id']??'')===''||$data['doctor_id']===$assigned,'Заказ можно создать только для себя.',403);
        $data['doctor_id']=$assigned;
    }
    [$doctorId,$doctor]=orderDoctor($db,$lab,$clinic,$data);
    requireValue(empty($pickup['requested_doctor_id'])||$pickup['requested_doctor_id']===$doctorId,
        'Заявка на забор относится к другому врачу.',409);
    $priority = text($data,'priority','Приоритет',20,true);
    requireValue((in_array($source,['digital','physical'],true)||($source==='none'&&(!empty($acceptance['handover_mode'])||canManageClinic($user)))) && in_array($priority,['normal','urgent'],true),
        'Выберите источник и приоритет.');
    $due = text($data,'due_on','Срок',10,true);
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d',$due);
    requireValue($parsed && $parsed->format('Y-m-d')===$due && $due>='2000-01-01' && $due<='2100-12-31','Укажите дату в поле «Срок».');
    $items = $data['items'] ?? null;
    requireValue(is_array($items) && array_is_list($items) && count($items)>=1 && count($items)<=20,'Добавьте от 1 до 20 позиций.');
    $basket=null;
    $total = 0;
    $lines = [];
    if ($acceptance) requireValue(count($acceptance['units'])===count($items),'Проверьте состав наряда.',409);
    requireValue(!isset($data['delivery_to']),'Точку доставки согласует лаборатория при приёмке наряда.');
    $portal=!$acceptance&&journalPilot($db,$user)&&array_column($items,'catalog_id');
    if (array_key_exists('adjustment',$data)) {
        manageClinic($user);
        requireValue(!$acceptance&&!journalPilot($db,$user)&&($data['entry_units']??false)===true,
            'Откройте обычный наряд заново.',409);
        $manual=officeAdjustment($data['adjustment']);
        $rule=orderAdjustmentRule($user,['adjustment'=>$manual],journalAdjustmentPolicy($db,[$lab,$clinic],$user));
    }
    $rates=$pricedLines=[];
    $entered=$items;
    $overrides=[];
    foreach ($items as $index=>$item) {
        // Legacy requests can carry a display-only flag. Ignore it, as
        // before, without granting a waiver or preventing a pending request.
        if (!$acceptance&&!$portal&&($data['entry_units']??false)===true&&is_array($item))
            requireValue(!array_key_exists('no_charge',$item)&&!array_key_exists('no_charge_reason',$item),
                'Подтвердите работу без оплаты у конкретного изделия.');
        if (!is_array($item)||!array_key_exists('one_time',$item)) continue;
        $overrides[$index]=journalOneTimePrices($user,$item,true);
        requireValue(!$acceptance&&!$portal&&($data['entry_units']??false)===true&&isset($item['catalog_id'])
            &&!isset($item['no_charge_reason']),'Разовая цена доступна для работы из прайса в обычном наряде.');
    }
    if (!$acceptance&&($data['entry_units']??false)===true) {
        if (!$portal) $rates=portalRates($db,$lab,$clinic,$doctorId,array_map('id',array_column($items,'catalog_id')));
        $items=entryUnits($items,$portal,$acceptNow,$rates,$overrides);
    }
    if ($portal) {
        $basket=portalBasket($db,$user,$clinic,$doctorId,$items);
        checkPortalBasket($data,$basket);
        $total=$basket['total'];
    } else {
        requireValue(!isset($data['basket_version']),'Порядок расчёта изменился. Обновите заявку.',409);
    }
    foreach ($basket?[]:$items as $index=>$item) {
        requireValue(is_array($item),'Проверьте позиции заказа.');
        $quote=$rates&&isset($item['catalog_id'])?$rates[$item['catalog_id']]:null;
        $line = orderLine($db,$user,$clinic,$item,$quote?['price'=>$quote['display']]+$quote['item']:null);
        if ($rates) {
            $rate=$quote['rate']??null;
            if ($rate) {
                $rate['kind']=$item['entry_kind']??$rate['kind'];
                $rate['work_number']=$index+1;
                if (isset($item['one_time'])) {
                    $decision=$item['one_time'];
                    $rate['quoted_price']=$rate['price'];
                    $rate['quoted_source']=$rate['source'];
                    $rate['version']=$decision['version'];
                    $rate['price']=money($decision['price']);
                    $rate['source']='override';
                    $rate['one_time']=true;
                }
                $line[5]=$rate['price'];
                if ($rate['source']==='doctor') $line[9]='contract';
            }
            $pricedLines[]=['rate'=>$rate,'unit_price'=>$line[5],'quantity'=>$line[4],'price_adjustment'=>0];
            if (isset($item['one_time'])) {
                $key=!empty($item['one_time']['no_charge'])?'no_charge_reason':'price_reason';
                $pricedLines[$index][$key]=$item['one_time']['reason'];
            }
        }
        if ($acceptance) {
            $acceptedRate=$acceptance['units'][$index]['rate'];
            requireValue($acceptedRate['catalog_id']===$line[6]&&$acceptedRate['doctor_id']===$doctorId&&$acceptedRate['clinic']===$clinic,
                'Тариф не соответствует изделию.',409);
            $line[5]=$acceptedRate['price'];
            if ($acceptedRate['source']==='doctor') $line[9]='contract';
            if ($acceptedRate['source']==='catalog') $line[9]=($acceptedRate['applied_bp']??0)<0?'discount':'catalog';
        }
        $lines[] = $line;
        $total += $line[4]*$line[5]+($acceptance['units'][$index]['rate']['adjustment']??0);
    }
    if (isset($manual)) officeApplyAdjustment($pricedLines,$lines,$items,$rates,$manual,$rule);
    if ($pricedLines) $total=portalAllocate($pricedLines);
    if (isset($manual)) requireValue(($data['expected_total']??null)===$total&&
        ($data['expected_changes']??null)===array_column($pricedLines,'price_adjustment'),
        'Изменился расчёт по изделиям. Проверьте скидку или надбавку.',409);
    if ($overrides) requireValue(($data['expected_total']??null)===$total,'Сумма изменилась. Сверьте разовые цены.',409);
    if (!$acceptance&&!$basket&&!canManageClinic($user)) {
        // Check the original rows after validation, so a group of separate
        // crowns does not shift the numbers in the message shown to the user.
        $positions=array_map(static fn($row)=>['teeth'=>text($row,'teeth','Зубы FDI',100),
            'catalog_item_id'=>$row['catalog_id']??null],$entered);
        $conflict=toothConflict($db,$lab,$positions);
        requireValue(!$conflict,$conflict??'');
    }
    requireValue($total <= 10000000000,'Сумма заказа превышает допустимый предел.');
    // The ordinary form historically submits the clinic's number as case_code.
    // Internal callers with an acceptance supply an already allocated lab code.
    $reference='';
    $previous=null;
    if ($acceptance) {
        $code=text($data,'case_code','Код наряда',48,true);
    } else {
        $raw=text($data,'case_code','Номер работы в клинике',80);
        if ($raw!==''&&canManageClinic($user)) {
            $ref=confirmClinicReference($db,$user,['clinic'=>$clinic,'reference'=>$raw,
                'reference_confirmation'=>$data['reference_confirmation']??null]);
            $reference=$ref['reference'];
            $previous=$ref['matches'][0]['id']??null;
        } else {
            // The clinic must not see the laboratory's matching cases. A
            // repeated submission from a doctor stays subject to intake review.
            $reference=normalizedClinicReference($raw);
        }
        $code=newCaseCode($db,$lab);
    }
    $number = nextOrderNumber($db,$lab);
    $order = query($db,'INSERT INTO orders(lab_id,clinic_id,number,title,due_on,doctor_id,doctor,case_code,clinic_reference,reference_duplicate_of,source,priority,total,branch_snapshot)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?) RETURNING id',[$lab,$clinic,$number,text($data,'title','Название',160,true),$due,
            $doctorId,$doctor,$code,$reference,$previous,$source,$priority,$total,
            $branch?json_encode($branch,JSON_THROW_ON_ERROR):null])->fetchColumn();
    if (!$acceptance&&canManageClinic($user)&&($comment=text($data,'comment','Комментарий к наряду',3000))!=='') {
        query($db,'INSERT INTO order_lab_notes(lab_id,order_id,author_id,body) VALUES (?,?,?,?)',
            [$lab,$order,$user['id'],$comment]);
    }
    if ($pickup) query($db,'UPDATE logistics_requests SET order_id=? WHERE lab_id=? AND id=?',[$order,$lab,$pickup['id']]);
    if ($basket) insertPortalItems($db,$lab,$order,$basket['lines']);
    foreach ($lines as $index=>$line) {
        $accepted=$acceptance['units'][$index]??(isset($pricedLines[$index]['rate'])?$pricedLines[$index]:null);
        $itemId=insertOrderLine($db,$lab,$order,$line,$accepted,text($items[$index],'implant_system','Система импланта',100),
            text($items[$index],'work_content','Состав работы',300),
            !$acceptance&&($data['entry_units']??false)===true?($items[$index]['entry_kind']??null):null);
        if (isset($accepted['no_charge_reason']))
            priceDecision($db,$user,$order,$itemId,$accepted['rate']['quoted_price'],0,true,$accepted['no_charge_reason']);
        elseif (isset($accepted['price_reason']))
            priceDecision($db,$user,$order,$itemId,$accepted['rate']['quoted_price'],$accepted['rate']['price'],false,$accepted['price_reason']);
    }
    if (!empty($acceptance['request'])) {
        // The destination is part of the request. The accrual and partial
        // handoff policy are applied only once the order is actually accepted.
        query($db,'UPDATE orders SET handover_mode=? WHERE lab_id=? AND id=?',[$acceptance['handover_mode'],$lab,$order]);
    } elseif ($acceptance&&$acceptance['handover_mode']!==null) {
        $rule=clinicAccrualRule($db,$lab,$clinic);
        requireValue($rule['accrual_basis']!=='review','Сначала проверьте договор клиники.',409);
        query($db,'UPDATE orders SET handover_mode=?,allow_partial_handoff=?,accrual_basis=?,accrual_revision=? WHERE lab_id=? AND id=?',
            [$acceptance['handover_mode'],(int)$acceptance['allow_partial_handoff'],$rule['accrual_basis'],$rule['accrual_revision'],$lab,$order]);
    }
    if (array_key_exists('office_samples',$data))
        officeLinkSamples($db,$user,$order,count($lines),$data['office_samples']);
    if ($acceptNow) {
        requireValue(($data['expected_total']??null)===$total,'Сумма изменилась. Сравните цены перед приёмкой.',409);
        // Keep both history entries, but only notify about the final state.
        // Reuse the status transition, including task creation and reservations.
        recordOrderEvent($db,$user,$order,'new');
        applyChange($db,$user,'status',['id'=>$order,'status'=>'accepted']);
        return ['id'=>$order,'status'=>'accepted','total'=>$total];
    }
    if (!$acceptance&&$user['role']==='clinic'&&journalPilot($db,$user)) {
        $key=recordOrderEvent($db,$user,$order,'new');
        if (!processPortalSubmission($db,$user,$order,$data,$basket)) notifyOrder($db,$user,$order,'order_new',$key);
    } else addEvent($db,$user,$order,'new');
    return ['id'=>$order]+($acceptance?['total'=>$total]:[]);
}

function handoffDraft(PDO $db,array $order,array $data): array {
    $scope=[$order['lab_id'],$order['id']];
    $filter='';
    if (isset($data['handoff_id'])) {
        $filter=' AND id=?';
        $scope[]=id($data['handoff_id']);
    }
    $matches=query($db,'SELECT id,recipient,handed_on FROM order_handoffs WHERE lab_id=? AND order_id=?'.$filter,$scope)->fetchAll();
    requireValue($matches!==[],'Акт появится после фактической выдачи. Счёт можно выпустить отдельно.',409);
    requireValue(count($matches)===1,'Выберите конкретную выдачу в карточке наряда.',409);
    $drafts=handoffDrafts($db,$order['lab_id'],$order['clinic_id'],[['order_id'=>$order['id'],'id'=>$matches[0]['id']]]);
    return $drafts[0]['draft'];
}

// Resolve the same party snapshot and the same charged items for a single
// handoff and a whole month. One lookup per party, never per document.
function handoffDrafts(PDO $db,string $lab,string $clinic,array $pairs): array {
    if (!$pairs) return [];
    $seller=query($db,'SELECT '.partyColumns('lab').' FROM labs WHERE id=?',[$lab])->fetch();
    $client=query($db,'SELECT '.partyColumns('clinic').' FROM clinics WHERE lab_id=? AND id=?',[$lab,$clinic])->fetch();
    $rows=query($db,"SELECT o.id AS order_id,o.number,o.title,o.doctor,o.handover_mode,
        h.id,h.recipient,h.handed_on,prior.snapshot AS original,prior.total AS original_total,
        base.snapshot AS previous,lines.items
        FROM jsonb_array_elements(?::jsonb) WITH ORDINALITY p(pair,pos)
        JOIN orders o ON o.lab_id=? AND o.clinic_id=? AND o.id=(p.pair->>'order_id')::uuid
        JOIN order_handoffs h ON h.order_id=o.id AND h.lab_id=o.lab_id AND h.id=(p.pair->>'id')::uuid
        LEFT JOIN documents prior ON prior.lab_id=h.lab_id AND prior.order_id=h.order_id AND prior.handoff_id=h.id
        LEFT JOIN LATERAL (
            SELECT snapshot FROM dental_current_documents d WHERE d.lab_id=o.lab_id AND d.order_id=o.id
                AND kind<>'work_order' AND handoff_id IS NULL AND snapshot->>'by_handoff' IS NULL
            ORDER BY CASE WHEN kind='invoice' THEN 0 ELSE 1 END,created_at,id LIMIT 1
        ) base ON true
        LEFT JOIN LATERAL (
            SELECT jsonb_agg(jsonb_build_object('name',concat_ws(' · ',i.name,NULLIF(i.teeth,'')),
                'quantity',i.quantity,'unit_price',i.unit_price,'price_adjustment',i.price_adjustment,
                'applied_bp',(i.price_snapshot->>'applied_bp')::integer,'sku',i.sku,'unit',i.unit,
                'catalog_item_id',i.catalog_item_id,'amount',c.amount,'no_charge',i.no_charge) ORDER BY i.id) AS items
            FROM order_handoff_items c JOIN order_items i ON i.lab_id=c.lab_id AND i.order_id=c.order_id AND i.id=c.item_id
            WHERE c.lab_id=h.lab_id AND c.order_id=h.order_id AND c.handoff_id=h.id
        ) lines ON true ORDER BY p.pos",[json_encode($pairs,JSON_THROW_ON_ERROR),$lab,$clinic]);
    $drafts=[];
    foreach ($rows as $row) {
        if ($row['original']!==null) {
            $snapshot=json_decode($row['original'],true,16,JSON_THROW_ON_ERROR);
            $total=(int)$row['original_total'];
        } else {
            $snapshot=$row['previous']!==null?json_decode($row['previous'],true,16,JSON_THROW_ON_ERROR):
                ['order_number'=>$row['number'],'title'=>$row['title'],'doctor'=>$row['doctor'],'seller'=>$seller,'client'=>$client];
            unset($snapshot['paid_before_issue'],$snapshot['prior_correction']);
            $snapshot['handoff']=['id'=>$row['id'],'recipient'=>$row['recipient'],'handed_on'=>$row['handed_on'],'mode'=>$row['handover_mode']];
            $snapshot['items']=json_decode($row['items']??'[]',true,8,JSON_THROW_ON_ERROR);
            $snapshot['operations']=[];
            $total=array_sum(array_column($snapshot['items'],'amount'));
            requireValue($snapshot['items']&&!array_filter($snapshot['items'],fn($i)=>!$i['no_charge']&&!$i['amount']),
                'Проверьте состав выдачи.',409);
        }
        $drafts[]=['order_id'=>$row['order_id'],'draft'=>['snapshot'=>$snapshot,'total'=>$total,
            'preview_hash'=>documentVersion($snapshot,$total),'handoff_id'=>$row['id']]];
    }
    requireValue(count($drafts)===count($pairs),'Состав выдач изменился. Обновите подборку.',409);
    return $drafts;
}

function regularDocumentStage(PDO $db,array $order): bool {
    if ($order['handover_mode']) return in_array($order['status'],['ready','transferred','delivered','closed'],true);
    return $order['status']!=='canceled'&&!query($db,'SELECT 1 FROM order_items WHERE lab_id=? AND order_id=? AND canceled_at IS NULL
        AND unit_price=0 AND NOT no_charge LIMIT 1',[$order['lab_id'],$order['id']])->fetchColumn();
}

function issueDocument(PDO $db, array $order, array $data): array {
    $lab = $order['lab_id'];
    $kind = text($data,'kind','Тип документа',20,true);
    if ($kind==='work_order') return issueWorkOrder($db,$order,$data);
    $byReceipt=$order['handover_mode']&&$kind==='act';
    requireValue($kind==='act'||!officeFreeOrder($db,$order),'Наряд без оплаты. Выберите акт.',409);
    requireValue($byReceipt||!$order['handover_mode']||$order['total']>0,'У бесплатного наряда доступен акт выдачи без счёта.',409);
    requireValue(!isset($data['handoff_id'])||$byReceipt,'Выдачу можно указать только для акта.');
    requireValue($byReceipt||billableAfterAcceptance($db,$order),'Сначала подтвердите основание начисления по наряду.',409);
    requireValue(!$order['warranty'],'Гарантийная переделка не выставляется к оплате.',409);
    requireValue($byReceipt||!periodBilled($db,$order),'Заказ уже включён в комплект за период.',409);
    requireValue(in_array($kind,['invoice','act','detail'],true),'Выберите тип документа.');
    requireValue($byReceipt||regularDocumentStage($db,$order),'Проверьте состав и цены наряда перед выпуском.',409);
    if (!$byReceipt&&$order['status']==='ready'&&$order['source']==='digital') requireReviewedCad($db,$order);
    $kinds = [$kind];
    if ($kind==='invoice') {
        foreach (['act','detail'] as $related) {
            if (($data['with_' . $related] ?? false)===true) $kinds[] = $related;
        }
    }
    $draft=$order['handover_mode']&&in_array('act',$kinds,true)?handoffDraft($db,$order,$data):null;
    if ($draft&&isset($data['act_hash'])) requireValue(hash_equals($draft['preview_hash'],text($data,'act_hash','Версия акта',64,true)),
        'Состав акта изменился. Обновите предпросмотр.',409);
    $snapshot=$byReceipt?$draft['snapshot']:documentDraftSnapshot($db,$order,$kind);
    $total=$byReceipt?$draft['total']:documentTotalForOrder($db,$order);
    if (isset($data['preview_hash'])) {
        requireValue(hash_equals(documentVersion($snapshot,$total),text($data,'preview_hash','Версия предпросмотра',64,true)),
            'Данные изменились. Обновите предпросмотр перед выпуском.',409);
    }
    $issued = [];
    foreach ($kinds as $current) {
        $receipt=$current==='act'?$draft:null;
        $prior=query($db,'SELECT id FROM dental_current_documents WHERE lab_id=? AND order_id=? AND kind=? AND handoff_id IS NOT DISTINCT FROM ?::uuid',
            [$lab,$order['id'],$current,$receipt['handoff_id']??null])->fetchColumn();
        if ($prior) {
            $issued[$current] = $prior;
            continue;
        }
        if ($current==='invoice') requireValue(isset($data['preview_hash']),'Сначала откройте предпросмотр счёта.',409);
        $paper=$receipt['snapshot']??$snapshot;
        if ($current!=='invoice') unset($paper['paid_before_issue']);
        $issued[$current]=insertIssuedDocument($db,$lab,$order['id'],$current,$paper,$receipt['total']??$total,
            $current==='invoice'?optionalDate($data,'pay_due_on','Оплатить до'):null,$receipt['handoff_id']??null);
    }
    return ['id'=>$issued[$kind],'documents'=>$issued];
}

function periodBilled(PDO $db,array $order): bool {
    return (bool)query($db,'SELECT 1 FROM dental_current_coverage WHERE lab_id=? AND order_id=?',[$order['lab_id'],$order['id']])->fetchColumn();
}

function insertIssuedDocument(PDO $db,string $lab,string $order,string $kind,array $snapshot,int $total,?string $due,?string $receipt=null,bool $preparedOnly=false): string {
    if ($kind==='invoice') requireInvoiceBank($snapshot['seller']??[]);
    $number=query($db,'SELECT COALESCE(max(number),0)+1 FROM documents WHERE lab_id=? AND kind=?',[$lab,$kind])->fetchColumn();
    $row=query($db,'INSERT INTO documents(lab_id,order_id,kind,number,snapshot,total,pay_due_on,handoff_id)
        VALUES (?,?,?,?,?,?,?,?) RETURNING *',[$lab,$order,$kind,$number,json_encode($snapshot,JSON_THROW_ON_ERROR),$total,$due,$receipt])->fetch();
    require_once __DIR__.'/statement.php';
    issuedPdfBytes($db,$row,$preparedOnly);
    $document=$row['id'];
    if ($kind==='invoice') query($db,'UPDATE payments SET document_id=? WHERE lab_id=? AND order_id=? AND document_id IS NULL',
        [$document,$lab,$order]);
    $clinic=query($db,'SELECT clinic_id FROM orders WHERE lab_id=? AND id=?',[$lab,$order])->fetchColumn();
    notify($db,$lab,'document_'.$kind,'document:'.$document,'document',$document,'clinic',$clinic);
    if ($kind==='invoice') notify($db,$lab,'document_invoice','document:'.$document,'document',$document,'accountants');
    return $document;
}

function documentTotalForOrder(PDO $db,array $order): int {
    if ($order['handover_mode']) return (int)$order['total']+releasedAdjustment($db,$order);
    $issued=query($db,"SELECT total FROM dental_current_documents WHERE lab_id=? AND order_id=? AND kind<>'work_order' AND handoff_id IS NULL
        ORDER BY CASE WHEN kind='invoice' THEN 0 ELSE 1 END,created_at,id LIMIT 1",[$order['lab_id'],$order['id']])->fetchColumn();
    return $issued===false?(int)$order['total']:(int)$issued;
}

function documentVersion(array $snapshot, int $total): string {
    // PostgreSQL JSONB can reorder object keys, so canonicalize maps for stable previews.
    $normalize = static function(array $values) use (&$normalize): array {
        if (!array_is_list($values)) ksort($values);
        foreach ($values as &$value) if (is_array($value)) $value = $normalize($value);
        return $values;
    };
    return hash('sha256',json_encode([$normalize($snapshot),$total],JSON_THROW_ON_ERROR));
}

function releasedAdjustment(PDO $db,array $order): int {
    return (int)query($db,'SELECT delta FROM dental_released_adjustments WHERE lab_id=? AND order_id=?',
        [$order['lab_id'],$order['id']])->fetchColumn();
}

function documentDraftSnapshot(PDO $db,array $order,mixed $kind,?bool &$newInvoice=null): array {
    $newInvoice=false;
    if ($kind==='invoice') {
        $issued=query($db,"SELECT snapshot FROM dental_current_documents WHERE lab_id=? AND order_id=? AND kind='invoice'",
            [$order['lab_id'],$order['id']])->fetchColumn();
        if ($issued!==false) return json_decode($issued,true,16,JSON_THROW_ON_ERROR);
        $newInvoice=true;
    }
    $snapshot=documentSnapshot($db,$order,$newInvoice);
    if ($order['handover_mode']) {
        $snapshot['accrual_basis']=$order['accrual_basis'];
        $snapshot['accrual_revision']=$order['accrual_revision'];
        if (readyContract($order)) {
            $posted=query($db,'SELECT min(charged_on) FROM dental_charge_events WHERE lab_id=? AND order_id=?',
                [$order['lab_id'],$order['id']])->fetchColumn();
            requireValue((bool)$posted,'Сначала завершите ОТК всего наряда.',409);
            $snapshot['charge_label']='Начислено после ОТК всего наряда · '.(new DateTimeImmutable($posted))->format('d.m.Y');
        }
    }
    if ($order['handover_mode']&&($delta=releasedAdjustment($db,$order))) $snapshot['prior_correction']=$delta;
    if (!$order['handover_mode']||$kind!=='invoice') return $snapshot;
    $scope=[$order['lab_id'],$order['id']];
    // Included in documentVersion. A change between preview and issue invalidates that preview.
    $snapshot['paid_before_issue']=(int)query($db,'SELECT COALESCE(sum(amount),0) FROM (
        SELECT amount FROM payments WHERE lab_id=? AND order_id=? AND document_id IS NULL
        UNION ALL SELECT amount FROM dental_open_allocations WHERE lab_id=? AND order_id=?
    ) paid',[...$scope,...$scope])->fetchColumn();
    return $snapshot;
}

function documentSnapshot(PDO $db, array $order,bool $newInvoice=false): array {
    $lab = $order['lab_id'];
    $prior = query($db,"SELECT snapshot FROM dental_current_documents WHERE lab_id=? AND order_id=? AND kind<>'work_order' AND handoff_id IS NULL
        AND snapshot->>'by_handoff' IS NULL
        ORDER BY CASE WHEN kind='invoice' THEN 0 ELSE 1 END,created_at,id LIMIT 1",[$lab,$order['id']])->fetchColumn();
    if ($prior) {
        $snapshot=json_decode($prior,true,16,JSON_THROW_ON_ERROR);
        // An earlier act or breakdown can predate bank setup. Its issued PDF stays frozen.
        if ($newInvoice) $snapshot['seller']=query($db,'SELECT '.partyColumns('lab').' FROM labs WHERE id=?',[$lab])->fetch();
        unset($snapshot['paid_before_issue'],$snapshot['prior_correction']);
        return $snapshot;
    }
    // Keep individual crowns distinguishable on the invoice and its breakdown.
    // Only the FDI codes belong here, never a case note or other free text.
    $identified=$order['handover_mode']?'true':'catalog_item_id IS NOT NULL';
    $itemName="concat_ws(' · ',name,CASE WHEN $identified AND teeth ~ '^[1-4][1-8]( [1-4][1-8])*$' THEN teeth END)";
    $operationName=$order['handover_mode']?"concat_ws(' · ',op.name,(SELECT i.teeth FROM production_tasks t
        JOIN order_items i ON i.lab_id=t.lab_id AND i.order_id=t.order_id AND i.id=t.item_id
        WHERE t.lab_id=op.lab_id AND t.order_id=op.order_id AND t.id=op.production_task_id
        AND i.teeth ~ '^[1-4][1-8]( [1-4][1-8])*$'))":'op.name';
    return [
        'order_number'=>$order['number'],'title'=>$order['title'],'doctor'=>$order['doctor'],
        'seller'=>query($db,'SELECT ' . partyColumns('lab') . ' FROM labs WHERE id=?',[$lab])->fetch(),
        'client'=>query($db,'SELECT ' . partyColumns('clinic') . ' FROM clinics WHERE lab_id=? AND id=?',[$lab,$order['clinic_id']])->fetch(),
        'items'=>query($db,'SELECT '.$itemName.' AS name,quantity,unit_price,price_adjustment,no_charge,
            (price_snapshot->>\'applied_bp\')::integer AS applied_bp,sku,unit,catalog_item_id FROM order_items
            WHERE lab_id=? AND order_id=? AND canceled_at IS NULL ORDER BY id',[$lab,$order['id']])->fetchAll(),
        'operations'=>query($db,'SELECT '.$operationName.' AS name,minutes,rate,included,'.OPERATION_AMOUNT_FIELDS.' FROM operations op
            WHERE lab_id=? AND order_id=? AND NOT EXISTS(SELECT 1 FROM production_tasks t
                JOIN order_items i ON i.lab_id=t.lab_id AND i.order_id=t.order_id AND i.id=t.item_id
                WHERE t.lab_id=op.lab_id AND t.order_id=op.order_id AND t.id=op.production_task_id AND i.canceled_at IS NOT NULL)
            ORDER BY id',[$lab,$order['id']])->fetchAll(),
    ];
}

final class InvoiceStateChanged extends RuntimeException {
    public function __construct(public readonly int $balance,public readonly int $revision) {
        parent::__construct('Счёт изменился. Проверьте остаток и подтвердите оплату заново.',409);
    }
}

function addPayment(PDO $db, array $user, array $data): array {
    financeAccess($user);
    $lab = $user['lab_id'];
    $doc = id($data['id'] ?? null);
    $base=documentScopeSql(" AND d.id=? AND d.kind='invoice'");
    // writeWorkspace holds the lab lock for this read, the approval check and the insert.
    $current=query($db,'SELECT d.revision,o.clinic_id,'.EFFECTIVE_DOCUMENT_TOTAL.'-'.APPLIED_DOCUMENT_PAYMENTS.' AS balance '.$base,[$lab,$doc])->fetch();
    requireValue((bool)$current,'Счёт не найден.',404);
    $balance=(int)$current['balance'];
    $revision=(int)$current['revision'];
    $clinic=$current['clinic_id'];
    $amount = money($data['amount'] ?? null);
    $reference = text($data,'reference','Номер платежа',100,true);
    $dated=array_key_exists('received_on',$data)||array_key_exists('method',$data)||array_key_exists('note',$data);
    $day=$dated?optionalDate($data,'received_on','Дата оплаты'):null;
    $method=$dated?text($data,'method','Способ оплаты',20,true):null;
    $note=$dated?text($data,'note','Комментарий',400):null;
    if ($dated) {
        requireValue($day&&$day<=journalToday(),'Проверьте дату оплаты.');
        requireValue(in_array($method,['bank','cash','card','other'],true),'Выберите способ оплаты.');
    }
    $prior = query($db,'SELECT amount,received_on,office_method,office_note,order_id FROM payments
        WHERE lab_id=? AND document_id=? AND reference=?',[$lab,$doc,$reference])->fetch();
    if ($prior) {
        requireValue((int)$prior['amount']===$amount&&(!$dated||(!$prior['order_id']&&$prior['received_on']===$day
            &&$prior['office_method']===$method&&$prior['office_note']===$note)),'Платёж с этим номером уже зарегистрирован.',409);
        return ['ok'=>true];
    }
    requireUnusedReference($db,[$lab,$clinic],$reference);
    requireValue($amount>0,'Сумма должна быть положительной.');
    $excess=max(0,$amount-max(0,$balance));
    $checked=$dated||isset($data['expected_balance'])||isset($data['invoice_revision'])||isset($data['confirmed_excess']);
    if ($checked||($data['overpayment_confirmed']??false)===true) {
        if (($data['expected_balance']??null)!==$balance||($data['invoice_revision']??null)!==$revision
            ||($data['confirmed_excess']??0)!==$excess) throw new InvoiceStateChanged($balance,$revision);
    }
    requireValue(!$excess||($data['overpayment_confirmed']??false)===true,
        'Сумма превышает остаток. Подтвердите регистрацию переплаты.');
    if ($dated) requireOpenPostingDay($db,[$lab,$clinic],$day);
    $payment=query($db,'INSERT INTO payments(lab_id,document_id,amount,reference,author_id,received_on,office_method,office_note)
        VALUES (?,?,?,?,?,?,?,?) RETURNING id',[$lab,$doc,$amount,$reference,$user['id'],$day,$method,$note])->fetchColumn();
    notify($db,$lab,'payment','payment:'.$payment,'document',$doc,'clinic',$clinic);
    notify($db,$lab,'payment','payment:'.$payment,'document',$doc,'accountants',null,$user['id']);
    if ($user['role']==='accountant') notify($db,$lab,'payment','payment:'.$payment,'document',$doc);
    return ['ok'=>true];
}
