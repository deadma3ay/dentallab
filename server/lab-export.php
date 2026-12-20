<?php
declare(strict_types=1);

const LAB_EXPORT_TABLES = [
    'clinics','clinic_branches','clinic_doctors','clinic_catalog_prices','clinic_price_history','catalog_items',
    'catalog_tooth_pairs','lab_zone_changes',
    'piecework_codes','piecework_grade_rates','piecework_rates','piecework_sheets','piecework_decisions','piecework_credits',
    'orders','order_items','order_constructions','quality_model_sets','order_events','order_clarifications','order_pause_events','order_price_events','operations',
    'order_wait_rules','order_waits','order_lead_history',
    'packing_lists','packing_places',
    'doctor_rates','clinic_accrual_rules','clinic_intake_rules','portal_intake_decisions','journal_receipt_access','journal_discount_access','accountant_access','order_handoffs','ready_handoff_items','free_handoff_items','order_charges',
    'order_fittings','fitting_items','fitting_events',
    'operation_timers','operation_time_corrections','production_tasks','production_task_supplies','manufacturing_outputs','manufacturing_blanks','manufacturing_runs','contract_jobs','production_quality_events','production_task_pauses','production_task_help','production_material_changes','production_reserve_requests','order_cost_entries',
    'documents','document_revisions','billing_preparations','period_invoice_orders','invoice_corrections','invoice_cancellations','document_withdrawals','payments','payment_transfers','payment_refunds',
    'monthly_document_sets','monthly_document_files',
    'clinic_advances','clinic_advance_moves','order_payment_allocations','order_allocation_reversals','clinic_receipt_voids',
    'finance_period_events','charge_followups',
    'pilot_observations','trial_import_batches','trial_archive_orders','trial_work_transfers','trial_stock_imports','stock_opening_materials',
    'clinic_openings','clinic_opening_lines','clinic_opening_allocations',
    'lab_subscriptions','subscription_events',
    'materials','stock_movements','stock_movement_lots','stock_reservations','stock_lots','stock_lot_audits','stock_lot_reviews','production_usage_corrections',
    'suppliers','supplier_materials','purchase_orders','purchase_batches','purchase_arrival_history','purchase_receipts','purchase_waybills','purchase_short_settlements',
    'purchase_return_settlements','production_reserve_rules',
    'logistics_requests','logistics_events','logistics_shipments','logistics_shipment_events','shipment_incidents','delivery_items',
    'sample_assignments','sample_items','sample_reviews',
    'courier_route_versions','courier_marks','lab_routing_inputs','courier_shift_inputs','warranty_claims','warranty_handoff_items',
    'messages','order_lab_notes','clinic_messages','scan_message_keys','cad_series','cad_item_sources',
];
const LAB_EXPORT_ATTACHMENTS = [
    'document_pdf_files'=>['id','contents','pdf',true],
    'trial_document_files'=>['id','contents','pdf',true],
    'supplier_invoice_files'=>['batch_id','contents','pdf',true],
    'purchase_invoice_inbox'=>['id','contents','pdf',true],
    'warranty_photos'=>['id','jpeg_base64','jpg',false],
    'chat_photos'=>['id','jpeg_base64','jpg',false],
];

function labExportRows(PDO $db,string $sql,string $lab,int $chunk=32): Generator {
    query($db,'DECLARE dental_export NO SCROLL CURSOR FOR '.$sql,[$lab]);
    while (true) {
        $rows=$db->query('FETCH FORWARD '.$chunk.' FROM dental_export')->fetchAll();
        if ($rows===[]) break;
        yield from $rows;
    }
    $db->exec('CLOSE dental_export');
}

function putLabExportRows(ZipArchive $zip,string $directory,string $name,iterable $rows): int {
    $path=$directory.'/'.$name.'.jsonl';
    $file=fopen($path,'xb');
    if (!$file) throw new RuntimeException('Cannot open export table.');
    $count=0;
    try {
        foreach($rows as $record) {
            $line=$record['entry']."\n";
            if (fwrite($file,$line)!==strlen($line)) throw new RuntimeException('Cannot write export table.');
            $count++;
        }
    } finally { fclose($file); }
    if (!$zip->addFile($path,'data/'.$name.'.jsonl')) throw new RuntimeException('Cannot add export table.');
    return $count;
}

function labExportAttachments(PDO $db,ZipArchive $zip,string $directory,string $lab,string $table,array $spec): Generator {
    [$key,$binary,$extension,$encode]=$spec;
    $payload=$encode?"encode(t.$binary,'base64')":"t.$binary";
    $sql="SELECT t.$key AS file_id,(to_jsonb(t)-'$binary') AS metadata,$payload AS payload FROM $table t WHERE t.lab_id=?";
    foreach(labExportRows($db,$sql,$lab,1) as $row) {
        $name=id($row['file_id']).'.'.$extension;
        $target='files/'.$table.'/'.$name;
        $path=$directory.'/'.$table.'-'.$name;
        $content=base64_decode($row['payload'],true);
        if ($content===false||file_put_contents($path,$content)!==strlen($content)||!$zip->addFile($path,$target))
            throw new RuntimeException('Cannot add export attachment.');
        $entry=json_decode($row['metadata'],true,16,JSON_THROW_ON_ERROR);
        if ($table==='trial_document_files'&&!hash_equals($entry['sha256'],hash('sha256',$content)))
            throw new RuntimeException('Archive PDF checksum mismatch.');
        $entry['export_path']=$target;
        yield ['entry'=>json_encode($entry,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)];
    }
}

