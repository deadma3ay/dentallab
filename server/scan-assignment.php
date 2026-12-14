<?php
declare(strict_types=1);

// The only input here is the typed assignment. No geometry, filenames,
// correspondence metadata or prices participate in the suggestion.
function scanAssignmentFields(string $assignment): array {
    $labels=['работа'=>'work','артикул'=>'sku','код работы'=>'sku','sku'=>'sku',
        'зуб'=>'teeth','зубы'=>'teeth','зубы fdi'=>'teeth','fdi'=>'teeth','оттенок'=>'shade','цвет'=>'shade',
        'материал'=>'material','срок'=>'due','система импланта'=>'implant_system','конструкция'=>'kind'];
    $groups=[];
    $fields=[];
    $dates=[];
    $skipped=$price=false;
    $parts=preg_split('/\R|;(?=\h*\p{L})/u',$assignment);
    foreach ($parts as $part) {
        $part=trim($part);
        if ($part==='') continue;
        if (preg_match('/^([^:=]{1,30})[:=]\h*(.*)$/uD',$part,$m)) {
            $key=$labels[mb_strtolower(trim($m[1]))]??null;
            $value=trim($m[2]);
        } elseif (preg_match('/^(зубы?|fdi|оттенок|цвет|срок)\h+(.+)$/iuD',$part,$m)) {
            $key=$labels[mb_strtolower($m[1])];
            $value=trim($m[2]);
        } elseif (preg_match('/^(?:коронки|коронка)\h+([0-9 ,;]+)(?:\.\h*[^.,;:\d]{1,40},\h*(?:оттенок|цвет)\h+([а-яa-z][0-9](?:[.,][0-9])?))?\.?$/iuD',$part,$m)) {
            // A short note supplies numbers and possibly shade, never a SKU
            // or material inferred from a phrase between punctuation marks.
            if ($fields) $groups[]=$fields;
            $fields=['teeth'=>trim($m[1])];
            if (isset($m[2])) $fields['shade']=$m[2];
            $skipped=true;
            continue;
        } else {
            $skipped=true;
            continue;
        }
        if (!$key) {
            if (preg_match('/^(?:цена|сумма|стоимость|тариф)\s*[:=]/iu',$part)) {
                $price=true;
                continue;
            }
            $skipped=true;
            continue;
        }
        if ($key==='due') {
            $dates[]=$value;
            continue;
        }
        // A name and SKU can jointly identify one position. Once the first
        // position has details, the next identifier starts the next position.
        $identified=isset($fields['sku'])||isset($fields['work']);
        $hasDetails=array_diff_key($fields,['work'=>true,'sku'=>true]);
        if (in_array($key,['work','sku'],true)&&(isset($fields[$key])||($identified&&$hasDetails))) {
            $groups[]=$fields;
            $fields=[];
        }
        // Repeated fields inside a work can refer to different teeth.
        // Leave the field blank for human review, never take the last value.
        $fields[$key]=isset($fields[$key])?'':$value;
    }
    if ($fields) $groups[]=$fields;
    return [$groups,$dates,$skipped,$price];
}

