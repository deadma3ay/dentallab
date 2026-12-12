<?php
declare(strict_types=1);

const CAD_SIGNATURE_DAYS=14;

function cadSignatureHeader(string $path,int $now): ?array {
    if (!is_file($path)||!is_readable($path)||filesize($path)<=512) return null;
    $raw=@file_get_contents($path,false,null,0,512);
    if (!is_string($raw)||strlen($raw)!==512) return null;
    $parts=explode(':',trim($raw));
    if (count($parts)!==9||$parts[0]!=='ClamAV-VDB'||!preg_match('/^[1-9]\d{0,9}$/D',$parts[2])
        ||!preg_match('/^[1-9]\d{8,9}$/D',$parts[8])||(int)$parts[8]>$now+300) return null;
    return ['version'=>(int)$parts[2],'published'=>(int)$parts[8]];
}

function cadLocalScanner(?array $settings,int $now): array {
    $missing=[null,null];
    if (!$settings||!function_exists('proc_open')||!is_executable('/usr/bin/timeout')) return $missing;
    foreach (['binary','certs','library_path','database'] as $name)
        if (!is_string($settings[$name]??null)||$settings[$name]==='') return $missing;
    if (!is_executable($settings['binary'])||!is_dir($settings['certs'])||!is_dir($settings['library_path'])) return $missing;
    foreach (['main','daily'] as $name) {
        $base=rtrim($settings['database'],'/').'/'.$name;
        $matches=array_values(array_filter([$base.'.cld',$base.'.cvd'],'is_file'));
        if (count($matches)!==1||!($header=cadSignatureHeader($matches[0],$now))) return $missing;
    }
    $expiry=$header['published']+CAD_SIGNATURE_DAYS*86400;
    return [$now<$expiry?$settings:null,$header+['expiry'=>$expiry]];
}

function cadLocalState(): array {
    $path=__DIR__.'/private/cad-scanner.ini';
    $config=is_file($path)?@parse_ini_file($path):null;
    return cadLocalScanner($config?:null,time());
}

function cadScannerConfig(): ?array {
    return cadLocalState()[0];
}

function cadUpdateRecord(): array {
    $path=cadPrivatePath().'/updates.json';
    if (!is_file($path)) return [];
    $data=json_decode((string)@file_get_contents($path,false,null,0,8192),true);
    return is_array($data)?$data:[];
}

function cadUpdateOnActivity(): bool {
    return is_file(dirname(__DIR__).'/tooling/clamav/on-activity');
}

function cadHealth(array $local,array $record,bool $activity,int $now): array {
    [$config,$header]=$local;
    $start=(int)($record['started']??0);
    $last=(int)($record['checked']??0);
    $state=$record['result']??null;
    $running=$state==='running'&&$start>0&&$start<=$now&&$now-$start<780;
    $ok=$last>0&&$last<=$now&&($record['version']??0)===($header['version']??null)
        &&($record['released']??0)===($header['published']??null);
    $issue=match(true) {
        !$header=>'unavailable',
        !$config=>'expired',
        $header['expiry']-$now<=3*86400=>'expiring',
        $state==='failed'||($state==='running'&&!$running)=>'failed',
        !$running&&(!$ok||$now-$last>2*86400)=>'overdue',
        $now-$header['published']>3*86400=>'old',
        default=>null,
    };
    $date=static fn($time)=>$time?gmdate('c',$time):null;
    return ['available'=>$config!==null,'issue'=>$issue,'running'=>$running,'activity'=>$activity,
        'version'=>$header['version']??null,'published'=>$date($header['published']??null),
        'expiry'=>$date($header['expiry']??null),'attempted'=>$date($start),
        'checked'=>$ok?$date($last):null,'installed'=>$date($record['installed']??null),
        'source'=>$ok&&in_array($record['channel']??null,['freshclam','image'],true)?$record['channel']:null];
}

function cadStatus(): array {
    return cadHealth(cadLocalState(),cadUpdateRecord(),cadUpdateOnActivity(),time());
}

// The hosting panel can run the same program on a timer. Both paths use one daily lock.
function cadScheduleCheck(): void {
    if (!cadUpdateOnActivity()||!function_exists('proc_open')||!is_executable('/usr/bin/setsid')) return;
    if (time()<(int)(cadUpdateRecord()['started']??0)+86400) return;
    $lock=@fopen(cadPrivatePath().'/dispatch.lock','c+');
    if (!$lock) return;
    try {
        if (!flock($lock,LOCK_EX|LOCK_NB)) return;
        $now=time();
        if ((int)stream_get_contents($lock)+900>$now||$now<(int)(cadUpdateRecord()['started']??0)+86400) return;
        rewind($lock);
        ftruncate($lock,0);
        fwrite($lock,(string)$now);
        fflush($lock);
        $null=['file','/dev/null','w'];
        $job=@proc_open(['/usr/bin/setsid','-f','/bin/sh','scripts/update-cad-signatures.sh','--activity'],
            [0=>['file','/dev/null','r'],1=>$null,2=>$null],$pipes,dirname(__DIR__),['PATH'=>'/usr/bin:/bin','LC_ALL'=>'C']);
        if (is_resource($job)) proc_close($job);
    } finally { fclose($lock); }
}
