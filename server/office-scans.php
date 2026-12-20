<?php
declare(strict_types=1);
require_once __DIR__.'/clinic-scans.php';

// Keys are immutable per selected File. A slow upload must not repopulate a
// deleted draft, attach to another clinic, or overwrite a newer selection.
function syncOfficeScans(PDO $db,array $scope,array $before,array $after): void {
    $old=$before['scan_keys']??[];
    $keep=$after['scan_keys']??[];
    if ($old) {
        requireValue(isset($after['scan_keys']),'Откройте черновик в обновлённой версии Dental.',409);
        if ($before['clinic']!==$after['clinic'])
            requireValue(!array_intersect($old,$keep),'При смене клиники выберите сканы заново.',409);
    }
    if ($old===$keep) return;
    query($db,"DELETE FROM office_draft_scans WHERE lab_id=? AND author_id=? AND draft_id=?
        AND NOT (scan_key=ANY(CAST(? AS uuid[])))",[...$scope,'{'.implode(',',$keep).'}']);
}

function officeScanTarget(PDO $db,array $user,array $params,string $title,string $format,string $digest,bool $clinic=false): array {
    $key=id($params['scan_key']??null);
    if ($clinic) {
        [$scope,$body]=clinicScanBatch($db,$user,$params,$db->inTransaction());
    } else {
        $scope=[...officeDraftScope($db,$user),id($params['draft_id']??null)];
        $prior=query($db,'SELECT body FROM office_drafts WHERE lab_id=? AND author_id=? AND draft_id=?',$scope)->fetchColumn();
        requireValue((bool)$prior,'Черновик недоступен.',404);
        $body=json_decode($prior,true,12,JSON_THROW_ON_ERROR);
        requireValue(empty($body['clinic_batch'])&&$body['source']==='digital'&&empty($body['pickup'])&&$body['clinic']===($params['clinic']??null)
            &&($body['selection']??null)===id($params['selection']??null),'Состав сканов изменился. Откройте сохранённый черновик.',409);
    }
    requireValue(in_array($key,$body['scan_keys']??[],true),'Состав сканов изменился. Проверьте выбранные файлы.',409);
    $existing=query($db,'SELECT id,scan_key,sha256,title,format FROM office_draft_scans
        WHERE lab_id=? AND author_id=? AND draft_id=? AND (scan_key=? OR (lower(title)=lower(?) AND format=?))',
        [...$scope,$key,$title,$format])->fetch();
    if ($existing) {
        requireValue($existing['scan_key']===$key&&hash_equals($existing['sha256'],$digest)
            &&$existing['title']===$title&&$existing['format']===$format,
            'Скан с таким именем уже сохранён. Уберите его перед заменой.',409);
        return ['id'=>$existing['id'],'duplicate'=>true];
    }
    return ['scope'=>$scope,'key'=>$key,'clinic'=>$body['clinic']];
}

function uploadOfficeScan(PDO $db,array $user,array $params,array $files,bool $clinic=false): array {
    if ($clinic) clinicScanScope($user);
    else manageClinic($user);
    [$path,$size,$format,$title,$digest]=cadUploadInfo($files);
    $target=officeScanTarget($db,$user,$params,$title,$format,$digest,$clinic);
    // Both the first upload and a replay must provide the same viewer data.
    // A clinic submission is not an office draft and never uses this link.
    $preview=[];
    if (!$clinic) {
        $viewer=query($db,'SELECT viewer_enabled FROM labs WHERE id=?',[$user['lab_id']])->fetchColumn();
        $preview=['name'=>$title.'.'.$format,'sha256'=>$viewer?$digest:null];
    }
    if (isset($target['id'])) return $target+$preview;
    cadValidateUpload($db,$user['lab_id'],$target['scope'][2],$path,$format,$size);
    $db->beginTransaction();
    try {
        query($db,'SELECT id FROM labs WHERE id=? FOR UPDATE',[$user['lab_id']]);
        $current=account($db);
        requireValue($current['id']===$user['id']&&$current['lab_id']===$user['lab_id'],'Сменился рабочий кабинет.',403);
        requireSubscriptionWrite($db,$current,$clinic?'clinic-scan-upload':'office-draft-upload',[]);
        $target=officeScanTarget($db,$current,$params,$title,$format,$digest,$clinic);
        if (isset($target['id'])) {
            $db->commit();
            return $target+$preview;
        }
        cadCheckCapacity($db,$user['lab_id'],$target['scope'][2],$size);
        $insert=$db->prepare('INSERT INTO office_draft_scans
            (lab_id,author_id,draft_id,scan_key,clinic_id,title,format,bytes,sha256,payload)
            VALUES (?,?,?,?,?,?,?,?,?,?) RETURNING id');
        foreach ([...$target['scope'],$target['key'],$target['clinic'],$title,$format,$size,$digest] as $i=>$value)
            $insert->bindValue($i+1,$value);
        $stream=fopen($path,'rb');
        requireValue((bool)$stream,'Не удалось прочитать скан.',503);
        try {
            $insert->bindValue(10,$stream,PDO::PARAM_LOB);
            $insert->execute();
            $id=$insert->fetchColumn();
        } finally { if (is_resource($stream)) fclose($stream); }
        $db->commit();
        return ['id'=>$id,'duplicate'=>false]+$preview;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

// A draft is private even from other people who can manage this clinic.
// Check the current selection on every read, including links in another tab.
function downloadOfficeScan(PDO $db,array $user,array $params): never {
    $scope=officeDraftScope($db,$user);
    $row=query($db,"SELECT s.title,s.format,s.bytes,s.sha256,s.payload
        FROM office_draft_scans s JOIN office_drafts d USING(lab_id,author_id,draft_id)
        WHERE s.lab_id=? AND s.author_id=? AND s.draft_id=? AND s.id=?
            AND d.body->>'clinic_batch' IS NULL AND d.body->>'source'='digital'
            AND COALESCE(d.body->>'pickup','')='' AND s.clinic_id=(d.body->>'clinic')::uuid
            AND jsonb_exists(d.body->'scan_keys',s.scan_key::text)",
        [...$scope,id($params['draft']??null),id($params['id']??null)])->fetch();
    requireValue((bool)$row,'Скан недоступен. Проверьте, остался ли он в черновике.',404);
    $input=$row['payload'];
    $hash=hash_init('sha256');
    requireValue(is_resource($input)&&hash_update_stream($hash,$input)===(int)$row['bytes']
        &&hash_equals($row['sha256'],hash_final($hash))&&rewind($input),
        'Не удалось прочитать скан. Прикрепите файл заново.',409);
    $name=$row['title'].'.'.$row['format'];
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="dental-draft.'.$row['format'].'"; filename*=UTF-8\'\''.rawurlencode($name));
    header('Content-Length: '.$row['bytes']);
    fpassthru($input);
    fclose($input);
    exit;
}

function officeRegistrationScans(PDO $db,array $user,array $data): array {
    $scope=[...officeDraftScope($db,$user),id($data['draft_id']??null)];
    $json=query($db,'SELECT body FROM office_drafts WHERE lab_id=? AND author_id=? AND draft_id=? AND revision=? FOR UPDATE',
        [...$scope,id($data['draft_revision']??null)])->fetchColumn();
    requireValue((bool)$json,OFFICE_CONFLICT,409);
    $body=json_decode($json,true,12,JSON_THROW_ON_ERROR);
    requireValue(empty($body['clinic_batch']),OFFICE_CONFLICT,409);
    // The same locked draft covers scans and private price decisions. An
    // older client must not register the order with a decision missing.
    if (isset($body['adjustment'])||isset($data['adjustment'])) {
        requireValue(isset($body['adjustment'],$data['adjustment'])&&
            officeAdjustment($body['adjustment'])===officeAdjustment($data['adjustment'])&&
            ($body['doctor_id']??'')===($data['doctor_id']??''),
            'В черновике другие условия оплаты. Проверьте наряд.',409);
    }
    if (array_column($body['rows'],'one_time')||array_column((array)($data['items']??[]),'one_time')) {
        owner($user);
        $items=$data['items']??[];
        requireValue(is_array($items)&&array_is_list($items)&&count($items)===count($body['rows']),OFFICE_CONFLICT,409);
        foreach ($body['rows'] as $index=>$row) {
            $line=$items[$index];
            requireValue(is_array($line),OFFICE_CONFLICT,409);
            if (!isset($row['one_time'])&&!isset($line['one_time'])) continue;
            requireValue(($row['catalog_id']??null)===($line['catalog_id']??null)
                &&journalOneTimePrices($user,$row,true)===journalOneTimePrices($user,$line,true),
                'Черновик содержит другие разовые цены. Обновите страницу.',409);
        }
    }
    $withoutInput=($data['source']??null)==='none'&&empty($body['pickup'])&&empty($body['file_count'])
        &&empty($body['scan_keys'])&&empty($body['source_url'])&&($body['samples']['mode']??'pending')==='pending';
    requireValue($body['clinic']===($data['clinic']??null)&&($withoutInput||$body['source']===($data['source']??null))
        &&($body['pickup']??'')===($data['pickup']??''),'Проверьте клинику и способ получения исходников.',409);
    // A private sender link is not a checked scan. Never consume a link-only
    // draft silently. Only the files, not the URL, can travel with the order.
    if (isset($body['source_url'])) {
        requireValue(empty($body['link_expired']),'Попросите новую ссылку или уберите истёкшую.',409);
        requireValue(!empty($body['scan_keys'])&&!empty($body['file_count']),
            'Скачайте и прикрепите сканы или уберите ссылку. Черновик сохранён.',409);
    }
    if ($body['source']!=='digital'||!isset($body['scan_keys'])||empty($body['file_count'])) {
        requireValue(empty($data['office_scans']),'Проверьте список сканов перед регистрацией.',409);
        return [];
    }
    requireValue(count($body['scan_keys'])===$body['file_count'],'Прикрепите недостающие файлы или выберите «Прикрепить позже».',409);
    return selectedDraftScans($db,$scope,$body,$data['office_scans']??[]);
}

function selectedDraftScans(PDO $db,array $scope,array $body,mixed $ids): array {
    $rows=query($db,'SELECT id,scan_key,title,format,sha256,bytes,uploaded_at FROM office_draft_scans
        WHERE lab_id=? AND author_id=? AND draft_id=? AND clinic_id=?',[...$scope,$body['clinic']])->fetchAll();
    $byKey=array_column($rows,null,'scan_key');
    $ordered=[];
    foreach ($body['scan_keys'] as $key) {
        requireValue(isset($byKey[$key]),'Дождитесь загрузки всех сканов или уберите недостающие файлы.',409);
        $ordered[]=$byKey[$key];
    }
    requireValue(count($ordered)===$body['file_count']&&array_column($ordered,'id')===$ids,
        'Список сканов изменился. Проверьте вложения перед регистрацией.',409);
    return $ordered;
}

// Store one original at a time, never loading the entire set in PHP. Each
// new version still needs clinical review. The outer transaction owns rollback.
function attachOfficeScans(PDO $db,array $user,string $order,array $scans,array &$written): int {
    $lab=$user['lab_id'];
    $folder=cadPrivatePath().'/'.$lab;
    requireValue(is_dir($folder)||@mkdir($folder,0700)||is_dir($folder),'Хранилище файлов временно недоступно.',503);
    foreach ($scans as $scan) {
        $series=query($db,'INSERT INTO cad_series(lab_id,order_id,title,format,current_version) VALUES(?,?,?,?,1) RETURNING id',
            [$lab,$order,$scan['title'],$scan['format']])->fetchColumn();
        $id=query($db,'INSERT INTO cad_versions(lab_id,series_id,version,bytes,sha256,uploaded_at,author_id)
            VALUES(?,?,1,?,?,?,?) RETURNING id',[$lab,$series,$scan['bytes'],$scan['sha256'],$scan['uploaded_at'],$user['id']])->fetchColumn();
        $path=$folder.'/'.$id;
        $output=@fopen($path,'xb');
        requireValue((bool)$output,'Не удалось перенести сканы. Черновик сохранён.',503);
        $written[]=$path;
        try {
            requireValue(chmod($path,0600),'Хранилище файлов временно недоступно.',503);
            $input=query($db,'SELECT payload FROM office_draft_scans WHERE lab_id=? AND author_id=? AND id=?',
                [$lab,$user['id'],$scan['id']])->fetchColumn();
            requireValue(is_resource($input)&&stream_copy_to_stream($input,$output)===$scan['bytes'],
                'Не удалось сохранить скан. Повторите регистрацию.',503);
            fclose($input);
        } finally { fclose($output); }
        requireValue(hash_file('sha256',$path)===$scan['sha256'],'Файл изменился. Повторите загрузку.',409);
    }
    if (count($scans)>1) notifyOrder($db,$user,$order,'cad_set_uploaded','cad-set-upload:'.$order);
    elseif ($scans) notifyOrder($db,$user,$order,'cad_uploaded','cad-upload:'.$id);
    return count($scans);
}
