<?php
declare(strict_types=1);

function reviseDocument(PDO $db,array $user,array $data): array {
    manageClinic($user);
    $lab=$user['lab_id'];
    $id=id($data['id']??null);
    $document=query($db,'SELECT d.*,o.clinic_id,o.handover_mode FROM documents d JOIN orders o ON o.lab_id=d.lab_id AND o.id=d.order_id
        WHERE d.lab_id=? AND d.id=?',[$lab,$id])->fetch();
    requireValue((bool)$document,'Документ не найден.',404);
    requireValue(!$document['cancelled_at'],'Отменённый документ нельзя изменить.',409);
    requireValue((int)$document['revision']===countValue($data['revision']??null,999999),
        'У документа есть более новая редакция. Откройте её и повторите изменение.',409);
    if ($document['kind']==='work_order') {
        $snapshot=confirmedWorkOrder($db,visibleOrder($db,$user,$document['order_id']),$data);
        return saveDocumentRevision($db,$user,$document,$snapshot,0,optionalDate($data,'issued_on','Дата документа'),null);
    }
    $single=(bool)$document['handover_mode'];
    if ($single) {
        requireValue(!array_diff(array_keys($data),['id','revision','seller','client','conditions']),
            'Можно исправить только реквизиты и условия. Для изменения суммы нужна корректировка.',409);
    }
    $snapshot=json_decode($document['snapshot'],true,16,JSON_THROW_ON_ERROR);
    $original=$snapshot;
    foreach (['seller'=>'lab','client'=>'clinic'] as $side=>$kind) {
        if ($side==='seller'&&$user['role']==='administrator') {
            requireValue(!array_key_exists('seller',$data),'Реквизиты лаборатории может изменить владелец.',403);
            continue;
        }
        $submitted = $data[$side]??[];
        requireValue(is_array($submitted),'Проверьте реквизиты.');
        if ($single&&!$submitted) continue;
        $validated=partyValues($submitted+$snapshot[$side],$kind);
        $snapshot[$side]=$single?array_replace($snapshot[$side],array_intersect_key($validated,$submitted)):$validated;
    }
    if ($single) {
        if (array_key_exists('conditions',$data)) {
            $conditions=text($data,'conditions','Условия поставки',1200);
            if ($conditions!==($snapshot['conditions']??'')) $snapshot['conditions']=$conditions;
        }
        if ($snapshot===$original) return ['id'=>$id,'revision'=>(int)$document['revision']];
        return saveDocumentRevision($db,$user,$document,$snapshot,(int)$document['total'],
            $document['issued_on'],$document['pay_due_on']);
    }
    $freeAct=$document['kind']==='act'&&!$document['total']&&in_array(true,array_column($snapshot['items'],'no_charge'),true);
    if ($freeAct||isset($snapshot['period'])||$user['role']==='administrator') {
        if ($freeAct||isset($snapshot['period'])) {
            requireValue(!array_intersect(['items','discount','delivery'],array_keys($data)),
                $freeAct?'В акте без оплаты можно изменить только реквизиты, дату и условия.':
                    'Для изменения стоимости или состава сводного комплекта нужна отдельная корректировка.',409);
        } else {
            // Older clients can echo the original positions. Never rebuild a financial
            // snapshot or default an existing discount to zero for a metadata edit.
            $locked='Состав, скидку и стоимость доставки в выпущенном документе меняет владелец.';
            foreach (['discount'=>'discount_rate','delivery'=>'delivery'] as $field=>$key)
                requireValue(!array_key_exists($field,$data)||money($data[$field])===(int)($snapshot['billing'][$key]??0),$locked,403);
            if (array_key_exists('items',$data)) {
                $rows=$data['items'];
                requireValue(is_array($rows)&&array_is_list($rows)&&count($rows)===count($snapshot['items']),$locked,403);
                foreach ($rows as $i=>$row) {
                    $saved=$snapshot['items'][$i];
                    requireValue(is_array($row)&&($row['original_index']??null)===$i&&!isset($row['catalog_id'])
                        &&countValue($row['quantity']??null,100)===(int)$saved['quantity']
                        &&(!isset($row['price'])||money($row['price'])===(int)$saved['unit_price']),$locked,403);
                    foreach (['name','sku','unit','unit_price','catalog_item_id'] as $key)
                        requireValue(!array_key_exists($key,$row)||(string)$row[$key]===(string)($saved[$key]??''),$locked,403);
                }
            }
        }
        $snapshot['conditions']=text($data,'conditions','Условия поставки',1200);
        return saveDocumentRevision($db,$user,$document,$snapshot,(int)$document['total'],
            optionalDate($data,'issued_on','Дата документа'),optionalDate($data,'pay_due_on','Оплатить до'));
    }
    $submitted=$data['items']??null;
    requireValue(is_array($submitted)&&array_is_list($submitted)&&count($submitted)>=1&&count($submitted)<=20,
        'Укажите от 1 до 20 позиций.');
    $positions=[];
    $allocation=[];
    $previousUsed=[];
    foreach ($submitted as $item) {
        requireValue(is_array($item),'Проверьте позиции документа.');
        $quantity=countValue($item['quantity']??null,100);
        $original=$item['original_index']??null;
        if ($original!==null) {
            requireValue(is_int($original)&&isset($snapshot['items'][$original])&&!isset($previousUsed[$original]),'Позиция не найдена.',409);
            $previousUsed[$original]=true;
            $past=$snapshot['items'][$original];
        } else $past=null;

        if (!empty($past['no_charge'])) {
            requireValue(!isset($item['catalog_id'])&&$quantity===$past['quantity']&&
                (!isset($item['price'])||money($item['price'])===0),'Работа без оплаты уже согласована.',409);
            $line=$past;
        } elseif (isset($item['catalog_id'])) {
            $selected=findCatalogItem($db,$lab,$document['clinic_id'],$item['catalog_id']);
            requireValue((string)($item['catalog_price']??'')===(string)$selected['price'],
                'Цена в каталоге изменилась. Выберите позицию заново.',409);
            $line=['name'=>$selected['name'],'sku'=>$selected['sku'],'unit'=>$selected['unit'],
                'unit_price'=>(int)$selected['price'],'catalog_item_id'=>$selected['id'],'quantity'=>$quantity];
        } elseif (!empty($past['catalog_item_id'])) {
            $line=$past;
            $line['quantity']=$quantity;
        } else {
            $unit=text($item,'unit','Единица',16,true);
            requireValue(isset(STOCK_UNITS[$unit])||($past&&($past['unit']??'')===$unit),'Выберите единицу из списка.');
            $line=['name'=>text($item,'name','Наименование',120,true),'sku'=>text($item,'sku','Артикул',48),'unit'=>$unit,
                'unit_price'=>money($item['price']??null),'quantity'=>$quantity];
        }
        // Re-use the accepted percentage, not today's clinic price. Keep the
        // document order for the same rounding tie-breaker as at intake.
        $allocation[]=['quantity'=>$quantity,'unit_price'=>$line['unit_price'],
            'price_adjustment'=>$line['price_adjustment']??0,
            'rate'=>!empty($line['applied_bp'])?['portal'=>true,'source'=>'catalog','clinic_bp'=>$line['applied_bp']]:null];
        $positions[]=$line;
    }
    foreach ($snapshot['items'] as $index=>$past)
        requireValue(empty($past['no_charge'])||isset($previousUsed[$index]),'Оставьте согласованные работы без оплаты в документе.',409);
    $base=portalAllocate($allocation);
    foreach ($allocation as $i=>$row) if ($row['rate']) $positions[$i]['price_adjustment']=$row['price_adjustment'];
    foreach ($snapshot['operations'] as $operation) {
        $base+=operationAmount($operation);
    }
    requireValue($base<=10000000000,'Сумма строк превышает допустимый предел.');
    $rate=money($data['discount']??'0');
    requireValue($rate<=10000,'Скидка должна быть от 0 до 100%.');
    $discount=intdiv($base*$rate+5000,10000);
    $delivery=money($data['delivery']??'0');
    $total=$base-$discount+$delivery;
    requireValue($total<=10000000000,'Итог превышает допустимый предел.');
    $conditions=text($data,'conditions','Условия поставки',1200);
    $date=optionalDate($data,'issued_on','Дата документа');
    $due=optionalDate($data,'pay_due_on','Оплатить до');
    $snapshot['items']=$positions;
    $snapshot['conditions']=$conditions;
    $snapshot['billing']=['base'=>$base,'discount_rate'=>$rate,'discount'=>$discount,'delivery'=>$delivery];
    $base=documentScopeSql(" AND d.order_id=? AND d.kind='invoice'");
    $paid=(int)query($db,'SELECT '.APPLIED_DOCUMENT_PAYMENTS.' '.$base,[$lab,$document['order_id']])->fetchColumn();
    requireValue($total>=$paid,'Сумма редакции не может быть меньше уже учтённых оплат.',409);
    return saveDocumentRevision($db,$user,$document,$snapshot,$total,$date,$due);
}

function saveDocumentRevision(PDO $db,array $user,array $document,array $snapshot,int $total,?string $date,?string $due): array {
    $lab=$user['lab_id'];
    $id=$document['id'];
    $scope=$document['kind']==='work_order'?"kind='work_order'":"kind<>'work_order'";
    // A handoff act can cover just one tooth. Its siblings can have different
    // recipients, items, payments, or even cover a whole month.
    $family=!empty($document['handover_mode'])?[$document]:
        query($db,"SELECT * FROM documents WHERE lab_id=? AND order_id=? AND $scope",[$lab,$document['order_id']])->fetchAll();
    if (in_array('invoice',array_column($family,'kind'),true)) requireInvoiceBank($snapshot['seller']??[]);
    $encoded=json_encode($snapshot,JSON_THROW_ON_ERROR);
    require_once __DIR__.'/statement.php';
    foreach($family as $member) {
        issuedPdfBytes($db,$member);
        query($db,'INSERT INTO document_revisions(lab_id,document_id,revision,snapshot,total,issued_on,pay_due_on,valid_from,replaced_by)
            VALUES (?,?,?,?,?,?,?,?,?)',[$lab,$member['id'],$member['revision'],$member['snapshot'],$member['total'],
                $member['issued_on'],$member['pay_due_on'],$member['revised_at']??$member['created_at'],$user['id']]);
        $memberDate=$member['id']===$id ? $date : $member['issued_on'];
        $memberDue=$member['id']===$id&&$member['kind']==='invoice' ? $due : $member['pay_due_on'];
        $updated=query($db,'UPDATE documents SET snapshot=?,total=?,issued_on=?,pay_due_on=?,revision=revision+1,revised_at=now()
            WHERE lab_id=? AND id=? RETURNING *',[$encoded,$total,$memberDate,$memberDue,$lab,$member['id']])->fetch();
        issuedPdfBytes($db,$updated);
    }
    return ['id'=>$id,'revision'=>(int)$document['revision']+1];
}

function archivedDocument(PDO $db,string $lab,array $document,array $params): array {
    $document['history']=query($db,'SELECT revision,total,valid_from,archived_at FROM document_revisions
        WHERE lab_id=? AND document_id=? ORDER BY revision DESC',[$lab,$document['id']])->fetchAll();
    if (!isset($params['version'])) return $document;
    $version=countValue($params['version'],999999);
    if ($version===(int)$document['revision']) return $document;
    $record=query($db,'SELECT snapshot,total,issued_on,pay_due_on,revision,valid_from FROM document_revisions
        WHERE lab_id=? AND document_id=? AND revision=?',[$lab,$document['id'],$version])->fetch();
    requireValue((bool)$record,'Редакция документа не найдена.',404);
    return array_replace($document,$record,['archived'=>true]);
}
