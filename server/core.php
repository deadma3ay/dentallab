<?php
declare(strict_types=1);
require_once __DIR__ . '/subscription.php';
require_once __DIR__ . '/lab-time.php';

final class RequestError extends RuntimeException {}

// In a clinic, disabled_at belongs to the membership, including the first
// one created at registration. Other clinics can still accept this login.
const DOCTOR_WORKSPACE_ACTIVE = "(u.clinic_doctor_id IS NULL OR EXISTS (
    SELECT 1 FROM clinic_doctors d WHERE d.lab_id=u.lab_id AND d.clinic_id=u.clinic_id
    AND d.id=u.clinic_doctor_id AND d.active))";
const LOGIN_HAS_ACTIVE_ROLE = "((u.disabled_at IS NULL AND ".DOCTOR_WORKSPACE_ACTIVE.") OR
    (u.role='clinic' AND EXISTS (
        SELECT 1 FROM users peer WHERE peer.login_user_id=u.id AND peer.role='clinic' AND peer.disabled_at IS NULL
        AND (peer.clinic_doctor_id IS NULL OR EXISTS (SELECT 1 FROM clinic_doctors d WHERE d.lab_id=peer.lab_id
            AND d.clinic_id=peer.clinic_id AND d.id=peer.clinic_doctor_id AND d.active))
    )) OR (u.role<>'clinic' AND EXISTS (
    SELECT 1 FROM users profile WHERE profile.login_user_id=u.id AND profile.lab_id=u.lab_id
    AND profile.clinic_id IS NULL AND profile.role NOT IN ('owner','clinic') AND profile.disabled_at IS NULL
)))";

