<?php
declare(strict_types=1);
$startedAt=hrtime(true);
ini_set('display_errors','0');
require __DIR__ . '/core.php';
require __DIR__ . '/clinic-memberships.php';
require __DIR__ . '/workspace.php';
require __DIR__ . '/journal.php';
require __DIR__ . '/doctors.php';
require __DIR__ . '/transport.php';
require __DIR__ . '/receipt-allocation.php';
require __DIR__ . '/staff.php';
require __DIR__ . '/support.php';
require __DIR__ . '/support-operations.php';
// Both registers and the team overview share the normal identity and role checks.
// Load manufacturing, files and document writers only for other endpoints,
// including full journal cards (which can include reviews, lots and receipts).
$initialRead=($_SERVER['REQUEST_METHOD']??'')==='GET'&&(
    in_array($_GET['action']??'session',['session','orders','journal-question-state'],true)
    ||(($_GET['action']??null)==='journal'&&!isset($_GET['id']))
);
if ($initialRead&&($_GET['action']??null)==='orders'&&isset($_GET['workload']))
    require_once __DIR__.'/production-pause.php';
if (!$initialRead) {
    require __DIR__ . '/backup.php';
    require_once __DIR__ . '/quality-models.php';
    require __DIR__ . '/lab-export.php';
    require __DIR__ . '/photos.php';
    require __DIR__ . '/operation-billing.php';
    require __DIR__ . '/operation-corrections.php';
    require_once __DIR__.'/fittings.php';
    require __DIR__ . '/journal-draft.php';
    require __DIR__ . '/samples.php';
    require __DIR__ . '/logistics.php';
    require __DIR__ . '/pickup-bot.php';
    require __DIR__ . '/pickup-bot-transport.php';
    require __DIR__ . '/logistics-shipments.php';
    require __DIR__ . '/position-delivery.php';
    require __DIR__ . '/stock.php';
    require __DIR__ . '/stock-lots.php';
    require __DIR__ . '/stock-audit.php';
    require __DIR__ . '/catalog.php';
    require __DIR__ . '/parties.php';
    require __DIR__ . '/document-edit.php';
    require __DIR__ . '/work-order.php';
    require __DIR__ . '/procurement.php';
    require __DIR__ . '/inbound-purchase.php';
    require __DIR__ . '/production.php';
    require __DIR__ . '/production-reserve.php';
    require __DIR__ . '/production-pause.php';
    require __DIR__ . '/order-costs.php';
    require __DIR__ . '/profitability.php';
    require __DIR__ . '/billing.php';
    require __DIR__ . '/branches.php';
    require __DIR__ . '/clinic-chat.php';
    require __DIR__ . '/pricing.php';
    require __DIR__ . '/warranty.php';
    require __DIR__ . '/courier.php';
    require __DIR__ . '/courier-stops.php';
    require __DIR__ . '/route-inputs.php';
    require __DIR__ . '/route-calculations.php';
    require __DIR__ . '/route-sheet.php';
    require __DIR__ . '/mesh.php';
    require __DIR__ . '/cad.php';
    require __DIR__ . '/notifications.php';
    require __DIR__ . '/statement.php';
    require_once __DIR__.'/trial-import.php';
    require __DIR__ . '/reconciliation.php';
    require __DIR__ . '/invoice-corrections.php';
    require __DIR__ . '/payment-transfers.php';
    require __DIR__ . '/clinic-advances.php';
    require __DIR__ . '/invoice-cancellation.php';
}
dentalHttps();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header('Strict-Transport-Security: max-age=86400');

