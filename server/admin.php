<?php
declare(strict_types=1);
require __DIR__ . '/core.php';
require __DIR__ . '/backup.php';
require __DIR__ . '/support.php';

if (PHP_SAPI !== 'cli') exit(1);
switch ($argv[1] ?? '') {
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
        fwrite(STDERR,"Usage: php admin.php migrate|invite|backup|backup-bundle|verify-bundle <directory>|support-grant <email>|support-revoke <email>|support-audit\n");
        exit(1);
}
