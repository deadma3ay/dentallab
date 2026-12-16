<?php
declare(strict_types=1);

// Search is a read. Use a request body so bank details and phone numbers do not enter the URL.
function clinicDirectory(PDO $db,array $user,array $data): array {
    manageClinic($user);
    $term=text($data,'q','Поиск',160);
    $page=countValue($data['page']??1,100000);
    $lab=$user['lab_id'];
    $size=20;
    $params=[$lab];
    $hits="SELECT id,0 AS priority,NULL::text AS category,NULL::text AS label,false AS archived
        FROM clinics WHERE lab_id=?";
    if ($term!=='') {
        $term=preg_replace('/^(?:инн|кпп|огрн(?:ип)?|бик|р\/с|к\/с)\s*[:№]?\s*(?=[0-9])/iu','',$term);
        $needle=str_replace('ё','е',mb_strtolower($term));
        $digits=preg_match('/^[+0-9()\s.-]+$/uD',$needle)?preg_replace('/\D/','',$needle):'';
        $phone=clinicPhoneKey($digits);
        $params=[$lab,$needle,$digits,$phone];
        // Match every word within a single record. Do not mix parts of different doctors' names.
        $hits=<<<'SQL'
        WITH input AS (SELECT ?::uuid AS lab,?::text AS q,?::text AS digits,?::text AS phone),
        entries AS (
            SELECT c.id,0 AS priority,NULL::text AS category,NULL::text AS label,false AS archived,
                c.name AS title,c.phone,
                concat_ws(' ',c.name,c.legal_name,c.inn,c.kpp,c.ogrn,c.address,c.mailing_address,c.delivery_address,
                    c.bik,c.bank_name,c.bank_account,c.correspondent_account,c.phone,c.email,c.contact,c.signer_name) AS searchable,
                ARRAY[c.inn,c.kpp,c.ogrn,c.bik,c.bank_account,c.correspondent_account] AS identifiers
            FROM clinics c JOIN input i ON i.lab=c.lab_id
            UNION ALL
            SELECT d.clinic_id,1,'doctor',d.name,NOT d.active,d.name,'',concat_ws(' ',d.name,d.specialty),NULL
            FROM clinic_doctors d JOIN input i ON i.lab=d.lab_id
            UNION ALL
            SELECT b.clinic_id,2,'branch',concat_ws(' · ',b.name,nullif(b.address,'')),NOT b.active,b.name,b.phone,
                concat_ws(' ',b.name,b.address,b.contact,b.phone),NULL
            FROM clinic_branches b JOIN input i ON i.lab=b.lab_id
        )
        SELECT e.id,
            CASE WHEN i.digits<>'' AND i.digits=ANY(e.identifiers) THEN -3
                 WHEN replace(dental_fold(e.title),'ё','е')=i.q THEN -2
                 ELSE e.priority END AS priority,e.category,e.label,e.archived
        FROM entries e CROSS JOIN input i
        WHERE CASE WHEN i.digits<>'' THEN
            EXISTS(SELECT 1 FROM unnest(e.identifiers) n WHERE strpos(n,i.digits)>0)
            OR strpos(e.searchable,i.digits)>0
            OR strpos(regexp_replace(e.phone,'[^0-9]','','g'),i.digits)>0
            OR (length(i.phone)=10 AND regexp_replace(regexp_replace(e.phone,'[^0-9]','','g'),'^[78]([0-9]{10})$','\1')=i.phone)
        ELSE NOT EXISTS (
            SELECT 1 FROM regexp_split_to_table(i.q,'\s+') word
            WHERE strpos(replace(dental_fold(e.searchable),'ё','е'),word)=0
        ) END
        SQL;
    }
    $office=$user['role']==='owner'?',c.billing_mode':'';
    if ($office && journalPilot($db,$user)) $office.=",c.allow_partial_handoff,
        (SELECT json_build_object('mode',a.mode,'revision',a.revision,'accrual',a.accrual_revision,
            'partial',a.partial_handoff,'recorded_at',a.recorded_at)
         FROM clinic_intake_rules a WHERE a.lab_id=c.lab_id AND a.clinic_id=c.id
         ORDER BY a.revision DESC LIMIT 1) AS intake_rule";
    // Apply filters before pagination, without multiplying rows for clinics with many orders.
    $contacts=match(text($data,'contacts','Контакты',10)) {
        'phone'=>" AND coalesce(trim(c.phone),'')<>''",
        'email'=>" AND coalesce(trim(c.email),'')<>''",
        'missing'=>" AND coalesce(trim(c.phone),'')='' AND coalesce(trim(c.email),'')=''",
        default=>'',
    };
    $activity=text($data,'activity','Наряды',12);
    $condition=match($activity) {
        'active'=>"o.status NOT IN ('canceled','delivered','closed')",
        'completed'=>"o.status IN ('delivered','closed')",
        'none'=>"o.status<>'canceled'",
        default=>'',
    };
    if ($condition!=='') $contacts.=' AND '.($activity==='none'?'NOT ':'').
        "EXISTS (SELECT 1 FROM orders o WHERE o.lab_id=c.lab_id AND o.clinic_id=c.id AND $condition)";
    // Count each order once, after de-duplicating search matches and paging.
    // Active follows the office register. This is the order value, not receipts.
    $sql="WITH hits AS ($hits), best AS (
            SELECT DISTINCT ON(id) * FROM hits ORDER BY id,archived,priority,label
        ), ranked AS (
            SELECT c.id,c.name,c.legal_name,c.inn,c.address,c.phone,c.email,c.contact,c.accrual_basis,c.accrual_revision
                $office,b.category,b.label,b.archived,
                row_number() OVER (ORDER BY b.archived,b.priority,dental_fold(c.name),c.id) AS pos
            FROM best b JOIN clinics c ON c.id=b.id AND c.lab_id=? $contacts
        ), bounds AS (
            SELECT count(*) AS total,least(?::int,greatest(1,ceil(count(*)::numeric/$size)::int)) AS page FROM ranked
        ), visible AS MATERIALIZED (
            SELECT r.* FROM bounds b JOIN ranked r ON r.pos>(b.page-1)*$size AND r.pos<=b.page*$size
        ), activity AS (
            SELECT v.id,
                count(o.id) FILTER (WHERE o.status NOT IN ('delivered','closed')) AS active_orders,
                count(o.id) FILTER (WHERE o.status IN ('delivered','closed')) AS completed_orders,
                coalesce(sum(o.total),0) AS order_amount
            FROM visible v LEFT JOIN orders o ON o.lab_id=? AND o.clinic_id=v.id AND o.status<>'canceled'
            GROUP BY v.id
        ), directory AS (
            SELECT v.*,a.active_orders,a.completed_orders,a.order_amount
            FROM visible v JOIN activity a ON a.id=v.id
        )
        SELECT b.total,b.page,coalesce(json_agg(r ORDER BY r.pos) FILTER(WHERE r.id IS NOT NULL),'[]') AS rows
        FROM bounds b LEFT JOIN directory r ON true
        GROUP BY b.total,b.page";
    $res=query($db,$sql,[...$params,$lab,$page,$lab])->fetch();
    return ['rows'=>json_decode($res['rows'],true,8,JSON_THROW_ON_ERROR),'count'=>(int)$res['total'],
        'page'=>(int)$res['page'],'size'=>$size];
}

