import { Building2, ClipboardList, FileText, LayoutDashboard, Tags, Stethoscope } from 'lucide-react'
import { RegisterSwitch } from './register-switch'

export const clinicPath = (id,mode='overview') => '#/clinics/'+id+(mode==='overview'?'':'?mode='+mode)

export function isClinicActivityPath(path) {
  const match=/^#\/clinics\/[0-9a-f-]{36}\?(.+)$/.exec(path??'')
  return Boolean(match&&['orders','messages','documents','finance'].includes(new URLSearchParams(match[1]).get('mode')))
}

export function ClinicSections({ id,current,owner=true }) {
  const sections=[
    ['overview','Обзор',LayoutDashboard],['orders','Наряды',ClipboardList],['doctors','Врачи',Stethoscope],
    ['branches','Филиалы',Building2],...(owner?[['pricing','Прайс',Tags]]:[]),['documents','Документы',FileText],
  ]
  const routes=Object.fromEntries(sections.map(([key])=>[key,clinicPath(id,key)]))
  return <div className="min-w-0 max-w-full overflow-x-auto">
    <RegisterSwitch label="Карточка клиники" sections={sections} routes={routes} active={current}/>
  </div>
}
