<?php
declare(strict_types=1);

function documentPdf(array $document): never {
    require dirname(__DIR__) . '/vendor/autoload.php';
    $snapshot = $document['snapshot'];
    $kind = $document['kind'];
    $label = ['invoice'=>'Счёт','act'=>'Акт','detail'=>'Детализация'][$kind];
    $when = (new DateTimeImmutable($document['created_at']))->setTimezone(new DateTimeZone('Asia/Yekaterinburg'));
    if (!empty($document['issued_on'])) $when=new DateTimeImmutable($document['issued_on'],new DateTimeZone('Asia/Yekaterinburg'));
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
    $doctors=$kind==='detail'?array_column($snapshot['orders']??[],'doctor','number'):[];
    $orderLabel=static fn(int|string $number): string =>
        'Заказ № '.$number.(!empty($doctors[$number])?' · '.$doctors[$number]:'');
    foreach ($snapshot['items'] as $item) {
        $name = $item['name'] . (!empty($item['sku'])?' · ' . $item['sku']:'');
        if (isset($item['order_number'])) $name=$orderLabel($item['order_number']) . ' · ' . $name;
        $rows .= $row($name,$item['quantity'] . ' ' . ($item['unit'] ?? 'шт.'),(int)$item['unit_price'],$item['quantity']*$item['unit_price']);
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
    if ((int)$document['revision']>1 || !empty($document['archived'])) $details.=' · Редакция ' . (int)$document['revision'];
    if (!empty($snapshot['conditions'])) $details.='<br><strong>Условия поставки</strong><br>' . nl2br($escape($snapshot['conditions']),false);
    $billing='';
    if (!empty($snapshot['billing']['discount'])) $billing.='<p class="amount">Скидка — ' . $money((int)$snapshot['billing']['discount']) . '</p>';
    if (!empty($snapshot['billing']['delivery'])) $billing.='<p class="amount">Доставка — ' . $money((int)$snapshot['billing']['delivery']) . '</p>';
    $signature = static function(string $heading,array $party) use ($escape): string {
        $html='<p class="signature">' . $heading . ' _____________________';
        foreach (['signer_position','signer_name','signer_authority'] as $field) {
            if (!empty($party[$field])) $html .= '<br>' . $escape($party[$field]);
        }
        return $html . '</p>';
    };
    $signatures = $kind==='act' ? $signature('Исполнитель',$snapshot['seller']) . $signature('Заказчик',$snapshot['client']) : '';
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
        $rows . '</tbody></table>' . $billing . '<p class="total">Итого ' . $money((int)$document['total']) . '</p>' . $signatures . '</body></html>';

    $options = new Dompdf\Options([
        'defaultFont'=>'DejaVu Sans','isRemoteEnabled'=>false,'isPhpEnabled'=>false,
        'isJavascriptEnabled'=>false,'chroot'=>dirname(__DIR__) . '/vendor/dompdf/dompdf',
        'tempDir'=>__DIR__ . '/private/pdf','fontCache'=>__DIR__ . '/private/pdf',
    ]);
    $renderer = new Dompdf\Dompdf($options);
    $renderer->loadHtml($html,'UTF-8');
    $renderer->setPaper('A4');
    $renderer->render();
    $revision=((int)$document['revision']>1 || !empty($document['archived']))?'-rev-' . (int)$document['revision']:'';
    $filename = 'dental-' . $kind . '-' . (int)$document['number'] . '-' . $when->format('Y-m-d') . $revision . '.pdf';
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo $renderer->output();
    exit;
}
