<?php
declare(strict_types=1);

require __DIR__.'/../server/core.php';
require __DIR__.'/../server/production-pause.php';

// Supply an explicit "now" for the calculation only. No application records are touched.
$db=db();
$seconds=str_replace('statement_timestamp()','v.wall',ACTIVE_TASK_SECONDS);
$sql="WITH ticks AS (
    SELECT '2026-12-01 07:00:00+05'::timestamptz AS zero, interval '1 hour' AS prior
), cases(label,wall,job_stop,order_stop,order_lost,at_job_stop,excluded,want) AS (VALUES
    ('running',20,NULL::integer,NULL::integer,0,NULL::integer,0,20),
    ('waiting for four hours',260,20,NULL,0,0,0,20),
    ('order freezes during wait',190,20,50,0,0,0,20),
    ('order resumes first',260,20,NULL,120,0,0,20),
    ('20 + wait 240 + 10',270,NULL,NULL,0,NULL,240,30),
    ('two hours of overlap',270,NULL,NULL,120,NULL,120,30),
    ('multiple waits and order hold',285,NULL,NULL,135,NULL,120,30),
    ('order held before task pause',300,50,NULL,150,30,0,20),
    ('whole order only',300,NULL,20,0,NULL,0,20)
)
SELECT c.label,c.want,($seconds)/60 AS minutes FROM cases c CROSS JOIN ticks d
CROSS JOIN LATERAL (SELECT d.zero+c.wall*interval '1 minute' AS wall) v
CROSS JOIN LATERAL (SELECT d.zero AS started_at,d.prior AS order_pause_offset) t
CROSS JOIN LATERAL (SELECT d.zero+c.job_stop*interval '1 minute' AS paused_at,
    d.prior+c.at_job_stop*interval '1 minute' AS order_offset,c.excluded*interval '1 minute' AS excluded) p
CROSS JOIN LATERAL (SELECT d.zero+c.order_stop*interval '1 minute' AS production_paused_at,
    d.prior+c.order_lost*interval '1 minute' AS production_pause_total) o";
$rows=$db->query($sql)->fetchAll();
if (count($rows)!==9) throw new RuntimeException('Unexpected fixture count');
foreach ($rows as $row) {
    if ((float)$row['minutes']!==(float)$row['want']) throw new RuntimeException($row['label']);
}
echo "OK 9 timer cases · 20 + 240 idle + 10 = 30 minutes, overlaps counted once\n";
