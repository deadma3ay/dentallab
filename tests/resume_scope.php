<?php
declare(strict_types=1);
// No customer data. Every fixture and side effect is rolled back.
if (PHP_SAPI!=='cli') exit(1);
foreach (['core','operation-billing','workspace','journal','fittings','samples','logistics','stock','stock-lots',
    'catalog','procurement','production','production-pause','order-costs','profitability','branches','doctors',
    'pricing','notifications','statement','trial-import','cad','support','parties','work-order','billing','receipt-allocation',
    'clinic-advances','position-delivery','production-reserve','stock-audit','document-edit','invoice-corrections',
    'warranty','journal-draft','invoice-cancellation','payment-transfers','reconciliation'] as $name) require_once 'server/'.$name.'.php';

function checked(bool $ok,string $why): void {
    if (!$ok) throw new RuntimeException($why);
}
function blocked(callable $fn,int $status): void {
    try { $fn(); } catch (RequestError $e) { checked($e->getCode()===$status,$e->getMessage()); return; }
    throw new RuntimeException('Request accepted');
}
$db=db();
$db->beginTransaction();
try {
    $lab=query($db,"INSERT INTO labs(name,journal_enabled) VALUES ('Тест переноса',true) RETURNING id")->fetchColumn();
    $newUser=fn($role)=>query($db,"INSERT INTO users(lab_id,name,email,password_hash,role)
        VALUES (?,'QA',gen_random_uuid()::text||'@example.test','!',?) RETURNING id",[$lab,$role])->fetchColumn();
    $owner=['lab_id'=>$lab,'id'=>$newUser('owner'),'role'=>'owner','clinic_id'=>null];
    $tech=$newUser('technician');
    $clinic=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'Клиника') RETURNING id",[$lab])->fetchColumn();
    $doctor=query($db,"INSERT INTO clinic_doctors(lab_id,clinic_id,name) VALUES (?,?,'Врач') RETURNING id",[$lab,$clinic])->fetchColumn();
    $makeCatalog=function(string $sku,string $name) use($db,$owner,$lab) {
        $route=normalizeProductionSteps($db,$owner,[['name'=>$name,'minutes'=>12]]);
        return query($db,"INSERT INTO catalog_items(lab_id,name,sku,unit,price,production_template)
            VALUES (?,?,?,'шт.',90000,?) RETURNING id",[$lab,$name,$sku,json_encode($route)])->fetchColumn();
    };
    $bridge=$makeCatalog('BR','Мост');
    $crown=$makeCatalog('ZR','Коронка');
    $run=fn($name,$input)=>trialAction($db,$owner,'trial-'.$name,$input);
    $file=fopen('php://temp','w+');
    $map=TRIAL_COLUMNS+TRIAL_EXTRA;
    $fields=array_keys($map);
    foreach (trialCsv(trialTemplate('csv',true)) as $row) {
        if ($row[1]==='O-02') {
            $row[array_search('quantity',$fields,true)]='2';
            $row[array_search('price',$fields,true)]='9200';
        }
        fputcsv($file,$row,';','"','');
        if (in_array($row[1],['I-02','T-04','F-02'],true)) {
            $changes=match ($row[1]) {
                'I-02'=>['key'=>'I-03','name'=>'Коронка','price'=>'800','code'=>'ZR'],
                'T-04'=>['key'=>'T-06','item_key'=>'I-03','name'=>'Обработка','code'=>'ZR-FIN'],
                'F-02'=>['key'=>'F-01','closed'=>'2025-04-12','due'=>'2025-04-12','name'=>'Первая примерка'],
            };
            foreach ($changes as $k=>$v) $row[array_search($k,$fields,true)]=$v;
            ksort($row);
            fputcsv($file,$row,';','"','');
        }
    }
    rewind($file);
    $input=['file'=>base64_encode(stream_get_contents($file)),'format'=>'csv','source'=>'ztl12','organization'=>'QA',
        'as_of'=>'2025-04-30','mapping'=>$map,'links'=>['clinic:K-01'=>$clinic]];
    fclose($file);
    $load=function($input) use($run) {
        $plan=$run('preview',$input);
        foreach ($plan['rows'] as $entry) checked($entry['decision']!=='review',$entry['line'].' '.$entry['reason']);
        return $run('confirm',$input+['version'=>$plan['version']])['number'];
    };
    $today=journalToday();
    $day=fn($n)=>date('Y-m-d',strtotime($today.' +'.$n.' days'));
    $step=['technician_id'=>$tech,'due_on'=>$day(1)];
    $cmd=['batch'=>$load($input),'key'=>'O-02','clinic'=>$clinic,'doctor_id'=>$doctor,'due_on'=>$day(5),
        'handover_mode'=>'self','reason'=>'Учебный пример','works'=>[
            ['key'=>'I-02','catalog_id'=>$bridge,'kind'=>'bridge','teeth'=>['14','15','16'],'shade'=>'A2',
             'source'=>'digital','steps'=>[['key'=>'T-04']+$step]],
            ['key'=>'I-03','catalog_id'=>$crown,'kind'=>'single','teeth'=>['11'],'shade'=>'A2',
             'source'=>'physical','steps'=>[['key'=>'T-06']+$step]],
        ],'visits'=>[['key'=>'F-02','operation'=>'T-04','mode'=>'self','contact'=>'Стойка','address'=>'Тестовая 1',
            'visit_date'=>$day(2),'window_from'=>'10:00','window_to'=>'11:00']]];
    // Archive zeros must be confirmed for each item. Test both formats and both financial policies.
    $db->exec('SAVEPOINT before_free');
    foreach (['csv','xlsx'] as $format) {
        $allFree=$format==='xlsx';
        $run('rollback',['number'=>$cmd['batch']]);
        $records=[];
        $idx=array_search('price',$fields,true);
        foreach (trialCsv(base64_decode($input['file'])) as $r) {
            if (in_array($r[1],['F-01','F-02'],true)) continue;
            if ($r[1]==='I-03') $r[$idx]='0';
            if (in_array($r[1],['O-02','I-02'],true)) $r[$idx]=$allFree?'0':'8400';
            $records[]=$r;
        }
        $fileFor=fn($rows)=>['format'=>$format,'file'=>base64_encode(trialTableFile($format,$rows))]+$input;
        $empty=$records;
        $empty[array_search('I-03',array_column($records,1),true)][$idx]='';
        checked(!$run('preview',$fileFor($empty))['can_save'],'Blank item price silently treated as a zero');
        $spec=['batch'=>$load($fileFor($records)),'visits'=>[]]+$cmd;
        $spec['works'][1]['source']='digital';
        $spec['works'][1]['price']='800';
        blocked(fn()=>$run('resume-preview',$spec),422);
        $spec['works'][1]['no_charge_reason']='  ';
        blocked(fn()=>$run('resume-preview',$spec),422);
        $spec['works'][1]['no_charge_reason']='Бесплатный образец';
        if ($allFree) {
            blocked(fn()=>$run('resume-preview',$spec),422);
            $spec['works'][0]['no_charge_reason']='Выставочный мост';
        } else {
            $bad=$spec;
            $bad['works'][0]['no_charge_reason']='Снимаем ненулевую цену';
            blocked(fn()=>$run('resume-preview',$bad),422);
            changeAccrualRule($db,$owner,['clinic'=>$clinic,'revision'=>0,'confirmed'=>true,'basis'=>'ready']);
        }
        $preview=$run('resume-preview',$spec);
        $expected=$allFree?0:840000;
        checked($preview['total']===$expected&&$preview['current']===180000&&$preview['summary'][1]['price']===0&&
            $preview['summary'][1]['no_charge_reason']==='Бесплатный образец','Archive and current prices mixed up');
        $ok=$spec+['verified'=>true,'version'=>$preview['version']];
        $bad=$ok;
        $bad['works'][1]['no_charge_reason']='Другое решение';
        blocked(fn()=>$run('resume-confirm',$bad),409);
        blocked(fn()=>trialAction($db,['role'=>'administrator']+$owner,'trial-resume-confirm',$ok),403);
        query($db,'UPDATE catalog_items SET price=0 WHERE id=?',[$bridge]);
        blocked(fn()=>$run('resume-confirm',$ok),409);
        $again=$run('resume-preview',$spec);
        checked($again['current']===null&&$again['total']===$expected,'Missing current price must not replace the original');
        $ok['version']=$again['version'];
        $created=$run('resume-confirm',$ok);
        blocked(fn()=>$run('resume-confirm',$ok),409);
        $id=$created['id'];
        $scope=[$lab,$id];
        $free=query($db,"SELECT i.teeth,i.no_charge,i.unit_price,p.reason,p.author_id,i.price_snapshot->>'current_price' AS tariff
            FROM order_items i LEFT JOIN order_price_events p ON p.lab_id=i.lab_id AND p.order_id=i.order_id AND p.item_id=i.id
            WHERE i.lab_id=? AND i.order_id=? ORDER BY i.id",$scope)->fetchAll();
        checked(count($free)===2&&$free[0]['no_charge']===$allFree&&$free[0]['unit_price']===$expected&&$free[1]['no_charge']
            &&$free[1]['unit_price']===0&&$free[1]['tariff']==='90000'&&$free[1]['author_id']===$owner['id']
            &&$free[1]['reason']==='Бесплатный образец','Wrong item, charge, current price or private audit');
        $history=resumeHistory($db,$scope);
        checked(!str_contains(json_encode($history,JSON_UNESCAPED_UNICODE),'образец'),'Private reason leaked');
        $run('rollback',['number'=>$spec['batch']]);
        $charge=fn()=>(int)query($db,'SELECT count(*) FROM order_charges WHERE lab_id=? AND order_id=?',$scope)->fetchColumn();
        checked(!$charge(),'Archive transfer created debt');
        productionWrite($db,$owner,'production-source',['order_id'=>$id,'reference'=>'QA-018']);
        $tasks=productionTasks($db,$owner,$id);
        foreach ($tasks as $task) productionWrite($db,$owner,'production-finish',['order_id'=>$id,'id'=>$task['id'],'minutes'=>'12']);
        productionWrite($db,$owner,'production-quality',['order_id'=>$id,'checked'=>true]);
        checked($charge()===($allFree?0:1),'Unexpected QC debt');
        $result=journalHandoff($db,$owner,['id'=>$id,'recipient'=>'QA','handed_on'=>$today,
            'item_ids'=>array_map('strval',array_column($tasks,'item_id'))]);
        $order=visibleOrder($db,$owner,$id);
        $act=handoffDraft($db,$order,[]);
        checked($result['complete']&&$result['charged']===0&&$charge()===($allFree?0:1)&&count($act['snapshot']['items'])===2
            &&$act['total']===$expected&&$order['total']===$expected,'Wrong amount on final receipt');
        if ($allFree) blocked(fn()=>issueDocument($db,$order,['kind'=>'invoice']),409);
        $db->exec('ROLLBACK TO SAVEPOINT before_free');
    }
    echo "Archive OR12 OK. CSV mixed 8400, XLSX free, per-item approval, stale reason and rate, archive withdrawal, QC and receipt.\n";
    $preview=$run('resume-preview',$cmd);
    checked(count($preview['history'])===2&&count($preview['visits'])===1&&$preview['visits'][0]['key']==='F-02',
        'Closed fitting must stay in history');
    $broken=$cmd;
    $broken['visits'][0]['operation']='T-06';
    blocked(fn()=>$run('resume-preview',$broken),422);
    $broken=$cmd;
    $broken['works'][1]['steps'][0]['key']='T-04';
    blocked(fn()=>$run('resume-preview',$broken),422);
    $broken=$cmd;
    $broken['works'][1]['teeth']=['14'];
    blocked(fn()=>$run('resume-preview',$broken),422);
    $confirm=$cmd+['version'=>$preview['version'],'verified'=>true];
    query($db,'UPDATE catalog_items SET price=90001 WHERE id=?',[$crown]);
    blocked(fn()=>$run('resume-confirm',$confirm),409);
    checked(!query($db,'SELECT 1 FROM orders WHERE lab_id=?',[$lab])->fetchColumn(),'Stale quote started production');
    $confirm['version']=$run('resume-preview',$cmd)['version'];
    $created=$run('resume-confirm',$confirm);
    checked($created['total']===920000,'Price changed');
    $id=$created['id'];
    $counts=fn($table)=>(int)query($db,"SELECT count(*) FROM $table WHERE lab_id=? AND order_id=?",[$lab,$id])->fetchColumn();
    checked($counts('order_fittings')===1&&$counts('order_items')===2&&$counts('production_tasks')===2,'Incorrect plan');
    checked(!$counts('order_charges')&&!$counts('operations')&&!$counts('order_handoffs'),'Unexpected production or billing');
    $kinds=query($db,'SELECT input_kind FROM order_items WHERE lab_id=? AND order_id=? ORDER BY id',[$lab,$id])->fetchAll(PDO::FETCH_COLUMN);
    checked($kinds===['digital','physical'],'Source mixup');
    $legacy=fn($tag)=>productionTasks($db,['role'=>'technician','id'=>$tech]+$owner,null,true,'LEGACY:'.$tag);
    checked(count($legacy('0018'))===2&&!$legacy('0017')&&!$legacy('18'),'Legacy tag must match the confirmed exact number');
    $run('rollback',['number'=>$cmd['batch']]);
    checked(count($legacy('0018'))===2,'Withdrawing the archive broke the live work label');
    $cmd['batch']=$load(['source'=>'expert']+$input);
    blocked(fn()=>$run('resume-preview',$cmd),409);
    $run('rollback',['number'=>$cmd['batch']]);
    $other=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'Другая клиника') RETURNING id",[$lab])->fetchColumn();
    $conflict=$run('preview',['links'=>['clinic:K-01'=>$other]]+$input);
    checked(!$conflict['can_save']&&$conflict['counts']['review']>0,'Remapped a live payer');
    $newCsv=str_replace('Первая примерка','Изменённая примерка',base64_decode($input['file']));
    $cmd['batch']=$load(['file'=>base64_encode($newCsv),'links'=>[]]+$input);
    $again=trialOrderCard($db,$owner,$cmd);
    checked($again['live']['changed']&&$again['live']['id']===$id&&$again['clinic_id']===$clinic,'Changed source not flagged');
    checked(count(resumeHistory($db,[$lab,$id])['history'])===2,'Rollback removed active history');
    $report=profitability($db,$owner,['from'=>$today,'to'=>$today]);
    checked(!$report['rows'],'No invoices expected');
    echo "OK mixed intake, two items, one past fitting, one future fitting, cross-item, stale price and cross-source duplicate blocked.\n";
} finally {
    $db->rollBack();
}
