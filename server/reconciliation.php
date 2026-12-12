<?php
declare(strict_types=1);

function reconciliation(PDO $db,array $user,array $params,bool $full=false): array {
    financeAccess($user);
    $scope=clinicScope($db,$user,$params['clinic']??null);
    $from=optionalDate($params,'from','Начало периода');
    $to=optionalDate($params,'to','Конец периода');
    requireValue($from!==null&&$to!==null&&$from<=$to,'Укажите период сверки.');
    $today=(new DateTimeImmutable('today',new DateTimeZone('Asia/Yekaterinburg')))->format('Y-m-d');
    requireValue($to<=$today,'Конец периода не может быть позже сегодняшней даты.');

    $page=max(1,min(10000000,(int)($params['page']??1)));
    $size=isset($params['page'])?50:500;
    $slice=$full?'':' LIMIT '.$size.' OFFSET '.(($page-1)*$size);
    $result=query($db,"WITH scope AS (
        SELECT ?::uuid AS lab_id,?::uuid AS clinic_id
    ), invoices AS (
        SELECT d.id,d.lab_id,d.number,d.total,d.revision,d.created_at,d.revised_at,o.handover_mode
        FROM documents d JOIN orders o ON o.lab_id=d.lab_id AND o.id=d.order_id
        JOIN scope s ON s.lab_id=d.lab_id AND s.clinic_id=o.clinic_id
        WHERE d.kind='invoice'
    ), versions AS (
        SELECT i.id,i.number,r.revision,r.total,r.valid_from AS recorded_at
        FROM invoices i JOIN document_revisions r ON r.lab_id=i.lab_id AND r.document_id=i.id
        UNION ALL
        SELECT id,number,revision,total,COALESCE(revised_at,created_at) FROM invoices WHERE handover_mode IS NULL
    ), charges AS (
        SELECT id,number,revision,recorded_at,total-lag(total,1,0) OVER (PARTITION BY id ORDER BY revision) AS amount
        FROM versions
    ), entries AS (
        SELECT id AS invoice_id,number,recorded_at,revision::bigint AS sequence,
            CASE WHEN revision=1 THEN 'invoice' ELSE 'revision' END AS kind,
            CASE WHEN revision=1 THEN '' ELSE revision::text END AS reference,amount AS charged,
            0::bigint AS paid,0::bigint AS refunded,0::bigint AS transferred
        FROM charges WHERE revision=1 OR amount<>0
        UNION ALL
        SELECT NULL,o.number,h.handed_on::timestamp AT TIME ZONE 'Asia/Yekaterinburg',c.item_id,'handoff',
            concat_ws(' ',i.name,NULLIF(i.teeth,'')),c.amount,0,0,0
        FROM order_handoffs h JOIN orders o ON o.lab_id=h.lab_id AND o.id=h.order_id
        JOIN scope s ON s.lab_id=o.lab_id AND s.clinic_id=o.clinic_id
        JOIN order_charges c ON c.lab_id=h.lab_id AND c.order_id=h.order_id AND c.handoff_id=h.id
        JOIN order_items i ON i.id=c.item_id AND i.lab_id=c.lab_id AND i.order_id=c.order_id
        UNION ALL
        SELECT NULL,o.number,p.received_on::timestamp AT TIME ZONE 'Asia/Yekaterinburg',p.id,'order_payment',p.reference,0,p.amount,0,0
        FROM payments p JOIN orders o ON o.lab_id=p.lab_id AND o.id=p.order_id
        JOIN scope s ON s.lab_id=o.lab_id AND s.clinic_id=o.clinic_id
        WHERE p.document_id IS NULL
        UNION ALL
        SELECT i.id,i.number,COALESCE(p.received_on::timestamp AT TIME ZONE 'Asia/Yekaterinburg',p.created_at),p.id,'payment',p.reference,0,p.amount,0,0
        FROM invoices i JOIN payments p ON p.lab_id=i.lab_id AND p.document_id=i.id
        UNION ALL
        SELECT i.id,i.number,r.created_at,r.id,'refund',r.reference,0,0,r.amount,0
        FROM invoices i JOIN payment_refunds r ON r.lab_id=i.lab_id AND r.document_id=i.id
        UNION ALL
        SELECT i.id,i.number,c.created_at,c.number::bigint,'correction',c.number::text,c.delta,0,0,0
        FROM invoices i JOIN invoice_corrections c ON c.lab_id=i.lab_id AND c.invoice_id=i.id
        UNION ALL
        SELECT i.id,i.number,v.created_at,0,'invoice_cancel',v.reason,0,0,0,0
        FROM invoices i JOIN invoice_cancellations v ON v.lab_id=i.lab_id AND v.invoice_id=i.id
        UNION ALL
        SELECT i.id,i.number,t.created_at,t.id,CASE WHEN t.reversal_of IS NULL THEN 'transfer' ELSE 'transfer_reversal' END,
            target.number::text,0,0,0,t.amount
        FROM invoices i JOIN payment_transfers t ON t.lab_id=i.lab_id AND t.source_id=i.id
        JOIN documents target ON target.lab_id=t.lab_id AND target.id=t.target_id
        UNION ALL
        SELECT NULL,NULL,COALESCE(a.received_on::timestamp AT TIME ZONE 'Asia/Yekaterinburg',a.created_at),0,
            CASE WHEN a.received_on IS NULL THEN 'advance_receive' ELSE 'receipt' END,a.reference,0,a.amount,0,0
        FROM clinic_advances a JOIN scope s ON s.lab_id=a.lab_id AND s.clinic_id=a.clinic_id
        WHERE a.origin_invoice IS NULL
        UNION ALL
        SELECT NULL,NULL,v.created_at,0,'receipt_void',a.reference,0,-a.amount,0,0
        FROM clinic_receipt_voids v JOIN scope s USING(lab_id,clinic_id)
        JOIN clinic_advances a ON a.lab_id=v.lab_id AND a.clinic_id=v.clinic_id AND a.id=v.advance_id
        UNION ALL
        SELECT NULL,o.number,m.created_at,row_number() OVER (ORDER BY x.id,m.kind),m.kind,
            concat_ws(' · ',a.reference,concat_ws(' ',i.name,NULLIF(i.teeth,''))),0,0,0,x.amount
        FROM order_payment_allocations x JOIN scope s USING(lab_id,clinic_id)
        JOIN orders o ON o.lab_id=x.lab_id AND o.id=x.order_id
        JOIN order_items i ON i.lab_id=x.lab_id AND i.order_id=x.order_id AND i.id=x.item_id
        JOIN clinic_advances a ON a.lab_id=x.lab_id AND a.clinic_id=x.clinic_id AND a.id=x.advance_id
        LEFT JOIN order_allocation_reversals r ON r.lab_id=x.lab_id AND r.clinic_id=x.clinic_id AND r.allocation_id=x.id
        CROSS JOIN LATERAL (VALUES ('order_allocate',x.created_at),('order_reverse',r.created_at)) m(kind,created_at)
        WHERE m.created_at IS NOT NULL
        UNION ALL
        SELECT m.invoice_id,i.number,m.created_at,m.id,'advance_'||m.kind,COALESCE(m.reference,a.reference),0,0,
            CASE WHEN m.kind='refund' THEN m.amount ELSE 0 END,
            CASE WHEN m.kind<>'refund' THEN m.amount ELSE 0 END
        FROM clinic_advance_moves m JOIN scope s ON s.lab_id=m.lab_id AND s.clinic_id=m.clinic_id
        JOIN clinic_advances a ON a.lab_id=m.lab_id AND a.clinic_id=m.clinic_id AND a.id=m.advance_id
        LEFT JOIN invoices i ON i.id=m.invoice_id
    ), journal AS (
        SELECT *, (recorded_at AT TIME ZONE 'Asia/Yekaterinburg')::date AS day
        FROM entries WHERE recorded_at<((?::date+1)::timestamp AT TIME ZONE 'Asia/Yekaterinburg')
    ), totals AS (
        SELECT COALESCE(sum(charged-paid+refunded) FILTER (WHERE day<?::date),0) AS opening,
            COALESCE(sum(charged) FILTER (WHERE day>=?::date),0) AS charged,
            COALESCE(sum(paid) FILTER (WHERE day>=?::date),0) AS paid,
            COALESCE(sum(refunded) FILTER (WHERE day>=?::date),0) AS refunded,
            count(*) FILTER (WHERE day>=?::date) AS count
        FROM journal
    ), period AS (
        SELECT invoice_id,number,kind,reference,charged,paid,refunded,transferred,day,recorded_at,sequence FROM journal
        WHERE day>=?::date ORDER BY recorded_at,number,kind,sequence,reference $slice
    )
    SELECT opening,totals.charged,totals.paid,totals.refunded,opening+totals.charged-totals.paid+totals.refunded AS closing,count,
        COALESCE((SELECT jsonb_agg(to_jsonb(p)-'recorded_at' ORDER BY recorded_at,number,kind,sequence,reference) FROM period p),'[]') AS rows
    FROM totals",[$scope[0],$scope[1],$to,$from,$from,$from,$from,$from,$from])->fetch();
    $result['page']=$page;
    $result['page_size']=$size;
    $result['rows']=json_decode($result['rows'],true,16,JSON_THROW_ON_ERROR);
    $result['from']=$from;
    $result['to']=$to;
    $fields='name,legal_name,inn,kpp';
    $result['lab']=query($db,"SELECT $fields FROM labs WHERE id=?",[$scope[0]])->fetch();
    $result['clinic']=query($db,"SELECT $fields FROM clinics WHERE lab_id=? AND id=?",$scope)->fetch();
    return $result;
}

