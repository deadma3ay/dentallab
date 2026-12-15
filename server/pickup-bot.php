<?php
declare(strict_types=1);

const PICKUP_BOT_CHANNELS=['telegram','max'];
require_once __DIR__.'/pickup-bot-receipts.php';

function pickupBotRoot(PDO $db,array $user): string {
    requireValue($user['role']==='clinic','Мессенджеры доступны из кабинета клиники.',403);
    return query($db,'SELECT COALESCE(login_user_id,id) FROM users WHERE id=?',[$user['id']])->fetchColumn();
}

function lockPickupBotAccount(PDO $db,string $root): void {
    query($db,'SELECT pg_advisory_xact_lock(hashtextextended(?,0))',['pickup-bot:account:'.$root]);
}

function pickupBotSettings(PDO $db,array $user): array {
    $root=pickupBotRoot($db,$user);
    $linked=query($db,'SELECT channel FROM pickup_bot_links WHERE root_id=?',[$root])->fetchAll(PDO::FETCH_COLUMN);
    $config=!empty($user['clinic_doctor_id'])&&!journalPilot($db,$user)?[]:pickupBotConfig();
    return array_map(static fn(string $channel): array=>[
        'channel'=>$channel,'enabled'=>isset($config[$channel]),'linked'=>in_array($channel,$linked,true),
    ],PICKUP_BOT_CHANNELS);
}

function pickupBotCode(PDO $db,string $root,string $channel): string {
    query($db,'DELETE FROM pickup_bot_codes WHERE root_id=? AND channel=?',[$root,$channel]);
    $code=bin2hex(random_bytes(24));
    query($db,'INSERT INTO pickup_bot_codes(token_hash,channel,root_id) VALUES (?,?,?)',[hash('sha256',$code),$channel,$root]);
    return $code;
}

function writePickupBotSettings(PDO $db,array $user,string $action,array $data): array {
    $root=pickupBotRoot($db,$user);
    $channel=text($data,'channel','Мессенджер',12,true);
    requireValue(in_array($channel,PICKUP_BOT_CHANNELS,true),'Выберите мессенджер.');
    if ($action==='pickup-bot-disconnect') {
        query($db,'DELETE FROM pickup_bot_links WHERE channel=? AND root_id=?',[$channel,$root]);
        query($db,'DELETE FROM pickup_bot_codes WHERE channel=? AND root_id=?',[$channel,$root]);
        return ['ok'=>true];
    }
    requireValue(empty($user['clinic_doctor_id'])||journalPilot($db,$user),'Вызов без заказа пока недоступен.',403);
    $config=pickupBotConfig()[$channel]??null;
    requireValue($config!==null,'Бот пока не подключён.',409);
    $code=pickupBotCode($db,$root,$channel);
    $domain=$channel==='telegram'?'https://t.me/':'https://max.ru/';
    return ['url'=>$domain.$config['username'].'?start='.$code,'expires_minutes'=>10];
}

