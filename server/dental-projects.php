<?php
declare(strict_types=1);
require_once __DIR__.'/work-fields.php';
require_once __DIR__.'/project-handoff.php';

// Project metadata never substitutes for the verified geometries in cad_versions.
function dentalProjectTeeth(mixed $raw): array {
    requireValue(is_array($raw)&&array_is_list($raw)&&$raw&&count($raw)<=32,'Проверьте список зубов.');
    $rows=[];
    $work=false;
    foreach ($raw as $v) {
        requireValue(is_array($v),'Проверьте запись зуба.');
        $tooth=text($v,'tooth','Зуб',2,true);
        requireValue((bool)preg_match('/^[1-4][1-8]$/D',$tooth)&&!isset($rows[$tooth]),'Проверьте номера FDI и повторы.');
        $type=text($v,'type','Тип работы',60,true);
        requireValue((bool)preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,59}$/D',$type),'Проверьте тип работы.');
        $active=!in_array(strtolower($type),['antagonist','missingtooth','healthytooth','healthy','adjacent','neighbor','neighbour'],true);
        $work=$work||$active;
        $row=compact('tooth','type','active');
        foreach (['material'=>80,'shade'=>40,'implant'=>60,'abutment'=>80,'incisal'=>40,'gingival'=>40] as $key=>$size) {
            $value=text($v,$key,'Параметр проекта',$size);
            requireValue(!preg_match('/[<>\p{C}]/u',$value),'Недопустимый символ в параметре проекта.');
            $row[$key]=$value;
        }
        foreach (['connector','situ'] as $key) {
            requireValue(is_bool($v[$key]??false),'Проверьте признаки проекта.');
            $row[$key]=$v[$key]??false;
        }
        $rows[$tooth]=$row;
    }
    requireValue($work,'В проекте нет работ для наряда.');
    ksort($rows);
    return array_values($rows);
}

