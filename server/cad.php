<?php
declare(strict_types=1);

const CAD_FORMATS=['stl','ply','obj'];
const CAD_MAX_BYTES=20971520;
const CAD_ORDER_BYTES=209715200;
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

function cadMayChange(array $order): bool {
    return in_array($order['status'],['new','waiting','accepted','modeling','production','quality'],true);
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

function cadWorkStarted(PDO $db,array $order): bool {
    $scope=[$order['lab_id'],$order['id']];
    return (bool)query($db,'SELECT EXISTS(SELECT 1 FROM operations WHERE lab_id=? AND order_id=?)
        OR EXISTS(SELECT 1 FROM production_tasks WHERE lab_id=? AND order_id=? AND (started_at IS NOT NULL OR finished_at IS NOT NULL))
        OR EXISTS(SELECT 1 FROM operation_timers WHERE lab_id=? AND order_id=?)',[...$scope,...$scope,...$scope])->fetchColumn();
}

function cadPrivatePath(): string {
    return __DIR__.'/private/cad';
}

function cadScannerConfig(): ?array {
    $path=__DIR__.'/private/cad-scanner.ini';
    if (!is_file($path)||!function_exists('proc_open')||!is_executable('/usr/bin/timeout')) return null;
    $settings=parse_ini_file($path);
    if (!is_array($settings)||!is_executable($settings['binary']??'')||!is_dir($settings['certs']??'')
        ||!is_dir($settings['library_path']??'')||!is_dir($settings['database']??'')) return null;
    $database=rtrim($settings['database'],'/');
    foreach(['main','daily'] as $name) {
        $cvd=$database.'/'.$name.'.cvd';
        $cld=$database.'/'.$name.'.cld';
        $signature=is_file($cld)?$cld:$cvd;
        if (!is_file($signature)||($name==='daily'&&filemtime($signature)<time()-14*86400)) return null;
    }
    return $settings;
}

function scanCadMesh(string $path,array $settings): void {
    $root=cadPrivatePath();
    requireValue(is_dir($root)||@mkdir($root,0700)||is_dir($root),'Хранилище файлов временно недоступно.',503);
    $guard=fopen($root.'/scan.lock','c');
    requireValue(is_resource($guard),'Антивирусная проверка недоступна.',503);
    try {
        requireValue(flock($guard,LOCK_EX|LOCK_NB),'Антивирус проверяет другой файл. Повторите загрузку.',503);
        $command=['/usr/bin/timeout','--signal=KILL','45',$settings['binary'],'--database='.$settings['database'],
            '--max-filesize=20M','--max-scansize=25M','--alert-exceeds-max=yes','--scan-archive=no','--no-summary','--infected','--',$path];
        $null=['file','/dev/null','w'];
        $process=proc_open($command,[0=>['file','/dev/null','r'],1=>$null,2=>$null],$pipes,null,
            ['PATH'=>'/usr/bin:/bin','LD_LIBRARY_PATH'=>$settings['library_path'],'CVD_CERTS_DIR'=>$settings['certs']]);
        requireValue(is_resource($process),'Антивирусная проверка недоступна.',503);
        $result=proc_close($process);
        requireValue($result!==1,'Файл не прошёл антивирусную проверку.',422);
        requireValue($result===0,'Антивирусная проверка не завершилась. Повторите загрузку.',503);
    } finally { fclose($guard); }
}

function readCadFiles(PDO $db,array $user,array $params): array {
    $order=cadOrder($db,$user,$params['order']??null);
    $staff=$user['role']==='technician';
    $where=$staff?" AND v.decision='approved' AND v.version=s.current_version":'';
    $rows=query($db,"SELECT s.id,s.title,s.format,s.current_version,v.id AS version_id,v.version,v.bytes,
        v.decision,v.uploaded_at,v.decided_at,v.decision_note,author.name AS uploaded_by, reviewer.name AS decided_by
        FROM cad_series s JOIN cad_versions v ON v.lab_id=s.lab_id AND v.series_id=s.id
        JOIN users author ON author.id=v.author_id LEFT JOIN users reviewer ON reviewer.id=v.decided_by
        WHERE s.lab_id=? AND s.order_id=? $where ORDER BY s.title,v.version DESC",[$user['lab_id'],$order['id']])->fetchAll();
    $canReview=$user['role']==='owner'&&cadMayChange($order);
    $editable=(canManageClinic($user)||$user['role']==='clinic')&&cadMayChange($order);
    return ['files'=>$rows,'can_upload'=>$editable&&cadScannerConfig()!==null,
        'can_review'=>$canReview,'editable'=>$editable,'work_started'=>$canReview&&cadWorkStarted($db,$order)];
}

function uploadCadFile(PDO $db,array $user,array $params,array $files): array {
    requireValue(canManageClinic($user)||$user['role']==='clinic','Загрузка недоступна для этой роли.',403);
    $lab=$user['lab_id'];
    $order=cadOrder($db,$user,$params['order']??null);
    requireValue(cadMayChange($order),'Файлы фиксируются после готовности заказа.',409);
    $file=$files['mesh']??null;
    requireValue(is_array($file)&&($file['error']??null)===UPLOAD_ERR_OK&&is_string($file['tmp_name']??null)
        &&is_uploaded_file($file['tmp_name']),'Выберите один файл до 20 МБ.',422);
    $path=$file['tmp_name'];
    $size=filesize($path);
    requireValue($size>0&&$size<=CAD_MAX_BYTES,'Максимальный размер файла — 20 МБ.',413);
    $name=basename(str_replace('\\','/',(string)$file['name']));
    requireValue(mb_check_encoding($name,'UTF-8')&&mb_strlen($name)<=160&&!preg_match('/[\x00-\x1F\x7F]/',$name),
        'Проверьте имя файла.');
    $format=strtolower(pathinfo($name,PATHINFO_EXTENSION));
    requireValue(in_array($format,CAD_FORMATS,true),'Поддерживаются STL, PLY и OBJ.');
    $requested=text($params,'series','Связанный файл',36);
    $title=text(['title'=>pathinfo($name,PATHINFO_FILENAME)],'title','Имя файла',150,true);
    $digest=hash_file('sha256',$path);
    requireValue(is_string($digest),'Не удалось прочитать файл.',422);
    $series=cadSeries($db,$lab,$order['id'],$requested,$title,$format);
    if ($series&&($existing=cadDuplicate($db,$lab,$series['id'],$digest))) return $existing;
    $settings=cadScannerConfig();
    requireValue($settings!==null,'Загрузка недоступна до подключения антивирусной проверки.',503);
    cadCheckCapacity($db,$lab,$order['id'],$size);
    validateMesh($path,$format,$size);
    scanCadMesh($path,$settings);
    $stored=null;
    $db->beginTransaction();
    try {
        query($db,'SELECT id FROM labs WHERE id=? FOR UPDATE',[$lab]);
        requireValue(cadMayChange(cadOrder($db,$user,$order['id'])),'Файлы фиксируются после готовности заказа.',409);
        $series=cadSeries($db,$lab,$order['id'],$requested,$title,$format);
        if ($series&&($existing=cadDuplicate($db,$lab,$series['id'],$digest))) {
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
        $version=(int)$series['current_version']+1;
        requireValue($version<=20,'У исходника может быть до 20 версий.');
        $id=query($db,'INSERT INTO cad_versions(lab_id,series_id,version,bytes,sha256,author_id)
            VALUES (?,?,?,?,?,?) RETURNING id',[$lab,$series['id'],$version,$size,$digest,$user['id']])->fetchColumn();
        $directory=cadPrivatePath().'/'.$lab;
        requireValue(is_dir($directory)||@mkdir($directory,0700)||is_dir($directory),'Хранилище файлов временно недоступно.',503);
        $stored=$directory.'/'.$id;
        requireValue(move_uploaded_file($path,$stored)&&chmod($stored,0600),'Не удалось сохранить файл.',503);
        query($db,'UPDATE cad_series SET current_version=? WHERE lab_id=? AND id=?',[$version,$lab,$series['id']]);
        notifyOrder($db,$user,$order['id'],'cad_uploaded','cad-upload:'.$id);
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
        COALESCE(sum(v.bytes) FILTER(WHERE s.order_id=?),0) AS order_bytes FROM cad_versions v
        JOIN cad_series s ON s.lab_id=v.lab_id AND s.id=v.series_id WHERE v.lab_id=?',[$order,$lab])->fetch();
    requireValue((int)$volume['order_bytes']+$size<=CAD_ORDER_BYTES&&(int)$volume['lab_bytes']+$size<=CAD_LAB_BYTES,
        'В хранилище исходников достигнут лимит объёма.',413);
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

function cadVersion(PDO $db,array $user,mixed $id): array {
    $row=query($db,'SELECT v.*,s.order_id,s.format,s.title,s.current_version FROM cad_versions v
        JOIN cad_series s ON s.lab_id=v.lab_id AND s.id=v.series_id WHERE v.lab_id=? AND v.id=?',[$user['lab_id'],id($id)])->fetch();
    requireValue((bool)$row,'Файл не найден.',404);
    cadOrder($db,$user,$row['order_id']);
    if ($user['role']==='technician') {
        requireValue($row['decision']==='approved'&&$row['current_version']===$row['version'],'Файл не найден.',404);
    }
    return $row;
}

function decideCadVersion(PDO $db,array $user,array $data): array {
    owner($user);
    $row=cadVersion($db,$user,$data['id']??null);
    requireValue(cadMayChange(cadOrder($db,$user,$row['order_id']))&&$row['current_version']===$row['version']
        &&$row['decision']==='pending','Для решения доступна текущая версия до готовности заказа.',409);
    $decision=text($data,'decision','Решение',16,true);
    requireValue(in_array($decision,['approved','rejected'],true),'Выберите решение.');
    $started=$decision==='approved'&&cadWorkStarted($db,cadOrder($db,$user,$row['order_id']));
    requireValue(!$started||($data['existing_work_confirmed']??false)===true,'Подтвердите проверку начатых работ.');
    $note=text($data,'note','Комментарий к решению',600,$decision==='rejected'||$started);
    query($db,'UPDATE cad_versions SET decision=?,decision_note=?,decided_by=?,decided_at=now() WHERE lab_id=? AND id=?',
        [$decision,$note,$user['id'],$user['lab_id'],$row['id']]);
    notifyOrder($db,$user,$row['order_id'],'cad_'.$decision,'cad-decision:'.$row['id']);
    return ['id'=>$row['id']];
}

function downloadCadFile(PDO $db,array $user,array $params): never {
    $row=cadVersion($db,$user,$params['id']??null);
    $path=cadPrivatePath().'/'.$user['lab_id'].'/'.$row['id'];
    requireValue(is_file($path)&&is_readable($path),'Файл не найден.',404);
    $label=$row['title'].'-v'.$row['version'].'.'.$row['format'];
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="dental-source.'.$row['format'].'"; filename*=UTF-8\'\''.rawurlencode($label));
    header('Content-Length: '.filesize($path));
    readfile($path);
    exit;
}