function pickupBotWorkspaces(PDO $db,string $root): array {
    return query($db,"SELECT u.id,u.role,u.lab_id,u.clinic_id,u.clinic_doctor_id,u.auth_revision,
            l.name AS lab_name,l.time_zone,c.name AS clinic_name,d.name AS doctor_name
        FROM users u JOIN users account ON account.id=COALESCE(u.login_user_id,u.id)
        JOIN labs l ON l.id=u.lab_id JOIN clinics c ON c.lab_id=u.lab_id AND c.id=u.clinic_id
        LEFT JOIN clinic_doctors d ON d.lab_id=u.lab_id AND d.clinic_id=u.clinic_id AND d.id=u.clinic_doctor_id
        WHERE account.id=? AND account.role='clinic'
            AND u.role='clinic' AND u.disabled_at IS NULL AND ".DOCTOR_WORKSPACE_ACTIVE."
            AND (u.clinic_doctor_id IS NULL OR l.journal_enabled)
            AND dental_subscription_state(u.lab_id)<>'expired'
        ORDER BY l.name,c.name,u.id",[$root])->fetchAll();
}

function pickupBotWorkspaceName(array $row): string {
    return implode(' · ',array_filter([$row['lab_name'],$row['clinic_name'],$row['doctor_name']]));
}

function pickupBotStamp(array $data): string {
    return hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
}

function pickupBotBranches(PDO $db,array $workspace): array {
    return query($db,'SELECT id,name,address,revision,contact,phone,opens_at,closes_at FROM clinic_branches
        WHERE lab_id=? AND clinic_id=? AND active ORDER BY name,id',
        [$workspace['lab_id'],$workspace['clinic_id']])->fetchAll();
}

function pickupBotLink(PDO $db,string $channel,string $external,string $code): string {
    $hash=hash('sha256',$code);
    $root=query($db,'SELECT root_id FROM pickup_bot_codes WHERE token_hash=? AND channel=? AND expires_at>now()',
        [$hash,$channel])->fetchColumn();
    if (!$root) return 'Ссылка недействительна или уже использована. Создайте новую в кабинете Dental.';
    lockPickupBotAccount($db,$root);
    if (pickupBotWorkspaces($db,$root)===[]) return 'Нет активного кабинета клиники в Dental.';
    $consumed=query($db,'DELETE FROM pickup_bot_codes WHERE token_hash=? AND root_id=? AND channel=? AND expires_at>now()',
        [$hash,$root,$channel])->rowCount();
    if (!$consumed) return 'Ссылка уже использована. Создайте новую в кабинете Dental.';
    query($db,'INSERT INTO pickup_bot_links(channel,external_id,root_id) VALUES (?,?,?) ON CONFLICT DO NOTHING',[$channel,$external,$root]);
    $linked=query($db,'SELECT root_id FROM pickup_bot_links WHERE channel=? AND external_id=?',[$channel,$external])->fetchColumn();
    if ($linked!==$root) return 'Уже есть другая привязка. Отключите её в кабинете Dental и создайте новую ссылку.';
    return 'Кабинет Dental подключён. Чтобы вызвать курьера за слепком, отправьте /pickup.';
}

function pickupBotMenu(array &$draft,string $step,array $options,string $question): string {
    $draft['step']=$step;
    $draft['options']=$options;
    $draft['question']=$question;
    $draft['page']=0;
    return pickupBotMenuPage($draft,0);
}

function pickupBotMenuPage(array &$draft,int $offset): string {
    $last=intdiv(count($draft['options'])-1,12);
    $draft['page']=min($last,max(0,$draft['page']+$offset));
    $options=array_slice($draft['options'],$draft['page']*12,12);
    $draft['choices']=array_column($options,'id');
    $lines=array_map(static fn(int $index,array $option): string=>($index+1).'. '.mb_substr($option['label'],0,180),
        array_keys($options),$options);
    if ($draft['page']<$last) $lines[]='«Дальше» — следующая страница.';
    if ($draft['page']>0) $lines[]='«Назад» — предыдущая страница.';
    return $draft['question']."\n".implode("\n",$lines);
}

function pickupBotChoice(array $draft,string $value): ?string {
    if (!preg_match('/^[1-9][0-9]{0,3}$/D',$value)) return null;
    return $draft['choices'][(int)$value-1]??null;
}

const PICKUP_ASK_ADDRESS='Откуда забрать отправления? Напишите адрес одним сообщением, например «Пермь, ул. Мира, 10, кабинет 5».';
const PICKUP_ASK_COUNT='Сколько коробок или пакетов забрать? Напишите число от 1 до 20.';

function pickupBotBranch(PDO $db,array &$draft,array $workspace): string {
    $branches=pickupBotBranches($db,$workspace);
    $draft=['member'=>$workspace['id'],'access'=>pickupBotStamp($workspace),'branches'=>pickupBotStamp($branches)];
    if ($branches===[]) {
        $draft['step']='address';
        return PICKUP_ASK_ADDRESS;
    }
    if (count($branches)===1) return pickupBotDatePrompt($draft,$branches[0]);
    $choices=array_map(static fn(array $branch): array=>['id'=>$branch['id'],'label'=>$branch['name'].' · '.$branch['address']],$branches);
    return pickupBotMenu($draft,'branch',$choices,'Выберите филиал. Ответьте номером.');
}

function pickupBotDatePrompt(array &$draft,array $branch): string {
    $draft['branch']=$branch['id'];
    $draft['address']=$branch['address'];
    $draft['step']='date';
    unset($draft['choices'],$draft['options'],$draft['page'],$draft['question']);
    $prompt=$branch['address']."\nУкажите дату визита, например «завтра», «сегодня» или ДД.ММ.ГГГГ.";
    if ($branch['opens_at']&&$branch['closes_at']&&branchContact($branch)!=='')
        $prompt.="\nЕсли подойдёт любое время работы филиала, укажите и число коробок или пакетов, например «завтра 2».";
    return $prompt;
}

function pickupBotSummary(array &$draft,array $workspace): string {
    $draft['step']='confirm';
    $draft['readiness_shown']=true;
    $day=(new DateTimeImmutable($draft['date']))->format('d.m.Y');
    $options=isset($draft['branch'])?'':'«Адрес», ';
    return "Проверьте вызов курьера\n".pickupBotWorkspaceName($workspace)."\n".$draft['address']."\n".
        $day.' · '.$draft['from'].'–'.$draft['to']."\n".$draft['contact']."\nОтправлений: ".$draft['count'].
        "\nПодготовьте все отправления к ".$draft['from'].".".
        "\nДля исправления напишите ".$options."«Время», «Контакт» или «Количество».".
        "\nЕсли всё верно, ответьте «Подтвердить». Для отмены отправьте /cancel.";
}

function pickupBotVisitDay(string $value,?DateTimeZone $zone=null): string {
    $today=new DateTimeImmutable('today',$zone??LabClock::zone());
    if ($value==='сегодня') return $today->format('Y-m-d');
    if ($value==='завтра') return $today->modify('+1 day')->format('Y-m-d');
    $date=DateTimeImmutable::createFromFormat('!d.m.Y',$value);
    $day=$date&&$date->format('d.m.Y')===$value?$date->format('Y-m-d'):$value;
    $day=optionalDate(['day'=>$day],'day','Дата визита');
    requireValue($day!==null&&$day>=$today->format('Y-m-d'),'Укажите сегодняшнюю или будущую дату.');
    return $day;
}

function pickupWindowOpen(array $draft,?DateTimeZone $zone=null): bool {
    return $draft['date'].' '.$draft['to']>(new DateTimeImmutable('now',$zone??LabClock::zone()))->format('Y-m-d H:i');
}

function pickupBotContactPrompt(array &$draft,?array $branch): string {
    $draft['step']='contact';
    $default=branchContact($branch??[]);
    return $default!==''?'Ответьте 1, чтобы использовать контакт филиала: '.$default."\nИли введите другой контакт."
        :'Укажите имя и телефон контактного лица на точке.';
}

function pickupBotStep(PDO $db,string $root,string $channel,array &$draft,string $value): string {
    $workspaces=pickupBotWorkspaces($db,$root);
    if ($workspaces===[]) {
        $draft=[];
        return 'Нет активного кабинета клиники в Dental.';
    }
    $byId=array_column($workspaces,null,'id');
    $command=mb_strtolower($value);
    if ($command==='/start') return 'Кабинет Dental подключён. Для новой заявки отправьте /pickup.';
    if (str_starts_with($command,'/start ')) return 'Ссылка недействительна. Создайте новую в кабинете Dental.';
    if ($command==='/cancel') {
        $draft=[];
        return 'Черновик отменён. Для новой заявки отправьте /pickup.';
    }
    if (in_array($command,['/pickup','вызвать курьера','забор'],true)) {
        if (count($workspaces)===1) return pickupBotBranch($db,$draft,$workspaces[0]);
        $draft=['access'=>pickupBotStamp($workspaces)];
        $choices=array_map(static fn(array $item): array=>['id'=>$item['id'],'label'=>pickupBotWorkspaceName($item)],$workspaces);
        return pickupBotMenu($draft,'workspace',$choices,'Выберите лабораторию и кабинет клиники. Ответьте номером.');
    }
    $step=$draft['step']??null;
    $workspace=$byId[$draft['member']??'']??null;
    if ($step!==null) {
        $access=$step==='workspace'?$workspaces:$workspace;
        if (!$access||($draft['access']??null)!==pickupBotStamp($access)) {
            $draft=[];
            return 'Список кабинетов или права изменились. Начните заново через /pickup.';
        }
        if ($step!=='workspace'&&$step!=='done'&&($draft['branches']??null)!==pickupBotStamp(pickupBotBranches($db,$workspace))) {
            $draft=[];
            return 'Данные филиала изменились. Проверьте адрес, часы и контакт через /pickup.';
        }
    }
    if (in_array($step,['workspace','branch'],true)&&in_array($command,['дальше','назад'],true))
        return pickupBotMenuPage($draft,$command==='дальше'?1:-1);
    if ($step==='done'&&$command==='подтвердить')
        return 'Заявка уже создана. Код '.$draft['reference'].'. Для новой заявки отправьте /pickup.';
    if ($step==='workspace') {
        $workspace=$byId[pickupBotChoice($draft,$value)]??null;
        return $workspace?pickupBotBranch($db,$draft,$workspace):'Укажите номер лаборатории из списка или отправьте /pickup заново.';
    }
    if (!$workspace) {
        $draft=[];
        return 'Чтобы вызвать курьера, отправьте /pickup.';
    }
    if ($step==='branch') {
        $choice=pickupBotChoice($draft,$value);
        if (!$choice) return 'Укажите номер филиала из списка.';
        $branch=selectClinicBranch($db,$workspace['lab_id'],$workspace['clinic_id'],$choice);
        return pickupBotDatePrompt($draft,$branch);
    }
    if ($step==='address') {
        if (in_array($command,['подтвердить','адрес','время','окно','контакт','места','количество','да','нет','сегодня','завтра'],true)
            ||str_starts_with($value,'/')||!preg_match('/\p{L}/u',$value)) return PICKUP_ASK_ADDRESS;
        $draft['address']=text(['value'=>$value],'value','Адрес',240,true);
        if (isset($draft['count'])) return pickupBotSummary($draft,$workspace);
        $draft['step']='date';
        return 'Когда приехать? Напишите «сегодня», «завтра» или дату в формате ДД.ММ.ГГГГ.';
    }
    $zone=new DateTimeZone($workspace['time_zone']);
    $branch=selectClinicBranch($db,$workspace['lab_id'],$workspace['clinic_id'],$draft['branch']??null);
    if ($step==='date') {
        if (preg_match('/^(\S+)\s+(\d+)$/uD',$command,$quick)) {
            $contact=branchContact($branch??[]);
            requireValue(!empty($branch['opens_at'])&&!empty($branch['closes_at'])&&$contact!=='',
                'Нужно уточнить часы или контакт. Сначала укажите только дату.');
            $draft['date']=pickupBotVisitDay($quick[1],$zone);
            $draft['count']=countValue($quick[2],20);
            $draft['contact']=$contact;
            $draft['from']=substr($branch['opens_at'],0,5);
            $draft['to']=substr($branch['closes_at'],0,5);
            requireValue(pickupWindowOpen($draft,$zone),'Филиал уже закрыт. Введите другую дату или укажите только дату и выберите окно.');
            return pickupBotSummary($draft,$workspace);
        }
        $draft['date']=pickupBotVisitDay($command,$zone);
        $draft['step']='window';
        if (($branch['opens_at']??null)&&($branch['closes_at']??null))
            return 'Часы филиала '.substr($branch['opens_at'],0,5).'–'.substr($branch['closes_at'],0,5).
                '. Ответьте 1, чтобы использовать их, или укажите окно, например 10:00–12:00.';
        return 'В какое время можно приехать? Например, 10:00–12:00.';
    }
    if ($step==='window') {
        if ($value==='1'&&($branch['opens_at']??null)&&($branch['closes_at']??null))
            $value=substr($branch['opens_at'],0,5).'-'.substr($branch['closes_at'],0,5);
        requireValue(preg_match('/^(\d{2}:\d{2})\s*[-–—]\s*(\d{2}:\d{2})$/uD',$value,$window)===1,
            'Укажите окно визита, например 10:00–12:00.');
        [, $draft['from'],$draft['to']]=visitWindow(['visit_date'=>$draft['date'],'window_from'=>$window[1],'window_to'=>$window[2]]);
        requireValue(pickupWindowOpen($draft,$zone),'Окно прошло. Укажите другое время или начните заново через /pickup.');
        if (isset($draft['count'])) return pickupBotSummary($draft,$workspace);
        return pickupBotContactPrompt($draft,$branch);
    }
    if ($step==='contact') {
        $default=branchContact($branch??[]);
        requireValue($value!=='1'||$default!=='','Укажите контакт на точке.');
        $draft['contact']=$value==='1'?$default:text(['value'=>$value],'value','Контакт',200,true);
        if (isset($draft['count'])) return pickupBotSummary($draft,$workspace);
        $draft['step']='count';
        return PICKUP_ASK_COUNT;
    }
    if ($step==='count') {
        $draft['count']=countValue($value,20);
        return pickupBotSummary($draft,$workspace);
    }
    if ($step==='confirm') {
        if ($command==='контакт') return pickupBotContactPrompt($draft,$branch);
        if ($command==='адрес'&&!isset($draft['branch'])) {
            $draft['step']='address';
            return PICKUP_ASK_ADDRESS;
        }
        if ($command==='окно'||$command==='время') {
            $draft['step']='window';
            return 'Укажите новое время, например 10:00–12:00.';
        }
        if ($command==='места'||$command==='количество') {
            $draft['step']='count';
            return PICKUP_ASK_COUNT;
        }
        if (empty($draft['readiness_shown'])) return pickupBotSummary($draft,$workspace);
        if ($command!=='подтвердить') return 'Ответьте «Подтвердить» или отправьте /cancel.';
        requireValue(pickupWindowOpen($draft,$zone),'Окно забора прошло. Начните заново через /pickup.',409);
        query($db,'SELECT id FROM labs WHERE id=? FOR UPDATE',[$workspace['lab_id']]);
        $fresh=array_column(pickupBotWorkspaces($db,$root),null,'id')[$workspace['id']]??null;
        requireValue($fresh&&pickupBotStamp($fresh)===$draft['access'],'Доступ к кабинету изменился. Начните заново через /pickup.',409);
        requireValue(pickupBotStamp(pickupBotBranches($db,$fresh))===$draft['branches'],
            'Данные филиала изменились. Начните заново через /pickup.',409);
        $branch=selectClinicBranch($db,$fresh['lab_id'],$fresh['clinic_id'],$draft['branch']??null);
        requireValue(!$branch||$branch['address']===$draft['address'],'Адрес филиала изменился. Начните заново через /pickup.',409);
        $result=logisticsWrite($db,$fresh,'logistics-new',['kind'=>'pickup','branch'=>$draft['branch']??null,'address'=>$draft['address'],
            'visit_date'=>$draft['date'],'window_from'=>$draft['from'],'window_to'=>$draft['to'],
            'contact'=>$draft['contact'],'shipment_count'=>$draft['count']],pickupChannel:$channel);
        $draft=['step'=>'done','reference'=>strtoupper(substr($result['id'],0,8)),
            'member'=>$fresh['id'],'access'=>$draft['access'],'request'=>$result['id'],'lab'=>$fresh['lab_id']];
        return 'Заявка на забор создана. Код '.$draft['reference'].'. Её статус доступен в кабинете Dental.';
    }
    return 'Чтобы вызвать курьера, отправьте /pickup.';
}

function acceptPickupBotEvent(PDO $db,string $channel,array $event): string {
    $external=$event['external'];
    $key=hash('sha256',$external.':'.$event['id']);
    $db->beginTransaction();
    try {
        query($db,'SELECT pg_advisory_xact_lock(hashtextextended(?,0))',['pickup-bot:chat:'.$channel.':'.$external]);
        $new=query($db,'INSERT INTO pickup_bot_updates(channel,event_key) VALUES (?,?) ON CONFLICT DO NOTHING',
            [$channel,$key])->rowCount();
        if ($new) {
            $value=trim($event['text']);
            if (preg_match('/^\/start ([a-f0-9]{48})$/D',$value,$start)) {
                $reply=pickupBotLink($db,$channel,$external,$start[1]);
            } else {
                $link=query($db,'SELECT root_id FROM pickup_bot_links WHERE channel=? AND external_id=?',[$channel,$external])->fetch();
                $root=$link['root_id']??null;
                if ($root) lockPickupBotAccount($db,$root);
                $link=$root?query($db,"SELECT draft, draft_expires_at>now() AS valid FROM pickup_bot_links
                    WHERE channel=? AND external_id=? AND root_id=?",[$channel,$external,$root])->fetch():null;
                if (!$link) {
                    $reply='Откройте логистику в кабинете Dental и привяжите этого бота одноразовой ссылкой.';
                } else {
                    $draft=$link['valid']?json_decode($link['draft'],true,16,JSON_THROW_ON_ERROR):[];
                    query($db,'SAVEPOINT pickup_bot_turn');
                    try {
                        $confirming=($draft['step']??'')==='confirm';
                        $reply=pickupBotStep($db,$root,$channel,$draft,$value);
                        if ($confirming&&($draft['step']??'')==='done')
                            query($db,'INSERT INTO pickup_bot_receipts(lab_id,request_id,channel,event_key) VALUES (?,?,?,?)',
                                [$draft['lab'],$draft['request'],$channel,$key]);
                        query($db,"UPDATE pickup_bot_links SET draft=?::jsonb,draft_expires_at=now()+interval '30 minutes'
                            WHERE channel=? AND external_id=? AND root_id=?",
                            [json_encode($draft,JSON_THROW_ON_ERROR),$channel,$external,$root]);
                        query($db,'RELEASE SAVEPOINT pickup_bot_turn');
                    } catch (RequestError $error) {
                        query($db,'ROLLBACK TO SAVEPOINT pickup_bot_turn');
                        $reply=$error->getMessage();
                    }
                }
            }
            query($db,'UPDATE pickup_bot_links SET last_event=? WHERE channel=? AND external_id=?',[$key,$channel,$external]);
            query($db,'UPDATE pickup_bot_updates SET reply=?,reply_context=? WHERE channel=? AND event_key=?',
                [$reply,pickupBotReplyContext($db,$channel,$external)??str_repeat('0',64),$channel,$key]);
        }
        $db->commit();
        return $key;
    } catch (Throwable $failure) {
        $db->rollBack();
        throw $failure;
    }
}
