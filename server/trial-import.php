<?php
declare(strict_types=1);
require_once __DIR__.'/trial-sheet.php';
require_once __DIR__.'/trial-details.php';
require_once __DIR__.'/trial-archive.php';
require_once __DIR__.'/stock-opening.php';
require_once __DIR__.'/opening-balances.php';

function trialAccess(PDO $db,array $user): void {
    owner($user);
    requireValue(journalPilot($db,$user),'Пробный импорт доступен в пилотной лаборатории.',403);
}

function trialInfo(PDO $db,array $user,array $params): array {
    trialAccess($db,$user);
    $lab=$user['lab_id'];
    if (isset($params['template'])) {
        $format=text($params,'template','Шаблон',4,true);
        return ['file'=>base64_encode(trialTemplate($format,($params['detail']??'')==='1'))];
    }
    $history=query($db,"SELECT b.number,b.source,b.organization,b.as_of,b.file_sha256,b.created_at,u.name AS author,
        b.reverted_at,r.name AS reverted_by FROM trial_import_batches b JOIN users u ON u.id=b.author_id
        LEFT JOIN users r ON r.id=b.reverted_by WHERE b.lab_id=? ORDER BY b.number DESC LIMIT 50",[$lab])->fetchAll();
    $number=isset($params['number'])?countValue($params['number'],999999):($history[0]['number']??null);
    $report=$number?query($db,'SELECT report FROM trial_import_batches WHERE lab_id=? AND number=?',[$lab,$number])->fetchColumn():null;
    requireValue(!$number||$report,'Пакет не найден.',404);
    return ['history'=>$history,'columns'=>TRIAL_COLUMNS,'extra'=>TRIAL_EXTRA,'number'=>$number,
        'files'=>$number?trialFileList($db,$lab,(int)$number):[],
        'report'=>$report?json_decode($report,true,16,JSON_THROW_ON_ERROR):null,
        'clinics'=>query($db,'SELECT id,name,inn FROM clinics WHERE lab_id=? ORDER BY name,id',[$lab])->fetchAll()];
}

function trialMoney(string $v,string $column,bool $signed=false): int {
    $v=str_replace(["\u{00A0}","\u{202F}"],' ',$v);
    requireValue(preg_match('/^([-+]?)([0-9]{1,9}|[0-9]{1,3}(?: [0-9]{3}){1,2})(?:[,.]([0-9]{1,2}))?$/D',$v,$m)===1
        &&($signed||$m[1]!=='-'),"Проверьте поле «{$column}». Нужна сумма в рублях с точностью до копейки.");
    return ($m[1]==='-'?-1:1)*((int)str_replace(' ','',$m[2])*100+(int)str_pad($m[3]??'',2,'0'));
}

function trialDate(string $v,string $field,bool $excel=false): string {
    if ($v==='') return '';
    if ($excel&&ctype_digit($v)&&strlen($v)===5) $v=(new DateTimeImmutable('1899-12-30'))->modify("+$v days")->format('Y-m-d');
    if (preg_match('/^(\d\d)\.(\d\d)\.(\d{4})$/D',$v,$m)) $v="$m[3]-$m[2]-$m[1]";
    return optionalDate([$field=>$v],$field,(TRIAL_COLUMNS+TRIAL_EXTRA)[$field])??'';
}

function trialRecord(array $row,string $day,bool $excel): array {
    $type=mb_strtolower($row['type']);
    if (isset(TRIAL_TYPES[$type])) return trialDetailRecord($row,$day,$excel,TRIAL_TYPES[$type]);
    requireValue(in_array($type,['клиника','наряд'],true),'Укажите тип «Клиника» или «Наряд».');
    $clinic=$type==='клиника';
    $out=['type'=>$clinic?'clinic':'order','key'=>text($row,'key','Код',80,true),'name'=>text($row,'name','Название',180,true)];
    foreach ($row as $k=>$v) {
        if (in_array($k,['type','key','name'],true)) continue;
        $balance=in_array($k,['unassigned','control'],true);
        requireValue($v===''||(!isset(TRIAL_EXTRA[$k])&&$clinic===$balance),
            'Лишнее поле для этого типа строки — '.(TRIAL_COLUMNS+TRIAL_EXTRA)[$k].'.');
    }
    if ($clinic) {
        foreach (['unassigned','control'] as $field) $out[$field]=trialMoney($row[$field],TRIAL_COLUMNS[$field],true);
        return $out;
    }
    foreach (['payer','number','case','unit'] as $field) $out[$field]=text($row,$field,TRIAL_COLUMNS[$field],80,true);
    $out['quantity']=countValue($row['quantity'],10000);
    requireValue(in_array($out['unit'],['шт.','зв.','компл.','ед.','пара'],true),'Единица работы — шт., зв., компл., ед. или пара.');
    foreach (['created','due','closed','delivered','paid_on'] as $field) $out[$field]=trialDate($row[$field],$field,$excel);
    requireValue($out['created']&&$out['created']<=$day&&$out['due']>=$out['created'],'Проверьте дату создания и срок.');
    foreach (['closed','delivered','paid_on'] as $field) {
        requireValue(!$out[$field]||($out[$field]>=$out['created']&&$out[$field]<=$day),
            'Дата «'.TRIAL_COLUMNS[$field].'» должна быть между созданием и датой переноса.');
    }
    foreach (['price','charged','paid'] as $field) $out[$field]=trialMoney($row[$field],TRIAL_COLUMNS[$field]);
    requireValue(!$out['charged']||$out['delivered'],'Начисление без даты передачи. Проверьте основание.');
    requireValue((bool)$out['paid']===(bool)$out['paid_on'],'Проверьте сумму оплат и дату последней оплаты.');
    return $out;
}

function trialPlan(PDO $db,string $lab,array $input): array {
    $source=text($input,'source','Источник',12,true);
    requireValue(in_array($source,['ztl12','expert','manual'],true),'Выберите источник.');
    $org=text($input,'organization','Код организации',80,true);
    $day=optionalDate($input,'as_of','Дата переноса');
    requireValue($day&&$day<=(new DateTimeImmutable('now',new DateTimeZone('Asia/Yekaterinburg')))->format('Y-m-d'),
        'Укажите дату переноса не позднее сегодняшней.');
    [$headers,$sheet,$hash]=trialSheet($input);
    $map=$input['mapping']??null;
    requireValue(is_array($map),'Сопоставьте столбцы.');
    $detailed=(bool)array_intersect_key($map,TRIAL_EXTRA);
    $columns=$detailed?TRIAL_COLUMNS+TRIAL_EXTRA:TRIAL_COLUMNS;
    $map=array_intersect_key($map,$columns);
    $used=[];
    foreach ($columns as $field=>$label) {
        $column=$map[$field]??null;
        requireValue(is_string($column)&&in_array($column,$headers,true),"Сопоставьте поле «{$label}».");
        requireValue(!isset($used[$column]),"Столбец «{$column}» уже выбран.");
        $used[$column]=true;
    }
    $links=$input['links']??[];
    requireValue(is_array($links),'Проверьте связи клиник.');
    $committed=committedPayers($db,$lab,$source,$org);
    $clinics=array_column(query($db,'SELECT id,name FROM clinics WHERE lab_id=?',[$lab])->fetchAll(),'name','id');
    $prior=query($db,'SELECT number,report,reverted_at FROM trial_import_batches WHERE lab_id=? ORDER BY number DESC LIMIT 1',[$lab])->fetch();
    $active=$prior&&!$prior['reverted_at']?json_decode($prior['report'],true,16,JSON_THROW_ON_ERROR):null;
    $same=$active&&$active['source']===$source&&$active['organization']===$org&&$active['as_of']===$day;
    if ($same) foreach ($active['rows'] as $entry) {
        $v=$entry['values'];
        if (isset($v['clinic_id'])) $links['clinic:'.$v['key']]??=$v['clinic_id'];
    }
    $records=$seen=$bad=$clinicRows=$sums=$old=$rawRows=[];
    $fail=static function(int $line,string $message) use (&$bad) { $bad[$line][]=$message; };
    $unique=static function(string $value,int $line,string $message) use (&$seen,$fail) {
        if (isset($seen[$value])) {
            $fail($line,$message.' Строка '.$seen[$value].'.');
            $fail($seen[$value],$message.' Строка '.$line.'.');
        } else $seen[$value]=$line;
    };
    foreach ($sheet as $line=>$cells) {
        $row=[];
        foreach ($columns as $field=>$label) $row[$field]=$cells[array_search($map[$field],$headers,true)]??'';
        $rawRows[$line]=$row;
        try {
            $r=trialRecord($row,$day,$input['format']==='xlsx');
            $unique($r['type'].':'.$r['key'],$line,'Повтор внешнего кода.');
            if ($r['type']==='clinic') {
                $link=$links['clinic:'.$r['key']]??'';
                $priorClinic=$committed[$r['key']]??null;
                if ($priorClinic) {
                    if ($link!==''&&$link!==$priorClinic) $fail($line,'Код плательщика связан с другой клиникой в рабочем наряде или расчётах.');
                    $link=$priorClinic;
                }
                if ($link!=='') {
                    requireValue(is_string($link)&&isset($clinics[$link]),'Клиника Dental недоступна.',422);
                    $unique('target:'.$link,$line,'Клиника Dental выбрана дважды.');
                    $r['clinic_id']=$link;
                }
                $clinicRows[$r['key']]=$line;
            } elseif ($r['type']==='order') {
                $unique('number:'.mb_strtolower($r['number']),$line,'Одинаковый старый номер.');
                $sums[$r['payer']]=($sums[$r['payer']]??0)+$r['charged']-$r['paid'];
            }
            $records[$line]=$r;
        } catch (RequestError $e) { $fail($line,$e->getMessage()); }
    }
    $audit=$detailed?trialValidateDetails($records,$fail,$unique):null;
    if ($same) foreach ($active['rows'] as $item) {
        $prev=$item['values'];
        $old[$prev['type'].':'.$prev['key']]=$prev;
    }
    $counts=['create'=>0,'link'=>0,'skip'=>0,'review'=>0];
    $rows=[];
    $total=0;
    foreach ($rawRows as $line=>$raw) {
        $r=$records[$line]??null;
        $decision=isset($r['clinic_id'])?'link':'create';
        $diff=[];
        $balance=null;
        if ($r) {
            $key=$r['type'].':'.$r['key'];
            if ($r['type']==='clinic') {
                $balance=$r['unassigned']+($sums[$r['key']]??0);
                $total+=$balance;
                if ($balance!==$r['control']) $fail($line,'Сальдо не совпало. Разница '.number_format(($balance-$r['control'])/100,2,',',' ').' ₽.');
            } elseif ($r['type']==='order'&&!isset($clinicRows[$r['payer']])) $fail($line,'Нет строки клиники с кодом '.$r['payer'].'.');
            if (isset($old[$key])) {
                foreach (array_unique([...array_keys($r),...array_keys($old[$key])]) as $field) {
                    if (($r[$field]??null)!==($old[$key][$field]??null))
                        $diff[$field]=[$old[$key][$field]??null,$r[$field]??null];
                }
                if ($diff) $fail($line,'Данные отличаются от пробной копии.');
                else $decision='skip';
                unset($old[$key]);
            } elseif ($active) $fail($line,$same?'В текущей копии этой записи нет.':'Уже есть копия для другой даты, организации или источника.');
        }
        if (isset($bad[$line])) $decision='review';
        $counts[$decision]++;
        $rows[]=['line'=>$line,'decision'=>$decision,'values'=>$r,'diff'=>$diff,'balance'=>$balance,
            'reason'=>implode(' ',$bad[$line]??[]),'input'=>isset($bad[$line])?$raw:null];
    }
    foreach ($old as $r) {
        $counts['review']++;
        $rows[]=['line'=>null,'decision'=>'review','values'=>$r,'diff'=>[],'balance'=>null,
            'reason'=>'В новом файле отсутствует запись из пробной копии.'];
    }
    $report=['source'=>$source,'organization'=>$org,'as_of'=>$day,'sha256'=>$hash,'mapping'=>$map,
        'number'=>$active?$prior['number']:($prior['number']??0)+1,'counts'=>$counts,'rows'=>$rows,'balance'=>$total,
        'can_save'=>!$active&&!$counts['review']];
    if ($audit!==null) $report['audit']=$audit;
    $report['version']=hash('sha256',json_encode($report,JSON_THROW_ON_ERROR));
    return $report;
}

function trialAction(PDO $db,array $user,string $action,array $input): array {
    trialAccess($db,$user);
    $lab=$user['lab_id'];
    if ($action==='trial-attach') return attachTrialFile($db,$user,$input);
    if (in_array($action,['trial-balance-preview','trial-balance-confirm'],true))
        return transferBalance($db,$user,$input,$action==='trial-balance-confirm');
    if (str_starts_with($action,'trial-stock-')) return openingAction($db,$user,$action,$input);
    if (in_array($action,['trial-resume-preview','trial-resume-confirm'],true))
        return resumeWork($db,$user,$input,$action==='trial-resume-confirm');
    if ($action==='trial-columns') {
        [$headers,$sheet]=trialSheet($input);
        return ['headers'=>$headers,'count'=>count($sheet)];
    }
    if ($action==='trial-rollback') {
        $number=countValue($input['number']??null,999999);
        $record=query($db,'UPDATE trial_import_batches SET reverted_at=now(),reverted_by=?
            WHERE lab_id=? AND number=? AND reverted_at IS NULL RETURNING number',[$user['id'],$lab,$number])->fetchColumn();
        requireValue((bool)$record,'Пробная копия уже отключена.',409);
        return ['number'=>$number];
    }
    requireValue(in_array($action,['trial-preview','trial-confirm'],true),'Неизвестное действие.',404);
    $plan=trialPlan($db,$lab,$input);
    if ($action==='trial-preview') return $plan;
    requireValue($plan['can_save']&&hash_equals($plan['version'],text($input,'version','Версия сверки',64,true)),
        'Состав пробной копии изменился. Повторите проверку.',409);
    query($db,'INSERT INTO trial_import_batches(lab_id,number,source,organization,as_of,file_sha256,report,author_id)
        VALUES (?,?,?,?,?,?,?,?)',[$lab,$plan['number'],$plan['source'],$plan['organization'],$plan['as_of'],$plan['sha256'],
            json_encode($plan,JSON_THROW_ON_ERROR),$user['id']]);
    indexTrialOrders($db,$lab,$plan['number']);
    return ['number'=>$plan['number']];
}
