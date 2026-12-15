<?php
declare(strict_types=1);
require_once __DIR__.'/portal-pricing.php';
require_once __DIR__.'/tooth-pairs.php';

function catalogPriceQuery(bool $owner,bool $portal=false,bool $showPlan=false,bool $register=false): string {
    $internal=$owner?',i.no_input_reason,i.price AS list_price,p.price AS clinic_price,i.tariff_revision,i.tooth_revision,c.pricing_revision,
        COALESCE((SELECT max(v.revision) FROM clinic_price_history v WHERE v.lab_id=i.lab_id
            AND v.clinic_id=c.id AND v.catalog_item_id=i.id),0) AS contract_revision':'';
    if ($showPlan) $internal.=",jsonb_array_length(i.production_template) AS template_steps,
        concat(i.tariff_revision,'.',i.production_revision) AS entry_revision,
        jsonb_path_exists(i.production_template,'$[*] ? (@.billing_included == false)') AS extra_billing";
    if ($portal) $internal.=',c.catalog_markup-c.catalog_discount AS clinic_bp,
        d.price AS doctor_price,d.revision AS doctor_revision';
    // The office list quotes active items via portalRates. Round the discount
    // itself before applying range filters, even outside the journal.
    $discountRule='EXISTS (SELECT 1 FROM labs l WHERE l.id=i.lab_id AND l.journal_enabled)';
    if ($register) $discountRule="(i.active OR $discountRule)";
    return "SELECT i.id,i.name,i.sku,i.unit,i.material,i.active,i.journal_kind,i.implant_required,i.implant_hidden,i.shade_rule,i.material_rule,
        COALESCE(p.price,CASE WHEN c.catalog_discount>0 AND $discountRule
            THEN i.price-(i.price*c.catalog_discount+5000)/10000
            ELSE (i.price*(10000-COALESCE(c.catalog_discount,0)+COALESCE(c.catalog_markup,0))+5000)/10000 END) AS price,
        CASE WHEN p.price IS NOT NULL THEN 'contract'
            WHEN c.catalog_discount>0 THEN 'discount' ELSE 'catalog' END AS pricing_source $internal
        FROM catalog_items i LEFT JOIN clinics c ON c.lab_id=i.lab_id AND c.id=?
        LEFT JOIN clinic_catalog_prices p ON p.lab_id=i.lab_id AND p.clinic_id=c.id AND p.catalog_item_id=i.id";
}

