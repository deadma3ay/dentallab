import { useState } from 'react'
import { Button } from '@/components/ui/button'

export function RequestText({expired,received=true}) {
  const message=expired?'Здравствуйте! Срок действия ссылки на сканы истёк. Пришлите, пожалуйста, новую ссылку на комплект.':
    'Здравствуйте! '+(received?'Получили сканы. ':'')+'Пришлите, пожалуйста, задание по каждой работе. Укажите точное название из прайса или артикул.\n\nРабота: \nЗубы FDI: \nМатериал: \nОттенок: \nСрок: дд.мм.гггг'
  const [note,setNote]=useState('')
  return <div className="space-y-2 rounded-lg border bg-muted/40 p-3 text-sm">
    <strong>{expired?'Нужна новая ссылка':'Нет задания врача'}</strong>
    <p className="whitespace-pre-line">{message}</p>
    <Button size="sm" variant="outline" type="button" onClick={async()=>{
      try { await navigator.clipboard.writeText(message);setNote('Скопировано. Отправьте запрос в переписку с врачом.') }
      catch { setNote('Выделите и скопируйте текст выше.') }
    }}>Скопировать запрос</Button>
    {note&&<p role="status">{note}</p>}
  </div>
}
