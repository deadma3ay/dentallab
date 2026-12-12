<?php
declare(strict_types=1);
require __DIR__ . '/core.php';
require __DIR__ . '/backup.php';
require __DIR__ . '/support.php';
require __DIR__ . '/notifications.php';

if (PHP_SAPI !== 'cli') exit(1);
switch ($argv[1] ?? '') {
    case 'journal':
    case 'viewer':
        $column=$argv[1]==='journal'?'journal_enabled':'viewer_enabled';
        $flag=match($argv[3]??'') {'on'=>'true','off'=>'false',default=>throw new InvalidArgumentException('journal|viewer LAB_UUID on|off')};
        if (!query(db(),"UPDATE labs SET $column=? WHERE id=? RETURNING id",[$flag,id($argv[2]??null)])->fetchColumn())
            throw new RuntimeException('Лаборатория не найдена.');
        echo $argv[1]." ".$argv[3].PHP_EOL;
        break;
    case 'migrate':
        $db = db();
        $db->beginTransaction();
        $db->exec(file_get_contents(__DIR__ . '/schema.sql'));
        $db->commit();
        echo "Schema ready\n";
        break;
    case 'invite':
        echo newToken(db()) . PHP_EOL;
        break;
    case 'support-grant':
    case 'support-revoke':
        try {
            setSupportAccess(db(),$argv[2]??'',$argv[1]==='support-grant');
            echo "Support access updated\n";
        } catch (RequestError $error) {
            fwrite(STDERR,$error->getMessage().PHP_EOL);
            exit(1);
        }
        break;
    case 'support-audit':
        echo json_encode(query(db(),'SELECT operator_id,ticket_id,action,occurred_at FROM support_audit ORDER BY id DESC LIMIT 100')
            ->fetchAll(),JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT).PHP_EOL;
        break;
    case 'subscription-plan':
    case 'subscription-payment':
    case 'subscription-renewal-failed':
        try {
            $db=db();
            if ($argv[1]==='subscription-plan') {
                $price=money($argv[2]??null);
                $trial=countValue($argv[3]??null,180);
                $billing=countValue($argv[4]??null,366);
                $grace=$argv[5]??null;
                requireValue($price>0&&is_string($grace)&&ctype_digit($grace)&&(int)$grace<=30,
                    'Укажите положительную цену и льготный период от 0 до 30 дней.');
                $result=query($db,'UPDATE subscription_plan SET price=?,trial_days=?,billing_days=?,grace_days=?
                    WHERE singleton RETURNING price,trial_days,billing_days,grace_days',[$price,$trial,$billing,$grace])->fetch();
            } else {
                $result=recordSubscriptionEvent($db,$argv[2]??'',
                    $argv[1]==='subscription-payment'?'payment':'renewal_failed',$argv[3]??'',$argv[4]??null);
            }
            echo json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL;
        } catch (RequestError $error) {
            fwrite(STDERR,$error->getMessage().PHP_EOL);
            exit(1);
        }
        break;
    case 'backup':
        $archive=backupDirectory().'/'.backupName().'.dump';
        $temporary=$archive.'.pending';
        try {
            backupDatabase($temporary);
            backupRun(['pg_restore','--list',$temporary]);
            if (!rename($temporary,$archive)) throw new RuntimeException('Cannot finalize backup.');
        } finally {
            if (is_file($temporary)) unlink($temporary);
        }
        echo basename($archive) . ' ' . filesize($archive) . ' bytes' . PHP_EOL;
        break;
    case 'backup-bundle':
        $bundle=createBackupBundle(db());
        printf("%s (%d CAD files)\n",$bundle['name'],$bundle['cad']);
        break;
    case 'verify-bundle':
        printf("Backup verified (%d CAD files)\n",verifyBackupBundle($argv[2]??''));
        break;
    default:
        fwrite(STDERR,"Usage: php admin.php migrate|invite|backup|backup-bundle|verify-bundle <directory>|support-grant <email>|support-revoke <email>|support-audit\n"
            ."  subscription-plan <price-rub> <trial-days> <billing-days> <grace-days>\n"
            ."  subscription-payment <lab-id> <payment-reference> <amount-rub>\n"
            ."  subscription-renewal-failed <lab-id> <attempt-reference> <cycle-payment-reference>\n");
        exit(1);
}
