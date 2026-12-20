import { zonedFormatter } from './lab-time'
import { useId } from 'react'
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover'
import { SlidersHorizontal, X, ArrowLeft, CircleAlert, Ellipsis, History, Search, Trash2 } from 'lucide-react'
import { Alert, AlertDescription } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { FilePicker } from '@/components/ui/file-picker'
import { InputGroup, InputGroupAddon, InputGroupInput } from '@/components/ui/input-group'
import { Label } from '@/components/ui/label'
import { Combobox } from '@/components/ui/combobox'
import { CalendarField } from '@/components/ui/calendar'
import { TimeField } from '@/components/ui/time-field'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { Skeleton } from '@/components/ui/skeleton'
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group'
import { cn } from '@/lib/utils'

export const statusLabels = {
  new: 'Новый', waiting: 'Ожидает исходных данных', accepted: 'Принят',
  modeling: 'Моделирование', production: 'В производстве', quality: 'Контроль качества',
  ready: 'Готов', transferred: 'Передан', delivered: 'Доставлен', closed: 'Завершён', canceled: 'Отменён',
}
export const sourceLabels = { digital: 'Цифровой', physical: 'Физический' }
export const sourceName=value=>value==='none'?'Без исходника':sourceLabels[value]
export const billingDocLabels = { invoice: 'Счёт', act: 'Акт', detail: 'Детализация' }
export const docLabels = { ...billingDocLabels, work_order: 'Технический наряд' }
export const managesClinics = role => ['owner','administrator'].includes(role)
export const financial = new Intl.NumberFormat('ru-RU', { style: 'currency', currency: 'RUB' })
export const rub = cents => financial.format(Number(cents) / 100)
const localDate = zonedFormatter('ru-RU')
const localDateTime = zonedFormatter('ru-RU', { dateStyle: 'short', timeStyle: 'short' })
export function date(value, time = false) {
  if (typeof value === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(value)) return value.split('-').reverse().join('.')
  return value ? (time ? localDateTime : localDate).format(new Date(value)) : '—'
}

export function journalReturn(path) {
  return /^#\/journal(?:\/[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12})?$/.test(path||'')?path:null
}

export function FilterPopover({open,onOpenChange,children}) {
  const title=useId()
  return <Popover open={open} onOpenChange={onOpenChange}>
    <PopoverTrigger asChild><Button type="button" variant="outline"><SlidersHorizontal/>Фильтры</Button></PopoverTrigger>
    <PopoverContent align="end" sideOffset={8} collisionPadding={10} aria-labelledby={title}
      className="filter-popover flex flex-col gap-0 overflow-hidden rounded-xl bg-white p-0"
      onOpenAutoFocus={event=>{event.preventDefault();document.getElementById(title)?.focus({preventScroll:true})}}>
      <div className="flex items-center justify-between border-b py-2 pr-2 pl-4">
        <h2 id={title} tabIndex={-1} className="text-sm font-semibold outline-none">Фильтры</h2>
        <Button type="button" size="icon-sm" variant="ghost" aria-label="Закрыть фильтры" onClick={()=>onOpenChange(false)}><X/></Button>
      </div>
      {children}
    </PopoverContent>
  </Popover>
}

export function PageBack({href,onClick}) {
  const props={variant:'outline',className:'page-back no-print mb-3'}
  const label=<><ArrowLeft aria-hidden="true"/>Назад</>
  return href?<Button {...props} asChild><a href={href}>{label}</a></Button>:
    <Button {...props} type="button" onClick={onClick}>{label}</Button>
}

export function Heading({ title, description, back, children, besideTitle }) {
  return <>
    {back && <PageBack href={back}/>}
    <div className="page-heading no-print">
      <div className="min-w-0 max-w-full [overflow-wrap:anywhere]">
        {besideTitle?<div className="flex flex-wrap items-center gap-x-4 gap-y-1"><h1>{title}</h1>{besideTitle}</div>:<h1>{title}</h1>}
        {description && <p>{description}</p>}
      </div>
      {children && <div className="flex max-w-full flex-wrap items-center gap-2">{children}</div>}
    </div>
  </>
}

// A quiet red action in the form, a solid button only for the final decision.
export function DeleteButton({ children, confirm=false, type='button', ...props }) {
  return <Button type={type} variant={confirm?'destructive':'ghost'} data-action="delete"
    title={children?undefined:props['aria-label']} {...props}>
    <Trash2 aria-hidden="true"/>{children}
  </Button>
}

export function HistorySummary({ children, count }) {
  return <summary>
    <History aria-hidden="true" className="size-4 shrink-0 text-muted-foreground" />
    <span className="min-w-0">{children}</span>
    {count!=null&&<><span className="sr-only"> · </span><span className="history-count">{count}</span></>}
  </summary>
}

export function Field({ label, className, ...props }) {
  const id = useId()
  const Control = props.type==='file' ? FilePicker : props.type==='time' ? TimeField :
    ['date','month','datetime-local'].includes(props.type) ? CalendarField : Input
  return <div className={cn('field', className)}><Label htmlFor={id}>{label}</Label><Control {...props} id={id} /></div>
}

