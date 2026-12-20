<?php
declare(strict_types=1);

const QUALITY_MESH_ROLES=['restoration','upper','lower','antagonist','bite','scan'];
const QUALITY_MODEL_FRAME='dentalcad-scene-v2';

function qualityModelScope(PDO $db,array $user,array $params,bool $write=false): array {
    $scope=[$user['lab_id'],id($params['order']??null),inspectionId($params['item']??null)];
    if ($user['role']==='controller'&&!$write) {
        $allowed=query($db,'SELECT 1 '.PENDING_INSPECTION.' AND o.id=? AND i.id::text=?',$scope)->fetchColumn();
    } elseif (in_array($user['role'],['owner','administrator','technician'],true)) {
        $allowed=query($db,"SELECT 1 FROM order_items i JOIN orders o ON o.lab_id=i.lab_id AND o.id=i.order_id
            WHERE i.lab_id=? AND i.order_id=? AND i.id::text=? AND i.canceled_at IS NULL".
            ($write?" AND o.status IN ('accepted','production','quality') AND i.quality_checked_at IS NULL":"").
            ($user['role']==='technician'?" AND EXISTS (SELECT 1 FROM production_tasks t
                WHERE t.lab_id=i.lab_id AND t.order_id=i.order_id AND t.item_id=i.id AND t.technician_id=? AND NOT t.outsourced)":""),
            $user['role']==='technician'?[...$scope,$user['id']]:$scope)->fetchColumn();
    } else $allowed=false;
    requireValue((bool)$allowed,'Комплект для этого изделия недоступен.',404);
    return $scope;
}

