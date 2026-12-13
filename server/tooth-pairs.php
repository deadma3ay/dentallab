<?php
declare(strict_types=1);

// An undirected pair is an explicit choice of the laboratory. A+B and B+C
// never imply A+C. There is no matching by product name, shade or material.
function toothSettings(PDO $db,string $lab,string $item): array {
    $peers=query($db,"SELECT c.id,c.name,c.sku,c.journal_kind FROM catalog_tooth_pairs p
        JOIN catalog_items c ON c.lab_id=p.lab_id AND c.id=CASE WHEN p.item_a=? THEN p.item_b ELSE p.item_a END
        WHERE p.lab_id=? AND (p.item_a=? OR p.item_b=?) ORDER BY c.name,c.id",[$item,$lab,$item,$item])->fetchAll();
    return ['tooth_pairs'=>$peers,'tooth_revision'=>query($db,
        'SELECT tooth_revision FROM catalog_items WHERE lab_id=? AND id=?',[$lab,$item])->fetchColumn()];
}

function requireUnpaired(PDO $db,string $lab,string $item): void {
    requireValue(!query($db,'SELECT 1 FROM catalog_tooth_pairs WHERE lab_id=? AND (item_a=? OR item_b=?) LIMIT 1',
        [$lab,$item,$item])->fetchColumn(),'Сначала откройте позицию каталога и удалите разрешения в разделе «Работы на одном зубе».',409);
}

function changeToothPair(PDO $db,array $user,array $data): array {
    owner($user);
    $lab=$user['lab_id'];
    $item=id($data['id']??null);
    $peer=id($data['peer']??null);
    $grant=$data['allow']??null;
    requireValue(is_bool($grant)&&$item!==$peer,'Выберите две разные работы.');
    $ids=[$item,$peer];
    sort($ids,SORT_STRING);
    $rows=query($db,'SELECT id,journal_kind,active,tariff_revision,tooth_revision FROM catalog_items
        WHERE lab_id=? AND id IN (?,?) ORDER BY id FOR UPDATE',[$lab,...$ids])->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
    requireValue(count($rows)===2,'Работа не найдена в каталоге лаборатории.',404);
    $stale='Данные каталога изменились. Обновите позицию и проверьте разрешения.';
    requireValue(($data['tooth_revision']??null)===$rows[$item]['tooth_revision']&&
        ($data['tariff_revision']??null)===$rows[$item]['tariff_revision'],$stale,409);
    if ($grant) {
        requireValue(($data['peer_revision']??null)===$rows[$peer]['tariff_revision'],$stale,409);
        foreach ($rows as $row) requireValue($row['active']&&in_array($row['journal_kind'],['single','bridge'],true),
            'Обе работы должны быть активны и иметь заданную конструкцию «Отдельные изделия» или «Мост».');
        $changed=query($db,'INSERT INTO catalog_tooth_pairs(lab_id,item_a,item_b,author_id)
            VALUES (?,?,?,?) ON CONFLICT DO NOTHING',[$lab,...$ids,$user['id']]);
    } else {
        $changed=query($db,'DELETE FROM catalog_tooth_pairs WHERE lab_id=? AND item_a=? AND item_b=?',[$lab,...$ids]);
    }
    requireValue($changed->rowCount()===1,$stale,409);
    query($db,'UPDATE catalog_items SET tooth_revision=tooth_revision+1 WHERE lab_id=? AND id IN (?,?)',[$lab,...$ids]);
    return toothSettings($db,$lab,$item);
}

// Only project pairs among the selected items into the current quote.
function toothPairs(PDO $db,string $lab,array $ids): array {
    $ids=array_values(array_unique(array_filter($ids)));
    if (count($ids)<2) return [];
    $in=implode(',',array_fill(0,count($ids),'?'));
    $map=[];
    foreach (query($db,"SELECT p.item_a,p.item_b FROM catalog_tooth_pairs p
        WHERE p.lab_id=? AND p.item_a IN ($in) AND p.item_b IN ($in)
        ORDER BY p.item_a,p.item_b",[$lab,...$ids,...$ids]) as $pair) {
        $map[$pair['item_a']][]=$pair['item_b'];
        $map[$pair['item_b']][]=$pair['item_a'];
    }
    return $map;
}

function toothConflict(PDO $db,string $lab,array $positions): ?string {
    $seen=[];
    foreach ($positions as $i=>$row) {
        if (!empty($row['canceled_at'])) continue;
        $catalog=$row['catalog_item_id']??null;
        $position=$i+1;
        foreach (preg_split('/[ ,]+/',trim($row['teeth']),-1,PREG_SPLIT_NO_EMPTY) as $tooth) {
            foreach ($seen[$tooth]??[] as [$other,$previous]) {
                if ($other===$catalog||!$catalog||!$other)
                    return "Зуб $tooth выбран дважды. Проверьте позиции № $previous и № $position.";
                $pairs??=toothPairs($db,$lab,array_column($positions,'catalog_item_id'));
                if (!in_array($other,$pairs[$catalog]??[],true))
                    return "Зуб $tooth выбран в двух работах. Для позиций № $previous и № $position нет разрешения в каталоге.";
            }
            $seen[$tooth][]=[$catalog,$position];
        }
    }
    return null;
}
