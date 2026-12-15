import { lazy, Suspense, useEffect, useRef, useState } from 'react'
import { createRoot } from 'react-dom/client'
import { ChartNoAxesCombined, Boxes, Building2, ChevronDown, ClipboardList, FileText, Headset, House, Layers3, LogOut, MessageSquare, Package, Settings as Gear, Tags, Users, Settings2, ShoppingCart, Truck, Wallet, Wrench } from 'lucide-react'
import '@fontsource-variable/onest'
import './index.css'
import { warmNavigation, warmEntry } from './navigation'
import { openListRecord } from './record-row'
import { Avatar, AvatarFallback } from '@/components/ui/avatar'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarInset, SidebarMenu, SidebarMenuButton, SidebarMenuItem, SidebarProvider, SidebarTrigger, useSidebar } from '@/components/ui/sidebar'
import { WorkspaceChoices, WorkspaceTitle } from './workspace-help'
import { api, setActiveWorkspace, useMutation, useQuery } from './api'
import { selectLabTime } from './lab-time'
import { OfficeFiles } from './office-files'
import { Subscription, SubscriptionNotice } from './subscription'
import { CourierPlanner, CourierStaff, CourierWorkspace, OfflineCourierWorkspace, clearCourierStorage } from './courier'
import { clearOfflineCourierRoute, readOfflineCourierRoute } from './courier-offline'
import { NotificationLink, Notifications } from './notifications'
import { CadWarning } from './cad-health'
import { ColumnScope } from './column-settings'
import { CadTransferProvider, TransferNotice } from './cad-transfer'
import { Field, Loading, PageBack, Problem, fields, managesClinics } from './ui'

const modules = new Map()
function lazyPage(load, name) {
  modules.set(name,load)
  return lazy(async () => ({ default: (await load())[name] }))
}

const orders = () => import('./orders')
const Orders = lazyPage(orders, 'Orders')
const NewOrder = lazyPage(orders, 'NewOrder')
const OrdersHome = lazyPage(orders, 'OrdersHome')
const Analytics = lazyPage(() => import('./analytics'), 'Analytics')
const catalog = () => import('./catalog')
const Catalog = lazyPage(catalog, 'Catalog')
const CatalogEditor = lazyPage(catalog, 'CatalogEditor')
const ClinicPricing = lazyPage(catalog, 'ClinicPricing')
const ClinicBranches = lazyPage(() => import('./branches'), 'ClinicBranches')
const ClinicDoctors = lazyPage(() => import('./doctors'), 'ClinicDoctors')
const Order = lazyPage(() => import('./order'), 'Order')
const Journal = lazyPage(() => import('./journal'), 'Journal')
const records = () => import('./records')
const Clinics = lazyPage(records, 'Clinics')
const Document = lazyPage(records, 'Document')
const Settings = lazyPage(records, 'Settings')
const OwnerStart = lazyPage(() => import('./owner-start'), 'OwnerStart')
const ProductionCalendar = lazyPage(() => import('./readiness'), 'ProductionCalendar')
const TrialImport = lazyPage(() => import('./trial-import'), 'TrialImport')
const PilotObservations = lazyPage(() => import('./pilot-observations'), 'PilotObservations')
const ClinicWorkspaceJoin = lazyPage(() => import('./clinic-memberships'), 'ClinicWorkspaceJoin')
const ClinicWorkspace = lazyPage(() => import('./clinic-workspace'), 'ClinicWorkspace')
const Documents = lazyPage(() => import('./document-register'), 'Documents')
const NewDocument = lazyPage(() => import('./document-preview'), 'NewDocument')
const DocumentEditor = lazyPage(() => import('./document-editor'), 'DocumentEditor')
const procurement = () => import('./procurement')
const PurchaseBatch = lazyPage(procurement, 'PurchaseBatch')
const Supplier = lazyPage(procurement, 'Supplier')
const SupplierRegister = lazyPage(procurement, 'SupplierRegister')
const production = () => import('./production')
const ProductionQueue = lazyPage(production, 'ProductionQueue')
const QualityQueue = lazyPage(() => import('./quality-queue'), 'QualityQueue')
const Piecework = lazyPage(() => import('./piecework'), 'Piecework')
const Technicians = lazyPage(production, 'Technicians')
const BillingPreparations = lazyPage(() => import('./billing'), 'BillingPreparations')
const MonthlyDocuments = lazyPage(() => import('./month-documents'), 'MonthlyDocuments')
const Reconciliation = lazyPage(() => import('./reconciliation'), 'Reconciliation')
const ClinicAdvances = lazyPage(() => import('./clinic-advances'), 'ClinicAdvances')
const Profitability = lazyPage(() => import('./profitability'), 'Profitability')
const Support = lazyPage(() => import('./support'), 'Support')
const SupportOperations = lazyPage(() => import('./support-operations'), 'SupportOperations')
const Staff = lazyPage(() => import('./staff'), 'Staff')
const CadFiles = lazyPage(() => import('./cad'), 'CadFiles')
const logistics = () => import('./logistics')
const Logistics = lazyPage(logistics, 'Logistics')
const LogisticsItem = lazyPage(logistics, 'LogisticsItem')
const DispatchVisit = lazyPage(logistics, 'DispatchVisit')
const NewLogistics = lazyPage(logistics, 'NewLogistics')
const stock = () => import('./stock')
const Material = lazyPage(stock, 'Material')
const Purchases = lazyPage(stock, 'Purchases')
const Stock = lazyPage(stock, 'Stock')
const MessagesWorkspace = lazyPage(() => import('./inbox'), 'MessagesWorkspace')