function reconciliationDescription(array $entry): string {
    $money=static fn(mixed $amount): string => number_format((int)$amount/100,2,',',' ');
    return match($entry['kind']) {
        'handoff'=>'Сдача наряда № '.$entry['number'].' · '.$entry['reference'],
        'order_payment'=>'Оплата '.$entry['reference'].' по наряду № '.$entry['number'],
        'payment'=>'Оплата '.$entry['reference'].' по счёту № '.$entry['number'],
        'refund'=>'Возврат '.$entry['reference'].' по счёту № '.$entry['number'],
        'revision'=>'Редакция '.$entry['reference'].' счёта № '.$entry['number'],
        'correction'=>'Корректировка № '.$entry['reference'].' по счёту № '.$entry['number'],
        'invoice_cancel'=>'Отмена счёта № '.$entry['number'].' · '.$entry['reference'],
        'transfer'=>'Перенос '.$money($entry['transferred']).' со счёта № '.$entry['number'].' на счёт № '.$entry['reference'],
        'transfer_reversal'=>'Сторно переноса '.$money($entry['transferred']).' со счёта № '.$entry['number'].' на счёт № '.$entry['reference'],
        'advance_receive'=>'Аванс '.$entry['reference'],
        'receipt'=>'Поступление '.$entry['reference'],
        'receipt_void'=>'Сторно поступления '.$entry['reference'],
        'order_allocate','order_reverse'=>($entry['kind']==='order_allocate'?'Зачёт ':'Сторно зачёта ').
            $money($entry['transferred']).' руб. по наряду № '.$entry['number'].' · '.$entry['reference'],
        'advance_allocate'=>'Зачёт аванса '.$entry['reference'].' ('.$money($entry['transferred']).' руб.) по счёту № '.$entry['number'],
        'advance_release'=>'Снятие зачёта аванса '.$entry['reference'].' ('.$money($entry['transferred']).' руб.) со счёта № '.$entry['number'],
        'advance_refund'=>'Возврат аванса '.$entry['reference'],
        default=>'Счёт № '.$entry['number'],
    };
}

