<?php
declare(strict_types=1);
require_once __DIR__.'/resume-order.php';

function indexTrialOrders(PDO $db,string $lab,int $number): void {
    query($db,"INSERT INTO trial_archive_orders(lab_id,batch_number,external_key,legacy_number,case_code,title)
        SELECT b.lab_id,b.number,v->>'key',v->>'number',v->>'case',v->>'name'
        FROM trial_import_batches b CROSS JOIN LATERAL jsonb_array_elements(b.report->'rows') row_data
        CROSS JOIN LATERAL (SELECT row_data->'values' AS v) data
        WHERE b.lab_id=? AND b.number=? AND b.reverted_at IS NULL AND v->>'type'='order'",[$lab,$number]);
}

const TRIAL_SEARCH_SIZE=12;

function trialSearchPage(PDO $db,array $user,string $term,int $page=1,?int $batch=null): array {
    requireValue(journalEnabled($db,$user),'Журнал недоступен.',403);
    requireValue($term!==''&&$page>=1,'Введите номер или название наряда.');
    // The total and this page must refer to the same active copy. Follow-up
    // requests are pinned to its number, including when a key is imported again.
    $args=[$user['lab_id']];
    if ($batch!==null) $args[]=$batch;
    $rows=query($db,"SELECT a.batch_number,a.external_key,a.legacy_number,a.case_code,a.title,count(*) OVER() AS total
        FROM trial_archive_orders a JOIN trial_import_batches b ON b.lab_id=a.lab_id AND b.number=a.batch_number
        WHERE a.lab_id=? AND b.reverted_at IS NULL ".($batch!==null?'AND a.batch_number=?':'')." AND
          strpos(dental_fold(concat_ws(' ',a.legacy_number,a.external_key,a.case_code,a.title)),dental_fold(?))>0
        ORDER BY dental_fold(a.legacy_number)=dental_fold(?) DESC,a.legacy_number,a.external_key
        LIMIT ? OFFSET ?",[...$args,$term,$term,TRIAL_SEARCH_SIZE,($page-1)*TRIAL_SEARCH_SIZE])->fetchAll();
    requireValue($batch===null||$rows,'Страница архива недоступна. Обновите результаты поиска.',409);
    $total=(int)($rows[0]['total']??0);
    foreach ($rows as &$row) unset($row['total']);
    unset($row);
    $result=['archive'=>$rows];
    if ($total>TRIAL_SEARCH_SIZE) $result+=['archive_count'=>$total,'archive_size'=>TRIAL_SEARCH_SIZE];
    return $result;
}

function searchTrialOrders(PDO $db,array $user,string $term): array {
    return $term===''?[]:trialSearchPage($db,$user,$term)['archive'];
}

function trialOrderCard(PDO $db,array $user,array $params): array {
    requireValue(journalEnabled($db,$user),'Журнал недоступен.',403);
    $batch=countValue($params['batch']??null,999999);
    $key=text($params,'key','Код наряда',80,true);
    $saved=query($db,"SELECT b.source,b.organization,b.as_of,b.number,b.report FROM trial_import_batches b
        JOIN trial_archive_orders a ON a.lab_id=b.lab_id AND a.batch_number=b.number
        WHERE b.lab_id=? AND b.number=? AND a.external_key=? AND b.reverted_at IS NULL",
        [$user['lab_id'],$batch,$key])->fetch();
    requireValue((bool)$saved,'Копия отключена или наряд недоступен. Повторите поиск.',404);
    $report=json_decode($saved['report'],true,16,JSON_THROW_ON_ERROR);
    unset($saved['report']);
    $rows=$records=[];
    foreach ($report['rows'] as $entry) {
        $r=$entry['values'];
        $records[$r['type']][$r['key']]=$r;
        if (($r['order_key']??null)===$key) $rows[]=$r;
    }
    $order=$records['order'][$key]??null;
    requireValue((bool)$order,'Нет данных наряда в пробной копии.',404);
    $finance=$user['role']==='owner';
    $staff=[];
    if (!$finance) unset($order['charged'],$order['paid'],$order['paid_on']);
    foreach ($rows as &$row) {
        if ($row['type']==='operation') {
            $worker=$row['worker'];
            $row['technician']=$records['worker'][$worker]['name'];
            if ($finance) {
                $staff[$worker]??=['code'=>$worker,'name'=>$row['technician'],'work'=>0,'booked'=>0];
                $staff[$worker]['work']+=$row['amount']??0;
                if (isset($row['statement'])) {
                    $sheet=$records['statement'][$row['statement']];
                    $row['sheet_number']=$sheet['number'];
                    $row['included_on']=$sheet['created'];
                    $staff[$worker]['booked']+=$row['amount'];
                }
            }
        }
        // Never send pay rates, payroll statements or payment details to office users.
        if (!$finance) unset($row['amount'],$row['rate'],$row['statement']);
    }
    unset($row);
    if ($finance) $saved['files']=trialFileList($db,$user['lab_id'],$batch,$key);
    $saved['live']=query($db,"SELECT o.id,o.number,t.batch_number,
        (t.plan->'old'<>?::jsonb OR t.plan->'rows'<>?::jsonb) AS changed FROM trial_work_transfers t
        JOIN orders o ON o.lab_id=t.lab_id AND o.id=t.order_id
        WHERE t.lab_id=? AND t.source=? AND t.organization=? AND t.external_key=?",
        [json_encode($order,JSON_THROW_ON_ERROR),json_encode($rows,JSON_THROW_ON_ERROR),
            $user['lab_id'],$saved['source'],$saved['organization'],$key])->fetch()?:null;
    if (!$finance&&$saved['live']) unset($saved['live']['changed']);
    if ($finance) {
        $saved['clinic_id']=$records['clinic'][$order['payer']]['clinic_id']??null;
        $saved['blocked']=resumeBlock($order,$rows);
    } else unset($saved['organization']);
    return $saved+['order'=>$order,'rows'=>$rows,'clinic'=>$records['clinic'][$order['payer']]['name'],
        'staff'=>array_values($staff),'detailed'=>isset($report['audit'])];
}

function trialFileList(PDO $db,string $lab,int $batch,?string $order=null): array {
    $scope=[$lab,$batch];
    if ($order!==null) $scope[]=$order;
    return query($db,'SELECT f.id,f.document_key,f.original_name,f.sha256,f.created_at,u.name AS author
        FROM trial_document_files f JOIN users u ON u.id=f.author_id
        WHERE f.lab_id=? AND f.batch_number=?'.($order===null?'':' AND f.order_key=?').' ORDER BY f.created_at,f.id',$scope)->fetchAll();
}

function attachTrialFile(PDO $db,array $user,array $data): array {
    trialAccess($db,$user);
    $batch=countValue($data['batch']??null,999999);
    $document=text($data,'document_key','Код документа',80,true);
    $order=text($data,'order_key','Код наряда',80,true);
    requireValue(($data['verified']??null)===true,'Подтвердите совпадение документа с исходной записью.');
    $scope=[$user['lab_id'],$batch,$order,$document];
    requireValue((bool)query($db,"SELECT 1 FROM trial_import_batches b
        CROSS JOIN LATERAL jsonb_array_elements(b.report->'rows') row_data
        WHERE b.lab_id=? AND b.number=? AND b.reverted_at IS NULL
          AND row_data->'values'->>'type'='document'
          AND row_data->'values'->>'order_key'=? AND row_data->'values'->>'key'=?",$scope)->fetchColumn(),
        'Документ не найден в активной копии.',404);
    [$name,$bytes]=supplierInvoiceAttachment($data['file']??null);
    $hash=hash('sha256',$bytes);
    requireValue(hash_equals($hash,text($data,'sha256','Контрольная сумма',64,true)),
        'Файл изменился при загрузке. Снова выберите исходный PDF.',409);
    $existing=query($db,'SELECT id,sha256 FROM trial_document_files
        WHERE lab_id=? AND batch_number=? AND order_key=? AND document_key=?',$scope)->fetch();
    if ($existing) {
        requireValue(hash_equals($existing['sha256'],$hash),'Копия уже сохранена. Заменять старый документ нельзя.',409);
        return $existing;
    }
    return query($db,"INSERT INTO trial_document_files(lab_id,batch_number,order_key,document_key,original_name,sha256,contents,author_id)
        VALUES (?,?,?,?,?,?,decode(?,'base64'),?) RETURNING id,sha256",
        [...$scope,$name,$hash,base64_encode($bytes),$user['id']])->fetch();
}

function trialFileBytes(PDO $db,array $user,array $params): array {
    trialAccess($db,$user);
    // The owner retains read access via batch history after a rollback.
    $row=query($db,"SELECT id,sha256,encode(contents,'base64') AS body FROM trial_document_files
        WHERE lab_id=? AND id=?",[$user['lab_id'],id($params['id']??null)])->fetch();
    requireValue((bool)$row,'Файл не найден.',404);
    $bytes=base64_decode($row['body'],true);
    requireValue(is_string($bytes)&&hash_equals($row['sha256'],hash('sha256',$bytes)),
        'Контрольная сумма не совпала. Выдача PDF остановлена.',500);
    return ['id'=>$row['id'],'bytes'=>$bytes];
}
