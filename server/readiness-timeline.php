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
    private array $equipment=[];

    public function __construct(private int $now,array $calendar,array $staff,array $rates) {
        foreach ($calendar['weekly'] as $shift)
            foreach ($shift['days'] as $day) $this->weekly[$shift['tech']][$day][]=[$shift['start'],$shift['end']];
        foreach ($calendar['closures'] as $holiday) $this->closed[$holiday['tech']][]=$holiday;
        foreach ($calendar['rules']??[] as $rule) {
            $name=mb_strtolower(trim($rule['station']));
            if ($name!=='') $this->equipment[$rule['code']]='station:'.$name;
        }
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
        $this->free['dispatch']??=$this->slots('dispatch');
        foreach ($this->free['dispatch'] as [$from,$to,$day]) {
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

    public function eligible(string $code): array {
        $today=readinessTime($this->now)->format('Y-m-d');
        return array_values(array_filter(array_keys($this->permits[$code]??[]),
            fn($who)=>isset($this->crew[$who])&&$this->authorized($code,$who,$today)));
    }

    // Only the projection consumes these slots. No technicians or machines are
    // booked by an estimate. Different codes can share the same physical station.
    public function options(?string $tech,?string $code,int $minutes,int $after,?string $pinned=null): array {
        $candidates=$tech!==null?[$tech]:($code?$this->eligible($code):[]);
        $station=$pinned!==null?($pinned===''?null:'station:'.mb_strtolower(trim($pinned))):($this->equipment[$code??'']??null);
        if ($station) $this->free[$station]??=$this->slots($station);
        $options=[];
        foreach ($candidates as $who) {
            if ($who!=='qc'&&!isset($this->crew[$who])) continue;
            $this->free[$who]??=$this->slots($who);
            $machineIndex=0;
            $delayed=false;
            foreach ($this->free[$who] as $idx=>[$from,$to,$day]) {
                if ($code&&!$this->authorized($code,$who,$day)) continue;
                $start=max($this->now,$after,$from);
                if ($start+$minutes*60>$to) continue;
                if ($station) {
                    $found=false;
                    while (isset($this->free[$station][$machineIndex])) {
                        [$left,$right]=$this->free[$station][$machineIndex];
                        if ($right<=$start) {$machineIndex++;continue;}
                        if ($left>=$to) break;
                        $joint=max($left,$start);
                        if ($joint+$minutes*60<=min($right,$to)) {
                            $found=true;
                            $delayed=$delayed||$start!==$joint;
                            $start=$joint;
                            break;
                        }
                        if ($right>=$to) break;
                        $machineIndex++;
                    }
                    if (!$found) {$delayed=true;continue;}
                }
                $options[]=[$start+$minutes*60,$this->used[$who]??0,$who,$start,$idx,$station,$machineIndex,$delayed];
                break;
            }
        }
        sort($options);
        return $options;
    }

    private function occupy(string $resource,int $idx,int $start,int $end): void {
        [$from,$to,$day]=$this->free[$resource][$idx];
        $remaining=[];
        if ($from<$start) $remaining[]=[$from,$start,$day];
        if ($end<$to) $remaining[]=[$end,$to,$day];
        array_splice($this->free[$resource],$idx,1,$remaining);
    }

    public function place(?string $tech,?string $code,int $minutes,int $after,bool $existing=false,?string $pinned=null): array {
        if ($minutes<1) throw new ReadinessPending('Не указан норматив операции.');
        $best=$this->options($tech,$code,$minutes,$after,$pinned)[0]??null;
        if (!$best) {
            $prefix=$existing?'В очереди есть операция. ':'';
            $permitted=$tech==='qc'||($tech!==null&&isset($this->crew[$tech]))||($code&&$this->eligible($code));
            throw new ReadinessPending($prefix.(!$permitted?'Нужен действующий техник с допуском и сменой.':
                'В ближайшие '.READINESS_DAYS.' дней нет свободного окна на '.$minutes.' мин.'.
                ($code&&isset($this->equipment[$code])?' Проверьте занятость оборудования.':'')));
        }
        [$end,$load,$who,$start,$idx,$station,$slot,$delayed]=$best;
        $this->occupy($who,$idx,$start,$end);
        if ($station) $this->occupy($station,$slot,$start,$end);
        $this->used[$who]=$load+$minutes;
        return [$start,$end,$who,$load,$delayed];
    }
}
