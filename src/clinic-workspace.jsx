import { useState } from 'react'
import { Pencil, Plus, RefreshCw } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { useMutation, useQuery } from './api'
import { ClinicSections, clinicPath } from './clinic-sections'
import { Documents, InvoiceTotals } from './document-register'
import { PartySummary } from './document-preview'
import { Inbox } from './inbox'
import { ClinicChat } from './clinic-chat'
import { Orders } from './orders'
import { PartyEditor } from './party-editor'
import { Heading, Result } from './ui'

const sectionTitles={overview:'Обзор',orders:'Заказы',messages:'Сообщения',documents:'Документы',finance:'Финансы'}

export function ClinicWorkspace({ id,mode,params,user,csrf,refreshCount }) {
  const owner=user.role==='owner'
  const section=Object.hasOwn(sectionTitles,mode)&&(mode!=='finance'||owner)?mode:'overview'
  const info=useQuery(section==='overview'?'clinic-overview':'clinic-info',{clinic:id})
  const [inboxVersion,setInboxVersion]=useState(0)
  const back=clinicPath(id,section)
  const ordersChat=params.get('thread')==='orders'
  const newPath='/new?'+new URLSearchParams({clinic:id,from:back})
  return <Result state={info}>{data=><>
    <Heading title={(data.party??data).name} description={sectionTitles[section]} back="#/clinics">
      {section==='orders'&&<Button asChild><a href={'#/orders'+newPath}><Plus />Создать заказ</a></Button>}
      {section==='documents'&&<Button asChild><a href={'#/documents'+newPath}><Plus />Создать документ</a></Button>}
      {section==='finance'&&<Button variant="outline" asChild><a href={'#/finance/reconciliation?'+new URLSearchParams({clinic:id})}>Сверка расчётов</a></Button>}
      {section==='finance'&&<Button variant="outline" asChild><a href={'#/finance/advances?'+new URLSearchParams({clinic:id})}>Платежи и авансы</a></Button>}
      {section==='messages'&&ordersChat&&<Button variant="outline" onClick={()=>setInboxVersion(value=>value+1)}><RefreshCw />Обновить</Button>}
    </Heading>
    <ClinicSections id={id} current={section} owner={owner} />
    {section==='overview'&&<Overview data={data} csrf={csrf} refresh={info.refresh} />}
    {section==='orders'&&<Orders clinic={id} params={params} />}
    {section==='messages'&&<>
      <nav className="mb-4 flex gap-2" aria-label="Тип переписки">
        <Button asChild variant={ordersChat?'outline':'secondary'}><a href={back}>Общий чат</a></Button>
        <Button asChild variant={ordersChat?'secondary':'outline'}><a href={back+'&thread=orders'}>По заказам</a></Button>
      </nav>
      {ordersChat?<Inbox key={inboxVersion} clinic={id} />:
        <ClinicChat clinic={id} csrf={csrf} user={user} returnTo={back} refreshCount={refreshCount} />}
    </>}
    {['documents','finance'].includes(section)&&<Documents user={user} clinic={id} params={params} finance={section==='finance'} />}
  </>}</Result>
}

function Overview({ data,csrf,refresh }) {
  const [open,setOpen]=useState(false)
  const mutation=useMutation(csrf)
  const {party,orders,totals}=data
  const ordersPath=clinicPath(party.id,'orders')
  const indicators=[['Активные заказы',orders.active,'active'],['В производстве',orders.production,'work'],
    ['Готовы',orders.ready,'ready'],['Просрочены',orders.overdue,'overdue']]
  return <>
    <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
      {indicators.map(([label,count,status])=><Card key={status} className="gap-1 py-0 shadow-none">
        <a className="block rounded-xl p-4 hover:bg-muted" href={ordersPath+'&status='+status}>
          <p className="text-sm text-muted-foreground">{label}</p><p className="text-xl font-[650]">{count}</p>
        </a>
      </Card>)}
    </div>
    {totals&&<><h2 className="mb-2 font-semibold">Финансы за всё время</h2><InvoiceTotals totals={totals} /></>}
    <Card className="shadow-none">
      <CardHeader className="flex flex-wrap items-center justify-between gap-2">
        <CardTitle>Контакты и реквизиты</CardTitle>
        <Button variant="outline" onClick={()=>{mutation.setError('');setOpen(true)}}><Pencil />Редактировать</Button>
      </CardHeader>
      <CardContent className="space-y-2 text-sm">
        {party.contact&&<p>Контактное лицо · {party.contact}</p>}
        <PartySummary heading="Клиника" party={party} />
      </CardContent>
    </Card>
    <Dialog open={open} onOpenChange={setOpen}>
      {open&&<DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-[560px]">
        <DialogHeader><DialogTitle>Реквизиты клиники</DialogTitle><DialogDescription>{party.name}</DialogDescription></DialogHeader>
        <PartyEditor party={party} mutation={mutation} onSave={()=>{setOpen(false);refresh()}} />
      </DialogContent>}
    </Dialog>
  </>
}
