<?php
declare(strict_types=1);

function catalogRead(PDO $db, array $user, array $params): array {
    if (isset($params['id'])) {
        owner($user);
        $row = query($db,'SELECT id,name,sku,unit,price,material,active,production_template FROM catalog_items WHERE lab_id=? AND id=?',
            [$user['lab_id'],id($params['id'])])->fetch();
        requireValue((bool)$row,'Позиция каталога не найдена.',404);
        $row['production_template']=json_decode($row['production_template'],true,8,JSON_THROW_ON_ERROR);
        return $row;
    }
    $args = [$user['lab_id']];
    $where = 'WHERE lab_id=?';
    if ($user['clinic_id'] || ($params['active'] ?? '')==='1') $where .= ' AND active';
    $term = text($params,'q','Поиск',100);
    if ($term !== '') {
        $where .= " AND strpos(lower(name || ' ' || sku),lower(?))>0";
        $args[] = $term;
    }
    $page = min(100000,max(1,(int)($params['page'] ?? 1)));
    $offset = ($page-1)*30;
    return [
        'rows'=>query($db,"SELECT id,name,sku,unit,price,material,active FROM catalog_items $where
            ORDER BY active DESC,name,id LIMIT 30 OFFSET $offset",$args)->fetchAll(),
        'count'=>(int)query($db,"SELECT count(*) FROM catalog_items $where",$args)->fetchColumn(),
    ];
}

function findCatalogItem(PDO $db, string $lab, mixed $item): array {
    $row = query($db,'SELECT id,name,sku,unit,price,material FROM catalog_items WHERE lab_id=? AND id=? AND active',
        [$lab,id($item)])->fetch();
    requireValue((bool)$row,'Позиция каталога недоступна.',404);
    return $row;
}

function catalogWrite(PDO $db, array $user, string $action, array $data): array {
    owner($user);
    $lab = $user['lab_id'];
    if ($action==='catalog-active') {
        $active = ($data['active'] ?? null) === true;
        $item = query($db,'UPDATE catalog_items SET active=? WHERE lab_id=? AND id=? RETURNING id',
            [$active?'true':'false',$lab,id($data['id'] ?? null)])->fetchColumn();
        requireValue(is_string($item),'Позиция каталога не найдена.',404);
        return ['id'=>$item];
    }
    $unit = text($data,'unit','Единица учёта',16,true);
    requireValue(isset(STOCK_UNITS[$unit]),'Выберите единицу учёта из списка.');
    $values = [text($data,'name','Наименование',120,true),text($data,'sku','Артикул',48,true),$unit,
        text($data,'material','Материал',80),money($data['price'] ?? null),$lab];
    try {
        if (isset($data['id'])) {
            $item = query($db,'UPDATE catalog_items SET name=?,sku=?,unit=?,material=?,price=? WHERE lab_id=? AND id=? RETURNING id',
                [...$values,id($data['id'])])->fetchColumn();
            requireValue(is_string($item),'Позиция каталога не найдена.',404);
        } else {
            $item = query($db,'INSERT INTO catalog_items(name,sku,unit,material,price,lab_id) VALUES (?,?,?,?,?,?) RETURNING id',$values)->fetchColumn();
        }
    } catch (PDOException $error) {
        if ($error->getCode()==='23505') throw new RequestError('Такой артикул уже есть в каталоге.',409);
        throw $error;
    }
    return ['id'=>$item];
}

function orderLine(PDO $db, array $user, array $item): array {
    $quantity = countValue($item['quantity'] ?? null,100);
    $catalog = isset($item['catalog_id']) ? findCatalogItem($db,$user['lab_id'],$item['catalog_id']) : null;
    if ($catalog && isset($item['catalog_price'])) {
        requireValue((string)$item['catalog_price']===(string)$catalog['price'],
            'Цена в каталоге изменилась. Выберите позицию заново.',409);
    }
    $price = $catalog ? (int)$catalog['price'] : ($user['clinic_id'] ? 0 : money($item['price'] ?? '0'));
    $teeth = text($item,'teeth','Зубы FDI',100);
    requireValue($teeth === '' || preg_match('/^[1-4][1-8](?:[ ,]+[1-4][1-8])*$/D',$teeth) === 1,
        'Укажите номера постоянных зубов FDI через пробел или запятую.');
    return [
        $catalog['name'] ?? text($item,'name','Конструкция',120,true),
        $teeth,
        $catalog && $catalog['material']!=='' ? $catalog['material'] : text($item,'material','Материал',80),
        text($item,'shade','Оттенок',40),$quantity,$price,$catalog['id'] ?? null,
        $catalog['sku'] ?? '',$catalog['unit'] ?? 'шт.',
    ];
}

function insertOrderLine(PDO $db, string $lab, string $order, array $line): void {
    query($db,'INSERT INTO order_items(lab_id,order_id,name,teeth,material,shade,quantity,unit_price,catalog_item_id,sku,unit)
        VALUES (?,?,?,?,?,?,?,?,?,?,?)',[$lab,$order,...$line]);
}