function qualityModelCurrent(PDO $db,array $scope): ?array {
    $set=query($db,'SELECT id,design,basis_task,published_at FROM quality_model_sets
        WHERE lab_id=? AND order_id=? AND item_id=? AND published_at IS NOT NULL
        ORDER BY published_at DESC,id DESC LIMIT 1',$scope)->fetch();
    if (!$set) return null;
    $set['files']=query($db,"SELECT v.id AS version_id,s.title,s.format,v.version,v.bytes,v.sha256,
        s.quality_layer::text AS layer FROM cad_series s JOIN cad_versions v ON v.lab_id=s.lab_id AND v.series_id=s.id
        WHERE s.lab_id=? AND s.quality_set_id=? ORDER BY CASE s.quality_layer->>'role' WHEN 'restoration' THEN 0
            WHEN 'upper' THEN 1 WHEN 'lower' THEN 2 WHEN 'antagonist' THEN 3 WHEN 'bite' THEN 4 ELSE 5 END,s.title,v.id",
        [$scope[0],$set['id']])->fetchAll();
    foreach ($set['files'] as &$file) $file['layer']=json_decode($file['layer'],true,8,JSON_THROW_ON_ERROR);
    return $set;
}

function qualityModelTransform(mixed $matrix): array {
    requireValue(is_array($matrix)&&array_is_list($matrix)&&count($matrix)===16,'Проверьте матрицу совмещения.');
    foreach ($matrix as $number) requireValue((is_int($number)||is_float($number))&&is_finite($number)&&abs($number)<100000,
        'Проверьте координаты совмещения.');
    [$a,$b,$c,$w0,$d,$e,$f,$w1,$g,$h,$k,$w2,,,,$w]=array_map('floatval',$matrix);
    $det=$a*($e*$k-$f*$h)-$d*($b*$k-$c*$h)+$g*($b*$f-$c*$e);
    requireValue(max(abs($w0),abs($w1),abs($w2),abs($w-1))<=1e-8&&abs($det-1)<=5e-5&&
        max(abs($a*$d+$b*$e+$c*$f),abs($d*$g+$e*$h+$f*$k),abs($a*$g+$b*$h+$c*$k))<=5e-5,
        'В комплекте есть неподдерживаемое преобразование.');
    foreach ([[$a,$b,$c],[$d,$e,$f],[$g,$h,$k]] as [$x,$y,$z])
        requireValue(abs($x*$x+$y*$y+$z*$z-1)<=5e-5,'В комплекте есть неподдерживаемое преобразование.');
    return $matrix;
}

function qualityModelLayer(string $role,array $params): string {
    requireValue(($params['frame']??null)===QUALITY_MODEL_FRAME,'Обновите страницу и заново выберите папку проекта.',409);
    $source=qualityModelTransform(json_decode(text($params,'source_matrix','Матрица экспорта',2500,true),true));
    $scene=qualityModelTransform(json_decode(text($params,'matrix','Матрица совмещения',2500,true),true));
    // Independent check in the native row-vector convention, including the pivot.
    for ($i=0;$i<16;$i++) {
        $actual=$scene[$i];
        $expected=$source[$i];
        if ($role==='restoration') {
            $actual=0;
            $expected=$i%5===0?1:0;
            for ($k=0;$k<4;$k++) $actual+=$source[intdiv($i,4)*4+$k]*$scene[$k*4+$i%4];
        }
        requireValue(abs($actual-$expected)<1e-7,'Координаты модели расходятся с преобразованием экспорта.');
    }
    return json_encode(['role'=>$role,'matrix'=>$scene,'source'=>$source,'frame'=>QUALITY_MODEL_FRAME,'registered'=>true],JSON_THROW_ON_ERROR);
}

function qualityModelDraft(PDO $db,array $user,array $scope,string $batch): array {
    $set=query($db,'SELECT * FROM quality_model_sets WHERE lab_id=? AND order_id=? AND item_id=? AND id=? AND author_id=? FOR UPDATE',
        [...$scope,$batch,$user['id']])->fetch();
    requireValue((bool)$set,'Комплект не найден. Начните загрузку заново.',404);
    return $set;
}

function qualityModelUpload(PDO $db,array $user,array $params,array $files): array {
    $scope=qualityModelScope($db,$user,$params,true);
    $batch=id($params['batch']??null);
    [$path,$size,$format,$title,$digest]=cadUploadInfo($files);
    $role=text($params,'layer_role','Тип модели',20,true);
    requireValue(in_array($role,QUALITY_MESH_ROLES,true),'Выберите тип модели.');
    $layer=qualityModelLayer($role,$params);
    $checksum=strtolower(text($params,'export_checksum','Контрольная сумма exocad',64,true));
    requireValue(preg_match('/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/D',$checksum)===1,'Проверьте контрольную сумму exocad.');
    $actual=strlen($checksum)===64?$digest:hash_file('sha1',$path);
    requireValue(is_string($actual)&&hash_equals($checksum,$actual),'Файл отличается от версии в метаданных exocad.');
    cadValidateUpload($db,$scope[0],$scope[1],$path,$format,$size);
    $stored=null;
    $expired=[];
    $db->beginTransaction();
    try {
        query($db,'SELECT id FROM labs WHERE id=? FOR UPDATE',[$scope[0]]);
        query($db,'SELECT id FROM orders WHERE lab_id=? AND id=? FOR UPDATE',array_slice($scope,0,2));
        qualityModelScope($db,$user,$params,true);
        requireSubscriptionWrite($db,$user,'quality-model-upload',[]);
        $expiredBatches=query($db,"SELECT id FROM quality_model_sets WHERE lab_id=? AND published_at IS NULL
            AND id<>? AND created_at<clock_timestamp()-interval '48 hours' ORDER BY created_at LIMIT 10 FOR UPDATE",
            [$scope[0],$batch])->fetchAll(PDO::FETCH_COLUMN);
        foreach ($expiredBatches as $old) array_push($expired,...deleteQualityDraft($db,$scope[0],$old));
        query($db,'INSERT INTO quality_model_sets(lab_id,order_id,item_id,id,author_id) VALUES (?,?,?,?,?) ON CONFLICT(id) DO NOTHING',
            [...$scope,$batch,$user['id']]);
        $set=qualityModelDraft($db,$user,$scope,$batch);
        $same=query($db,"SELECT v.id,v.sha256,s.quality_layer=?::jsonb AS same_layer FROM cad_series s
            JOIN cad_versions v ON v.lab_id=s.lab_id AND v.series_id=s.id
            WHERE s.lab_id=? AND s.quality_set_id=? AND lower(s.title)=lower(?) AND s.format=?",
            [$layer,$scope[0],$batch,$title,$format])->fetch();
        if ($same&&$same['sha256']===$digest&&$same['same_layer']) {
            $db->commit();
            removeQualityMeshFiles($scope[0],$expired);
            return ['id'=>$same['id']];
        }
        requireValue(!$same&&!$set['published_at'],'Комплект изменился. Начните новую загрузку.',409);
        $usage=query($db,'SELECT count(*) AS files,coalesce(sum(v.bytes),0) AS bytes FROM cad_series s
            JOIN cad_versions v ON v.lab_id=s.lab_id AND v.series_id=s.id WHERE s.lab_id=? AND s.quality_set_id=?',
            [$scope[0],$batch])->fetch();
        requireValue($usage['files']<40&&(int)$usage['bytes']+$size<=CAD_ORDER_BYTES,'Комплект вмещает до 40 моделей и 300 МБ.',413);
        cadCheckCapacity($db,$scope[0],$scope[1],$size);
        $series=query($db,'INSERT INTO cad_series(lab_id,quality_set_id,title,format,quality_layer) VALUES (?,?,?,?,?) RETURNING *',
            [$scope[0],$batch,$title,$format,$layer])->fetch();
        [$saved]=cadStoreVersion($db,$user,$series,$path,$size,$digest,$stored);
        $db->commit();
        removeQualityMeshFiles($scope[0],$expired);
        return ['id'=>$saved];
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
            if ($stored&&is_file($stored)) unlink($stored);
        }
        throw $error;
    }
}

