import { Button } from '@/components/ui/button'

export function ClinicSections({ id,current }) {
  const sections=[['branches','Филиалы'],['doctors','Врачи'],['pricing','Прайс']]
  return <nav className="mb-4 flex flex-wrap gap-2" aria-label="Карточка клиники">
    {sections.map(([key,label])=><Button key={key} asChild variant={current===key?'secondary':'outline'}>
      <a aria-current={current===key?'page':undefined} href={'#/clinics/'+id+(key==='branches'?'':'?mode='+key)}>{label}</a>
    </Button>)}
  </nav>
}
