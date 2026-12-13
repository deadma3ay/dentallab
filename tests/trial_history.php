<?php
declare(strict_types=1);
// Import, search and undo in a single rolled-back transaction. No real data.
if (PHP_SAPI!=='cli') exit(1);
require_once 'server/core.php';
require_once 'server/procurement.php';
require_once 'server/statement.php';
require_once 'server/receipt-allocation.php';
require_once __DIR__.'/../server/workspace.php';
require_once __DIR__.'/../server/journal.php';
require_once __DIR__.'/../server/trial-import.php';
function ensureArchive(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
function deniedArchive(callable $fn,int $code): void {
    try { $fn(); } catch (RequestError $e) { ensureArchive($e->getCode()===$code,$e->getMessage()); return; }
    throw new RuntimeException('Request accepted');
}
$db=db();
$db->beginTransaction();
try {
    if (getenv('DENTAL_CHECK_SCHEMA')) $db->exec(file_get_contents(__DIR__.'/../server/schema.sql'));
    $labs=query($db,"INSERT INTO labs(name,journal_enabled) VALUES ('Тест архива',true),('Другая',true) RETURNING id")->fetchAll(PDO::FETCH_COLUMN);
    $uid=query($db,"INSERT INTO users(lab_id,name,email,password_hash,role)
        VALUES (?,'QA',gen_random_uuid()::text||'@example.test','!','owner') RETURNING id",[$labs[0]])->fetchColumn();
    $u=['lab_id'=>$labs[0],'id'=>$uid,'role'=>'owner'];
    $run=fn($action,$input)=>trialAction($db,$u,'trial-'.$action,$input);
    $csv=trialTemplate('csv',true);
    $cmd=['source'=>'ztl12','organization'=>'Тест-01','as_of'=>'2025-04-30','format'=>'csv','file'=>base64_encode($csv),
        'mapping'=>TRIAL_COLUMNS+TRIAL_EXTRA];
    $plan=$run('preview',$cmd);
    foreach ($plan['rows'] as $entry) ensureArchive($entry['decision']!=='review',$entry['line'].' '.$entry['reason']);
    ensureArchive($plan['can_save']&&$plan['counts']['create']===19&&$plan['balance']===449975,'19 rows, one balance');
    $xlsx=['file'=>base64_encode(trialTemplate('xlsx',true)),'format'=>'xlsx']+$cmd;
    ensureArchive($run('preview',$xlsx)['rows']===$plan['rows'],'XLSX vs CSV');
    $audit=$plan['audit'];
    ensureArchive($audit['booked']===185000&&$audit['work']===185000&&$audit['open']===1&&$audit['documents']===2&&
        $audit['places']===1&&array_column($audit['workers'],'booked')===[85000,100000],'work vs statement');
    $change=static function(string $key,array $fields) use ($csv,$cmd): array {
        $fp=fopen('php://temp','w+');
        foreach (trialCsv($csv) as $row) {
            if ($row[1]===$key) {
                foreach ($fields as $k=>$v) $row[array_search($k,array_keys($cmd['mapping']),true)]=$v;
                ksort($row);
            }
            fputcsv($fp,$row,';','"','');
        }
        rewind($fp);
        $bytes=stream_get_contents($fp);
        fclose($fp);
        return ['file'=>base64_encode($bytes)]+$cmd;
    };
    foreach ([
        ['S-B',['amount'=>'999,99']], ['T-01',['statement'=>'S-B']], ['T-01',['worker'=>'нет']],
        ['T-02',['item_key'=>'I-02']], ['T-02',['amount'=>'900']], ['T-04',['statement'=>'S-A']],
        ['I-02',['price'=>'8400.01']], ['P-02',['holder'=>'']], ['T-04',['order_key'=>'missing']],
        ['T-03',['unit'=>'шт.']], ['D-02',['created'=>'2025-05-01']], ['H-01',['amount'=>'9000.01']],
        ['T-02',['code'=>'CAD','worker'=>'T-A','statement'=>'S-A']], ['D-01',['key'=>'D-02']],
    ] as [$key,$patch]) {
        $failed=$run('preview',$change($key,$patch));
        ensureArchive(!$failed['can_save']&&$failed['counts']['review']>0,$key.' '.json_encode($patch));
    }
    $save=$cmd+['version'=>$plan['version']];
    $cents=$run('preview',$change('S-A',['amount'=>'849.99']));
    $why=implode(' ',array_column($cents['rows'],'reason'));
    ensureArchive(str_contains($why,'849,99 ₽')&&str_contains($why,'850,00 ₽')&&str_contains($why,'0,01 ₽'),'exact discrepancy');
    ensureArchive($run('confirm',$save)['number']===1,'first snapshot');
    $repeat=$run('preview',$xlsx);
    ensureArchive($repeat['counts']['skip']===19&&!$repeat['can_save']&&!$repeat['counts']['create'],'repeat');
    $different=$run('preview',$change('D-02',['amount'=>'9010']));
    ensureArchive($different['counts']['review']===1&&array_values(array_filter(array_column($different['rows'],'diff')))[0]['amount']===[900000,901000],'document diff');
    $other=['lab_id'=>$labs[1]]+$u;
    $admin=['role'=>'administrator']+$u;
    $pdf=renderDentalPdf('<h1>Пробная копия С-041</h1>');
    $fileData=static fn($raw)=>['batch'=>1,'document_key'=>'D-01','order_key'=>'O-01','verified'=>true,
        'file'=>['name'=>'QA.pdf','base64'=>base64_encode($raw)],'sha256'=>hash('sha256',$raw)];
    $attach=$fileData($pdf);
    deniedArchive(fn()=>$run('attach',['verified'=>false]+$attach),422);
    deniedArchive(fn()=>$run('attach',['sha256'=>str_repeat('0',64)]+$attach),409);
    deniedArchive(fn()=>$run('attach',['order_key'=>'O-02']+$attach),404);
    deniedArchive(fn()=>$run('attach',$fileData('не pdf')),415);
    deniedArchive(fn()=>trialAction($db,$admin,'trial-attach',$attach),403);
    $file=$run('attach',$attach);
    ensureArchive($run('attach',$attach)===$file,'repeat attachment');
    deniedArchive(fn()=>$run('attach',$fileData(renderDentalPdf('<p>Другая версия</p>'))),409);
    deniedArchive(fn()=>trialFileBytes($db,$admin,$file),403);
    deniedArchive(fn()=>trialFileBytes($db,$other,$file),404);
    ensureArchive(trialFileBytes($db,$u,$file)['bytes']===$pdf,'unchanged PDF');
    $key=['batch'=>1,'key'=>'O-01'];
    $card=fn($user,$row)=>journalRead($db,$user,'journal-archive',$row);
    ensureArchive(!searchTrialOrders($db,$other,'0017')&&count(searchTrialOrders($db,$u,'DL-018'))===1,'separate labs');
    deniedArchive(fn()=>$card($other,$key),404);
    deniedArchive(fn()=>$card(['role'=>'clinic']+$u,$key),403);
    $office=$card($admin,$key);
    ensureArchive(!isset($office['order']['paid'])&&!$office['staff']&&!array_column($office['rows'],'rate')
        &&!array_column($office['rows'],'amount')&&!array_column($office['rows'],'statement'),'no staff rates or payments in office');
    $old=$card($u,$key);
    ensureArchive($old['files'][0]['sha256']===$file['sha256']&&!isset($office['files']),'archived file scope');
    ensureArchive($old['order']['number']==='0017'&&$old['order']['price']===900000&&array_sum(array_column($old['staff'],'booked'))===185000,'unit and payroll history');
    $ongoing=$card($u,['key'=>'O-02']+$key);
    ensureArchive(array_column($ongoing['rows'],'holder')===['Участок CAD']&&$ongoing['order']['charged']===0,'uncompleted work');
    $run('rollback',['number'=>1]);
    deniedArchive(fn()=>$run('attach',$attach),404);
    ensureArchive(trialFileBytes($db,$u,$file)['bytes']===$pdf,'read-only copy after rollback');
    query($db,"UPDATE trial_document_files SET contents=decode('ZmlsZQ==','base64') WHERE lab_id=? AND id=?",[$labs[0],$file['id']]);
    deniedArchive(fn()=>trialFileBytes($db,$u,$file),500);
    ensureArchive(!searchTrialOrders($db,$u,'0017'),'rollback hides result');
    deniedArchive(fn()=>$card($u,$key),404);
    $next=$run('preview',$cmd);
    $run('confirm',$cmd+['version'=>$next['version']]);
    deniedArchive(fn()=>$card($u,$key),404);
    ensureArchive(count(searchTrialOrders($db,$admin,'0017'))===1&&$card($u,['batch'=>2]+$key)['number']===2,'new batch replaces stale links');
    $run('rollback',['number'=>2]);
    $rows=[array_values(TRIAL_COLUMNS),...TRIAL_SAMPLE];
    for ($i=1;$i<=24;$i++) {
        $code=sprintf('%02d',$i);
        $row=TRIAL_SAMPLE[2];
        $row[1]="X-$code";
        $row[4]="000-$code-0017";
        $row[5]="ШТИФТ-$code";
        $rows[]=$row;
    }
    $many=['file'=>base64_encode(trialTableFile('csv',$rows)),'mapping'=>TRIAL_COLUMNS]+$cmd;
    $many['version']=$run('preview',$many)['version'];
    $run('confirm',$many);
    $first=journalRead($db,$admin,'journal',['q'=>'0017']);
    // Archive matches have neither current staff assignments nor pending CAD files.
    foreach ([['assignment'=>'assigned'],['scan_state'=>'missing'],['assignment'=>'assigned','scan_state'=>'missing']] as $filter) {
        $filtered=journalRead($db,$admin,'journal',['q'=>'0017']+$filter);
        ensureArchive($filtered['count']===0&&empty($filtered['archive_count'])&&empty($filtered['archive']),
            'active work filters must exclude archive hits');
    }
    $more=fn($user,$n,$batch=3)=>journalRead($db,$user,'journal-archive-page',['q'=>'0017','page'=>$n,'batch'=>$batch]);
    $second=$more($admin,2);
    $third=$more($u,3);
    ensureArchive($first['count']===0&&$first['archive_count']===25&&$first['archive_size']===12
        &&$first['archive'][0]['legacy_number']==='0017'&&$second['archive_count']===25,'literal old number before partial hits');
    $pages=[$first['archive'],$second['archive'],$third['archive']];
    ensureArchive(array_map('count',$pages)===[12,12,1]&&count(array_unique(array_column(array_merge(...$pages),'external_key')))===25,
        'no missing or repeated results');
    ensureArchive($card($admin,['batch'=>3,'key'=>$third['archive'][0]['external_key']])['order']['case']==='ШТИФТ-24','last page opens correct order');
    ensureArchive(count(searchTrialOrders($db,$admin,'штифт-24'))===1&&!searchTrialOrders($db,$admin,'%'),'literal Cyrillic lookup');
    deniedArchive(fn()=>$more($admin,0),422);
    deniedArchive(fn()=>$more($admin,4),409);
    deniedArchive(fn()=>$more($other,2),409);
    deniedArchive(fn()=>$more(['role'=>'technician']+$u,2),403);
    $run('rollback',['number'=>3]);
    $many['version']=$run('preview',$many)['version'];
    $run('confirm',$many);
    deniedArchive(fn()=>$more($admin,2),409);
    ensureArchive($more($admin,2,4)['archive_count']===25,'new batch with same numbers');
    echo "U03 OK. Exact old number first, 25 matches on 3 pages, roles, rollback and replacement.\n";
    foreach (['orders','order_charges','payments','documents','production_tasks','clinic_advances','order_handoffs','notifications','logistics_requests'] as $table)
        ensureArchive(!query($db,"SELECT 1 FROM $table WHERE lab_id=? LIMIT 1",[$labs[0]])->fetchColumn(),'unexpected '.$table);
    echo "Archive OK. 19 rows, CSV/XLSX, 14 rejection cases, 850+1000 RUB work, 4499.75 RUB balance.\n";
    echo "Cross-lab restriction, office redaction, old numbers, zero live rows, rollback and second batch OK.\n";
    echo "PDF: exact bytes, file scope, duplicate, mismatch, replacement, rollback and corruption checks OK.\n";
} finally { $db->rollBack(); }
