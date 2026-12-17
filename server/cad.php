<?php
declare(strict_types=1);
require_once __DIR__.'/cad-status.php';

const CAD_FORMATS=['stl','ply','obj'];
const CAD_MAX_BYTES=104857600;
const CAD_ORDER_BYTES=314572800;
const CAD_LAB_BYTES=1073741824;

function cadOrder(PDO $db,array $user,mixed $id): array {
    $order=visibleOrder($db,$user,$id);
    if ($user['role']==='technician') {
        requireValue((bool)query($db,"SELECT 1 FROM production_tasks t WHERE t.lab_id=? AND t.order_id=?
            AND t.technician_id=? AND t.finished_at IS NULL LIMIT 1",[$user['lab_id'],$order['id'],$user['id']])->fetchColumn()
            &&in_array($order['status'],['accepted','production','quality'],true),'Заказ не найден.',404);
    }
    return $order;
}

function cadMayChange(PDO $db,array $order): bool {
    if (in_array($order['status'],['new','waiting','accepted','modeling','production','quality'],true)) return true;
    return $order['status']==='ready'&&$order['source']==='digital'&&$order['planned_production']
        &&availableDeliveryPositions(orderPositionDelivery($db,$order))!==[];
}

function hasCadFiles(PDO $db,array $order): bool {
    return (bool)query($db,'SELECT 1 FROM cad_series WHERE lab_id=? AND order_id=? LIMIT 1',[$order['lab_id'],$order['id']])->fetchColumn();
}

function digitalSourceReady(PDO $db,array $order): bool {
    return (bool)query($db,'SELECT dental_source_ready(?,?,?)',[$order['lab_id'],$order['id'],$order['digital_source_ref']])->fetchColumn();
}

function requireReviewedCad(PDO $db,array $order): void {
    requireValue(!hasCadFiles($db,$order)||digitalSourceReady($db,$order),'Согласуйте текущие версии на вкладке «Файлы».',409);
}

function requireReviewedCadForItems(PDO $db,array $order,mixed $ids): void {
    if ($order['source']!=='digital') return;
    if (is_array($ids)&&$ids&&count($ids)<=20) {
        $allowed=query($db,"SELECT id::text FROM order_items WHERE lab_id=? AND order_id=?
            AND (input_kind IN ('physical','none') OR NOT dental_cad_blocked(lab_id,order_id,id))",
            [$order['lab_id'],$order['id']])->fetchAll(PDO::FETCH_COLUMN);
        if (!array_filter($ids,fn($item)=>!(is_int($item)||is_string($item))||!in_array((string)$item,$allowed,true))) return;
    }
    requireReviewedCad($db,$order);
}

function cadWorkStarted(PDO $db,array $order): bool {
    $scope=[$order['lab_id'],$order['id']];
    return (bool)query($db,'SELECT EXISTS(SELECT 1 FROM operations WHERE lab_id=? AND order_id=?)
        OR EXISTS(SELECT 1 FROM production_tasks WHERE lab_id=? AND order_id=? AND (started_at IS NOT NULL OR finished_at IS NOT NULL))
        OR EXISTS(SELECT 1 FROM operation_timers WHERE lab_id=? AND order_id=?)',[...$scope,...$scope,...$scope])->fetchColumn();
}

// The same technician can work on two teeth with different approved versions.
// Keep the task/attachment pairs intact until after the task has been selected.
function technicianCadSources(PDO $db,array $user,array $order,?string $task=null): array {
    $args=[$order['digital_source_ref'],$order['lab_id'],$order['id'],$user['id']];
    if ($task!==null) $args[]=$task;
    return query($db,"SELECT source.id,t.id AS task_id,t.name AS operation,
        i.name AS item_name,i.teeth,t.source_snapshot IS NOT NULL AS pinned,
        CASE WHEN t.source_snapshot IS NOT NULL THEN t.source_snapshot->>'reference'
            WHEN dental_item_source_ready(t.lab_id,t.order_id,t.item_id,o.digital_source_ref)
            THEN o.digital_source_ref END AS reference
        FROM production_tasks t
        JOIN orders o ON o.lab_id=t.lab_id AND o.id=t.order_id
        JOIN order_items i ON i.lab_id=t.lab_id AND i.order_id=t.order_id AND i.id=t.item_id
        LEFT JOIN LATERAL (
            SELECT part->>'id' AS id FROM jsonb_array_elements(t.source_snapshot->'versions') part
                WHERE t.source_snapshot IS NOT NULL
            UNION ALL
            SELECT v.id::text FROM dental_item_cad_versions(t.lab_id,t.order_id,t.item_id) v
                WHERE t.source_snapshot IS NULL AND dental_item_source_ready(t.lab_id,t.order_id,t.item_id,?)
        ) source ON true WHERE t.lab_id=? AND t.order_id=? AND t.technician_id=? AND t.finished_at IS NULL
            AND NOT t.outsourced AND i.canceled_at IS NULL AND o.source='digital'
            AND o.status IN ('accepted','modeling','production','quality')
            AND COALESCE(i.input_kind,'digital') IN ('digital','both')".
            ($task===null?'':' AND t.id=?')." ORDER BY i.id,t.position,t.id",$args)->fetchAll();
}

function technicianCadIds(PDO $db,array $user,array $order,?string $task=null): array {
    return array_values(array_unique(array_filter(array_column(technicianCadSources($db,$user,$order,$task),'id'))));
}

function pinTaskDigitalSource(PDO $db,array $order,array $task): void {
    if ($order['source']!=='digital'||in_array($task['input_kind']??null,['physical','none'],true)||$task['source_snapshot']!==null) return;
    $versions=query($db,'SELECT * FROM dental_item_cad_versions(?,?,?)',
        [$order['lab_id'],$order['id'],$task['item_id']])->fetchAll();
    $snapshot=['versions'=>$versions,'reference'=>$versions===[]?$order['digital_source_ref']:null];
    query($db,'UPDATE production_tasks SET source_snapshot=?::jsonb WHERE lab_id=? AND id=? AND source_snapshot IS NULL',
        [json_encode($snapshot,JSON_THROW_ON_ERROR),$order['lab_id'],$task['id']]);
}

function cadReviewPositions(PDO $db,array $order): array {
    return query($db,'SELECT i.id::text AS id,i.name,i.teeth,i.quality_checked_at,
        EXISTS(SELECT 1 FROM delivery_items d WHERE d.lab_id=i.lab_id AND d.order_id=i.order_id AND d.item_id=i.id
            AND d.released_at IS NULL) OR EXISTS(SELECT 1 FROM dental_open_fitting_items f WHERE f.lab_id=i.lab_id
            AND f.order_id=i.order_id AND f.item_id=i.id AND f.status<>\'planned\') OR EXISTS(SELECT 1 FROM order_handoff_items c
            WHERE c.lab_id=i.lab_id AND c.order_id=i.order_id AND c.item_id=i.id) AS assigned_delivery
        FROM order_items i WHERE i.lab_id=? AND i.order_id=? AND COALESCE(i.input_kind,\'digital\') IN (\'digital\',\'both\') AND i.canceled_at IS NULL
        ORDER BY i.id',[$order['lab_id'],$order['id']])->fetchAll();
}

function cadAffectedItems(array $positions,mixed $selected,bool $required): array {
    $editable=array_column(array_filter($positions,static fn(array $item): bool=>!$item['assigned_delivery']),'id');
    if ($editable===[]&&$positions!==[])
        throw new RequestError('Позиции уже включены в доставку или переданы на примерку. Проверьте статус выдачи и возврата.',409);
    if (!$required) return $editable;
    requireValue(is_array($selected)&&array_is_list($selected)&&count($selected)>0&&count($selected)<=count($positions),
        'Укажите позиции, которых касается новая версия.');
    foreach($selected as $item) requireValue(is_string($item)||is_int($item),'Проверьте выбранные позиции.');
    $ids=array_map('strval',$selected);
    requireValue(count(array_unique($ids))===count($ids)&&!array_diff($ids,$editable),
        'Выбирайте позиции без действующей доставки. Для переданных работ оформите переделку.',409);
    return $ids;
}

function applyCadToPositions(PDO $db,array $order,array $version,array $targets): void {
    if ($targets===[]) return;
    $scope=[$order['lab_id'],$order['id']];
    $selected='{'.implode(',',$targets).'}';
    $older=query($db,"SELECT id FROM cad_versions WHERE lab_id=? AND series_id=? AND version<? AND decision='approved'
        ORDER BY version DESC LIMIT 1",[$order['lab_id'],$version['series_id'],$version['version']])->fetchColumn()?:null;
    query($db,'INSERT INTO cad_item_sources(lab_id,order_id,item_id,series_id,version_id)
        SELECT lab_id,order_id,id,?::uuid,CASE WHEN id=ANY(?::bigint[]) THEN ?::uuid ELSE ?::uuid END
        FROM order_items WHERE lab_id=? AND order_id=?
        ON CONFLICT(lab_id,item_id,series_id) DO UPDATE SET version_id=excluded.version_id
        WHERE cad_item_sources.item_id=ANY(?::bigint[])',
        [$version['series_id'],$selected,$version['id'],$older,...$scope,$selected]);
    query($db,'UPDATE order_items SET quality_checked_at=NULL,quality_checked_by=NULL
        WHERE lab_id=? AND order_id=? AND id=ANY(?::bigint[])', [...$scope,$selected]);
    syncPositionDeliveryDraft($db,$order);
}

function cadPrivatePath(): string {
    return __DIR__.'/private/cad';
}

require_once __DIR__.'/cad-health.php';

function scanCadMesh(string $path,array $settings): void {
    $root=cadPrivatePath();
    requireValue(is_dir($root)||@mkdir($root,0700)||is_dir($root),'Хранилище файлов временно недоступно.',503);
    $guard=fopen($root.'/scan.lock','c');
    requireValue(is_resource($guard),'Антивирусная проверка недоступна.',503);
    try {
        requireValue(flock($guard,LOCK_EX|LOCK_NB),'Антивирус проверяет другой файл. Повторите загрузку.',503);
        $command=['/usr/bin/timeout','--signal=KILL','45',$settings['binary'],'--database='.$settings['database'],
            '--max-filesize=100M','--max-scansize=105M','--alert-exceeds-max=yes','--scan-archive=no','--no-summary','--infected','--',$path];
        $null=['file','/dev/null','w'];
        $process=proc_open($command,[0=>['file','/dev/null','r'],1=>$null,2=>$null],$pipes,null,
            ['PATH'=>'/usr/bin:/bin','LD_LIBRARY_PATH'=>$settings['library_path'],'CVD_CERTS_DIR'=>$settings['certs']]);
        requireValue(is_resource($process),'Антивирусная проверка недоступна.',503);
        $result=proc_close($process);
        requireValue($result!==1,'Файл не прошёл антивирусную проверку.',422);
        requireValue($result===0,'Антивирусная проверка не завершилась. Повторите загрузку.',503);
    } finally { fclose($guard); }
}

// A batch decision is only for the first, untouched set of digital inputs.
// The review screen and the write path use the same snapshot. A replacement,
// partial review or a change to the work must bring the owner back to the files.
function cadFirstReview(array $order,array $rows,array $positions): ?string {
    if ($order['source']!=='digital'||!in_array($order['status'],['new','waiting','accepted'],true)
        ||$order['production_paused_at']||!empty($order['digital_source_ref'])
        ||count($rows)<2||count($rows)>20||!$positions) return null;
    foreach ($positions as $item) {
        if ($item['assigned_delivery']||$item['quality_checked_at']) return null;
    }
    $files=[];
    foreach ($rows as $row) {
        if ($row['version']!==1||$row['current_version']!==1||$row['decision']!=='pending'
            ||$row['review_items']!==null||$row['set_author']!==$rows[0]['set_author']) return null;
        $files[]=[$row['version_id'],$row['sha256'],$row['title'],$row['format']];
    }
    return hash('sha256',json_encode([$order['lab_id'],$order['id'],$order['status'],$order['clinic_id'],
        $order['doctor_id'],$order['planned_production'],$positions,$files],JSON_THROW_ON_ERROR));
}

function readCadFiles(PDO $db,array $user,array $params): array {
    $order=cadOrder($db,$user,$params['order']??null);
    $staff=$user['role']==='technician';
    $scope=[$user['lab_id'],$order['id']];
    $where='';
    $task=isset($params['task'])?id($params['task']):null;
    $context=[];
    $uses=[];
    if ($task!==null) requireValue($staff,'Задание не найдено.',404);
    if ($staff) {
        $sources=technicianCadSources($db,$user,$order,$task);
        if ($task!==null) {
            requireValue((bool)$sources,'Задание больше не доступно. Обновите список заданий.',404);
            $context=['task_source'=>['pinned'=>$sources[0]['pinned'],'reference'=>$sources[0]['id']?null:$sources[0]['reference']]];
        }
        foreach ($sources as $source) {
            if ($source['id']===null) continue;
            $uses[$source['id']][]=array_intersect_key($source,array_flip(['task_id','item_name','teeth','operation','pinned']));
        }
        $where=" AND v.decision='approved' AND v.id=ANY(?::uuid[])";
        $scope[]='{'.implode(',',array_keys($uses)).'}';
    }
    $viewer=($staff||canManageClinic($user))&&(bool)query($db,'SELECT viewer_enabled FROM labs WHERE id=?',[$user['lab_id']])->fetchColumn();
    $rows=query($db,"SELECT s.id,s.title,s.format,s.current_version,s.incoming_id,v.id AS version_id,v.version,v.bytes,v.sha256,
        v.decision,v.uploaded_at,v.decided_at,v.decision_note,v.applied_items,author.name AS uploaded_by, reviewer.name AS decided_by,
        v.review_items,v.scoped_at,v.scope_note,scoper.name AS scoped_by,v.author_id AS set_author,
        EXISTS(SELECT 1 FROM cad_versions prev WHERE prev.lab_id=v.lab_id AND prev.series_id=v.series_id
            AND prev.version<v.version AND prev.decision='approved') AS has_previous
        FROM cad_series s JOIN cad_versions v ON v.lab_id=s.lab_id AND v.series_id=s.id
        LEFT JOIN users scoper ON scoper.lab_id=v.lab_id AND scoper.id=v.scoped_by
        JOIN users author ON author.id=v.author_id LEFT JOIN users reviewer ON reviewer.id=v.decided_by
        WHERE s.lab_id=? AND s.order_id=? $where ORDER BY s.title,s.id,v.version DESC",$scope)->fetchAll();
    $editable=(canManageClinic($user)||$user['role']==='clinic')&&cadMayChange($db,$order);
    $canReview=$user['role']==='owner'&&$editable;
    $started=$canReview&&cadWorkStarted($db,$order);
    $positions=!$staff&&$order['planned_production']?cadReviewPositions($db,$order):null;
    $reviewSet=$canReview&&!$started&&count($rows)>1?
        cadFirstReview($order,$rows,$positions??cadReviewPositions($db,$order)):null;
    $scopeAllowed=$canReview&&$order['source']==='digital'&&$positions&&$order['handover_mode']&&journalPilot($db,$user);
    $names=[];
    foreach($positions??[] as $item) $names[$item['id']]=$item['name'].($item['teeth']?' · '.$item['teeth']:'');
    $selectable=$started;
    foreach($rows as &$row) {
        $pending=$row['decision']==='pending'&&$row['current_version']===$row['version'];
        $row['can_delete']=canManageClinic($user)&&$editable&&$pending&&$row['incoming_id']===null;
        unset($row['incoming_id']);
        $row['can_scope']=$scopeAllowed&&$pending&&$row['has_previous']&&$row['review_items']===null;
        if ($canReview&&$pending&&($row['can_scope']||$row['review_items']!==null)) $selectable=true;
        if (canManageClinic($user)&&$row['review_items']!==null) {
            $row['review_items']=json_decode($row['review_items'],true,16,JSON_THROW_ON_ERROR);
            $row['scope_names']=array_map(fn($id)=>$names[$id]??'Позиция '.$id,$row['review_items']);
        } else unset($row['review_items'],$row['scoped_at'],$row['scope_note'],$row['scoped_by']);
        unset($row['has_previous'],$row['set_author']);
        if (!$staff&&$row['applied_items']!==null) {
            $ids=json_decode($row['applied_items'],true,16,JSON_THROW_ON_ERROR);
            $row['affected_names']=array_map(static fn(string $id): string=>$names[$id]??'Позиция '.$id,$ids);
        }
        unset($row['applied_items']);
        if ($staff) $row['assignments']=$uses[$row['version_id']];
        if (!$viewer) unset($row['sha256']);
    }
    unset($row);
    return $context+($reviewSet===null?[]:['review_set'=>$reviewSet])+['files'=>$rows,'viewer'=>$viewer,'can_upload'=>$editable&&cadScannerConfig()!==null,
        'can_review'=>$canReview,'editable'=>$editable,'work_started'=>$started,
        'review_positions'=>$selectable?$positions:null]+(canManageClinic($user)&&journalPilot($db,$user)?
            ['projects'=>dentalProjectHistory($db,$order),'project_clinic'=>$order['clinic_id']]:[]);
}

function cadUploadInfo(array $files): array {
    $file=$files['mesh']??null;
    requireValue(is_array($file)&&($file['error']??null)===UPLOAD_ERR_OK&&is_string($file['tmp_name']??null)
        &&is_uploaded_file($file['tmp_name']),'Выберите один файл до 100 МБ.',422);
    $path=$file['tmp_name'];
    $size=filesize($path);
    requireValue($size>0&&$size<=CAD_MAX_BYTES,'Максимальный размер файла — 100 МБ.',413);
    $name=basename(str_replace('\\','/',(string)$file['name']));
    requireValue(mb_check_encoding($name,'UTF-8')&&mb_strlen($name)<=160&&!preg_match('/[\x00-\x1F\x7F]/',$name),
        'Проверьте имя файла.');
    $format=strtolower(pathinfo($name,PATHINFO_EXTENSION));
    requireValue(in_array($format,CAD_FORMATS,true),'Поддерживаются STL, PLY и OBJ.');
    $title=text(['title'=>pathinfo($name,PATHINFO_FILENAME)],'title','Имя файла',150,true);
    $digest=hash_file('sha256',$path);
    requireValue(is_string($digest),'Не удалось прочитать файл.',422);
    return [$path,$size,$format,$title,$digest];
}

// A closed/offline clinic tab may not deliver its discard request. Remove
// expired batches before charging any subsequent scan against lab storage.
function expireClinicScans(PDO $db,string $lab): void {
    query($db,"DELETE FROM office_drafts WHERE lab_id=? AND body->>'clinic_batch'='true'
        AND updated_at<=now()-interval '24 hours'",[$lab]);
}

function cadValidateUpload(PDO $db,string $lab,string $scope,string $path,string $format,int $size): void {
    $settings=cadScannerConfig();
    requireValue($settings!==null,'Проверка файлов временно недоступна. Сообщите владельцу лаборатории.',503);
    expireClinicScans($db,$lab);
    cadCheckCapacity($db,$lab,$scope,$size);
    validateMesh($path,$format,$size);
    scanCadMesh($path,$settings);
    requireValue(cadScannerConfig()!==null,'Срок действия базы истёк. Повторите загрузку после обновления.',503);
}

function cadStoreVersion(PDO $db,array $user,array $series,string $path,int $size,string $digest,?string &$stored): array {
    $lab=$user['lab_id'];
    $version=(int)$series['current_version']+1;
    requireValue($version<=20,'У исходника может быть до 20 версий.');
    $id=query($db,'INSERT INTO cad_versions(lab_id,series_id,version,bytes,sha256,author_id)
        VALUES (?,?,?,?,?,?) RETURNING id',[$lab,$series['id'],$version,$size,$digest,$user['id']])->fetchColumn();
    $directory=cadPrivatePath().'/'.$lab;
    requireValue(is_dir($directory)||@mkdir($directory,0700)||is_dir($directory),'Хранилище файлов временно недоступно.',503);
    $stored=$directory.'/'.$id;
    requireValue(move_uploaded_file($path,$stored)&&chmod($stored,0600),'Не удалось сохранить файл.',503);
    query($db,'UPDATE cad_series SET current_version=? WHERE lab_id=? AND id=?',[$version,$lab,$series['id']]);
    return [$id,$version];
}

// A correction belongs to the rejected series even if the filename changed.
// Check again under the lab lock after scanning. A lost response may be retried
// with the same bytes, but a stale form must not supersede a newer upload.
function cadUploadTarget(PDO $db,string $lab,array|false $series,string $digest,?string $replaces): array|false {
    $same=$series?cadDuplicate($db,$lab,$series['id'],$digest):false;
    if ($replaces===null) return $same;
    requireValue((bool)$series,'Выберите исходник, который нужно заменить.',422);
    $version=query($db,"SELECT version FROM cad_versions WHERE lab_id=? AND series_id=? AND id=? AND decision='rejected'",
        [$lab,$series['id'],$replaces])->fetchColumn();
    requireValue($version!==false,'Отклонённый скан не найден в этом заказе. Обновите список файлов.',409);
    if ($same&&$same['version']===$series['current_version']&&$same['version']===$version+1) return $same;
    requireValue($version===$series['current_version'],'Другой сотрудник уже загрузил замену. Обновите список файлов.',409);
    requireValue(!$same,'Этот файл уже отклонён. Выберите исправленный скан.',409);
    return false;
}

function uploadCadFile(PDO $db,array $user,array $params,array $files): array {
    requireValue(canManageClinic($user)||$user['role']==='clinic','Загрузка недоступна для этой роли.',403);
    $lab=$user['lab_id'];
    $order=cadOrder($db,$user,$params['order']??null);
    requireValue(cadMayChange($db,$order),'В заказе нет позиций, доступных для изменения исходника.',409);
    [$path,$size,$format,$title,$digest]=cadUploadInfo($files);
    $requested=text($params,'series','Связанный файл',36);
    $replaces=isset($params['replaces'])?id($params['replaces']):null;
    requireValue(!$replaces||$requested!=='','Укажите исходник для замены.');
    $series=cadSeries($db,$lab,$order['id'],$requested,$title,$format);
    if ($existing=cadUploadTarget($db,$lab,$series,$digest,$replaces)) return $existing;
    cadValidateUpload($db,$lab,$order['id'],$path,$format,$size);
    $stored=null;
    $db->beginTransaction();
    try {
        query($db,'SELECT id FROM labs WHERE id=? FOR UPDATE',[$lab]);
        requireSubscriptionWrite($db,$user,'cad-upload',[]);
        requireValue(cadMayChange($db,cadOrder($db,$user,$order['id'])),
            'В заказе нет позиций, доступных для изменения исходника.',409);
        $series=cadSeries($db,$lab,$order['id'],$requested,$title,$format);
        if ($existing=cadUploadTarget($db,$lab,$series,$digest,$replaces)) {
            $db->commit();
            return $existing;
        }
        cadCheckCapacity($db,$lab,$order['id'],$size);
        if (!$series) {
            requireValue((int)query($db,'SELECT count(*) FROM cad_series WHERE lab_id=? AND order_id=?',[$lab,$order['id']])->fetchColumn()<20,
                'К заказу можно приложить до 20 исходников.');
            $series=query($db,'INSERT INTO cad_series(lab_id,order_id,title,format) VALUES (?,?,?,?) RETURNING *',
                [$lab,$order['id'],$title,$format])->fetch();
        }
        [$id,$version]=cadStoreVersion($db,$user,$series,$path,$size,$digest,$stored);
        notifyOrder($db,$user,$order['id'],'cad_uploaded','cad-upload:'.$id);
        syncOrderWaits($db,$lab);
    } catch (Throwable $failure) {
        $db->rollBack();
        if ($stored&&is_file($stored)) unlink($stored);
        throw $failure;
    }
    $db->commit();
    return ['id'=>$id,'version'=>$version];
}

function cadCheckCapacity(PDO $db,string $lab,string $order,int $size): void {
    $volume=query($db,'SELECT COALESCE(sum(v.bytes),0) AS lab_bytes,
        COALESCE(sum(v.bytes) FILTER(WHERE COALESCE(s.order_id,s.incoming_id)=?),0) AS order_bytes FROM cad_versions v
        JOIN cad_series s ON s.lab_id=v.lab_id AND s.id=v.series_id WHERE v.lab_id=?',[$order,$lab])->fetch();
    $drafts=query($db,'SELECT COALESCE(sum(bytes),0) AS lab_bytes,COALESCE(sum(bytes) FILTER(WHERE draft_id=?),0) AS order_bytes
        FROM office_draft_scans WHERE lab_id=?',[$order,$lab])->fetch();
    requireValue((int)$volume['order_bytes']+(int)$drafts['order_bytes']+$size<=CAD_ORDER_BYTES,
        'В этот комплект можно загрузить до 300 МБ сканов.',413);
    requireValue((int)$volume['lab_bytes']+(int)$drafts['lab_bytes']+$size<=CAD_LAB_BYTES,
        'В хранилище исходников лаборатории достигнут лимит объёма.',413);
}

function cadSeries(PDO $db,string $lab,string $order,string $requested,string $title,string $format): array|false {
    if ($requested!=='') {
        $series=query($db,'SELECT * FROM cad_series WHERE lab_id=? AND order_id=? AND id=?',[$lab,$order,id($requested)])->fetch();
        requireValue((bool)$series,'Исходник не найден.',404);
        requireValue($series['format']===$format,'Новая версия должна быть в том же формате.');
        return $series;
    }
    return query($db,'SELECT * FROM cad_series WHERE lab_id=? AND order_id=? AND lower(title)=lower(?) AND format=?',
        [$lab,$order,$title,$format])->fetch();
}

function cadDuplicate(PDO $db,string $lab,string $series,string $digest): array|false {
    return query($db,'SELECT id,version FROM cad_versions WHERE lab_id=? AND series_id=? AND sha256=?',[$lab,$series,$digest])->fetch();
}

function cadVersion(PDO $db,array $user,mixed $id,?string $task=null): array {
    if ($task!==null) requireValue($user['role']==='technician','Файл не найден.',404);
    $row=query($db,'SELECT v.*,s.order_id,s.format,s.title,s.current_version FROM cad_versions v
        JOIN cad_series s ON s.lab_id=v.lab_id AND s.id=v.series_id WHERE s.order_id IS NOT NULL AND v.lab_id=? AND v.id=?',[$user['lab_id'],id($id)])->fetch();
    requireValue((bool)$row,'Файл не найден.',404);
    $order=cadOrder($db,$user,$row['order_id']);
    if ($user['role']==='controller') requireControllerSource($db,$user,$row);
    if ($user['role']==='technician') {
        requireValue($row['decision']==='approved'&&in_array($row['id'],technicianCadIds($db,$user,$order,$task),true),'Файл не найден.',404);
    }
    return $row;
}

// Narrow a replacement once. Approval may not silently change which units
// continued on the preceding version while the replacement was pending.
function deleteCadUpload(PDO $db,array $user,array $data): array {
    manageClinic($user);
    requireValue(($data['confirmed']??false)===true,'Подтвердите удаление файла.');
    $order=cadOrder($db,$user,$data['order']??null);
    $version=cadVersion($db,$user,$data['id']??null);
    requireValue($version['order_id']===$order['id'],'Файл не найден в наряде.',404);
    $scope=[$user['lab_id'],$version['series_id']];
    $series=query($db,'SELECT incoming_id,current_version FROM cad_series WHERE lab_id=? AND id=? FOR UPDATE',$scope)->fetch();
    requireValue($series&&$series['incoming_id']===null&&$version['decision']==='pending'
        &&$version['version']===$series['current_version']&&cadMayChange($db,$order),
        'Удалить можно только текущую версию на проверке, загруженную в наряд.',409);
    query($db,'DELETE FROM cad_versions WHERE lab_id=? AND series_id=? AND id=?',[...$scope,$version['id']]);
    $prior=query($db,'SELECT max(version) FROM cad_versions WHERE lab_id=? AND series_id=?',$scope)->fetchColumn();
    if ($prior===null) query($db,'DELETE FROM cad_series WHERE lab_id=? AND id=?',$scope);
    else query($db,'UPDATE cad_series SET current_version=? WHERE lab_id=? AND id=?',[$prior,...$scope]);
    return ['id'=>$version['id']];
}

function scopeCadReview(PDO $db,array $user,array $data): array {
    owner($user);
    $v=cadVersion($db,$user,$data['id']??null);
    $order=cadOrder($db,$user,$v['order_id']);
    requireValue($order['source']==='digital'&&$order['planned_production']&&$order['handover_mode']
        &&journalPilot($db,$user)&&cadMayChange($db,$order),'Уточнение доступно для цифровых изделий активного наряда.',409);
    requireActiveProduction($order);
    requireValue($v['current_version']===$v['version']&&$v['decision']==='pending'&&$v['review_items']===null,
        'Версию или состав уже изменили. Обновите список файлов.',409);
    requireValue(($data['confirmed']??false)===true,'Подтвердите состав замены.');
    $reason=text($data,'note','Основание выбора изделий',600,true);
    $ids=cadAffectedItems(cadReviewPositions($db,$order),$data['item_ids']??null,true);
    $args=[$user['lab_id'],$order['id']];
    $changed=query($db,"UPDATE cad_versions v SET review_items=?::jsonb,scoped_at=statement_timestamp(),scoped_by=?,scope_note=?
        WHERE v.lab_id=? AND v.id=? AND v.decision='pending' AND v.review_items IS NULL
        AND EXISTS(SELECT 1 FROM cad_versions p WHERE p.series_id=v.series_id AND p.lab_id=v.lab_id
            AND p.version<v.version AND p.decision='approved')",
        [json_encode($ids,JSON_THROW_ON_ERROR),$user['id'],$reason,$user['lab_id'],$v['id']]);
    requireValue($changed->rowCount()===1,'Сначала согласуйте базовую версию исходника.',409);
    // Keep an existing pause and any real equipment occupation intact.
    $paused=query($db,"INSERT INTO production_task_pauses(lab_id,order_id,task_id,reason,paused_by,order_pause_offset)
        SELECT t.lab_id,t.order_id,t.id,?,?,o.production_pause_total FROM production_tasks t
        JOIN orders o ON o.lab_id=t.lab_id AND o.id=t.order_id
        WHERE t.lab_id=? AND t.order_id=? AND t.item_id=ANY(?::bigint[])
        AND t.started_at IS NOT NULL AND t.finished_at IS NULL AND NOT EXISTS (
            SELECT 1 FROM production_task_pauses p WHERE p.lab_id=t.lab_id AND p.task_id=t.id AND p.ended_at IS NULL)",
        ['Согласование CAD · '.mb_substr($v['title'],0,180).' · версия '.$v['version'],$user['id'],...$args,'{'.implode(',',$ids).'}']);
    return ['id'=>$v['id'],'item_ids'=>$ids,'paused'=>$paused->rowCount()];
}

function approveFirstCadSet(PDO $db,array $user,array $data): array {
    owner($user);
    requireValue(($data['confirmed']??false)===true,'Подтвердите проверку каждого скана.');
    $revision=text($data,'review_set','Комплект сканов',64,true);
    // writeWorkspace holds the same lab lock as uploads and technician starts.
    // Never use the submitted file list as authority, even after a retry.
    $order=cadOrder($db,$user,$data['order']??null);
    $snapshot=readCadFiles($db,$user,['order'=>$order['id']]);
    requireValue(isset($snapshot['review_set'])&&hash_equals($snapshot['review_set'],$revision),
        'Файлы или работы изменились. Обновите список и проверьте сканы заново.',409);
    $approved=[];
    foreach ($snapshot['files'] as $file) {
        $approved[]=decideCadVersion($db,$user,['id'=>$file['version_id'],'decision'=>'approved'],false)['id'];
    }
    notifyScanVerified($db,$order);
    notifyOrder($db,$user,$order['id'],'cad_set_approved','cad-set:'.$revision);
    return ['id'=>$order['id'],'approved'=>$approved];
}

function decideCadVersion(PDO $db,array $user,array $data,bool $notify=true): array {
    owner($user);
    $row=cadVersion($db,$user,$data['id']??null);
    $order=cadOrder($db,$user,$row['order_id']);
    requireValue(cadMayChange($db,$order)&&$row['current_version']===$row['version']
        &&$row['decision']==='pending','Согласование доступно для текущей версии и позиций без назначенной доставки.',409);
    $decision=text($data,'decision','Решение',16,true);
    requireValue(in_array($decision,['approved','rejected'],true),'Выберите решение.');
    requireValue(($data['scoped_at']??null)===$row['scoped_at'],'Изменился состав замены. Обновите список файлов.',409);
    $scope=$row['review_items']===null?null:json_decode($row['review_items'],true,16,JSON_THROW_ON_ERROR);
    $started=$decision==='approved'&&cadWorkStarted($db,$order);
    requireValue(!$started||($data['existing_work_confirmed']??false)===true,'Подтвердите проверку начатых работ.');
    $note=text($data,'note','Комментарий к решению',600,$decision==='rejected'||$started);
    $targets=null;
    if ($decision==='approved'&&$order['planned_production']) {
        $targets=cadAffectedItems(cadReviewPositions($db,$order),$data['item_ids']??null,$started||$scope!==null);
        requireValue($scope===null||(count($targets)===count($scope)&&!array_diff($targets,$scope)),
            'Состав замены уже зафиксирован. Проверьте изделия.',409);
    }
    query($db,'UPDATE cad_versions SET decision=?,decision_note=?,decided_by=?,decided_at=now(),applied_items=?::jsonb WHERE lab_id=? AND id=?',
        [$decision,$note,$user['id'],$targets===null?null:json_encode($targets,JSON_THROW_ON_ERROR),$user['lab_id'],$row['id']]);
    if ($targets!==null) {
        applyCadToPositions($db,$order,$row,$targets);
        if ($order['status']==='ready'&&$targets!==[]) {
            query($db,'UPDATE orders SET quality_checked_at=NULL,quality_checked_by=NULL WHERE lab_id=? AND id=?',
                [$order['lab_id'],$order['id']]);
            productionStatus($db,$user,$order,'quality');
        }
    }
    if ($scope!==null&&$decision==='rejected'&&$order['handover_mode']==='delivery') syncPositionDeliveryDraft($db,$order);
    if ($notify) {
        if ($decision==='approved') notifyScanVerified($db,$order,$targets);
        notifyOrder($db,$user,$row['order_id'],'cad_'.$decision,'cad-decision:'.$row['id']);
    }
    return ['id'=>$row['id']];
}

function downloadCadFile(PDO $db,array $user,array $params): never {
    $row=cadVersion($db,$user,$params['id']??null,isset($params['task'])?id($params['task']):null);
    serveCadVersion($user,$row);
}

function serveCadVersion(array $user,array $row): never {
    $path=cadPrivatePath().'/'.$user['lab_id'].'/'.$row['id'];
    requireValue(is_file($path)&&is_readable($path),'Файл не найден.',404);
    $label=$row['title'].'-v'.$row['version'].'.'.$row['format'];
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="dental-source.'.$row['format'].'"; filename*=UTF-8\'\''.rawurlencode($label));
    header('Content-Length: '.filesize($path));
    readfile($path);
    exit;
}
