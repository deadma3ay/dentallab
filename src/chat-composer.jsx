import { useId, useRef, useState } from 'react'
import { Send, Trash2 } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import { resizedPhoto } from './photo'
import { useMutation } from './api'
import { Actions, DeleteButton, Field, Problem } from './ui'

export function ChatDelete({ row, csrf, orderId, clinic, internal=false, onDeleted }) {
  const [open,setOpen]=useState(false)
  const mutation=useMutation(csrf)
  const label=internal?'Удалить заметку':'Удалить сообщение'
  const photos=row.photos?.length??0
  function remove() {
    const action=clinic?'clinic-chat-delete':internal?'order-note-delete':'message-delete'
    const parent=clinic?{clinic}:{id:orderId}
    mutation.send(action,{...parent,message_id:row.id},()=>{
      setOpen(false)
      onDeleted(row.id)
    })
  }
  return <>
    <Actions label={internal?'Действия заметки':'Действия сообщения'}
      items={[{text:label,icon:Trash2,danger:true,onSelect:()=>{mutation.setError('');setOpen(true)}}]}/>
    <Dialog open={open} onOpenChange={value=>{if(!mutation.pending)setOpen(value)}}>
      <DialogContent className="sm:max-w-md">
        <DialogHeader>
          <DialogTitle>{label}?</DialogTitle>
          <DialogDescription>{internal?'Заметка исчезнет у всех сотрудников лаборатории.':
            photos?'Сообщение и фото исчезнут у всех участников чата.':'Сообщение исчезнет у всех участников чата.'} Восстановить {internal?'её':'его'} нельзя.</DialogDescription>
        </DialogHeader>
        <div className="min-w-0 rounded-lg bg-muted px-3 py-2 text-sm [overflow-wrap:anywhere]">
          {row.body&&<p className="line-clamp-3 whitespace-pre-wrap">{row.body}</p>}
          {photos>0&&<p className="text-muted-foreground">Фото · {photos}</p>}
        </div>
        <Problem>{mutation.error}</Problem>
        <DialogFooter>
          <Button type="button" variant="outline" disabled={mutation.pending} onClick={()=>setOpen(false)}>Отмена</Button>
          <DeleteButton confirm disabled={mutation.pending} onClick={remove}>{label}</DeleteButton>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  </>
}

export function ChatComposer({ send,pending,error,recipient,allowOrderLink=false,includeSubject=false,className }) {
  const bodyId=useId()
  const changes=useRef({})
  const [images,setImages]=useState(0)
  const [preparing,setPreparing]=useState(false)
  const [problem,setProblem]=useState('')
  async function submit(event) {
    event.preventDefault()
    if (pending||preparing) return
    const form=event.currentTarget
    const snapshot={...changes.current}
    const data=new FormData(form)
    const files=data.getAll('photo').filter(file=>file.name)
    if (files.length>3) {
      setProblem('Приложите до трёх фотографий.')
      return
    }
    setPreparing(true)
    setProblem('')
    try {
      const photos=[]
      for (const file of files) photos.push(await resizedPhoto(file))
      const result=await send({body:data.get('body'),photos,...(allowOrderLink&&{order_number:data.get('order_number')}),
        ...(includeSubject&&{subject:data.get('subject')})})
      if (result) {
        // Clear only the fields that still hold the submitted revision.
        for (const name of ['body','subject','order_number','photo']) {
          const field=form.elements.namedItem(name)
          if (!field||changes.current[name]!==snapshot[name]) continue
          field.value=''
          if (name==='photo') setImages(0)
        }
      }
    } catch (failure) {
      setProblem(failure.message)
    } finally { setPreparing(false) }
  }
  return <form className={'min-w-0 space-y-3 '+(className??'')} onSubmit={submit} onChangeCapture={e=>{
    const field=e.target.name
    if (field) changes.current[field]=(changes.current[field]??0)+1
  }}>
    {includeSubject&&<Field name="subject" label="Тема обращения" maxLength={160} required />}
    <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
      <Label htmlFor={bodyId}>Сообщение</Label>
      {recipient&&<span id={bodyId+'-to'} className="break-words text-sm text-muted-foreground">{recipient}</span>}
    </div>
    <Textarea id={bodyId} name="body" maxLength={3000} required={images===0} aria-describedby={recipient?bodyId+'-to':undefined} />
    <div className="flex flex-wrap items-end gap-3">
      {allowOrderLink&&<Field label="Номер связанного заказа" name="order_number" inputMode="numeric" pattern="[1-9][0-9]{0,5}" />}
      <Field className="chat-attachment min-w-0 max-w-full flex-1 basis-72" label="Фото (до трёх)" name="photo" type="file" accept="image/jpeg,image/png" multiple clearable
        onChange={event=>{setImages(event.target.files.length);setProblem('')}} />
      <Button type="submit" disabled={pending||preparing}><Send />Отправить</Button>
    </div>
    <Problem>{problem||error}</Problem>
  </form>
}

export function ChatPhotos({ ids, action='chat-photo', desk=false }) {
  if (!ids?.length) return null
  return <ul className="mt-2 flex flex-wrap gap-2" aria-label="Фото сообщения">
    {ids.map((id,index)=>{
      const url='/api.php?'+new URLSearchParams({action,id,...(desk&&{desk:'1'})})
      const label='Фото '+(index+1)
      return <li key={id}><a href={url} target="_blank" rel="noopener noreferrer" aria-label={'Открыть '+label.toLowerCase()}>
        <img src={url} alt={label} loading="lazy" className="max-h-40 max-w-48 rounded border object-contain" />
      </a></li>
    })}
  </ul>
}
