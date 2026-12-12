<?php
declare(strict_types=1);
// No customer data. Every fixture and side effect is rolled back.
if (PHP_SAPI!=='cli') exit(1);
foreach (['core','staff','operation-billing','workspace','journal','warranty','fittings','samples','logistics','stock','stock-lots','stock-audit',
    'catalog','procurement','production','production-pause','billing','production-reserve','position-delivery','cad','support','parties','work-order','order-costs','profitability','branches','doctors',
    'clinic-advances','receipt-allocation','reconciliation','pricing','notifications','statement','trial-import','journal-draft','invoice-cancellation','invoice-corrections','document-edit','payment-transfers'] as $name) require_once 'server/'.$name.'.php';

function checked(bool $ok,string $why): void {
    if (!$ok) throw new RuntimeException($why);
}
function blocked(callable $fn,int $status): void {
    global $db;
    $db->exec('SAVEPOINT qa');
    try { $fn(); } catch (RequestError $e) {
        $db->exec('ROLLBACK TO SAVEPOINT qa');
        checked($e->getCode()===$status,$e->getMessage());
        return;
    }
    throw new RuntimeException('Request accepted');
}
$db=db();
$db->beginTransaction();
try {
    if (getenv('DENTAL_CHECK_SCHEMA')) for ($i=0;$i<2;$i++) $db->exec(file_get_contents('server/schema.sql'));
    $lab=query($db,"INSERT INTO labs(name,journal_enabled) VALUES ('Журнал и переходы',true) RETURNING id")->fetchColumn();
    $newUser=fn($role)=>query($db,"INSERT INTO users(lab_id,name,email,password_hash,role)
        VALUES (?,'QA',gen_random_uuid()::text||'@example.test','!',?) RETURNING id",[$lab,$role])->fetchColumn();
    $owner=['lab_id'=>$lab,'id'=>$newUser('owner'),'role'=>'owner','clinic_id'=>null];
    $admin=['role'=>'administrator','id'=>$newUser('administrator')]+$owner;
    $clinic=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'Тест журнал') RETURNING id",[$lab])->fetchColumn();
    $day=journalToday();
    $ids=query($db,"INSERT INTO orders(lab_id,clinic_id,number,title,case_code,due_on,source,priority,total)
        SELECT ?::uuid,?::uuid,n,'Модель',CASE WHEN n=43 THEN '11' ELSE 'Q-'||n END,?::date,'digital','normal',0
        FROM generate_series(1,63) n RETURNING number,id",[$lab,$clinic,$day])->fetchAll(PDO::FETCH_KEY_PAIR);
    $rows=fn($params=[],$who=null)=>journalRows($db,$who??$owner,$params);
    $jit=$db->query('SHOW jit')->fetchColumn();
    $first=$rows();
    checked($db->inTransaction()&&$jit===$db->query('SHOW jit')->fetchColumn(),'Setting stays local to the read');
    checked($rows(['filter'=>'today'])['count']===63&&$rows(['filter'=>'attention'])['count']===63,'Same day');
    checked($rows(['filter'=>'all','q'=>'ТЕСТ ЖУРНАЛ'])['count']===63,'Cyrillic under C locale');
    checked($rows(['filter'=>'all','q'=>'%'])['count']===0,'Literal search');
    checked($first['count']===63&&$first['page']===1&&count($first['rows'])===30,'First page');
    $last=$first['rows'][29];
    $next=$rows(['anchor'=>$last['next_id']]);
    $front=$next['rows'][0];
    checked($next['page']===2&&$front['row_no']===31&&$front['prev_id']===$last['id']&&
        $front['id']===$last['next_id']&&$front['created_on']===$day,'Cross page');
    $end=$rows(['anchor'=>$ids[1]],$admin);
    checked($end['page']===3&&count($end['rows'])===3&&!$end['rows'][2]['next_id']&&
        !isset($end['debt'])&&!isset($end['rows'][0]['balance']),'Role scope and last page');
    $needle=$rows(['q'=>'11','anchor'=>$ids[1]]);
    checked($needle['count']===2&&$needle['rows'][0]['number']===11&&$needle['rows'][1]['number']===43&&
        !$needle['rows'][0]['prev_id']&&!$needle['rows'][1]['next_id'],'Filtered neighbours, exact number first');
    checked($rows(['q'=>'№ 11'])['rows'][0]['number']===11,'Number with sign');
    $other=query($db,"INSERT INTO labs(name,journal_enabled) VALUES ('Другая',true) RETURNING id")->fetchColumn();
    $org=query($db,"INSERT INTO clinics(lab_id,name) VALUES (?,'Отдельная') RETURNING id",[$other])->fetchColumn();
    $foreign=query($db,"INSERT INTO orders(lab_id,clinic_id,number,title,due_on,source,priority,total)
        VALUES (?,?,11,'Модель',?,'physical','normal',0) RETURNING id",[$other,$org,$day])->fetchColumn();
    checked($rows(['anchor'=>$foreign])===$first,'Other lab cannot affect page');
    blocked(fn()=>$rows(['id'=>$foreign]),404);
    blocked(fn()=>$rows(['filter'=>'debt'],$admin),403);
    query($db,"UPDATE orders SET status='closed' WHERE lab_id=? AND id=?",[$lab,$front['id']]);
    query($db,"INSERT INTO order_events(lab_id,order_id,author_id,status) VALUES (?,?,?,'closed')",[$lab,$front['id'],$owner['id']]);
    $gone=$rows(['anchor'=>$front['id'],'page'=>2]);
    checked($gone['count']===62&&$gone['page']===2&&!in_array($front['id'],array_column($gone['rows'],'id'),true),'Left view');
    checked($rows(['filter'=>'all','anchor'=>$front['id']])['rows'][2]['closed_on']===$day,'Actual closing date');
    echo "Journal OK. 63 orders, 3 pages, filtered neighbours, exact number, closing, role and lab isolation.\n";
} finally { $db->rollBack(); }
