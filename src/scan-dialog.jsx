import { lazy, Suspense } from 'react'
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog'

const ScanView=lazy(()=>import('./scan-view').then(module=>({default:module.ScanView})).catch(()=>({
  default:()=> <DialogContent><DialogTitle>Просмотр недоступен</DialogTitle>
    <p>Проверьте связь и перезагрузите страницу. Оригинал доступен в списке файлов.</p></DialogContent>,
})))

export function ScanDialog({files,selected,select,step=true}) {
  const first=files.find(file=>file.version_id===selected)
  if (!first) return null
  return <Dialog open onOpenChange={open=>{if (!open) select(null)}}>
    <Suspense fallback={<DialogContent><DialogTitle>Загружаем просмотр модели…</DialogTitle></DialogContent>}>
      <ScanView first={first} files={files} onSelect={step?select:undefined}/>
    </Suspense>
  </Dialog>
}
