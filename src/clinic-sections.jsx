import { Button } from '@/components/ui/button'

export const clinicPath = (id,mode='overview') => '#/clinics/'+id+(mode==='overview'?'':'?mode='+mode)

export function isClinicActivityPath(path) {
  const match=/^#\/clinics\/[0-9a-f-]{36}\?(.+)$/.exec(path??'')
  return Boolean(match&&['orders','messages','documents','finance'].includes(new URLSearchParams(match[1]).get('mode')))
}

export function ClinicSections({ id,current,owner=true }) {
  const sections=[['overview','Обзор'],['orders','Заказы'],['doctors','Врачи'],['branches','Филиалы'],
    ...(owner?[['pricing','Прайс']]:[]),['messages','Сообщения'],['documents','Документы'],...(owner?[['finance','Финансы']]:[])]
  return <nav className="mb-4 flex flex-wrap gap-2" aria-label="Карточка клиники">
    {sections.map(([key,label])=><Button key={key} asChild variant={current===key?'secondary':'outline'}>
      <a aria-current={current===key?'page':undefined} href={clinicPath(id,key)}>{label}</a>
    </Button>)}
  </nav>
}