function labExportCad(PDO $db,ZipArchive $zip,string $lab): Generator {
    $storage=realpath(__DIR__.'/private');
    if ($storage===false) throw new RuntimeException('Dental file storage is unavailable.');
    $sql="SELECT to_jsonb(v) AS metadata,s.format FROM cad_versions v
        JOIN cad_series s ON s.lab_id=v.lab_id AND s.id=v.series_id WHERE v.lab_id=?";
    foreach(labExportRows($db,$sql,$lab) as $row) {
        $entry=json_decode($row['metadata'],true,16,JSON_THROW_ON_ERROR);
        $relative=backupCadEntry($entry);
        verifyBackupFile($storage,$relative,$entry);
        $entry['export_path']='files/cad_versions/'.$entry['id'].'.'.$row['format'];
        if (!$zip->addFile($storage.'/'.$relative,$entry['export_path'])) throw new RuntimeException('Cannot add CAD original.');
        yield ['entry'=>json_encode($entry,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)];
    }
}

function createLabExport(PDO $db,string $directory,string $archive,string $lab): array {
    $zip=new ZipArchive();
    if ($zip->open($archive,ZipArchive::CREATE|ZipArchive::EXCL)!==true) throw new RuntimeException('Cannot create export.');
    $db->beginTransaction();
    try {
        $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
        $generated=query($db,'SELECT transaction_timestamp()')->fetchColumn();
        $counts=[];
        $counts['lab']=putLabExportRows($zip,$directory,'lab',labExportRows($db,
            'SELECT row_to_json(l) AS entry FROM labs l WHERE l.id=?',$lab));
        $counts['actors']=putLabExportRows($zip,$directory,'actors',labExportRows($db,
            "SELECT jsonb_build_object('id',id,'name',name,'role',role,'clinic_id',clinic_id) AS entry FROM users WHERE lab_id=?",$lab));
        // A temporary download URL can act as a credential. Never export it.
        $counts['scan_messages']=putLabExportRows($zip,$directory,'scan_messages',labExportRows($db,
            "SELECT to_jsonb(t)-'source_url' AS entry FROM scan_messages t WHERE t.lab_id=?",$lab));
        foreach(LAB_EXPORT_TABLES as $table)
            $counts[$table]=putLabExportRows($zip,$directory,$table,labExportRows($db,
                "SELECT row_to_json(t) AS entry FROM $table t WHERE t.lab_id=?",$lab));
        foreach(LAB_EXPORT_ATTACHMENTS as $table=>$spec)
            $counts[$table]=putLabExportRows($zip,$directory,$table,labExportAttachments($db,$zip,$directory,$lab,$table,$spec));
        $counts['cad_versions']=putLabExportRows($zip,$directory,'cad_versions',labExportCad($db,$zip,$lab));
        $db->commit();
    } catch (Throwable $failure) {
        $db->rollBack();
        throw $failure;
    }
    $manifest=['version'=>1,'lab_id'=>$lab,'created_at'=>$generated,'format'=>'JSON Lines UTF-8','tables'=>$counts];
    $instructions="Архив данных Dental\n\n"
        ."data — записи кабинета в формате JSON Lines, один объект на строку.\n"
        ."files — исходные вложения. Путь указан в поле export_path соответствующей записи.\n"
        ."Идентификаторы связывают заказы, позиции, документы, движения и оплаты.\n"
        ."Денежные суммы хранятся в копейках, складские количества — в тысячных долях единицы.\n"
        ."Снимки и редакции выпущенных документов находятся в documents и document_revisions.\n"
        ."Готовые печатные PDF скачиваются из журнала документов Dental.\n"
        ."trial_import_batches, trial_archive_orders и trial_document_files — отдельные пробные копии, включая откаты. Не прибавляйте их к рабочему сальдо.\n"
        ."Архив содержит данные лаборатории и её контрагентов. Храните его в закрытом месте.\n";
    if (!$zip->addFromString('README.txt',$instructions)
        || !$zip->addFromString('manifest.json',json_encode($manifest,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR))
        || !$zip->close()) throw new RuntimeException('Cannot finish export.');
    return $manifest;
}

function downloadLabExport(PDO $db,array $user): never {
    owner($user);
    $lab=id($user['lab_id']);
    $base=__DIR__.'/private/exports';
    umask(0077);
    if (!is_dir($base)&&!mkdir($base,0700)&&!is_dir($base)) throw new RuntimeException('Cannot create export folder.');
    $lock=fopen($base.'/'. $lab .'.lock','c');
    if (!$lock) throw new RuntimeException('Cannot open export lock.');
    requireValue(flock($lock,LOCK_EX|LOCK_NB),'Выгрузка уже формируется. Повторите после её завершения.',409);
    $directory=$base.'/'.bin2hex(random_bytes(16));
    if (!mkdir($directory,0700)) throw new RuntimeException('Cannot stage export.');
    $cleanup=static function() use ($directory): void {
        if (!is_dir($directory)) return;
        foreach(new FilesystemIterator($directory) as $path) unlink($path->getPathname());
        rmdir($directory);
    };
    register_shutdown_function($cleanup);
    $archive=$directory.'/export.zip';
    try {
        $manifest=createLabExport($db,$directory,$archive,$lab);
        $size=filesize($archive);
        if ($size===false||$size===0) throw new RuntimeException('Export archive is empty.');
        query($db,'INSERT INTO lab_export_audit(lab_id,author_id,bytes,summary) VALUES (?,?,?,?)',
            [$lab,$user['id'],$size,json_encode($manifest,JSON_THROW_ON_ERROR)]);
        $day=(new DateTimeImmutable('now',LabClock::zone()))->format('Y-m-d');
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="dental-export-'.$day.'.zip"');
        header('Content-Length: '.$size);
        readfile($archive);
    } finally {
        $cleanup();
        fclose($lock);
    }
    exit;
}
