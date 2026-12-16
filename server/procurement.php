<?php
declare(strict_types=1);
require_once __DIR__.'/purchase-mail.php';
require_once __DIR__.'/lab-mail.php';
require_once __DIR__.'/purchase-replies.php';
require_once __DIR__.'/purchase-returns.php';
require_once __DIR__.'/order-supplies.php';

const SUPPLIER_INVOICE_MAX_BYTES = 4194304;
const SUPPLIER_INVOICE_REQUEST_BYTES = 5630000;

// A task needs enough supply to reach its place in the actual reservation
// queue, including urgent work with a later deadline. Count each unit once.
function purchaseCoverage(array $row,array $queue,array $lines,string $today,bool $links=false): array {
    $free=(int)$row['available'];
    $minimum=(int)$row['minimum'];
    $pack=$row['pack_quantity']??null;
    $incoming=[];
    $unknown=0;
    $requested=0;
    $waiting=0;
    foreach ($lines as $line) {
        $qty=(int)$line['remaining'];
        $requested+=$qty;
        if (!$line['expected_on']||$line['expected_on']<$today||!in_array($line['status'],['sent','invoiced','paid','partial'],true)) {
            $unknown+=$qty;
        } else {
            $incoming[$line['expected_on']]=($incoming[$line['expected_on']]??0)+$qty;
        }
    }
    $deadlines=[];
    foreach ($queue as $task) {
        $day=max($today,$task['need_by']);
        $waiting+=$task['missing'];
        $deadlines[$day]['through']=$waiting;
        $deadlines[$day]['due']=($deadlines[$day]['due']??0)+$task['missing'];
    }
    if (!$deadlines) $deadlines[$today]=['through'=>0,'due'=>0];
    ksort($incoming);
    ksort($deadlines);
    $peak=-1;
    $confirmed=$through=$due=0;
    $byDate=[];
    foreach ($deadlines as $cutoff=>$volume) {
        $through=max($through,$volume['through']);
        $due+=$volume['due'];
        while (($next=key($incoming))!==null&&$next<=$cutoff) {
            $confirmed+=(int)current($incoming);
            next($incoming);
        }
        $byDate[$cutoff]=$free+$confirmed;
        $gap=max(0,$through+$minimum-$byDate[$cutoff]);
        if ($gap>$peak) {
            $peak=$gap;
            $at=['need_by'=>$cutoff,'demand'=>$through,'ahead'=>$through-$due,'confirmed'=>$confirmed,'shortage'=>$gap,
                'late'=>$requested-$unknown-$confirmed,'required'=>roundSupplyQuantity($gap,$pack)];
        }
    }
    // Intersect each task's share with confirmed supply by its own deadline.
    // The safety stock is not a production task. Never attribute it to a job.
    $orders=[];
    $start=0;
    $scheduled=$free+$requested-$unknown;
    foreach ($queue as $task) {
        $end=$start+$task['missing'];
        $onTime=$byDate[max($today,$task['need_by'])];
        $key=$task['number'];
        $orders[$key]??=['number'=>$key,'urgent'=>$task['urgent'],'need_by'=>$task['need_by'],
            'missing'=>0,'late'=>0,'unconfirmed'=>0];
        if ($links) $orders[$key]['id']=$task['order_id'];
        $orders[$key]['need_by']=min($orders[$key]['need_by'],$task['need_by']);
        $orders[$key]['missing']+=$task['missing'];
        $orders[$key]['late']+=max(0,min($end,$scheduled)-max($start,$onTime));
        $orders[$key]['unconfirmed']+=max(0,$end-max($start,$scheduled));
        $start=$end;
    }
    $additional=additionalPurchase($free-$waiting,$minimum,(int)$row['target'],$requested,$pack);
    return $at+['production_deficit'=>$waiting,'unconfirmed'=>$unknown,'additional'=>$additional,
        'review'=>max(0,$peak-$additional),'requests'=>$lines,'waiting_orders'=>array_values($orders)];
}

