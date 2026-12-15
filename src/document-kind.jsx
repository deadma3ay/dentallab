import { FileCheck, FileText, ListTree } from 'lucide-react'

const icons={invoice:FileText,act:FileCheck,detail:ListTree,work_order:ListTree}

export function DocumentKind({kind}) {
  const Icon=icons[kind]??FileText
  return <span aria-hidden="true" className="doc-kind-icon" data-kind={kind}><Icon size={16}/></span>
}
