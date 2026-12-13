<?php
declare(strict_types=1);
// Only journal_scale.py may run this workload against its empty, disposable cluster.
if (PHP_SAPI!=='cli'||!preg_match('~^/tmp/dental-check-[a-zA-Z0-9_-]+/socket$~D',(string)getenv('PGHOST'))
    ||realpath('server/private/database.php')!==getcwd().'/server/private/database.php'
    ||getenv('PGHOST')!==getcwd().'/socket') exit(1);
foreach (['core','staff','operation-billing','workspace','journal','warranty','fittings','samples','logistics','stock','stock-lots','stock-audit',
    'catalog','procurement','production','production-pause','billing','production-reserve','position-delivery','cad','support','parties','work-order','order-costs','profitability','branches','doctors',
    'clinic-advances','receipt-allocation','reconciliation','pricing','notifications','statement','trial-import','journal-draft','invoice-cancellation','invoice-corrections','document-edit','payment-transfers'] as $name) require_once 'server/'.$name.'.php';

function checked(bool $ok,string $why): void {
    if (!$ok) throw new RuntimeException($why);
}

$cfg=databaseSettings();
checked($cfg['dsn']==='pgsql:host='.getenv('PGHOST').';port=5432;dbname=test_journal_scale'&&$cfg['user']==='qa','Wrong test settings');
$db=db();
checked($db->query("SELECT current_database()='test_journal_scale' AND current_user='qa'
        AND inet_server_addr() IS NULL AND current_setting('listen_addresses')=''")->fetchColumn(),'Local only');
$mode=$argv[1]??'';
if ($mode==='seed') {
    checked(!$db->query('SELECT count(*) FROM labs')->fetchColumn(),'Requires fresh schema');
    $db->beginTransaction();
    $db->exec(<<<'SQL'
INSERT INTO labs(name,journal_enabled) SELECT 'QA '||n,true FROM generate_series(1,3) n;
INSERT INTO users(lab_id,name,email,password_hash,role)
SELECT l.id,'QA '||n,lower(replace(l.name,' ',''))||'-'||n||'@example.test','!',
    CASE WHEN n=1 THEN 'owner' WHEN n=2 THEN 'technician' WHEN n<=4 THEN 'courier' ELSE 'administrator' END
FROM labs l CROSS JOIN generate_series(1,34) n;
INSERT INTO clinics(lab_id,name)
SELECT l.id,'Клиника '||lpad(n::text,3,'0') FROM labs l CROSS JOIN generate_series(1,100) n;
INSERT INTO clinic_doctors(lab_id,clinic_id,name)
SELECT lab_id,id,'Врач '||right(name,3) FROM clinics;
WITH parties AS (
    SELECT l.name AS lab,c.lab_id,c.id,d.id AS doctor_id,d.name AS doctor,
        row_number() OVER (PARTITION BY l.id ORDER BY c.name)-1 AS bucket
    FROM labs l JOIN clinics c ON c.lab_id=l.id JOIN clinic_doctors d ON d.clinic_id=c.id AND d.lab_id=l.id
)
INSERT INTO orders(lab_id,clinic_id,number,doctor_id,doctor,title,due_on,case_code,source,priority,status,total,
    handover_mode,planned_production,digital_source_ref,created_at)
SELECT p.lab_id,p.id,n,p.doctor_id,p.doctor,'Коронки',current_date+CASE WHEN n<=8000 THEN -2 ELSE n%14 END,
    'DL-'||lpad(n::text,5,'0'),'digital',CASE WHEN n%17=0 THEN 'urgent' ELSE 'normal' END,
    CASE WHEN n<=8000 THEN CASE WHEN n%10=0 THEN 'delivered' ELSE 'closed' END
        WHEN n<=8500 THEN 'ready' ELSE 'production' END,900000,
    CASE WHEN n>9900 THEN 'delivery' ELSE 'self' END,true,CASE WHEN n>9500 THEN '' ELSE 'QA' END,now()-interval '10 days'
FROM parties p JOIN generate_series(1,10000) n ON (n-1)%100=p.bucket WHERE p.lab='QA 1' OR n<=100;
INSERT INTO order_items(lab_id,order_id,name,sku,teeth,material,shade,quantity,unit_price,input_kind,quality_checked_at)
SELECT o.lab_id,o.id,'Коронка ZrO₂','ZR-CROWN',(10+k+10*(o.number%2))::text,'Цирконий','A2',1,450000,
    'digital',CASE WHEN o.number<=8500 THEN now()-interval '3 days' END FROM orders o CROSS JOIN generate_series(1,2) k;
INSERT INTO production_tasks(lab_id,order_id,item_id,position,name,assignee,technician_id,planned_minutes,finished_at,actual_minutes)
SELECT o.lab_id,o.id,i.id,k,CASE WHEN k=1 THEN 'Моделирование' ELSE 'Обработка' END,u.name,u.id,10,
    CASE WHEN i.quality_checked_at IS NOT NULL THEN now()-interval '4 days' END,
    CASE WHEN i.quality_checked_at IS NOT NULL THEN 10 END
FROM order_items i JOIN orders o ON o.id=i.order_id JOIN users u ON u.lab_id=o.lab_id AND u.role='technician'
CROSS JOIN generate_series(1,2) k;
INSERT INTO messages(lab_id,order_id,author_id,body)
SELECT o.lab_id,o.id,u.id,'Проверка '||n FROM orders o JOIN users u ON u.lab_id=o.lab_id AND u.role='owner'
CROSS JOIN generate_series(1,10) n;
INSERT INTO order_events(lab_id,order_id,author_id,status)
SELECT o.lab_id,o.id,u.id,o.status FROM orders o JOIN users u ON u.lab_id=o.lab_id AND u.role='owner';
INSERT INTO order_handoffs(lab_id,order_id,recipient,handed_on,author_id)
SELECT o.lab_id,o.id,'Получатель',current_date-2,u.id FROM orders o JOIN users u ON u.lab_id=o.lab_id AND u.role='owner'
WHERE o.number<=8000;
INSERT INTO order_charges(lab_id,order_id,item_id,amount,handoff_id)
SELECT i.lab_id,i.order_id,i.id,i.unit_price,h.id FROM order_items i JOIN order_handoffs h ON h.order_id=i.order_id;
INSERT INTO documents(lab_id,order_id,kind,number,snapshot,total)
SELECT lab_id,id,'invoice',number,jsonb_build_object('order_number',number),total FROM orders WHERE number<=2000;
INSERT INTO payments(lab_id,document_id,order_id,received_on,author_id,amount,reference)
SELECT o.lab_id,d.id,o.id,current_date-1,u.id,CASE WHEN o.number%10=0 THEN 300000 ELSE o.total END,'QA-'||o.number
FROM orders o JOIN users u ON u.lab_id=o.lab_id AND u.role='owner' LEFT JOIN documents d ON d.order_id=o.id
WHERE o.number<=8000;
INSERT INTO logistics_requests(lab_id,order_id,clinic_id,kind,address,contact,visit_date,window_from,window_to,comment,courier,courier_id,status)
SELECT o.lab_id,o.id,o.clinic_id,'delivery','Тестовая','Тест',current_date,'09:00','12:00','',u.name,u.id,'scheduled'
FROM orders o JOIN users u ON u.lab_id=o.lab_id AND u.role='courier' AND u.name='QA '||(3+o.number%2) WHERE o.number>9900;
SQL);
    if (getenv('DENTAL_SCALE_WAITS')) {
        // Only the journal read model is timed. The notification and source
        // transitions are exercised separately in order_waits.php.
        $db->exec("INSERT INTO order_wait_rules(lab_id,kind,revision,lead_id,backup_id,minutes,changed_by)
            SELECT a.lab_id,'cad',1,a.id,b.id,60,a.id FROM users a JOIN users b ON a.lab_id=b.lab_id
            WHERE a.email='qa1-1@example.test' AND b.email='qa1-5@example.test';
            INSERT INTO order_waits(lab_id,order_id,kind,source_id,revision,detail,opened_at,deadline)
            SELECT o.lab_id,o.id,'cad',gen_random_uuid(),1,'Тест',d.deadline-interval '60 minutes',d.deadline
            FROM orders o JOIN order_wait_rules r ON r.lab_id=o.lab_id
            CROSS JOIN LATERAL (SELECT now()+CASE WHEN o.number%3=0 THEN interval '-30 minutes'
                ELSE interval '30 minutes' END AS deadline) d WHERE o.number>8500");
        checked((int)$db->query('SELECT count(*) FROM order_waits')->fetchColumn()===1500,'Wait volume');
    }
    if ($secret=getenv('DENTAL_SCALE_SESSION')) {
        query($db,"UPDATE users SET password_hash=? WHERE email IN ('qa1-1@example.test','qa1-5@example.test')",
            [password_hash($secret,PASSWORD_DEFAULT)]);
    }
    $volume=$db->query("SELECT (SELECT count(*) FROM labs) AS labs,
        (SELECT count(*) FROM orders WHERE lab_id=l.id) AS orders,
        (SELECT count(*) FROM clinics WHERE lab_id=l.id) AS clinics,
        (SELECT count(*) FROM order_items WHERE lab_id=l.id) AS items,
        (SELECT count(*) FROM production_tasks WHERE lab_id=l.id) AS tasks,
        (SELECT count(*) FROM messages WHERE lab_id=l.id) AS messages,
        (SELECT count(*) FROM logistics_requests WHERE lab_id=l.id) AS visits,
        (SELECT count(DISTINCT courier_id) FROM logistics_requests WHERE lab_id=l.id) AS couriers,
        (SELECT count(*) FROM documents WHERE lab_id=l.id) AS invoices,
        (SELECT count(*) FROM payments WHERE lab_id=l.id) AS payments FROM labs l WHERE l.name='QA 1'")->fetch();
    checked(array_values($volume)===[3,10000,100,20000,40000,100000,100,2,2000,8000],'Fixture volume');
    $db->commit();
    echo "Seeded 3 labs. Largest lab 10000 orders, 100 clinics, 20000 items, 40000 tasks, 100000 messages, 100 visits, 2 couriers.\n";
    exit;
}
$owner=$db->query("SELECT u.* FROM users u JOIN labs l ON u.lab_id=l.id WHERE l.name='QA 1' AND u.role='owner'")->fetch();
$admin=query($db,"SELECT * FROM users WHERE lab_id=? AND role='administrator' ORDER BY name LIMIT 1",[$owner['lab_id']])->fetch();
$one=query($db,'SELECT id FROM orders WHERE lab_id=? AND number=9999',[$owner['lab_id']])->fetchColumn();
$tests=[
    'journal'=>[$owner,[],2800],
    'code'=>[$owner,['filter'=>'all','q'=>'DL-09999'],1],
    'clinic'=>[$owner,['filter'=>'all','q'=>'клиника 023'],100],
    'card'=>[$owner,['id'=>$one],null],
    'staff'=>[$admin,[],2000],
    'debt'=>[$owner,['filter'=>'debt'],800],
    'all'=>[$owner,['filter'=>'all','page'=>320],10000],
];

if (getenv('DENTAL_SCALE_WAITS')) {
    $backup=query($db,"SELECT * FROM users WHERE email='qa1-5@example.test'")->fetch();
    $tests['wait_lead']=[$owner,['wait'=>'mine'],1500];
    $tests['wait_backup']=[$backup,['wait'=>'mine'],500];
    $tests['wait_late']=[$owner,['wait'=>'overdue','page'=>17],500];
} else {
    // 8000 handoffs without acts, 500 ready for pickup, 500 scans for the owner.
    $tests['acts_owner']=[$owner,['filter'=>'attention','page'=>240],9000];
    $tests['acts_staff']=[$admin,['filter'=>'attention','page'=>240],8500];
}
if ($mode==='read') {
    // Independent workers read as 30 different fixture accounts. No web listener.
    $who=(int)$argv[2];
    checked($who>=1&&$who<=30,'User range');
    $role=$who===1?$owner:query($db,"SELECT * FROM users WHERE lab_id=? AND role='administrator'
        AND name=?",[$owner['lab_id'],'QA '.($who+3)])->fetch();
    $kind=match ($who%3) {1=>'journal',2=>'code',0=>'card'};
    $start=hrtime(true);
    $data=journalRows($db,$role,$tests[$kind][1]);
    $time=(hrtime(true)-$start)/1e6;
    checked(match ($kind) {
        'journal'=>$data['count']===($who===1?2800:2000),
        'code'=>$data['count']===1&&$data['rows'][0]['number']===9999,
        'card'=>$data['number']===9999&&count($data['items'])===2
    },'Unexpected concurrent result');
    if ($who>1) checked(!isset($data['debt'])&&!isset($data['balance'])&&!isset($data['rows'][0]['balance']),'Permission');
    echo json_encode([$kind,round($time,2)],JSON_THROW_ON_ERROR);
    exit;
}

class JournalScaleStatement extends PDOStatement {
    public static array $captured=[];
    protected function __construct() {}
    public function execute(?array $params=null): bool {
        if (str_starts_with($this->queryString,'WITH input AS (SELECT ?::date')) {
            self::$captured=[$this->queryString,$params];
            throw new LogicException('Plan captured');
        }
        return parent::execute($params);
    }
}
if ($mode==='plan') {
    $plans=[];
    $db->exec('SET jit=off');
    $db->setAttribute(PDO::ATTR_STATEMENT_CLASS,[JournalScaleStatement::class]);
    foreach (['journal','code','staff'] as $name) {
        [$user,$params]=$tests[$name];
        try { journalRows($db,$user,$params); } catch (LogicException $ex) {
            if ($ex->getMessage()!=='Plan captured') throw $ex;
        }
        [$sql,$bound]=JournalScaleStatement::$captured;
        $plan=query($db,'EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON, TIMING ON) '.$sql,$bound)->fetchColumn();
        $plans[$name]=json_decode($plan,true,128,JSON_THROW_ON_ERROR)[0];
        $top=[];
        $walk=function(array $node) use (&$walk,&$top) {
            $cost=$node['Actual Total Time']*$node['Actual Loops'];
            $children=0;
            foreach ($node['Plans']??[] as $child) $children+=$walk($child);
            $top[]=sprintf("%.2f %s %s %s %d",max(0,$cost-$children),$node['Node Type'],$node['Relation Name']??'',
                $node['Subplan Name']??'',$node['Actual Loops']);
            return $cost;
        };
        $walk($plans[$name]['Plan']);
        rsort($top,SORT_NUMERIC);
        echo "$name ",round($plans[$name]['Execution Time'],1)," ms · ",implode(' | ',array_slice($top,0,9)),"\n";
    }
    file_put_contents("plan.json",json_encode($plans,JSON_THROW_ON_ERROR,180));
    exit;
}
checked($mode==='sample','Mode');
$n=(int)$argv[2];
checked($n>0&&$n<=40,'Bounded sample count required');
foreach ($tests as $name=>[$who,$params,$count]) {
    $samples=[];
    for ($i=0;$i<=$n;$i++) {
        $started=hrtime(true);
        $data=journalRows($db,$who,$params);
        $ms=round((hrtime(true)-$started)/1e6,2);
        if ($count===null) checked($data['number']===9999&&count($data['items'])===2,'Card');
        else {
            checked($data['count']===$count,"$name count ".$data['count']);
            if ($name==='staff') checked(!isset($data['debt'])&&!isset($data['rows'][0]['balance']),'Hidden balance');
            elseif (str_starts_with($name,'acts_')) {
                checked(count($data['rows'])===30,'Pending acts page size');
                foreach ($data['rows'] as $row) {
                    checked($row['handoff_count']===1&&$row['act_count']===0,'Actual outstanding handoff');
                    if ($name==='acts_staff') checked(!isset($row['balance'])&&$row['next_action']==='Оформить акт','Staff act only');
                }
                if ($name==='acts_owner') checked($data['debt']===480000000,'Outstanding act cannot duplicate debt');
            }
            elseif (str_starts_with($name,'wait_')) {
                checked(count($data['rows'])===($name==='wait_late'?20:30),'Wait page size');
                foreach ($data['rows'] as $row) checked($row['wait']['overdue']&&$row['wait']['mine'],'Wait priority');
                if ($name==='wait_backup') checked(!isset($data['debt'])&&!isset($data['rows'][0]['balance']),'Backup rights');
            }
            elseif (in_array($name,['journal','debt','all'],true)) checked($data['debt']===480000000,"$name debt ".$data['debt']);
            elseif ($name==='code') checked($data['rows'][0]['number']===9999,'Search');
        }
        if (!$i) $first=$ms;
        else $samples[]=$ms;
    }
    sort($samples);
    echo json_encode(['test'=>$name,'first_ms'=>$first,'n'=>$n,'median'=>$samples[(int)ceil(.5*$n)-1],
        'p95'=>$samples[(int)ceil(.95*$n)-1],'max'=>max($samples)],JSON_THROW_ON_ERROR),"\n";
}
