import { ExternalLink } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { DeleteButton } from './ui'

function host(value) {
  if (!/^https:\/\/[^/@?#\s\\]+(?:[/?#][^\s\\]*)?$/u.test(value)||value.length>2048) return ''
  try {return new URL(value).hostname} catch {return ''}
}

// Keep private scan URLs out of the assignment and out of new drafts.
export function stripScanLinks(text) {
  const lines=text.split(/\r?\n/)
  const kept=lines.filter(line=>{
    const url=line.trim().replace(/^(?:ссылка(?: на (?:сканы|файлы|комплект))?|сканы|файлы)\s*:\s*/iu,'')
    return !host(url)
  })
  return kept.length===lines.length?text:kept.join('\n').trim()
}

// Older drafts may already carry a link. Never drop it on load or mistake it for a file.
export function linkWait(link,scans) {
  if (link.expired) return 'Уберите истёкшую ссылку, чтобы продолжить.'
  if (link.url&&!scans) return 'Прикрепите сканы или уберите ссылку из черновика.'
  return ''
}

export function SavedScanLink({link,remove,ready}) {
  const domain=host(link.url)
  return <section aria-label="Ссылка из черновика" className="flex flex-wrap items-center gap-2 text-sm">
    <span className="text-muted-foreground">{link.expired?'Ссылка из черновика истекла':'Ссылка из черновика'}</span>
    {ready&&domain&&!link.expired&&<Button asChild size="sm" variant="outline" className="h-auto min-h-9 max-w-full whitespace-normal py-2">
      <a href={link.url} target="_blank" rel="noopener noreferrer" referrerPolicy="no-referrer">
        <ExternalLink/><span className="min-w-0 [overflow-wrap:anywhere]">Открыть {domain}</span>
      </a>
    </Button>}
    <DeleteButton size="sm" onClick={remove}>Убрать ссылку</DeleteButton>
  </section>
}