function dentalProjectItems(PDO $db,string $lab,bool $withStock=false): array {
    $extra=$withStock?',production_template':'';
    $items=query($db,"SELECT id,name,sku,unit,material,journal_kind,implant_required,implant_hidden,shade_rule,material_rule,production_revision$extra
        FROM catalog_items c WHERE lab_id=? AND active AND journal_kind IN ('ask','single','bridge')
        AND jsonb_array_length(production_template)>0 AND NOT EXISTS (
            SELECT 1 FROM jsonb_array_elements(c.production_template) step WHERE step->>'billing_included'='false')
        ORDER BY name,id",[$lab])->fetchAll();
    if (!$withStock) return $items;

    // Mirror buildProductionPlan: primary and extra supplies per unit, preparation once per work code.
    // Only the norms are visible here. Never expose the template, costs, stock levels or assignments.
    $ids=$variants=[];
    foreach ($items as &$item) {
        $steps=json_decode($item['production_template'],true,12,JSON_THROW_ON_ERROR);
        unset($item['production_template']);
        $item['stock_plan']=[];
        foreach ($steps as $step) {
            $batch=($step['work_basis']??null)==='order'?$step['work_code_id']:null;
            if ($batch!==null) {
                // Compare preparation even when one version uses no materials at all.
                // The variant index is local to this catalogue response.
                $variants[$batch]??=[];
                $variant=array_search($step,$variants[$batch]);
                if ($variant===false) {
                    $variant=count($variants[$batch]);
                    $variants[$batch][]=$step;
                }
                $item['preparation']=['batch'=>$batch,'variant'=>$variant];
            }
            foreach ([$step,...($step['extra_materials']??[])] as $supply) {
                if (empty($supply['material_id'])) continue;
                $id=$supply['material_id'];
                $ids[$id]=true;
                $item['stock_plan'][]=['id'=>$id,'quantity'=>$supply['quantity'],'batch'=>$batch];
            }
        }
    }
    unset($item);
    if (!$ids) return $items;
    $stock=array_column(query($db,'SELECT id,sku,name,unit FROM materials WHERE lab_id=? AND id=ANY(?::uuid[])',
        [$lab,'{'.implode(',',array_keys($ids)).'}'])->fetchAll(),null,'id');
    foreach ($items as &$item) {
        foreach ($item['stock_plan'] as &$supply) {
            $material=$stock[$supply['id']]??null;
            if (!$material) {
                $item['stock_plan']=null;
                break;
            }
            unset($supply['id'],$material['id']);
            $supply+=$material;
        }
        unset($supply);
    }
    unset($item);
    return $items;
}

// A previous confirmed single unit is a suggestion, never a production decision.
// Suppress even a unique match if any accepted mapping used a different template
// or combined the same technical inputs into a bridge.
function dentalProjectHints(PDO $db,string $lab,array $clinics,array $items): array {
    $keys=implode(',',array_fill(0,count($clinics),'?'));
    $rows=query($db,"SELECT p.clinic_id,t->>'type' AS type,t->>'material' AS material,
            min(w->'item'->>'id') AS catalog_id,min((w->'item'->>'production_revision')::int) AS revision
        FROM dental_projects p
        CROSS JOIN LATERAL jsonb_array_elements(p.mapping) w
        CROSS JOIN LATERAL jsonb_array_elements(p.teeth) t
        WHERE p.lab_id=? AND p.clinic_id IN ($keys) AND p.order_id IS NOT NULL
            AND w->'teeth' @> jsonb_build_array(t->>'tooth') AND t->>'material'<>''
            AND lower(t->>'implant') IN ('none','') AND t->>'abutment'=''
        GROUP BY p.clinic_id,t->>'type',t->>'material'
        HAVING bool_and(w->>'kind'='single' AND t->>'connector'='false')
            AND count(DISTINCT w->'item')=1",[$lab,...$clinics])->fetchAll();
    $catalog=array_column($items,null,'id');
    $out=[];
    foreach ($rows as $row) {
        $i=$catalog[$row['catalog_id']]??null;
        if ($i&&!$i['implant_required']&&$i['production_revision']===$row['revision'])
            $out[$row['clinic_id']][$row['type']][$row['material']]=$i['id'];
    }
    return $out;
}

function dentalProjectList(PDO $db,array $user,array $params): array {
    $lab=$user['lab_id'];
    $tech=$user['role']==='technician';
    requireValue(($tech||canManageClinic($user))&&journalPilot($db,$user),'Проекты недоступны.',403);
    $focus=isset($params['focus'])?id($params['focus']):null;
    if ($tech) {
        $filter="p.lab_id=? AND p.technician_id=? AND p.state='pending'";
        $args=[$lab,$user['id']];
    } elseif ($focus) {
        $filter='p.lab_id=?';
        $args=[$lab];
    } else {
        $args=clinicScope($db,$user,$params['clinic']??null);
        $filter='p.lab_id=? AND p.clinic_id=?';
        if (!empty($params['guid'])) {
            $filter.=' AND p.guid=?';
            $args[]=id($params['guid']);
        } elseif (!empty($params['id'])) {
            $filter.=' AND p.guid=(SELECT guid FROM dental_projects d WHERE d.lab_id=p.lab_id AND d.clinic_id=p.clinic_id AND d.id=?)';
            $args[]=id($params['id']);
        } else $filter.=' AND bound.order_id IS NULL';
    }
    if ($focus) {
        $filter.=' AND p.id=?';
        $args[]=$focus;
    }
    $page=$focus?1:countValue($params['page']??1,99999);
    $offset=($page-1)*12;
    $rows=query($db,"SELECT p.id,p.clinic_id,p.guid,p.revision,p.teeth,p.state,p.technician_id,p.note,p.mapping,p.source_hash,
            p.created_at,p.decision_at,p.assignment_revision,coalesce(root.name,u.name) AS technician,c.name AS clinic,
            review.technician_enabled,transfer.reason AS transfer_reason,
            bound.order_id,o.number AS order_number,old.teeth AS previous,old.source_hash AS previous_hash
        FROM dental_projects p
        JOIN dental_current_reviews review ON review.lab_id=p.lab_id AND review.id=p.id
        LEFT JOIN dental_project_transfers transfer ON transfer.lab_id=p.lab_id AND transfer.project_id=p.id
            AND transfer.revision=p.assignment_revision
        JOIN clinics c ON c.lab_id=p.lab_id AND c.id=p.clinic_id
        JOIN users u ON u.lab_id=p.lab_id AND u.id=p.technician_id
        LEFT JOIN users root ON root.lab_id=u.lab_id AND root.id=u.login_user_id
        LEFT JOIN dental_projects bound ON bound.lab_id=p.lab_id AND bound.clinic_id=p.clinic_id AND bound.guid=p.guid AND bound.order_id IS NOT NULL
        LEFT JOIN orders o ON o.lab_id=p.lab_id AND o.clinic_id=p.clinic_id AND o.id=bound.order_id
        LEFT JOIN dental_projects old ON old.lab_id=p.lab_id AND old.clinic_id=p.clinic_id AND old.guid=p.guid AND old.revision=p.revision-1
        WHERE $filter
        ORDER BY p.created_at DESC,p.id LIMIT 13 OFFSET $offset",$args)->fetchAll();
    $more=count($rows)>12;
    if ($more) array_pop($rows);
    $catalog=$tech&&$rows?dentalProjectItems($db,$lab,true):[];
    $hints=$catalog?dentalProjectHints($db,$lab,array_values(array_unique(array_column($rows,'clinic_id'))),$catalog):[];
    foreach ($rows as &$row) {
        foreach (['teeth','mapping','previous'] as $key) if ($row[$key]!==null)
            $row[$key]=json_decode($row[$key],true,12,JSON_THROW_ON_ERROR);
        if ($tech) {
            $suggested=[];
            foreach ($row['teeth'] as $entry) {
                if (!$entry['active']||$entry['connector']||$entry['abutment']!==''||
                    !in_array(strtolower($entry['implant']),['','none'],true)) continue;
                $match=$hints[$row['clinic_id']][$entry['type']][$entry['material']]??null;
                if ($match) $suggested[$entry['tooth']]=$match;
            }
            $row['suggested']=(object)$suggested;
            unset($row['clinic_id'],$row['order_id'],$row['source_hash'],$row['previous_hash']);
        }
    }
    unset($row);
    if ($focus&&!$tech&&$rows) {
        $rows[0]['draft']=projectDraftState($db,$user,$rows[0])[0];
        $rows[0]['transfers']=dentalTransferHistory($db,$lab,[$focus])[$focus]??[];
    }
    return ['rows'=>$rows,'more'=>$more]+($tech?['catalog'=>$catalog]:
        ['technicians'=>journalLeadOptions($db,$lab)]);
}

function submitDentalProject(PDO $db,array $user,array $data): array {
    requireValue(journalEnabled($db,$user),'Недоступно.',403);
    [$lab,$clinic]=clinicScope($db,$user,$data['clinic']??null);
    $guid=id($data['guid']??null);
    $hash=text($data,'source_hash','Контрольная сумма',64,true);
    requireValue($guid!=='00000000-0000-0000-0000-000000000000'&&preg_match('/^[0-9a-f]{64}$/D',$hash)===1,'Проверьте проект.');
    $teeth=json_encode(dentalProjectTeeth($data['teeth']??null),JSON_THROW_ON_ERROR);
    $tech=id($data['technician_id']??null);
    requireValue(in_array($tech,array_column(journalLeadOptions($db,$lab),'id'),true),'Выберите действующего техника.',409);
    $scope=[$lab,$clinic,$guid];
    $last=query($db,"SELECT id,revision,state,technician_id,assignment_revision,source_hash,(teeth=?::jsonb) AS same
        FROM dental_projects WHERE lab_id=? AND clinic_id=? AND guid=? ORDER BY revision DESC LIMIT 1",[$teeth,...$scope])->fetch();
    $repeat=($data['recheck']??false)===true;
    if ($last&&$last['source_hash']===$hash) {
        requireValue($last['same'],'Данные файла не совпадают с предыдущей выгрузкой.',409);
        if (!$repeat) return ['id'=>$last['id'],'duplicate'=>true];
    }
    requireValue(($data['previous']??null)===($last['id']??null)&&($data['state']??null)===($last['state']??null),
        'Проект изменился. Откройте актуальную версию.',409);
    if ($last) {
        requireValue($last['state']!=='pending'||($data['assignment_revision']??0)===$last['assignment_revision'],
            'Ответственный за сверку менялся. Обновите проект и проверьте исполнителя.',409);
        requireValue(($data['confirmed']??false)===true,'Подтвердите повторную сверку.');
        $old=query($db,'SELECT 1 FROM dental_projects WHERE lab_id=? AND clinic_id=? AND guid=? AND source_hash=? AND revision<?',
            [...$scope,$hash,$last['revision']])->fetchColumn();
        requireValue(!$old||$last['source_hash']===$hash,'Это более ранняя версия. Откройте актуальную выгрузку.',409);
    }
    $row=query($db,"INSERT INTO dental_projects(lab_id,clinic_id,guid,revision,source_hash,teeth,created_by,technician_id)
        VALUES(?,?,?,?,?,?::jsonb,?,?) RETURNING id",[...$scope,($last['revision']??0)+1,$hash,$teeth,$user['id'],$tech])->fetch();
    notifyDentalTechnician($db,$lab,$row['id'],$tech,0);
    return $row+['duplicate'=>false];
}

function dentalProjectMapping(PDO $db,string $lab,array $teeth,mixed $works): array {
    $expected=array_column(array_filter($teeth,fn($t)=>$t['active']),null,'tooth');
    $items=array_column(dentalProjectItems($db,$lab,true),null,'id');
    $mapped=$preparations=[];
    requireValue(is_array($works)&&array_is_list($works)&&$works&&count($works)<=20,'Проверьте состав работ.');
    foreach ($works as $work) {
        requireValue(is_array($work),'Проверьте строку работы.');
        $item=$items[id($work['catalog_id']??null)]??null;
        requireValue($item&&$item['production_revision']===($work['production_revision']??null),'Шаблон изменился или недоступен. Обновите список.',409);
        $plan=$item['stock_plan'];
        requireValue($plan!==null,'Материал не найден. Попросите владельца проверить шаблон работы.',409);
        // Keep the historical item identity used by hints, draft handoff and acceptance unchanged.
        if (isset($item['preparation'])) {
            ['batch'=>$batch,'variant'=>$variant]=$item['preparation'];
            $preparations[$batch]??=$variant;
            requireValue($preparations[$batch]===$variant,'В работах разные правила общей подготовки. Попросите владельца сверить шаблоны.',409);
        }
        unset($item['stock_plan'],$item['preparation']);
        $numbers=$work['teeth']??null;
        requireValue(is_array($numbers)&&array_is_list($numbers)&&$numbers&&count($numbers)<=32,'Выберите зубы для работы.');
        $kind=count($numbers)>1?'bridge':'single';
        requireValue(in_array($item['journal_kind'],['ask',$kind],true),'Тип работы в каталоге не подходит для выбранных зубов.');
        $group=[];
        foreach ($numbers as $number) {
            requireValue(is_string($number)&&isset($expected[$number]),'Зуб повторяется или отсутствует в списке работ.');
            $group[]=$expected[$number];
            unset($expected[$number]);
        }
        requireValue(count(array_unique(array_map(fn($n)=>(int)$n<30?1:2,$numbers)))===1,
            'Для одного моста выберите зубы одной челюсти.');
        $present=fn($key)=>array_values(array_unique(array_filter(array_column($group,$key),fn($s)=>$s!=='')));
        $material=$present('material');
        $shade=$present('shade');
        $rules=workFieldRules($item,$kind);
        $needsImplant=$item['implant_required']||array_filter($group,fn($t)=>!in_array(strtolower($t['implant']),['','none'],true))!==[];
        requireValue(!$needsImplant||!$item['implant_hidden'],'Проект требует систему импланта. Выберите подходящий шаблон.');
        $mapped[]=['teeth'=>$numbers,'kind'=>$kind,'item'=>$item,'stock_plan'=>$plan,
            'material'=>$rules['material']!=='hidden'&&count($material)===1?$material[0]:'',
            'shade'=>$rules['shade']!=='hidden'&&count($shade)===1?$shade[0]:'',
            'requires_implant'=>$needsImplant];
    }
    requireValue(!$expected,'Сопоставьте все работы проекта.');
    return $mapped;
}

function reviewDentalProject(PDO $db,array $user,array $data): array {
    requireValue($user['role']==='technician'&&journalPilot($db,$user),'Нужен назначенный техник.',403);
    $lab=$user['lab_id'];
    $row=query($db,"SELECT p.* FROM dental_projects p WHERE lab_id=? AND id=? AND technician_id=?",
        [$lab,id($data['id']??null),$user['id']])->fetch();
    requireValue((bool)$row,'Проект не найден.',404);
    $scope=[$lab,$row['clinic_id'],$row['guid']];
    $last=query($db,'SELECT id FROM dental_projects WHERE lab_id=? AND clinic_id=? AND guid=? ORDER BY revision DESC LIMIT 1',$scope)->fetchColumn();
    requireValue($row['state']==='pending'&&$row['id']===$last,'Сверка уже закрыта или есть новая версия.',409);
    requireValue(($data['assignment_revision']??0)===$row['assignment_revision'],'Ответственный менялся. Откройте актуальную сверку.',409);
    $state=$data['decision']??'';
    requireValue(in_array($state,['approved','rejected'],true),'Выберите решение.');
    $linked=query($db,'SELECT 1 FROM dental_projects WHERE lab_id=? AND clinic_id=? AND guid=? AND order_id IS NOT NULL',$scope)->fetchColumn();
    $note=text($data,'note','Результат сверки',400,$state==='rejected'||$linked);
    $mapping=null;
    if ($state==='approved') {
        requireValue(($data['confirmed']??false)===true,'Подтвердите проверку проекта.');
        if (!$linked) $mapping=json_encode(dentalProjectMapping($db,$lab,json_decode($row['teeth'],true,8,JSON_THROW_ON_ERROR),
            $data['works']??null),JSON_THROW_ON_ERROR);
    }
    query($db,'UPDATE dental_projects SET state=?,decision_at=now(),note=?,mapping=?::jsonb WHERE lab_id=? AND id=?',
        [$state,$note,$mapping,$lab,$row['id']]);
    notifyDentalResult($db,$lab,$row['id']);
    return ['id'=>$row['id']];
}

// Same transaction and laboratory lock as journal acceptance and stock reservation.
function projectForAcceptance(PDO $db,array $user,array $data): ?string {
    $project=$data['project_id']??null;
    if (isset($data['draft_revision'])) {
        $draft=readJournalDraft($db,$user,['revision'=>$data['draft_revision']])['body'];
        requireValue(($draft->project_id??null)===$project,'Черновик изменился. Проверьте проект.',409);
    }
    if ($project===null) return null;
    $row=query($db,"SELECT p.mapping FROM dental_projects p WHERE p.lab_id=? AND p.clinic_id=? AND p.id=?
        AND p.state='approved' AND p.mapping IS NOT NULL AND NOT EXISTS (
            SELECT 1 FROM dental_projects n WHERE n.lab_id=p.lab_id AND n.clinic_id=p.clinic_id AND n.guid=p.guid
            AND (n.revision>p.revision OR n.order_id IS NOT NULL))",
        [$user['lab_id'],id($data['clinic']??null),id($project)])->fetch();
    requireValue((bool)$row,'Проект изменился или уже привязан к наряду. Откройте актуальную версию.',409);
    $mapped=json_decode($row['mapping'],true,12,JSON_THROW_ON_ERROR);
    $works=$data['works']??null;
    requireValue(is_array($works)&&array_is_list($works)&&count($works)===count($mapped),'Состав наряда отличается от подтверждённого проекта.',409);
    $items=array_column(dentalProjectItems($db,$user['lab_id']),null,'id');
    foreach ($mapped as $i=>$entry) {
        $work=$works[$i];
        $catalog=$entry['item']['id'];
        // Approvals created before per-field rules used the same default policy.
        $entry['item']+=['shade_rule'=>'auto','material_rule'=>'optional','implant_hidden'=>false];
        requireValue(isset($items[$catalog])&&$items[$catalog]==$entry['item'],'Шаблон изменился. Отправьте проект технику на повторную сверку.',409);
        requireValue(($work['catalog_id']??null)===$catalog&&($work['teeth']??null)===$entry['teeth']&&($work['kind']??null)===$entry['kind']
            &&!in_array('physical',journalInputKinds($work,1),true),'Работа или исходник отличаются от проекта. Проверьте сопоставление.',409);
        if ($entry['requires_implant']) text($work,'implant_system','Система импланта',100,true);
    }
    return $project;
}

function dentalProjectHistory(PDO $db,array $order): array {
    $rows=query($db,"SELECT p.id,p.guid,p.revision,p.state,p.teeth,p.created_at,p.decision_at,p.note,p.order_id IS NOT NULL AS original,
            coalesce(root.name,u.name) AS technician,a.name AS author
        FROM dental_projects bound JOIN dental_projects p
            ON p.lab_id=bound.lab_id AND p.clinic_id=bound.clinic_id AND p.guid=bound.guid
        JOIN users u ON u.id=p.technician_id AND u.lab_id=p.lab_id
        JOIN users a ON a.id=p.created_by AND a.lab_id=p.lab_id
        LEFT JOIN users root ON root.id=u.login_user_id AND root.lab_id=u.lab_id
        WHERE bound.lab_id=? AND bound.order_id=? ORDER BY p.revision DESC",[$order['lab_id'],$order['id']])->fetchAll();
    $transfers=dentalTransferHistory($db,$order['lab_id'],array_column($rows,'id'));
    foreach ($rows as &$row) {
        $row['teeth']=json_decode($row['teeth'],true,8,JSON_THROW_ON_ERROR);
        $row['transfers']=$transfers[$row['id']]??[];
    }
    return $rows;
}