const navigation = [
  ['','Главная',House],
  ['orders','Заказы',ClipboardList],
  ['clinics','Клиники',Building2,true],
  ['catalog','Каталог',Package,true],
  ['messages','Сообщения',MessageSquare],
  ['production','Производство',Wrench,true],
  ['piecework','Выработка',Wallet,true],
  ['stock','Склад',Boxes,true],
  ['suppliers','Контрагенты лаборатории',Building2,true],
  ['purchases','Закупки',ShoppingCart,true],
  ['logistics','Логистика',Truck],
  ['documents','Документы',FileText],
  ['finance','Финансы',Wallet,true],
  ['staff','Сотрудники',Users,true],
  ['settings','Настройки',Settings2,true],
  ['subscription','Подписка',Wallet,true],
  ['support','Поддержка',Headset],
  ['support-desk','Очередь поддержки',Headset,true],
]

const toolSections=new Set(['notifications','staff','settings','messages','support','support-desk'])
function locationState(previous) {
  if (/^#\/dashboard(?:[/?]|$)/.test(window.location.hash)) window.history.replaceState(window.history.state,'','#/')
  const [path,query] = window.location.hash.slice(1).split('?',2)
  const [,section='',id] = (path || '/').split('/')
  const href=window.location.hash.startsWith('#/')?window.location.hash:'#/'
  // Keep the last work screen (including filters) while moving between toolbar pages.
  const origin=toolSections.has(section)&&previous&&previous.section!=='join-clinic'
    ? (toolSections.has(previous.section)?previous.origin:previous.href) : '#/'
  return { section,id,params:new URLSearchParams(query),href,origin }
}

function Brand() {
  return <span className="inline-flex select-none items-center gap-2.5 text-[19px] font-[680] tracking-tight text-foreground">
    <span className="grid size-8 place-items-center rounded-lg bg-primary text-primary-foreground"><Layers3 size={17} strokeWidth={2} /></span>
    Dental
  </span>
}

function Access({ session, route, refresh }) {
  const mutation = useMutation(session.csrf)
  const invite = route.section === 'activate' ? route.id : ''
  const joining = route.section === 'join-clinic' && route.id
  const title = invite ? 'Активировать приглашение' : joining?'Войти для принятия приглашения':'Вход в кабинет'
  return <main className="grid min-h-svh place-items-center px-4 py-10">
    <div className="w-full max-w-[410px]">
      <div className="mb-5 flex justify-center"><Brand /></div>
      <Card className="gap-5 shadow-none">
        <CardHeader>
          <CardTitle className="text-xl">{title}</CardTitle>
          <CardDescription>{invite ? 'Укажите данные для входа в Dental.' : 'Кабинет зуботехнической лаборатории'}</CardDescription>
        </CardHeader>
        <CardContent>
          <form className="grid gap-4" onSubmit={event=>{
            event.preventDefault()
            const data = fields(event.currentTarget)
            mutation.send(invite ? 'register' : 'login', { ...data, ...(invite ? {token:invite} : {}) }, async()=>{
              if (!joining) window.history.replaceState(null,'','/#/')
              await refresh()
            })
          }}>
            {invite && <>
              <Field label="Ваше имя" name="name" required maxLength={100} autoComplete="name" />
              <Field label="Название лаборатории (для владельца)" name="lab" maxLength={100} autoComplete="organization" />
            </>}
            <Field label="Электронная почта" name="email" type="email" autoComplete="username" required maxLength={254} />
            <Field label="Пароль" name="password" type="password" autoComplete={invite?'new-password':'current-password'} minLength={invite ? 12 : undefined} required />
            <Problem>{mutation.error}</Problem>
            <Button className="w-full" type="submit" disabled={mutation.pending}>{invite ? 'Активировать' : 'Войти'}</Button>
          </form>
          {invite && <Button asChild variant="link" className="mt-2 px-0"><a href="#/">Ко входу</a></Button>}
        </CardContent>
      </Card>
    </div>
  </main>
}

const officeGroups=[
  ['orders','Заказы',[['','Наряды',ClipboardList],['clinics','Клиники',Building2]]],
  ['lab','Лаборатория',[['production','Производство',Wrench],['stock','Склад',Boxes,true],['logistics','Логистика',Truck]]],
  ['finance','Финансы',[['catalog','Прайс',Tags],['finance','Расчёты',Wallet],['analytics','Аналитика',ChartNoAxesCombined,true]]],
]
const parents={journal:'',orders:'',piecework:'production',technicians:'production',suppliers:'stock',purchases:'stock',documents:'finance'}
const officeTitles={analytics:'Аналитика',catalog:'Прайс',finance:'Расчёты',suppliers:'Поставщики',technicians:'Техники'}
const defaultGroups={orders:true,lab:false,finance:true}

function OfficeMenu({user,route,close}) {
  const active=Object.hasOwn(parents,route.section)?parents[route.section]:route.section
  const storage=['dental','menu',user.lab_id,user.id,user.role].join(':')
  const groups=officeGroups.map(([key,title,links])=>[key,title,links.filter(([,,,restricted])=>!restricted||user.role==='owner')])
  const group=groups.find(([,,links])=>links.some(([path])=>path===active))?.[0]
  const [expanded,setExpanded]=useState(()=>{
    let saved
    try {saved=JSON.parse(localStorage.getItem(storage))} catch { /* Optional preference */ }
    return Object.fromEntries(Object.entries(defaultGroups).map(([k,v])=>[k,typeof saved?.[k]==='boolean'?saved[k]:v]))
  })
  // Reveal the destination only on navigation. A manual collapse stays in effect during refreshes.
  useEffect(()=>{
    if(group) setExpanded(prev=>prev[group]?prev:{...prev,[group]:true})
  },[group,route.section,route.id])
  useEffect(()=>{
    try {localStorage.setItem(storage,JSON.stringify(expanded))} catch { /* Session only */ }
  },[storage,expanded])
  return <nav aria-label="Разделы" className="space-y-3">
    {groups.map(([key,title,links])=>links.length>0&&<div key={key}>
      <Button variant="ghost" type="button" className="w-full justify-between px-3 text-sm font-semibold text-muted-foreground max-md:h-11"
        aria-expanded={expanded[key]} aria-controls={'group-'+key} onClick={()=>setExpanded(prev=>({...prev,[key]:!prev[key]}))}>
        {title}<ChevronDown className={expanded[key]?'':'-rotate-90'}/>
      </Button>
      <div id={'group-'+key} hidden={!expanded[key]}>
        <SidebarMenu>{links.map(([path,label,Icon])=><SidebarMenuItem key={path}>
          <SidebarMenuButton asChild isActive={active===path}>
            <a href={'#/'+path} aria-current={active===path?'page':undefined} onClick={close}><Icon/><span>{label}</span></a>
          </SidebarMenuButton>
        </SidebarMenuItem>)}</SidebarMenu>
      </div>
    </div>)}
  </nav>
}

function OfficeTools({owner,section,notifications}) {
  return <div className="ml-auto flex shrink-0 items-center gap-1">
    <Button asChild size="icon-sm" variant="ghost"><a href="#/messages" title="Сообщения" aria-label="Сообщения"
      aria-current={section==='messages'?'page':undefined}><MessageSquare/></a></Button>
    {notifications}
    <DropdownMenu>
      <DropdownMenuTrigger asChild>
        <Button size="icon-sm" variant="ghost" aria-label="Управление" title="Управление"><Gear/></Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" className="min-w-48">
        {navigation.filter(([key])=>key==='support'||owner&&['staff','settings','subscription'].includes(key))
          .map(([key,title,Icon])=><DropdownMenuItem key={key} asChild>
            <a href={'#/'+key}><Icon/>{title}</a>
          </DropdownMenuItem>)}
      </DropdownMenuContent>
    </DropdownMenu>
  </div>
}

function Navigation({ user,route,workspaces,staffWorkspaces,onWorkspace,onLogout }) {
  const { setOpenMobile } = useSidebar()
  // The desk is role-based. The journal flag only selects the order workflow.
  const office=managesClinics(user.role)
  const links=user.role==='dispatcher'?[['logistics','Рейсы',Truck],...navigation.filter(([key])=>key==='support')]:
    user.role==='controller'?[['quality','На проверке',ClipboardList],...navigation.filter(([key])=>key==='support')]:
    navigation
  const active=user.role==='dispatcher'&&!route.section?'logistics':user.role==='controller'&&!route.section?'quality':user.journal&&route.section==='journal'?'':route.section
  return <Sidebar>
    <SidebarHeader><a href="#/" onClick={()=>setOpenMobile(false)} className="w-fit rounded-lg"><Brand /></a></SidebarHeader>
    <SidebarContent>{office?<OfficeMenu key={[user.lab_id,user.id,user.role].join(':')} user={user} route={route} close={()=>setOpenMobile(false)} />:<SidebarMenu aria-label="Разделы">
      {links.filter(([key,,,restricted])=>key==='piecework'?user.piecework:key==='support'||(key==='support-desk'?user.support_operator:user.role==='technician'?key==='production':
        user.role==='courier'?key==='logistics':user.role==='accountant'?key==='finance':
          user.role==='storekeeper'?['stock','purchases'].includes(key):user.role==='purchaser'?['stock','purchases','suppliers'].includes(key):
          (!restricted||user.role==='owner'))).map(([key,label,Icon]) => <SidebarMenuItem key={key}>
        <SidebarMenuButton asChild isActive={key===active}>
          <a href={'#/'+key} aria-current={key===active?'page':undefined} onClick={()=>setOpenMobile(false)}><Icon /><span>{user.role==='courier'&&key==='logistics'?'Мой маршрут':label}</span></a>
        </SidebarMenuButton>
      </SidebarMenuItem>)}
    </SidebarMenu>}</SidebarContent>
    <SidebarFooter><SidebarMenu><SidebarMenuItem>
      <DropdownMenu>
        <DropdownMenuTrigger asChild>
          <SidebarMenuButton className="h-12" aria-label="Мой профиль">
            <Avatar className="size-7 shrink-0" aria-hidden="true"><AvatarFallback className="bg-sidebar-accent text-[11px] font-semibold text-sidebar-accent-foreground">
              {user.name.trim().split(/\s+/).slice(0,2).map(part=>part.charAt(0).toUpperCase()).join('')}
            </AvatarFallback></Avatar><span className="min-w-0 flex-1 truncate">{user.name}</span><ChevronDown />
          </SidebarMenuButton>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end" side="top" sideOffset={4} className="min-w-48">
          <DropdownMenuLabel><span className="block truncate">{user.name}</span><span className="block max-w-52 truncate text-xs font-normal text-muted-foreground">{user.email}</span></DropdownMenuLabel>
          <WorkspaceChoices {...{user,workspaces,staffWorkspaces,onWorkspace}}/>
          {office&&(user.journal||user.support_operator)&&<>
            <DropdownMenuSeparator />
            {user.journal&&<DropdownMenuItem asChild><a href="#/orders">Прежний список заказов</a></DropdownMenuItem>}
            {user.support_operator&&<DropdownMenuItem asChild><a href="#/support-desk">Очередь поддержки</a></DropdownMenuItem>}
          </>}
          <DropdownMenuSeparator /><DropdownMenuItem onSelect={onLogout}><LogOut />Выйти</DropdownMenuItem>
        </DropdownMenuContent>
      </DropdownMenu>
    </SidebarMenuItem></SidebarMenu></SidebarFooter>
  </Sidebar>
}

function Workspace({ session, route, refresh }) {
  const { user,csrf } = session
  const orderPosition=useRef(null)
  const [clinicSearch,setClinicSearch]=useState({q:'',page:1})
  const logout = useMutation(csrf)
  const owner = user.role==='owner'
  const clinical = managesClinics(user.role)
  const {section,id,params} = route
  const technician = user.role==='technician'
  const courier=user.role==='courier'
  const accountant=user.role==='accountant'
  const supply=['storekeeper','purchaser'].includes(user.role)
  const summary=useQuery('notifications',owner?{summary:'1',cad:'1'}:{summary:'1'},45000)
  useEffect(()=>warmNavigation(modules,user.journal),[user.journal])
  const notifications=<NotificationLink unread={summary.data?.unread??0} csrf={csrf}
    journal={user.journal} refreshCount={summary.refresh}/>
  const supportSection=section==='support'||(section==='support-desk'&&user.support_operator)
  const operations=section==='support-desk'&&id==='operations'&&user.support_operator
  const journal=user.journal&&(!section||section==='journal')
  const standard=clinical&&!user.journal
  const standardList=standard&&!id&&['','journal','orders'].includes(section)
  const crumbs = journal||standardList||standard&&section==='journal'?'Наряды':clinical&&Object.hasOwn(officeTitles,section)?officeTitles[section]:operations?'Кабинет оператора':supportSection?(section==='support'?'Поддержка':'Очередь поддержки'):
    section==='notifications'?'Уведомления':section==='piecework'&&user.piecework?'Выработка':courier?'Мой маршрут':technician?'Мои задания':user.role==='controller'?'На проверке':
    user.role==='dispatcher'?'Рейсы':accountant?'Финансы':navigation.find(([key])=>key===section)?.[1] ?? (supply?'Закупки':'Главная')
  let page
  if (journal) {
    page=<Journal id={id} params={params} user={user} csrf={csrf} />
  } else if (section==='piecework'&&user.piecework) {
    page=<Piecework csrf={csrf} owner={owner} id={id} />
  } else if (section==='notifications') {
    page=<Notifications csrf={csrf} refreshCount={summary.refresh} journal={user.journal} />
  } else if (operations) {
    page=<SupportOperations params={params} />
  } else if (supportSection) {
    page=<Support key={section+'/'+(id??'')} id={id} desk={section==='support-desk'} params={params}
      csrf={csrf} refreshCount={summary.refresh} />
  } else if (user.role==='controller') {
    page=<QualityQueue csrf={csrf} />
  } else if (user.role==='dispatcher') {
    page=section==='logistics'&&id&&/^[a-f0-9-]{36}$/.test(id)?<DispatchVisit key={id} id={id} csrf={csrf}/>:
      <CourierPlanner dispatcher key={params.toString()} csrf={csrf} initialDay={params.get('date')}
        initialCourier={params.get('courier')} showInputs />
  } else if (technician) {
    page=section==='production'&&id==='files'&&params.get('order')?<CadFiles staff csrf={csrf} orderId={params.get('order')} />:
      <ProductionQueue technician coordination={user.piecework} csrf={csrf} orderId={section==='production'?params.get('order'):null}
        project={section==='production'?params.get('project'):null} />
  } else if (courier) {
    page=<CourierWorkspace user={user} csrf={csrf} initialDay={params.get('date')} />
  } else if (accountant) {
    page=section==='documents'&&id&&id!=='new'&&id!=='preparation'?<Document id={id} user={user} csrf={csrf} params={params} />:
      section==='documents'&&id==='new'?<NewDocument invoiceOnly csrf={csrf} params={params} />:
      section==='documents'&&id==='preparation'?<BillingPreparations invoiceOnly csrf={csrf} />:
      section==='finance'&&id==='reconciliation'?<Reconciliation financeOnly csrf={csrf} key={params.toString()} params={params} />:
      section==='finance'&&id==='advances'?<ClinicAdvances financeOnly key={params.toString()} params={params} csrf={csrf} />:
        <Documents finance user={user} params={section==='finance'?params:new URLSearchParams()} />
  } else if (supply) {
    if (section==='stock') page=id?<Material params={params} id={id} csrf={csrf} role={user.role} />:<Stock workspace={user.lab_id+':'+user.id} params={params} csrf={csrf} role={user.role} />
    else if (section==='suppliers'&&user.role==='purchaser')
      page=id?<Supplier params={params} id={id==='new'?undefined:id} csrf={csrf} role={user.role} />:<SupplierRegister params={params} />
    else page=section==='purchases'&&id?<PurchaseBatch key={id} id={id} params={params} csrf={csrf} role={user.role} />:<Purchases params={params} csrf={csrf} role={user.role} />
  } else if (standardList) {
    page=<Orders params={params} office owner={owner} csrf={csrf} drafts={!user.portal_pricing} position={orderPosition}/>
  } else if (standard&&section==='journal') {
    page=id==='new'&&[...params.keys()].every(k=>k==='fresh')?<NewOrder user={user} csrf={csrf} params={params}/>:
      <><PageBack href="#/"/><Problem>Для этой ссылки нужен журнал нарядов.</Problem></>
  } else if (section==='orders') {
    if (id==='new') page=<NewOrder key={[params.get('pickup'),params.get('clinic'),params.get('draft')].join(':')} user={user} csrf={csrf} params={params} />
    else if (id) page=<Order id={id} params={params} user={user} csrf={csrf} />
      else page=<Orders params={params} office={clinical} owner={owner} csrf={csrf} position={clinical?orderPosition:null} />
  } else if (section==='production' && clinical) {
    page=<ProductionQueue overviewOnly={!owner} piecework={user.piecework} csrf={csrf} orderId={params.get('order')} from={params.get('from')} />
  } else if (section==='technicians' && owner) {
    page=<Technicians csrf={csrf} />
  } else if (section==='staff' && owner) {
    page=<Staff csrf={csrf} />
  } else if (section==='clinics' && clinical) {
    const clinicMode=params.get('mode')
    if (!id) page=<Clinics csrf={csrf} owner={owner} journal={user.journal} search={clinicSearch} onSearch={setClinicSearch} />
    else if (clinicMode==='pricing'&&owner) page=<ClinicPricing id={id} csrf={csrf} />
    else if (clinicMode==='doctors') page=<ClinicDoctors id={id} csrf={csrf} owner={owner} />
    else if (clinicMode==='branches') page=<ClinicBranches id={id} csrf={csrf} owner={owner} />
    else page=<ClinicWorkspace key={id+'-'+clinicMode} id={id} mode={clinicMode} params={params} user={user} csrf={csrf} refreshCount={summary.refresh} />
  } else if (section==='settings' && owner) {
    page=user.journal&&id==='start'?<OwnerStart key={user.lab_id} csrf={csrf} refreshSession={refresh} />:
      user.journal&&id==='import'?<TrialImport csrf={csrf} />:
      id==='calendar'?<ProductionCalendar csrf={csrf} />:
      user.journal&&id==='observations'?<PilotObservations csrf={csrf} />:
      <Settings csrf={csrf} refreshSession={refresh} journal={user.journal} scanner={summary.data?.cad} />
  } else if (section==='subscription' && owner) {
    page=<Subscription csrf={csrf} refreshSession={refresh} />
  } else if (section==='catalog'&&clinical&&!id) {
    page=<Catalog office journal={!!user.journal} owner={owner} csrf={csrf}/>
  } else if (section==='catalog' && owner) {
    page=id?<CatalogEditor id={id==='new'?undefined:id} csrf={csrf} request={user.journal&&params.get('request')}
      order={!user.journal&&params.get('order')}/>:<Catalog csrf={csrf} />
  } else if (section==='messages') {
    page=<MessagesWorkspace id={id} params={params} user={user} csrf={csrf} refreshCount={summary.refresh} />
  } else if (section==='documents') {
    page=id==='preparation'&&clinical&&user.journal&&params.get('mode')==='month'?<MonthlyDocuments csrf={csrf} owner={owner} params={params} />
      : id==='preparation'&&clinical?<BillingPreparations csrf={csrf} journal={user.journal} />
      : id==='new'&&clinical?<NewDocument csrf={csrf} params={params} />
      : id&&clinical&&params.get('mode')==='edit'?<DocumentEditor id={id} params={params} csrf={csrf} owner={owner} />
      : id?<Document id={id} user={user} csrf={csrf} params={params} />:<Documents user={user} params={params} />
  } else if (section==='analytics'&&owner&&!id) {
    page=<Analytics key={params.toString()} params={params} />
  } else if (section==='finance'&&clinical&&!owner) {
    page=<Documents user={user} params={params} reception />
  } else if (section==='finance' && owner) {
    page=id==='reconciliation'?<Reconciliation csrf={csrf} key={params.toString()} params={params} />:
      id==='advances'?<ClinicAdvances key={params.toString()} params={params} csrf={csrf} />:
      id==='profitability'?<Profitability key={params.toString()} params={params} />:<Documents finance user={user} params={params} />
  } else if (section==='stock' && owner) {
    page=id?<Material params={params} id={id} csrf={csrf} />:<Stock workspace={user.lab_id+':'+user.id} params={params} csrf={csrf} />
  } else if (section==='purchases' && owner) {
    page=id?<PurchaseBatch key={id} id={id} params={params} csrf={csrf} />:<Purchases params={params} csrf={csrf} />
  } else if (section==='suppliers' && owner) {
    page=id?<Supplier params={params} id={id==='new'?undefined:id} csrf={csrf} />:<SupplierRegister params={params} />
  } else if (section==='logistics') {
    page=id==='routes'?(owner?<CourierPlanner key={params.toString()} csrf={csrf} initialDay={params.get('date')}
      initialCourier={params.get('courier')} showInputs={params.get('inputs')==='1'} />:<Logistics user={user} params={params} csrf={csrf} />):
      id==='couriers'?(owner?<CourierStaff csrf={csrf} />:<Logistics user={user} params={params} csrf={csrf} />):
      id==='new' ? <NewLogistics key={[params.get('order'),params.get('kind')].join(':')} user={user} csrf={csrf} params={params} />
      : id ? <LogisticsItem id={id} csrf={csrf} user={user} routeDay={params.get('route_day')} /> : <Logistics user={user} params={params} csrf={csrf} />
  } else if (user.journal&&!owner) {
    page=<><PageBack href="#/"/><Problem>Раздел недоступен для этого рабочего места.</Problem></>
  } else if (clinical) page=<Orders params={new URLSearchParams()} office owner={owner} csrf={csrf} position={orderPosition} />
  else page=<OrdersHome />
  async function onLogout() {
    await logout.send('logout',{},async()=>{
      if (courier) clearCourierStorage(user)
      window.history.replaceState(null,'','/#/')
      await refresh()
    })
  }
  async function onWorkspace(space) {
    await logout.send('workspace-select',{id:space.id},async()=>{
      if (courier) clearCourierStorage(user)
      const home={technician:'production',courier:'logistics',accountant:'finance',storekeeper:'stock',purchaser:'purchases',controller:'quality'}
      window.history.replaceState(null,'','/#/'+(home[space.role]??''))
      await refresh()
    })
  }
  return <CadTransferProvider key={csrf} csrf={csrf}><OfficeFiles key={[user.lab_id,user.id,user.role].join(':')}><SidebarProvider style={{'--sidebar-width':'224px','--sidebar-width-mobile':'264px'}}>
    <Navigation user={user} route={route} workspaces={session.workspaces} staffWorkspaces={session.staff_workspaces}
      onWorkspace={onWorkspace} onLogout={onLogout} />
    <SidebarInset className="workspace">
      <header className="topline no-print"><SidebarTrigger className="md:hidden" aria-label="Открыть меню" />
        <WorkspaceTitle session={session} onWorkspace={onWorkspace}/>
        <span className="max-sm:hidden" aria-hidden="true">/</span><span className="truncate text-foreground max-sm:hidden">{crumbs}</span>
        {clinical?<OfficeTools owner={owner} section={section} notifications={notifications}/>:notifications}</header>
      <div className="workspace-content" onClick={openListRecord} key={journal&&id!=='new'?'journal-list':section+'/'+(id ?? '')+'/'+(params.get('mode')??'')+'/'+(params.get('date')??'')+'/'+(section==='production'?params.get('order')??'':'')}>
        <Problem>{logout.error}</Problem>
        <TransferNotice route={route} />
        {owner&&section!=='settings'&&<CadWarning health={summary.data?.cad} />}
        {section!=='subscription'&&<SubscriptionNotice state={session.subscription_state} owner={owner} />}
        <Suspense fallback={<Loading />}>
          {!id&&(supportSection||section==='notifications'||clinical&&section==='messages'||owner&&['staff','settings'].includes(section))&&
            <PageBack href={route.origin}/>}
          {page}
        </Suspense>
      </div>
    </SidebarInset>
  </SidebarProvider></OfficeFiles></CadTransferProvider>
}

function App() {
  const [session,setSession] = useState(null)
  const [error,setError] = useState('')
  const [offlineRoute,setOfflineRoute] = useState(null)
  const [route,setRoute] = useState(locationState)
  async function refresh() {
    setError('')
    try {
      const current=await api()
      selectLabTime(current.user)
      setActiveWorkspace(current.user?.id??null,current.user?.zone_revision)
      const saved=readOfflineCourierRoute()
      if (saved && (current.user?.role!=='courier' || current.user.id!==saved.userId)) clearOfflineCourierRoute()
      setOfflineRoute(null)
      setSession(current)
      setRoute(locationState())
    } catch (failure) {
      const saved=failure instanceof TypeError ? readOfflineCourierRoute() : null
      if (saved) selectLabTime(saved)
      setOfflineRoute(saved)
      if (!saved) setError(failure.message)
    }
  }
  useEffect(()=>{
    refresh()
    warmEntry(modules,window.location.hash)
    const changed = () => setRoute(previous=>locationState(previous))
    window.addEventListener('hashchange',changed)
    return ()=>window.removeEventListener('hashchange',changed)
  },[])
  useEffect(()=>{
    const user=session?.user
    if (user?.role!=='clinic') return
    const controller=new AbortController()
    let checking=false
    async function checkAccess() {
      if (checking||document.visibilityState==='hidden') return
      checking=true
      try {
        const next=await api('session',{},{signal:controller.signal})
        if (controller.signal.aborted) return
        if (next.user?.id!==user.id||next.user?.clinic_doctor_id!==user.clinic_doctor_id||
            next.user?.zone_revision!==user.zone_revision||next.csrf!==session.csrf) {
          window.history.replaceState(null,'','/#/')
          selectLabTime(next.user)
          setActiveWorkspace(next.user?.id??null,next.user?.zone_revision)
          setSession(next)
          setRoute(locationState())
        } else if (JSON.stringify(next.workspaces)!==JSON.stringify(session.workspaces)) {
          setSession(next)
        }
      } catch {
        // A dropped connection does not change rights. Check again on reconnect.
      } finally { checking=false }
    }
    const timer=setInterval(checkAccess,20000)
    const events=['focus','pageshow','online','dental:check-access']
    for (const event of events) window.addEventListener(event,checkAccess)
    document.addEventListener('visibilitychange',checkAccess)
    return ()=>{
      controller.abort()
      clearInterval(timer)
      for (const event of events) window.removeEventListener(event,checkAccess)
      document.removeEventListener('visibilitychange',checkAccess)
    }
  },[session])
  if (error) return <main className="mx-auto max-w-lg space-y-3 p-6"><Problem>{error}</Problem><Button variant="outline" onClick={refresh}>Повторить</Button></main>
  if (offlineRoute) return <OfflineCourierWorkspace entry={offlineRoute} reconnect={refresh} />
  if (!session) return <Loading />
  if (!session.user) return <Access session={session} route={route} refresh={refresh} />
  if (route.section==='join-clinic'&&route.id) return <Suspense fallback={<Loading />}>
    <ClinicWorkspaceJoin key={route.id} token={route.id} session={session} refresh={refresh} />
  </Suspense>
  return <ColumnScope.Provider value={[session.user.lab_id,session.user.id,session.user.role,route.section].join(':')}>
    <Workspace key={[session.user.id,session.user.clinic_doctor_id,session.user.zone_revision].join('/')} session={session} route={route} refresh={refresh} />
  </ColumnScope.Provider>
}

createRoot(document.getElementById('root')).render(<App />)