function purchaseAlerts(PDO $db,string $lab,bool $links): array {
    $priority=PRODUCTION_ALLOCATION_ORDER;
    $open=PRODUCTION_DEMAND_OPEN;
    $rows=query($db,"SELECT m.id,m.name,m.unit,m.minimum,m.target,m.stock-m.reserved
        - ".STOCK_UNAVAILABLE_QUANTITY." AS available,a.opened_at,sm.pack_quantity,
        (now() AT TIME ZONE dental_zone(m.lab_id))::date AS today,
        (SELECT jsonb_agg(jsonb_build_object('order_id',o.id,'number',o.number,'urgent',o.priority='urgent',
                'need_by',least(o.due_on,t.agreed_due_on,(ft.finish_by AT TIME ZONE dental_zone(t.lab_id))::date),
                'missing',t.required_quantity-t.reserved_quantity) ORDER BY $priority)
            FROM dental_production_demands t JOIN orders o ON o.lab_id=t.lab_id AND o.id=t.order_id
            LEFT JOIN dental_fitting_tasks ft ON ft.lab_id=t.lab_id AND ft.task_id=t.id
            WHERE t.lab_id=m.lab_id AND t.material_id=m.id AND $open) AS queue,
        (SELECT jsonb_agg(jsonb_build_object('id',b.id,'number',b.number,'reference',p.legacy_reference,
            'status',b.status,'expected_on',b.expected_on,'remaining',p.quantity-p.received) ORDER BY b.expected_on,b.number)
            FROM purchase_orders p LEFT JOIN purchase_batches b ON b.lab_id=p.lab_id AND b.id=p.batch_id
            WHERE p.lab_id=m.lab_id AND p.material_id=m.id AND p.status='ordered' AND p.quantity>p.received) AS requests
        FROM stock_alerts a JOIN materials m ON m.lab_id=a.lab_id AND m.id=a.material_id
        LEFT JOIN supplier_materials sm ON sm.lab_id=m.lab_id AND sm.material_id=m.id AND sm.preferred
        WHERE a.lab_id=? AND a.resolved_at IS NULL ORDER BY a.opened_at DESC LIMIT 100",[$lab])->fetchAll();
    foreach ($rows as &$row) {
        $plan=purchaseCoverage($row,json_decode($row['queue']??'[]',true,8,JSON_THROW_ON_ERROR),
            json_decode($row['requests']??'[]',true,8,JSON_THROW_ON_ERROR),$row['today'],$links);
        unset($row['queue'],$row['requests']);
        $row+=$plan;
    }
    return $rows;
}

function procurementRead(PDO $db,array $user,string $action,array $params): array {
    supplyAccess($user,'purchaser','storekeeper');
    $lab=$user['lab_id'];
    $receiving=$user['role']==='storekeeper';
    if (in_array($action,['suppliers','supplier'],true)) supplyAccess($user,'purchaser');
    if ($action==='suppliers') {
        return query($db,'SELECT id,name,legal_name,inn,email,phone,contact,auto_email FROM suppliers WHERE lab_id=? ORDER BY name,id',[$lab])->fetchAll();
    }
    if ($action==='supplier') {
        return procurementSupplier($db,$lab,id($params['id']??null));
    }
    if ($action==='purchase-workspace') {
        $onlyBatches=($params['view']??'')==='batches';
        $filter='';
        $bind=[$lab];
        $incoming="(b.status='sent' AND EXISTS(SELECT 1 FROM purchase_invoice_inbox i
                    WHERE i.lab_id=b.lab_id AND i.batch_id=b.id))";
        if ($onlyBatches) {
            $search=text($params,'batch_q','Поиск',160);
            $status=text($params,'batch_status','Этап',24);
            $invoice=text($params,'batch_invoice','Счёт',8);
            if ($search!=='') {
                $filter.=" AND strpos(replace(dental_fold(concat_ws(' ',b.number,b.supplier_name)),'ё','е'),
                    replace(dental_fold(?::text),'ё','е'))>0";
                $bind[]=preg_replace('/^(?:закупка\s*)?№\s*/iu','',$search);
            }
            if ($status!=='') {
                $filter.=' AND b.status=?';
                $bind[]=$status;
            }
            if (!$receiving&&in_array($invoice,['yes','no'],true)) $filter.=' AND '.($invoice==='no'?'NOT ':'').$incoming;
        }
        $batches=$receiving
            ? query($db,"SELECT id,number,supplier_name,status,created_at FROM purchase_batches b
                WHERE lab_id=? AND status IN ('paid','partial','received','short_closed') $filter ORDER BY number DESC LIMIT 100",$bind)->fetchAll()
            : query($db,"SELECT b.*,pm.state AS mail_state,
                EXISTS(SELECT 1 FROM purchase_orders po WHERE po.lab_id=b.lab_id AND po.batch_id=b.id
                    AND po.item_snapshot->>'price_pending'='true') AS price_pending,
                $incoming AS has_incoming_invoice FROM purchase_batches b
                LEFT JOIN purchase_mail pm ON pm.lab_id=b.lab_id AND pm.batch_id=b.id
                WHERE b.lab_id=? $filter ORDER BY b.number DESC LIMIT 100",$bind)->fetchAll();
        if ($onlyBatches) return $batches;
        return [
            // The register needs only outstanding standalone deliveries carried over from the old workflow.
            ...(($params['view']??'')==='register'
                ? ['incoming'=>$user['role']==='purchaser'?[]:query($db,"SELECT p.id,p.quantity,p.received,p.supplier,p.legacy_reference,m.name AS material,m.sku,m.unit
                    FROM purchase_orders p JOIN materials m ON m.lab_id=p.lab_id AND m.id=p.material_id
                    WHERE p.lab_id=? AND p.batch_id IS NULL AND p.status='ordered'
                    ORDER BY p.created_at,p.id LIMIT 100",[$lab])->fetchAll()]
                : ['alerts'=>$receiving?[]:purchaseAlerts($db,$lab,$user['role']==='owner')]),
            'replies'=>$receiving?null:purchaseReplyPage($db,$lab,$params),
            'open_returns'=>$receiving?null:openPurchaseReturns($db,$lab,$params),
            'batches'=>$batches,
            'mail_issues'=>$receiving?[]:query($db,"SELECT b.id,b.number,b.supplier_name,pm.state,pm.handled_at,pm.attempt,pm.last_error
                FROM purchase_mail pm JOIN purchase_batches b ON b.lab_id=pm.lab_id AND b.id=pm.batch_id
                WHERE pm.lab_id=? AND b.status='prepared' AND (pm.state='failed'
                    OR (pm.state='sending' AND pm.handled_at<now()-interval '15 minutes'))
                ORDER BY pm.handled_at NULLS FIRST,b.number LIMIT 100",[$lab])->fetchAll(),
        ];
    }
    $batch=procurementBatch($db,$lab,id($params['id']??null));
    if ($receiving) requireValue(in_array($batch['status'],['paid','partial','received','short_closed'],true),
        'Поставка ещё не передана на приёмку.',404);
    $batch['items']=purchaseLines($db,$lab,$batch['id']);
    $batch['waiting_orders']=query($db,"SELECT o.id,o.number,o.title,m.id AS material_id,m.name,m.unit,
        sum(t.required_quantity-t.reserved_quantity) AS missing
        FROM purchase_orders p JOIN dental_production_demands t ON t.lab_id=p.lab_id AND t.material_id=p.material_id
        JOIN orders o ON o.lab_id=t.lab_id AND o.id=t.order_id
        JOIN materials m ON m.lab_id=t.lab_id AND m.id=t.material_id
        WHERE p.lab_id=? AND p.batch_id=? AND p.status='ordered' AND p.received<p.quantity
            AND t.finished_at IS NULL AND t.required_quantity>t.reserved_quantity
            AND o.status IN ('accepted','modeling','production','quality')
        GROUP BY o.id,m.id ORDER BY (o.priority='urgent') DESC,o.due_on,o.number,m.name",[$lab,$batch['id']])->fetchAll();
    $batch['review_invoice']=invoiceNeedsReview($batch,$batch['items']);
    $batch['receipts']=query($db,'SELECT r.id,r.lines,r.note,r.created_at,r.cost_review,u.name AS author,
        w.number AS waybill_number,w.issued_on AS waybill_date FROM purchase_receipts r
        LEFT JOIN purchase_waybills w ON w.lab_id=r.lab_id AND w.id=r.waybill_id
        JOIN users u ON u.lab_id=r.lab_id AND u.id=r.author_id
        WHERE r.lab_id=? AND r.batch_id=? ORDER BY r.created_at DESC,r.id',[$lab,$batch['id']])->fetchAll();
    $includeOrderLinks=$user['role']==='owner';
    foreach($batch['receipts'] as &$receipt) {
        $receipt['lines']=json_decode($receipt['lines'],true,16,JSON_THROW_ON_ERROR);
        if ($receiving) unset($receipt['cost_review']);
        if ($includeOrderLinks) continue;
        foreach($receipt['lines'] as &$line) {
            if (!isset($line['allocations'])) continue;
            foreach($line['allocations'] as &$allocation) unset($allocation['id']);
            unset($allocation);
        }
        unset($line);
    }
    unset($receipt);
    if (!$includeOrderLinks) {
        foreach (array_keys($batch['waiting_orders']) as $index) {
            unset($batch['waiting_orders'][$index]['id'],$batch['waiting_orders'][$index]['title']);
        }
    }
    addPurchaseReturns($db,$batch,$receiving,$receiving||$user['role']==='owner');
    if ($receiving) return array_intersect_key($batch,array_flip(['id','number','supplier_name','status','items','waiting_orders','receipts','review_invoice','expected_on','returns']));
    $batch['requests']=relatedRequests($db,$batch);
    $batch['arrival_history']=query($db,'SELECT h.revision,h.expected_on,h.note,u.name AS author,h.created_at
        FROM purchase_arrival_history h JOIN users u ON u.lab_id=h.lab_id AND u.id=h.author_id
        WHERE h.lab_id=? AND h.batch_id=? ORDER BY h.revision DESC LIMIT 50',[$lab,$batch['id']])->fetchAll();
    if ($batch['status']==='sent') $batch['invoice_inbox']=query($db,'SELECT id,sender,original_name,received_at
        FROM purchase_invoice_inbox WHERE lab_id=? AND batch_id=? ORDER BY received_at DESC,id',[$lab,$batch['id']])->fetchAll();
    $batch['invoice_file']=query($db,'SELECT original_name,created_at FROM supplier_invoice_files
        WHERE lab_id=? AND batch_id=?',[$lab,$batch['id']])->fetch()?:null;
    if ($batch['status']==='short_closed') {
        $batch['settlement']=query($db,'SELECT s.method,s.amount,s.settled_on,s.reference,s.note,s.created_at,u.name AS author
            FROM purchase_short_settlements s JOIN users u ON u.lab_id=s.lab_id AND u.id=s.author_id
            WHERE s.lab_id=? AND s.batch_id=?',[$lab,$batch['id']])->fetch();
    }
    [$batch['subject'],$batch['message']]=purchaseLetter($batch,$batch['items']);
    $batch['mail_history']=query($db,'SELECT e.attempt,e.kind,e.reason,e.created_at,u.name AS actor
        FROM purchase_mail_events e LEFT JOIN users u ON u.lab_id=e.lab_id AND u.id=e.actor_id
        WHERE e.lab_id=? AND e.batch_id=? ORDER BY e.id DESC',[$lab,$batch['id']])->fetchAll();
    if ($batch['status']==='prepared'&&$batch['mail_state']!=='sending')
        $batch['mail_problem']=purchaseMailProblem($db,$batch,$batch['items']);
    $batch['discrepancy']=purchaseDiscrepancy($batch,$batch['items']);
    $batch['mail_from']=labMailStatus($db,$lab)['address']??purchaseMailSender();
    $batch['mail_ready']=$batch['mail_from']!==null;
    return $batch;
}

function supplierInvoiceAttachment(mixed $file): array {
    requireValue(is_array($file),'Выберите PDF счёта.');
    $encoded=$file['base64']??null;
    requireValue(is_string($encoded),'Выберите PDF счёта.');
    requireValue(strlen($encoded)<=4*intdiv(SUPPLIER_INVOICE_MAX_BYTES+2,3),'Максимальный размер PDF — 4 МБ.',413);
    $pdf=base64_decode($encoded,true);
    requireValue(is_string($pdf)&&str_starts_with($pdf,'%PDF-')
        && str_ends_with(rtrim($pdf,"\x00\x09\x0A\x0C\x0D\x20"),'%%EOF'),'Приложите исходный файл PDF.',415);
    requireValue(strlen($pdf)<=SUPPLIER_INVOICE_MAX_BYTES,'Максимальный размер PDF — 4 МБ.',413);
    return [text($file,'name','Имя PDF',160,true),$pdf];
}

function attachSupplierInvoice(PDO $db,array $user,string $batch,mixed $file): void {
    [$name,$pdf]=supplierInvoiceAttachment($file);
    $added=query($db,"INSERT INTO supplier_invoice_files(lab_id,batch_id,original_name,contents,author_id)
        VALUES (?,?,?,decode(?,'base64'),?) ON CONFLICT(lab_id,batch_id) DO NOTHING RETURNING batch_id",
        [$user['lab_id'],$batch,$name,base64_encode($pdf),$user['id']])->fetchColumn();
    requireValue(is_string($added),'К этому счёту уже приложен оригинал.',409);
}

function downloadSupplierInvoice(PDO $db,array $user,array $params): never {
    supplyAccess($user,'purchaser');
    $file=query($db,"SELECT b.number,b.invoice_date,encode(f.contents,'base64') AS contents
        FROM supplier_invoice_files f JOIN purchase_batches b ON b.lab_id=f.lab_id AND b.id=f.batch_id
        WHERE f.lab_id=? AND f.batch_id=?",[$user['lab_id'],id($params['id']??null)])->fetch();
    requireValue((bool)$file,'Оригинал счёта не найден.',404);
    outputSupplierInvoicePdf(base64_decode($file['contents'],true),'dental-supplier-invoice-'.$file['number'].'-'.$file['invoice_date'].'.pdf');
}

function outputSupplierInvoicePdf(string $pdf,string $filename): never {
    header('Content-Type: application/pdf');
    header("Content-Security-Policy: sandbox; default-src 'none'");
    header('Content-Disposition: attachment; filename="'.$filename.'"');
    header('Content-Length: '.strlen($pdf));
    echo $pdf;
    exit;
}

function procurementSupplier(PDO $db,string $lab,string $id): array {
    $supplier=query($db,'SELECT * FROM suppliers WHERE lab_id=? AND id=?',[$lab,$id])->fetch();
    requireValue((bool)$supplier,'Поставщик не найден.',404);
    return $supplier;
}

function procurementBatch(PDO $db,string $lab,string $id): array {
    $batch=query($db,"SELECT b.*,pm.state AS mail_state,
        coalesce(pm.attempt,0) AS mail_attempt,pm.last_error AS mail_error,pm.handled_at AS mail_handled_at,
        COALESCE(pm.state='sending' AND pm.handled_at<now()-interval '15 minutes',false) AS mail_reconcile_ready
        FROM purchase_batches b
        LEFT JOIN purchase_mail pm ON pm.lab_id=b.lab_id AND pm.batch_id=b.id WHERE b.lab_id=? AND b.id=?",[$lab,$id])->fetch();
    requireValue((bool)$batch,'Закупочный лист не найден.',404);
    return $batch;
}

function purchasePdfSource(PDO $db,array $user,array $params): array {
    supplyAccess($user,'purchaser');
    $batch=procurementBatch($db,$user['lab_id'],id($params['id']??null));
    $batch['parties']=$batch['party_snapshot']===null
        ? ['supplier'=>['name'=>$batch['supplier_name'],'email'=>$batch['recipient']]]
        : json_decode($batch['party_snapshot'],true,8,JSON_THROW_ON_ERROR);
    return [$batch,purchaseLines($db,$user['lab_id'],$batch['id'])];
}

function purchaseLines(PDO $db,string $lab,string $batch): array {
    $lines=query($db,'SELECT p.id,p.material_id,p.quantity,p.received,p.item_snapshot,p.invoice_unit_cost
        FROM purchase_orders p WHERE p.lab_id=? AND p.batch_id=? ORDER BY p.created_at,p.id',[$lab,$batch])->fetchAll();
    foreach($lines as &$line) {
        $line['item']=json_decode($line['item_snapshot'],true,16,JSON_THROW_ON_ERROR);
        unset($line['item_snapshot']);
    }
    return $lines;
}

function purchaseQuantity(int $milli): string {
    return rtrim(rtrim(number_format($milli/1000,3,',',' '),'0'),',');
}

function purchaseCost(int $quantity,int $unitPrice): int {
    return intdiv($quantity,1000)*$unitPrice + intdiv(($quantity%1000)*$unitPrice+500,1000);
}

function purchaseDescription(array $line): string {
    $unit=$line['item']['unit'];
    $qty=(int)$line['quantity'];
    $pack=(int)($line['item']['pack_quantity']??0);
    $description=purchaseQuantity($qty).' '.$unit;
    if ($pack>0) $description.=' ('.intdiv($qty,$pack).' уп. по '.purchaseQuantity($pack).' '.$unit.')';
    return $description;
}

function purchaseLetter(array $batch,array $lines): array {
    $subject='Запрос счёта по закупке № ' . $batch['number'];
    $body="Здравствуйте!\n\nПросим выставить счёт и указать срок поставки:\n";
    foreach($lines as $line) {
        $item=$line['item'];
        $body.='• ' . $item['name'] . ' (' . $item['supplier_sku'] . ') — ' . purchaseDescription($line) . "\n";
    }
    $parties=json_decode($batch['party_snapshot']??'{}',true,8,JSON_THROW_ON_ERROR);
    $buyer=purchaseBuyerText($parties['buyer']??[]);
    if ($buyer!=='') $body.="\n".$buyer."\n";
    return [$subject,$body . "\nПриложите счёт в PDF к ответу на это письмо."];
}

function purchaseDiscrepancy(array $batch,array $lines): ?array {
    if ($batch['status']!=='partial') return null;
    $subject='Расхождение при приёмке по закупочному листу № ' . $batch['number'];
    $rub=static fn(int $amount): string=>number_format($amount/100,2,',',' ').' ₽';
    $body="Здравствуйте!\n\nПо счёту № ".$batch['invoice_number'].' от '.date('d.m.Y',strtotime($batch['invoice_date']))
        .' оплачено '.$rub((int)$batch['invoice_amount']).". При приёмке выявлена недопоставка.\n";
    foreach($lines as $line) {
        $expected=(int)$line['quantity'];
        $received=(int)$line['received'];
        if ($received >= $expected) continue;
        $item=$line['item'];
        $unit=' ' . $item['unit'];
        $body.='• ' . $item['name'] . ' (' . $item['supplier_sku'] . '): заказано ' . purchaseQuantity($expected) . $unit .
            ', получено ' . purchaseQuantity($received) . $unit . ', разница ' . purchaseQuantity($expected-$received) . $unit;
        if ($line['invoice_unit_cost']!==null) {
            $price=(int)$line['invoice_unit_cost'];
            $body.=' на сумму '.$rub(purchaseCost($expected,$price)-purchaseCost($received,$price)).' по цене счёта';
        }
        $body.=".\n";
    }
    return ['subject'=>$subject,'body'=>$body . "\nПросим подтвердить срок допоставки или согласовать корректировку."];
}

function purchaseMailSender(): ?string {
    $path=__DIR__ . '/private/procurement-mail.ini';
    if (!is_file($path) || !function_exists('mail')) return null;
    $config=parse_ini_file($path,false,INI_SCANNER_TYPED);
    if (!$config || ($config['enabled']??false)!==true || !is_string($config['from']??null)) return null;
    return filter_var($config['from'],FILTER_VALIDATE_EMAIL)!==false ? $config['from'] : null;
}

function queuePurchaseMail(PDO $db,array $batch,?string $actor=null): void {
    requireValue($batch['status']==='prepared','Закупочный лист уже обработан.',409);
    requireValue(filter_var($batch['recipient'],FILTER_VALIDATE_EMAIL)!==false,'Заполните почту поставщика.');
    requireValue(labMailStatus($db,$batch['lab_id'])!==null||purchaseMailSender()!==null,'Для отправки подключите почту закупок.',409);
    $lines=purchaseLines($db,$batch['lab_id'],$batch['id']);
    $problem=purchaseMailProblem($db,$batch,$lines);
    requireValue($problem==='',$problem,409);
    [$subject,$body]=purchaseLetter($batch,$lines);
    $attempt=query($db,"INSERT INTO purchase_mail(lab_id,batch_id,recipient,subject,body) VALUES (?,?,?,?,?)
        ON CONFLICT(lab_id,batch_id) DO UPDATE SET state='queued',handled_at=NULL,created_at=now(),
            last_error='',attempt=purchase_mail.attempt+1,subject=excluded.subject,body=excluded.body,recipient=excluded.recipient
        WHERE purchase_mail.state='failed' RETURNING attempt",
        [$batch['lab_id'],$batch['id'],$batch['recipient'],$subject,$body])->fetchColumn();
    requireValue($attempt!==false,'Запрос уже в очереди или передан почте.',409);
    purchaseMailEvent($db,$batch['lab_id'],$batch['id'],$attempt,'queued',$actor);
}

function finishPurchaseMail(PDO $db,array $message,bool $accepted): bool {
    query($db,'SELECT id FROM labs WHERE id=? FOR UPDATE',[$message['lab_id']]);
    $error=$accepted?'':'Почтовый сервис не принял письмо.';
    $changed=query($db,"UPDATE purchase_mail SET state=?,handled_at=clock_timestamp(),last_error=?
        WHERE lab_id=? AND id=? AND state='sending' AND handled_at=? AND attempt=? RETURNING id",
        [$accepted?'submitted':'failed',$error,$message['lab_id'],$message['id'],$message['handled_at'],$message['attempt']])->fetchColumn();
    if ($changed) purchaseMailEvent($db,$message['lab_id'],$message['batch_id'],$message['attempt'],
        $accepted?'submitted':'failed',null,$error);
    if ($accepted&&$changed) query($db,"UPDATE purchase_batches SET status='sent' WHERE lab_id=? AND id=? AND status='prepared'",
        [$message['lab_id'],$message['batch_id']]);
    return (bool)$changed;
}

function preparePurchase(PDO $db,string $lab,string $supplierId,bool $automatic=false): ?string {
    $supplier=procurementSupplier($db,$lab,$supplierId);
    $lines=query($db,"SELECT p.id,p.quantity,sm.unit_price,sm.supplier_sku,sm.auto_limit,sm.pack_quantity,m.name,m.unit
        FROM purchase_orders p JOIN materials m ON m.lab_id=p.lab_id AND m.id=p.material_id
        JOIN supplier_materials sm ON sm.lab_id=p.lab_id AND sm.material_id=p.material_id AND sm.preferred
        WHERE p.lab_id=? AND sm.supplier_id=? AND p.status='draft' AND p.batch_id IS NULL ORDER BY p.created_at,p.id",
        [$lab,$supplierId])->fetchAll();
    if (!$lines) return null;
    $eligible=[];
    $total=0;
    $committed=$automatic?purchaseDailyCommitted($db,$lab,$supplierId):0;
    $max=(int)$supplier['auto_budget']-$committed;
    foreach($lines as $line) {
        requireValue(!$line['pack_quantity']||$line['quantity']%$line['pack_quantity']===0,
            'Фасовка изменилась. Обновите привязку поставщика и проверьте количество.',409);
        $amount=purchaseCost((int)$line['quantity'],(int)$line['unit_price']);
        if ($automatic && (
            !$supplier['auto_email'] || $amount===0 || (int)$line['quantity']>(int)$line['auto_limit'] || $amount+$total>$max
        )) continue;
        $eligible[]=$line;
        $total+=$amount;
    }
    if (!$eligible) return null;
    return createPurchaseBatch($db,$lab,$supplier,$eligible,$total,$automatic);
}

function createPurchaseBatch(PDO $db,string $lab,array $supplier,array $eligible,int $total,bool $automatic): string {
    $supplierId=$supplier['id'];
    requireValue($total<=1000000000,'Закупочный лист превышает допустимую сумму.');
    $number=query($db,'SELECT COALESCE(max(number),0)+1 FROM purchase_batches WHERE lab_id=?',[$lab])->fetchColumn();
    $buyer=purchaseBuyer($db,$lab);
    $parties=['buyer'=>$buyer,'supplier'=>array_intersect_key($supplier,$buyer)];
    $batch=query($db,'INSERT INTO purchase_batches(lab_id,supplier_id,number,supplier_name,recipient,amount,automatic,party_snapshot)
        VALUES (?,?,?,?,?,?,?,?) RETURNING *',[$lab,$supplierId,$number,$supplier['name'],$supplier['email'],$total,
            $automatic?'true':'false',json_encode($parties,JSON_THROW_ON_ERROR)])->fetch();
    foreach($eligible as $line) {
        $lineId=$line['id'];
        unset($line['id'],$line['auto_limit']);
        query($db,"UPDATE purchase_orders SET status='ordered',supplier=?,batch_id=?,item_snapshot=?
            WHERE lab_id=? AND id=?",[$supplier['name'],$batch['id'],json_encode($line,JSON_THROW_ON_ERROR),$lab,$lineId]);
    }
    if ($automatic) queuePurchaseMail($db,$batch);
    notify($db,$lab,'purchase','purchase:'.$batch['id'],'purchase',$batch['id']);
    return $batch['id'];
}

function stockPurchaseOptions(PDO $db,array $user,string $material): array {
    supplyAccess($user,'purchaser');
    $lab=$user['lab_id'];
    [$item,$free,$need]=purchasePosition($db,$lab,$material);
    $incoming=query($db,"SELECT id,batch_id,quantity,received FROM purchase_orders
        WHERE lab_id=? AND material_id=? AND status='ordered' ORDER BY id",[$lab,$material])->fetchAll();
    $suppliers=query($db,'SELECT s.id,s.name,s.email,sm.supplier_sku,sm.unit_price,sm.pack_quantity,sm.preferred
        FROM suppliers s LEFT JOIN supplier_materials sm ON sm.lab_id=s.lab_id AND sm.supplier_id=s.id AND sm.material_id=?
        WHERE s.lab_id=? ORDER BY sm.preferred DESC NULLS LAST,s.name,s.id',[$material,$lab])->fetchAll();
    $pending=array_sum(array_column($incoming,'quantity'))-array_sum(array_column($incoming,'received'));
    return ['pending'=>$pending,'suggested'=>$need?:max(0,(int)$item['target']-$free-$pending),
        'suppliers'=>$suppliers,'version'=>hash('sha256',json_encode([$material,$free,$need,$incoming,$suppliers],JSON_THROW_ON_ERROR))];
}

// The workspace transaction holds the lab lock. Validate the entire selection
// before inserting a new supplier, which itself changes the available choices.
function purchaseFromStock(PDO $db,array $user,array $items): array {
    $lab=$user['lab_id'];
    requireValue(array_is_list($items)&&count($items)>=1&&count($items)<=100,'Выберите от 1 до 100 материалов.');
    $options=[];
    foreach ($items as $data) {
        requireValue(is_array($data),'Проверьте позиции закупки.');
        $material=id($data['material_id']??null);
        requireValue(!isset($options[$material]),'Материал уже есть в корзине.');
        $options[$material]=stockPurchaseOptions($db,$user,$material);
        if (($data['version']??null)!==$options[$material]['version']) {
            $name=stockMaterial($db,$lab,$material)['name'];
            requireValue(false,'Изменились условия закупки «'.$name.'». Откройте позицию в корзине и проверьте данные.',409);
        }
    }
    $groups=$created=[];
    foreach ($items as $data) {
        $material=id($data['material_id']);
        if (isset($data['new_supplier'])) {
            $name=text($data,'new_supplier','Название поставщика',100,true);
            $email=text($data,'email','Почта',160);
            if (!isset($created[$name])) {
                requireValue(!query($db,'SELECT 1 FROM suppliers WHERE lab_id=? AND dental_fold(name)=dental_fold(?)',[$lab,$name])->fetchColumn(),
                    'Такой поставщик уже есть. Выберите его из списка.');
                $created[$name]=['id'=>saveParty($db,$user,'supplier',['name'=>$name,'email'=>$email])['id'],'email'=>$email];
            }
            requireValue($email===$created[$name]['email'],'Укажите один адрес почты для поставщика «'.$name.'».');
            $supplierId=$created[$name]['id'];
        } else $supplierId=id($data['supplier_id']??null);
        if (!isset($groups[$supplierId])) $groups[$supplierId]=[
            'supplier'=>procurementSupplier($db,$lab,$supplierId),'lines'=>[],'total'=>0];
        $item=stockMaterial($db,$lab,$material);
        $pack=array_column($options[$material]['suppliers'],'pack_quantity','id')[$supplierId]??null;
        $quantity=milliQuantity($data['quantity']??null);
        requireValue(!$pack||$quantity%$pack===0,'Количество должно быть кратно упаковке.');
        $unknown=($data['unit_price']??null)==='';
        $price=$unknown?0:money($data['unit_price']??null);
        $total=purchaseCost($quantity,$price);
        requireValue($unknown||$total>0,'Проверьте цену и количество. Сумма должна быть больше нуля.');
        $line=query($db,"INSERT INTO purchase_orders(lab_id,material_id,quantity) VALUES (?,?,?)
            ON CONFLICT(lab_id,material_id) WHERE status='draft' DO UPDATE SET quantity=excluded.quantity RETURNING id",
            [$lab,$material,$quantity])->fetchColumn();
        $groups[$supplierId]['lines'][]=['id'=>$line,'name'=>$item['name'],'unit'=>$item['unit'],
            'supplier_sku'=>text($data,'supplier_sku','Артикул поставщика',64,true),'unit_price'=>$price,
            'price_pending'=>$unknown,'pack_quantity'=>$pack,'quantity'=>$quantity];
        $groups[$supplierId]['total']+=$total;
    }
    $ids=[];
    foreach ($groups as $group) {
        $ids[]=createPurchaseBatch($db,$lab,$group['supplier'],$group['lines'],$group['total'],false);
    }
    // The supplier snapshot freezes which requests were created together.
    // The mail and PDF builders only use the current supplier and buyer.
    if (count($ids)>1) {
        $list=json_encode($ids,JSON_THROW_ON_ERROR);
        query($db,"UPDATE purchase_batches SET party_snapshot=jsonb_set(party_snapshot,'{requests}',?::jsonb)
            WHERE lab_id=? AND id IN (SELECT value::uuid FROM jsonb_array_elements_text(?::jsonb))",[$list,$lab,$list]);
    }
    foreach (array_keys($options) as $material) refreshPurchaseDraft($db,$lab,$material);
    return ['id'=>$ids[0],'requests'=>$ids];
}

function relatedRequests(PDO $db,array $batch): array {
    $ids=json_decode($batch['party_snapshot']??'{}',true,8,JSON_THROW_ON_ERROR)['requests']??[];
    if (!$ids) return [];
    return query($db,"SELECT b.id,b.number,b.supplier_name,b.recipient,b.status,m.state AS mail_state,
        coalesce(m.attempt,0) AS mail_attempt FROM purchase_batches b
        LEFT JOIN purchase_mail m ON m.lab_id=b.lab_id AND m.batch_id=b.id
        WHERE b.lab_id=? AND b.id IN (SELECT value::uuid FROM jsonb_array_elements_text(?::jsonb))
        ORDER BY b.number",[$batch['lab_id'],json_encode($ids,JSON_THROW_ON_ERROR)])->fetchAll();
}

function queueRelatedRequests(PDO $db,array $user,array $batch,mixed $attempts): array {
    $requests=relatedRequests($db,$batch);
    requireValue(is_array($attempts)&&count($attempts)>1&&count($requests)===count($attempts),
        'Проверьте состав запросов.',409);
    foreach ($requests as $request) {
        requireValue(isset($attempts[$request['id']])&&$attempts[$request['id']]===0&&
            $request['status']==='prepared'&&!$request['mail_state']&&$request['recipient']!=='',
            'Статус запросов изменился. Обновите закупку и проверьте отправку по каждому поставщику.',409);
        queuePurchaseMail($db,procurementBatch($db,$user['lab_id'],$request['id']),$user['id']);
    }
    return ['id'=>$batch['id'],'queued'=>count($requests)];
}

function registerArrivalDate(PDO $db,array $user,array $batch,?string $date,string $note): void {
    $lab=$user['lab_id'];
    $id=$batch['id'];
    $revision=query($db,'UPDATE purchase_batches SET expected_on=?,arrival_revision=arrival_revision+1
        WHERE lab_id=? AND id=? AND arrival_revision=? AND status=? RETURNING arrival_revision',
        [$date,$lab,$id,$batch['arrival_revision'],$batch['status']])->fetchColumn();
    requireValue((bool)$revision,'Условия поставки изменились. Обновите карточку закупки.',409);
    query($db,'INSERT INTO purchase_arrival_history(lab_id,batch_id,revision,expected_on,note,author_id)
        VALUES (?,?,?,?,?,?)',[$lab,$id,$revision,$date,$note,$user['id']]);
}

function procurementWrite(PDO $db,array $user,string $action,array $data): array {
    $roles=match($action) {
        'purchase-paid','supplier-auto','purchase-short-close','purchase-return-close'=>[],
        'purchase-check'=>['storekeeper'],
        default=>['purchaser'],
    };
    supplyAccess($user,...$roles);
    $lab=$user['lab_id'];
    if ($action==='supplier') return saveParty($db,$user,'supplier',$data);
    if ($action==='supplier-auto') {
        $supplier=procurementSupplier($db,$lab,id($data['id']??null));
        $enabled=($data['auto_email']??false)===true;
        $limit=money($data['auto_budget']??'0');
        requireValue(!$enabled || ($supplier['email']!==''&&$limit>0),'Укажите почту поставщика и разрешённую сумму автозакупок.');
        query($db,'UPDATE suppliers SET auto_email=?,auto_budget=? WHERE lab_id=? AND id=?',
            [$enabled?'true':'false',$limit,$lab,$supplier['id']]);
        return ['ok'=>true];
    }
    if ($action==='supplier-material') {
        $supplier=procurementSupplier($db,$lab,id($data['supplier_id']??null));
        $material=stockMaterial($db,$lab,id($data['material_id']??null));
        $preferred=($data['preferred']??false)===true;
        $isOwner=$user['role']==='owner';
        $limit=$isOwner?milliQuantity($data['auto_limit']??'0',true):0;
        $pack=isset($data['pack_quantity'])&&$data['pack_quantity']!==''?milliQuantity($data['pack_quantity']):null;
        if (!array_key_exists('pack_quantity',$data)) {
            $pack=query($db,'SELECT pack_quantity FROM supplier_materials WHERE lab_id=? AND material_id=? AND supplier_id=?',
                [$lab,$material['id'],$supplier['id']])->fetchColumn()?:null;
        }
        if ($preferred) query($db,'UPDATE supplier_materials SET preferred=false
            WHERE lab_id=? AND material_id=? AND supplier_id<>? AND preferred',[$lab,$material['id'],$supplier['id']]);
        query($db,'INSERT INTO supplier_materials(lab_id,material_id,supplier_id,supplier_sku,unit_price,preferred,auto_limit,pack_quantity)
            VALUES (?,?,?,?,?,?,?,?) ON CONFLICT(lab_id,material_id,supplier_id) DO UPDATE SET
            supplier_sku=excluded.supplier_sku,unit_price=excluded.unit_price,preferred=excluded.preferred,pack_quantity=excluded.pack_quantity,
            auto_limit=CASE WHEN ?::boolean THEN excluded.auto_limit
                WHEN (supplier_materials.supplier_sku,supplier_materials.unit_price,supplier_materials.preferred,supplier_materials.pack_quantity)
                    IS NOT DISTINCT FROM (excluded.supplier_sku,excluded.unit_price,excluded.preferred,excluded.pack_quantity) THEN supplier_materials.auto_limit
                ELSE 0 END',
            [$lab,$material['id'],$supplier['id'],text($data,'supplier_sku','Артикул поставщика',64,true),
                money($data['unit_price']??null),$preferred?'true':'false',$limit,$pack,$isOwner?'true':'false']);
        refreshPurchaseDraft($db,$lab,$material['id']);
        return ['ok'=>true];
    }
    if ($action==='purchase-prepare') {
        if (array_key_exists('items',$data)) {
            requireValue(is_array($data['items']),'Проверьте корзину.');
            return purchaseFromStock($db,$user,$data['items']);
        }
        if (array_key_exists('material_id',$data)) return purchaseFromStock($db,$user,[$data]);
        $batch=preparePurchase($db,$lab,id($data['supplier_id']??null));
        requireValue(is_string($batch),'У поставщика нет черновиков закупок.',409);
        return ['id'=>$batch];
    }
    $batch=procurementBatch($db,$lab,id($data['id']??null));
    $id=$batch['id'];
    if ($action==='purchase-return-close') return closePurchaseReturn($db,$user,$batch,$data);
    if ($action==='purchase-arrival') {
        requireValue(in_array($batch['status'],['sent','invoiced','paid','partial'],true),'Срок можно подтвердить по открытой отправленной закупке.',409);
        $date=optionalDate($data,'expected_on','Дата поставки');
        $today=(new DateTimeImmutable('now',LabClock::zone()))->format('Y-m-d');
        requireValue($date===null||$date>=$today,'Подтвердите текущую или будущую дату поставки.');
        $note=text($data,'note','Основание',240,true);
        requireValue(($data['revision']??null)===(int)$batch['arrival_revision'],'Срок уже менялся. Обновите карточку закупки.',409);
        requireValue($date!==$batch['expected_on'],'Укажите новый срок или снимите подтверждение.');
        registerArrivalDate($db,$user,$batch,$date,$note);
    } elseif ($action==='purchase-mail-queue') {
        if (array_key_exists('attempts',$data)) return queueRelatedRequests($db,$user,$batch,$data['attempts']);
        checkPurchaseAttempt($batch,$data);
        requireValue($batch['mail_state']!=='sending','Проверьте результат предыдущей отправки перед повтором.',409);
        queuePurchaseMail($db,$batch,$user['id']);
    } elseif ($action==='purchase-mail-reconcile') {
        checkPurchaseAttempt($batch,$data);
        requireValue($batch['status']==='prepared'&&$batch['mail_state']==='sending','Письмо не требует сверки.',409);
        $sent=$data['sent']??null;
        requireValue(is_bool($sent),'Укажите результат сверки.');
        $reason=$sent?'':'Сотрудник подтвердил, что письмо не отправлено.';
        $changed=query($db,"UPDATE purchase_mail SET state=?,last_error=?,handled_at=clock_timestamp()
            WHERE lab_id=? AND batch_id=? AND state='sending' AND attempt=?
            AND handled_at<now()-interval '15 minutes' RETURNING id",[$sent?'submitted':'failed',$reason,$lab,$id,$batch['mail_attempt']])->fetchColumn();
        requireValue((bool)$changed,'Обработка письма ещё может выполняться. Сверка доступна через 15 минут.',409);
        purchaseMailEvent($db,$lab,$id,$batch['mail_attempt'],$sent?'confirmed':'not_sent',$user['id']);
        if ($sent) query($db,"UPDATE purchase_batches SET status='sent' WHERE lab_id=? AND id=?",[$lab,$id]);
    } elseif ($action==='purchase-sent') {
        checkPurchaseAttempt($batch,$data);
        requireValue($batch['status']==='prepared' && !in_array($batch['mail_state'],['queued','sending'],true),
            'Лист уже обработан или находится в очереди почты.',409);
        query($db,"UPDATE purchase_batches SET status='sent' WHERE lab_id=? AND id=?",[$lab,$id]);
        purchaseMailEvent($db,$lab,$id,$batch['mail_attempt'],'manual',$user['id']);
    } elseif ($action==='supplier-invoice') {
        requireValue($batch['status']==='sent','Сначала отметьте отправку закупочного листа.',409);
        $date=optionalDate($data,'invoice_date','Дата счёта');
        requireValue($date!==null,'Укажите дату входящего счёта.');
        $invoiceAmount=money($data['invoice_amount']??null);
        $extra=recordInvoicePrices($db,$lab,$id,$data,$invoiceAmount);
        $inbox=$data['inbox_id']??'';
        requireValue(is_string($inbox)&&($inbox===''||!isset($data['attachment'])),'Выберите один источник PDF.');
        $source=text($data,'invoice_source','Источник счёта',240);
        if ($inbox!=='') {
            $incoming=confirmIncomingPurchaseInvoice($db,$user,$id,id($inbox));
            $source='Почта закупок · '.$incoming;
        }
        query($db,"UPDATE purchase_batches SET status='invoiced',invoice_number=?,invoice_date=?,invoice_amount=?,invoice_extra=?,invoice_source=?
            WHERE lab_id=? AND id=?",[text($data,'invoice_number','Номер входящего счёта',80,true),$date,$invoiceAmount,
                $extra,$source,$lab,$id]);
        if (isset($data['attachment'])) attachSupplierInvoice($db,$user,$id,$data['attachment']);
    } elseif ($action==='supplier-invoice-attachment') {
        requireValue($batch['invoice_date']!==null,'Сначала зарегистрируйте входящий счёт.',409);
        attachSupplierInvoice($db,$user,$id,$data['attachment']??null);
    } elseif ($action==='purchase-paid') {
        requireValue($batch['status']==='invoiced','Внесите входящий счёт до отметки оплаты.',409);
        $date=optionalDate($data,'paid_on','Дата оплаты');
        requireValue($date!==null,'Укажите дату оплаты.');
        query($db,"UPDATE purchase_batches SET status='paid',paid_on=?,payment_reference=? WHERE lab_id=? AND id=?",
            [$date,text($data,'payment_reference','Номер платежа',100,true),$lab,$id]);
        notify($db,$lab,'purchase_paid','purchase-paid:'.$id,'purchase',$id,'storekeepers');
    } elseif ($action==='purchase-check') {
        return checkPurchaseReceipt($db,$user,$batch,$data);
    } elseif ($action==='purchase-short-close') {
        return closePurchaseShortage($db,$user,$batch,$data);
    } elseif ($action==='purchase-cancel') {
        if (($data['return_to_drafts']??false)===true) {
            checkPurchaseAttempt($batch,$data);
            requireValue($batch['status']==='prepared'&&($data['mail_state']??null)===$batch['mail_state'],
                'Отправка уже обработана. Обновите лист.',409);
        }
        requireValue(in_array($batch['status'],['prepared','sent','invoiced'],true)&&$batch['mail_state']!=='sending',
            'После оплаты остаток закупки закрывается через приёмку и сверку.',409);
        query($db,"UPDATE purchase_mail SET state='failed',handled_at=now() WHERE lab_id=? AND batch_id=? AND state='queued'",[$lab,$id]);
        query($db,"UPDATE purchase_batches SET status='canceled' WHERE lab_id=? AND id=?",[$lab,$id]);
        purchaseMailEvent($db,$lab,$id,$batch['mail_attempt'],'canceled',$user['id']);
        foreach(purchaseLines($db,$lab,$id) as $line) {
            query($db,"UPDATE purchase_orders SET status='canceled' WHERE lab_id=? AND id=?",[$lab,$line['id']]);
            refreshPurchaseDraft($db,$lab,$line['material_id']);
        }
    }
    return ['id'=>$id];
}

function closePurchaseShortage(PDO $db,array $user,array $batch,array $data): array {
    owner($user);
    requireValue($batch['status']==='partial','Закрыть можно только закупку с зафиксированной недопоставкой.',409);
    $method=text($data,'method','Результат сверки',20,true);
    requireValue(in_array($method,['refund','credit','no_compensation'],true),'Выберите результат сверки.');
    $amount=money($data['amount']??'0');
    requireValue(($method==='no_compensation'?$amount===0:$amount>0)&&$amount<=purchaseCompensationLimit($db,$batch),
        'С учётом уже подтверждённых возвратов сумма компенсации не может превышать оплаченный счёт.');
    $settled=optionalDate($data,'settled_on','Дата сверки');
    $today=(new DateTimeImmutable('today',LabClock::zone()))->format('Y-m-d');
    requireValue($settled!==null&&$batch['paid_on']!==null&&$settled>=$batch['paid_on']&&$settled<=$today,
        'Укажите дату сверки не раньше оплаты и не позже сегодняшнего дня.');
    $reference=text($data,'reference','Основание сверки',150,true);
    $note=text($data,'note','Комментарий к сверке',500);
    $scope=[$user['lab_id'],$batch['id']];
    $materials=query($db,"UPDATE purchase_orders SET status='canceled'
        WHERE lab_id=? AND batch_id=? AND status='ordered' AND received<quantity RETURNING material_id",$scope)->fetchAll(PDO::FETCH_COLUMN);
    requireValue($materials!==[],'У закупки нет открытой недопоставки.',409);
    query($db,'INSERT INTO purchase_short_settlements(lab_id,batch_id,author_id,method,amount,settled_on,reference,note)
        VALUES (?,?,?,?,?,?,?,?)',[...$scope,$user['id'],$method,$amount,$settled,$reference,$note]);
    query($db,"UPDATE purchase_batches SET status='short_closed' WHERE lab_id=? AND id=?",$scope);
    foreach(array_unique($materials) as $material) refreshPurchaseDraft($db,$scope[0],$material);
    foreach(['purchasers','storekeepers'] as $audience)
        notify($db,$scope[0],'purchase_short_closed','purchase-short-closed:'.$scope[1],'purchase',$scope[1],$audience);
    return ['id'=>$scope[1]];
}

function recordInvoicePrices(PDO $db,string $lab,string $batch,array $data,int $invoiceAmount): int {
    // Older clients supplied only a total. That is not evidence of a per-line price.
    if (!array_key_exists('invoice_prices',$data)) {
        requireValue(!isset($data['invoice_extra']),'Для дополнительных расходов нужны цены по строкам.');
        foreach (purchaseLines($db,$lab,$batch) as $line)
            requireValue(empty($line['item']['price_pending']),'Укажите цены из счёта поставщика.');
        return 0;
    }
    $prices=$data['invoice_prices'];
    $items=purchaseLines($db,$lab,$batch);
    requireValue(is_array($prices)&&count($prices)===count($items),'Сверьте все позиции входящего счёта.');
    $total=$extra=money($data['invoice_extra']??'0');
    foreach ($items as $line) {
        $cost=money($prices[$line['id']]??null);
        requireValue(empty($line['item']['price_pending'])||$cost>0,'Укажите цену из счёта поставщика.');
        $total+=purchaseCost((int)$line['quantity'],$cost);
        query($db,'UPDATE purchase_orders SET invoice_unit_cost=? WHERE lab_id=? AND batch_id=? AND id=?',
            [$cost,$lab,$batch,$line['id']]);
    }
    requireValue($total===$invoiceAmount,'Сумма позиций и дополнительных расходов не совпадает с итогом счёта. Проверьте цены.');
    return $extra;
}

function invoiceNeedsReview(array $batch,array $items): bool {
    return $batch['invoice_amount']!==null&&($items[0]['invoice_unit_cost']??null)===null
        &&(int)$batch['invoice_amount']!==(int)$batch['amount'];
}

function registerWaybill(PDO $db,array $user,array $data,array $purchase,bool $batch): array {
    $lab=$user['lab_id'];
    if (!isset($data['waybill_number'])&&!isset($data['waybill_date'])&&!journalPilot($db,$user)) {
        // Old clients without numbered receipts keep the old flow until the lab opts in.
        $field=$batch?'batch_id':'purchase_id';
        if (!query($db,"SELECT 1 FROM purchase_waybills WHERE lab_id=? AND $field=? LIMIT 1",[$lab,$purchase['id']])->fetchColumn())
            return [null,''];
    }
    $raw=text($data,'waybill_number','Номер накладной',80,true);
    $number=preg_replace('/^№+/u','',preg_replace('/\s+/u','',$raw));
    requireValue($number!==''&&!preg_match('/\p{C}/u',$raw),'Проверьте номер накладной.');
    $date=optionalDate($data,'waybill_date','Дата накладной');
    requireValue($date!==null,'Укажите дату накладной.');
    $id=query($db,'INSERT INTO purchase_waybills(lab_id,author_id,supplier_id,batch_id,purchase_id,number,issued_on)
        VALUES (?,?,?,?,?,?,?) ON CONFLICT DO NOTHING RETURNING id',
        [$lab,$user['id'],$batch?$purchase['supplier_id']:null,$batch?$purchase['id']:null,
            $batch?null:$purchase['id'],$number,$date])->fetchColumn();
    requireValue((bool)$id,'Эта накладная уже принята. Проверьте историю приёмки. Остатки не изменились.',409);
    return [$id,' · Накладная № '.$number.' от '.date('d.m.Y',strtotime($date))];
}

function checkPurchaseReceipt(PDO $db,array $user,array $batch,array $data): array {
    requireValue(in_array($batch['status'],['paid','partial'],true),'Приёмка доступна после регистрации оплаты.',409);
    requireValue(($data['checked']??false)===true,'Подтвердите проверку фактических количеств.');
    $counts=$data['quantities']??null;
    requireValue(is_array($counts),'Укажите фактически принятые количества.');
    $lots=$data['lots']??[];
    requireValue(is_array($lots),'Проверьте данные партий.');
    $expected=$data['expected']??null;
    requireValue($expected===null||is_array($expected),'Проверьте остаток поставки.');
    $lab=$user['lab_id'];
    $items=purchaseLines($db,$lab,$batch['id']);
    [$waybill,$suffix]=registerWaybill($db,$user,$data,$batch,true);
    if ($items[0]['invoice_unit_cost']!==null) requireValue($waybill!==null,'Укажите накладную по поставке.');
    if ($waybill!==null) {
        $open=array_column(array_filter($items,static fn($line)=>$line['received']<$line['quantity']),'id');
        requireValue(!array_diff(array_keys($counts),$open)&&!array_diff($open,array_keys($counts))&&!array_diff(array_keys($lots),$open),
            'Состав поставки изменился. Обновите лист и сверьте оставшиеся позиции.',409);
    }
    $needReview=$waybill!==null&&invoiceNeedsReview($batch,$items);
    $accepted=[];
    $verified=[];
    $complete=true;
    foreach($items as $line) {
        $remaining=(int)$line['quantity']-(int)$line['received'];
        if ($remaining===0) continue;
        if ($expected!==null) requireValue(($expected[$line['id']]??null)===$remaining,
            'После открытия формы была другая приёмка. Обновите лист и сверьте остаток.',409);
        $actual=milliQuantity($counts[$line['id']]??null,true);
        requireValue($actual<=$remaining,'Фактическое количество превышает незакрытый остаток позиции.',409);
        $missing=$remaining-$actual;
        $complete=$complete&&$missing===0;
        $check=['id'=>$line['id'],'material_id'=>$line['material_id'],'name'=>$line['item']['name'],
            'unit'=>$line['item']['unit'],'expected'=>$remaining,'actual'=>$actual,'missing'=>$missing];
        $details=$lots[$line['id']]??[];
        requireValue(is_array($details),'Проверьте данные партии.');
        if ($actual===0) {
            requireValue(!array_key_exists('parts',$details),'Для разбивки на партии нужно указать принятое количество.');
            $verified[]=$check;
            continue;
        }
        $agreed=(int)($line['invoice_unit_cost']??$line['item']['unit_price']);
        $lot=purchaseLotDetails($details,$actual,$agreed,$batch['id'],$waybill!==null);
        $lot['waybill_id']=$waybill;
        foreach ($lot['parts']??[$lot] as $part) {
            if ($waybill!==null&&$part['unit_cost']!==$agreed) $needReview=true;
        }
        $accepted[count($verified)]=$lot;
        $check+=['agreed_cost'=>$agreed,'cost_source'=>$line['invoice_unit_cost']===null?'sheet':'invoice'];
        $verified[]=$check+(isset($lot['parts'])?['parts'=>$lot['parts'],'cost'=>array_sum(array_column($lot['parts'],'cost'))]:
            ['lot'=>$lot['label'],'expires_on'=>$lot['expires_on'],'unit_cost'=>$lot['unit_cost']]);
    }
    requireValue($verified!==[],'Все позиции уже приняты.',409);
    $reason='';
    if ($needReview) {
        requireValue($user['role']==='owner','Есть расхождение стоимости. Передайте накладную владельцу для сверки.',409);
        requireValue(($data['reviewed']??false)===true,'Подтвердите сверку расхождения и укажите основание.',409);
        $reason=text($data,'cost_review','Основание принятой цены',500,true);
    }
    foreach ($accepted as $index=>$lot) {
        $line=$verified[$index];
        query($db,'UPDATE purchase_orders SET received=received+?,status=? WHERE lab_id=? AND id=?',
            [$line['actual'],$line['missing']===0?'received':'ordered',$lab,$line['id']]);
        $verified[$index]['allocations']=stockMovement($db,$user,$line['material_id'],null,'purchase',$line['actual'],
            'Закупка № ' . $batch['number'] . ' · ' . $batch['supplier_name'] . $suffix,$lot);
    }
    if (!$complete&&$batch['expected_on']!==null)
        registerArrivalDate($db,$user,$batch,null,'Частичная приёмка. Уточните срок поставки остатка.');
    query($db,'UPDATE purchase_batches SET status=? WHERE lab_id=? AND id=?',[$complete?'received':'partial',$lab,$batch['id']]);
    $receipt=query($db,'INSERT INTO purchase_receipts(lab_id,batch_id,author_id,lines,note,waybill_id,cost_review)
        VALUES (?,?,?,?,?,?,?) RETURNING id',[$lab,$batch['id'],$user['id'],json_encode($verified,JSON_THROW_ON_ERROR),
            text($data,'note','Комментарий к приёмке',500),$waybill,$reason])->fetchColumn();
    if (!$complete) {
        notify($db,$lab,'purchase_short','purchase-receipt:'.$receipt,'purchase',$batch['id']);
        notify($db,$lab,'purchase_short','purchase-receipt:'.$receipt,'purchase',$batch['id'],'purchasers');
    }
    return ['id'=>$batch['id'],'receipt'=>$receipt];
}
