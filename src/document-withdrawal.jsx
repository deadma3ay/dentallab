import { useState } from 'react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Textarea } from '@/components/ui/textarea'
import { useMutation, useQuery } from './api'
import { DeleteButton, Problem, Result, docLabels } from './ui'

export function DocumentWithdrawal({id,csrf,onClose,onDone}) {
  const preview=useQuery('document-withdrawal-preview',{id})
  const action=useMutation(csrf)
  const [reason,setReason]=useState('')
  return <Dialog open onOpenChange={open=>{if(!open&&!action.pending)onClose()}}>
    <DialogContent className="sm:max-w-xl">
      <DialogHeader>
        <DialogTitle>Удалить документ из реестра?</DialogTitle>
        <DialogDescription>Удалённые документы сохраняются в истории под статусом «Отменён».</DialogDescription>
      </DialogHeader>
      <Result state={preview}>{data=>{
        const current=data.rows.find(row=>row.id===id)
        const blockedInvoice=data.rows.find(row=>row.kind==='invoice'&&row.blocked)
        const packageBlocked=Boolean(blockedInvoice)
        const submit=whole=>action.send('document-withdraw',{id,reason:reason.trim(),version:data.version,whole},onDone)
        return <>
          <ul className="space-y-1 text-sm">
            {data.rows.map(row=><li key={row.id} className={row.id===id?'font-semibold':undefined}>
              {docLabels[row.kind]} № {row.number}
            </li>)}
          </ul>
          {blockedInvoice&&<p className="rounded-md border bg-muted px-3 py-2 text-sm">
            Удаление комплекта заблокировано. Со счётом № {blockedInvoice.number} связаны {blockedInvoice.blockers.join(', ')}.
          </p>}
          <label className="space-y-2 text-sm"><span>Причина удаления</span>
            <Textarea value={reason} onChange={event=>setReason(event.target.value)} maxLength={400}/>
          </label>
          <Problem>{action.error}</Problem>
          <DialogFooter className="flex-col sm:flex-nowrap">
            <Button type="button" variant="outline" disabled={action.pending} onClick={onClose}>Отмена</Button>
            <DeleteButton confirm disabled={!reason.trim()||action.pending||current?.blocked} onClick={()=>submit(false)}>
              Удалить
            </DeleteButton>
            {data.rows.length>1&&<DeleteButton confirm disabled={!reason.trim()||action.pending||packageBlocked}
              onClick={()=>submit(true)}>Удалить весь комплект</DeleteButton>}
          </DialogFooter>
        </>
      }}</Result>
    </DialogContent>
  </Dialog>
}
