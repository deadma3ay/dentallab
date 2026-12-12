<?php
declare(strict_types=1);

// All bindings survive archive withdrawal. A re-upload may not reassign the
// payer of a transferred work order or a posted balance to another clinic.
function committedPayers(PDO $db,string $lab,string $source,string $org): array {
    $scope=[$lab,$source,$org];
    $rows=query($db,'SELECT payer_key,clinic_id FROM trial_work_transfers WHERE lab_id=? AND source=? AND organization=?
        UNION SELECT payer_key,clinic_id FROM clinic_openings WHERE lab_id=? AND source=? AND organization=?',
        [...$scope,...$scope])->fetchAll();
    return array_column($rows,'clinic_id','payer_key');
}

function balanceInfo(PDO $db,array $user,array $params): array {
    trialAccess($db,$user);
    $lab=$user['lab_id'];
    $batch=countValue($params['batch']??null,999999);
    $record=query($db,'SELECT source,organization,as_of,reverted_at,file_sha256,report FROM trial_import_batches
        WHERE lab_id=? AND number=?',[$lab,$batch])->fetch();
    requireValue((bool)$record,'Пробная копия не найдена.',404);
    $report=json_decode($record['report'],true,16,JSON_THROW_ON_ERROR);
    $mapped=committedPayers($db,$lab,$record['source'],$record['organization']);
    $posted=array_column(query($db,'SELECT o.clinic_id,o.payer_key,o.batch_number,o.as_of,o.balance,o.reason,
        o.created_at,u.name AS author,c.name AS clinic FROM clinic_openings o JOIN users u ON u.id=o.author_id
        JOIN clinics c ON c.lab_id=o.lab_id AND c.id=o.clinic_id
        WHERE o.lab_id=? AND o.source=? AND o.organization=?',[$lab,$record['source'],$record['organization']])->fetchAll(),null,'payer_key');
    $payers=$billed=$lines=[];
    foreach ($report['rows'] as $entry) {
        $v=$entry['values'];
        $key=$v['key'];
        if ($v['type']==='clinic') {
            $payers[$key]=['key'=>$key,'name'=>$v['name'],'control'=>$v['control'],
                'clinic_id'=>$mapped[$key]??$v['clinic_id']??null,'posted'=>$posted[$key]??null];
            if ($v['unassigned']) $lines[$key][]=['external_key'=>'','legacy_number'=>null,
                'title'=>'Без привязки к наряду','balance'=>$v['unassigned']];
        } elseif ($v['type']==='order'&&($v['charged']||$v['paid'])) {
            $billed[$v['payer']][]=['key'=>$key,'number'=>clinicReferenceKey($v['number']),'case'=>$v['case']];
            $net=$v['charged']-$v['paid'];
            if ($net) $lines[$v['payer']][]=['external_key'=>$key,'legacy_number'=>$v['number'],
                'title'=>$v['name'],'balance'=>$net];
        }
    }
    foreach ($payers as $key=>&$payer) {
        $payer['lines']=$lines[$key]??[];
        $payer['billed']=$billed[$key]??[];
    }
    unset($record['report']);
    return $record+['batch'=>$batch,'payers'=>array_values($payers)];
}

function transferBalance(PDO $db,array $user,array $data,bool $confirm): array {
    $file=balanceInfo($db,$user,$data);
    requireValue(!$file['reverted_at'],'Пробная копия отключена.',409);
    $payerKey=text($data,'key','Код плательщика',80,true);
    $payer=array_column($file['payers'],null,'key')[$payerKey]??null;
    requireValue((bool)$payer,'Плательщик не найден в этой копии.',404);
    $scope=clinicScope($db,$user,$data['clinic']??null);
    [$lab,$clinic]=$scope;
    requireValue(!$payer['clinic_id']||$payer['clinic_id']===$clinic,'Плательщик уже сопоставлен с другой клиникой.',409);
    foreach ($file['payers'] as $other) {
        requireValue($other['key']===$payerKey||$other['clinic_id']!==$clinic,'Для клиники выбран другой плательщик.',409);
    }
    requireValue(!$payer['posted']&&!query($db,'SELECT 1 FROM clinic_openings WHERE lab_id=? AND clinic_id=?',$scope)->fetchColumn(),
        'Начальный остаток для этой клиники уже перенесён.',409);
    $day=$file['as_of'];
    $today=journalToday();
    $errors=[];
    if ($day>=$today) $errors[]='Для перехода нужен завершённый день.';
    $prior=reconciliation($db,$user,['clinic'=>$clinic,'from'=>$day,'to'=>$day],false,true);
    $current=reconciliation($db,$user,['clinic'=>$clinic,'from'=>$day,'to'=>$today],false,true);
    if ($prior['through_count']) $errors[]='До границы включительно уже есть движения Dental. Перенос задвоит историю.';
    if (query($db,'SELECT 1 FROM finance_period_events WHERE lab_id=? AND clinic_id=? LIMIT 1',$scope)->fetchColumn())
        $errors[]='По клинике уже фиксировали итоги месяца. Начальное сальдо меняет прежнюю сверку.';
    $billed=json_encode($payer['billed'],JSON_THROW_ON_ERROR);
    $overlap=query($db,"SELECT o.number FROM orders o LEFT JOIN trial_work_transfers t ON t.lab_id=o.lab_id AND t.order_id=o.id
        JOIN jsonb_to_recordset(?::jsonb) AS b(number text,\"case\" text,key text)
          ON dental_fold(o.clinic_reference)=dental_fold(b.number) AND b.number<>''
          OR dental_fold(o.case_code)=dental_fold(b.\"case\") OR dental_fold(t.prior_case)=dental_fold(b.\"case\")
          OR (t.source=? AND t.organization=? AND t.external_key=b.key)
        WHERE o.lab_id=? AND o.clinic_id=? ORDER BY o.number LIMIT 1",[$billed,$file['source'],$file['organization'],...$scope])->fetchColumn();
    if ($overlap) $errors[]='Номер или случай уже есть в рабочем наряде № '.$overlap.'. Проверьте прежние начисления.';
    $debt=$credit=0;
    foreach ($payer['lines'] as $i=>&$line) {
        $amount=$line['balance'];
        if ($amount>0) $debt+=$amount;
        else {
            $credit-=$amount;
            $line['reference']='Начальный аванс · пакет № '.$file['batch'].' · строка '.($i+1);
            if (-$amount>1000000000) $errors[]='Аванс превышает лимит одного поступления в 10 млн ₽.';
            requireUnusedReference($db,$scope,$line['reference']);
        }
    }
    unset($line);
    $net=$debt-$credit;
    $difference=(int)$prior['closing']+$net-$payer['control'];
    if ($difference!==0) $errors[]='Итог не совпадает с контрольным сальдо.';
    $target=query($db,'SELECT id,name,inn FROM clinics WHERE lab_id=? AND id=?',$scope)->fetch();
    unset($file['payers']);
    $plan=['batch'=>$file['batch'],'as_of'=>$day,'payer'=>$payer,'target'=>$target,'debt'=>$debt,'credit'=>$credit,
        'balance'=>$net,'existing'=>(int)$prior['closing'],'current'=>(int)$current['closing'],
        'after'=>(int)$current['closing']+$net,'difference'=>$difference,'errors'=>$errors];
    $plan['version']=hash('sha256',json_encode([$scope,$file,$plan,$current,$today],JSON_THROW_ON_ERROR));
    if (!$confirm) return $plan;
    requireValue(!$errors&&hash_equals($plan['version'],text($data,'version','Версия сверки',64,true)),
        'Сверка изменилась или есть расхождения. Повторите проверку.',409);
    requireValue(($data['verified']??false)===true,'Подтвердите сверку клиники и сумм.');
    $reason=text($data,'reason','Основание',500,true);
    query($db,'INSERT INTO clinic_openings(lab_id,clinic_id,batch_number,source,organization,payer_key,as_of,
        balance,version,snapshot,author_id,reason) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
        [...$scope,$file['batch'],$file['source'],$file['organization'],$payerKey,$day,$net,$plan['version'],
            json_encode($plan,JSON_THROW_ON_ERROR),$user['id'],$reason]);
    foreach ($payer['lines'] as $line) {
        $advance=null;
        if ($line['balance']<0) {
            $note='На конец '.(new DateTimeImmutable($day))->format('d.m.Y').' · '.
                ($line['legacy_number']?'Наряд № '.$line['legacy_number'].' · ':'').$line['title'];
            $advance=query($db,'INSERT INTO clinic_advances(lab_id,clinic_id,amount,reference,author_id,note,request_hash)
                VALUES (?,?,?,?,?,?,?) RETURNING id',[...$scope,-$line['balance'],$line['reference'],$user['id'],$note,$plan['version']])->fetchColumn();
        }
        query($db,'INSERT INTO clinic_opening_lines(lab_id,clinic_id,external_key,legacy_number,title,balance,advance_id)
            VALUES (?,?,?,?,?,?,?)',[...$scope,$line['external_key'],$line['legacy_number'],$line['title'],$line['balance'],$advance]);
    }
    return ['clinic'=>$clinic,'balance'=>$net,'batch'=>$file['batch']];
}
