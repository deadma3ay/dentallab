import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Choice, Field, Problem, Result, date, rub } from './ui'
import { useMutation, useQuery } from './api'

export function BalanceOpening({ batch,csrf,clinics }) {
  const result=useQuery('trial-balance',{batch})
  return <Card className="shadow-none" id="opening-balances">
    <CardHeader>
      <CardTitle>Начальные расчёты с клиниками</CardTitle>
      <CardDescription>Сверяйте каждого плательщика отдельно. В расчёты попадут долг и доступный аванс на конец выбранного дня. Прежние счета и оплаты сохранятся в архиве.</CardDescription>
    </CardHeader>
    <CardContent><Result state={result}>{file=><PayerSelection file={file} clinics={clinics} csrf={csrf} refresh={result.refresh} />}</Result></CardContent>
  </Card>
}

function PayerSelection({ file,clinics,csrf,refresh }) {
  const [key,setKey]=useState('')
  const payer=file.payers.find(p=>p.key===key)??file.payers[0]
  if (!payer) return <p className="text-sm">В пакете нет плательщиков.</p>
  const transferred=file.payers.filter(p=>p.posted).length
  return <div className="space-y-4">
    <div className="flex flex-wrap items-end justify-between gap-3">
      <div className="w-full max-w-xl">
        <Choice label={'Плательщик из пакета № '+file.batch} value={payer.key} onValueChange={setKey}
          options={file.payers.map(p=>[p.key,p.key+' · '+p.name+' · '+rub(p.control)+(p.posted?' · Перенесено':'')])}/>
      </div>
      <p className="text-sm text-muted-foreground">На {date(file.as_of)} · перенесено {transferred} из {file.payers.length}</p>
    </div>
    {payer.posted?<Posted posted={payer.posted} batch={file.batch} />:
      file.reverted_at?<p className="text-sm">Пакет отключён. Перенос недоступен.</p>:
        <Transfer key={payer.key} file={file} payer={payer} clinics={clinics} csrf={csrf} refresh={refresh} />}
  </div>
}

function Posted({ posted,batch }) {
  const today=new Intl.DateTimeFormat('sv-SE',{timeZone:'Asia/Yekaterinburg'}).format(new Date())
  const params=new URLSearchParams({clinic:posted.clinic_id,from:posted.as_of,to:today})
  return <div className="space-y-2 border-t pt-4 text-sm">
    <p className="font-medium">Перенесено в расчёты · {posted.clinic} · {rub(posted.balance)}</p>
    <p className="text-muted-foreground">На конец {date(posted.as_of)} · пакет № {posted.batch_number} · {posted.author} · {date(posted.created_at,true)}</p>
    <p className="break-words">{posted.reason}</p>
    {batch!==posted.batch_number&&<p>Перенос выполнен из другого пакета. Новая копия не меняет подтверждённое сальдо.</p>}
    <div className="flex flex-wrap gap-3">
      <Button variant="outline" asChild><a href={'#/finance/reconciliation?'+params}>Открыть сверку</a></Button>
      <Button variant="outline" asChild><a href={'#/finance/advances?clinic='+posted.clinic_id}>Платежи и авансы</a></Button>
    </div>
  </div>
}

function Transfer({ file,payer,clinics,csrf,refresh }) {
  const [clinic,setClinic]=useState(payer.clinic_id??'')
  const [plan,setPlan]=useState(null)
  const [verified,setVerified]=useState(false)
  const [reason,setReason]=useState('')
  const action=useMutation(csrf)
  const busy=action.pending
  const body={batch:file.batch,key:payer.key,clinic}
  const targets=clinics.filter(c=>!file.payers.some(p=>p.key!==payer.key&&p.clinic_id===c.id))
  const reset=()=>{setPlan(null);setVerified(false);setReason('')}
  const check=()=>{
    reset()
    action.send('trial-balance-preview',body,setPlan)
  }
  return <div className="space-y-4 text-sm">
    <div className="flex flex-wrap items-end gap-3">
      <div className="w-full max-w-xl">
        <Choice label="Клиника Dental для расчётов" disabled={Boolean(payer.clinic_id)||busy} value={clinic}
          onValueChange={id=>{reset();setClinic(id)}} options={targets.map(c=>[c.id,c.name+(c.inn?' · ИНН '+c.inn:'')+' · '+c.id.slice(0,8)])}/>
      </div>
      <Button variant="outline" disabled={!clinic||busy} onClick={check}>Сверить остатки</Button>
    </div>
    {!targets.length&&<p>Добавьте клинику в справочнике. Для каждого плательщика нужна своя карточка.</p>}
    {plan&&<>
      <div className="space-y-2 rounded-lg border p-4">
        <h3 className="font-semibold">{payer.name} → {plan.target.name}</h3>
        <p className="text-muted-foreground">На конец {date(file.as_of)}. Положительная сумма означает долг клиники, отрицательная — аванс.</p>
        <ul className="divide-y">{plan.payer.lines.map(l=><li key={l.external_key} className="flex flex-wrap justify-between gap-2 py-2">
          <span>{l.legacy_number&&'Наряд № '+l.legacy_number+' · '}{l.title}</span>
          <span className="font-medium">{l.balance>0?'Долг ':'Аванс '}{rub(Math.abs(l.balance))}</span>
        </li>)}</ul>
        <dl className="grid gap-3 border-t pt-3 sm:grid-cols-2 lg:grid-cols-4">
          {[['По файлу',payer.control],['В Dental на дату',plan.existing],['После переноса на дату',plan.existing+plan.balance],['Расхождение',plan.difference]].map(([label,sum])=>
            <div key={label}><dt className="text-muted-foreground">{label}</dt><dd className="text-base font-semibold">{rub(sum)}</dd></div>)}
        </dl>
        <p className="pt-2">С учётом последующих движений · сейчас {rub(plan.current)} · после переноса {rub(plan.after)}</p>
      </div>
      {plan.errors.length?<Problem>{plan.errors.join(' ')}</Problem>:<>
        <Field label="Основание переноса" value={reason} maxLength={500} onChange={event=>setReason(event.target.value)} disabled={busy}/>
        <label className="flex cursor-pointer items-start gap-2">
          <Checkbox checked={verified} onCheckedChange={v=>setVerified(v===true)} disabled={busy} className="mt-0.5"/>
          <span>Сверил клинику, дату, долги и авансы. Перенос однократный. Откат пробной копии сохранит эти расчёты. Ввод движений по эту дату включительно закроется.</span>
        </label>
        <Button disabled={busy||!verified||!reason.trim()} onClick={()=>action.send('trial-balance-confirm',
          {...body,reason,verified,version:plan.version},refresh)}>Перенести в расчёты</Button>
      </>}
    </>}
    <Problem>{action.error}</Problem>
  </div>
}
