<?php
declare(strict_types=1);

function documentPdf(array $document,?PDO $db=null): never {
    [$filename,$bytes]=issuedPdfBytes($db??db(),$document);
    sendDentalPdf($bytes,$filename);
}

// Keep the bytes of each issue, including the first edition after later edits.
// For pre-archive issues concurrent first downloads converge on the first insert.
function issuedPdfBytes(PDO $db,array $document,bool $preparedOnly=false): array {
    $scope=[$document['lab_id'],$document['id'],$document['revision']];
    $read=static fn()=>query($db,"SELECT filename,sha256,encode(contents,'base64') AS body
        FROM document_pdf_files WHERE lab_id=? AND document_id=? AND revision=?",$scope)->fetch();
    $file=$read();
    if (!$file) {
        if (is_string($document['snapshot'])) $document['snapshot']=json_decode($document['snapshot'],true,16,JSON_THROW_ON_ERROR);
        unset($document['archived']);
        [$html,$filename]=documentPdfSource($document);
        $bytes=$preparedOnly?takePreparedPdf($db,$document['lab_id'],$html,$filename):renderDentalPdf($html);
        requireValue(str_starts_with($bytes,'%PDF-'),'Не удалось подготовить документ.',500);
        query($db,"INSERT INTO document_pdf_files(lab_id,document_id,revision,filename,sha256,contents)
            VALUES (?,?,?,?,?,decode(?,'base64')) ON CONFLICT(lab_id,document_id,revision) DO NOTHING",
            [...$scope,$filename,hash('sha256',$bytes),base64_encode($bytes)]);
        $file=$read();
    }
    $bytes=$file?base64_decode($file['body'],true):false;
    requireValue(is_string($bytes)&&hash_equals($file['sha256'],hash('sha256',$bytes)),
        'Не удалось проверить сохранённый PDF. Обратитесь к владельцу лаборатории.',500);
    return [$file['filename'],$bytes];
}

function documentPdfSource(array $document): array {
    if ($document['kind']==='work_order') return workOrderPdfSource($document);
    $snapshot = $document['snapshot'];
    $kind = $document['kind'];
    $label = ['invoice'=>'Счёт','act'=>'Акт','detail'=>'Детализация'][$kind];
    $when = (new DateTimeImmutable($document['created_at']))->setTimezone(LabClock::zone());
    if (!empty($document['issued_on'])) $when=new DateTimeImmutable($document['issued_on'],LabClock::zone());
    $title = $label . ' № ' . $document['number'] . ' от ' . $when->format('d.m.Y');
    $escape = static fn(mixed $value): string => htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $money = static fn(int $amount): string => number_format($amount/100,2,',',' ') . ' руб.';
    $party = static function(array $party) use ($escape): string {
        $name = $party['legal_name'] ?: $party['name'];
        $lines = [$escape($name)];
        $fields = [
            'inn'=>'ИНН','kpp'=>'КПП','ogrn'=>'ОГРН / ОГРНИП','address'=>'Юридический адрес',
            'mailing_address'=>'Почтовый адрес','delivery_address'=>'Адрес доставки','bank_name'=>'Банк','bik'=>'БИК',
            'bank_account'=>'Р/с','correspondent_account'=>'К/с','phone'=>'Телефон','email'=>'Почта','bank_details'=>'',
        ];
        foreach ($fields as $field=>$label) {
            if (!empty($party[$field])) $lines[] = trim($label . ' ' . nl2br($escape($party[$field]),false));
        }
        return implode('<br>',$lines);
    };
    $row = static function(string $name,string $count,int $price,?int $total,string $unit='') use ($escape,$money): string {
        return '<tr><td>' . $escape($name) . '</td><td>' . $escape($count) . '</td><td class="amount">' .
            $money($price) . ($unit===''?'':' / '.$escape($unit)) . '</td><td class="amount">' .
            ($total===null?'Включено':$money($total)) . '</td></tr>';
    };
    $rows = '';
    $adjustments=['Скидка'=>0,'Надбавка'=>0];
    $doctors=$kind==='detail'?array_column($snapshot['orders']??[],'doctor','number'):[];
    $orderLabel=static fn(int|string $number): string =>
        'Заказ № '.$number.(!empty($doctors[$number])?' · '.$doctors[$number]:'');
    foreach ($snapshot['items'] as $item) {
        $name = $item['name'] . (!empty($item['sku'])?' · ' . $item['sku']:'');
        if (!empty($item['no_charge'])) $name.=' · Без оплаты';
        if (isset($item['order_number'])) $name=$orderLabel($item['order_number']) . ' · ' . $name;
        $change=(int)($item['price_adjustment']??0);
        if ($change) {
            $labelChange=$change<0?'Скидка':'Надбавка';
            $adjustments[$labelChange]+=$change;
            $name.=' · '.$labelChange.' '.str_replace('.',',',(string)(abs($item['applied_bp'])/100)).'% · '.$money(abs($change));
        }
        $rows .= $row($name,$item['quantity'] . ' ' . ($item['unit'] ?? 'шт.'),(int)$item['unit_price'],$item['quantity']*$item['unit_price']+$change);
    }
    foreach ($snapshot['operations'] as $work) {
        $name=isset($work['order_number'])?$orderLabel($work['order_number']) . ' · ' . $work['name']:$work['name'];
        $unit=$work['billing_unit']??'minute';
        $rows .= $row($name,operationQuantityLabel($work),(int)$work['rate'],$work['included']?null:operationAmount($work),
            $unit==='fixed'?'операцию':OPERATION_BILLING_UNITS[$unit]);
    }
    $details = isset($snapshot['period'])
        ? 'Период ' . $escape($snapshot['period']) . ' · Заказы № ' . $escape(implode(', ',array_column($snapshot['orders'],'number')))
        : 'Заказ № ' . $escape($snapshot['order_number']) . ' · ' . $escape($snapshot['title']);
    if ($kind==='invoice' && !empty($document['pay_due_on'])) {
        $details .= ' · Оплатить до ' . $escape((new DateTimeImmutable($document['pay_due_on']))->format('d.m.Y'));
    }
    if ($kind==='detail'&&!empty($snapshot['doctor'])) $details.='<br>Врач · '.$escape($snapshot['doctor']);
    if ($kind!=='act'&&!empty($snapshot['charge_label'])) $details.='<br>'.$escape($snapshot['charge_label']);
    if ((int)$document['revision']>1 || !empty($document['archived'])) $details.=' · Редакция ' . (int)$document['revision'];
    if (!empty($snapshot['conditions'])) $details.='<br><strong>Условия поставки</strong><br>' . nl2br($escape($snapshot['conditions']),false);
    $billing='';
    if (array_filter($adjustments)) {
        $base=array_sum(array_map(static fn($i)=>$i['quantity']*$i['unit_price'],$snapshot['items']));
        $billing.='<p class="amount">Позиции по тарифу · '.$money($base).'</p>';
        foreach ($adjustments as $caption=>$value) if ($value)
            $billing.='<p class="amount">'.$caption.' по позициям · '.$money(abs($value)).'</p>';
    }
    if (!empty($snapshot['prior_correction'])&&in_array($kind,['invoice','detail'],true))
        $billing.='<p class="amount">Ранее согласованная корректировка — '.$money((int)$snapshot['prior_correction']).'</p>';
    if (!empty($snapshot['billing']['discount'])) $billing.='<p class="amount">Скидка — ' . $money((int)$snapshot['billing']['discount']) . '</p>';
    if (!empty($snapshot['billing']['delivery'])) $billing.='<p class="amount">Доставка — ' . $money((int)$snapshot['billing']['delivery']) . '</p>';
    $total=(int)$document['total'];
    $summary='<p class="total">Итого '.$money($total).'</p>';
    if ($kind==='invoice'&&isset($snapshot['paid_before_issue'])) {
        $paid=(int)$snapshot['paid_before_issue'];
        $summary='<p class="amount">Сумма счёта '.$money($total).'</p><p class="amount">Оплачено до выпуска '.$money($paid).
            '</p><p class="total">К оплате на дату выпуска '.$money(max(0,$total-$paid)).'</p>';
    }
    $signature = static function(string $heading,array $party) use ($escape): string {
        $html='<p class="signature">' . $heading . ' _____________________';
        foreach (['signer_position','signer_name','signer_authority'] as $field) {
            if (!empty($party[$field])) $html .= '<br>' . $escape($party[$field]);
        }
        return $html . '</p>';
    };
    $signatures = $kind==='act' ? $signature('Исполнитель',$snapshot['seller']) . $signature('Заказчик',$snapshot['client']) : '';
    if ($kind==='act' && !empty($snapshot['handoff'])) {
        $signatures='<p>'.(($snapshot['handoff']['mode']??'self')==='delivery'?'Доставка':'Самовывоз').' · '.
            (new DateTimeImmutable($snapshot['handoff']['handed_on']))->format('d.m.Y').
            ' · Получатель '.$escape($snapshot['handoff']['recipient']).'</p>'.$signatures;
    }
    $html = '<!doctype html><html lang="ru"><meta charset="UTF-8"><title>' . $escape($title) . '</title><style>
        @page { margin: 40pt; }
        body { font: 10pt "DejaVu Sans", sans-serif; color: #17243b; word-wrap: break-word; }
        h1 { font-size: 19pt; margin: 0 0 8pt; }
        p { margin: 0 0 8pt; }
        .muted { color: #52617a; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        .parties { margin: 18pt 0; }
        td, th { text-align: left; vertical-align: top; padding: 7pt; }
        .lines td, .lines th { border-bottom: 1px solid #dce4f0; }
        th { background: #f2f5fa; color: #42516b; }
        .amount, .total { text-align: right; }
        .total { font-weight: bold; margin-top: 14pt; }
        .signature { margin-top: 24pt; }
        </style><body><h1>' . $escape($title) . '</h1><p class="muted">' . $details .
        '</p><table class="parties"><tr><td><strong>Исполнитель</strong><br>' . $party($snapshot['seller']) .
        '</td><td><strong>Заказчик</strong><br>' . $party($snapshot['client']) .
        '</td></tr></table><table class="lines"><thead><tr><th style="width:39%">Позиция</th><th style="width:16%">Количество</th>' .
        '<th class="amount" style="width:21%">Тариф</th><th class="amount" style="width:24%">Сумма</th></tr></thead><tbody>' .
        $rows . '</tbody></table>' . $billing . $summary . $signatures . '</body></html>';

    $revision=((int)$document['revision']>1 || !empty($document['archived']))?'-rev-' . (int)$document['revision']:'';
    return [$html,'dental-' . $kind . '-' . (int)$document['number'] . '-' . $when->format('Y-m-d') . $revision . '.pdf'];
}

function workOrderPdfSource(array $document): array {
    $snapshot=$document['snapshot'];
    $qr='';
    if (isset($snapshot['tag'])&&preg_match('/^DL-[A-F0-9]{12}$/D',$snapshot['tag'])) {
        require_once dirname(__DIR__).'/vendor/autoload.php';
        $options=new chillerlan\QRCode\QROptions(['outputType'=>'png','scale'=>6,'imageTransparent'=>false]);
        $src=(new chillerlan\QRCode\QRCode($options))->render($snapshot['tag']);
        $qr='<img src="'.$src.'" style="float:right;width:68pt;height:68pt" alt="QR">';
    }
    $arches='';
    foreach ($snapshot['arches']??[] as $arch) {
        $arches.='<tr>';
        foreach ($arch as $cell) {
            $style=$cell['selected']?'background:#182234;color:white;font-weight:bold;':'';
            $arches.='<td style="'.$style.'border:1px solid #ccd3de;text-align:center;padding:3pt">'.(int)$cell['tooth'].'</td>';
        }
        $arches.='</tr>';
    }
    if ($arches!=='') $arches='<h2>Схема FDI</h2><table>'.$arches.'</table>';
    $zone=LabClock::zone();
    $when=$document['issued_on']?new DateTimeImmutable($document['issued_on'],$zone):
        (new DateTimeImmutable($document['created_at']))->setTimezone($zone);
    $escape=static fn(mixed $value): string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $title='Заказ-наряд № '.$document['number'].' от '.$when->format('d.m.Y');
    $revision=((int)$document['revision']>1||!empty($document['archived']))?' · Редакция '.$document['revision']:'';
    $metadata=[
        'Лаборатория'=>$snapshot['seller']['legal_name']?:$snapshot['seller']['name'],
        'Клиника'=>$snapshot['client']['legal_name']?:$snapshot['client']['name'],
        'Филиал'=>$snapshot['branch'],'Врач'=>$snapshot['doctor'],
        (array_key_exists('clinic_reference',$snapshot)?'Код наряда':'Код случая')=>$snapshot['case_code'],
        'Номер работы в клинике'=>$snapshot['clinic_reference']??'',
        'Главный техник'=>$snapshot['lead_name']??'',
        'Срок'=>(new DateTimeImmutable($snapshot['due_on']))->format('d.m.Y'),
        'Источник'=>match($snapshot['source']) {'mixed'=>'Скан и слепок','none'=>'Без исходника','digital'=>'Цифровой',default=>'Физический'},
        'Приоритет'=>$snapshot['priority']==='urgent'?'Срочный':'Обычный',
    ];
    $details='';
    foreach($metadata as $label=>$value) {
        if ($value!=='') $details.='<tr><th>'.$escape($label).'</th><td>'.$escape($value).'</td></tr>';
    }
    $lines=static function(array $values) use ($escape): string {
        $cells=array_map(static fn($v)=>nl2br($escape($v),false),$values);
        return '<tr><td>'.implode('</td><td>',$cells).'</td></tr>';
    };
    $items='';
    foreach($snapshot['items'] as $item) {
        $name=$item['name'].($item['sku']?' · '.$item['sku']:'');
        if (!empty($item['input_kind'])) $name.=' · '.match($item['input_kind']) {
            'physical'=>'Слепок','none'=>'Без исходника · '.$item['no_input_reason'],'both'=>'Скан и слепок',default=>'Скан'};
        if (!empty($item['implant_system'])) $name.=' · Система импланта '.$item['implant_system'];
        if (!empty($item['work_content'])) $name.=' · Состав работы · '.$item['work_content'];
        if (!empty($item['technical_note'])) $name.=' · '.$item['technical_note'];
        $items.=$lines([$name,$item['teeth']?:'—',$item['material']?:'—',$item['shade']?:'—',$item['quantity'].' '.$item['unit']]);
    }
    $operations='';
    foreach($snapshot['operations'] as $task) {
        $name=$task['name'].(isset($task['item_name'])?' · '.$task['item_name'].($task['teeth']?' · '.$task['teeth']:''):'');
        if (!empty($task['assignee'])) $name.=' · '.$task['assignee'];
        $operations.=$lines([$name,isset($task['planned_minutes'])?$task['planned_minutes'].' мин.':'—',
            isset($task['actual_minutes'])?$task['actual_minutes'].' мин.':'—']);
    }
    $instructions=empty($snapshot['instructions'])?'':'<h2>Примечание</h2><p>'.nl2br($escape($snapshot['instructions']),false).'</p>';
    $html='<!doctype html><html lang="ru"><meta charset="UTF-8"><title>'.$escape($title).'</title><style>
        @page { margin: 40pt; }
        body { font: 10pt "DejaVu Sans", sans-serif; color: #17243b; word-wrap: break-word; }
        h1 { font-size: 19pt; margin: 0 0 6pt; }
        h2 { font-size: 12pt; margin: 16pt 0 6pt; }
        p { margin: 0 0 8pt; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        thead { display: table-header-group; }
        th, td { padding: 6pt; text-align: left; vertical-align: top; border-bottom: 1px solid #dce4f0; }
        th { background: #f2f5fa; color: #42516b; }
        .metadata th { width: 25%; }
        </style><body>'.$qr.'<h1>'.$escape($title).'</h1><p>'.$escape('Заказ № '.$snapshot['order_number'].' · '.$snapshot['title'].$revision).'</p>
        <table class="metadata" style="clear:both">'.$details.'</table>'.$instructions.$arches.'
        <h2>Конструкции</h2><table><thead><tr><th style="width:35%">Наименование</th><th style="width:12%">Зубы FDI</th>
        <th style="width:21%">Материал</th><th style="width:15%">Оттенок</th><th style="width:17%">Количество</th>
        </tr></thead><tbody>'.$items.'</tbody></table>';
    if (!empty($snapshot['fittings'])) {
        $html.='<h2>Примерки</h2><table><thead><tr><th style="width:23%">Дата и время</th><th style="width:40%">Изделия и этап</th>
            <th style="width:17%">Передача</th><th style="width:20%">Результат</th></tr></thead><tbody>';
        foreach ($snapshot['fittings'] as $fit) $html.=$lines([(new DateTimeImmutable($fit['day']))->format('d.m.Y').' '.$fit['slot'],
            $fit['contents'],$fit['handoff'],$fit['result']]);
        $html.='</tbody></table>';
    }
    if ($operations!=='') $html.='<h2>Операции</h2><table><thead><tr><th style="width:64%">Операция</th>
        <th style="width:18%">План</th><th style="width:18%">Факт</th></tr></thead><tbody>'.$operations.'</tbody></table>';
    $suffix=$revision!==''?'-rev-'.$document['revision']:'';
    return [$html.'</body></html>','dental-work-order-'.$document['number'].'-'.$when->format('Y-m-d').$suffix.'.pdf'];
}

function purchasePdf(array $batch,array $lines): never {
    $escape=static fn(mixed $value): string => htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $money=static fn(int $amount): string => number_format($amount/100,2,',',' ');
    $when=(new DateTimeImmutable($batch['created_at']))->setTimezone(LabClock::zone());
    $title='Закупочный лист № ' . (int)$batch['number'] . ' от ' . $when->format('d.m.Y');
    $rows='';
    $pending=false;
    foreach ($lines as $index=>$line) {
        $item=$line['item'];
        $unknown=!empty($item['price_pending']);
        $pending=$pending||$unknown;
        $values=[$index+1,$item['name'],$item['supplier_sku'],purchaseDescription($line),
            $unknown?'—':$money((int)$item['unit_price']),$unknown?'—':$money(purchaseCost((int)$line['quantity'],(int)$item['unit_price']))];
        $rows.='<tr><td>' . implode('</td><td>',array_map($escape,$values)) . '</td></tr>';
    }
    $parties='';
    foreach (['buyer'=>'Покупатель','supplier'=>'Поставщик'] as $side=>$label) {
        $party=$batch['parties'][$side]??null;
        if (!$party) continue;
        $parties.='<td><strong>' . $label . '</strong><br>' . $escape(($party['legal_name']??'')?:$party['name']);
        foreach (['inn'=>'ИНН','kpp'=>'КПП','address'=>'Юридический адрес','email'=>'Почта'] as $field=>$caption) {
            if (!empty($party[$field])) $parties.='<br>' . $caption . ' ' . $escape($party[$field]);
        }
        if ($side==='buyer'&&!empty($party['delivery_address'])) {
            $parties.='<br>Адрес доставки ' . $escape($party['delivery_address']);
        }
        $parties.='</td>';
    }
    $status=match($batch['status']) {
        'canceled'=>'<p><strong>Закупка отменена</strong></p>',
        'short_closed'=>'<p><strong>Закупка закрыта с недопоставкой</strong></p>',
        default=>'<p>Просим выставить счёт и сообщить срок поставки.</p>',
    };
    $html='<!doctype html><html lang="ru"><meta charset="UTF-8"><title>' . $escape($title) . '</title><style>
        @page { margin: 40pt; }
        body { font: 10pt "DejaVu Sans", sans-serif; color: #17243b; word-wrap: break-word; }
        h1 { font-size: 19pt; margin: 0 0 10pt; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        .parties { margin: 16pt 0; }
        .parties td { width: 50%; padding: 0 12pt 0 0; }
        th, td { padding: 7pt; text-align: left; vertical-align: top; }
        th { background: #f2f5fa; color: #42516b; }
        .lines td { border-bottom: 1px solid #dce4f0; }
        .lines th:nth-child(n+4), .lines td:nth-child(n+4), .total { text-align: right; }
        .total { font-weight: bold; margin-top: 14pt; }
        </style><body><h1>' . $escape($title) . '</h1>' . $status .
        '<table class="parties"><tbody><tr>' . $parties . '</tr></tbody></table>
        <table class="lines"><thead><tr><th style="width:5%">№</th><th style="width:29%">Материал</th><th style="width:20%">Артикул</th>
        <th style="width:15%">Кол-во</th><th style="width:16%">Цена, руб.</th><th style="width:15%">Сумма, руб.</th>
        </tr></thead><tbody>' . $rows . '</tbody></table><p class="total">' .
        ($pending?'Сумма уточняется по счёту':'Итого ' . $money((int)$batch['amount']) . ' руб.') . '</p></body></html>';
    streamDentalPdf($html,'dental-purchase-' . (int)$batch['number'] . '-' . $when->format('Y-m-d') . '.pdf');
}

function streamDentalPdf(string $html,string $filename): never {
    sendDentalPdf(renderDentalPdf($html),$filename);
}

function renderDentalPdf(string $html): string {
    require_once dirname(__DIR__) . '/vendor/autoload.php';
    $options = new Dompdf\Options([
        'defaultFont'=>'DejaVu Sans','isRemoteEnabled'=>false,'isPhpEnabled'=>false,
        'isJavascriptEnabled'=>false,'chroot'=>dirname(__DIR__) . '/vendor/dompdf/dompdf',
        'tempDir'=>__DIR__ . '/private/pdf','fontCache'=>__DIR__ . '/private/pdf',
    ]);
    $renderer = new Dompdf\Dompdf($options);
    $renderer->loadHtml($html,'UTF-8');
    $renderer->setPaper('A4');
    $renderer->render();
    return $renderer->output();
}

function sendDentalPdf(string $bytes,string $filename): never {
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo $bytes;
    exit;
}