try {
    $method = $_SERVER['REQUEST_METHOD'];
    requireValue(in_array($method,['GET','POST'],true),'Метод не поддерживается.',405);
    $action = $_GET['action'] ?? 'session';
    requireValue(is_string($action),'Неверное действие.',400);
    $scanUpload=in_array($action,['cad-upload','journal-scan-upload','office-draft-upload','clinic-scan-upload','quality-model-upload'],true);
    if ($method==='POST'&&$scanUpload) {
        requireValue(str_starts_with($_SERVER['CONTENT_TYPE']??'','multipart/form-data;'),'Ожидается загрузка файла.',415);
        requireValue((int)($_SERVER['CONTENT_LENGTH']??0)<=CAD_MAX_BYTES+65536,'Максимальный размер файла — 100 МБ.',413);
    } elseif ($method === 'POST') {
        requireValue(str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json'),'Ожидается JSON.',415);
        $limit=match($action) {
            'trial-columns','trial-preview','trial-confirm','trial-stock-preview','trial-stock-save'=>1500000,
            'message','clinic-chat-send','support-create','support-reply'=>3020000,
            'warranty-photo-add'=>1010000,
            'supplier-invoice','supplier-invoice-attachment','trial-attach'=>SUPPLIER_INVOICE_REQUEST_BYTES,
            default=>65536,
        };
        $raw = file_get_contents('php://input',false,null,0,$limit+1);
        requireValue(strlen($raw)<=$limit,'Запрос слишком большой.',413);
        try {
            $data = json_decode($raw,true,24,JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RequestError('Неверный JSON.',400);
        }
        requireValue(is_array($data),'Неверный запрос.',400);
    }
    $db = db();
    if ($action==='pickup-bot-webhook') {
        echo json_encode(pickupBotWebhook($db,$method,$_GET,$data??[]),JSON_THROW_ON_ERROR);
        exit;
    }
    if ($method === 'GET' && $action === 'health') {
        query($db,'SELECT 1 FROM labs LIMIT 1');
        echo '{"ok":true}';
        exit;
    }
    ini_set('session.use_strict_mode','1');
    ini_set('session.use_only_cookies','1');
    ini_set('session.gc_maxlifetime','43200');
    session_save_path(__DIR__ . '/private/sessions');
    session_name('__Host-dental');
    session_cache_limiter('');
    session_set_cookie_params(['path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
    session_start();
    if (isset($_SESSION['issued']) && (time() - $_SESSION['issued']) > 43200) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['csrf'] ??= bin2hex(random_bytes(24));
    if ($method === 'GET' && $action === 'session') {
        try {
            $user=isset($_SESSION['user'])?account($db,true):null;
        } catch (RequestError $error) {
            if ($error->getCode()!==401) throw $error;
            $_SESSION=['csrf'=>bin2hex(random_bytes(24))];
            session_regenerate_id(true);
            $user=null;
        }
        if ($user && canManageClinic($user)) $user['journal']=journalEnabled($db,$user);
        if ($user&&in_array($user['role'],['owner','technician'],true)) $user['piecework']=true;
        if ($user&&$user['role']==='clinic') $user['portal_pricing']=journalPilot($db,$user);
        if (!empty($user['clinic_doctor_id'])) $user['standalone_pickup']=$user['portal_pricing'];
        $result=['user'=>$user,'csrf'=>$_SESSION['csrf']];
        if ($user) $result['subscription_state']=subscriptionState($db,$user['lab_id']);
        if ($user&&$user['role']==='clinic') $result['workspaces']=clinicWorkspaces($db,$user);
        elseif ($user) $result['staff_workspaces']=staffWorkspaces($db,$user);
    } elseif ($method==='GET'&&$action==='workspace-invite') {
        $result=clinicWorkspaceInvitation($db,account($db),$_GET);
    } elseif ($method === 'GET') {
        $user = account($db);
        session_write_close();
        if (isset(SUPPORT_OPERATIONS_ACTIONS[$action])) {
            $result=readSupportOperations($db,$user,$action,$_GET);
        } elseif (in_array($action,SUPPORT_READ_ACTIONS,true)) {
            $result=readSupport($db,$user,$action,$_GET);
        } else {
            doctorRoute($user,$method,$action);
            officeRoute($user,$method,$action);
            if ($user['role']==='technician') requireValue(in_array($action,['production-queue','production-coordination','production-advice','production-shifts','piecework','cad-files','cad-download','notifications','dental-projects','quality-models','quality-model-download'],true),
                'Раздел недоступен технику.',403);
            if ($user['role']==='courier') requireValue(in_array($action,['courier-route','courier-receipt','courier-route-pdf','notifications'],true),'Курьеру доступны только назначенные точки.',403);
            if ($user['role']==='accountant') requireValue(in_array($action,['documents','document','pdf','finance-clinics',
                'reconciliation','reconciliation-pdf','reconciliation-csv','correction-pdf','payment-transfer-targets',
                'clinic-advances','advance-moves','advance-options','receipt-targets','notifications',
                'receivables','receivables-csv','charge-history','document-orders','document-preview',
                'billing-preparations','period-document-preview'],true),
                'Бухгалтеру доступны счета, оплаты и сверка.',403);
            if ($action === 'pdf') documentPdf(readWorkspace($db,$user,'document',$_GET),$db);
            if ($action === 'trial-pdf') {
                $file=trialFileBytes($db,$user,$_GET);
                outputSupplierInvoicePdf($file['bytes'],'dental-archive-'.$file['id'].'.pdf');
            }
            if ($action === 'lab-export') downloadLabExport($db,$user);
            if ($action === 'journal-month-zip') downloadMonthlySet($db,$user,$_GET);
            if ($action === 'purchase-pdf') purchasePdf(...purchasePdfSource($db,$user,$_GET));
            if ($action === 'supplier-invoice-pdf') downloadSupplierInvoice($db,$user,$_GET);
            if ($action === 'supplier-invoice-inbox-pdf') downloadIncomingPurchaseInvoice($db,$user,$_GET);
            if ($action === 'reconciliation-pdf') reconciliationPdf(reconciliation($db,$user,$_GET,true));
            if ($action === 'reconciliation-csv') reconciliationCsv(reconciliation($db,$user,$_GET,true));
            if ($action === 'receivables-csv') receivablesCsv(receivables($db,$user,$_GET,true));
            if ($action === 'correction-pdf') invoiceCorrectionPdf($db,$user,$_GET);
            if ($action === 'warranty-photo') streamWarrantyPhoto($db,$user,$_GET);
            if ($action === 'chat-photo') streamChatPhoto($db,$user,$_GET);
            if ($action==='journal-scan-download') downloadIncomingScan($db,$user,$_GET);
            if ($action==='office-draft-download') downloadOfficeScan($db,$user,$_GET);
            if ($action === 'quality-model-download') downloadQualityModel($db,$user,$_GET);
            if ($action === 'cad-download') downloadCadFile($db,$user,$_GET);
            if ($action === 'courier-route-pdf') courierRoutePdf($db,$user,$_GET);
            $result = readWorkspace($db,$user,$action,$_GET);
        }
    } else {
        requireValue(hash_equals($_SESSION['csrf'],$_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''),'Обновите страницу и повторите действие.',403);
        if ($action === 'logout') {
            $_SESSION = [];
            session_regenerate_id(true);
            $result = ['ok'=>true];
        } elseif (in_array($action,['login','register'],true)) {
            requireValue(!isset($_SESSION['user']),'Вы уже вошли в кабинет.',409);
            $result = access($db,$action,$data);
        } elseif ($action==='workspace-invite') {
            $result=clinicWorkspaceInvitation($db,account($db),$data);
        } elseif ($action==='workspace-select'||$action==='workspace-accept') {
            $user=account($db);
            if ($action==='workspace-accept') $result=acceptClinicWorkspace($db,$user,$data);
            else $result=$user['role']==='clinic'?selectClinicWorkspace($db,$user,$data['id']??null)
                :selectStaffWorkspace($db,$user,$data['id']??null);
        } else {
            $user = account($db);
            session_write_close();
            if (!in_array($action,SUPPORT_WRITE_ACTIONS,true)) {
                doctorRoute($user,$method,$action);
                officeRoute($user,$method,$action);
                $notification=in_array($action,['notification-read','notification-read-all','notification-settings'],true);
                if ($user['role']==='technician') requireValue($notification||in_array($action,['dental-project-review','production-reserve-senior','quality-model-upload','quality-model-publish','quality-model-discard'],true)||in_array($action,TECH_TASK_COMMANDS,true),
                    'Действие недоступно технику.',403);
                if ($user['role']==='courier') requireValue($notification||$action==='courier-action','Курьеру доступны только назначенные точки.',403);
                if ($user['role']==='accountant') requireValue($notification||isset(ACCOUNTANT_COMMANDS[$action])||
                    in_array($action,['payment','payment-transfer','advance-receive','advance-allocate','receipt-plan','receipt-confirm','charge-followup'],true),
                    'Действие недоступно бухгалтеру.',403);
            }
            if ($scanUpload) requireSubscriptionWrite($db,$user,$action,$_POST);
            $result=match ($action) {
                'lab-mail-connect','lab-mail-test','lab-mail-disconnect'=>changeLabMail($db,$user,$action,$data),
                'clinic-directory'=>clinicDirectory($db,$user,$data),
                'office-doctor-search'=>officeDoctorSearch($db,$user,$data),
                'office-assignment'=>officeAssignmentPreview($db,$user,$data),
                'journal-doctor-search'=>officeDoctorSearch($db,$user,$data,true),
                'journal-assignment'=>officeAssignmentPreview($db,$user,$data,true),
                'journal-forecast'=>previewReadiness($db,$user,$data),
                'journal-practice'=>previewPracticeOrder($db,$user,$data),
                // Lists of excluded UUIDs can exceed the query string limit.
                'journal-month-documents'=>monthlyDocumentPreview($db,$user,$data),
                'journal-month-prepare'=>prepareMonthlyPdfs($db,$user,$data),
                'journal-scan-match'=>scanSenderMatches($db,$user,$data),
                'journal-scan-upload'=>uploadIncomingScan($db,$user,$_POST,$_FILES),
                'office-draft-upload'=>uploadOfficeScan($db,$user,$_POST,$_FILES),
                'clinic-scan-upload'=>uploadOfficeScan($db,$user,$_POST,$_FILES,true),
                'quality-model-upload'=>qualityModelUpload($db,$user,$_POST,$_FILES),
                'cad-upload'=>uploadCadFile($db,$user,$_POST,$_FILES),
                default=>writeWorkspace($db,$user,$action,$data,$raw),
            };
        }
    }
    if ($method==='GET'&&$action==='notifications'&&($_GET['summary']??null)==='1') {
        try { cadScheduleCheck(); }
        catch (Throwable $failure) { error_log('Dental CAD updater could not start'); }
        if ($user['role']==='owner'&&($_GET['cad']??null)==='1')
            $result['cad']=cadStatus();
    }
    $encoded=json_encode($result,JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    header('Server-Timing: app;dur='.number_format((hrtime(true)-$startedAt)/1000000,2,'.',''));
    echo $encoded;
} catch (InvoiceStateChanged $e) {
    http_response_code(409);
    echo json_encode(['error'=>$e->getMessage(),'invoice_state'=>['balance'=>$e->balance,'revision'=>$e->revision]],JSON_UNESCAPED_UNICODE);
} catch (ClinicConflict $e) {
    http_response_code(409);
    echo json_encode(['error'=>$e->getMessage(),'clinic_matches'=>$e->review],JSON_UNESCAPED_UNICODE);
} catch (RequestError $e) {
    http_response_code($e->getCode());
    echo json_encode(['error'=>$e->getMessage()],JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('Dental request error: ' . get_class($e) . ' ' . $e->getCode() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
    http_response_code(500);
    echo '{"error":"Не удалось выполнить запрос. Повторите позже."}';
}
