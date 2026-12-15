import { useState } from 'react'
import { Ban, Trash2 } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { useMutation } from './api'
import { DeleteButton, Field, Problem } from './ui'

export function orderRemovalItems(row, choose) {
  if (!choose) return []
  return [
    ...(row.can_delete ? [{text:'Удалить наряд',icon:Trash2,danger:true,onSelect:()=>choose({...row,remove:true})}] : []),
    ...(row.can_cancel ? [{text:'Отменить наряд',icon:Ban,danger:true,onSelect:()=>choose({...row,remove:false})}] : []),
  ]
}

export function OrderRemoval({decision,close,csrf,onDone}) {
  const [reason,setReason]=useState('')
  const mutation=useMutation(csrf)
  const {id,number,remove}=decision
  const label=remove?'Удалить наряд':'Отменить наряд'
  function submit(event) {
    event.preventDefault()
    if (mutation.pending||(!remove&&!reason.trim())) return
    mutation.send(remove?'order-delete':'order-cancel',remove?{id}:{id,reason:reason.trim()},()=>{
      close()
      onDone(remove)
    })
  }
  return <Dialog open onOpenChange={open=>{if(!open&&!mutation.pending)close()}}>
    <DialogContent>
      <DialogHeader>
        <DialogTitle>{label} № {number}?</DialogTitle>
        <DialogDescription>{remove?'Наряд исчезнет из списка. Восстановить его нельзя.':
          'Наряд останется в истории. Оставшийся резерв материалов освободится.'}</DialogDescription>
      </DialogHeader>
      <form className="space-y-4" onSubmit={submit}>
        {!remove&&<Field label="Причина отмены" value={reason} onChange={event=>setReason(event.target.value)} required maxLength={500}/>}
        <Problem>{mutation.error}</Problem>
        <DialogFooter>
          <Button type="button" variant="outline" disabled={mutation.pending} onClick={close}>Вернуться</Button>
          {remove?<DeleteButton type="submit" confirm disabled={mutation.pending}>{label}</DeleteButton>:
            <Button type="submit" variant="destructive" disabled={mutation.pending||!reason.trim()}><Ban aria-hidden="true"/>{label}</Button>}
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
}
