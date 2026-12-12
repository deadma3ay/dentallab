<?php
declare(strict_types=1);
// No customer data. Every fixture and side effect is rolled back.
if (PHP_SAPI!=='cli') exit(1);
foreach (['core','operation-billing','workspace','journal','fittings','samples','logistics','stock','stock-lots',
    'catalog','procurement','production','production-pause','order-costs','profitability','branches','doctors',
    'pricing','notifications','statement','trial-import'] as $name) require_once 'server/'.$name.'.php';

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
