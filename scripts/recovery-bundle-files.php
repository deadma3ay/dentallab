<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit(1);
require __DIR__.'/../server/backup.php';

[$script,$source,$target,$lab,$metadata]=$argv;
$source=realpath($source);
$target=realpath($target);
if (!$source||!$target||!is_file($target.'/database.dump'))
    throw new RuntimeException('Invalid recovery paths.');

$data=json_decode(file_get_contents($metadata),true,8,JSON_THROW_ON_ERROR);
$original=json_decode(file_get_contents($source.'/manifest.json'),true,8,JSON_THROW_ON_ERROR);
$catalog=[];
foreach ($original['cad'] as $entry) $catalog[backupCadEntry($entry)]=$entry;
foreach ($data as $entry) {
    if ($entry['lab_id']!==$lab) throw new RuntimeException('Unexpected laboratory in the recovery database.');
    $relative=backupCadEntry($entry);
    if (($catalog[$relative]??null)!=$entry) throw new RuntimeException('Recovered CAD metadata does not match the archive.');
    verifyBackupFile($source,$relative,$entry);
    $directory=dirname($target.'/'.$relative);
    if (!is_dir($directory)&&!mkdir($directory,0700,true)) throw new RuntimeException('Cannot stage recovered CAD files.');
    if (!copy($source.'/'.$relative,$target.'/'.$relative)) throw new RuntimeException('Cannot recover the CAD file.');
}
$dump=$target.'/database.dump';
$manifest=['format'=>1,'created_at'=>gmdate(DATE_ATOM),'source_created_at'=>$original['created_at']??null,
    'lab_id'=>$lab,'access'=>'disabled-isolated-recovery',
    'database'=>['bytes'=>filesize($dump),'sha256'=>hash_file('sha256',$dump)],'cad'=>$data];
if (file_put_contents($target.'/manifest.json',json_encode($manifest,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT))===false)
    throw new RuntimeException('Cannot write the recovery manifest.');
printf("Verified lab recovery bundle (%d CAD files)\n",verifyBackupBundle($target));