function priceRegister(PDO $db,array $user,array $params,string $sql,array $args,int $offset): array {
    manageClinic($user);
    $owner=$user['role']==='owner';
    $availability=$params['availability']??'all';
    requireValue(in_array($availability,['all','active','archive'],true),'Выберите раздел прайса.');
    requireValue($owner||$availability!=='archive','Архив доступен владельцу.',403);
    if (!$owner||$availability==='active') $sql.=' AND i.active';
    if ($availability==='archive') $sql.=' AND NOT i.active';
    $shape=$params['shape']??'all';
    if ($shape!=='all') {
        requireValue(in_array($shape,['single','bridge','model','kit','repair','ask'],true),'Выберите вид конструкции.');
        $sql.=' AND i.journal_kind=?';
        $args[]=$shape;
    }
    foreach (['unit'=>16,'material'=>80] as $field=>$limit) {
        $value=text($params,$field,'Значение фильтра',$limit);
        if ($value!=='') {
            $sql.=" AND btrim(i.$field)=?";
            $args[]=$value;
        }
    }
    $min=($params['min_price']??'')!==''?money($params['min_price']):null;
    $max=($params['max_price']??'')!==''?money($params['max_price']):null;
    requireValue($min===null||$max===null||$min<=$max,'Цена «от» не должна превышать цену «до».');
    $list="FROM ($sql) AS entries WHERE true";
    if ($min!==null) { $list.=' AND price>=?'; $args[]=$min; }
    if ($max!==null) { $list.=' AND price<=?'; $args[]=$max; }
    $count=(int)query($db,"SELECT count(*) $list",$args)->fetchColumn();
    if (($params['preview']??'')==='1') return ['count'=>$count];
    $scope='FROM catalog_items WHERE lab_id=?'.($owner?'':' AND active');
    $options=query($db,"SELECT count(*) AS total,
        json_agg(DISTINCT btrim(unit) ORDER BY btrim(unit)) FILTER (WHERE btrim(unit)<>'') AS units,
        json_agg(DISTINCT btrim(material) ORDER BY btrim(material)) FILTER (WHERE btrim(material)<>'') AS materials
        $scope",[$user['lab_id']])->fetch();
    return [
        'rows'=>query($db,"SELECT * $list ORDER BY active DESC,name,id LIMIT 30 OFFSET $offset",$args)->fetchAll(),
        'count'=>$count,'total'=>(int)$options['total'],
        'units'=>json_decode($options['units']??'[]',true,4,JSON_THROW_ON_ERROR),
        'materials'=>json_decode($options['materials']??'[]',true,4,JSON_THROW_ON_ERROR),
    ];
}

function catalogRead(PDO $db, array $user, array $params): array {
    $clinic=pricingClinic($db,$user,$params);
    if (isset($params['pair_ids'])) {
        requireValue(canManageClinic($user)||$user['role']==='clinic','Прайс недоступен.',403);
        $ids=explode(',',text($params,'pair_ids','Работы',740,true));
        requireValue(count($ids)<=20,'Добавьте до 20 работ.');
        return ['together'=>toothPairs($db,$user['lab_id'],array_map('id',$ids))];
    }
    if (($params['materials']??'')==='1') {
        requireValue(canManageClinic($user)||$user['role']==='clinic','Прайс недоступен.',403);
        // Only materials visible on active price-list entries. No stock or case data.
        $names=query($db,"SELECT DISTINCT btrim(material) AS name FROM catalog_items
            WHERE lab_id=? AND active AND material_rule<>'hidden' AND btrim(material)<>'' ORDER BY name",
            [$user['lab_id']])->fetchAll(PDO::FETCH_COLUMN);
        return ['materials'=>$names];
    }
    $canQuote=$clinic&&(canManageClinic($user)||$user['role']==='clinic');
    $doctor=$canQuote?portalDoctor($db,$user,$clinic['id'],$params):null;
    $context=isset($params['clinic_context']);
    if ($context) owner($user);
    if (isset($params['basket'])) {
        requireValue($canQuote,'Расчёт недоступен.',403);
        return portalPreview($db,$user,$clinic['id'],$doctor,$params);
    }
    $register=($params['register']??'')==='1';
    if ($register) {
        manageClinic($user);
        requireValue(!$doctor,'Персональный тариф проверяется в наряде.');
    }
    $priced=catalogPriceQuery($user['role']==='owner',false,canManageClinic($user),$register);
    if (isset($params['id'])) {
        owner($user);
        $row = query($db,'SELECT id,production_template,production_revision,quality_checks FROM catalog_items WHERE lab_id=? AND id=?',
            [$user['lab_id'],id($params['id'])])->fetch();
        requireValue((bool)$row,'Позиция каталога не найдена.',404);
        $row['production_template']=json_decode($row['production_template'],true,8,JSON_THROW_ON_ERROR);
        $row['quality_checks']=json_decode($row['quality_checks'],true,8,JSON_THROW_ON_ERROR);
        $row+=toothSettings($db,$user['lab_id'],$row['id']);
        $row+=query($db,"$priced WHERE i.lab_id=? AND i.id=?",[$clinic['id']??null,$user['lab_id'],$row['id']])->fetch();
        if ($canQuote&&$row['active']&&($doctor||isset($params['portal'])||$context))
            $row=officeQuote($row,portalRates($db,$user['lab_id'],$clinic['id'],$doctor,[$row['id']])[$row['id']]);
        return $row;
    }
    $args = [$user['lab_id']];
    $where = 'WHERE i.lab_id=?';
    if (isset($params['reprice'])) {
        requireValue($canQuote,'Выберите клинику для расчёта.',403);
        $ids=explode(',',text($params,'reprice','Работы',740,true));
        requireValue(count($ids)<=20,'Добавьте до 20 работ.');
        $where.=' AND i.active AND i.id=ANY(?::uuid[])';
        $args[]='{'.implode(',',array_map('id',$ids)).'}';
    }
    if ($user['clinic_id'] || ($params['active'] ?? '')==='1') $where .= ' AND i.active';
    $plan=$params['plan']??'all';
    if ($plan!=='all') {
        manageClinic($user);
        $where.=match($plan) {
            'auto'=>' AND jsonb_array_length(i.production_template)>0',
            'manual'=>' AND jsonb_array_length(i.production_template)=0',
            default=>throw new RequestError('Выберите фильтр шаблона производства.',422),
        };
    }
    if (isset($params['work'])) {
        requireValue(journalEnabled($db,$user),'Прайс приёмки недоступен.',403);
        $where .= ' AND i.active AND i.id=?';
        $args[] = id($params['work']);
    }
    $term = text($params,'q','Поиск',100);
    if ($term !== '') {
        $search=$register?"concat_ws(' ',i.name,i.sku,i.material)":"i.name || ' ' || i.sku";
        $where .= " AND strpos(dental_fold($search),dental_fold(?))>0";
        $args[] = $term;
    }
    $page = min(100000,max(1,(int)($params['page'] ?? 1)));
    $offset = ($page-1)*30;
    if ($register) {
        $result=priceRegister($db,$user,$params,"$priced $where",[$clinic['id']??null,...$args],$offset);
        if (!isset($result['rows'])) return $result;
        $rows=$result['rows'];
    } else {
        $rows=query($db,"$priced $where ORDER BY i.active DESC,i.name,i.id LIMIT 30 OFFSET $offset",[$clinic['id']??null,...$args])->fetchAll();
    }
    if ($canQuote&&$rows&&($doctor||canManageClinic($user)||isset($params['portal'])||isset($params['reprice']))) {
        $active=array_column(array_filter($rows,fn($r)=>$r['active']),'id');
        $rates=portalRates($db,$user['lab_id'],$clinic['id'],$doctor,$active);
        $personal=$context&&$doctor?array_column(query($db,'SELECT catalog_item_id,price,valid_from,valid_to,revision
            FROM doctor_rates WHERE lab_id=? AND clinic_id=? AND doctor_id=? AND catalog_item_id=ANY(?::uuid[])',
            [$user['lab_id'],$clinic['id'],$doctor,'{'.implode(',',$active).'}'])->fetchAll(),null,'catalog_item_id'):[];
        $grant=officeDiscountGrant($db,$user);
        foreach ($rows as &$row) if (isset($rates[$row['id']])) {
            $row=officeQuote($row,$rates[$row['id']])+$grant;
            if ($context&&$doctor) $row['doctor_rate']=$personal[$row['id']]??null;
        }
        unset($row);
    }
    if ($register) return ['rows'=>$rows]+$result;
    return [
        'rows'=>$rows,
        'count'=>(int)query($db,"SELECT count(*) FROM catalog_items i $where",$args)->fetchColumn(),
    ];
}

function findCatalogItem(PDO $db, string $lab, string $clinic, mixed $item,bool $showPlan=false): array {
    $row = query($db,catalogPriceQuery(false,false,$showPlan).' WHERE i.lab_id=? AND i.id=? AND i.active',
        [$clinic,$lab,id($item)])->fetch();
    requireValue((bool)$row,'Позиция каталога недоступна.',404);
    return $row;
}

function catalogWrite(PDO $db, array $user, string $action, array $data): array {
    owner($user);
    $lab = $user['lab_id'];
    if (isset($data['id'])) {
        $revision=query($db,'SELECT tariff_revision FROM catalog_items WHERE lab_id=? AND id=? FOR UPDATE',
            [$lab,id($data['id'])])->fetchColumn();
        requireValue($revision!==false,'Позиция каталога не найдена.',404);
        if (array_key_exists('tariff_revision',$data)||journalPilot($db,$user))
            requireValue(($data['tariff_revision']??0)===$revision,'Позиция каталога изменилась. Сравните текущие данные.',409);
    }
    if ($action==='catalog-active') {
        $active = ($data['active'] ?? null) === true;
        if (!$active) requireUnpaired($db,$lab,id($data['id']??null));
        $item = query($db,'UPDATE catalog_items SET active=?,tariff_revision=tariff_revision+1 WHERE lab_id=? AND id=? RETURNING id',
            [$active?'true':'false',$lab,id($data['id'] ?? null)])->fetchColumn();
        requireValue(is_string($item),'Позиция каталога не найдена.',404);
        return ['id'=>$item];
    }
    $unit = text($data,'unit','Единица учёта',16,true);
    requireValue(isset(STOCK_UNITS[$unit]),'Выберите единицу учёта из списка.');
    $kind=$data['journal_kind']??null;
    $implant=$data['implant_required']??null;
    requireValue(in_array($kind,[null,'ask','single','bridge','model','repair','kit'],true),'Проверьте вид конструкции.');
    requireValue(in_array($implant,[null,true,false,'0','1'],true),'Проверьте требование системы импланта.');
    $hidden=null;
    if (array_key_exists('implant_mode',$data)) {
        $mode=$data['implant_mode'];
        requireValue($implant===null&&in_array($mode,['required','optional','hidden'],true),'Проверьте настройку системы импланта.');
        $implant=$mode==='required';
        $hidden=$mode==='hidden'?'true':'false';
    } elseif ($implant) $hidden='false';
    $implant=$implant===null?null:($implant?'true':'false');
    $shade=$data['shade_rule']??null;
    $material=$data['material_rule']??null;
    requireValue(in_array($shade,[null,'auto','required','optional','hidden'],true),'Проверьте настройку оттенка.');
    requireValue(in_array($material,[null,'required','optional','hidden'],true),'Проверьте настройку материала.');
    $fixed=text($data,'material','Материал',80);
    if ($fixed!=='') {
        $existing=$material===null&&isset($data['id'])?query($db,'SELECT material_rule FROM catalog_items WHERE lab_id=? AND id=?',
            [$lab,$data['id']])->fetchColumn():null;
        requireValue(($material??$existing)!=='hidden','Уберите фиксированный материал или разрешите его показ.');
    }
    $reason=array_key_exists('no_input_reason',$data)?text($data,'no_input_reason','Основание работы без исходника',240):null;
    requireValue($reason===null||$reason===''||preg_match('/\p{L}/u',$reason),'Опишите, почему для этой работы можно не получать исходник.');
    $values = [text($data,'name','Наименование',120,true),text($data,'sku','Артикул',48,true),$unit,
        $fixed,money($data['price'] ?? null),$kind,$implant,$hidden,$shade,$material,$reason,$lab];
    try {
        if (isset($data['id'])) {
            if ($kind!==null&&$kind!==query($db,'SELECT journal_kind FROM catalog_items WHERE lab_id=? AND id=?',
                [$lab,$data['id']])->fetchColumn()) requireUnpaired($db,$lab,$data['id']);
            $item = query($db,'UPDATE catalog_items SET tariff_revision=tariff_revision+1,name=?,sku=?,unit=?,material=?,price=?,journal_kind=COALESCE(?,journal_kind),
                implant_required=COALESCE(?,implant_required),implant_hidden=COALESCE(?,implant_hidden),
                shade_rule=COALESCE(?,shade_rule),material_rule=COALESCE(?,material_rule),no_input_reason=COALESCE(?,no_input_reason) WHERE lab_id=? AND id=? RETURNING id',
                [...$values,id($data['id'])])->fetchColumn();
            requireValue(is_string($item),'Позиция каталога не найдена.',404);
        } else {
            $item = query($db,"INSERT INTO catalog_items(name,sku,unit,material,price,journal_kind,implant_required,implant_hidden,shade_rule,material_rule,no_input_reason,lab_id)
                VALUES (?,?,?,?,?,COALESCE(?,'ask'),COALESCE(?,false),COALESCE(?,false),COALESCE(?,'auto'),COALESCE(?,'optional'),COALESCE(?,''),?) RETURNING id",$values)->fetchColumn();
        }
    } catch (PDOException $error) {
        if ($error->getCode()==='23505') throw new RequestError('Такой артикул уже есть в каталоге.',409);
        throw $error;
    }
    return ['id'=>$item];
}

// The journal and the portal already split catalogue positions. The ordinary
// form sends one row per construction, including works outside the price list.
function entryUnits(array $items,bool $portal,bool $accept,array $rates,array $overrides=[]): array {
    $out=[];
    foreach ($items as $index=>$item) {
        requireValue(is_array($item),'Проверьте позиции заказа.');
        unset($item['entry_kind'],$item['one_time']);
        $prices=$overrides[$index]??[];
        if (isset($item['catalog_id'])) {
            if ($portal) {
                $out[]=$item;
                continue;
            }
            $quote=$rates[$item['catalog_id']];
            $catalog=officeQuote($quote['item'],$quote);
            $kind=$catalog['journal_kind']??'ask';
            if ($kind==='ask') {
                $kind=$item['unit_mode']??null;
                requireValue(in_array($kind,['single','bridge','model'],true),'Выберите конструкцию в строке работы № '.($index+1).'.');
                $item['entry_kind']=$kind;
            } else {
                requireValue(($item['unit_mode']??null)===$kind,'Вид работы в прайсе изменился. Выберите позицию заново.',409);
            }
            if ($accept||$prices||isset($item['entry_revision'])) {
                requireValue(($item['entry_revision']??null)===$catalog['entry_revision']&&
                    ($item['catalog_price']??null)===$catalog['price'],
                    'Цена или план работ изменились. Выберите работу в прайсе заново.',409);
            }
            if ($accept) {
                requireValue($catalog['template_steps']>0&&!$catalog['extra_billing'],
                    'Проверьте цену и план работ. Пока можно сохранить заявку.',409);
                workFieldValues($catalog,$kind,$item,true,$index+1);
            }
        } else {
            requireValue(!$accept,'Для работы вне прайса сохраните заявку и согласуйте план.',409);
            $kind=$item['unit_mode']??null;
            requireValue(in_array($kind,['single','bridge','set','service'],true),'Выберите единицу расчёта работы вне прайса.');
        }
        $count=countValue($item['quantity']??null,100);
        $teeth=portalTeeth(text($item,'teeth','Зубы FDI',100));
        if ($kind==='model'&&(($item['entry_kind']??null)==='model'||$prices))
            requireValue(!$teeth&&$count===1,'Для модели нужна одна позиция без номеров зубов.');
        if ($accept) {
            if (in_array($kind,['single','bridge'],true))
                requireValue((bool)$teeth,'Укажите зубы для работы № '.($index+1).'.');
            if (in_array($kind,['kit','repair'],true))
                requireValue($teeth||text($item,'work_content','Состав работы',300)!=='','Уточните состав работы № '.($index+1).'.');
        }
        if ($teeth&&in_array($kind,['single','bridge'],true)&&$count!==count($teeth)) {
            // Only an explicitly incomplete request may reserve a place in
            // the list of items for each unknown tooth. No production yet.
            requireValue(!$portal&&!$accept&&!$prices&&($item['partial_teeth']??false)===true
                &&$count>count($teeth)&&$count<=32,'Количество не совпадает с выбранными зубами.');
            // Keep the original kind for intake even for work outside the
            // price list, or when the catalogue changes before clarification.
            $item['entry_kind']=$kind;
        }
        requireValue($kind!=='bridge'||$count>=2,'Укажите минимум два звена моста.');
        $size=$kind==='single'?$count:1;
        requireValue(count($out)+$size<=20,'В наряде может быть до 20 выдаваемых изделий.');
        for ($i=0;$i<$size;$i++) {
            $unit=$kind==='single'?['quantity'=>1,'teeth'=>$teeth[$i]??'']+$item:$item;
            if ($prices) {
                $target=$kind==='single'?'single:'.$unit['teeth']:$kind.':'.implode(',',$teeth).':'.$count;
                if (isset($prices[$target])) {
                    requireValue(!in_array($kind,['single','bridge'],true)||$teeth,'Укажите зубы для разовой цены.');
                    requireValue(hash_equals($catalog['decision_version'],$prices[$target]['version']),
                        'Врач или тариф изменился. Проверьте разовую цену.',409);
                    $unit['one_time']=$prices[$target];
                    unset($prices[$target]);
                }
            }
            if ($accept) requireValue(isset($unit['one_time'])||$catalog['price']>0,
                'Нужна оценка каждого изделия. Пока можно сохранить заявку.',409);
            $out[]=$unit;
        }
        requireValue(!$prices,'Состав работы изменился. Проверьте разовые цены.',409);
    }
    requireValue(count($out)<=20,'В наряде может быть до 20 выдаваемых изделий.');
    return $out;
}

function orderLine(PDO $db, array $user, string $clinic, array $item,?array $catalog=null): array {
    $quantity = countValue($item['quantity'] ?? null,100);
    $catalog ??= isset($item['catalog_id']) ? findCatalogItem($db,$user['lab_id'],$clinic,$item['catalog_id']) : null;
    if ($catalog && isset($item['catalog_price'])) {
        requireValue((string)$item['catalog_price']===(string)$catalog['price'],
            'Цена в каталоге изменилась. Обновите расчёт или выберите позицию заново.',409);
    }
    $price = $catalog ? (int)$catalog['price'] : ($user['clinic_id'] ? 0 : money($item['price'] ?? '0'));
    requireValue($price<=1000000000,'Уточните надбавку клиники. Цена превышает 10 000 000 ₽ за единицу.');
    $teeth = text($item,'teeth','Зубы FDI',100);
    requireValue($teeth === '' || preg_match('/^[1-4][1-8](?:[ ,]+[1-4][1-8])*$/D',$teeth) === 1,
        'Укажите номера постоянных зубов FDI через пробел или запятую.');
    return [
        $catalog['name'] ?? text($item,'name','Конструкция',120,true),
        $teeth,
        $catalog && $catalog['material']!=='' ? $catalog['material'] : text($item,'material','Материал',80),
        text($item,'shade','Оттенок',40),$quantity,$price,$catalog['id'] ?? null,
        $catalog['sku'] ?? '',$catalog['unit'] ?? match($item['unit_mode']??null) {
            'bridge'=>'зв.', 'set'=>'компл.', 'service'=>'усл.', default=>'шт.',
        },$catalog['pricing_source']??'manual',
    ];
}

function insertOrderLine(PDO $db, string $lab, string $order, array $line, ?array $accepted=null,string $implant='',string $content='',?string $entryKind=null): string {
    return (string)query($db,'INSERT INTO order_items(lab_id,order_id,name,teeth,material,shade,quantity,unit_price,catalog_item_id,sku,unit,pricing_source,
        price_snapshot,technical_note,implant_system,price_adjustment,work_content,entry_kind) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?) RETURNING id',
        [$lab,$order,...$line,$accepted?json_encode($accepted['rate'],JSON_THROW_ON_ERROR):null,
            $accepted['note']??'',$accepted['implant_system']??$implant,$accepted['rate']['adjustment']??0,$content,$entryKind])->fetchColumn();
}
