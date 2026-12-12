<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
require __DIR__.'/../server/core.php';

$db=db();
$email=$argv[1]??'';
$invoice=id($argv[2]??null);
$lab=query($db,"SELECT l.id FROM labs l JOIN users u ON u.lab_id=l.id
    WHERE u.email=? AND u.email LIKE 'synthetic-%@example.test' AND u.role='owner'
    AND l.name LIKE 'QA нагрузка %'",[$email])->fetchColumn();
if (!$lab) throw new RuntimeException('An isolated performance lab is required.');
$db->beginTransaction();
try {
    query($db,'SELECT id FROM labs WHERE id=? FOR UPDATE',[$lab]);
    $seed=query($db,"SELECT id FROM documents WHERE lab_id=? AND id=? AND kind='invoice'",[$lab,$invoice])->fetchColumn();
    $counts=query($db,'SELECT (SELECT count(*) FROM orders WHERE lab_id=?) AS orders,
        (SELECT count(*) FROM documents WHERE lab_id=?) AS documents',[$lab,$lab])->fetch();
    if (!$seed||(int)$counts['orders']!==1||(int)$counts['documents']!==1)
        throw new RuntimeException('Start with one invoice and one order in the isolated lab.');
    query($db,"INSERT INTO clinics(lab_id,name) SELECT ?,'QA клиника '||i FROM generate_series(2,10) i",[$lab]);
    query($db,"WITH numbered_clinics AS (
        SELECT id,row_number() OVER (ORDER BY id)-1 AS bucket FROM clinics WHERE lab_id=?
    ) INSERT INTO orders(lab_id,clinic_id,number,title,due_on,case_code,source,priority,status,total)
        SELECT ?,c.id,i,'QA стенд '||lpad(i::text,4,'0'),current_date+mod(i,60),
            'BENCH-'||lpad(i::text,4,'0'),'digital',CASE WHEN mod(i,7)=0 THEN 'urgent' ELSE 'normal' END,
            CASE WHEN i<=200 THEN 'ready' ELSE 'new' END,300000
        FROM generate_series(2,1000) i JOIN numbered_clinics c ON c.bucket=mod(i,10)",[$lab,$lab]);
    query($db,"INSERT INTO order_items(lab_id,order_id,name,teeth,material,shade,quantity,unit_price)
        SELECT o.lab_id,o.id,'QA конструкция '||i,'11','QA материал','A1',1,100000
        FROM orders o CROSS JOIN generate_series(1,3) i WHERE o.lab_id=? AND o.number>1",[$lab]);
    query($db,"INSERT INTO documents(lab_id,order_id,kind,number,snapshot,total)
        SELECT o.lab_id,o.id,'invoice',o.number,base.snapshot||jsonb_build_object('order_number',o.number,'title',o.title,
            'client',(base.snapshot->'client')||jsonb_build_object('name',c.name)),o.total
        FROM orders o JOIN clinics c ON c.lab_id=o.lab_id AND c.id=o.clinic_id
        JOIN documents base ON base.lab_id=o.lab_id AND base.id=? WHERE o.lab_id=? AND o.number BETWEEN 2 AND 200",[$invoice,$lab]);
    $db->commit();
} catch (Throwable $failure) {
    $db->rollBack();
    throw $failure;
}
