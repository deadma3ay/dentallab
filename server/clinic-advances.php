<?php
declare(strict_types=1);

function clinicAdvanceScope(string $filter=''): string {
    return "FROM clinic_advances a
        LEFT JOIN LATERAL (
            SELECT COALESCE(sum(CASE WHEN m.kind='release' THEN -m.amount ELSE m.amount END),0) AS used
            FROM clinic_advance_moves m WHERE m.lab_id=a.lab_id AND m.clinic_id=a.clinic_id AND m.advance_id=a.id
        ) moves ON true
        WHERE a.lab_id=? AND a.clinic_id=? $filter";
}

function clinicAdvances(PDO $db,array $user,array $params): array {
    financeAccess($user);
    $scope=clinicScope($db,$user,$params['clinic']??null);
    $page=max(1,min(100000,(int)($params['page']??1)));
    $base=clinicAdvanceScope();
    $totals=query($db,"SELECT count(*) AS count,COALESCE(sum(a.amount-moves.used),0) AS available $base",$scope)->fetch();
    $offset=($page-1)*25;
    $rows=query($db,"SELECT a.id,a.amount,a.reference,a.created_at,a.amount-moves.used AS available
        $base ORDER BY a.created_at DESC,a.id LIMIT 25 OFFSET $offset",$scope)->fetchAll();
    return $totals+['rows'=>$rows];
}

function advanceMoves(PDO $db,array $user,array $params): array {
    financeAccess($user);
    $scope=clinicScope($db,$user,$params['clinic']??null);
    $id=id($params['id']??null);
    requireValue((bool)query($db,'SELECT 1 FROM clinic_advances WHERE lab_id=? AND clinic_id=? AND id=?',
        [...$scope,$id])->fetchColumn(),'Аванс не найден.',404);
    return query($db,'SELECT m.id,m.kind,m.amount,m.reference,m.reason,m.created_at,m.invoice_id,d.number AS invoice_number
        FROM clinic_advance_moves m LEFT JOIN documents d ON d.lab_id=m.lab_id AND d.id=m.invoice_id
        WHERE m.lab_id=? AND m.clinic_id=? AND m.advance_id=? ORDER BY m.id DESC',[...$scope,$id])->fetchAll();
}

function advanceOptions(PDO $db,array $user,array $params): array {
    financeAccess($user);
    $invoice=transferableInvoice($db,$user,id($params['id']??null));
    if ($invoice['balance']<=0) return [];
    $base=clinicAdvanceScope('AND a.amount>moves.used');
    return query($db,"SELECT a.id,a.reference,a.created_at,a.amount-moves.used AS available
        $base ORDER BY a.created_at,a.id",[$user['lab_id'],$invoice['clinic_id']])->fetchAll();
}

function invoiceAdvanceMoves(PDO $db,string $lab,string $invoice): array {
    return query($db,"SELECT m.id,m.kind,m.advance_id,a.reference,m.reason,m.created_at,
        CASE WHEN m.kind='allocate' THEN m.amount ELSE -m.amount END AS delta
        FROM clinic_advance_moves m JOIN clinic_advances a
        ON a.lab_id=m.lab_id AND a.clinic_id=m.clinic_id AND a.id=m.advance_id
        WHERE m.lab_id=? AND m.invoice_id=? ORDER BY m.id DESC",[$lab,$invoice])->fetchAll();
}

function receiveClinicAdvance(PDO $db,array $user,array $data): array {
    financeAccess($user);
    $scope=clinicScope($db,$user,$data['clinic']??null);
    $amount=money($data['amount']??null);
    requireValue($amount>0,'Укажите положительную сумму аванса.');
    $reference=text($data,'reference','Номер платежа',100,true);
    $prior=query($db,'SELECT id,amount FROM clinic_advances WHERE lab_id=? AND clinic_id=? AND reference=?',
        [...$scope,$reference])->fetch();
    if ($prior) {
        requireValue((int)$prior['amount']===$amount,'Аванс с этим номером уже зарегистрирован.',409);
        return ['id'=>$prior['id']];
    }
    requireValue(!query($db,'SELECT 1 FROM payments p
        LEFT JOIN documents d ON d.lab_id=p.lab_id AND d.id=p.document_id
        JOIN orders o ON o.lab_id=p.lab_id AND o.id=COALESCE(p.order_id,d.order_id)
        WHERE p.lab_id=? AND o.clinic_id=? AND p.reference=? LIMIT 1',[...$scope,$reference])->fetchColumn(),
        'Этот платёж уже учтён по счёту клиники.',409);
    $id=query($db,'INSERT INTO clinic_advances(lab_id,clinic_id,amount,reference,author_id) VALUES (?,?,?,?,?) RETURNING id',
        [...$scope,$amount,$reference,$user['id']])->fetchColumn();
    return ['id'=>$id];
}

function moveClinicAdvance(PDO $db,array $user,string $action,array $data): array {
    financeAccess($user);
    $kind=substr($action,8);
    $invoiceId=$kind==='refund'?null:id($data['invoice']??null);
    $invoice=$invoiceId===null?null:transferableInvoice($db,$user,$invoiceId);
    $scope=$invoice===null?clinicScope($db,$user,$data['clinic']??null):[$user['lab_id'],$invoice['clinic_id']];
    $id=id($data['advance']??null);
    $base=clinicAdvanceScope('AND a.id=?');
    $available=query($db,"SELECT a.amount-moves.used $base",[...$scope,$id])->fetchColumn();
    requireValue($available!==false,'Аванс клиники не найден.',404);
    $amount=money($data['amount']??null);
    requireValue($amount>0,'Укажите положительную сумму.');
    $reason=text($data,'reason','Основание',400,$kind!=='allocate');
    $reference=null;
    if ($kind==='refund') {
        $reference=text($data,'reference','Номер платежа возврата',100,true);
        $prior=query($db,"SELECT id,advance_id,amount,reason FROM clinic_advance_moves
            WHERE lab_id=? AND clinic_id=? AND reference=? AND kind='refund'",[...$scope,$reference])->fetch();
        if ($prior) {
            requireValue($prior['advance_id']===$id&&(int)$prior['amount']===$amount&&$prior['reason']===$reason,
                'Возврат с этим номером уже зарегистрирован.',409);
            return ['id'=>(string)$prior['id']];
        }
        requireValue(!query($db,'SELECT 1 FROM payment_refunds r
            JOIN documents d ON d.lab_id=r.lab_id AND d.id=r.document_id
            JOIN orders o ON o.lab_id=d.lab_id AND o.id=d.order_id
            WHERE r.lab_id=? AND o.clinic_id=? AND r.reference=? LIMIT 1',[...$scope,$reference])->fetchColumn(),
            'Этот возврат уже учтён по счёту клиники.',409);
    }
    if ($kind==='release') {
        $allocated=query($db,"SELECT COALESCE(sum(CASE WHEN kind='allocate' THEN amount ELSE -amount END),0)
            FROM clinic_advance_moves WHERE lab_id=? AND clinic_id=? AND advance_id=? AND invoice_id=?",
            [...$scope,$id,$invoiceId])->fetchColumn();
        requireValue($amount<=(int)$allocated,'Сумма превышает аванс, зачтённый по этому счёту.',409);
    } else {
        requireValue($amount<=(int)$available,'Сумма превышает доступный остаток аванса.',409);
        if ($invoice!==null) requireValue($amount<=(int)$invoice['balance'],'Сумма превышает остаток по счёту.',409);
    }
    $movement=query($db,'INSERT INTO clinic_advance_moves(lab_id,clinic_id,advance_id,invoice_id,kind,amount,reference,reason,author_id)
        VALUES (?,?,?,?,?,?,?,?,?) RETURNING id',[...$scope,$id,$invoiceId,$kind,$amount,$reference,$reason,$user['id']])->fetchColumn();
    if ($invoiceId!==null) notify($db,$scope[0],'advance_'.$kind,'advance-move:'.$movement,'document',$invoiceId,'clinic',$scope[1]);
    return ['id'=>(string)$movement];
}
