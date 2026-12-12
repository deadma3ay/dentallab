<?php
declare(strict_types=1);

// Pilot format: one visible worksheet, literal values, up to 200 records.
const TRIAL_COLUMNS=[
    'type'=>'Тип','key'=>'Код','name'=>'Название','payer'=>'Код клиники','number'=>'Старый номер',
    'case'=>'Код случая','quantity'=>'Количество','unit'=>'Единица','created'=>'Создан',
    'due'=>'Срок','closed'=>'Закрыт в цехе','delivered'=>'Передан','paid_on'=>'Оплачен',
    'price'=>'Цена работ','charged'=>'Начислено','paid'=>'Оплаты','unassigned'=>'Без привязки','control'=>'Сальдо',
];
const TRIAL_EXTRA=[
    'order_key'=>'Код наряда','item_key'=>'Код изделия','worker'=>'Код техника','rate'=>'Ставка',
    'statement'=>'Код ведомости','amount'=>'Сумма','holder'=>'Держатель','code'=>'Код работы или операции',
];
const TRIAL_SAMPLE=[
    ['Клиника','K-01','Белая линия','','','','','','','','','','','','','','-500','5500'],
    ['Наряд','O-01','Две коронки','K-01','0017','DL-017','2','шт.','2025-03-20','2025-04-04','2025-03-31','2025-04-03','2025-04-05','9 000,00','9000','3000'],
    ['Наряд','O-02','Мост','K-01','0018','DL-018','1','шт.','2025-04-05','2025-05-10','','','','8400','0','0'],
    ['Клиника','K-02','Вторая клиника','','','','','','','','','','','','','','-1000,25','-1000,25'],
];

function trialZip(callable $run): mixed {
    $file=tempnam(sys_get_temp_dir(),'dental-sheet-');
    requireValue($file!==false,'Не удалось подготовить таблицу.',500);
    $zip=new ZipArchive();
    try { return $run($file,$zip); }
    finally {
        unset($zip);
        if (is_file($file)) unlink($file);
    }
}

function trialTemplate(string $format,bool $detail=false): string {
    $columns=$detail?TRIAL_COLUMNS+TRIAL_EXTRA:TRIAL_COLUMNS;
    $rows=[array_values($columns),...TRIAL_SAMPLE];
    if ($detail) foreach (trialSampleDetails() as $record) {
        $rows[]=array_map(static fn($field)=>$record[$field]??'',array_keys($columns));
    }
    return trialTableFile($format,$rows);
}

