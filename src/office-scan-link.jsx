import { useId, useState } from 'react'
import { ExternalLink, Link2 } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { RequestText } from './scan-request'
import { DeleteButton } from './ui'

// Only an explicit link on a separate line is moved out of a pasted
// assignment. Do not select among competing links, or follow any automatically.
function host(value) {
  if (!/^https:\/\/[^/@?#\s\\]+(?:[/?#][^\s\\]*)?$/u.test(value)||value.length>2048) return ''
  try {return new URL(value).hostname} catch {return ''}
}

export function assignmentLink(text) {
  const lines=text.split(/\r?\n/)
  const urls=lines.map(line=>line.trim().replace(/^(?:ссылка(?: на (?:сканы|файлы|комплект))?|сканы|файлы)\s*:\s*/iu,''))
  const index=urls.findIndex((url,i)=>host(url)&&(text.trim()===url||url!==lines[i].trim()))
  if (index<0||text.match(/https?:\/\//ig)?.length!==1) return null
  return {url:urls[index],assignment:lines.filter((_,i)=>i!==index).join('\n').trim()}
}

export function linkWait(link,scans) {
  if (link.invalid) return 'Исправьте ссылку или уберите её.'
  if (link.expired) return scans?'Сканы уже у вас. Уберите истёкшую ссылку, чтобы продолжить.':'Нужна новая ссылка на сканы.'
  if (link.url&&!scans) return 'Нужно скачать файлы и прикрепить их к наряду.'
  return ''
}

export function OfficeScanLink({link,change,files,ready,clinic,request}) {
  const [open,show]=useState(false)
  const id=useId()
  const {url,expired,invalid}=link
  const value=invalid??(expired?'':url)
  function edit(raw) {
    const text=raw.trim()
    if (!text) return change(expired?{url,expired}:{url:''})
    if (!host(text)||expired&&text===url) change({url,expired,invalid:text})
    else change({url:text})
  }
  if (!open&&!url&&!invalid) return <>
    <Button type="button" size="sm" variant="ghost" onClick={()=>show(true)}><Link2/>Прислали ссылку</Button>
    {!!files&&request&&<details className="w-full"><summary className="cursor-pointer py-1 font-medium">Врач не прислал задание</summary><RequestText/></details>}
  </>
  return <section aria-label="Сканы по ссылке" className="w-full min-w-0 space-y-3 rounded-lg border bg-muted/25 p-3 text-sm [overflow-wrap:anywhere]">
    <div className="flex items-center justify-between gap-2">
      <Label htmlFor={id}>{expired?'Новая ссылка на сканы':'Ссылка на сканы'}</Label>
      {url||invalid
        ?<DeleteButton size="sm" onClick={()=>{change({url:''});show(false)}}>Убрать ссылку</DeleteButton>
        :<Button type="button" size="sm" variant="ghost" onClick={()=>show(false)}>Закрыть</Button>}
    </div>
    <Input id={id} type="text" inputMode="url" autoComplete="off" autoCapitalize="none" spellCheck={false}
      placeholder="https://" value={value} aria-invalid={!!invalid} aria-describedby={id+'-info'}
      autoFocus={open&&!url} onChange={event=>edit(event.target.value)}/>
    <div id={id+'-info'} className="space-y-2">
      {invalid?<p role="alert" className="text-destructive">{expired&&invalid===url?'Эта ссылка уже истекла. Вставьте новую.':
        'Ссылка не сохранена. Вставьте адрес целиком, начиная с https://, без логина и пароля.'}</p>:
        !clinic?<p>Выберите клинику, чтобы сохранить ссылку в личном черновике.</p>:
        !expired&&<p>{files?'Сверьте, что приложили все сканы. В наряд попадут только файлы.':
          'Откройте ссылку врача, скачайте файлы и перетащите их сюда. Ссылка останется в черновике до регистрации.'}</p>}
      {expired?<RequestText expired/>:!invalid&&url&&<div className="flex flex-wrap items-center gap-2">
        {ready&&host(url)&&<Button asChild size="sm" variant="outline" className="h-auto min-h-9 max-w-full whitespace-normal py-2">
          <a href={url} target="_blank" rel="noopener noreferrer" referrerPolicy="no-referrer">
            <ExternalLink/><span className="min-w-0">Открыть {host(url)}</span>
          </a>
        </Button>}
        {!files&&<Button type="button" size="sm" variant="ghost" onClick={()=>change({url,expired:true})}>Ссылка истекла</Button>}
      </div>}
      {request&&!expired&&url&&<details><summary className="cursor-pointer py-1 font-medium">Врач не прислал задание</summary>
        <RequestText received={!!files}/>
      </details>}
    </div>
  </section>
}
