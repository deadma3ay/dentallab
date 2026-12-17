import { Ban, CircleCheck, CircleDot, Clock3 } from 'lucide-react'

export const headingStatusColors={
  active:'border-[#adbfeb] bg-[#eff3fd] text-[#254a9a]',
  wait:'border-[#dec095] bg-[#fff4e2] text-[#81531d]',
  cancel:'border-[#e8b3b8] bg-[#fff1f2] text-[#923944]',
  done:'border-[#9ccdbc] bg-[#eaf7f2] text-[#185c4a]',
}

const icons={active:CircleDot,wait:Clock3,cancel:Ban,done:CircleCheck}

export function HeadingStatus({children,tone='active',icon:Icon=icons[tone]}) {
  if (!children) return null
  return <span data-heading-status="" className={'inline-flex max-w-full items-center gap-1.5 rounded-md border px-2.5 py-1.5 text-sm font-semibold leading-5 '+headingStatusColors[tone]}>
    <Icon className="size-4 shrink-0" aria-hidden="true"/>
    <span className="min-w-0 [overflow-wrap:anywhere]">{children}</span>
  </span>
}

export function InvoiceHeadingStatus({doc}) {
  if (!doc||doc.kind!=='invoice'||(doc.can_view_payments===false&&!doc.cancelled_at)) return null
  const paid=Number(doc.applied_paid??doc.payments.reduce((sum,pay)=>sum+Number(pay.amount),0))
  const balance=Number(doc.effective_total??doc.total)-paid
  return <HeadingStatus tone={doc.cancelled_at?'cancel':balance<=0?'done':'wait'}>
    {doc.cancelled_at?'Отменён':balance<0?'Переплата':balance===0?'Оплачен':paid>0?'Частично оплачен':'Не оплачен'}
  </HeadingStatus>
}
