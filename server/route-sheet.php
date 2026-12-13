<?php
declare(strict_types=1);

function routeSheetData(PDO $db,array $user,array $params): array {
    $driver=$user['role']==='courier';
    if ($driver) requireValue(!isset($params['version'])&&(!isset($params['courier'])||$params['courier']===$user['id']),
        'Курьеру доступен только его текущий маршрут.',403);
    $plan=courierRoute($db,$user,$params);
    if (isset($params['version'])) {
        $revision=countValue($params['version'],2147483647);
        $stored=query($db,'SELECT revision,created_at,courier_name,points FROM courier_route_versions
            WHERE lab_id=? AND courier_id=? AND visit_date=? AND revision=?',
            [$user['lab_id'],$plan['courier']['id'],$plan['date'],$revision])->fetch();
        requireValue((bool)$stored,'Версия маршрута не найдена.',404);
        $points=json_decode($stored['points'],true,16,JSON_THROW_ON_ERROR);
        $name=$stored['courier_name']?:$plan['courier']['name'];
        $version=$stored;
    } else {
        $points=array_values(array_filter($plan['points'],static fn(array $point): bool=>$point['route_position']!==null));
        // A live printout may be used for navigation without a data connection.
        // Keep the rest of the day printable, but omit superseded directions.
        foreach ($points as &$point) {
            if (empty($point['branch_check'])) continue;
            $point['address']='Выезд приостановлен. Сверьте филиал с лабораторией.';
            $point['comment']=$point['contact']='';
            $point['eta_seconds']=null;
        }
        unset($point);
        $name=$plan['courier']['name'];
        $version=$plan['published'];
    }
    requireValue((bool)$version&&$points!==[],'На эту дату нет опубликованных точек.',404);
    $load=query($db,'SELECT load_plan FROM courier_route_versions
        WHERE lab_id=? AND courier_id=? AND visit_date=? AND revision=?',
        [$user['lab_id'],$plan['courier']['id'],$plan['date'],$version['revision']])->fetchColumn();
    return ['courier'=>$name,'date'=>$plan['date'],'version'=>$version,'archive'=>isset($params['version']),
        'points'=>$points,'load'=>$load?json_decode($load,true,16,JSON_THROW_ON_ERROR):null];
}

