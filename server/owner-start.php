<?php
declare(strict_types=1);

function ownerStart(PDO $db,array $user): array {
    owner($user);
    $scope=[$user['lab_id']];
    $profile=query($db,'SELECT name,time_zone AS timezone,zone_revision FROM labs WHERE id=?',$scope)->fetch();
    $clinics=query($db,'SELECT c.id,c.name,c.inn,
        EXISTS(SELECT 1 FROM clinic_branches b WHERE b.lab_id=c.lab_id AND b.clinic_id=c.id AND b.active) AS branch,
        EXISTS(SELECT 1 FROM clinic_doctors d WHERE d.lab_id=c.lab_id AND d.clinic_id=c.id AND d.active) AS doctor
        FROM clinics c WHERE c.lab_id=? ORDER BY c.name,c.id',$scope)->fetchAll();
    $item=query($db,"SELECT id FROM catalog_items WHERE lab_id=? AND active
        ORDER BY (price>0 AND production_template<>'[]'::jsonb AND
            NOT production_template @> '[{\"billing_included\":false}]'::jsonb) DESC,price>0 DESC,name,id LIMIT 1",$scope)->fetchColumn();
    return $profile+['zones'=>labZoneChoices(),'zone_lock'=>labZoneLock($db,$scope[0]),'clinics'=>$clinics,'catalog_id'=>$item?:null];
}

// No draft, idempotency record, sequence, reservation, message or accounting entry.
// Use the regular quote and composition rules inside one consistent read-only snapshot.
function previewPracticeOrder(PDO $db,array $user,array $data): array {
    owner($user);
    $db->beginTransaction();
    try {
        $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        requireValue(journalEnabled($db,$user),'Журнал недоступен.',403);
        $lab=$user['lab_id'];
        $clinic=id($data['clinic']??null);
        $branch=selectClinicBranch($db,$lab,$clinic,id($data['branch']??null));
        [$first,,$items,$units,$inputs]=journalComposition($db,$user,[
            'clinic'=>$clinic,'doctor_id'=>$data['doctor_id']??null,'works'=>$data['works']??null
        ],'self');
        $lines=$stock=$batches=$templates=$tasks=[];
        $total=$minutes=0;
        foreach ($items as $i=>$item) {
            $rate=$units[$i]['rate'];
            $line=orderLine($db,$user,$clinic,$item);
            $amount=$rate['price']*$line[4]+($rate['adjustment']??0);
            $total+=$amount;
            $lines[]=['name'=>$line[0],'teeth'=>$line[1],'quantity'=>$line[4],'unit'=>$rate['unit'],
                'amount'=>$amount,'source'=>$rate['source'],'adjustment'=>$rate['adjustment']??0,'input'=>$inputs[$i]];
            $steps=$templates[$line[6]]??=json_decode(query($db,
                'SELECT production_template FROM catalog_items WHERE lab_id=? AND id=? AND active',
                [$lab,$line[6]])->fetchColumn(),true,8,JSON_THROW_ON_ERROR);
            foreach ($steps as $step) {
                $shared=($step['work_basis']??null)==='order';
                if ($shared) {
                    $code=$step['work_code_id'];
                    if (isset($batches[$code])) {
                        requireValue($batches[$code]==$step,'Сверьте норматив и исполнителя общей подготовки в шаблонах.',409);
                        continue;
                    }
                    $batches[$code]=$step;
                }
                $factor=$shared?1:$line[4];
                if (!empty($step['outsourced'])) {
                    $tasks[]=['position'=>$i+1,'name'=>$step['name'],'days'=>intdiv($step['minutes'],1440),'minutes'=>0];
                    continue;
                }
                $duration=$step['minutes']*$factor;
                $tasks[]=['position'=>$shared?0:$i+1,'name'=>$step['name'],'minutes'=>$duration];
                $minutes+=$duration;
                estimateStepStock($db,$lab,$stock,$step,$factor);
            }
        }
        return ['branch'=>$branch['name'],'lines'=>$lines,'total'=>$total,'tasks'=>$tasks,
            'minutes'=>$minutes,'materials'=>array_values($stock),'accrual_basis'=>$first['accrual_basis']];
    } finally {
        $db->rollBack();
    }
}