function reconciliationCsv(array $report): never {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="dental-reconciliation-'.$report['from'].'-'.$report['to'].'.csv"');
    $file=fopen('php://output','wb');
    fwrite($file,"\xEF\xBB\xBF");
    $write=static fn(array $cells)=>fputcsv($file,$cells,';','"','',"\r\n");
    $money=static fn(int $amount): string => number_format($amount/100,2,',','');
    $write(['Дата','Операция','Начислено, ₽','Поступило, ₽','Возвращено, ₽','Перенос или зачёт, ₽','Сальдо, ₽']);
    $balance=(int)$report['opening'];
    $write([$report['from'],'Сальдо на начало','','','','',$money($balance)]);
    foreach ($report['rows'] as $entry) {
        $balance+=$entry['charged']-$entry['paid']+$entry['refunded'];
        // The description starts with a fixed label, never a user-controlled spreadsheet formula.
        $write([$entry['day'],reconciliationDescription($entry),$money($entry['charged']),$money($entry['paid']),
            $money($entry['refunded']),$money($entry['transferred']),$money($balance)]);
    }
    $write([$report['to'],'Итого за период',$money((int)$report['charged']),$money((int)$report['paid']),
        $money((int)$report['refunded']),'',$money((int)$report['closing'])]);
    fclose($file);
    exit;
}

