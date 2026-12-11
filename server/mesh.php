<?php
declare(strict_types=1);

function meshLine($file,int $limit=16384): ?string {
    $line=fgets($file,$limit+1);
    if ($line===false) return null;
    requireValue(!str_contains($line,"\0")&&(str_ends_with($line,"\n")||feof($file)),
        'В файле есть слишком длинная строка или неверный двоичный блок.');
    return trim($line);
}

function meshNumber(string $value): bool {
    return strlen($value)<=48&&preg_match('/^[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:e[+-]?[0-9]+)?$/iD',$value)===1
        &&is_finite((float)$value);
}

function validateStl($file,int $length): void {
    $header=fread($file,84);
    if (strlen($header)===84) {
        $count=unpack('V',substr($header,80,4))[1];
        if ($count>0&&84+$count*50===$length) {
            for($i=0;$i<$count;$i++) {
                $triangle=fread($file,50);
                foreach(unpack('g12',substr($triangle,0,48)) as $coordinate)
                    requireValue(is_finite($coordinate),'STL содержит неверные координаты.');
            }
            return;
        }
    }
    rewind($file);
    $start=meshLine($file,512)??'';
    requireValue(preg_match('/^solid(?:\s|$)/i',$start)===1,'Структура STL не распознана.');
    $faces=0;
    while (($line=meshLine($file,512))!==null) {
        if ($line==='') continue;
        if (preg_match('/^endsolid(?:\s|$)/i',$line)===1) {
            while (($trailing=meshLine($file,512))!==null) requireValue($trailing==='','Неожиданные данные после STL.');
            requireValue($faces>0,'В STL нет поверхности.');
            return;
        }
        stlVector($line,'facet normal');
        requireValue(strtolower(meshLine($file,512)??'')==='outer loop','Неверная грань STL.');
        for($i=0;$i<3;$i++) stlVector(meshLine($file,512)??'','vertex');
        requireValue(strtolower(meshLine($file,512)??'')==='endloop'
            &&strtolower(meshLine($file,512)??'')==='endfacet','Неверная грань STL.');
        $faces++;
    }
    throw new RequestError('Отсутствует конец файла STL.',422);
}

function stlVector(string $line,string $prefix): void {
    $pattern='/^'.str_replace(' ','\s+',preg_quote($prefix,'/')).'\s+(\S+)\s+(\S+)\s+(\S+)$/iD';
    requireValue(preg_match($pattern,$line,$parts)===1&&meshNumber($parts[1])&&meshNumber($parts[2])&&meshNumber($parts[3]),
        'STL содержит неверные координаты.');
}

const PLY_TYPES=[
    'char'=>[1,true], 'int8'=>[1,true], 'uchar'=>[1,false], 'uint8'=>[1,false],
    'short'=>[2,true], 'int16'=>[2,true], 'ushort'=>[2,false], 'uint16'=>[2,false],
    'int'=>[4,true], 'int32'=>[4,true], 'uint'=>[4,false], 'uint32'=>[4,false],
    'float'=>[4,null], 'float32'=>[4,null], 'double'=>[8,null], 'float64'=>[8,null],
];

function validatePly($file,int $size): void {
    requireValue(meshLine($file,512)==='ply','Структура PLY не распознана.');
    $format=meshLine($file,512);
    requireValue(in_array($format,['format ascii 1.0','format binary_little_endian 1.0','format binary_big_endian 1.0'],true),
        'Формат PLY не распознан.');
    $elements=[];
    $name=null;
    while (($header=meshLine($file,512))!==null&&$header!=='end_header') {
        requireValue(ftell($file)<=16384,'Заголовок PLY слишком длинный.');
        $parts=preg_split('/\s+/',$header);
        if ($header===''||in_array($parts[0],['comment','obj_info'],true)) continue;
        if ($parts[0]==='element') {
            requireValue(count($parts)===3&&preg_match('/^[A-Za-z_][A-Za-z_0-9]*$/D',$parts[1])
                &&ctype_digit($parts[2])&&(int)$parts[2]<=2000000&&!isset($elements[$parts[1]])&&count($elements)<20,'Неверный элемент PLY.');
            $name=$parts[1];
            $elements[$name]=[(int)$parts[2],[]];
            continue;
        }
        requireValue($parts[0]==='property'&&$name!==null&&count($elements[$name][1])<40,'Неверное свойство PLY.');
        if (count($parts)===3&&isset(PLY_TYPES[$parts[1]])) {
            $elements[$name][1][$parts[2]]=[null,$parts[1]];
        } elseif (count($parts)===5&&$parts[1]==='list'&&isset(PLY_TYPES[$parts[2]],PLY_TYPES[$parts[3]])
            &&PLY_TYPES[$parts[2]][1]!==null) {
            $elements[$name][1][$parts[4]]=[$parts[2],$parts[3]];
        } else throw new RequestError('Тип свойства PLY не поддерживается.',422);
    }
    requireValue($header==='end_header'&&($elements['vertex'][0]??0)>0&&($elements['face'][0]??0)>0
        &&isset($elements['vertex'][1]['x'],$elements['vertex'][1]['y'],$elements['vertex'][1]['z'])
        &&(isset($elements['face'][1]['vertex_indices'])||isset($elements['face'][1]['vertex_index'])),
        'В PLY отсутствуют вершины или грани.');
    $ascii=$format==='format ascii 1.0';
    $little=$format==='format binary_little_endian 1.0';
    foreach($elements as [$count,$properties]) {
        requireValue($properties!==[],'В PLY есть элемент без свойств.');
        if ($ascii) {
            for($i=0;$i<$count;$i++) validatePlyTextRow(meshLine($file)??'',$properties);
        } else {
            validatePlyBinaryRows($file,$size,$little,$count,$properties);
        }
    }
    if ($ascii) {
        while (($line=meshLine($file))!==null) requireValue($line==='','Неожиданные данные после PLY.');
    } else requireValue(ftell($file)===$size,'Неверная длина двоичного PLY.');
}