export function Choice({ label, options, triggerRef, className, placeholder='Выберите значение', ...props }) {
  const id = useId()
  return <div className={cn('field', className)}>
    <Label htmlFor={id}>{label}</Label>
    <Combobox {...props} id={id} label={label} triggerRef={triggerRef} options={options} placeholder={placeholder}/>
  </div>
}

export function Problem({ children }) {
  return children ? <Alert variant="destructive" role="alert"><CircleAlert /><AlertDescription>{children}</AlertDescription></Alert> : null
}
export function Loading() {
  return <div role="status" aria-label="Загрузка" className="space-y-2 p-5">
    <Skeleton className="h-9 w-full" /><Skeleton className="h-9 w-full" /><Skeleton className="h-9 w-3/4" />
  </div>
}
export function Result({ state, children }) {
  if (state.loading) return <Loading />
  if (state.expired) return <Problem>Сессия истекла. <a className="underline" href="/">Войти снова</a></Problem>
  if (state.error) return <div className="space-y-3"><Problem>{state.error}</Problem><Button type="button" variant="outline" onClick={state.refresh}>Повторить</Button></div>
  return <>{state.stale&&<p role="status" className="px-4 py-2 text-sm text-amber-900">Не удалось обновить список. Показываем последние данные и повторим попытку автоматически.</p>}{children(state.data)}</>
}

export function SearchBox({ value, onChange, placeholder, maxLength, label='Поиск нарядов', inputRef, onKeyDown, children }) {
  return <InputGroup className="min-w-52 flex-1">
    <InputGroupAddon><Search /></InputGroupAddon>
    <InputGroupInput ref={inputRef} type="search" onKeyDown={onKeyDown} aria-label={label} value={value} onChange={onChange} placeholder={placeholder} maxLength={maxLength} />
    {children&&<InputGroupAddon align="inline-end">{children}</InputGroupAddon>}
  </InputGroup>
}

export function FilterGroup({ label,value,values,onChange }) {
  return <div className="field">
    <p className="text-sm font-[650]">{label}</p>
    <ToggleGroup aria-label={label} type="single" value={value}
      onValueChange={next=>{if(next)onChange(next)}} className="filter-choices">
      {values.map(([key,text])=><ToggleGroupItem key={key} value={key}>{text}</ToggleGroupItem>)}
    </ToggleGroup>
  </div>
}

export function Status({ value }) {
  const palette = ['ready','delivered','closed'].includes(value) ? 'bg-emerald-50 text-emerald-800 border-emerald-200'
    : value === 'canceled' ? 'bg-red-50 text-red-800 border-red-200'
    : value === 'waiting' ? 'bg-amber-50 text-amber-900 border-amber-200'
    : ['new','accepted'].includes(value) ? 'bg-secondary text-secondary-foreground border-border'
    : 'bg-accent text-accent-foreground border-border'
  return <Badge variant="outline" className={cn('rounded-md px-2 py-0.5 text-xs font-medium', palette)}>{statusLabels[value]}</Badge>
}

export function Actions({ label, items, disabled, triggerRef }) {
  return <DropdownMenu>
    <DropdownMenuTrigger asChild>
      <Button ref={triggerRef} type="button" aria-label={label} disabled={disabled} size="icon-sm" variant="outline"><Ellipsis /></Button>
    </DropdownMenuTrigger>
    <DropdownMenuContent align="end" sideOffset={4} className="min-w-35">
      {items.map(({ text, icon: Icon, href, onClick, onSelect, danger, disabled: unavailable }) => href&&!unavailable
        ? <DropdownMenuItem key={text} asChild><a href={href} onClick={onClick}>{Icon && <Icon />}{text}</a></DropdownMenuItem>
        : <DropdownMenuItem key={text} onSelect={onSelect} disabled={unavailable} variant={danger ? 'destructive' : 'default'}>{Icon && <Icon />}{text}</DropdownMenuItem>)}
    </DropdownMenuContent>
  </DropdownMenu>
}

export function Empty({ title, message, icon: Icon, children }) {
  return <div className="flex min-h-48 flex-col items-center justify-center gap-2 p-8 text-center">
    {Icon && <span className="mb-1 rounded-lg bg-secondary p-2.5 text-sidebar-foreground"><Icon size={20} /></span>}
    <h2 className="font-[650]">{title}</h2>
    {message && <p className="max-w-sm text-sm text-muted-foreground">{message}</p>}
    {children && <div className="mt-2">{children}</div>}
  </div>
}

export const fields = form => Object.fromEntries(new FormData(form))
export const staffRoleLabels={
  owner:'Владелец',administrator:'Администратор',accountant:'Бухгалтер',storekeeper:'Кладовщик',
  purchaser:'Закупщик',technician:'Техник',courier:'Курьер',controller:'Контролёр',dispatcher:'Диспетчер',
}