function scanAssignmentCatalog(PDO $db,string $lab,array $groups): array {
    $terms=[];
    foreach ($groups as $position=>$fields) {
        if (!isset($fields['sku'])&&!isset($fields['work'])) continue;
        if (($fields['sku']??null)===''||($fields['work']??null)==='') continue;
        $terms[]=['pos'=>$position,'sku'=>$fields['sku']??null,'name'=>$fields['work']??null];
    }
    if (!$terms) return [];
    // Two rows suffice to distinguish a unique match from an ambiguous one.
    $rows=query($db,"SELECT q.pos,i.* FROM jsonb_to_recordset(?::jsonb) q(pos int,sku text,name text)
        CROSS JOIN LATERAL (
            SELECT id,name,sku,unit,material,journal_kind,implant_required,implant_hidden,shade_rule,material_rule
            FROM catalog_items WHERE lab_id=? AND active
            AND (q.sku IS NULL OR dental_fold(sku)=dental_fold(q.sku))
            AND (q.name IS NULL OR dental_fold(name)=dental_fold(q.name))
            LIMIT 2
        ) i",[json_encode($terms,JSON_THROW_ON_ERROR),$lab])->fetchAll();
    $matches=[];
    foreach ($rows as $item) {
        $position=$item['pos'];
        unset($item['pos']);
        $matches[$position][]=$item;
    }
    return $matches;
}

function scanAssignment(PDO $db,string $lab,string $assignment,bool $reviewKind=false): array {
    [$groups,$dates,$skipped,$price]=scanAssignmentFields($assignment);
    $result=['works'=>[],'due'=>'','warnings'=>[]];
    if (count($groups)>20) {
        $result['warnings'][]='Больше 20 работ. Проверьте состав и разделите задание вручную.';
        return $result;
    }
    if ($dates) {
        if (count($dates)===1) {
            $format=str_contains($dates[0],'.')?'d.m.Y':'Y-m-d';
            $date=DateTimeImmutable::createFromFormat('!'.$format,$dates[0],LabClock::zone());
            if ($date&&$date->format($format)===$dates[0]&&$date->format('Y-m-d')>=journalToday())
                $result['due']=$date->format('Y-m-d');
        }
        if (!$result['due']) $result['warnings'][]='Сверьте срок. Нужна одна действующая дата.';
    }
    if ($price) $result['warnings'][]='Цена из сообщения не применяется. Сумму считаем по прайсу.';
    if ($skipped) $result['warnings'][]='Часть текста не перенесена. Сверьте задание целиком.';
    $matches=scanAssignmentCatalog($db,$lab,$groups);
    foreach ($groups as $position=>$fields) {
        $label='Работа № '.($position+1).' · ';
        $found=$matches[$position]??[];
        $item=count($found)===1?$found[0]:null;
        $kind=['мост'=>'bridge','отдельные изделия'=>'single','отдельное изделие'=>'single',
            'модель'=>'model','модель без зубов'=>'model'][mb_strtolower($fields['kind']??'')]??null;
        $fixed=$item&&$item['journal_kind']!=='ask'?$item['journal_kind']:null;
        if (!$item) {
            if ($kind==='model'&&isset($fields['teeth'])) $kind=null;
            $result['warnings'][]=$label.($found?'несколько совпадений в прайсе. Выберите работу.':'выберите работу в прайсе.');
        } elseif ((isset($fields['kind'])&&!$kind)||($kind&&$fixed&&$kind!==$fixed)
            ||in_array($fixed,['kit','repair'],true)||(($kind??$fixed)==='model'&&isset($fields['teeth']))) {
            $result['warnings'][]=$label.'проверьте конструкцию и выберите работу вручную.';
            $item=$fixed=$kind=null;
        } elseif (!$kind&&!$fixed) {
            $result['warnings'][]=$label.'уточните конструкцию для расчёта.';
        }
        $work=['item'=>$item,'kind'=>$kind??$fixed??'single','teeth'=>[]];
        // A fallback for an empty row is not a doctor's explicit choice.
        if ($reviewKind) $work['requested_kind']=$kind;
        if (isset($fields['teeth'])) {
            $fdi=$fields['teeth'];
            $teeth=preg_split('/[\s,;]+/u',$fdi);
            if (preg_match('/^[1-4][1-8](?:(?:\h*[,;]\h*|\h+)[1-4][1-8])*$/uD',$fdi)
                &&count(array_unique($teeth))===count($teeth)&&count($teeth)<=($work['kind']==='bridge'?32:20))
                $work['teeth']=$teeth;
            else $result['warnings'][]=$label.'проверьте каждый номер FDI. Диапазоны и повторы не перенесены.';
        }
        foreach (['shade'=>40,'material'=>80,'implant_system'=>100] as $key=>$limit) {
            if (!isset($fields[$key])) continue;
            $value=$fields[$key];
            $name=['shade'=>'оттенок','material'=>'материал','implant_system'=>'систему импланта'][$key];
            if ($value===''||mb_strlen($value)>$limit||preg_match('/\p{C}|https?:|@/iu',$value)
                ||($key==='shade'&&!preg_match('/^(?=[^\s]*[0-9])[\p{L}0-9]+(?:[.,-][0-9]+)?$/uD',$value))) {
                $result['warnings'][]=$label.'проверьте '.$name.' вручную.';
                continue;
            }
            if ($key==='shade') $value=strtr(mb_strtoupper($value),['А'=>'A','В'=>'B','С'=>'C']);
            if ($key==='material'&&!empty($item['material'])) {
                if (mb_strtolower($value)===mb_strtolower($item['material'])) continue;
                $result['warnings'][]=$label.'материал отличается от прайса. Сверьте позицию.';
            }
            // Existing work validation keeps conflicting or hidden values
            // visible until the receptionist explicitly resolves them.
            $work[$key]=$value;
        }
        $result['works'][]=$work;
    }
    return $result;
}