function publishQualityModels(PDO $db,array $user,array $data): array {
    $scope=qualityModelScope($db,$user,$data,true);
    query($db,'SELECT id FROM orders WHERE lab_id=? AND id=? FOR UPDATE',array_slice($scope,0,2));
    qualityModelScope($db,$user,$data,true);
    $batch=id($data['batch']??null);
    $set=qualityModelDraft($db,$user,$scope,$batch);
    $design=id($data['design']??null);
    if ($set['published_at']) {
        requireValue($design===$set['design'],'Комплект уже передан.',409);
        return ['id'=>$batch];
    }
    $existing=qualityModelCurrent($db,$scope);
    requireValue(($data['previous']??null)===($existing['id']??null),
        'Другой сотрудник передал новую версию. Обновите комплект.',409);
    $staged=query($db,"SELECT v.id,s.quality_layer->>'role' AS role,s.quality_layer->>'frame' AS frame FROM cad_series s JOIN cad_versions v
        ON v.lab_id=s.lab_id AND v.series_id=s.id WHERE s.lab_id=? AND s.quality_set_id=?",[$scope[0],$batch])->fetchAll();
    requireValue(!array_diff(array_column($staged,'frame'),[QUALITY_MODEL_FRAME]),'Повторите загрузку папки проекта.',409);
    $files=$data['files']??null;
    requireValue(is_array($files)&&array_is_list($files)&&count($files)===count($staged)&&
        array_filter($files,'is_string')===$files&&
        !array_diff(array_column($staged,'id'),$files)&&in_array('restoration',array_column($staged,'role'),true),
        'Загрузите все файлы комплекта и хотя бы одну реставрацию.');
    $task=query($db,'SELECT id FROM production_tasks WHERE lab_id=? AND order_id=? AND item_id=?
        ORDER BY position DESC,id DESC LIMIT 1',$scope)->fetchColumn();
    query($db,'UPDATE quality_model_sets SET published_at=clock_timestamp(),design=?,basis_task=? WHERE lab_id=? AND id=?',
        [$design,$task?:null,$scope[0],$batch]);
    return ['id'=>$batch];
}

function downloadQualityModel(PDO $db,array $user,array $params): never {
    $row=query($db,'SELECT v.id,s.title,s.format,v.version,q.order_id,q.item_id FROM cad_versions v
        JOIN cad_series s ON s.lab_id=v.lab_id AND s.id=v.series_id JOIN quality_model_sets q
        ON q.lab_id=s.lab_id AND q.id=s.quality_set_id AND q.published_at IS NOT NULL WHERE v.lab_id=? AND v.id=?',
        [$user['lab_id'],id($params['id']??null)])->fetch();
    requireValue((bool)$row,'Модель не найдена.',404);
    qualityModelScope($db,$user,['order'=>$row['order_id'],'item'=>$row['item_id']]);
    serveCadVersion($user,$row);
}

function discardQualityModels(PDO $db,array $user,array $data): array {
    $scope=[$user['lab_id'],id($data['order']??null),inspectionId($data['item']??null)];
    $batch=id($data['batch']??null);
    $set=query($db,'SELECT published_at FROM quality_model_sets WHERE lab_id=? AND order_id=? AND item_id=? AND id=? AND author_id=? FOR UPDATE',
        [...$scope,$batch,$user['id']])->fetch();
    if (!$set) return ['files'=>[]];
    requireValue(!$set['published_at'],'Переданный комплект сохраняется в истории контроля.',409);
    return ['files'=>deleteQualityDraft($db,$scope[0],$batch)];
}

function deleteQualityDraft(PDO $db,string $lab,string $batch): array {
    $files=query($db,'DELETE FROM cad_versions v USING cad_series s WHERE s.lab_id=v.lab_id AND s.id=v.series_id
        AND s.lab_id=? AND s.quality_set_id=? RETURNING v.id',[$lab,$batch])->fetchAll(PDO::FETCH_COLUMN);
    query($db,'DELETE FROM cad_series WHERE lab_id=? AND quality_set_id=?',[$lab,$batch]);
    query($db,'DELETE FROM quality_model_sets WHERE lab_id=? AND id=?',[$lab,$batch]);
    return $files;
}

function removeQualityMeshFiles(string $lab,array $files): void {
    foreach ($files as $file) {
        $path=cadPrivatePath().'/'.$lab.'/'.$file;
        if (is_file($path)&&!@unlink($path)) error_log('Dental could not remove a discarded quality model');
    }
}
