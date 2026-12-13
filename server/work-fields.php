<?php
declare(strict_types=1);

// The same rules apply to the clinic's incomplete request and to the final lab order.
// The construction is explicit in the journal and may be undecided in the portal.
function workFieldRules(array $item,string $kind): array {
    $shade=$item['shade_rule']??'auto';
    if ($shade==='auto') $shade=match($kind) {
        'single','bridge'=>'required','model'=>'hidden',default=>'optional'
    };
    return ['shade'=>$shade,'material'=>$item['material_rule']??'optional',
        'implant_system'=>!empty($item['implant_required'])?'required':(!empty($item['implant_hidden'])?'hidden':'optional')];
}

function workFieldValues(array $item,string $kind,array $input,bool $complete,int $position): array {
    $values=[];
    foreach (workFieldRules($item,$kind) as $key=>$rule) {
        [$name,$max]=match($key) {
            'shade'=>['Оттенок',40],'material'=>['Материал',80],'implant_system'=>['Система импланта',100]
        };
        $fixed=$key==='material'&&($item['material']??'')!=='';
        $value=text($input,$key,"$name · работа № $position",$max,$complete&&!$fixed&&$rule==='required');
        requireValue($rule!=='hidden'||$value==='',"Работа № $position. Поле «{$name}» отключено в каталоге. Проверьте шаблон.");
        $values[$key]=$fixed?$item['material']:$value;
    }
    return $values;
}
