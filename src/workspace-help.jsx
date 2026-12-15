import { useRef, useState } from 'react'
import { ArrowRight, Building2, Check, ChevronDown, CircleHelp, Info, Search, Settings2 } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { InputGroup, InputGroupAddon, InputGroupInput } from '@/components/ui/input-group'
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover'
import { staffRoleLabels } from './ui'
import { findTopics, helpTopics } from './help'

function helpExample(user) {
  const examples={
    owner:'Кто выполняет наряд?', administrator:'Кто выполняет наряд?',
    technician:'Забыл включить таймер', clinic:'Где скачать счёт?',
    storekeeper:'Привезли меньше', purchaser:'Не хватает материала',
    courier:'Лист рейса', controller:'Проверка', accountant:'Сверка расчётов', dispatcher:'Рейсы'
  }
  return examples[user.role]||'Уведомления'
}

export function WorkspaceChoices({user,workspaces,staffWorkspaces,onWorkspace}) {
  const clinics=user.role==='clinic'
  const choices=clinics?workspaces:staffWorkspaces
  if (!(choices?.length>1)) return null
  return <>
    <DropdownMenuSeparator />
    <DropdownMenuLabel>{clinics?'Кабинеты клиники':'Роли в лаборатории'}</DropdownMenuLabel>
    {choices.map(space=><DropdownMenuItem key={space.id} disabled={space.id===user.id} onSelect={()=>onWorkspace(space)}>
      {clinics&&<Building2 />}
      <span className="min-w-0 break-words">{clinics?space.lab_name+' · '+space.clinic_name:staffRoleLabels[space.role]}</span>
      {space.id===user.id&&<Check className="ml-auto" />}
    </DropdownMenuItem>)}
  </>
}

export function WorkspaceTitle({session,onWorkspace,section}) {
  const {user,workspaces,staff_workspaces:staffWorkspaces}=session
  const clinic=workspaces?.find(space=>space.id===user.id)
  const role=user.role==='clinic'?(user.clinic_doctor_id?'Врач':'Сотрудник клиники'):staffRoleLabels[user.role]
  const organization=clinic?.clinic_name||user.lab_name
  const [open,setOpen]=useState(false)
  return <>
    <DropdownMenu>
      <DropdownMenuTrigger asChild>
        <Button size="sm" variant="ghost" className="-ml-2 min-w-0 max-w-[57%] gap-1 !px-2 text-[13px] font-normal max-sm:max-w-none max-sm:flex-1"
          aria-label={'Рабочее место · '+organization+' · '+role}>
          <span className="truncate">{organization}</span>
          <span className="shrink-0 max-sm:hidden">· {role}</span><ChevronDown/>
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="start" className="workspace-choices max-w-[min(22rem,90vw)]">
        <DropdownMenuLabel>
          <span className="block break-words">{organization} · {role}</span>
          <span className="mt-1 block break-words text-xs font-normal text-muted-foreground">{clinic?user.lab_name+' · ':''}{user.name}</span>
        </DropdownMenuLabel>
        <WorkspaceChoices {...{user,workspaces,staffWorkspaces,onWorkspace}}/>
        <DropdownMenuSeparator/>
        {!user.journal&&user.role==='owner'&&<DropdownMenuItem asChild><a href="#/settings"><Settings2/>Настройки лаборатории</a></DropdownMenuItem>}
        <DropdownMenuItem onSelect={()=>setOpen(true)}><CircleHelp/>Где это теперь?</DropdownMenuItem>
        {!user.journal&&<DropdownMenuItem asChild><a href="#/support">Поддержка</a></DropdownMenuItem>}
      </DropdownMenuContent>
    </DropdownMenu>
    <Dialog open={open} onOpenChange={setOpen}>
      <DialogTrigger asChild>
        <Button type="button" className={user.journal?'':'order-1'} size="icon-sm" variant="ghost" aria-label="Помощь" title="Где это теперь?">
          <CircleHelp/>
        </Button>
      </DialogTrigger>
      <DialogContent className="workspace-help flex h-[min(42rem,90dvh)] flex-col gap-0 overflow-hidden p-0 sm:max-w-xl">
        <DialogHeader className="px-5 pt-5 pr-12">
          <DialogTitle>Где это теперь?</DialogTitle>
          <DialogDescription>Например, «{helpExample(user)}»</DialogDescription>
        </DialogHeader>
        <TopicSearch user={user} section={section} close={()=>setOpen(false)}/>
      </DialogContent>
    </Dialog>
  </>
}

function TopicSearch({user,section,close}) {
  const [text,setText]=useState('')
  const search=useRef(null)
  const list=useRef(null)
  const topics=findTopics(helpTopics(user),text,section)
  function keyboard(event) {
    if (event.ctrlKey||event.metaKey||event.altKey||event.shiftKey||event.nativeEvent.isComposing) return
    const links=Array.from(list.current.querySelectorAll('a'))
    const index=links.indexOf(event.target)
    if (index===-1&&event.target!==search.current) return
    if (event.key==='Enter'&&index===-1) {
      event.preventDefault()
      if (/[а-яёa-z0-9]/i.test(text)) links[0]?.click()
    } else if (['ArrowDown','ArrowUp'].includes(event.key)) {
      event.preventDefault()
      const next=index+(event.key==='ArrowDown'?1:-1)
      if (next<0) search.current.focus()
      else links[next]?.focus()
    }
  }
  return <div onKeyDown={keyboard} className="flex min-h-0 flex-col">
    <div className="px-5 py-4">
      <InputGroup>
        <InputGroupAddon><Search/></InputGroupAddon>
        <InputGroupInput ref={search} type="search" autoComplete="off" autoFocus aria-label="Найти действие"
          value={text} placeholder="Что хотите сделать?"
          onChange={event=>{setText(event.target.value);list.current.scrollTop=0}}/>
      </InputGroup>
    </div>
    <div aria-live="polite" className="sr-only">Найдено действий · {topics.length}</div>
    <div ref={list} className="min-h-0 flex-1 divide-y overflow-y-auto overscroll-contain border-t bg-card" aria-label="Результаты поиска" role="region">
      {topics.map(topic=><a key={topic.href+topic.title} href={topic.href} onClick={close}
        className="flex items-center justify-between gap-3 px-5 py-3 text-sm hover:bg-muted focus-visible:bg-muted focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring">
        <span className="min-w-0"><span className="block font-semibold text-foreground">{topic.title}</span>
          <span className="mt-1 block leading-5 text-muted-foreground">{topic.description}</span></span>
        <ArrowRight className="size-4 shrink-0 text-muted-foreground"/>
      </a>)}
      {!topics.length&&<div className="space-y-2 p-5 text-sm">
        <p>Для этой роли ничего не найдено. Попробуйте другое название.</p>
        <Button type="button" size="sm" variant="outline" onClick={()=>{setText('');search.current.focus()}}>Все действия</Button>
      </div>}
    </div>
  </div>
}

export function ActionHint({label,children}) {
  return <Popover>
    <PopoverTrigger asChild>
      <Button type="button" size="icon-sm" variant="ghost" className="no-print text-muted-foreground max-md:size-11" aria-label={label}><Info/></Button>
    </PopoverTrigger>
    <PopoverContent align="end" className="max-w-[90vw] space-y-1 text-sm">
      <p className="font-semibold">{label}</p>
      <p className="leading-5 text-muted-foreground">{children}</p>
    </PopoverContent>
  </Popover>
}
