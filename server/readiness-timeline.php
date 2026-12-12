<?php
declare(strict_types=1);

// A missing prerequisite is a valid result of a provisional estimate.
final class ReadinessPending extends RuntimeException {}

function readinessTime(int $stamp): DateTimeImmutable {
    return (new DateTimeImmutable('@'.$stamp))->setTimezone(new DateTimeZone(PRODUCTION_ZONE));
}

function readinessLocal(int $stamp): string {
    return readinessTime($stamp)->format('Y-m-d\TH:i');
}

// Shift intervals are half-open. An individual rota replaces the default rota
// and is intersected with opening hours. A step needs one continuous slot.
final class ReadinessTimeline {
    private array $weekly=[];
    private array $closed=[];
    private array $free=[];
    private array $crew=[];
    private array $used=[];
    private array $permits=[];

    public function __construct(private int $now,array $calendar,array $staff,array $rates) {
        foreach ($calendar['weekly'] as $shift)
            foreach ($shift['days'] as $day) $this->weekly[$shift['tech']][$day][]=[$shift['start'],$shift['end']];
        foreach ($calendar['closures'] as $holiday) $this->closed[$holiday['tech']][]=$holiday;
        foreach ($staff as $key) $this->crew[$key]=true;
        foreach ($rates as $rate)
            $this->permits[$rate['work_code_id']][$rate['technician_id']][]=$rate;
    }

    private function slots(string $who): array {
        $slots=[];
        $day=readinessTime($this->now)->setTime(0,0);
        $closures=array_merge($this->closed['']??[],$this->closed[$who]??[]);
        for ($i=0;$i<READINESS_DAYS;$i++,$day=$day->modify('+1 day')) {
            $date=$day->format('Y-m-d');
            foreach ($closures as $range) if ($range['from']<=$date&&$range['until']>=$date) continue 2;
            $dow=(int)$day->format('N');
            $open=$this->weekly[''][$dow]??[];
            $personal=isset($this->weekly[$who])?($this->weekly[$who][$dow]??[]):[['00:00','23:59']];
            foreach ($open as [$a,$b]) foreach ($personal as [$c,$d]) {
                $start=max($a,$c);
                $end=min($b,$d);
                if ($start<$end) $slots[]=[$day->modify($start)->getTimestamp(),$day->modify($end)->getTimestamp(),$date];
            }
        }
        sort($slots);
        return $slots;
    }

    public function delivery(int $ready,array $branch,int $minutes): ?int {
        foreach ($this->slots('dispatch') as [$from,$to,$day]) {
            $start=readinessTime($from)->modify($branch['opens_at'])->getTimestamp();
            $end=readinessTime($from)->modify($branch['closes_at'])->getTimestamp();
            $depart=max($from,$ready,$start-$minutes*60);
            $arrival=$depart+$minutes*60;
            if ($depart<$to&&$arrival<$end) return $arrival;
        }
        return null;
    }

    private function authorized(string $code,string $who,string $date): bool {
        foreach ($this->permits[$code][$who]??[] as $rate)
            if ($rate['valid_from']<=$date) return (bool)$rate['allowed'];
        return false;
    }

    public function place(?string $tech,?string $code,int $minutes,int $after,bool $existing=false): array {
        if ($minutes<1) throw new ReadinessPending('Не указан норматив операции.');
        $candidates=$tech!==null?[$tech]:array_keys($this->permits[$code]??[]);
        $best=null;
        $permitted=false;
        foreach ($candidates as $who) {
            if ($who!=='qc'&&!isset($this->crew[$who])) continue;
            $this->free[$who]??=$this->slots($who);
            if (!$code) $permitted=true;
            foreach ($this->free[$who] as $idx=>[$from,$to,$day]) {
                if ($code&&!$this->authorized($code,$who,$day)) continue;
                $permitted=true;
                $start=max($this->now,$after,$from);
                $end=$start+$minutes*60;
                if ($end>$to) continue;
                $option=[$end,$this->used[$who]??0,$who,$start,$idx];
                if (!$best||$option<$best) $best=$option;
                break;
            }
        }
        if (!$best) {
            $prefix=$existing?'В очереди есть операция. ':'';
            throw new ReadinessPending($prefix.(!$permitted?'Нужен действующий техник с допуском и сменой.':
                'В ближайшие '.READINESS_DAYS.' дней нет свободного окна на '.$minutes.' мин.'));
        }
        [$end,$load,$who,$start,$idx]=$best;
        [$from,$to,$day]=$this->free[$who][$idx];
        $remaining=[];
        if ($from<$start) $remaining[]=[$from,$start,$day];
        if ($end<$to) $remaining[]=[$end,$to,$day];
        array_splice($this->free[$who],$idx,1,$remaining);
        $this->used[$who]=$load+$minutes;
        return [$start,$end];
    }
}