function trialTableFile(string $format,array $rows): string {
    if ($format==='csv') {
        $csv=fopen('php://temp','w+');
        foreach ($rows as $fields) fputcsv($csv,$fields,';','"','');
        rewind($csv);
        $bytes=stream_get_contents($csv);
        fclose($csv);
        return "\xEF\xBB\xBF".$bytes;
    }
    requireValue($format==='xlsx','Выберите CSV или XLSX.');
    return trialZip(static function($file,$zip) use ($rows) {
        requireValue($zip->open($file,ZipArchive::OVERWRITE)===true,'Не удалось создать таблицу.',500);
        $ns='http://schemas.openxmlformats.org/';
        $main=$ns.'spreadsheetml/2006/main';
        $relations=$ns.'officeDocument/2006/relationships';
        $zip->addFromString('[Content_Types].xml','<Types xmlns="'.$ns.'package/2006/content-types">
            <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
            <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
            <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
        foreach (['_rels/.rels'=>['officeDocument','xl/workbook.xml'],'xl/_rels/workbook.xml.rels'=>['worksheet','worksheets/sheet1.xml']] as $path=>[$type,$target]) {
            $zip->addFromString($path,'<Relationships xmlns="'.$ns.'package/2006/relationships"><Relationship Id="rId1" Type="'.
                $relations.'/'.$type.'" Target="'.$target.'"/></Relationships>');
        }
        $zip->addFromString('xl/workbook.xml','<workbook xmlns="'.$main.'" xmlns:r="'.$relations.'"><sheets>
            <sheet name="Переезд" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $xml='<worksheet xmlns="'.$main.'"><cols><col min="1" max="'.count($rows[0]).'" width="23" customWidth="1"/></cols><sheetData>';
        foreach ($rows as $i=>$fields) {
            $xml.='<row r="'.($i+1).'">';
            foreach ($fields as $j=>$value) $xml.='<c r="'.chr(65+$j).($i+1).'" t="inlineStr"><is><t>'.
                htmlspecialchars($value,ENT_XML1,'UTF-8').'</t></is></c>';
            $xml.='</row>';
        }
        $zip->addFromString('xl/worksheets/sheet1.xml',$xml.'</sheetData></worksheet>');
        requireValue($zip->close(),'Не удалось записать таблицу.',500);
        return file_get_contents($file);
    });
}

function trialXml(ZipArchive $zip,string $path): DOMDocument {
    $entry=$zip->statName($path);
    requireValue($entry&&$entry['size']>0&&$entry['size']<=2000000,'Проверьте размер и структуру XLSX.');
    $xml=$zip->getFromName($path,2000001);
    requireValue(is_string($xml)&&strlen($xml)===$entry['size']&&mb_check_encoding($xml,'UTF-8')
        &&!str_contains($xml,"\0")&&!preg_match('/<!DOCTYPE|<!ENTITY/i',$xml)&&substr_count($xml,'<')<=75000,
        'Нужен обычный XLSX с текстом и числами.');
    $dom=new DOMDocument();
    requireValue(@$dom->loadXML($xml,LIBXML_NONET|LIBXML_COMPACT)&&!$dom->doctype,'Не удалось прочитать лист XLSX.');
    return $dom;
}

function trialExcel(string $bytes): array {
    return trialZip(static function($file,$zip) use ($bytes) {
        requireValue(file_put_contents($file,$bytes)===strlen($bytes)&&$zip->open($file,ZipArchive::RDONLY)===true
            &&$zip->numFiles<=80,'Не удалось открыть XLSX. Сохраните один лист без пароля.');
        $book=trialXml($zip,'xl/workbook.xml');
        $sheets=$book->getElementsByTagName('sheet');
        $epoch=$book->getElementsByTagName('workbookPr')->item(0)?->getAttribute('date1904');
        requireValue($sheets->length===1&&in_array($sheets->item(0)->getAttribute('state'),['','visible'],true)
            &&!in_array($epoch,['1','true'],true),'Нужен один открытый лист в формате дат Excel 1900.');
        $shared=[];
        if ($zip->locateName('xl/sharedStrings.xml')!==false) {
            foreach (trialXml($zip,'xl/sharedStrings.xml')->getElementsByTagName('si') as $node) {
                requireValue(count($shared)<6000,'Слишком много строк в XLSX.');
                $shared[]=$node->textContent;
            }
        }
        $sheet=trialXml($zip,'xl/worksheets/sheet1.xml');
        requireValue(!$sheet->getElementsByTagName('f')->length&&!$sheet->getElementsByTagName('mergeCell')->length,
            'Сохраните значения без формул и объединённых ячеек.');
        $rows=[];
        foreach ($sheet->getElementsByTagName('row') as $row) {
            $n=(int)$row->getAttribute('r');
            requireValue($n>=1&&$n<=201&&!isset($rows[$n])&&$n>array_key_last($rows)
                &&!in_array($row->getAttribute('hidden'),['1','true'],true),'Проверьте нумерацию и видимость строк. Максимум 200 записей.');
            $cells=[];
            foreach ($row->getElementsByTagName('c') as $cell) {
                requireValue(preg_match('/^([A-Z])'.$n.'$/D',$cell->getAttribute('r'),$m)===1,'Поддерживаются столбцы от A до Z.');
                $idx=ord($m[1])-65;
                $type=$cell->getAttribute('t');
                requireValue(!isset($cells[$idx])&&in_array($type,['s','inlineStr','str','n','d',''],true),"Проверьте значения в строке $n.");
                $v=$cell->getElementsByTagName($type==='inlineStr'?'is':'v')->item(0)?->textContent??'';
                if ($type==='s') {
                    requireValue(ctype_digit($v)&&isset($shared[(int)$v]),"Не найден текст строки $n.");
                    $v=$shared[(int)$v];
                }
                $cells[$idx]=$v;
            }
            ksort($cells);
            $rows[$n]=$cells;
        }
        return $rows;
    });
}

function trialCsv(string $bytes): array {
    $body=preg_replace('/^\xEF\xBB\xBF/','',$bytes);
    if (!mb_check_encoding($body,'UTF-8')) $body=mb_convert_encoding($body,'UTF-8','Windows-1251');
    requireValue(!str_contains($body,"\0")&&!str_contains($body,"�"),'Используйте кодировку UTF-8 или Windows-1251.');
    $first=strtok($body,"\r\n");
    $separator=';';
    foreach ([',',"\t"] as $s) if (substr_count($first,$s)>substr_count($first,$separator)) $separator=$s;
    $in=fopen('php://temp','w+');
    fwrite($in,$body);
    rewind($in);
    $rows=[];
    while (($row=fgetcsv($in,0,$separator,'"',''))!==false) {
        requireValue(count($rows)<201&&count($row)<=26,'Загрузите до 200 записей и 26 столбцов.');
        $rows[count($rows)+1]=$row;
    }
    fclose($in);
    return $rows;
}

function trialSheet(array $input): array {
    $encoded=text($input,'file','Файл',1400000,true);
    $bytes=base64_decode($encoded,true);
    requireValue($bytes!==false&&strlen($bytes)<=1048576,'Загрузите файл до 1 МБ.');
    $rows=match($input['format']??null) {
        'csv'=>trialCsv($bytes),'xlsx'=>trialExcel($bytes),
        default=>throw new RequestError('Выберите CSV или XLSX.',422),
    };
    $headers=$rows[1]??[];
    unset($rows[1]);
    requireValue($headers&&array_is_list($headers),'Первая строка должна содержать названия столбцов без пропусков.');
    $headers=array_map(static fn($v)=>trim((string)$v),$headers);
    requireValue(count(array_unique($headers))===count($headers)&&!in_array('',$headers,true)
        &&max(array_map('mb_strlen',$headers))<=100,'Проверьте названия столбцов, дубли и пустые заголовки.');
    foreach ($rows as $n=>$row) {
        $row=array_map(static fn($v)=>trim((string)$v),$row);
        if (!array_filter($row,'strlen')) { unset($rows[$n]); continue; }
        requireValue(max(array_keys($row))<count($headers)&&max(array_map('mb_strlen',$row))<=250,"Проверьте длину полей и столбцы строки $n.");
        $rows[$n]=$row;
    }
    requireValue((bool)$rows,'В таблице нет записей.');
    return [$headers,$rows,hash('sha256',$bytes)];
}
