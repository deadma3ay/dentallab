<?php
declare(strict_types=1);
require __DIR__ . '/core.php';

if (PHP_SAPI !== 'cli') exit(1);
$db = db();
switch ($argv[1] ?? '') {
    case 'migrate':
        $db->beginTransaction();
        $db->exec(file_get_contents(__DIR__ . '/schema.sql'));
        $db->commit();
        echo "Schema ready\n";
        break;
    case 'invite':
        echo newToken($db) . PHP_EOL;
        break;
    case 'backup':
        $config = databaseSettings();
        if (!isset($config['host'],$config['database'])) throw new RuntimeException('Backup requires explicit database host and name.');
        $dir = __DIR__ . '/private/backups';
        umask(0077);
        if (!is_dir($dir) && !mkdir($dir,0700,true)) throw new RuntimeException('Cannot create backup directory.');
        $archive = "$dir/dental-" . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.dump';
        $job = proc_open(['pg_dump','--no-password','--format=custom','--host',$config['host'],
            '--username',$config['user'],'--dbname',$config['database'],'--file',$archive],
            [STDIN,STDOUT,STDERR],$pipes,null,['PATH'=>getenv('PATH'),'PGPASSWORD'=>$config['password']]);
        if (!is_resource($job) || proc_close($job)!==0) throw new RuntimeException('Database backup did not complete.');
        $check = proc_open(['pg_restore','--list',$archive],[STDIN,['file','/dev/null','w'],STDERR],$pipes);
        if (!is_resource($check) || proc_close($check)!==0) throw new RuntimeException('Archive verification failed.');
        echo basename($archive) . ' ' . filesize($archive) . ' bytes' . PHP_EOL;
        break;
    default:
        fwrite(STDERR,"Usage: php admin.php migrate|invite|backup\n");
        exit(1);
}
