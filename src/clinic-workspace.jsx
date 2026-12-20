import { useState } from 'react'
import { Pencil } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { useMutation, useQuery } from './api'
import { ClinicSections, clinicPath } from './clinic-sections'
import { Documents, InvoiceTotals } from './document-register'
import { PartySummary } from './document-preview'
import { Orders } from './orders'
import { PartyEditor } from './party-editor'
import { Heading, Result } from './ui'

const sectionTitles={overview:'Обзор',orders:'Наряды',documents:'Документы'}

export function ClinicWorkspace({ id,mode,params,user,csrf }) {
  const owner=user.role==='owner'
  const section=Object.hasOwn(sectionTitles,mode)?mode:mode==='finance'?'documents':'overview'
  const info=useQuery(section==='overview'?'clinic-overview':'clinic-info',{clinic:id})
  const back=clinicPath(id,section)
  const newPath='/new?'+new URLSearchParams({clinic:id,from:back})
  return <Result state={info}>{data=><>
    <Heading title={(data.party??data).name} description={sectionTitles[section]} back="#/clinics">
      <ClinicSections id={id} current={section} owner={owner} />
    </Heading>
    {section==='overview'&&<Overview data={data} csrf={csrf} refresh={info.refresh} />}
    {section==='orders'&&<Orders createHref={'#/orders'+newPath} clinic={id} params={params} office owner={owner} csrf={csrf}/>}
    {section==='documents'&&<Documents csrf={csrf} user={user} clinic={id} params={params}/>}
  </>}</Result>
}

function Overview({ data,csrf,refresh }) {
  const [open,setOpen]=useState(false)
  const mutation=useMutation(csrf)
  const {party,orders,totals}=data
  const ordersPath=clinicPath(party.id,'orders')
  const indicators=[['Активные наряды',orders.active,'active'],['В производстве',orders.production,'work'],
    ['Готовы',orders.ready,'ready'],['Просрочены',orders.overdue,'overdue']]
  return <>
    <div className="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
      {indicators.map(([label,count,status])=><Card key={status} className="gap-1 py-0 shadow-none">
        <a className="block rounded-xl p-4 hover:bg-muted" href={ordersPath+'&status='+status}>
          <p className="text-sm text-muted-foreground">{label}</p><p className="text-xl font-[650]">{count}</p>
        </a>
      </Card>)}
    </div>
    {totals&&<InvoiceTotals totals={totals} works={data.work_totals} clinic={party.id} />}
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
