import { Building2, Check, ChevronDown, Info, Settings2 } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover'
import { staffRoleLabels } from './ui'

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

export function WorkspaceTitle({session,onWorkspace}) {
  const {user,workspaces,staff_workspaces:staffWorkspaces}=session
  const clinic=workspaces?.find(space=>space.id===user.id)
  const role=user.role==='clinic'?(user.clinic_doctor_id?'Врач':'Сотрудник клиники'):staffRoleLabels[user.role]
  const organization=clinic?.clinic_name||user.lab_name
  const hasChoices=(user.role==='clinic'?workspaces:staffWorkspaces)?.length>1
  const label=organization+' · '+role
  if (user.journal&&!hasChoices) return <span className="min-w-0 max-w-[57%] truncate max-sm:max-w-none max-sm:flex-1" title={label}>{label}</span>
  return (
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
        {!user.journal&&<DropdownMenuSeparator/>}
        {!user.journal&&user.role==='owner'&&<DropdownMenuItem asChild><a href="#/settings"><Settings2/>Настройки лаборатории</a></DropdownMenuItem>}
        {!user.journal&&<DropdownMenuItem asChild><a href="#/support">Поддержка</a></DropdownMenuItem>}
      </DropdownMenuContent>
    </DropdownMenu>
  )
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
