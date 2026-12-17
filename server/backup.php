<?php
declare(strict_types=1);

function backupDirectory(): string {
    umask(0077);
    $dir=__DIR__.'/private/backups';
    if (!is_dir($dir)&&!mkdir($dir,0700,true)) throw new RuntimeException('Cannot create backup directory.');
    return $dir;
}

function backupName(): string {
    return 'dental-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(6));
}

function backupRun(array $command,?array $environment=null): void {
    $process=proc_open($command,[STDIN,['file','/dev/null','w'],STDERR],$pipes,null,$environment);
    if (!is_resource($process)||proc_close($process)!==0) throw new RuntimeException($command[0].' failed.');
}

function backupDatabase(string $archive,?string $snapshot=null): void {
    $config=databaseSettings();
    if (!isset($config['host'],$config['database'])) throw new RuntimeException('Backup requires explicit database host and name.');
    $command=['pg_dump','--no-password','--format=custom','--host',$config['host'],
        '--username',$config['user'],'--dbname',$config['database'],'--file',$archive];
    if ($snapshot!==null) $command[]='--snapshot='.$snapshot;
    backupRun($command,['PATH'=>getenv('PATH'),'PGPASSWORD'=>$config['password']]);
}

function backupCadEntry(array $row): string {
    $uuid='[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}';
    if (!is_string($row['lab_id']??null)||!is_string($row['id']??null)||
        preg_match("~^$uuid/$uuid$~D",$row['lab_id'].'/'.$row['id'])!==1||
        !is_string($row['sha256']??null)||preg_match('/^[a-f0-9]{64}$/D',$row['sha256'])!==1||
        !is_int($row['bytes']??null)||$row['bytes']<1||$row['bytes']>104857600) {
        throw new RuntimeException('Invalid CAD file metadata.');
    }
    return 'cad/'.$row['lab_id'].'/'.$row['id'];
}

function verifyBackupFile(string $dir,string $relative,array $file): void {
    $path=$dir.'/'.$relative;
    if (is_link($path)||!is_file($path)||realpath($path)!==$path||
        filesize($path)!==$file['bytes']||hash_file('sha256',$path)!==$file['sha256']) {
        throw new RuntimeException('Backup file is missing or differs from its manifest: '.$relative);
    }
}

function verifyBackupBundle(string $bundle): int {
    $dir=realpath($bundle);
    if ($dir===false||!is_dir($dir)) throw new RuntimeException('Backup bundle not found.');
    if (is_link($dir.'/manifest.json')||!is_file($dir.'/manifest.json')) throw new RuntimeException('Backup manifest not found.');
    $manifest=json_decode(file_get_contents($dir.'/manifest.json'),true,8,JSON_THROW_ON_ERROR);
    $database=$manifest['database']??null;
    $files=$manifest['cad']??null;
    if (($manifest['format']??null)!==1||!is_array($files)||!array_is_list($files)||
        !is_int($database['bytes']??null)||$database['bytes']<1||
        !is_string($database['sha256']??null)||preg_match('/^[a-f0-9]{64}$/D',$database['sha256'])!==1) {
        throw new RuntimeException('Invalid backup manifest.');
    }
    verifyBackupFile($dir,'database.dump',$database);
    $expected=['database.dump'=>true,'manifest.json'=>true];
    foreach($files as $file) {
        $relative=backupCadEntry($file);
        if (isset($expected[$relative])) throw new RuntimeException('Duplicate backup file in manifest.');
        verifyBackupFile($dir,$relative,$file);
        $expected[$relative]=true;
    }
    $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS));
    foreach($iterator as $entry) {
        if (!isset($expected[substr($entry->getPathname(),strlen($dir)+1)])) throw new RuntimeException('Unexpected file in backup bundle.');
    }
    backupRun(['pg_restore','--file','/dev/null',$dir.'/database.dump']);
    return count($files);
}

function createBackupBundle(PDO $db): array {
    $root=backupDirectory().'/'.backupName();
    $stage=$root.'.pending';
    if (!mkdir($stage,0700)) throw new RuntimeException('Cannot stage backup bundle.');
    try {
        $db->beginTransaction();
        $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
        $snapshot=query($db,'SELECT pg_export_snapshot()')->fetchColumn();
        $files=query($db,'SELECT lab_id,id,bytes,sha256 FROM cad_versions ORDER BY lab_id,id')->fetchAll();
        backupDatabase($stage.'/database.dump',$snapshot);
        // A committed CAD version keeps the same file for its lifetime.
        $db->commit();

        $storage=realpath(__DIR__.'/private');
        foreach($files as &$file) {
            $file['bytes']=(int)$file['bytes'];
            $relative=backupCadEntry($file);
            verifyBackupFile($storage,$relative,$file);
            $folder=dirname($stage.'/'.$relative);
            if (!is_dir($folder)&&!mkdir($folder,0700,true)) throw new RuntimeException('Cannot stage CAD files.');
            if (!copy($storage.'/'.$relative,$stage.'/'.$relative)) throw new RuntimeException('Cannot copy the CAD file.');
        }
        unset($file);
        $dump=$stage.'/database.dump';
        $manifest=['format'=>1,'created_at'=>gmdate(DATE_ATOM),
            'database'=>['bytes'=>filesize($dump),'sha256'=>hash_file('sha256',$dump)],'cad'=>$files];
        if (file_put_contents($stage.'/manifest.json',json_encode($manifest,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT))===false) {
            throw new RuntimeException('Cannot write the backup manifest.');
        }
        $count=verifyBackupBundle($stage);
        if (!rename($stage,$root)) throw new RuntimeException('Cannot finalize backup bundle.');
        return ['name'=>basename($root),'cad'=>$count];
    } catch (Throwable $failure) {
        if ($db->inTransaction()) $db->rollBack();
        $entries=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stage,FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach($entries as $entry) {
            if ($entry->isDir()&&!$entry->isLink()) rmdir($entry->getPathname());
            else unlink($entry->getPathname());
        }
        rmdir($stage);
        throw $failure;
    }
}