function clinicPhoneKey(string $phone): string {
    $digits=preg_replace('/\D/','',$phone);
    return preg_replace('/^[78]([0-9]{10})$/D','$1',$digits);
}

function clinicNameKey(string $name): string {
    $name=str_replace('ё','е',mb_strtolower($name));
    $name=preg_replace('/[^\p{L}\d]+/u',' ',trim($name));
    $name=preg_replace('/^(?:общество с ограниченной ответственностью|индивидуальный предприниматель|ооо|ип|ао|пао) /u','',trim($name));
    return str_replace(' ','',$name);
}

function clinicIdentity(array $row): array {
    $names=array_values(array_unique(array_filter([clinicNameKey($row['name']),clinicNameKey($row['legal_name'])],
        static fn($v)=>$v!=='')));
    $phone=clinicPhoneKey($row['phone']);
    return ['names'=>$names,'ИНН'=>$row['inn'],'ОГРН'=>$row['ogrn'],'Электронная почта'=>mb_strtolower($row['email']),
        'Телефон'=>strlen($phone)>=10?$phone:'','Расчётный счёт'=>$row['bik']&&$row['bank_account']?$row['bik'].$row['bank_account']:''];
}

function clinicEditVersion(array $row): string {
    $input=[];
    foreach ([...array_keys(PARTY_FIELDS),'contact'] as $field) $input[$field]=$row[$field];
    return hash('sha256',json_encode($input,JSON_THROW_ON_ERROR));
}

final class ClinicConflict extends RuntimeException {
    public function __construct(public readonly array $review) {
        parent::__construct('Проверьте похожие карточки клиник.',409);
    }
}

// Called after the laboratory lock in writeWorkspace. No row or replay is saved for a warning.
function checkClinicMatches(PDO $db,array $user,array $data,array $values,?array $existing): void {
    $id=$data['id']??null;
    $prior=$existing?clinicIdentity($existing):[];
    if ($existing&&isset($data['party_version']))
        requireValue(clinicEditVersion($existing)===$data['party_version'],'Карточка уже изменена. Откройте её заново.',409);
    $identity=clinicIdentity($values);
    $names=array_diff($identity['names'],$prior['names']??[]);
    unset($identity['names']);
    $keys=array_filter($identity,static fn($value,$key)=>$value!==''&&$value!==($prior[$key]??null),ARRAY_FILTER_USE_BOTH);
    if (!$keys&&!$names) return;
    $matches=[];
    $records=query($db,'SELECT id,name,legal_name,inn,ogrn,bik,bank_account,phone,email,address
        FROM clinics WHERE lab_id=? AND id IS DISTINCT FROM ?::uuid ORDER BY name,id',[$user['lab_id'],$id]);
    while ($row=$records->fetch()) {
        $candidate=clinicIdentity($row);
        $reasons=[];
        foreach ($keys as $label=>$value) if ($candidate[$label]===$value) $reasons[]=$label;
        if (array_intersect($names,$candidate['names'])) $reasons[]='Название';
        if (!$reasons) continue;
        $matches[]=['id'=>$row['id'],'name'=>$row['name'],'inn'=>$row['inn'],'address'=>$row['address'],'reasons'=>$reasons];
    }
    if (!$matches) return;
    // Confirm only the specific submitted details and the current set of matching cards.
    $hash=hash('sha256',json_encode([$user['lab_id'],$user['id'],$id,$values,$matches],JSON_THROW_ON_ERROR));
    if (($data['reviewed_matches']??null)!==$hash)
        throw new ClinicConflict(['version'=>$hash,'rows'=>$matches]);
}