function db(): PDO {
    $secrets = databaseSettings();
    return new PDO($secrets['dsn'], $secrets['user'], $secrets['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function databaseSettings(): array {
    $local = __DIR__ . '/private/database.php';
    if (is_file($local)) {
        $secrets = require $local;
    } else {
        $env = dirname(__DIR__,2) . '/etc/environment';
        $read = static fn(string $key): string => trim(file_get_contents("$env/$key"));
        $host = $read('DBHOST');
        $database = $read('DBNAME');
        $user = $read('DBUSER');
        if (preg_match('/^(c[0-9]+)_dental_perminov_digital$/D',$database,$account)!==1 ||
            $user!==$database || preg_match('/^postgres\.' . $account[1] . '\.h[0-9]+$/D',$host)!==1) {
            throw new RuntimeException('Unexpected Dental database settings.');
        }
        $secrets = ['dsn'=>"pgsql:host=$host;dbname=$database",'user'=>$user,'password'=>$read('DBPASS'),
            'host'=>$host,'database'=>$database];
    }
    return $secrets;
}

function query(PDO $db, string $sql, array $params = []): PDOStatement {
    $statement = $db->prepare($sql);
    $statement->execute($params);
    return $statement;
}

function requireValue(bool $ok, string $message, int $status = 422): void {
    if (!$ok) throw new RequestError($message, $status);
}

function text(array $data, string $field, string $label, int $max, bool $required = false): string {
    $value = $data[$field] ?? '';
    requireValue(is_string($value), "Проверьте поле «{$label}».");
    $value = trim($value);
    requireValue(!$required || $value !== '', "Заполните поле «{$label}».");
    requireValue(!str_contains($value, "\0") && mb_strlen($value) <= $max, "Проверьте длину поля «{$label}».");
    return $value;
}

function id(mixed $value): string {
    requireValue(is_string($value) && preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $value) === 1,
        'Неверный идентификатор.', 400);
    return $value;
}

function countValue(mixed $value, int $max): int {
    requireValue((is_string($value) || is_int($value)) && preg_match('/^[1-9][0-9]{0,5}$/D', (string)$value) === 1
        && (int)$value <= $max, 'Проверьте целое количество или длительность.');
    return (int)$value;
}

function money(mixed $value): int {
    requireValue((is_string($value) || is_int($value)) &&
        preg_match('/^([0-9]{1,8})(?:[.,]([0-9]{1,2}))?$/D', trim((string)$value), $m) === 1,
        'Укажите сумму в рублях с точностью до двух знаков.');
    $cents = (int)$m[1] * 100 + (int)str_pad($m[2] ?? '', 2, '0');
    requireValue($cents <= 1000000000, 'Сумма превышает допустимый предел.');
    return $cents;
}

function optionalDate(array $data,string $key,string $label): ?string {
    $value = text($data,$key,$label,10);
    if ($value==='') return null;
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d',$value);
    requireValue($parsed && $parsed->format('Y-m-d')===$value && $value>='2000-01-01' && $value<='2100-12-31',
        "Укажите корректную дату в поле «{$label}».");
    return $value;
}

function optionalDigits(array $data,string $key,string $label,array $lengths): string {
    $value = text($data,$key,$label,max($lengths));
    requireValue($value==='' || (ctype_digit($value) && in_array(strlen($value),$lengths,true)),
        "Проверьте поле «{$label}».");
    return $value;
}

function account(PDO $db,bool $refresh=false): array {
    $userId = $_SESSION['user'] ?? null;
    requireValue(is_string($userId), 'Войдите в кабинет.', 401);
    $user = query($db, "SELECT u.id,u.lab_id,u.clinic_id,u.clinic_doctor_id,u.role,u.name,u.email,u.auth_revision,
        (u.disabled_at IS NOT NULL OR NOT ".DOCTOR_WORKSPACE_ACTIVE.") AS unavailable,l.name AS lab_name,l.time_zone,l.zone_revision,
        EXISTS(SELECT 1 FROM support_operators WHERE user_id=u.id AND revoked_at IS NULL) AS support_operator
        FROM users u JOIN labs l ON u.lab_id=l.id WHERE u.id=? AND u.login_user_id IS NULL
        AND (u.role='clinic' OR u.auth_revision=?) AND ".LOGIN_HAS_ACTIVE_ROLE,
        [$userId,$_SESSION['auth_revision']??0])->fetch();
    requireValue((bool)$user, 'Войдите в кабинет.', 401);
    $selected=$_SESSION['workspace']??$userId;
    if ($selected!==$userId||$user['unavailable']) {
        $member=$selected!==$userId?accountProfile($db,$user,$selected):false;
        if ($member) {
            $user=array_replace($user,$member,['support_operator'=>false]);
        } else {
            requireValue($refresh,'Доступ к кабинету изменился. Обновите страницу.',409);
            unset($_SESSION['workspace']);
            if ($user['unavailable']) {
                $member=accountProfile($db,$user,null);
                requireValue((bool)$member,'Войдите в кабинет.',401);
                $_SESSION['workspace']=$member['id'];
                $user=array_replace($user,$member,['support_operator'=>false]);
            }
            $_SESSION['csrf']=bin2hex(random_bytes(24));
            if ($user['role']==='clinic') $_SESSION['clinic_revision']=(int)$user['auth_revision'];
        }
    }
    if ($user['role']==='clinic') {
        $revision=$_SESSION['clinic_revision']??($selected===$userId?($_SESSION['auth_revision']??0):0);
        requireValue((int)$user['auth_revision']===$revision,'Войдите в кабинет заново.',401);
    }
    unset($user['unavailable'],$user['auth_revision']);
    $expected=$_SERVER['HTTP_X_DENTAL_WORKSPACE']??'';
    requireValue($refresh||$expected===''||$expected===$user['id'],'Выбран другой кабинет. Обновите страницу.',409);
    LabClock::select($user['time_zone']);
    $user['zone_label']=LAB_ZONES[$user['time_zone']]??$user['time_zone'];
    return $user;
}

function accountProfile(PDO $db,array $root,?string $selected): array|false {
    $filter=$root['role']==='clinic'?"u.role='clinic' AND ".DOCTOR_WORKSPACE_ACTIVE:
        "u.lab_id=? AND u.clinic_id IS NULL AND u.role NOT IN ('owner','clinic')";
    $scope=[$root['id'],$selected,$selected];
    if ($root['role']!=='clinic') $scope[]=$root['lab_id'];
    return query($db,"SELECT u.id,u.lab_id,u.clinic_id,u.clinic_doctor_id,u.role,u.auth_revision,l.name AS lab_name,l.time_zone,l.zone_revision
        FROM users u JOIN labs l ON l.id=u.lab_id
        WHERE u.login_user_id=? AND (?::uuid IS NULL OR u.id=?) AND u.disabled_at IS NULL AND $filter
        ORDER BY u.role,u.id LIMIT 1",$scope)->fetch();
}

function rateLimit(PDO $db, string $action, int $max): void {
    $key = hash('sha256', $action . ':' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    $attempts = query($db, "INSERT INTO access_limits(bucket,attempts) VALUES (?,1)
        ON CONFLICT(bucket) DO UPDATE SET
        attempts=CASE WHEN access_limits.start_time < now()-interval '10 minutes' THEN 1 ELSE access_limits.attempts+1 END,
        start_time=CASE WHEN access_limits.start_time < now()-interval '10 minutes' THEN now() ELSE access_limits.start_time END
        RETURNING attempts", [$key])->fetchColumn();
    requireValue((int)$attempts <= $max, 'Слишком много попыток. Попробуйте через 10 минут.', 429);
}

function signIn(string $user,int $revision=0): array {
    session_regenerate_id(true);
    $_SESSION = ['user' => $user, 'csrf' => bin2hex(random_bytes(24)), 'issued' => time(),'auth_revision'=>$revision];
    return ['ok' => true];
}

function access(PDO $db, string $action, array $data): array {
    rateLimit($db, $action, $action === 'login' ? 20 : 10);
    $email = strtolower(text($data,'email','Почта',254,true));
    $password = text($data,'password','Пароль',128,true);
    requireValue(filter_var($email, FILTER_VALIDATE_EMAIL) !== false, 'Проверьте адрес почты.');
    // bcrypt has a 72 byte input limit.
    requireValue(strlen($password) <= 72, 'Укажите пароль длиной до 72 байт.');
    if ($action === 'login') {
        $user = query($db, 'SELECT u.id,u.password_hash,u.auth_revision FROM users u
            WHERE u.email=? AND u.login_user_id IS NULL AND '.LOGIN_HAS_ACTIVE_ROLE, [$email])->fetch();
        $verified = password_verify($password, $user['password_hash'] ??
            '$2y$12$4GYbc6D5ob3eVP.KVRNGYe7Guxu.EHRlfQlMFzwY.CI93BT98NeQK');
        requireValue($user && $verified, 'Не удалось войти. Проверьте почту и пароль.', 401);
        return signIn($user['id'],(int)$user['auth_revision']);
    }

    $token = text($data,'token','Приглашение',100,true);
    requireValue(mb_strlen($password) >= 12, 'Укажите пароль от 12 символов.');
    $name = text($data,'name','Имя',100,true);
    $hash = password_hash($password,PASSWORD_DEFAULT);
    $db->beginTransaction();
    try {
        // A registration must see any concurrent cancellation or doctor archive.
        query($db,'SELECT l.id FROM labs l JOIN invitations i ON i.lab_id=l.id
            WHERE i.token_hash=? AND i.clinic_id IS NOT NULL FOR UPDATE OF l',[hash('sha256',$token)]);
        $invite = query($db, 'UPDATE invitations SET used_at=now() WHERE token_hash=? AND used_at IS NULL
            AND expires_at>now() AND (COALESCE(staff_email,accountant_email) IS NULL OR COALESCE(staff_email,accountant_email)=?)
            RETURNING lab_id,clinic_id,clinic_doctor_id,technician,courier,accountant_email,staff_role', [hash('sha256',$token),$email])->fetch();
        requireValue((bool)$invite, 'Приглашение недействительно или уже использовано.', 403);
        if ($invite['clinic_doctor_id']!==null)
            requireValue((bool)query($db,'SELECT 1 FROM clinic_doctors WHERE lab_id=? AND clinic_id=? AND id=? AND active',
                [$invite['lab_id'],$invite['clinic_id'],$invite['clinic_doctor_id']])->fetchColumn(),'Приглашение недействительно.',403);
        $lab = $invite['lab_id'];
        if ($lab === null) {
            $lab = query($db, 'INSERT INTO labs(name) VALUES (?) RETURNING id',
                [text($data,'lab','Название лаборатории',100,true)])->fetchColumn();
        }
        $role=$invite['staff_role']??match(true) {
            $invite['accountant_email']!==null=>'accountant',
            $invite['courier']=>'courier',
            $invite['technician']=>'technician',
            $invite['clinic_id']!==null=>'clinic',
            default=>'owner',
        };
        $user = query($db, 'INSERT INTO users(lab_id,clinic_id,role,name,email,password_hash,clinic_doctor_id)
            VALUES (?,?,?,?,?,?,?) ON CONFLICT(email) DO NOTHING RETURNING id',
            [$lab,$invite['clinic_id'],$role,$name,$email,$hash,$invite['clinic_doctor_id']])->fetchColumn();
        requireValue(is_string($user), 'Этот адрес уже используется.', 409);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return signIn($user);
}

function owner(array $user): void {
    requireValue($user['role'] === 'owner', 'Доступно сотруднику лаборатории.', 403);
}

function routePlanner(array $user): void {
    requireValue(in_array($user['role'],['owner','dispatcher'],true),'Доступно владельцу и диспетчеру.',403);
}

function canManageClinic(array $user): bool {
    return in_array($user['role'],['owner','administrator'],true);
}

function manageClinic(array $user): void {
    requireValue(canManageClinic($user),'Доступно владельцу и администратору лаборатории.',403);
}

require_once __DIR__.'/accountant.php';

function financeAccess(array $user): void {
    requireValue(in_array($user['role'],['owner','accountant'],true),'Раздел доступен владельцу и бухгалтеру.',403);
}

function closedFinancePeriod(PDO $db,array $scope): ?array {
    return query($db,'SELECT e.id,e.through_on FROM finance_period_events e
        WHERE e.lab_id=? AND e.clinic_id=? AND e.reopens_id IS NULL
            AND NOT EXISTS (SELECT 1 FROM finance_period_events u WHERE u.reopens_id=e.id)
        ORDER BY e.id DESC LIMIT 1',$scope)->fetch()?:null;
}

// All other ledger events take their posting time from the server. These
// three backdatable paths are checked under the same lab lock as closing.
function requireOpenPostingDay(PDO $db,array $scope,string $day): void {
    $start=query($db,'SELECT as_of FROM clinic_openings WHERE lab_id=? AND clinic_id=?',$scope)->fetchColumn();
    if ($start&&$day<=$start) {
        throw new RequestError('Дата уже входит в начальный остаток на конец '.(new DateTimeImmutable($start))->format('d.m.Y').'.',409);
    }
    $cutoff=closedFinancePeriod($db,$scope)['through_on']??null;
    if ($cutoff&&$day<=$cutoff) {
        $fmt=static fn($value)=>(new DateTimeImmutable($value))->format('d.m.Y');
        throw new RequestError('Дата '.$fmt($day).' входит в закрытый период по '.$fmt($cutoff).
            '. Для исправления попросите владельца открыть период в сверке расчётов.',409);
    }
}

function supplyAccess(array $user,string ...$roles): void {
    requireValue(in_array($user['role'],['owner',...$roles],true),'Действие недоступно для вашей роли.',403);
}

function clinicScope(PDO $db,array $user,mixed $requested): array {
    $clinic=$requested===null?$user['clinic_id']:id($requested);
    requireValue($clinic!==null,'Выберите клинику.');
    requireValue(!$user['clinic_id']||$user['clinic_id']===$clinic,'Клиника не найдена.',404);
    $scope=[$user['lab_id'],$clinic];
    requireValue((bool)query($db,'SELECT 1 FROM clinics WHERE lab_id=? AND id=?',$scope)->fetchColumn(),'Клиника не найдена.',404);
    return $scope;
}

// The register and the technician's queue must follow the same live links.
const PLACE_TAG_MATCH="(EXISTS(SELECT 1 FROM sample_items b JOIN sample_assignments a USING(lab_id,order_id,shipment_id)
    WHERE b.lab_id=tagged.lab_id AND b.order_id=tagged.order_id AND b.item_id=tagged.id
    AND b.shipment_id=?::uuid AND b.replaced_at IS NULL AND a.withdrawn_at IS NULL)
    OR EXISTS(SELECT 1 FROM delivery_items d WHERE d.lab_id=tagged.lab_id AND d.order_id=tagged.order_id
        AND d.item_id=tagged.id AND d.shipment_id=?::uuid AND d.released_at IS NULL))";

// Older installations accepted free-form case codes. Never open a different
// order because the technician can see only one of two matching codes.
function productionCodeOrder(PDO $db,string $lab,string $code): ?string {
    if (!preg_match('/^DL-[0-9A-F]{12}$/D',$code)) return null;
    $orders=query($db,'SELECT id FROM orders WHERE lab_id=? AND case_code=? LIMIT 2',
        [$lab,$code])->fetchAll(PDO::FETCH_COLUMN);
    return count($orders)===1?$orders[0]:null;
}

// Generate item codes from the stored ids (bigint), never from the position
// in the visible list. A reprint must identify exactly the same item.
function attachOrderLabels(PDO $db,array $user,array &$order): void {
    if (!canManageClinic($user)||!in_array($order['status'],WORK_ORDER_STATUSES,true)) return;
    $code=$order['case_code']??'';
    if (productionCodeOrder($db,$user['lab_id'],$code)!==$order['id']) return;
    $order['label_code']=$code;
    foreach ($order['items'] as &$item) {
        if (!$item['canceled_at']) $item['item_tag']=$code.'-I'.$item['id'];
    }
}

function visibleOrder(PDO $db, array $user, mixed $orderId): array {
    $sql = 'SELECT o.*, c.name AS clinic FROM orders o JOIN clinics c ON c.lab_id=o.lab_id AND c.id=o.clinic_id
        WHERE o.lab_id=? AND o.id=?';
    $params = [$user['lab_id'],id($orderId)];
    if ($user['clinic_id']) {
        $sql .= ' AND o.clinic_id=?';
        $params[] = $user['clinic_id'];
    }
    if ($doctor=$user['clinic_doctor_id']??null) {
        $sql .= ' AND o.doctor_id=?';
        $params[]=$doctor;
    }
    $order = query($db,$sql,$params)->fetch();
    requireValue((bool)$order, 'Заказ не найден.', 404);
    return $order;
}

function newToken(PDO $db, ?string $lab = null, ?string $clinic = null, ?string $staff = null, ?string $doctor = null): string {
    $token = bin2hex(random_bytes(24));
    query($db, 'INSERT INTO invitations(token_hash,lab_id,clinic_id,technician,courier,clinic_doctor_id) VALUES (?,?,?,?,?,?)',
        [hash('sha256',$token),$lab,$clinic,$staff==='technician'?'true':'false',$staff==='courier'?'true':'false',$doctor]);
    return $token;
}
