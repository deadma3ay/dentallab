<?php
declare(strict_types=1);
require_once __DIR__.'/delivery-point.php';
require_once __DIR__.'/journal-adjustment.php';
require_once __DIR__.'/dental-projects.php';
require_once __DIR__.'/readiness.php';
require_once __DIR__.'/production-dispatch.php';
require_once __DIR__.'/journal-queue.php';
require_once __DIR__.'/order-search.php';
require_once __DIR__.'/clarifications.php';
require_once __DIR__.'/order-waits.php';
require_once __DIR__.'/order-leads.php';
require_once __DIR__.'/journal-packing.php';
require_once __DIR__.'/trial-archive.php';
require_once __DIR__.'/piecework.php';
require_once __DIR__.'/accrual.php';
require_once __DIR__.'/auto-intake.php';
require_once __DIR__.'/month-documents.php';
require_once __DIR__.'/owner-start.php';
require_once __DIR__.'/incoming-scans.php';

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

// A deferred journal request retains the chosen handover and the original
// quote. Only the server can set this flag, never a portal basket or a draft.
function isJournalRequest(PDO $db,array $order): bool {
    return $order['handover_mode']&&!$order['warranty']&&in_array($order['status'],['new','waiting'],true)
        &&(bool)query($db,"SELECT 1 FROM order_items WHERE lab_id=? AND order_id=?
            AND price_snapshot->>'request'='true' LIMIT 1",[$order['lab_id'],$order['id']])->fetchColumn();
}

// Batch the catalogue checks for the visible page. Do not copy a stale
// blocker from the original quote after the owner has repaired the plan.
function journalRequestChecks(PDO $db,string $lab,array $ids): array {
    if (!$ids) return [];
    $in=implode(',',array_fill(0,count($ids),'?'));
    $rows=query($db,"SELECT DISTINCT i.order_id,i.catalog_item_id,i.name,c.active,c.production_template,
        c.production_revision,c.journal_kind,i.price_snapshot->>'kind' AS kind,
        i.input_kind='none' AND i.no_input_reason IS DISTINCT FROM c.no_input_reason AS input_changed,
        cl.accrual_basis='review' AS review
        FROM order_items i JOIN orders o ON o.lab_id=i.lab_id AND o.id=i.order_id
        JOIN clinics cl ON cl.lab_id=o.lab_id AND cl.id=o.clinic_id
        LEFT JOIN catalog_items c ON c.lab_id=i.lab_id AND c.id=i.catalog_item_id
        WHERE i.lab_id=? AND i.order_id IN ($in) AND i.canceled_at IS NULL
          AND i.price_snapshot->>'request'='true' ORDER BY i.order_id,i.catalog_item_id",[$lab,...$ids]);
    $result=[];
    foreach ($rows as $row) {
        $id=$row['order_id'];
        $result[$id]??=['review'=>$row['review'],'works'=>[]];
        $steps=json_decode($row['production_template']??'[]',true,16,JSON_THROW_ON_ERROR);
        $problem=match(true) {
            !$row['active']=>'Работа в архиве',
            $row['journal_kind']!=='ask'&&$row['journal_kind']!==$row['kind']=>'Изменился вид конструкции',
            $row['input_changed']=>'Изменилось разрешение на работу без исходника',
            !$steps=>'Нет плана работ',
            in_array(false,array_column($steps,'billing_included'),true)=>'Не все операции включены в цену',
            default=>null,
        };
        if ($problem) $result[$id]['works'][$row['catalog_item_id']]=['name'=>$row['name'],'reason'=>$problem];
    }
    return $result;
}

// Portal orders have no journal handover policy. Quote and accept the very same lines
// the office team reviewed, including the current catalog route for each of them.
function portalIntake(PDO $db,array $user,array $order): ?array {
    if ($order['warranty']||!in_array($order['status'],['new','waiting'],true)||
        !journalEnabled($db,$user)) return null;
    $scope=[$user['lab_id'],$order['id']];
    $request=$order['handover_mode']?(journalRequestChecks($db,$scope[0],[$scope[1]])[$scope[1]]??null):null;
    if ($order['handover_mode']&&!$request) return null;
    $items=$order['items']??query($db,'SELECT id,quantity,unit_price,price_adjustment,no_charge FROM order_items
        WHERE lab_id=? AND order_id=? ORDER BY id',$scope)->fetchAll();
    $routes=query($db,"SELECT i.id,c.production_template,c.production_revision,c.tariff_revision,i.teeth,i.catalog_item_id,i.canceled_at FROM order_items i LEFT JOIN catalog_items c
        ON c.lab_id=i.lab_id AND c.id=i.catalog_item_id WHERE i.lab_id=? AND i.order_id=? ORDER BY i.id",$scope)
        ->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
    $revision=query($db,'SELECT max(id) FROM order_price_events WHERE lab_id=? AND order_id=?',$scope)->fetchColumn();
    $rule=clinicAccrualRule($db,$scope[0],$order['clinic_id']);
    $lines=[];
    $extra=false;
    $missing=0;
    $priced=$items!==[];
    foreach ($items as $item) {
        $template=$routes[$item['id']]['production_template']??'[]';
        if (in_array(false,array_column(json_decode($template,true,16,JSON_THROW_ON_ERROR),'billing_included'),true)) $extra=true;
        if ($template==='[]') $missing++;
        if ((int)$item['unit_price']<=0&&!$item['no_charge']) $priced=false;
        $lines[]=[(string)$item['id'],(int)$item['quantity'],(int)$item['unit_price'],(int)$item['price_adjustment'],$item['no_charge'],$template,
            $routes[$item['id']]['production_revision']??null,$routes[$item['id']]['tariff_revision']??null];
    }
    $check=intakeCheck($db,$order,$scope);
    $check['tooth_conflict']=toothConflict($db,$scope[0],array_values($routes));
    $collection=portalDecision($db,$scope)['collection']??null;
    return ['version'=>hash('sha256',json_encode([$scope,$order['status'],$revision,$lines,$rule,$check,$collection,$request],JSON_THROW_ON_ERROR)),
        'requires_handover'=>$request||$collection!==null||$rule['accrual_revision']>0||in_array(true,array_column($items,'no_charge'),true),
        'request'=>$request,
        'collection'=>$collection,
        'priced'=>$priced,'missing_plans'=>$missing,'extra_operations'=>$extra]+$rule+$check;
}

function confirmPortalIntake(PDO $db,array $user,array $order,array $data,bool $accept): bool {
    $intake=portalIntake($db,$user,$order);
    if (!$intake) {
        requireValue(!isJournalRequest($db,$order),'Откройте заявку в журнале лаборатории.',409);
        return false;
    }
    requireValue(($data['intake_version']??null)===$intake['version'],
        'Изменились цены, состав или план работ. Обновите заявку и проверьте изменения.',409);
    if ($accept) requireValue($intake['priced'],'Владелец должен назначить цену каждой позиции до приёмки.',409);
    if ($accept) {
        requireValue(!$intake['tooth_conflict'],$intake['tooth_conflict']??'',409);
        requireValue(!$intake['pending'],'Дождитесь ответа на запрос или отзовите его.',409);
        requireValue(!$intake['missing'],'Сначала уточните обязательные параметры изделий.',409);
    }
    if ($intake['request']) {
        requireValue(!isset($data['delivery_to'])&&!isset($data['handover_mode']),
            'Способ выдачи и адрес уже сохранены в заявке.',409);
        if ($accept) {
            requireValue(!$intake['request']['review'],'Владелец должен сверить договор клиники.',409);
            requireValue(!$intake['request']['works']&&!$intake['missing_plans']&&!$intake['extra_operations'],
                'Владелец должен проверить план работ в прайсе.',409);
            query($db,'UPDATE orders SET allow_partial_handoff=?,accrual_basis=?,accrual_revision=? WHERE lab_id=? AND id=?',
                [(int)$intake['allow_partial_handoff'],$intake['accrual_basis'],$intake['accrual_revision'],$user['lab_id'],$order['id']]);
        }
        return true;
    }
    requireValue(!isset($data['delivery_to'])||($accept&&$intake['requires_handover']),
        'Согласовать отдельную точку можно при приёмке с выбором выдачи.',409);
    if ($accept && $intake['requires_handover']) {
        requireValue($intake['accrual_basis']!=='review','Владелец должен сверить договор и выбрать основание начисления.',409);
        requireValue(!$intake['extra_operations'],'Для согласованного договора нужны операции, включённые в цену изделий.',409);
        $mode=$data['handover_mode']??null;
        requireValue(in_array($mode,['self','delivery'],true),'Укажите способ выдачи в журнале.');
        $origin=json_decode($order['branch_snapshot']??'null',true,8,JSON_THROW_ON_ERROR);
        $destination=agreedDestination($db,$user,$order['clinic_id'],$origin['id']??null,$mode,$data);
        $code=trim($order['case_code']);
        if ($code==='') $code=newCaseCode($db,$user['lab_id']);
        requireValue(!query($db,'SELECT 1 FROM orders WHERE lab_id=? AND handover_mode IS NOT NULL AND case_code=?',
            [$user['lab_id'],$code])->fetchColumn(),'В журнале уже есть наряд с таким кодом случая.',409);
        query($db,'UPDATE orders SET handover_mode=?,allow_partial_handoff=?,accrual_basis=?,accrual_revision=?,case_code=?
            WHERE lab_id=? AND id=?',[$mode,(int)$intake['allow_partial_handoff'],$intake['accrual_basis'],
            $intake['accrual_revision'],$code,$user['lab_id'],$order['id']]);
        saveDeliveryPoint($db,$user['lab_id'],$order['id'],$destination);
        if ($intake['collection']) acceptPortalCollection($db,$user,$order,$intake['collection'],$data);
    }
    return true;
}

function journalToday(): string {
    return (new DateTimeImmutable('today',LabClock::zone()))->format('Y-m-d');
}

function journalRead(PDO $db,array $user,string $action,array $params): array {
    if ($action==='journal-calendar') return readProductionCalendar($db,$user);
    if ($action==='journal-question-state') {
        manageClinic($user);
        return clarificationState($db,$user['lab_id'],$params);
    }
    requireValue(journalEnabled($db,$user),'Журнал недоступен.',403);
    return match ($action) {
        'journal'=>journalRows($db,$user,$params),
        'journal-scans'=>incomingScans($db,$user,$params),
        'journal-start'=>ownerStart($db,$user),
        'journal-month-documents'=>monthlyDocumentPreview($db,$user,$params),
        'journal-leads'=>journalLeadOptions($db,$user['lab_id']),
        'journal-batch'=>journalBatch($db,$user,explode(',',(string)($params['orders']??'')),($params['papers']??'')==='1'),
        'journal-packing'=>readPacking($db,$user,$params),
        'journal-archive'=>trialOrderCard($db,$user,$params),
        'journal-archive-page'=>trialSearchPage($db,$user,clinicReferenceKey(text($params,'q','Поиск',100,true)),
            countValue($params['page']??null,100000),countValue($params['batch']??null,999999)),
        'journal-draft'=>isset($params['list'])?listJournalDrafts($db,$user,$params):readJournalDraft($db,$user,$params),
        'journal-repeat-preview'=>journalRepeatReview($db,$user,$params),
        'journal-suggestions'=>journalSuggestions($db,$user,$params),
        'journal-reference'=>journalReference($db,$user,$params),
        'journal-quote'=>journalQuotes($db,$user,$params),
        'journal-sample-options'=>sampleOptions($db,$user,$params),
        'journal-sample-orders'=>awaitingSampleOrders($db,$user,$params),
        'journal-sample-distribution'=>sampleDistribution($db,$user,$params),
        default=>throw new RequestError('Раздел не найден.',404),
    };
}

function journalWrite(PDO $db,array $user,string $action,array $data): array {
    // The owner sets one catalogue rule for every entry point, including
    // laboratories that only use the ordinary order form.
    if ($action==='journal-tooth-pair') return changeToothPair($db,$user,$data);
    if ($action==='journal-calendar-save') return saveProductionCalendar($db,$user,$data);
    requireValue(journalEnabled($db,$user),'Журнал недоступен.',403);
    return match ($action) {
        'journal-rate'=>saveDoctorRate($db,$user,$data),
        'journal-policy'=>saveJournalPolicy($db,$user,$data),
        'journal-accrual'=>changeAccrualRule($db,$user,$data),
        'journal-auto-intake'=>changeIntakeRule($db,$user,$data),
        'journal-month-issue'=>issueMonthlySet($db,$user,$data),
        'journal-scan-register'=>registerIncomingScan($db,$user,$data),
        'journal-scan-update'=>updateIncomingScan($db,$user,$data),
        'journal-create'=>acceptJournalOrder($db,$user,$data),
        'journal-lead'=>assignOrderLead($db,$user,$data),
        'journal-batch-review','journal-batch-create'=>preparePacking($db,$user,$data,$action==='journal-batch-create'),
        'journal-unpack'=>unpackPickupPlace($db,$user,$data),
        'journal-draft-save'=>saveJournalDraft($db,$user,$data),
        'journal-draft-clear'=>clearJournalDraft($db,$user,$data['revision']??null,false,null,$data['draft_id']??null),
        'journal-repeat'=>repeatJournalComposition($db,$user,$data),
        'journal-sample-link'=>linkPendingSamples($db,$user,$data),
        'journal-sample-distribute'=>distributeSamples($db,$user,$data),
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
    $definition=query($db,'SELECT production_template,production_revision,price,tariff_revision,tooth_revision,no_input_reason,
        COALESCE((SELECT max(revision) FROM clinic_price_history v WHERE v.lab_id=c.lab_id
            AND v.clinic_id=? AND v.catalog_item_id=c.id),0) AS contract_revision
        FROM catalog_items c WHERE lab_id=? AND id=?',[$scope[1],$scope[0],$scope[3]])->fetch();
    $template=json_decode($definition['production_template']?:'[]',true,8,JSON_THROW_ON_ERROR);
    $policy=journalAdjustmentPolicy($db,$scope,$user);
    $price=(int)($active?$rate['price']:$item['price']);
    $quote=['source'=>$active?'doctor':$item['pricing_source'],'price'=>$price,'as_of'=>$today,
        'revision'=>(int)($rate['revision']??0),'catalog_id'=>$scope[3],'doctor_id'=>$scope[2],'clinic'=>$scope[1]];
    $quote+=array_intersect_key($item,array_flip(['name','sku','unit','material','journal_kind','implant_required','implant_hidden','shade_rule','material_rule']));
    if ($definition['no_input_reason']!=='') $quote['no_input_reason']=$definition['no_input_reason'];
    $quote['currency']='RUB';
    $quote['tariff_revision']=$definition['tariff_revision'];
    $quote['tooth_revision']=$definition['tooth_revision'];
    $quote['contract_revision']=$definition['contract_revision'];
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
    $quote['version']=hash('sha256',json_encode([$quote,$item,$template,$definition['production_revision']],JSON_THROW_ON_ERROR));
    return $quote+$policy+['can_waive'=>$user['role']==='owner'&&!$reason,'can_override'=>$user['role']==='owner'&&!$reason,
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
    $works=query($db,"$recent SELECT c.id,c.name,c.sku,c.unit,c.material,c.journal_kind,c.implant_required,c.implant_hidden,c.shade_rule,c.material_rule
        FROM recent r JOIN order_items i ON i.order_id=r.id AND i.lab_id=? AND i.canceled_at IS NULL
        JOIN catalog_items c ON c.lab_id=i.lab_id AND c.id=i.catalog_item_id AND c.active
        GROUP BY c.id ORDER BY max(r.number) DESC,c.name,c.id LIMIT 4",[$lab,$lab])->fetchAll();
    $clinics=query($db,"$recent SELECT c.id,c.name,c.inn FROM recent r JOIN clinics c ON c.id=r.clinic_id AND c.lab_id=?
        GROUP BY c.id ORDER BY max(r.number) DESC LIMIT 4",[$lab,$lab])->fetchAll();
    return ['doctors'=>$doctors,'works'=>$works,'clinics'=>$clinics];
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
    foreach (toothPairs($db,$user['lab_id'],array_keys($rates)) as $a=>$others) $rates[$a]['together']=$others;
    return $rates;
}

// A work is a catalog selection. Each independent crown is a separate deliverable.
// A bridge remains one deliverable even when its charge and norms use several links.
function journalComposition(PDO $db,array $user,array $data,string $mode,?array $archiveItems=null,bool $request=false): array {
    $works=array_key_exists('works',$data)?$data['works']:[$data];
    requireValue(is_array($works)&&array_is_list($works)&&count($works)>0&&count($works)<=20,'Добавьте от 1 до 20 работ.');
    if ($archiveItems!==null) {
        owner($user);
        requireValue(count($archiveItems)===count($works),'Проверьте состав прежнего наряда.');
    }
    $items=$units=$inputs=$seen=$rates=$positions=[];
    $blocked=false;
    $scope=['clinic'=>$data['clinic']??null,'doctor_id'=>$data['doctor_id']??null];
    foreach ($works as $index=>$work) {
        $position=$index+1;
        requireValue(is_array($work)&&!empty($work['catalog_id']),"Работа № $position. Выберите позицию каталога.");
        $catalog=id($work['catalog_id']);
        $rate=$rates[$catalog]??=journalRate($db,$user,$scope+['catalog_id'=>$catalog]);
        requireValue(hash_equals($rate['version'],text($work,'version','Версия цены',64,true)),
            "Работа № $position. Изменились врач, тариф, условия клиники или шаблон. Обновите расчёт.",409);
        $prices=journalOneTimePrices($user,$work);
        if ($prices) {
            requireValue($archiveItems===null,'Для архивной работы сохраните прежнюю цену.');
            requireValue(!array_key_exists('no_charge_reason',$work),'Нельзя одновременно указать разовую цену и бесплатную работу.');
            requireValue($rate['can_override'],"Работа № $position. ".($rate['reason']??''),409);
        }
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
        } elseif (!$prices&&!$request) requireValue(!$rate['reason'],"Работа № $position. ".($rate['reason']??''),409);
        if ($request) {
            $rate['request']=true;
            if ($rate['reason']&&!$prices&&$basis===null) {
                $rate['request_reason']=$rate['reason'];
                $blocked=true;
            }
        }
        if ($archiveItems===null&&$basis===null&&$rate['eligible']) {
            $rate['price']=$rate['base_price'];
            $rate['source']='catalog';
        }
        unset($rate['rate'],$rate['reason'],$rate['can_override'],$rate['can_waive'],$rate['eligible'],$rate['base_price'],
            $rate['max_discount'],$rate['discount_revision']);
        $teeth=$work['teeth']??null;
        $kind=text($work,'kind','Вид работы',12,true);
        $counted=in_array($kind,['repair','kit'],true);
        requireValue(($counted||in_array($kind,['single','bridge','model'],true))&&is_array($teeth)&&array_is_list($teeth)
            &&count($teeth)<=32,"Работа № $position. Выберите вид работы и зубы.");
        requireValue($rate['journal_kind']==='ask'||$rate['journal_kind']===$kind,"Работа № $position. Проверьте вид конструкции в каталоге.");
        requireValue(match ($kind) {
            'single'=>count($teeth)>0 && count($teeth)<=20,
            'bridge'=>count($teeth)>=2,
            'model'=>!$teeth,
            'repair','kit'=>true,
        },"Работа № $position. Проверьте количество и состав изделий.");
        foreach ($teeth as $tooth) {
            requireValue(is_string($tooth)&&preg_match('/^[1-4][1-8]$/D',$tooth)===1,'Проверьте номера FDI.');
        }
        $positions[]=['catalog_item_id'=>$catalog,'teeth'=>implode(' ',$teeth)];
        if ($kind==='model') {
            requireValue(!isset($seen[$catalog]),"Работа № $position. Такая модель уже добавлена.");
            $seen[$catalog]=true;
        }
        // A repair or kit is handed over as one item. FDI numbers describe its
        // scope and never determine the billable quantity or material demand.
        $quantity=$counted?countValue($work['quantity']??null,100):max(1,count($teeth));
        $fields=workFieldValues($rate,$kind,$work,!$request,$position);
        if ($request) foreach (workFieldRules($rate,$kind) as $key=>$rule) {
            if ($rule==='required'&&$fields[$key]==='') {
                $rate['request_fields'][]=$key;
                $blocked=true;
            }
        }
        $base=['catalog_id'=>$catalog,'shade'=>$fields['shade'],
            'work_content'=>$counted?text($work,'work_content','Состав работы',300):'',
            'material'=>$fields['material']];
        $note=text($work,'note','Комментарий для техника',500);
        $implant=$fields['implant_system'];
        $lines=$kind==='single'?array_map(fn($t)=>$base+['quantity'=>1,'teeth'=>$t],$teeth):
            [$base+['quantity'=>$quantity,'teeth'=>implode(' ',$teeth)]];
        requireValue(count($lines)+count($items)<=20,'В наряде может быть до 20 выдаваемых изделий.');
        // The catalog permission is never inferred from an empty file or missing pickup.
        array_push($inputs,...journalInputKinds($work,count($lines),$rate['no_input_reason']??''));
        unset($rate['no_input_reason']);
        $rate+=['kind'=>$kind,'work_number'=>$position,'handover_mode'=>$mode];
        foreach ($lines as $line) {
            $target=$kind==='single'?'single:'.$line['teeth']:$kind.':'.implode(',',$teeth).':'.$line['quantity'];
            $unitRate=$rate;
            $decision=$prices[$target]??null;
            if ($decision) {
                requireValue(hash_equals($rate['version'],$decision['version']),
                    "Работа № $position. Проверьте разовую цену по новому тарифу.",409);
                $unitRate['quoted_price']=$rate['price'];
                $unitRate['quoted_source']=$rate['source'];
                $unitRate['price']=money($decision['price']);
                $unitRate['source']='override';
                $unitRate['one_time']=true;
                unset($prices[$target]);
            }
            requireValue($unitRate['price']>0||$basis!==null||($request&&!$decision&&!empty($rate['request_reason'])),
                "Работа № $position. Нужна оценка каждого изделия.",409);
            $items[]=$line;
            $units[]=['rate'=>$unitRate,'note'=>$note,'implant_system'=>$implant,'no_charge_reason'=>$basis,
                'price_reason'=>$decision['reason']??null];
        }
        requireValue(!$prices,"Работа № $position. Изменился состав. Проверьте разовые цены.",409);
    }
    requireValue(!$request||$blocked,'Все данные заполнены. Обновите расчёт и примите наряд.',409);
    $conflict=toothConflict($db,$user['lab_id'],$positions);
    requireValue(!$conflict,$conflict??'');
    if ($archiveItems===null) journalAllocate($units,$items,orderAdjustmentRule($user,$data,reset($rates)));
    $first=$units[0]['rate'];
    $title=$first['name'].(count($works)>1?' и ещё '.(count($works)-1):'');
    return [$first,$title,$items,$units,$inputs];
}

function clinicReferenceKey(string $value): string {
    return trim(preg_replace('/^№ *| +/u',' ',preg_replace('/\s+/u',' ',$value)));
}

// Called only inside the same lab lock that protects order numbering.
function newCaseCode(PDO $db,string $lab): string {
    do {
        $code='DL-'.strtoupper(bin2hex(random_bytes(6)));
    } while (query($db,'SELECT 1 FROM orders WHERE lab_id=? AND case_code=? LIMIT 1',[$lab,$code])->fetchColumn());
    return $code;
}

function normalizedClinicReference(string $raw): string {
    $reference=clinicReferenceKey($raw);
    requireValue($raw===''||($reference!==''&&!preg_match('/\p{C}/u',$raw)),'Проверьте номер работы в клинике.');
    return $reference;
}

function matchingClinicOrders(PDO $db,string $lab,string $clinic,string $reference,?string $exclude=null): array {
    if ($reference==='') return [];
    // Older ordinary forms kept the external number in case_code. Do not
    // interpret a system-issued label as a number supplied by the clinic.
    return query($db,"SELECT id,number,case_code,doctor,due_on,status FROM orders
        WHERE lab_id=? AND clinic_id=? AND id IS DISTINCT FROM ?::uuid AND (
            (clinic_reference<>'' AND dental_fold(clinic_reference)=dental_fold(?))
            OR (clinic_reference='' AND case_code<>'' AND case_code !~ '^DL-[0-9A-F]{12}$'
              AND dental_fold(trim(regexp_replace(regexp_replace(case_code,'[[:space:]]+',' ','g'),'^ *№ *','')))=dental_fold(?)))
        ORDER BY number DESC LIMIT 10",[$lab,$clinic,$exclude,$reference,$reference])->fetchAll();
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
    manageClinic($user);
    [$lab,$clinic]=clinicScope($db,$user,$params['clinic']??null);
    $reference=normalizedClinicReference(text($params,'reference','Номер работы в клинике',80));
    // Orders are numbered monotonically. Another acceptance invalidates the previously shown list.
    $matches=matchingClinicOrders($db,$lab,$clinic,$reference);
    if ($matches) {
        // Show the actual works, even for two orders from the same doctor on
        // the same date. There are at most ten orders, each with at most 20 lines.
        $in=implode(',',array_fill(0,count($matches),'?'));
        $lines=query($db,"SELECT order_id,name,teeth,shade FROM order_items
            WHERE lab_id=? AND order_id IN ($in) AND canceled_at IS NULL ORDER BY order_id,id",
            [$lab,...array_column($matches,'id')])->fetchAll(PDO::FETCH_GROUP|PDO::FETCH_ASSOC);
        foreach ($matches as &$row) $row['items']=$lines[$row['id']]??[];
        unset($row);
    }
    return ['reference'=>$reference,'matches'=>$matches,'confirmation'=>$matches?
        hash('sha256',json_encode([$lab,$clinic,$reference,$matches],JSON_THROW_ON_ERROR)):null];
}

function confirmClinicReference(PDO $db,array $user,array $data): array {
    // Recheck after acquiring the lab lock, including a previously empty search.
    $ref=journalReference($db,$user,$data);
    requireNewClinicWork($db,[$user['lab_id'],$data['clinic']],$ref['reference']);
    if ($ref['matches']) requireValue(($data['reference_confirmation']??null)===$ref['confirmation'],
        'Номер клиники уже есть в нарядах. Откройте найденный наряд или подтвердите, что это другая работа.',409);
    return $ref;
}

function acceptJournalOrder(PDO $db,array $user,array $data): array {
    $project=projectForAcceptance($db,$user,$data);
    // Same transaction as order, stock and pickup. A failed acceptance restores the draft.
    $incoming=isset($data['incoming_id'])?id($data['incoming_id']):null;
    if ($incoming) requireValue(isset($data['draft_revision'])&&!$project,'Откройте черновик из входящих.',409);
    if (isset($data['draft_id'])) requireValue(isset($data['draft_revision']),DRAFT_CONFLICT,409);
    if (array_key_exists('draft_revision',$data)) clearJournalDraft($db,$user,$data['draft_revision'],true,$incoming,
        $data['draft_id']??null,$data['clinic']??null,$data['works']??[$data]);
    $mode=$data['handover_mode']??null;
    requireValue(in_array($mode,['self','delivery'],true),'Выберите способ выдачи.');
    $request=($data['save_request']??false)===true;
    [$first,$title,$items,$units,$inputs]=journalComposition($db,$user,$data,$mode,request:$request);
    $customTitle=text($data,'title','Название заказа',160);
    if ($customTitle!=='') $title=$customTitle;
    if (array_key_exists('expected_changes',$data))
        requireValue($data['expected_changes']===array_map(static fn($u)=>$u['rate']['adjustment']??0,$units),
            'Распределение суммы изменилось. Обновите расчёт.',409);
    if (array_key_exists('expected_totals',$data))
        requireValue($data['expected_totals']===array_map(static fn($u,$i)=>$u['rate']['price']*$i['quantity']+
            ($u['rate']['adjustment']??0),$units,$items),'Суммы изделий изменились. Обновите расчёт.',409);
    $ref=confirmClinicReference($db,$user,$data);
    $source=journalOrderSource($inputs);
    if (!array_intersect($inputs,['both','physical']))
        requireValue(empty($data['samples']),'Для этих работ не требуется получение образцов. Проверьте забор.');
    $destination=agreedDestination($db,$user,$first['clinic'],empty($data['branch'])?null:id($data['branch']),$mode,$data);
    $code=newCaseCode($db,$user['lab_id']);
    $order=createOrder($db,$user,['clinic'=>$first['clinic'],'doctor_id'=>$first['doctor_id'],'branch'=>$data['branch']??null,
        'title'=>$title,'source'=>$source,'priority'=>$data['priority']??'normal','case_code'=>$code,'items'=>$items,'due_on'=>$data['due_on']??null],
        ['units'=>$units,'handover_mode'=>$mode,'allow_partial_handoff'=>$first['allow_partial_handoff'],'request'=>$request]);
    saveDeliveryPoint($db,$user['lab_id'],$order['id'],$destination);
    if ($ref['reference']!=='') query($db,'UPDATE orders SET clinic_reference=?,reference_duplicate_of=?
        WHERE lab_id=? AND clinic_id=? AND id=?',[$ref['reference'],$ref['matches'][0]['id']??null,
            $user['lab_id'],$first['clinic'],$order['id']]);
    if ($project) query($db,'UPDATE dental_projects SET order_id=? WHERE lab_id=? AND id=?',
        [$order['id'],$user['lab_id'],$project]);
    configureJournalInputs($db,$user,$order['id'],$inputs,$data['samples']??null);
    if ($incoming) acceptIncomingScan($db,$user,$data,$inputs,$order['id']);
    if (!$request) applyChange($db,$user,'status',['id'=>$order['id'],'status'=>'accepted']);
    if (!empty($data['lead_id'])) assignOrderLead($db,$user,[
        'id'=>$order['id'],'lead_id'=>$data['lead_id'],'revision'=>0]);
    return $order+['case_code'=>$code];
}

function journalHandoff(PDO $db,array $user,array $data): array {
    $order=visibleOrder($db,$user,$data['id']??null);
    requireValue($order['handover_mode']==='self'&&in_array($order['status'],['production','quality','ready'],true),
        'Сдать можно только проверенные изделия на самовывоз.',409);
    requireActiveProduction($order);
    requireReviewedCadForItems($db,$order,$data['item_ids']??null);
    checkPickupPlaces($db,$order,$data);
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
        (i.quality_checked_at AT TIME ZONE dental_zone(i.lab_id))::date AS checked_on,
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
    ensureNoPendingContract($db,$scope);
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

// A large lab can put this interactive query over PostgreSQL's JIT threshold.
// Compiling a new plan for each independent request takes seconds. Keep the
// setting local to the read, including when a test runs inside a transaction.
function journalPage(PDO $db,string $sql,array $args): array {
    $nested=$db->inTransaction();
    if ($nested) $db->exec('SAVEPOINT journal_page');
    else $db->beginTransaction();
    try {
        $db->exec('SET LOCAL jit = off');
        return query($db,$sql,$args)->fetch();
    } finally {
        if ($nested) $db->exec('ROLLBACK TO SAVEPOINT journal_page; RELEASE SAVEPOINT journal_page');
        else $db->rollBack();
    }
}

function journalRows(PDO $db,array $user,array $params): array {
    $owner=$user['role']==='owner';
    $receiptRevision=journalReceiptRevision($db,$user);
    $finance=$owner||$receiptRevision>0;
    $filter=$params['filter']??'open';
    $day=journalToday();
    $lab=$user['lab_id'];
    $raw=text($params,'q','Поиск',100);
    $target=orderSearchTarget($raw);
    $term=$target?'':clinicReferenceKey($raw);
    $page=min(100000,max(1,(int)($params['page']??1)));
    $offset=($page-1)*30;
    $where=match ($filter) {
        'active'=>'active',
        'open'=>'active OR attention'.($finance?' OR balance>0':''),
        'today'=>'due_on=today OR fitting_date=today OR handed_today OR visit_today',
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
    $worker=$single?null:orderAssignmentFilter($user,$params,$scope,$extra);
    if ($target) $extra.=restrictOrderTarget($target,$scope);
    if (!$single) scanFilter($user,$params,$scope,$extra);
    $result=journalQueue($db,$scope,$finance,$single,$extra,$where,$offset,$params,$user['id']??null,$owner);
    $rows=json_decode($result['rows']??'[]',true,16,JSON_THROW_ON_ERROR);
    attachOrderTeam($db,$user,$rows);
    orderRemovalOptions($db,$user,$rows);
    attachIntakeFlags($db,$lab,$rows);
    $requests=journalRequestChecks($db,$lab,array_column(array_filter($rows,static fn($r)=>
        $r['handover_mode']&&!$r['warranty']&&in_array($r['status'],['new','waiting'],true)),'id'));
    foreach ($rows as &$row) {
        if (isset($requests[$row['id']])) $row['request']=$requests[$row['id']];
        if (!isset($row['wait'])) unset($row['wait']);
        if ($owner&&$row['handover_mode']&&!$row['warranty']) {
            $period=orderInvoiceMonth($row);
            if ($period!==null) $row['invoice_month']=$period;
        }
        unset($row['last_charged_on'],$row['billing_mode']);
        if (!$row['invoice_id']||!$row['handover_mode']||$row['warranty']) unset($row['invoice_id'],$row['invoice_number']);
        if (!$finance) unset($row['balance'],$row['charged']);
        // A tag claim is not a vacancy. Use the same live steps as the
        // worker filter, excluding contractors, cancelled items and timers.
        $row['unassigned']=in_array('free',array_column($row['team']??[],'state'),true);
        [$row['command'],$row['next_action'],$row['responsible']]=journalAction($row,$owner);
        if ($row['active']&&!$row['paused']&&$row['cad_blocked_count']>0&&$row['handover_mode']) {
            $row['can_handoff_independent']=$row['allow_partial_handoff']&&$row['available_count']>0;
        }
    }
    unset($row);
    if ($single) {
        requireValue(count($rows)===1,'Наряд не найден.',404);
        $scope=[$lab,$rows[0]['id']];
        if ($rows[0]['active']&&$rows[0]['team']) {
            $rows[0]['team_progress']=productionTasks($db,$user,$rows[0]['id'],progressOnly:true);
        }
        $rows[0]['items']=query($db,"SELECT i.id::text AS id,name,teeth,shade,quantity,unit,unit_price,price_adjustment,
            (price_snapshot->>'applied_bp')::integer AS applied_bp,(price_snapshot->>'clinic_bp')::integer AS clinic_bp,
            ".($owner?"price_snapshot->>'adjustment_reason' AS adjustment_reason,":"")."
            technical_note,work_content,input_kind,no_input_reason,implant_system,material,sku,catalog_item_id,
            i.no_charge,price_snapshot->>'kind' AS kind,(price_snapshot->>'work_number')::integer AS work_number,
            (SELECT jsonb_build_object('id',p.id,'list',p.list_id,'position',p.position,'number',b.number)
                FROM dental_pickup_places p JOIN packing_lists b ON b.lab_id=p.lab_id AND b.id=p.list_id
                WHERE p.lab_id=i.lab_id AND p.order_id=i.order_id AND p.item_id=i.id) AS pickup_place,
            input_kind IN ('physical','both') AND NOT dental_samples_ready(i.lab_id,i.order_id,i.id) AS missing_sample,
            (SELECT string_agg(b.shipment_id::text,',') FROM sample_items b
                WHERE b.lab_id=i.lab_id AND b.order_id=i.order_id AND b.item_id=i.id AND b.replaced_at IS NULL) AS sample_ids,
            COALESCE(price_snapshot->>'source',pricing_source) AS price_source,quality_checked_at,c.handoff_id,i.canceled_at,i.cancel_reason,
            (SELECT fitting_id FROM dental_open_fitting_items f WHERE f.lab_id=i.lab_id AND f.item_id=i.id) AS fitting_id,
            gate.blocked AS cad_blocked,
            NOT gate.blocked AND quality_checked_at IS NULL AND i.canceled_at IS NULL AND NOT EXISTS(SELECT 1 FROM dental_open_fitting_items f WHERE f.lab_id=i.lab_id AND f.item_id=i.id)
            AND EXISTS (SELECT 1 FROM production_tasks t
                WHERE t.lab_id=i.lab_id AND t.order_id=i.order_id AND t.item_id=i.id
                GROUP BY t.item_id HAVING bool_and(t.finished_at IS NOT NULL)) AS needs_check
            FROM order_items i LEFT JOIN order_handoff_items c ON c.lab_id=i.lab_id AND c.order_id=i.order_id AND c.item_id=i.id
            CROSS JOIN LATERAL (SELECT ?::text='digital' AND COALESCE(i.input_kind,'digital') IN ('digital','both')
                AND c.handoff_id IS NULL AND i.canceled_at IS NULL AND dental_cad_blocked(i.lab_id,i.order_id,i.id) AS blocked OFFSET 0) gate
            WHERE i.lab_id=? AND i.order_id=? ORDER BY i.id",[$rows[0]['source'],...$scope])->fetchAll();
        if ($owner) {
            $events=query($db,"SELECT p.item_id,p.previous_price,p.new_price,p.reason,p.created_at,u.name AS author
                FROM order_price_events p JOIN order_items i ON i.id=p.item_id AND i.lab_id=p.lab_id AND i.order_id=p.order_id
                JOIN users u ON u.id=p.author_id AND u.lab_id=p.lab_id
                WHERE p.lab_id=? AND p.order_id=? AND i.price_snapshot->>'one_time'='true' ORDER BY p.id",$scope)
                ->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
            foreach ($rows[0]['items'] as &$item)
                if (isset($events[$item['id']])) $item['price_decision']=$events[$item['id']];
            unset($item);
        }
        $target=query($db,"SELECT COALESCE(result_destination->'point',branch_snapshot) AS point,
            result_destination IS NOT NULL AS alternate FROM orders WHERE lab_id=? AND id=?",$scope)->fetch();
        $rows[0]['delivery_point']=json_decode($target['point']??'null',true,8,JSON_THROW_ON_ERROR);
        $rows[0]['alternate_delivery']=$target['alternate'];
        $rows[0]['intake']=portalIntake($db,$user,$rows[0]);
        $rows[0]['intake_decision']=portalDecision($db,$scope);
        $rows[0]['waits']=orderWaitHistory($db,$scope,$owner);
        $rows[0]['lead_history']=orderLeadHistory($db,$scope);
        $receipt=query($db,'SELECT id FROM scan_messages WHERE lab_id=? AND order_id=?',$scope)->fetchColumn();
        if ($receipt) $rows[0]['incoming_id']=$receipt;
        if ($receiptRevision) $rows[0]['receipt_revision']=$receiptRevision;
        $spent=productionLotHistory($db,$scope,$owner,'item_id');
        if ($owner&&$rows[0]['planned_production']) attachQualityReviews($db,$scope,$rows[0]['items']);
        $showDebt=$finance&&$rows[0]['handover_mode']&&$rows[0]['first_charged_on']&&!$rows[0]['warranty'];
        $due=$showDebt?array_column(unpaidReceiptItems($db,[$lab,$rows[0]['clinic_id']],$scope[1]),'outstanding','item_id'):[];
        foreach ($rows[0]['items'] as &$item) {
            $item['pickup_place']=json_decode($item['pickup_place']??'null',true,4,JSON_THROW_ON_ERROR);
            $item['used_lots']=$spent[$item['id']]??[];
            if ($showDebt&&($item['handoff_id']||$rows[0]['accrual_basis']==='ready')) $item['outstanding']=(int)($due[$item['id']]??0);
        }
        unset($item);
        attachOrderLabels($db,$user,$rows[0]);
        $rows[0]['samples']=orderSamples($db,['id'=>$scope[1],'lab_id'=>$lab]);
        $rows[0]['transfer']=resumeHistory($db,$scope);
        $rows[0]['handoffs']=query($db,'SELECT id,recipient,handed_on FROM order_handoffs
            WHERE lab_id=? AND order_id=? ORDER BY handed_on,created_at,id',$scope)->fetchAll();
        $origin=claimOrigin($db,$scope);
        if ($origin) $rows[0]['original_order']=$origin;
        $rows[0]['recipient']=$rows[0]['handoffs'][0]['recipient']??null;
        if ($rows[0]['status']==='canceled') {
            $rows[0]['cancellation_reason']=query($db,"SELECT cancellation_reason FROM order_events
                WHERE lab_id=? AND order_id=? AND status='canceled' ORDER BY id DESC LIMIT 1",$scope)->fetchColumn()?:null;
        }
        $rows[0]['documents']=query($db,"SELECT id,kind,number,handoff_id FROM dental_current_documents
            WHERE lab_id=? AND (order_id=? OR (order_id=? AND kind='invoice')) ORDER BY id",
            [...$scope,documentBillingAnchor($db,...$scope)])->fetchAll();
        return $rows[0];
    }
    $current=$rows?intdiv($rows[0]['row_no']-1,30)+1:$page;
    $list=['rows'=>$rows,'page'=>$current,'count'=>(int)$result['count']]+($owner?['debt'=>(int)$result['debt']]:[]);
    if ($owner&&!$list['count']&&!query($db,'SELECT 1 FROM orders WHERE lab_id=? LIMIT 1',[$user['lab_id']])->fetchColumn())
        $list['first_order']=true;
    if ($pending=openScanCount($db,$lab)) $list['incoming']=$pending;
    if ($result['has_waits']??false) $list['has_waits']=true;
    if ($worker) $list['worker_name']=orderWorkerName($db,$lab,$worker);
    if (!$extra&&$term!==''&&$current===1&&($params['wait']??'')==='') $list+=trialSearchPage($db,$user,$term);
    return $list;
}

function journalAction(array $row,bool $owner): array {
    $self=$row['handover_mode']==='self';
    $open=['open','Открыть',''];
    $needsAct=!$row['warranty']&&$row['handoff_count']>$row['act_count'];
    $responsible=['open','Открыть','Владелец'];
    $replace=($row['scan_state']??null)==='replace';
    $replacement=['files','Заменить скан','Клиника'];
    return match (true) {
        !$row['active']&&$row['awaiting_receipt']=>['samples','Принять место','Администратор'],
        $row['need_return']=>['sample-return','Оформить возврат','Администратор'],
        !$row['active']&&$needsAct&&($row['balance']??0)<=0=>
            [isset($row['balance'])?'documents':'open','Оформить акт','Администратор'],
        !$row['active']&&$row['handed_count']>0&&isset($row['balance'])&&$row['balance']===0=>['documents','Документы',''],
        !$row['active']=>$row['handover_mode'] && ($row['balance']??0)>0?['payment','Оплата',$owner?'Владелец':'Администратор']:$open,
        $row['paused']=>['open','Открыть','Приостановлен'],
        !empty($row['waiting_since'])=>['await-answer','Открыть запрос','Врач'],
        !empty($row['missing_fields'])=>['clarify','Уточнить','Администратор'],
        !empty($row['request'])&&$row['unpriced']=>['price','Нужна оценка','Владелец'],
        !empty($row['request']['review'])=>['request-setup','Сверить договор','Владелец'],
        !empty($row['request']['works'])=>['request-setup','Проверить прайс','Владелец'],
        !empty($row['request'])=>['accept','Принять наряд','Администратор'],
        !$row['warranty']&&!$row['handover_mode']&&in_array($row['status'],['new','waiting'],true)=>
            $row['unpriced']?['price','Нужна оценка','Владелец']:['accept','Принять заказ','Администратор'],
        $row['needs_plan']=>['plan','Задать операции','Владелец'],
        $row['cad_blocked_count']>0&&$row['handover_mode']&&$owner=>$replace?$replacement:['files','Проверить CAD','Владелец'],
        $row['cad_blocked_count']>0&&$row['handover_mode']&&(!$row['allow_partial_handoff']||!$row['available_count'])
            &&!$row['awaiting_receipt']&&!$row['awaiting_review']&&!$row['rejected_sample']&&!$row['unassigned_samples']=>$replace?$replacement:$responsible,
        $row['cad_blocked_count']>0&&$row['handover_mode']&&$row['allow_partial_handoff']&&$row['available_count']>0=>
            $self?['handoff','Сдать','Администратор']:['delivery','Оформить доставку','Администратор'],
        $row['cad_blocked_count']>0&&$row['handover_mode']=>['samples','Проверить образцы','Администратор'],
        $row['handover_mode']==='delivery'&&$row['draft_ready']=>
            ['delivery','Оформить доставку','Администратор'],
        $row['status']==='ready'=>$self?['handoff','Сдать','Администратор']:['open','Открыть','Доставка'],
        $self&&$row['allow_partial_handoff']&&$row['available_count']>0=>['handoff','Сдать','Администратор'],
        $owner&&$row['allow_partial_handoff']&&$row['pending_quality']=>['check-item','Проверить изделие','Владелец'],
        $row['awaiting_receipt']=>['samples','Принять место','Администратор'],
        $row['awaiting_review']=>['samples','Проверить слепок','Администратор'],
        $row['rejected_sample']=>['samples','Заменить слепок','Администратор'],
        $row['unassigned_samples']=>['samples','Связать с забором','Администратор'],
        $row['allow_partial_handoff']&&$row['pending_quality']=>$responsible,
        $row['missing_source']&&$row['source']==='physical'=>['open','Уточнить забор','Диспетчер'],
        $row['missing_source']&&$replace=>$replacement,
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
        $needsAct&&!empty($row['wait'])&&!$row['wait']['mine']=>['documents','Оформить акт','Администратор'],
        $row['shortage']=>['open','Открыть','Дефицит · склад'],
        $row['unassigned']=>$owner?['assign','Назначить техника','Владелец']:$responsible,
        $row['planned_production']=>['open','Открыть',$row['assignee']?:'Производство'],
        default=>$open,
    };
}
