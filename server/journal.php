<?php
declare(strict_types=1);
require_once __DIR__.'/journal-adjustment.php';
require_once __DIR__.'/trial-archive.php';
require_once __DIR__.'/piecework.php';
require_once __DIR__.'/accrual.php';

function journalPilot(PDO $db,array $user): bool {
    return (bool)query($db,'SELECT journal_enabled FROM labs WHERE id=?',[$user['lab_id']])->fetchColumn();
}

function journalEnabled(PDO $db,array $user): bool {
    return canManageClinic($user) && journalPilot($db,$user);
}

function journalReceiptRevision(PDO $db,array $user): int {
    if ($user['role']!=='administrator') return 0;
    return (int)query($db,'SELECT revision FROM dental_journal_receivers WHERE lab_id=? AND member_id=? AND enabled',
        [$user['lab_id'],$user['id']])->fetchColumn();
}

// Portal orders have no journal handover policy. Quote and accept the very same lines
// the office team reviewed, including the current catalog route for each of them.
function portalIntake(PDO $db,array $user,array $order): ?array {
    if ($order['handover_mode']||$order['warranty']||!in_array($order['status'],['new','waiting'],true)||
        !journalEnabled($db,$user)) return null;
    $scope=[$user['lab_id'],$order['id']];
    $items=$order['items']??query($db,'SELECT id,quantity,unit_price,no_charge FROM order_items
        WHERE lab_id=? AND order_id=? ORDER BY id',$scope)->fetchAll();
    $routes=query($db,"SELECT i.id,c.production_template FROM order_items i LEFT JOIN catalog_items c
        ON c.lab_id=i.lab_id AND c.id=i.catalog_item_id WHERE i.lab_id=? AND i.order_id=? ORDER BY i.id",$scope)
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    $revision=query($db,'SELECT max(id) FROM order_price_events WHERE lab_id=? AND order_id=?',$scope)->fetchColumn();
    $rule=clinicAccrualRule($db,$scope[0],$order['clinic_id']);
    $lines=[];
    $extra=false;
    $missing=0;
    $priced=$items!==[];
    foreach ($items as $item) {
        $template=$routes[$item['id']]??'[]';
        if (in_array(false,array_column(json_decode($template,true,16,JSON_THROW_ON_ERROR),'billing_included'),true)) $extra=true;
        if ($template==='[]') $missing++;
        if ((int)$item['unit_price']<=0&&!$item['no_charge']) $priced=false;
        $lines[]=[(string)$item['id'],(int)$item['quantity'],(int)$item['unit_price'],$item['no_charge'],$template];
    }
    return ['version'=>hash('sha256',json_encode([$scope,$order['status'],$revision,$lines,$rule],JSON_THROW_ON_ERROR)),
        'requires_handover'=>$rule['accrual_revision']>0||in_array(true,array_column($items,'no_charge'),true),
        'priced'=>$priced,'missing_plans'=>$missing,'extra_operations'=>$extra]+$rule;
}

function confirmPortalIntake(PDO $db,array $user,array $order,array $data,bool $accept): bool {
    $intake=portalIntake($db,$user,$order);
    if (!$intake) return false;
    requireValue(($data['intake_version']??null)===$intake['version'],
        'Изменились цены, состав или план работ. Обновите заявку и проверьте изменения.',409);
    if ($accept) requireValue($intake['priced'],'Владелец должен назначить цену каждой позиции до приёмки.',409);
    if ($accept && $intake['requires_handover']) {
        requireValue($intake['accrual_basis']!=='review','Владелец должен сверить договор и выбрать основание начисления.',409);
        requireValue(!$intake['extra_operations'],'Для согласованного договора нужны операции, включённые в цену изделий.',409);
        $mode=$data['handover_mode']??null;
        requireValue(in_array($mode,['self','delivery'],true),'Укажите способ выдачи в журнале.');
        requireValue($mode!=='delivery'||!empty($order['branch_snapshot']),'Для доставки нужен филиал клиники.');
        $code=trim($order['case_code']);
        if ($code==='') $code='DL-'.strtoupper(bin2hex(random_bytes(6)));
        requireValue(!query($db,'SELECT 1 FROM orders WHERE lab_id=? AND handover_mode IS NOT NULL AND case_code=?',
            [$user['lab_id'],$code])->fetchColumn(),'В журнале уже есть наряд с таким кодом случая.',409);
        query($db,'UPDATE orders SET handover_mode=?,allow_partial_handoff=?,accrual_basis=?,accrual_revision=?,case_code=?
            WHERE lab_id=? AND id=?',[$mode,(int)$intake['allow_partial_handoff'],$intake['accrual_basis'],
            $intake['accrual_revision'],$code,$user['lab_id'],$order['id']]);
    }
    return true;
}

function journalToday(): string {
    return (new DateTimeImmutable('today',new DateTimeZone('Asia/Yekaterinburg')))->format('Y-m-d');
}

function journalRead(PDO $db,array $user,string $action,array $params): array {
    requireValue(journalEnabled($db,$user),'Журнал недоступен.',403);
    return match ($action) {
        'journal'=>journalRows($db,$user,$params),
        'journal-archive'=>trialOrderCard($db,$user,$params),
        'journal-draft'=>readJournalDraft($db,$user),
        'journal-suggestions'=>journalSuggestions($db,$user,$params),
        'journal-reference'=>journalReference($db,$user,$params),
        'journal-quote'=>journalQuotes($db,$user,$params),
        'journal-sample-options'=>sampleOptions($db,$user,$params),
        'journal-sample-orders'=>awaitingSampleOrders($db,$user,$params),
        default=>throw new RequestError('Раздел не найден.',404),
    };
}

function journalWrite(PDO $db,array $user,string $action,array $data): array {
    requireValue(journalEnabled($db,$user),'Журнал недоступен.',403);
    return match ($action) {
        'journal-rate'=>saveDoctorRate($db,$user,$data),
        'journal-policy'=>saveJournalPolicy($db,$user,$data),
        'journal-accrual'=>changeAccrualRule($db,$user,$data),
        'journal-create'=>acceptJournalOrder($db,$user,$data),
        'journal-draft-save'=>saveJournalDraft($db,$user,$data),
        'journal-draft-clear'=>clearJournalDraft($db,$user,$data['revision']??null),
        'journal-repeat'=>repeatJournalComposition($db,$user,$data),
        'journal-sample-link'=>linkPendingSamples($db,$user,$data),
        'journal-sample-accept','journal-sample-review','journal-sample-replace'=>sampleAction($db,$user,$action,$data),
        'journal-handoff'=>journalHandoff($db,$user,$data),
        'journal-cancel-remainder'=>cancelJournalRemainder($db,$user,$data),
        'journal-payment'=>journalPayment($db,$user,$data),
        default=>throw new RequestError('Команда не найдена.',404),
    };
}

function rateScope(PDO $db,array $user,array $data): array {
    [$lab,$clinic]=clinicScope($db,$user,$data['clinic']??null);
    [$doctor]=orderDoctor($db,$lab,$clinic,$data);
    requireValue((bool)$doctor,'Выберите врача.');
    $item=findCatalogItem($db,$lab,$clinic,$data['catalog_id']??null);
    return [[$lab,$clinic,$doctor,$item['id']],$item];
}

function saveDoctorRate(PDO $db,array $user,array $data): array {
    owner($user);
    [$scope]=rateScope($db,$user,$data);
    $from=optionalDate($data,'valid_from','Действует с');
    $to=optionalDate($data,'valid_to','По');
    $price=money($data['price']??null);
    $revision=$data['revision']??null;
    requireValue($from && (!$to||$to>=$from) && $price>0 && is_int($revision) && $revision>=0,'Проверьте цену, версию и срок тарифа.');
    $args=[$price,$from,$to,$user['id'],...$scope];
    $next=$revision===0?
        query($db,'INSERT INTO doctor_rates(price,valid_from,valid_to,author_id,lab_id,clinic_id,doctor_id,catalog_item_id)
            VALUES (?,?,?,?,?,?,?,?) ON CONFLICT DO NOTHING RETURNING revision',$args)->fetchColumn():
        query($db,'UPDATE doctor_rates SET price=?,valid_from=?,valid_to=?,author_id=?,revision=revision+1
            WHERE lab_id=? AND clinic_id=? AND doctor_id=? AND catalog_item_id=? AND revision=? RETURNING revision',
            [...$args,$revision])->fetchColumn();
    requireValue($next!==false,'Тариф уже изменился. Обновите расчёт.',409);
    return ['revision'=>$next];
}

function saveJournalPolicy(PDO $db,array $user,array $data): array {
    owner($user);
    $scope=clinicScope($db,$user,$data['clinic']??null);
    $allow=$data['allow_partial_handoff']??null;
    requireValue(is_bool($allow),'Укажите правило выдачи.');
    $updated=query($db,'UPDATE clinics SET allow_partial_handoff=? WHERE lab_id=? AND id=? AND allow_partial_handoff<>? RETURNING id',
        [(int)$allow,...$scope,(int)$allow])->fetchColumn();
    requireValue((bool)$updated,'Правило уже изменилось. Обновите расчёт.',409);
    return ['allow_partial_handoff'=>$allow];
}

function journalRate(PDO $db,array $user,array $data): array {
    [$scope,$item]=rateScope($db,$user,$data);
    $today=journalToday();
    $rate=query($db,'SELECT price,valid_from,valid_to,revision FROM doctor_rates
        WHERE lab_id=? AND clinic_id=? AND doctor_id=? AND catalog_item_id=?',$scope)->fetch();
    $active=$rate && $rate['valid_from']<=$today && (!$rate['valid_to']||$rate['valid_to']>=$today);
    $definition=query($db,'SELECT production_template,price FROM catalog_items WHERE lab_id=? AND id=?',
        [$scope[0],$scope[3]])->fetch();
    $template=json_decode($definition['production_template']?:'[]',true,8,JSON_THROW_ON_ERROR);
    $policy=journalAdjustmentPolicy($db,$scope,$user);
    $price=(int)($active?$rate['price']:$item['price']);
    $quote=['source'=>$active?'doctor':$item['pricing_source'],'price'=>$price,'as_of'=>$today,
        'revision'=>(int)($rate['revision']??0),'catalog_id'=>$scope[3],'doctor_id'=>$scope[2],'clinic'=>$scope[1]];
    $quote+=array_intersect_key($item,array_flip(['name','sku','unit','material','journal_kind','implant_required']));
    $quote['currency']='RUB';
    $quote['clinic_bp']=$policy['clinic_bp'];
    $quote['pricing_revision']=$policy['pricing_revision'];
    $quote['eligible']=!$active&&$item['pricing_source']!=='contract';
    $quote['base_price']=$quote['eligible']?(int)$definition['price']:$price;
    $quote+=clinicAccrualRule($db,$scope[0],$scope[1]);
    $reason=match (true) {
        $quote['accrual_basis']==='review'=>'Владелец должен сверить договор и выбрать основание начисления в разделе «Клиники».',
        !$template=>'Владелец должен добавить шаблон производства в каталоге.',
        in_array(false,array_column($template,'billing_included'),true)=>'Для наряда выберите работу с включёнными операциями.',
        default=>null,
    };
    $quote['version']=hash('sha256',json_encode([$quote,$item,$template],JSON_THROW_ON_ERROR));
    return $quote+$policy+['can_waive'=>$user['role']==='owner'&&!$reason,
        'reason'=>$reason??($quote['base_price']<=0?'Нужна оценка. Владелец указывает цену или согласует бесплатную работу.':null),
        'rate'=>$user['role']==='owner'&&$rate?$rate:null];
}

function journalSuggestions(PDO $db,array $user,array $params): array {
    $term=text($params,'q','Поиск врача',100);
    $lab=$user['lab_id'];
    $base="SELECT d.id,d.name,d.specialty,c.id AS clinic_id,c.name AS clinic,c.inn
        FROM clinic_doctors d JOIN clinics c ON c.lab_id=d.lab_id AND c.id=d.clinic_id";
    if ($term!=='') {
        return ['doctors'=>query($db,"$base WHERE d.lab_id=? AND d.active
            AND strpos(dental_fold(d.name||' '||d.specialty||' '||c.name||' '||c.inn),dental_fold(?))>0
            ORDER BY d.name,c.name,d.id LIMIT 30",[$lab,$term])->fetchAll()];
    }
    $recent="WITH recent AS (SELECT id,number,doctor_id,clinic_id FROM orders
        WHERE lab_id=? AND status<>'canceled' AND handover_mode IS NOT NULL ORDER BY number DESC LIMIT 100)";
    $doctors=query($db,"$recent $base JOIN recent r ON r.doctor_id=d.id AND r.clinic_id=d.clinic_id
        WHERE d.lab_id=? AND d.active GROUP BY d.id,c.id ORDER BY max(r.number) DESC LIMIT 4",[$lab,$lab])->fetchAll();
    $works=query($db,"$recent SELECT c.id,c.name,c.sku,c.unit,c.material,c.journal_kind,c.implant_required
        FROM recent r JOIN order_items i ON i.order_id=r.id AND i.lab_id=? AND i.canceled_at IS NULL
        JOIN catalog_items c ON c.lab_id=i.lab_id AND c.id=i.catalog_item_id AND c.active
        GROUP BY c.id ORDER BY max(r.number) DESC,c.name,c.id LIMIT 4",[$lab,$lab])->fetchAll();
    return ['doctors'=>$doctors,'works'=>$works];
}

function journalQuotes(PDO $db,array $user,array $params): array {
    if (!isset($params['catalog_ids'])) return journalRate($db,$user,$params);
    $ids=explode(',',text($params,'catalog_ids','Работы',740,true));
    requireValue(count($ids)<=20,'За один раз можно выбрать до 20 работ.');
    $rates=[];
    foreach (array_unique($ids) as $catalog) {
        $params['catalog_id']=id($catalog);
        $rates[$catalog]=journalRate($db,$user,$params);
    }
    return $rates;
}

// A work is a catalog selection. Each independent crown is a separate deliverable.
// A bridge remains one deliverable even when its charge and norms use several links.
function journalComposition(PDO $db,array $user,array $data,string $mode,?array $archiveItems=null): array {
    $works=array_key_exists('works',$data)?$data['works']:[$data];
    requireValue(is_array($works)&&array_is_list($works)&&count($works)>0&&count($works)<=20,'Добавьте от 1 до 20 работ.');
    if ($archiveItems!==null) {
        owner($user);
        requireValue(count($archiveItems)===count($works),'Проверьте состав прежнего наряда.');
    }
    $items=$units=$inputs=$seen=$rates=[];
    $scope=['clinic'=>$data['clinic']??null,'doctor_id'=>$data['doctor_id']??null];
    foreach ($works as $index=>$work) {
        $position=$index+1;
        requireValue(is_array($work)&&!empty($work['catalog_id']),"Работа № $position. Выберите позицию каталога.");
        $catalog=id($work['catalog_id']);
        $rate=$rates[$catalog]??=journalRate($db,$user,$scope+['catalog_id'=>$catalog]);
        requireValue(hash_equals($rate['version'],text($work,'version','Версия цены',64,true)),
            "Работа № $position. Изменились врач, тариф, условия клиники или шаблон. Обновите расчёт.",409);
        // Only resumeWork can supply records from the saved copy. Never trust a browser-supplied price.
        if ($archiveItems!==null) {
            $archived=$archiveItems[$index];
            $key=$archived['key'];
            requireValue($archived['unit']===$rate['unit']&&is_int($archived['price']??null)&&
                $archived['price']>=0&&$archived['price']<=1000000000,"Сверьте единицу и цену изделия $key.");
            requireValue(!$rate['reason']||($rate['price']===0&&$rate['can_waive']),
                "Изделие $key. ".($rate['reason']??''),409);
            requireValue(($archived['price']===0)===array_key_exists('no_charge_reason',$work),
                $archived['price']===0?"Укажите основание бесплатной работы по изделию $key.":
                    "В архиве у изделия $key есть цена. Проверьте копию до переноса.");
            $rate=['source'=>'legacy','price'=>$archived['price'],'legacy_key'=>$key,
                'current_price'=>$rate['price'],'current_source'=>$rate['source'],'reason'=>null]+$rate;
        }
        $basis=null;
        if (array_key_exists('no_charge_reason',$work)) {
            $basis=noChargeReason($user,$work,'no_charge_reason');
            requireValue($rate['can_waive'],"Работа № $position. ".($rate['reason']??''),409);
            $rate['quoted_price']=$rate['price'];
            $rate['quoted_source']=$rate['source'];
            if ($archiveItems===null) $rate['source']='override';
            $rate['price']=0;
        } else requireValue(!$rate['reason'],"Работа № $position. ".($rate['reason']??''),409);
        if ($archiveItems===null&&$basis===null&&$rate['eligible']) {
            $rate['price']=$rate['base_price'];
            $rate['source']='catalog';
        }
        unset($rate['rate'],$rate['reason'],$rate['can_waive'],$rate['eligible'],$rate['base_price'],
            $rate['max_discount'],$rate['discount_revision']);
        $teeth=$work['teeth']??null;
        $kind=text($work,'kind','Вид работы',12,true);
        requireValue(in_array($kind,['single','bridge','model'],true)&&is_array($teeth)&&array_is_list($teeth)
            &&count($teeth)<=32,"Работа № $position. Выберите вид работы и зубы.");
        requireValue($rate['journal_kind']==='ask'||$rate['journal_kind']===$kind,"Работа № $position. Проверьте вид конструкции в каталоге.");
        requireValue(match ($kind) {
            'single'=>count($teeth)>0 && count($teeth)<=20,
            'bridge'=>count($teeth)>=2,
            'model'=>!$teeth,
        },"Работа № $position. Проверьте количество и состав изделий.");
        foreach ($teeth as $tooth) {
            requireValue(is_string($tooth)&&preg_match('/^[1-4][1-8]$/D',$tooth)===1,'Проверьте номера FDI.');
            requireValue(!isset($seen[$tooth]),"Зуб $tooth выбран дважды. Проверьте работу № $position.");
            $seen[$tooth]=true;
        }
        if ($kind==='model') {
            requireValue(!isset($seen[$catalog]),"Работа № $position. Такая модель уже добавлена.");
            $seen[$catalog]=true;
        }
        $base=['catalog_id'=>$catalog,'shade'=>text($work,'shade',"Оттенок работы № $position",40,$kind!=='model'),
            'material'=>text($work,'material','Материал',80)];
        $note=text($work,'note','Комментарий для техника',500);
        $implant=text($work,'implant_system',"Система импланта для работы № $position",100,$rate['implant_required']);
        $lines=$kind==='single'?array_map(fn($t)=>$base+['quantity'=>1,'teeth'=>$t],$teeth):
            [$base+['quantity'=>max(1,count($teeth)),'teeth'=>implode(' ',$teeth)]];
        requireValue(count($lines)+count($items)<=20,'В наряде может быть до 20 выдаваемых изделий.');
        array_push($inputs,...journalInputKinds($work,count($lines)));
        $rate+=['kind'=>$kind,'work_number'=>$position,'handover_mode'=>$mode];
        foreach ($lines as $line) {
            $items[]=$line;
            $units[]=['rate'=>$rate,'note'=>$note,'implant_system'=>$implant,'no_charge_reason'=>$basis];
        }
    }
    if ($archiveItems===null) journalAllocate($units,$items,orderAdjustmentRule($user,$data,reset($rates)));
    $first=$units[0]['rate'];
    $title=$first['name'].(count($works)>1?' и ещё '.(count($works)-1):'');
    return [$first,$title,$items,$units,$inputs];
}

function clinicReferenceKey(string $value): string {
    return trim(preg_replace('/^№ *| +/u',' ',preg_replace('/\s+/u',' ',$value)));
}

function requireNewClinicWork(PDO $db,array $scope,string $reference,string $case=''): void {
    if ($reference===''&&$case==='') return;
    $prior=query($db,"SELECT 1 FROM clinic_openings c
        CROSS JOIN LATERAL jsonb_array_elements(c.snapshot->'payer'->'billed') b
        WHERE c.lab_id=? AND c.clinic_id=? AND
          (dental_fold(b->>'number')=dental_fold(NULLIF(?,'')) OR dental_fold(b->>'case')=dental_fold(NULLIF(?,''))) LIMIT 1",
        [...$scope,$reference,$case])->fetchColumn();
    requireValue(!$prior,'Этот наряд уже учтён при переносе расчётов. Проверьте прежний номер в архиве.',409);
}

function journalReference(PDO $db,array $user,array $params): array {
    [$lab,$clinic]=clinicScope($db,$user,$params['clinic']??null);
    $raw=text($params,'reference','Номер клиники',80);
    $reference=clinicReferenceKey($raw);
    requireValue($raw===''||($reference!==''&&!preg_match('/\p{C}/u',$raw)),'Проверьте номер клиники.');
    // Orders are numbered monotonically. Another acceptance invalidates the previously shown list.
    $matches=$reference===''?[]:query($db,"SELECT id,number,case_code,doctor,due_on FROM orders
        WHERE lab_id=? AND clinic_id=? AND clinic_reference<>'' AND dental_fold(clinic_reference)=dental_fold(?)
        ORDER BY number DESC LIMIT 10",[$lab,$clinic,$reference])->fetchAll();
    return ['reference'=>$reference,'matches'=>$matches,'confirmation'=>$matches?
        hash('sha256',json_encode([$lab,$clinic,$reference,array_column($matches,'id')],JSON_THROW_ON_ERROR)):null];
}

function acceptJournalOrder(PDO $db,array $user,array $data): array {
    // Same transaction as order, stock and pickup. A failed acceptance restores the draft.
    if (array_key_exists('draft_revision',$data)) clearJournalDraft($db,$user,$data['draft_revision']);
    $mode=$data['handover_mode']??null;
    requireValue(in_array($mode,['self','delivery'],true),'Выберите способ выдачи.');
    [$first,$title,$items,$units,$inputs]=journalComposition($db,$user,$data,$mode);
    if (array_key_exists('expected_changes',$data))
        requireValue($data['expected_changes']===array_map(static fn($u)=>$u['rate']['adjustment']??0,$units),
            'Распределение суммы изменилось. Обновите расчёт.',409);
    // writeWorkspace holds the lab row lock. Recheck even if the form reported no matches.
    $ref=journalReference($db,$user,$data);
    requireNewClinicWork($db,[$user['lab_id'],$first['clinic']],$ref['reference']);
    if ($ref['matches']) requireValue(($data['reference_confirmation']??null)===$ref['confirmation'],
        'Номер клиники уже есть в журнале. Проверьте совпадения и подтвердите отдельный случай.',409);
    $source=array_diff($inputs,['physical'])?'digital':'physical';
    if ($mode==='delivery') requireValue(!empty($data['branch']),'Выберите филиал для доставки.');
    $code='DL-'.strtoupper(bin2hex(random_bytes(6)));
    $order=createOrder($db,$user,['clinic'=>$first['clinic'],'doctor_id'=>$first['doctor_id'],'branch'=>$data['branch']??null,
        'title'=>$title,'source'=>$source,'priority'=>'normal','case_code'=>$code,'items'=>$items,'due_on'=>$data['due_on']??null],
        ['units'=>$units,'handover_mode'=>$mode,'allow_partial_handoff'=>$first['allow_partial_handoff']]);
    if ($ref['reference']!=='') query($db,'UPDATE orders SET clinic_reference=?,reference_duplicate_of=?
        WHERE lab_id=? AND clinic_id=? AND id=?',[$ref['reference'],$ref['matches'][0]['id']??null,
            $user['lab_id'],$first['clinic'],$order['id']]);
    configureJournalInputs($db,$user,$order['id'],$inputs,$data['samples']??null);
    applyChange($db,$user,'status',['id'=>$order['id'],'status'=>'accepted']);
    return $order+['case_code'=>$code];
}

function journalHandoff(PDO $db,array $user,array $data): array {
    $order=visibleOrder($db,$user,$data['id']??null);
    requireValue($order['handover_mode']==='self'&&in_array($order['status'],['production','quality','ready'],true),
        'Сдать можно только проверенные изделия на самовывоз.',409);
    requireActiveProduction($order);
    requireReviewedCadForItems($db,$order,$data['item_ids']??null);
    $receipt=recordHandoff($db,$user,$order,$data);
    if ($receipt['complete']) {
        query($db,"UPDATE orders SET status='delivered',delivery_draft=NULL WHERE lab_id=? AND id=?",[$user['lab_id'],$order['id']]);
        addEvent($db,$user,$order['id'],'delivered');
    }
    return $receipt;
}

// Called inside the same lab transaction as the change of custody.
function recordHandoff(PDO $db,array $user,array $order,array $data): array {
    $scope=[$user['lab_id'],$order['id']];
    $recipient=text($data,'recipient','Получатель',140,true);
    $date=optionalDate($data,'handed_on','Дата сдачи');
    $ids=$data['item_ids']??null;
    requireValue(is_array($ids)&&array_is_list($ids)&&count($ids)>0&&count($ids)<=20,'Подтвердите состав выдачи.');
    foreach ($ids as $item) requireValue(is_string($item)&&preg_match('/^[1-9][0-9]{0,18}$/D',$item)===1,'Проверьте изделие.');
    requireValue(count(array_unique($ids))===count($ids),'Изделие указано дважды.');
    $items=query($db,"SELECT i.id::text AS id,i.quantity*i.unit_price+i.price_adjustment AS amount,c.handoff_id,i.no_charge,
        (i.quality_checked_at AT TIME ZONE 'Asia/Yekaterinburg')::date AS checked_on,
        EXISTS(SELECT 1 FROM production_tasks t WHERE t.lab_id=i.lab_id AND t.order_id=i.order_id
            AND t.item_id=i.id AND t.finished_at IS NULL) AS pending
        FROM order_items i LEFT JOIN order_handoff_items c ON c.lab_id=i.lab_id AND c.order_id=i.order_id AND c.item_id=i.id
        WHERE i.lab_id=? AND i.order_id=? ORDER BY i.id FOR UPDATE OF i",$scope)->fetchAll();
    if (!$order['allow_partial_handoff']) requireValue(count($ids)===count($items),'Клиника принимает только полный комплект.');
    $remaining=array_filter($items,fn($i)=>!$i['handoff_id']);
    requireValue(!array_diff($ids,array_column($remaining,'id'))&&array_sum(array_column($items,'amount'))===(int)$order['total'],
        'Проверьте стоимость и состав. Повторная выдача запрещена.',409);
    $selected=array_filter($remaining,fn($i)=>in_array($i['id'],$ids,true));
    foreach ($selected as $item) {
        requireValue($item['amount']>0||$item['no_charge']||$order['warranty'],'Укажите основание бесплатной работы.',409);
        requireValue($item['checked_on']&&!$item['pending'],'Сначала завершите операции и контроль качества каждого выбранного изделия.',409);
        requireValue($date&&$date>=$item['checked_on']&&$date<=journalToday(),'Сдача возможна с даты проверки до сегодняшнего дня.');
    }
    $complete=count($remaining)===count($selected);
    if ($complete) requireValue(in_array($order['status'],['ready','transferred'],true)&&$order['quality_checked_at'],
        'Проверьте готовность наряда.',409);
    $amount=array_sum(array_column($selected,'amount'));
    if ($amount>0&&!readyContract($order)) requireOpenPostingDay($db,[$scope[0],$order['clinic_id']],$date);
    if ($complete && readyContract($order) && $order['total']>0) requireValue(hasReadyAccrual($db,$order),'Проверьте начисление по готовности.',409);
    $handoff=query($db,'INSERT INTO order_handoffs(lab_id,order_id,recipient,handed_on,author_id) VALUES (?,?,?,?,?) RETURNING id',
        [...$scope,$recipient,$date,$user['id']])->fetchColumn();
    foreach ($selected as $item) {
        $params=[...$scope,$item['id'],$handoff];
        if ($order['warranty']) {
            requireValue((int)$item['amount']===0,'У гарантийного изделия не должно быть цены.',409);
            query($db,'INSERT INTO warranty_handoff_items(lab_id,order_id,item_id,handoff_id) VALUES (?,?,?,?)',$params);
        } elseif ($item['no_charge']) {
            query($db,'INSERT INTO free_handoff_items(lab_id,order_id,item_id,handoff_id) VALUES (?,?,?,?)',$params);
        } elseif (readyContract($order)) {
            query($db,'INSERT INTO ready_handoff_items(lab_id,order_id,item_id,handoff_id,amount) VALUES (?,?,?,?,?)',[...$params,$item['amount']]);
        } else {
            query($db,'INSERT INTO order_charges(lab_id,order_id,item_id,handoff_id,amount) VALUES (?,?,?,?,?)',[...$params,$item['amount']]);
        }
    }
    return ['id'=>$order['id'],'handoff_id'=>$handoff,'charged'=>readyContract($order)?0:$amount,'complete'=>$complete];
}

function cancelJournalRemainder(PDO $db,array $user,array $data): array {
    owner($user);
    $order=visibleOrder($db,$user,$data['id']??null);
    $scope=[$user['lab_id'],$order['id']];
    noOpenFitting($db,$scope);
    requireValue($order['handover_mode']&&$order['allow_partial_handoff']&&
        in_array($order['status'],['production','quality','ready','transferred'],true),
        'Для этого наряда отмена остатка недоступна.',409);
    requireValue(!hasReadyAccrual($db,$order),'Наряд уже начислен по готовности. Изменение суммы требует корректировки.',409);
    $reason=text($data,'reason','Причина отмены',350,true);
    $ids=$data['item_ids']??null;
    requireValue(is_array($ids)&&array_is_list($ids)&&$ids!==[]&&count($ids)<=20,'Подтвердите состав отмены.');
    foreach ($ids as $id) requireValue(is_string($id),'Проверьте изделие.');
    $remaining=query($db,'SELECT i.id::text FROM order_items i WHERE i.lab_id=? AND i.order_id=?
        AND i.canceled_at IS NULL AND NOT EXISTS (SELECT 1 FROM order_handoff_items c
            WHERE c.lab_id=i.lab_id AND c.order_id=i.order_id AND c.item_id=i.id) FOR UPDATE',$scope)->fetchAll(PDO::FETCH_COLUMN);
    $charged=query($db,'SELECT sum(amount) FROM order_handoff_items WHERE lab_id=? AND order_id=?',$scope)->fetchColumn();
    sort($ids,SORT_STRING);
    sort($remaining,SORT_STRING);
    requireValue($charged!==null&&$charged!==false&&$remaining===$ids,'Состав изменился. Можно отменить только весь невыданный остаток.',409);
    $charged=(int)$charged;
    requireValue(!query($db,'SELECT 1 FROM production_tasks WHERE lab_id=? AND order_id=?
        AND started_at IS NOT NULL AND finished_at IS NULL LIMIT 1',$scope)->fetchColumn(),
        'Завершите активные задания и зафиксируйте фактический расход.',409);
    requireValue(!query($db,"SELECT 1 FROM logistics_requests WHERE lab_id=? AND order_id=?
        AND status IN ('on_way','picked_up') LIMIT 1",$scope)->fetchColumn(),
        'Сначала завершите визит и верните оставшиеся места в лабораторию.',409);
    if ($order['handover_mode']==='delivery') closeReturnedDeliveryRemainders($db,$user,$order);
    withdrawUncollectedSamples($db,$user,$order['id']);
    cancelPendingOrderVisits($db,$user,$order['id']);
    endProductionPause($db,$user,$order,'canceled');
    query($db,'UPDATE order_items SET canceled_at=now(),canceled_by=?,cancel_reason=?
        WHERE lab_id=? AND order_id=? AND id=ANY(?::bigint[])',[$user['id'],$reason,...$scope,'{'.implode(',',$remaining).'}']);
    // Close the queue before allocation, so released stock can only go to other work.
    query($db,"UPDATE orders SET status='delivered',total=?,delivery_draft=NULL WHERE lab_id=? AND id=?",[$charged,...$scope]);
    releaseOrderStock($db,$user,$order['id']);
    $materials=clearTaskReserves($db,$scope);
    cancelPendingProductionReserve($db,$user,$order['id'],null,'Остаток наряда отменён.');
    foreach (array_unique($materials) as $material) allocateProductionMaterial($db,$user,$material);
    addEvent($db,$user,$order['id'],'delivered');
    includePiecework($db,$scope);
    postReadyAccrual($db,$user,$order);
    return ['id'=>$order['id'],'canceled_items'=>$remaining,'total'=>$charged];
}

function journalPayment(PDO $db,array $user,array $data): array {
    owner($user);
    $order=visibleOrder($db,$user,$data['id']??null);
    $scope=[$user['lab_id'],$order['id']];
    requireValue(!$order['warranty'],'По гарантии оплата не требуется.',409);
    requireValue($order['total']>0,'По этому наряду нет суммы к оплате.',409);
    $handoff=query($db,'SELECT min(charged_on) FROM dental_charge_events WHERE lab_id=? AND order_id=?',$scope)->fetchColumn();
    requireValue((bool)$handoff,readyContract($order)?'Сначала завершите ОТК всего наряда.':'Сначала подтвердите получение изделий.',409);
    $amount=money($data['amount']??null);
    $ref=text($data,'reference','Номер платежа',100,true);
    $day=optionalDate($data,'received_on','Дата оплаты');
    requireValue($amount>0 && $day && $day<=journalToday() && $day>=$handoff,'Проверьте сумму и дату поступления.');
    $doc=query($db,"SELECT id FROM dental_current_documents WHERE lab_id=? AND order_id=? AND kind='invoice'",
        [$scope[0],documentBillingAnchor($db,...$scope)])->fetchColumn();
    $prior=query($db,'SELECT amount,received_on FROM payments WHERE lab_id=? AND (order_id=? OR (order_id IS NULL AND document_id=?)) AND reference=?',
        [...$scope,$doc?:null,$ref])->fetch();
    if ($prior) {
        requireValue((int)$prior['amount']===$amount && $prior['received_on']===$day,'Платёж уже зарегистрирован с другими данными.',409);
        return ['ok'=>true];
    }
    requireOpenPostingDay($db,[$scope[0],$order['clinic_id']],$day);
    requireValue(!query($db,'SELECT 1 FROM payments p LEFT JOIN documents d ON d.id=p.document_id AND d.lab_id=p.lab_id
        JOIN orders o ON o.lab_id=p.lab_id AND o.id=COALESCE(p.order_id,d.order_id)
        WHERE p.lab_id=? AND o.clinic_id=? AND p.reference=? LIMIT 1',[$scope[0],$order['clinic_id'],$ref])->fetchColumn(),
        'Платёж с этим номером уже учтён в другом наряде. Проверьте сверку.',409);
    if ($doc) {
        $bills=journalInvoiceShares(true);
        $due=query($db,"SELECT due FROM ($bills) billed WHERE order_id=?",[$scope[0],$order['clinic_id'],$order['id']])->fetchColumn();
        requireValue($due!==false&&$amount<=(int)$due,'Сумма превышает остаток по наряду.',409);
        addPayment($db,$user,['id'=>$doc,'amount'=>$data['amount'],'reference'=>$ref]);
        query($db,'UPDATE payments SET received_on=?,order_id=? WHERE lab_id=? AND document_id=? AND reference=?',
            [$day,$order['id'],$scope[0],$doc,$ref]);
    } else {
        requireUnusedReference($db,[$scope[0],$order['clinic_id']],$ref);
        $balance=query($db,'SELECT sum(amount)-(SELECT COALESCE(sum(amount),0) FROM payments WHERE lab_id=? AND order_id=?)
            -(SELECT COALESCE(sum(amount),0) FROM dental_open_allocations WHERE lab_id=? AND order_id=?)
            FROM order_charges WHERE lab_id=? AND order_id=?',[...$scope,...$scope,...$scope])->fetchColumn();
        requireValue($amount<=(int)$balance+releasedAdjustment($db,$order),'Сумма превышает остаток по наряду.',409);
        query($db,'INSERT INTO payments(lab_id,order_id,amount,reference,received_on,author_id) VALUES (?,?,?,?,?,?)',
            [...$scope,$amount,$ref,$day,$user['id']]);
    }
    return ['ok'=>true];
}

function journalRows(PDO $db,array $user,array $params): array {
    $owner=$user['role']==='owner';
    $receiptRevision=journalReceiptRevision($db,$user);
    $finance=$owner||$receiptRevision>0;
    $filter=$params['filter']??'open';
    $day=journalToday();
    $lab=$user['lab_id'];
    $term=clinicReferenceKey(text($params,'q','Поиск',100));
    $page=min(100000,max(1,(int)($params['page']??1)));
    $offset=($page-1)*30;
    $where=match ($filter) {
        'open'=>'active OR attention'.($finance?' OR balance>0':''),
        'today'=>'due_on=today OR fitting_date=today OR handed_on=today OR visit_today',
        'attention'=>'attention',
        'debt'=>$owner?'balance>0':throw new RequestError('Нет доступа к расчётам.',403),
        'all'=>'true',
        default=>throw new RequestError('Неизвестный фильтр.',422),
    };
    $scope=[$day,$term,$lab];
    $single=isset($params['id']);
    $extra='';
    if ($single) {
        $extra='AND o.id=?';
        $scope[]=id($params['id']);
        $where='true';
        $offset=0;
    }
    $money=$finance?'COALESCE(inv.due,charges.amount+COALESCE(adj.delta,0)-COALESCE(cash.paid,0)-COALESCE(credits.paid,0),0)':'NULL::bigint';
    $ledger=$finance?'LEFT JOIN ('.journalInvoiceShares(false).') inv ON inv.order_id=o.id
        LEFT JOIN dental_released_adjustments adj ON adj.lab_id=o.lab_id AND adj.order_id=o.id
        LEFT JOIN (SELECT order_id,sum(amount) AS paid FROM payments WHERE lab_id=? AND document_id IS NULL GROUP BY order_id)
            cash ON cash.order_id=o.id
        LEFT JOIN (SELECT order_id,sum(amount) AS paid FROM dental_open_allocations WHERE lab_id=? GROUP BY order_id)
            credits ON credits.order_id=o.id':'';
    $args=array_slice($scope,0,2);
    if ($finance) array_push($args,$lab,$lab,$lab);
    array_push($args,...array_slice($scope,2));
    // Locate the active order only inside the same filtered, authorised result.
    // An order that has left the queue cannot reveal its neighbours.
    $start=(string)$offset;
    if (!$single&&isset($params['anchor'])) {
        $args[]=id($params['anchor']);
        $start="(SELECT COALESCE((SELECT ((row_no-1)/30)*30 FROM indexed WHERE id=?),$offset))";
    }
    $result=query($db,"WITH input AS (SELECT ?::date AS today,dental_fold(?::text) AS term), base AS (
        SELECT o.lab_id AS scope_lab,o.id,o.number,o.title,o.case_code,o.clinic_reference,o.reference_duplicate_of,o.clinic_id,c.name AS clinic,o.doctor,o.doctor_id,o.status,o.source,
            (o.created_at AT TIME ZONE 'Asia/Yekaterinburg')::date AS created_on,
            o.due_on,o.handover_mode,o.warranty,o.total,o.branch_snapshot->>'name' AS branch,o.planned_production,
            fit.visit_date AS fitting_date,left(fit.window_from::text,5) AS fitting_time,fit.status AS fitting_status,
            fit.conflict AS fitting_conflict,fit.can_pack AS fitting_ready,least(o.due_on,fit.visit_date) AS control_date,
            o.production_paused_at IS NOT NULL AS paused,o.delivery_draft IS NOT NULL AS draft_ready,
            o.status NOT IN ('canceled','delivered','closed') AS active,inp.today,
            CASE WHEN o.number::text=regexp_replace(inp.term,'^№ *','') THEN 3
                WHEN dental_fold(o.case_code)=inp.term AND inp.term<>'' THEN 2
                WHEN inp.term<>'' AND dental_fold(o.clinic_reference)=inp.term THEN 1 ELSE 0 END AS exact,
            o.allow_partial_handoff,o.accrual_basis,o.accrual_revision,h.handed_on,h.first_handed_on,
            charges.first_charged_on,
            COALESCE(charges.amount,CASE WHEN charges.handed_count>0 THEN 0 END) AS charged,
            $money AS balance,
            charges.handed_count,i.item_count,i.checked_count,i.pending_quality,i.canceled_count,i.unpriced,
            o.planned_production AND i.unplanned AS needs_plan,
            i.works,i.teeth,i.shades,t.shortage,t.unassigned,t.assignee,o.branch_snapshot->>'id' AS branch_id,
            COALESCE(i.missing_sample,false) AS missing_sample,sp.next_pickup,
            COALESCE(i.missing_sample AND sp.unassigned_samples,false) AS unassigned_samples,
            COALESCE(sp.awaiting_receipt,false) AS awaiting_receipt,COALESCE(sp.awaiting_review,false) AS awaiting_review,
            COALESCE(sp.rejected,false) AS rejected_sample,COALESCE(sp.need_return,false) AS need_return,
            COALESCE(sp.visit_today,false) OR EXISTS(SELECT 1 FROM logistics_requests l WHERE l.lab_id=o.lab_id AND l.order_id=o.id
                AND l.status<>'canceled' AND l.visit_date=inp.today) AS visit_today,
            EXISTS(SELECT 1 FROM cad_series s WHERE s.lab_id=o.lab_id AND s.order_id=o.id) AS has_files,
            CASE WHEN o.status IN ('accepted','production','modeling','quality') THEN
                CASE WHEN i.has_samples AND o.source='physical' THEN false
                WHEN o.source='digital' THEN NOT COALESCE(dental_source_ready(o.lab_id,o.id,o.digital_source_ref),false)
                ELSE NOT EXISTS(SELECT 1 FROM logistics_requests l WHERE l.lab_id=o.lab_id AND l.order_id=o.id
                    AND l.kind='pickup' AND l.status='completed') END ELSE false END AS missing_source
        FROM orders o CROSS JOIN input inp JOIN clinics c ON c.lab_id=o.lab_id AND c.id=o.clinic_id
        LEFT JOIN LATERAL (SELECT f.visit_date,f.window_from,f.status,f.conflict,
            NOT EXISTS(SELECT 1 FROM fitting_items fi JOIN production_tasks t ON t.id=fi.checkpoint
                WHERE fi.lab_id=f.lab_id AND fi.fitting_id=f.id AND t.finished_at IS NULL) AS can_pack
            FROM order_fittings f WHERE f.lab_id=o.lab_id AND f.order_id=o.id AND f.status NOT IN ('completed','canceled')
            ORDER BY f.visit_date,f.window_from,f.id LIMIT 1) fit ON true
        LEFT JOIN LATERAL (SELECT min(handed_on) AS first_handed_on,max(handed_on) AS handed_on
            FROM order_handoffs WHERE lab_id=o.lab_id AND order_id=o.id) h ON true
        LEFT JOIN LATERAL (SELECT sum(amount) AS amount,min(charged_on) AS first_charged_on,
            (SELECT count(*) FROM order_handoff_items handed WHERE handed.lab_id=o.lab_id AND handed.order_id=o.id) AS handed_count
            FROM dental_charge_events WHERE lab_id=o.lab_id AND order_id=o.id) charges ON true
        $ledger
        LEFT JOIN LATERAL (SELECT
            count(*)=0 AS unassigned_samples,
            (array_agg(jsonb_build_object('id',p.id,'date',p.visit_date,'start',left(p.window_from::text,5),
                'end',left(p.window_to::text,5),'status',p.status,'assigned',p.courier<>'')
                ORDER BY p.visit_date,p.window_from,p.id) FILTER (WHERE s.state='origin' AND p.status NOT IN ('canceled','completed')))[1] AS next_pickup,
            bool_or(s.state='courier') AS awaiting_receipt,
            bool_or(s.state='received' AND v.shipment_id IS NULL) AS awaiting_review,
            bool_or((v.decision='rejected' OR p.status='canceled') AND EXISTS (SELECT 1 FROM sample_items b WHERE b.lab_id=a.lab_id
                AND b.order_id=a.order_id AND b.shipment_id=s.id AND b.replaced_at IS NULL)) AS rejected,
            bool_or((o.status='canceled' OR dental_sample_canceled(a.lab_id,a.order_id,s.id)) AND s.state='received' AND NOT EXISTS(
                SELECT 1 FROM logistics_shipments ret JOIN logistics_requests r ON r.lab_id=ret.lab_id AND r.id=ret.request_id
                WHERE ret.lab_id=a.lab_id AND ret.return_sample_id=s.id AND r.status<>'canceled')) AS need_return,
            bool_or(NOT p.local_intake AND p.visit_date=inp.today AND p.status<>'canceled') AS visit_today
            FROM sample_assignments a JOIN logistics_shipments s ON a.shipment_id=s.id AND s.lab_id=a.lab_id
            JOIN logistics_requests p ON p.lab_id=a.lab_id AND p.id=a.request_id
            LEFT JOIN sample_reviews v ON v.lab_id=a.lab_id AND v.shipment_id=s.id
            WHERE a.lab_id=o.lab_id AND a.order_id=o.id AND a.withdrawn_at IS NULL) sp ON true
        LEFT JOIN LATERAL (SELECT string_agg(DISTINCT name,', ') AS works,string_agg(sku,' ') AS codes,
            string_agg(NULLIF(teeth,''),', ' ORDER BY id) AS teeth,string_agg(DISTINCT NULLIF(shade,''),', ') AS shades,
            count(*) AS item_count,count(quality_checked_at) AS checked_count,count(canceled_at) AS canceled_count,
            bool_or(unit_price<=0 AND NOT no_charge AND canceled_at IS NULL) AS unpriced,
            bool_or(canceled_at IS NULL AND NOT EXISTS(SELECT 1 FROM production_tasks pt
                WHERE pt.lab_id=oi.lab_id AND pt.order_id=oi.order_id AND pt.item_id=oi.id)) AS unplanned,
            bool_or(input_kind IN ('physical','both')) AS has_samples,
            bool_or(input_kind IN ('physical','both') AND canceled_at IS NULL AND
                NOT dental_samples_ready(oi.lab_id,oi.order_id,oi.id)) AS missing_sample,
            bool_or(quality_checked_at IS NULL AND NOT EXISTS(SELECT 1 FROM dental_open_fitting_items f
                WHERE f.lab_id=oi.lab_id AND f.item_id=oi.id) AND EXISTS (SELECT 1 FROM production_tasks t
                WHERE t.lab_id=oi.lab_id AND t.order_id=oi.order_id AND t.item_id=oi.id
                GROUP BY t.item_id HAVING bool_and(t.finished_at IS NOT NULL))) AS pending_quality
            FROM order_items oi WHERE lab_id=o.lab_id AND order_id=o.id) i ON true
        LEFT JOIN LATERAL (SELECT bool_or(required_quantity>reserved_quantity) AS shortage,
            bool_or(technician_id IS NULL AND started_at IS NULL) AS unassigned,
            string_agg(DISTINCT NULLIF(assignee,''),', ') AS assignee
            FROM dental_production_demands WHERE lab_id=o.lab_id AND order_id=o.id AND finished_at IS NULL) t ON true
        WHERE o.lab_id=? $extra AND (inp.term='' OR o.number::text=regexp_replace(inp.term,'^№ *','')
            OR strpos(dental_fold(concat_ws(' ',o.case_code,o.clinic_reference,c.name,o.doctor,o.title,i.works,i.codes)),inp.term)>0
            OR EXISTS (SELECT 1 FROM trial_work_transfers t JOIN trial_archive_orders a
                ON a.lab_id=t.lab_id AND a.batch_number=t.batch_number AND a.external_key=t.external_key
                WHERE t.lab_id=o.lab_id AND t.order_id=o.id
                AND strpos(dental_fold(concat_ws(' ',a.legacy_number,t.prior_case,t.external_key)),inp.term)>0)
            OR (inp.term ~ '^[1-4][1-8]$' AND inp.term=ANY(regexp_split_to_array(i.teeth,'[ ,]+'))))
    ), flagged AS (
        SELECT *,need_return OR awaiting_receipt OR active AND (control_date<today OR status IN ('new','waiting','quality','ready')
            OR COALESCE(fitting_conflict OR fitting_ready,false)
            OR paused OR missing_source OR missing_sample OR needs_plan
            OR (allow_partial_handoff AND (checked_count>handed_count OR pending_quality))
            OR COALESCE(shortage,false) OR COALESCE(unassigned,false)) AS attention FROM base
    ), found AS (SELECT * FROM flagged WHERE $where),
    indexed AS (SELECT id,row_number() OVER queue AS row_no,lag(id) OVER queue AS prev_id,lead(id) OVER queue AS next_id
        FROM found WINDOW queue AS (ORDER BY exact DESC,attention DESC,active DESC,control_date,number DESC)),
    selection AS (SELECT * FROM indexed ORDER BY row_no LIMIT 30 OFFSET $start),
    page AS (SELECT f.*,s.row_no,s.prev_id,s.next_id,
        CASE WHEN f.status='closed' THEN (SELECT (max(e.created_at) AT TIME ZONE 'Asia/Yekaterinburg')::date
            FROM order_events e WHERE e.lab_id=f.scope_lab AND e.order_id=f.id AND e.status='closed') END AS closed_on,
        (SELECT string_agg(DISTINCT NULLIF(t.assignee,''),', ' ORDER BY NULLIF(t.assignee,'')) FROM production_tasks t
            WHERE t.lab_id=f.scope_lab AND t.order_id=f.id) AS technicians,
        (SELECT jsonb_build_object('kind',l.kind,'status',l.status,'date',l.visit_date)
            FROM logistics_requests l WHERE l.lab_id=f.scope_lab AND l.order_id=f.id AND l.status<>'canceled'
            ORDER BY (l.status IN ('on_way','picked_up')) DESC,(l.status IN ('scheduled','new')) DESC,
                CASE WHEN l.status IN ('scheduled','new') THEN l.visit_date END,l.visit_date DESC,l.window_from DESC,l.id LIMIT 1) AS movement,
        tr.prior_case,archive.legacy_number
        FROM selection s JOIN found f ON f.id=s.id
        LEFT JOIN trial_work_transfers tr ON tr.lab_id=f.scope_lab AND tr.order_id=f.id
        LEFT JOIN trial_archive_orders archive ON archive.lab_id=tr.lab_id AND archive.batch_number=tr.batch_number
            AND archive.external_key=tr.external_key)
    SELECT count(*) AS count,COALESCE(sum(GREATEST(balance,0)),0) AS debt,
        (SELECT jsonb_agg(to_jsonb(p)-'scope_lab' ORDER BY row_no) FROM page p) AS rows FROM found",
        $args)->fetch();
    $rows=json_decode($result['rows']??'[]',true,16,JSON_THROW_ON_ERROR);
    foreach ($rows as &$row) {
        if (!$finance) unset($row['balance'],$row['charged']);
        [$row['command'],$row['next_action'],$row['responsible']]=journalAction($row,$owner);
    }
    unset($row);
    if ($single) {
        requireValue(count($rows)===1,'Наряд не найден.',404);
        $scope=[$lab,$rows[0]['id']];
        $rows[0]['items']=query($db,"SELECT i.id::text AS id,name,teeth,shade,quantity,unit,unit_price,price_adjustment,
            (price_snapshot->>'applied_bp')::integer AS applied_bp,(price_snapshot->>'clinic_bp')::integer AS clinic_bp,
            ".($owner?"price_snapshot->>'adjustment_reason' AS adjustment_reason,":"")."
            technical_note,input_kind,implant_system,material,sku,catalog_item_id,
            i.no_charge,price_snapshot->>'kind' AS kind,(price_snapshot->>'work_number')::integer AS work_number,
            input_kind IN ('physical','both') AND NOT dental_samples_ready(i.lab_id,i.order_id,i.id) AS missing_sample,
            (SELECT string_agg(b.shipment_id::text,',') FROM sample_items b
                WHERE b.lab_id=i.lab_id AND b.order_id=i.order_id AND b.item_id=i.id AND b.replaced_at IS NULL) AS sample_ids,
            COALESCE(price_snapshot->>'source',pricing_source) AS price_source,quality_checked_at,c.handoff_id,i.canceled_at,i.cancel_reason,
            (SELECT fitting_id FROM dental_open_fitting_items f WHERE f.lab_id=i.lab_id AND f.item_id=i.id) AS fitting_id,
            quality_checked_at IS NULL AND NOT EXISTS(SELECT 1 FROM dental_open_fitting_items f WHERE f.lab_id=i.lab_id AND f.item_id=i.id)
            AND EXISTS (SELECT 1 FROM production_tasks t
                WHERE t.lab_id=i.lab_id AND t.order_id=i.order_id AND t.item_id=i.id
                GROUP BY t.item_id HAVING bool_and(t.finished_at IS NOT NULL)) AS needs_check
            FROM order_items i LEFT JOIN order_handoff_items c ON c.lab_id=i.lab_id AND c.order_id=i.order_id AND c.item_id=i.id
            WHERE i.lab_id=? AND i.order_id=? ORDER BY i.id",$scope)->fetchAll();
        $rows[0]['intake']=portalIntake($db,$user,$rows[0]);
        if ($receiptRevision) $rows[0]['receipt_revision']=$receiptRevision;
        $spent=productionLotHistory($db,$scope,$owner,'item_id');
        if ($owner&&$rows[0]['handover_mode']) attachQualityReviews($db,$scope,$rows[0]['items']);
        $showDebt=$finance&&$rows[0]['handover_mode']&&$rows[0]['first_charged_on']&&!$rows[0]['warranty'];
        $due=$showDebt?array_column(unpaidReceiptItems($db,[$lab,$rows[0]['clinic_id']],$scope[1]),'outstanding','item_id'):[];
        foreach ($rows[0]['items'] as &$item) {
            $item['used_lots']=$spent[$item['id']]??[];
            if ($showDebt&&($item['handoff_id']||$rows[0]['accrual_basis']==='ready')) $item['outstanding']=(int)($due[$item['id']]??0);
        }
        unset($item);
        $rows[0]['samples']=orderSamples($db,['id'=>$scope[1],'lab_id'=>$lab]);
        $rows[0]['transfer']=resumeHistory($db,$scope);
        $rows[0]['handoffs']=query($db,'SELECT id,recipient,handed_on FROM order_handoffs
            WHERE lab_id=? AND order_id=? ORDER BY handed_on,created_at,id',$scope)->fetchAll();
        if ($rows[0]['warranty']) $rows[0]['original_order']=query($db,'SELECT o.id,o.number FROM warranty_claims w
            JOIN orders o ON o.lab_id=w.lab_id AND o.id=w.original_order_id WHERE w.lab_id=? AND w.child_order_id=?',$scope)->fetch();
        $rows[0]['recipient']=$rows[0]['handoffs'][0]['recipient']??null;
        $rows[0]['documents']=query($db,"SELECT id,kind,number,handoff_id FROM dental_current_documents
            WHERE lab_id=? AND (order_id=? OR (order_id=? AND kind='invoice')) ORDER BY id",
            [...$scope,documentBillingAnchor($db,...$scope)])->fetchAll();
        return $rows[0];
    }
    $current=$rows?intdiv($rows[0]['row_no']-1,30)+1:$page;
    $list=['rows'=>$rows,'page'=>$current,'count'=>(int)$result['count']]+($owner?['debt'=>(int)$result['debt']]:[]);
    if ($term!==''&&$current===1) $list['archive']=searchTrialOrders($db,$user,$term);
    return $list;
}

function journalAction(array $row,bool $owner): array {
    $self=$row['handover_mode']==='self';
    $open=['open','Открыть',''];
    $responsible=['open','Открыть','Владелец'];
    return match (true) {
        !$row['active']&&$row['awaiting_receipt']=>['samples','Принять место','Администратор'],
        $row['need_return']=>['sample-return','Оформить возврат','Администратор'],
        !$row['active']=>$row['handover_mode'] && ($row['balance']??0)>0?['payment','Оплата',$owner?'Владелец':'Администратор']:$open,
        $row['paused']=>['open','Открыть','Приостановлен'],
        !$row['warranty']&&!$row['handover_mode']&&in_array($row['status'],['new','waiting'],true)=>
            $row['unpriced']?['price','Нужна оценка','Владелец']:['accept','Принять заказ','Администратор'],
        $row['needs_plan']=>['plan','Задать операции','Владелец'],
        $row['handover_mode']==='delivery'&&$row['draft_ready']=>
            ['delivery','Оформить доставку','Администратор'],
        $row['status']==='ready'=>$self?['handoff','Сдать','Администратор']:['open','Открыть','Доставка'],
        $self&&$row['allow_partial_handoff']&&$row['checked_count']>$row['handed_count']=>['handoff','Сдать','Администратор'],
        $owner&&$row['allow_partial_handoff']&&$row['pending_quality']=>['check-item','Проверить изделие','Владелец'],
        $row['awaiting_receipt']=>['samples','Принять место','Администратор'],
        $row['awaiting_review']=>['samples','Проверить слепок','Администратор'],
        $row['rejected_sample']=>['samples','Заменить слепок','Администратор'],
        $row['unassigned_samples']=>['samples','Связать с забором','Администратор'],
        $row['allow_partial_handoff']&&$row['pending_quality']=>$responsible,
        $row['missing_source']&&$row['source']==='physical'=>['open','Уточнить забор','Диспетчер'],
        $row['missing_source']=>!$owner?$responsible:($row['has_files']?['files','Проверить файлы','Владелец']:
            ['source','Проверить исходник','Владелец']),
        $row['missing_sample']=>['samples','Проверить забор','Диспетчер'],
        !empty($row['fitting_status'])&&($row['fitting_ready']||$row['status']==='quality')=>match($row['fitting_status']) {
            'doctor'=>['fitting','Ответ врача','Врач'],
            'returning'=>['fitting','Проверить возврат','Лаборатория'],
            'packed'=>['fitting','Передать на примерку','Администратор'],
            default=>['fitting','Проверить к примерке','Владелец'],
        },
        $row['status']==='quality'=>$owner?['quality','Проверить качество','Владелец']:$responsible,
        $row['shortage']=>['open','Открыть','Дефицит · склад'],
        $row['unassigned']=>$owner?['assign','Назначить техника','Владелец']:$responsible,
        $row['planned_production']=>['open','Открыть',$row['assignee']?:'Производство'],
        default=>$open,
    };
}
