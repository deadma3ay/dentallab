import { ShieldAlert, ShieldCheck } from 'lucide-react'
import { Badge } from '@/components/ui/badge'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card'
import { date } from './ui'

const notices = {
  expired:'Срок действия антивирусной базы истёк. Загрузка исходников приостановлена.',
  unavailable:'Проверка CAD недоступна. Загрузка исходников приостановлена.',
  failed:'Не удалось проверить обновления базы CAD.',
  expiring:'До остановки загрузки CAD осталось не больше трёх дней.',
  overdue:'Нет недавнего подтверждения проверки обновлений CAD.',
  old:'Выпуск базы CAD старше трёх дней. Проверьте обновления.',
}

export function CadWarning({ health }) {
  if (!health?.issue) return null
  return <a className="no-print mb-4 flex max-w-3xl items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-950"
    href="#/settings">
    <ShieldAlert className="mt-0.5 size-4 shrink-0" />
    <span>{notices[health.issue]} <span className="font-medium underline">Проверить состояние</span></span>
  </a>
}

export function CadHealth({ health:h }) {
  if (!h) return null
  const Icon=h.issue?ShieldAlert:ShieldCheck
  return <Card className="mb-4 max-w-3xl shadow-none" data-cad-health>
    <CardHeader>
      <CardTitle className="flex flex-wrap items-center gap-2"><Icon className="size-5" />
        Проверка файлов CAD
        <Badge variant={h.available?'secondary':'destructive'}>{h.available?'Загрузка доступна':'Загрузка закрыта'}</Badge>
      </CardTitle>
    </CardHeader>
    <CardContent className="space-y-3 text-sm">
      {h.issue&&<p role="status" className="font-medium text-amber-900">{notices[h.issue]} Сообщите в поддержку.</p>}
      <dl className="grid gap-3 sm:grid-cols-2">
        <div><dt className="text-muted-foreground">База ClamAV</dt>
          <dd>{h.version?'№ '+h.version+' от '+date(h.published,true):'Нет сведений'}</dd></div>
        <div><dt className="text-muted-foreground">Действует до</dt><dd>{date(h.expiry,true)}</dd></div>
        <div><dt className="text-muted-foreground">Проверка обновлений</dt>
          <dd>{h.running?'Выполняется':h.checked?date(h.checked,true):'Не подтверждена'}</dd></div>
        <div><dt className="text-muted-foreground">Источник проверки</dt>
          <dd>{{freshclam:'FreshClam',image:'Резервный · образ ClamAV'}[h.source]??'—'}</dd></div>
      </dl>
      {h.issue&&h.attempted&&h.attempted!==h.checked&&<p>Последняя попытка · {date(h.attempted,true)}</p>}
      <p className="text-muted-foreground">{h.activity?'Раз в сутки при работе в Dental проверяем обновления. ':''}
        Если база устареет, новые файлы нельзя будет загрузить. Ранее проверенные версии останутся доступны.</p>
    </CardContent>
  </Card>
}