function reconciliationPdf(array $report): never {
    $escape=static fn(mixed $value): string => htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $date=static fn(string $day): string => (new DateTimeImmutable($day))->format('d.m.Y');
    $money=static fn(mixed $amount): string => number_format((int)$amount/100,2,',',' ');
    $party=static function(array $party) use ($escape): string {
        return $escape($party['legal_name']?:$party['name']) .
            ($party['inn']!==''?'<br>ИНН '.$escape($party['inn']):'') .
            ($party['kpp']!==''?'<br>КПП '.$escape($party['kpp']):'');
    };
    $rows='';
    foreach ($report['rows'] as $entry) {
        $description=reconciliationDescription($entry);
        $rows.='<tr><td>'.$date($entry['day']).'</td><td>'.$escape($description).'</td><td>'.
            (in_array($entry['kind'],['invoice','revision','correction','handoff'],true)?$money($entry['charged']):'').'</td><td>'.
            ($entry['paid']?$money($entry['paid']):($entry['refunded']?$money(-$entry['refunded']):'')).'</td></tr>';
    }
    if ($rows==='') $rows='<tr><td colspan="4">За период операций не было.</td></tr>';
    $html='<!doctype html><html lang="ru"><meta charset="UTF-8"><title>Акт сверки</title><style>
        @page { margin: 40pt; }
        body { font: 10pt "DejaVu Sans", sans-serif; color: #17243b; word-wrap: break-word; }
        h1 { font-size: 19pt; margin: 0 0 8pt; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        .parties { margin: 16pt 0; }
        td, th { padding: 6pt; text-align: left; vertical-align: top; }
        th { background: #f2f5fa; color: #42516b; }
        .entries td { border-bottom: 1px solid #dce4f0; }
        .entries td:nth-child(n+3), .entries th:nth-child(n+3) { text-align: right; }
        .summary { page-break-inside: avoid; margin: 12pt 0 20pt; }
        </style><body><h1>Акт сверки расчётов</h1><p>Период с '.$date($report['from']).' по '.$date($report['to']).
        '</p><table class="parties"><tr><td><strong>Лаборатория</strong><br>'.$party($report['lab']).
        '</td><td><strong>Клиника</strong><br>'.$party($report['clinic']).'</td></tr></table>'.
        '<p>Сальдо на начало периода <strong>'.$money($report['opening']).' руб.</strong></p>'.
        '<table class="entries"><thead><tr><th style="width:16%">Дата</th><th style="width:44%">Операция</th>'.
        '<th style="width:20%">Начислено, руб.</th><th style="width:20%">Оплаты и возвраты, руб.</th></tr></thead><tbody>'.
        $rows.'</tbody></table><div class="summary"><p>Начислено '.$money($report['charged']).' руб. · Оплачено '.$money($report['paid']).
        ' руб. · Возвращено '.$money($report['refunded']).' руб.</p><p><strong>Сальдо на конец периода '.$money($report['closing']).' руб.</strong></p>'.
        '<table><tr><td>От лаборатории __________________</td><td>От клиники __________________</td></tr></table></div></body></html>';
    streamDentalPdf($html,'dental-reconciliation-'.$report['from'].'-'.$report['to'].'.pdf');
}
