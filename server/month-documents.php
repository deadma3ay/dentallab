<?php
declare(strict_types=1);
const MONTHLY_PDF_STEP=10;

// An act belongs to a physical handoff. The invoice belongs to the accrual
// month and may predate delivery or include several handoffs.
function monthlyDocumentOrders(PDO $db,array $scope,string $first,?string $doctor): array {
    return query($db,"WITH p AS (SELECT ?::uuid AS lab,?::uuid AS clinic,?::date AS first,?::uuid AS doctor),
        candidates AS (
            SELECT o.lab_id,o.id,o.number,o.doctor,o.doctor_id,o.title,o.total,o.handover_mode,o.clinic_id,
                o.status,o.accrual_basis,p.first,p.first+interval '1 month' AS next
            FROM orders o CROSS JOIN p
            WHERE o.lab_id=p.lab AND o.clinic_id=p.clinic AND o.handover_mode IS NOT NULL AND NOT o.warranty
                AND (p.doctor IS NULL OR o.doctor_id=p.doctor)
        )
        SELECT o.*,c.amount,c.qty,c.first_charge,c.last_charge,c.in_month,h.handoffs,
            d.id AS invoice_id,d.number AS invoice_number,COALESCE(adj.delta,0) AS correction,
            d.revision AS invoice_revision,b.amount AS covered_amount,
            EXISTS(SELECT 1 FROM invoice_corrections ic WHERE ic.lab_id=o.lab_id AND ic.invoice_id=d.id) AS corrected,
            det.id AS detail_id,det.number AS detail_number
        FROM candidates o
        LEFT JOIN LATERAL (
            SELECT sum(e.amount) AS amount,count(*) AS qty,min(e.charged_on) AS first_charge,max(e.charged_on) AS last_charge,
                bool_or(e.charged_on>=o.first AND e.charged_on<o.next) AS in_month
            FROM dental_charge_events e WHERE e.lab_id=o.lab_id AND e.order_id=o.id
        ) c ON true
        LEFT JOIN LATERAL (
            SELECT jsonb_agg(jsonb_build_object('id',r.id,'day',r.handed_on,'act_id',a.id,'act_number',a.number)
                ORDER BY r.handed_on,r.created_at,r.id) AS handoffs FROM order_handoffs r
            LEFT JOIN dental_current_documents a ON a.lab_id=r.lab_id AND a.order_id=r.order_id AND a.kind='act' AND a.handoff_id=r.id
            WHERE r.lab_id=o.lab_id AND r.order_id=o.id AND r.handed_on>=o.first AND r.handed_on<o.next
        ) h ON true
        LEFT JOIN dental_current_coverage b ON b.lab_id=o.lab_id AND b.order_id=o.id
        LEFT JOIN dental_current_documents d ON d.lab_id=o.lab_id AND d.order_id=COALESCE(b.anchor_order_id,o.id) AND d.kind='invoice'
        LEFT JOIN dental_current_documents det ON det.lab_id=o.lab_id AND det.order_id=o.id AND det.kind='detail'
        LEFT JOIN dental_released_adjustments adj ON adj.lab_id=o.lab_id AND adj.order_id=o.id
        WHERE c.in_month OR h.handoffs IS NOT NULL ORDER BY c.last_charge NULLS LAST,o.number",[...$scope,$first,$doctor])->fetchAll();
}

// A single order must follow the same inclusion rule as the whole statement.
// The last charge determines its month, even across several partial handoffs.
function orderInvoiceMonth(array $order): ?string {
    if (!$order['last_charged_on']||$order['billing_mode']!=='monthly') return null;
    $period=substr($order['last_charged_on'],0,7);
    $charge=['in_month'=>true,'last_charge'=>$order['last_charged_on'],'amount'=>$order['charged']];
    return monthlyInvoiceState($charge+$order,$period)==='included'?$period:null;
}

function monthlyInvoiceState(array $row,string $period): string {
    if ($row['invoice_id']) return 'issued';
    if (!$row['total']) return 'free';
    if (!$row['in_month']) return 'other_period';
    if (substr($row['last_charge'],0,7)!==$period) return 'later';
    if ((int)$row['amount']!==(int)$row['total']||
        !(in_array($row['status'],['delivered','closed'],true)||
          ($row['accrual_basis']==='ready'&&in_array($row['status'],['ready','transferred'],true)))) return 'partial';
    return 'included';
}

// The issue manifest is immutable. A corrected address can be downloaded
// separately, but only for the exact document revisions the user reviewed.
function monthlySetFiles(PDO $db,array $scope): array {
    $files=query($db,"SELECT f.document_id AS id,d.kind,d.number,f.revision,d.total,d.revision AS latest_revision,
        f.source_invoice_id,src.number AS source_invoice_number,
        CASE WHEN d.cancelled_at IS NOT NULL OR src.cancelled_at IS NOT NULL THEN 'cancelled'
             WHEN EXISTS(SELECT 1 FROM invoice_corrections c WHERE c.lab_id=d.lab_id
                 AND c.invoice_id=COALESCE(f.source_invoice_id,d.id)) THEN 'corrected'
             WHEN d.revision=f.revision THEN 'current' ELSE 'revised' END AS state
        FROM monthly_document_files f JOIN documents d ON d.lab_id=f.lab_id AND d.id=f.document_id
        LEFT JOIN documents src ON src.lab_id=f.lab_id AND src.id=f.source_invoice_id
        WHERE f.lab_id=? AND f.set_id=? ORDER BY f.position",$scope)->fetchAll();
    foreach ($files as &$file) $file['current']=$file['state']==='current';
    return $files;
}

function updatedMonthlyZip(array $scope,array $files): ?string {
    $states=array_column($files,'state');
    if (!in_array('revised',$states,true)||array_diff($states,['current','revised'])) return null;
    return documentVersion([$scope,array_map(static fn($f)=>[$f['id'],$f['latest_revision']],$files)],0);
}

// A breakdown belongs to one order, even when several doctors' work shares
// an invoice. Read only the client tariff and the operations on charged items.
function monthlyBreakdowns(PDO $db,string $lab,array $invoice,array $needed): array {
    $source=$invoice['snapshot'];
    $orders=array_filter($source['orders'],static fn($order)=>isset($needed[$order['id']]));
    if (!$orders) return [];
    $lines=$operations=$details=[];
    foreach ($source['items'] as $item) {
        $number=$item['order_number'];
        unset($item['order_number'],$item['item_id'],$item['handoff_id'],$item['amount']);
        $lines[$number][]=$item;
    }
    $ids='{'.implode(',',array_column($orders,'id')).'}';
    $jobs=query($db,"SELECT op.order_id,concat_ws(' · ',op.name,
            CASE WHEN i.teeth ~ '^[1-4][1-8]( [1-4][1-8])*$' THEN i.teeth END) AS name,
            op.minutes,op.rate,op.included,op.billing_unit,op.billing_quantity,op.billing_amount
        FROM operations op LEFT JOIN production_tasks t
            ON t.lab_id=op.lab_id AND t.order_id=op.order_id AND t.id=op.production_task_id
        LEFT JOIN order_items i ON i.lab_id=t.lab_id AND i.order_id=t.order_id AND i.id=t.item_id
        WHERE op.lab_id=? AND op.order_id=ANY(?::uuid[]) AND i.canceled_at IS NULL
        ORDER BY op.order_id,op.id",[$lab,$ids]);
    while ($job=$jobs->fetch()) {
        $id=$job['order_id'];
        unset($job['order_id']);
        $operations[$id][]=$job;
    }
    foreach ($orders as $order) {
        $id=$order['id'];
        $number=$order['number'];
        $items=$lines[$number]??[];
        $work=$operations[$id]??[];
        $amount=array_sum(array_map(static fn($i)=>$i['quantity']*$i['unit_price']+$i['price_adjustment'],$items))
            +array_sum(array_map('operationAmount',$work))+(int)$order['prior_correction'];
        requireValue($items&&$amount===(int)$order['total'],
            'Проверьте начисления и тарифы операций в наряде № '.$number.'. Итог детализации отличается от счёта.',409);
        $snapshot=['order_breakdown'=>true,'order_number'=>$number,'title'=>$order['title'],'doctor'=>$order['doctor'],
            'seller'=>$source['seller'],'client'=>$source['client'],'items'=>$items,'operations'=>$work,
            'accrual_basis'=>$order['accrual_basis'],'accrual_revision'=>$order['accrual_revision'],
            'charge_label'=>$source['charge_label'],'prior_correction'=>(int)$order['prior_correction']];
        $details[]=['kind'=>'detail','order_id'=>$id,'snapshot'=>$snapshot,'total'=>$amount];
    }
    return $details;
}

// A supplement contains only the missing breakdowns. Never rebuild a billed
// order from the current catalogue or copy another doctor's lines or payments.
function issuedBreakdowns(PDO $db,string $lab,string $period,array $selected): array {
    if (!$selected) return [];
    $byInvoice=$papers=[];
    foreach ($selected as $id=>$row) $byInvoice[$row['invoice_id']][$id]=$row;
    $invoices=query($db,"SELECT id,order_id,snapshot,total,revision FROM dental_current_documents
        WHERE lab_id=? AND kind='invoice' AND id=ANY(?::uuid[])",[$lab,'{'.implode(',',array_keys($byInvoice)).'}']);
    $stale='Счёт изменился. Обновите подборку и проверьте детализации.';
    while ($doc=$invoices->fetch()) {
        $source=json_decode($doc['snapshot'],true,16,JSON_THROW_ON_ERROR);
        $wanted=$byInvoice[$doc['id']];
        if (!empty($source['by_handoff'])) {
            requireValue($source['period']===$period,$stale,409);
            $drafts=monthlyBreakdowns($db,$lab,['snapshot'=>$source],$wanted);
        } else {
            $id=$doc['order_id'];
            requireValue(!isset($source['orders'])&&count($wanted)===1&&isset($wanted[$id])
                &&$wanted[$id]['covered_amount']===null,$stale,409);
            $snapshot=array_intersect_key($source,array_flip(['order_number','title','doctor','seller','client',
                'items','operations','accrual_basis','accrual_revision','charge_label','prior_correction']));
            $snapshot['order_breakdown']=true;
            $amount=array_sum(array_map(static fn($i)=>$i['quantity']*$i['unit_price']+($i['price_adjustment']??0),$snapshot['items']))
                +array_sum(array_map('operationAmount',$snapshot['operations']))+(int)($snapshot['prior_correction']??0);
            requireValue($amount===(int)$doc['total'],$stale,409);
            $drafts=[['kind'=>'detail','order_id'=>$id,'snapshot'=>$snapshot,'total'=>$amount]];
        }
        foreach ($drafts as $paper) {
            $id=$paper['order_id'];
            $order=$wanted[$id];
            requireValue((int)$doc['revision']===(int)$order['invoice_revision']
                &&(int)$paper['snapshot']['order_number']===(int)$order['number']
                &&$paper['total']===(int)($order['covered_amount']??$doc['total']),$stale,409);
            $papers[$id]=$paper+['source_invoice_id'=>$doc['id'],'source_revision'=>$doc['revision']];
        }
    }
    requireValue(!array_diff_key($selected,$papers),$stale,409);
    return array_map(static fn($id)=>$papers[$id],array_keys($selected));
}

function monthlyDocumentPreview(PDO $db,array $user,array $params,bool $history=true): array {
    requireValue(journalEnabled($db,$user),'Подготовка доступна сотрудникам журнала.',403);
    $scope=clinicScope($db,$user,$params['clinic']??null);
    [$lab,$clinic]=$scope;
    $period=text($params,'period','Период',7,true);
    requireValue(preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])$/D',$period)===1,'Выберите месяц начисления.');
    $first=$period.'-01';
    $doctor=($params['doctor']??'all')==='all'?null:id($params['doctor']);
    if ($doctor) requireValue((bool)query($db,'SELECT 1 FROM clinic_doctors WHERE lab_id=? AND clinic_id=? AND id=?',
        [...$scope,$doctor])->fetchColumn(),'Врач этой клиники не найден.',404);
    $useCredit=($params['use_credit']??'0')==='1';
    requireValue(!$useCredit||($user['role']==='owner'&&!$doctor),'Аванс клиники доступен владельцу при подборе по всем врачам.',403);
    $supplement=($params['details_only']??'0')==='1';
    $withActs=($params['with_acts']??($supplement?'0':'1'))==='1';
    $orders=monthlyDocumentOrders($db,$scope,$first,$doctor);
    $withDetails=($params['with_details']??'0')==='1';
    requireValue(!$supplement||(!$useCredit&&!$withActs&&!$withDetails&&empty($params['pay_due_on'])),
        'В отдельную подборку детализаций нельзя добавить счета, акты или зачёт аванса.');
    $exclude=$params['exclude']??[];
    requireValue(is_array($exclude)&&array_is_list($exclude),'Проверьте список исключённых нарядов.');
    $excluded=array_fill_keys(array_map('id',$exclude),true);
    requireValue(count($excluded)===count($exclude),'Наряд исключён дважды.');
    requireValue(!array_diff_key($excluded,array_column($orders,null,'id')),
        'Состав месяца изменился. Верните все наряды и проверьте подборку заново.',409);
    $rows=$receipts=$acts=$groups=$reserved=$papers=$needed=$details=$selected=[];
    $pending=0;
    $sum=$paid=$advance=$balance=0;
    $hasCredit=false;
    foreach ($orders as $order) {
        $state=monthlyInvoiceState($order,$period);
        $missing=$state==='issued'&&!$order['detail_id']&&substr($order['last_charge']??'',0,7)===$period;
        if ($missing&&!$order['corrected']) $pending++;
        if ($supplement&&(!$missing||$order['corrected'])) continue;
        $handoffs=json_decode($order['handoffs']??'[]',true,6,JSON_THROW_ON_ERROR);
        $skip=isset($excluded[$order['id']]);
        $rows[]=['excluded'=>$skip,'detail_id'=>$order['detail_id'],'detail_number'=>$order['detail_number'],
            'detail_blocked'=>$missing&&$order['corrected'],
            'id'=>$order['id'],'number'=>$order['number'],'doctor'=>$order['doctor'],'state'=>$state,
            'invoice_id'=>$order['invoice_id'],'invoice_number'=>$order['invoice_number'],'handoffs'=>$handoffs,
            'first_charge'=>$order['first_charge'],'last_charge'=>$order['last_charge'],
            'amount'=>(int)$order['amount']+(int)$order['correction'],'basis'=>$order['accrual_basis']];
        if ($skip) continue;
        if ($supplement) {
            $selected[$order['id']]=$order;
            continue;
        }
        if ($withActs) foreach ($handoffs as $h) if (!$h['act_id']) {
            $receipts[]=['order_id'=>$order['id'],'id'=>$h['id']];
        }
        if ($state!=='included') continue;
        if ($withDetails&&!$order['detail_id']) $needed[$order['id']]=true;
        $basis=$order['accrual_basis'];
        $n=count($groups[$basis]??[])-1;
        if ($n<0||count($groups[$basis][$n]['ids'])>=50||$groups[$basis][$n]['qty']+$order['qty']>500||
            $groups[$basis][$n]['amount']+$order['total']+$order['correction']>10000000000) {
            $groups[$basis][++$n]=['ids'=>[],'qty'=>0,'amount'=>0];
        }
        $groups[$basis][$n]['ids'][]=$order['id'];
        $groups[$basis][$n]['qty']+=$order['qty'];
        $groups[$basis][$n]['amount']+=$order['total']+$order['correction'];
    }
    foreach (handoffDrafts($db,$lab,$clinic,$receipts) as $act)
        $acts[]=['kind'=>'act','order_id'=>$act['order_id']]+$act['draft'];
    foreach ($groups as $chunks) foreach ($chunks as $chunk) {
        $invoice=handoffInvoiceDraft($db,$user,$clinic,$period,$chunk['ids'],$useCredit,$reserved);
        if (!$doctor&&$invoice['offered']) $hasCredit=true;
        foreach ($invoice['apply'] as $entry) $reserved[$entry['id']]=($reserved[$entry['id']]??0)+$entry['amount'];
        $before=$invoice['snapshot']['paid_before_issue'];
        $sum+=$invoice['total'];
        $paid+=$before;
        $balance+=max(0,$invoice['total']-$before);
        $advance+=$invoice['snapshot']['advance_at_issue'];
        unset($invoice['offered']);
        if ($withDetails) array_push($details,...monthlyBreakdowns($db,$lab,$invoice,$needed));
        $papers[]=['kind'=>'invoice']+$invoice;
    }
    if ($supplement) $details=issuedBreakdowns($db,$lab,$period,$selected);
    $result=['rows'=>$rows,'papers'=>[...$papers,...$acts,...$details],
        'details_only'=>$supplement,'pending_details'=>$pending,
        'invoices'=>count($papers),'acts'=>count($acts),'details'=>count($details),
        'total'=>$sum,'paid'=>$paid-$advance,'advance'=>$advance,'balance'=>$balance,'has_credit'=>$hasCredit,
        'step'=>MONTHLY_PDF_STEP];
    $result['preview_hash']=documentVersion([$scope,$doctor,$period,$useCredit,$withActs,$withDetails,$result],$sum);
    if ($papers) $result+=invoiceBankNotice($user,$papers[0]['snapshot']['seller']);
    if ($history) {
        $sets=query($db,"SELECT id,created_at FROM monthly_document_sets
            WHERE lab_id=? AND clinic_id=? AND period=? AND (?::uuid IS NULL OR doctor_id=?)
            ORDER BY created_at DESC,id",[...$scope,$first,$doctor,$doctor])->fetchAll();
        foreach ($sets as &$set) {
            $key=[$lab,$set['id']];
            $set['files']=monthlySetFiles($db,$key);
            $set['updated_zip']=updatedMonthlyZip($key,$set['files']);
        }
        $result['sets']=$sets;
    }
    return $result;
}

function monthlySourceHash(string $html,string $filename): string {
    return hash('sha256',$filename."\0".$html);
}

function takePreparedPdf(PDO $db,string $lab,string $html,string $filename): string {
    $file=query($db,"DELETE FROM monthly_pdf_cache WHERE lab_id=? AND source_hash=?
        AND created_at>=now()-interval '2 hours' RETURNING sha256,encode(contents,'base64') AS body",
        [$lab,monthlySourceHash($html,$filename)])->fetch();
    $bytes=$file?base64_decode($file['body'],true):false;
    requireValue($bytes&&hash_equals($file['sha256'],hash('sha256',$bytes)),
        'Файлы устарели. Подготовьте комплект заново.',409);
    return $bytes;
}

function checkedMonthlyPreview(PDO $db,array $user,array $data): array {
    $preview=monthlyDocumentPreview($db,$user,$data,false);
    requireValue($preview['papers']&&hash_equals($preview['preview_hash'],text($data,'preview_hash','Версия',64,true)),
        'Состав, оплаты или реквизиты изменились. Обновите подборку перед выпуском.',409);
    foreach ($preview['papers'] as $paper)
        if ($paper['kind']==='invoice') requireInvoiceBank($paper['snapshot']['seller']);
    return $preview;
}

// Each document kind has its own numbering. Bind the prepared files to
// this exact selection, issue day, due date and the next available numbers.
function monthlySequence(PDO $db,string $lab,array $preview,array $data): array {
    $numbers=query($db,"SELECT COALESCE(max(number) FILTER (WHERE kind='invoice'),0) AS invoice,
        COALESCE(max(number) FILTER (WHERE kind='act'),0) AS act,
        COALESCE(max(number) FILTER (WHERE kind='detail'),0) AS detail FROM documents WHERE lab_id=?",[$lab])->fetch();
    $date=journalToday();
    $due=optionalDate($data,'pay_due_on','Оплатить до');
    $version=documentVersion([$preview['preview_hash'],$date,$due,$numbers],count($preview['papers']));
    return [$numbers,$date,$due,$version];
}

// Generate a short slice outside the lab write lock. These speculative numbers
// are never published. The final transaction validates the actual rendered HTML.
function prepareMonthlyPdfs(PDO $db,array $user,array $data): array {
    requireSubscriptionWrite($db,$user,'journal-month-prepare',$data);
    $preview=checkedMonthlyPreview($db,$user,$data);
    $offset=$data['offset']??null;
    $count=count($preview['papers']);
    requireValue(is_int($offset)&&$offset>=0&&$offset<$count&&$offset%MONTHLY_PDF_STEP===0,'Проверьте этап подготовки.');
    $lab=$user['lab_id'];
    [$numbers,$date,$due,$version]=monthlySequence($db,$lab,$preview,$data);
    if ($offset) requireValue(($data['preparation']??null)===$version,'Изменилась нумерация. Повторите подготовку.',409);
    else query($db,"DELETE FROM monthly_pdf_cache WHERE lab_id=? AND created_at<now()-interval '2 hours'",[$lab]);
    require_once __DIR__.'/statement.php';
    $end=min($count,$offset+MONTHLY_PDF_STEP);
    for ($i=0;$i<$offset;$i++) $numbers[$preview['papers'][$i]['kind']]++;
    for ($i=$offset;$i<$end;$i++) {
        $paper=$preview['papers'][$i];
        $kind=$paper['kind'];
        $number=++$numbers[$kind];
        [$html,$filename]=documentPdfSource($paper+['number'=>$number,'revision'=>1,
            'created_at'=>(new DateTimeImmutable($date.' 12:00',LabClock::zone()))->format(DATE_ATOM),
            'issued_on'=>$date,'pay_due_on'=>$kind==='invoice'?$due:null]);
        $key=monthlySourceHash($html,$filename);
        if (query($db,"SELECT 1 FROM monthly_pdf_cache WHERE lab_id=? AND source_hash=?
            AND created_at>=now()-interval '1 hour'",[$lab,$key])->fetchColumn()) continue;
        $bytes=renderDentalPdf($html);
        requireValue(str_starts_with($bytes,'%PDF-'),'Не удалось подготовить документ.',500);
        query($db,"INSERT INTO monthly_pdf_cache(lab_id,source_hash,sha256,contents)
            VALUES (?,?,?,decode(?,'base64')) ON CONFLICT(lab_id,source_hash) DO UPDATE SET
            contents=excluded.contents,sha256=excluded.sha256,created_at=now()",
            [$lab,$key,hash('sha256',$bytes),base64_encode($bytes)]);
    }
    return ['offset'=>$end,'count'=>$count,'preparation'=>$version];
}

// writeWorkspace holds the lab lock and keeps the entire issue, PDFs, notices
// and credit movements in the same transaction. No client-supplied document IDs.
function issueMonthlySet(PDO $db,array $user,array $data): array {
    $preview=checkedMonthlyPreview($db,$user,$data);
    $prepared=count($preview['papers'])>MONTHLY_PDF_STEP||isset($data['preparation']);
    $lab=$user['lab_id'];
    if ($prepared) {
        [,,,$version]=monthlySequence($db,$lab,$preview,$data);
        requireValue(($data['preparation']??null)===$version,
            'Изменились номера или даты документов. Повторите подготовку.',409);
    }
    $set=query($db,'INSERT INTO monthly_document_sets(lab_id,clinic_id,period,doctor_id,author_id,preview_hash)
        VALUES (?,?,?,?,?,?) RETURNING id',[$lab,$data['clinic'],$data['period'].'-01',
        ($data['doctor']??'all')==='all'?null:$data['doctor'],$user['id'],$preview['preview_hash']])->fetchColumn();
    foreach ($preview['papers'] as $index=>$paper) {
        if ($paper['kind']==='invoice') {
            $result=issuePeriodDocuments($db,$user,['preview_hash'=>$paper['preview_hash'],
                'mode'=>'handoff','period'=>$data['period'],'clinic'=>$data['clinic'],
                'orders'=>implode(',',array_column($paper['snapshot']['orders'],'id')),'use_credit'=>$data['use_credit']??'0',
                'pay_due_on'=>$data['pay_due_on']??null],$prepared);
        } else {
            // These exact drafts were rebuilt inside the locked transaction.
            $result=['id'=>insertIssuedDocument($db,$lab,$paper['order_id'],$paper['kind'],$paper['snapshot'],
                $paper['total'],null,$paper['handoff_id']??null,$prepared)];
        }
        $attached=query($db,'INSERT INTO monthly_document_files(lab_id,set_id,position,document_id,revision,source_invoice_id)
            SELECT lab_id,?,?,id,revision,? FROM dental_current_documents WHERE lab_id=? AND id=? RETURNING document_id',
            [$set,$index+1,$paper['source_invoice_id']??null,$lab,$result['id']])->fetchColumn();
        requireValue((bool)$attached,'Документ недоступен. Обновите подборку.',409);
    }
    return ['id'=>$set,'files'=>monthlySetFiles($db,[$lab,$set])];
}

function downloadMonthlySet(PDO $db,array $user,array $params): never {
    requireValue(journalEnabled($db,$user),'Комплект доступен сотрудникам журнала.',403);
    $scope=[$user['lab_id'],id($params['id']??null)];
    $files=monthlySetFiles($db,$scope);
    requireValue($files!==[],'Комплект не найден.',404);
    $stale='Комплект изменился. Обновите список и проверьте документы перед скачиванием.';
    $updated=array_key_exists('edition',$params);
    if ($updated) {
        $edition=updatedMonthlyZip($scope,$files);
        requireValue($edition!==null&&is_string($params['edition'])&&hash_equals($edition,$params['edition']),$stale,409);
    } else requireValue(!in_array(false,array_column($files,'current'),true),$stale,409);
    $path=tempnam(sys_get_temp_dir(),'dental-set-');
    if ($path===false) throw new RuntimeException('Cannot prepare document set');
    register_shutdown_function(static function() use ($path) { if (is_file($path)) unlink($path); });
    $zip=new ZipArchive();
    if ($zip->open($path,ZipArchive::OVERWRITE)!==true) throw new RuntimeException('Cannot open document set');
    foreach ($files as $item) {
        $revision=$updated?$item['latest_revision']:$item['revision'];
        $file=query($db,"SELECT sha256,encode(contents,'base64') AS body FROM document_pdf_files
            WHERE lab_id=? AND document_id=? AND revision=?",[$scope[0],$item['id'],$revision])->fetch();
        $bytes=$file?base64_decode($file['body'],true):false;
        $name=$item['kind'].'-'.$item['number'].'-v'.$revision.'.pdf';
        if (!$bytes||!hash_equals($file['sha256'],hash('sha256',$bytes))||!$zip->addFromString($name,$bytes))
            throw new RequestError('Не удалось проверить сохранённый PDF.',500);
    }
    if (!$zip->close()) throw new RequestError('Не удалось подготовить архив.',500);
    // Detect a cancellation, correction or edit while a large ZIP was built.
    requireValue($files===monthlySetFiles($db,$scope),$stale,409);
    $suffix=$updated?'-'.substr($edition,0,8):'';
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="dental-'.substr($scope[1],0,8).$suffix.'.zip"');
    header('Content-Length: '.filesize($path));
    readfile($path);
    exit;
}
