export function RegisterSwitch({label,sections,routes,active,onSelect}) {
  return <nav aria-label={label} className="register-switch inline-flex max-w-full items-stretch rounded-lg bg-secondary p-1">
    {sections.map(([key,title,Icon])=>
      <a key={key} href={routes[key]} onClick={event=>{
        if (!onSelect||event.defaultPrevented||event.button!==0||event.ctrlKey||event.metaKey||event.altKey||event.shiftKey) return
        event.preventDefault()
        if (key!==active) onSelect(routes[key])
      }} aria-current={active===key?'page':undefined}
        className="inline-flex min-h-9 items-center justify-center gap-2 rounded-md px-3 text-sm font-medium text-muted-foreground transition-colors hover:text-foreground aria-[current=page]:bg-white aria-[current=page]:text-primary aria-[current=page]:shadow-sm max-lg:min-h-11 max-sm:px-2 max-[380px]:px-1.5">
        <Icon className="size-4 shrink-0 max-sm:hidden" aria-hidden="true"/>{title}
      </a>)}
  </nav>
}
