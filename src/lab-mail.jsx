import { useEffect, useRef, useState } from 'react'
import { Mail, MailCheck, Send, Unplug } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { api } from './api'
import { Choice, Field, Problem } from './ui'

const providers=[['netangels','NetAngels'],['yandex','Яндекс'],['mailru','Mail.ru'],['gmail','Gmail']]
const statuses={
  sending:'Проверяем отправку…',
  sent:'Письмо отправлено на этот же адрес. Ждём его во входящих.',
  received:'Проверочное письмо получено. Отправка и приём работают.',
  failed:'Письмо не отправлено. Проверьте подключение почты.',
  unknown:'Не удалось подтвердить отправку. Проверьте входящие перед повтором.',
}
function guessProvider(address) {
  const domain=address.trim().toLowerCase().split('@')[1]
  if (['ya.ru','yandex.ru','yandex.com'].includes(domain)) return 'yandex'
  if (['mail.ru','inbox.ru','bk.ru','list.ru','internet.ru'].includes(domain)) return 'mailru'
  if (domain==='gmail.com') return 'gmail'
  return ''
}

export function LabMail({initial,csrf}) {
  const [box,setBox]=useState(initial)
  const [provider,select]=useState('')
  const [address,setAddress]=useState('')
  const [pending,setPending]=useState(false)
  const [error,setError]=useState('')
  const busy=useRef(false)
  useEffect(()=>{
    if (!box||!['sent','sending','unknown'].includes(box.test_state)||pending) return
    const started=Date.parse(box.tested_at)
    let stop=false,timer
    async function check() {
      if (stop||Date.now()-started>180000) return
      try {
        const updated=await api('lab-mail-status')
        if (stop) return
        if (updated?.test_state!==box.test_state||updated?.connection_id!==box.connection_id||updated?.problem!==box.problem) {
          setBox(updated?.address?updated:null)
          return
        }
      } catch { /* The next settings visit also shows the latest delivery state. */ }
      if (!stop) timer=setTimeout(check,7000)
    }
    timer=setTimeout(check,5000)
    return ()=>{stop=true;clearTimeout(timer)}
  },[box,pending])
  async function send(action,fields={}) {
    if (busy.current) return
    busy.current=true
    setPending(true)
    setError('')
    try {
      const updated=await api('lab-mail-'+action,{}, {csrf,data:{...fields,connection_id:box?.connection_id||''}})
      setBox(updated)
      setAddress('')
      select('')
    } catch (e) {setError(e.message)}
    finally {busy.current=false;setPending(false)}
  }
  return <Card className="mb-4 max-w-3xl shadow-none" aria-label="Почта закупок">
    <CardHeader>
      <CardTitle className="flex items-center gap-2"><Mail className="size-5"/>Почта закупок</CardTitle>
      <CardDescription>С этого адреса Dental отправляет запросы поставщикам. Счета в PDF из новых ответов появятся в закупках на проверку.</CardDescription>
    </CardHeader>
    <CardContent className="space-y-3">
      {box?<div className="space-y-3">
        <p className="flex items-center gap-2 font-semibold [overflow-wrap:anywhere]"><MailCheck className="size-5 shrink-0 text-emerald-700"/>{box.address}</p>
        {box.test_state&&<p role="status" className="text-sm">{statuses[box.test_state]}</p>}
        <Problem>{box.problem}</Problem>
        <div className="flex flex-wrap gap-2">
          <Button type="button" variant="outline" disabled={pending} onClick={()=>send('test')}>
            <Send/>Отправить письмо себе
          </Button>
          <Dialog><DialogTrigger asChild><Button type="button" variant="outline" disabled={pending}><Unplug/>Отключить</Button></DialogTrigger>
            <DialogContent>
              <DialogHeader><DialogTitle>Отключить почту закупок?</DialogTitle>
                <DialogDescription>Dental перестанет отправлять запросы и проверять ответы на {box.address}. Уже добавленные счета сохранятся.</DialogDescription>
              </DialogHeader>
              <DialogFooter>
                <DialogClose asChild><Button type="button" variant="outline">Отмена</Button></DialogClose>
                <DialogClose asChild><Button type="button" variant="destructive" onClick={()=>send('disconnect')}><Unplug/>Отключить почту</Button></DialogClose>
              </DialogFooter>
            </DialogContent></Dialog>
        </div>
      </div>:<form className="space-y-3" autoComplete="off" onSubmit={event=>{
        event.preventDefault()
        const pass=event.currentTarget.elements.namedItem('mail_password')
        const password=pass.value
        pass.value=''
        send('connect',{address:address.trim(),provider,password})
      }}>
        <div className="grid items-end gap-3 sm:grid-cols-2">
          <Field label="Почта лаборатории" name="mail_address" required type="email" autoComplete="off" maxLength={254} value={address}
            onChange={event=>{const value=event.target.value;setAddress(value);select(guessProvider(value)||provider)}}/>
          <Choice label="Почтовый сервис" name="mail_provider" options={providers} value={provider} onValueChange={select} placeholder="Выберите сервис"/>
          <Field label="Пароль приложения" name="mail_password" type="password" autoComplete="new-password" maxLength={512} required/>
          <p className="text-sm text-muted-foreground">{provider==='netangels'?'Укажите пароль почтового ящика NetAngels.':'Создайте пароль приложения для почты в настройках своего почтового сервиса.'}</p>
        </div>
        <Button type="submit" disabled={pending||!provider}><MailCheck/>{pending?'Проверяем…':'Проверить и подключить'}</Button>
      </form>}
      <Problem>{error}</Problem>
    </CardContent>
  </Card>
}
