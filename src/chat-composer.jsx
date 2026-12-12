import { useId, useState } from 'react'
import { Send } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import { resizedPhoto } from './photo'
import { Field, Problem } from './ui'

export function ChatComposer({ send,pending,error,allowOrderLink=false,includeSubject=false,className }) {
  const bodyId=useId()
  const [images,setImages]=useState(0)
  const [preparing,setPreparing]=useState(false)
  const [problem,setProblem]=useState('')
  async function submit(event) {
    event.preventDefault()
    const form=event.currentTarget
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
        form.reset()
        setImages(0)
      }
    } catch (failure) {
      setProblem(failure.message)
    } finally { setPreparing(false) }
  }
  return <form className={'space-y-3 '+(className??'')} onSubmit={submit}>
    {includeSubject&&<Field name="subject" label="Тема обращения" maxLength={160} required />}
    <Label htmlFor={bodyId}>Сообщение</Label>
    <Textarea id={bodyId} name="body" maxLength={3000} required={images===0} />
    <div className="flex flex-wrap items-end gap-3">
      {allowOrderLink&&<Field label="Номер связанного заказа" name="order_number" inputMode="numeric" pattern="[1-9][0-9]{0,5}" />}
      <Field label="Фото (до трёх)" name="photo" type="file" accept="image/jpeg,image/png" multiple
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
