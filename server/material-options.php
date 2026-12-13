<?php
declare(strict_types=1);

// An absent rule keeps the behaviour of existing templates. An empty list
// explicitly permits only this SKU. The first entry in the snapshot is always
// the original material, so a change can be reversed before production.
function replacementRule(PDO $db,string $lab,array $input,?array $material): array {
    if (!array_key_exists('replacement_ids',$input)) return [];
    $given=$input['replacement_ids'];
    requireValue($material&&is_array($given)&&array_is_list($given),'Выберите материал и проверьте список замен.');
    $ids=array_map('id',$given);
    requireValue(!in_array($material['id'],$ids,true)&&count($ids)===count(array_unique($ids)),
        'Уберите повтор материала из разрешённых замен.');
    if ($ids) {
        $count=(int)query($db,'SELECT count(*) FROM materials WHERE lab_id=? AND unit=? AND id=ANY(?::uuid[])',
            [$lab,$material['unit'],'{'.implode(',',$ids).'}'])->fetchColumn();
        requireValue($count===count($ids),'Выберите материалы этой лаборатории с той же единицей учёта.');
    }
    return ['replacement_ids'=>$ids];
}

function materialSnapshot(array $line): ?string {
    return isset($line['replacement_ids'])
        ?json_encode([$line['material_id'],...$line['replacement_ids']],JSON_THROW_ON_ERROR):null;
}

// Resolve stock for all material lines in one read. Never include other
// warehouse choices, amounts or prices in the technician's queue.
function attachMaterialOptions(PDO $db,array $user,array &$tasks): void {
    $ids=[];
    $collect=static function(array &$row) use ($user,&$ids): void {
        if ($user['role']!=='owner'||!isset($row['material_options'])) {
            unset($row['material_options']);
            return;
        }
        $row['material_options']=json_decode($row['material_options'],true,4,JSON_THROW_ON_ERROR);
        foreach ($row['material_options'] as $mid) $ids[$mid]=true;
    };
    foreach ($tasks as &$task) {
        $collect($task);
        foreach ($task['extra_materials'] as &$line) $collect($line);
        unset($line);
    }
    unset($task);
    if (!$ids) return;
    $materials=query($db,'SELECT m.id,m.name,m.sku,m.unit,
        greatest(0,m.stock-m.reserved-'.STOCK_UNAVAILABLE_QUANTITY.')::bigint AS available
        FROM materials m WHERE m.lab_id=? AND m.id=ANY(?::uuid[])',
        [$user['lab_id'],'{'.implode(',',array_keys($ids)).'}'])->fetchAll();
    $byId=array_column($materials,null,'id');
    $resolve=static function(array &$line) use ($byId): void {
        if (!isset($line['material_options'])) return;
        $choices=[];
        foreach ($line['material_options'] as $id)
            if (isset($byId[$id])&&$line['unit']===$byId[$id]['unit']) $choices[]=$byId[$id];
        $line['material_options']=$choices;
    };
    foreach ($tasks as &$task) {
        $resolve($task);
        foreach ($task['extra_materials'] as &$line) $resolve($line);
        unset($line);
    }
}

function checkMaterialOption(array $line,?string $next,int $required,array $data): ?int {
    if (!isset($line['material_options'])||$next===$line['material_id']) return null;
    requireValue($next!==null&&in_array($next,array_column($line['material_options'],'id'),true),
        'Для этой строки выберите разрешённую замену из сохранённого плана.',409);
    if (!array_key_exists('expected_reserve',$data)) return $required;
    $expected=$data['expected_reserve'];
    requireValue(is_int($expected)&&$expected>=0&&$expected<=$required,'Проверьте ожидаемый резерв.');
    requireValue($expected===$required||($data['accept_shortage']??null)===true,
        'Подтвердите замену с дефицитом.',409);
    return $expected;
}