function validatePlyTextRow(string $row,array $properties): void {
    $values=preg_split('/\s+/',$row,-1,PREG_SPLIT_NO_EMPTY);
    $offset=0;
    foreach($properties as [$listType,$valueType]) {
        $count=1;
        if ($listType!==null) {
            $length=$values[$offset++]??'';
            requireValue(ctype_digit($length)&&(int)$length<=1024,'Неверная длина списка PLY.');
            $count=(int)$length;
        }
        for($j=0;$j<$count;$j++) {
            $value=$values[$offset++]??'';
            requireValue(meshNumber($value)&&(PLY_TYPES[$valueType][1]===null||preg_match('/^[+-]?\d+$/D',$value)),
                'Некорректное значение в PLY.');
        }
    }
    requireValue($offset===count($values),'Строка не соответствует заголовку PLY.');
}

function validatePlyBinaryRows($file,int $size,bool $little,int $count,array $properties): void {
    if (!array_filter(array_column($properties,0))) {
        $bytes=array_sum(array_map(static fn(array $property): int => PLY_TYPES[$property[1]][0],$properties));
        meshSkip($file,$size,$bytes*$count);
        return;
    }
    for($i=0;$i<$count;$i++) {
        foreach($properties as [$listType,$valueType]) {
            $amount=1;
            if ($listType!==null) {
                [$bytes,$signed]=PLY_TYPES[$listType];
                $raw=fread($file,$bytes);
                requireValue(strlen($raw)===$bytes,'Неполный двоичный блок PLY.');
                $format=match($bytes) {1=>'C',2=>$little?'v':'n',4=>$little?'V':'N'};
                $amount=unpack($format,$raw)[1];
                requireValue($amount<=1024&&(!$signed||$amount<(1<<($bytes*8-1))),'Неверная длина списка PLY.');
            }
            meshSkip($file,$size,PLY_TYPES[$valueType][0]*$amount);
        }
    }
}

function meshSkip($file,int $size,int $bytes): void {
    requireValue(ftell($file)+$bytes<=$size&&fseek($file,$bytes,SEEK_CUR)===0,'Неполный двоичный блок PLY.');
}

function validateObj($file): void {
    $vertices=0;
    $faces=0;
    while (($line=meshLine($file))!==null) {
        $line=trim(explode('#',$line,2)[0]);
        if ($line==='') continue;
        $parts=preg_split('/\s+/',$line);
        $command=array_shift($parts);
        if (in_array($command,['v','vt','vn','vp'],true)) {
            requireValue(count($parts)>0&&count($parts)<=7&&count(array_filter($parts,'meshNumber'))===count($parts)
                &&($command!=='v'||count($parts)>=3),'Неверные координаты OBJ.');
            if ($command==='v') $vertices++;
        } elseif ($command==='f') {
            requireValue(count($parts)>=3&&count($parts)<=1024,'Неверная грань OBJ.');
            foreach($parts as $point) requireValue(preg_match('~^-?[1-9][0-9]{0,8}(?:/(?:-?[1-9][0-9]{0,8})?(?:/-?[1-9][0-9]{0,8})?)?$~D',$point)===1,
                'Недопустимый индекс OBJ.');
            $faces++;
        } elseif (!in_array($command,['o','g','s','usemtl'],true)) {
            throw new RequestError('Поддерживается геометрия OBJ без внешних файлов материалов.',422);
        }
    }
    requireValue($vertices>=3&&$faces>0,'В OBJ нет поверхности.');
}

function validateMesh(string $path,string $format,int $size): void {
    $file=fopen($path,'rb');
    requireValue(is_resource($file),'Не удалось прочитать файл.',422);
    try {
        match($format) { 'stl'=>validateStl($file,$size),'ply'=>validatePly($file,$size),'obj'=>validateObj($file) };
    } finally { fclose($file); }
}