function courierRoutePdf(PDO $db,array $user,array $params): never {
    $db->beginTransaction();
    try {
        $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
        $sheet=routeSheetData($db,$user,$params);
        $db->commit();
    } catch (Throwable $failure) {
        $db->rollBack();
        throw $failure;
    }
    $zone=new DateTimeZone('Asia/Yekaterinburg');
    $local=static function(?string $value,string $format='d.m H:i') use ($zone): string {
        return $value?(new DateTimeImmutable($value,$zone))->setTimezone($zone)->format($format):'';
    };
    $escape=static fn(mixed $value): string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $kinds=['pickup'=>'Забор','delivery'=>'Доставка','return'=>'Возврат'];
    $states=['new'=>'Новая','scheduled'=>'Запланирован','on_way'=>'В пути','picked_up'=>'Забрано, ожидает приёмки',
        'completed'=>'Выполнен','failed'=>'Проблема на точке','canceled'=>'Отменён'];
    $title='Маршрутный лист от '.$local($sheet['date'],'d.m.Y');
    $rows='';
    $load=$sheet['load'];
    $summary='';
    $loads=[];
    if ($load&&$load['capacity']!==null) {
        $summary='<p>'.$escape('Загрузка при публикации, мест · на выезде '.$load['start'].
            ' · максимум '.$load['peak'].' из '.$load['capacity'].' · на возврате '.$load['finish']).'</p>';
        $loads=array_column($load['stops'],null,'id');
    }
    $stops=[];
    $sizes=array_count_values(array_filter(array_column($sheet['points'],'route_stop_id')));
    foreach($sheet['points'] as $point) {
        $stop=$point['route_stop_id']??$point['id'];
        $first=!isset($stops[$stop]);
        $stops[$stop]??=count($stops)+1;
        $status=$point['status']==='on_way'&&!empty($point['arrived_at'])?'На месте':($states[$point['status']]??'—');
        $fact='<strong>'.$escape($status).'</strong>';
        if ($first&&isset($loads[$point['id']])) {
            $after=$loads[$point['id']];
            if ($after['in']&&$after['out']) $fact.='<br>Сначала передать, затем забрать';
            $fact.='<br>'.$escape('По плану после визита · '.$after['after'].' из '.$load['capacity']);
        }
        $labels=['departed_at'=>'Выехал','arrived_at'=>'Прибыл','handed_at'=>$point['kind']==='pickup'?'Забрал':'Передал'];
        foreach($labels as $key=>$label) {
            if (!empty($point[$key])) $fact.='<br>'.$escape($label.' '.$local($point[$key]));
        }
        $window=substr($point['window_from'],0,5).'–'.substr($point['window_to'],0,5);
        $eta=$point['eta_seconds']??null;
        if ($first&&$eta!==null) $fact.='<br>'.$escape(sprintf('Ожидаемое прибытие %02d:%02d',intdiv($eta,3600),intdiv($eta,60)%60));
        $hint=empty($point['comment'])?'':'<br><span class="muted">'.nl2br($escape($point['comment']),false).'</span>';
        $order=empty($point['order_number'])?'':'<br>Заказ № '.$escape($point['order_number']);
        $combined=$first&&($sizes[$stop]??0)>1
            ?'<strong>Совмещённый визит</strong><br>'.$escape(substr($point['route_stop_from'],0,5).'–'.substr($point['route_stop_to'],0,5)).'<br>':'';
        $shipments='';
        foreach($point['shipments']??[] as $shipment)
            $shipments.='<br>'.$escape('Место '.$shipment['number'].' · '.strtoupper(substr($shipment['id'],0,8)).' · '.$shipment['contents']);
        $rows.='<tr><td>'.$stops[$stop].'</td>
            <td><strong>'.$escape($kinds[$point['kind']]??'Визит').'</strong><br>'.$escape($window).$order.'</td>
            <td>'.$combined.'<strong>'.$escape($point['clinic']).'</strong><br>'.$escape($point['address']).'<br>'.
            $escape($point['contact']).$hint.$shipments.'</td><td>'.$fact.'</td></tr>';
    }
    $published='Версия '.$sheet['version']['revision'].' · опубликована '.$local($sheet['version']['created_at'],'d.m.Y H:i');
    $facts=$sheet['archive']?'Архив. Сведения на момент публикации':'Отметки на '.$local('now','d.m.Y H:i');
    $html='<!doctype html><html lang="ru"><meta charset="UTF-8"><title>'.$escape($title).'</title><style>
        @page { margin: 40pt; }
        body { font: 10pt "DejaVu Sans", sans-serif; color: #17243b; word-wrap: break-word; }
        h1 { font-size: 19pt; margin: 0 0 8pt; }
        p { margin: 0 0 7pt; }
        .muted { color: #52617a; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; margin-top: 16pt; }
        thead { display: table-header-group; }
        td, th { text-align: left; vertical-align: top; padding: 6pt; border-bottom: 1px solid #dce4f0; }
        th { background: #f2f5fa; color: #42516b; }
        </style><body><h1>'.$escape($title).'</h1><p><strong>Курьер:</strong> '.$escape($sheet['courier']).'</p>
        <p class="muted">'.$escape($published).' · '.$escape($facts).'</p>'.$summary.'
        <table><thead><tr><th style="width:7%">№</th><th style="width:22%">Визит и окно</th>
        <th style="width:45%">Точка и контакт</th><th style="width:26%">Факт</th>
        </tr></thead><tbody>'.$rows.'</tbody></table></body></html>';
    $file='dental-route-'.$sheet['date'].'-v-'.$sheet['version']['revision'].($sheet['archive']?'-archive':'').'.pdf';
    streamDentalPdf($html,$file);
}
