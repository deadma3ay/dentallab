export const foldName=value=>value.trim().toLocaleLowerCase('ru').replaceAll('ё','е')

// Keep the same name parts as orderPerformerSearch. All of them must
// refer to one person, even when several technicians work on the order.
export function workerMatch(value) {
  if (!value.trim()) return ()=>false
  const words=foldName(value).split(/\s+/)
  const parts=words.length>4?[...words.slice(0,3),words.slice(3).join(' ')]:words
  return name=>{
    const text=foldName(name||'')
    return parts.every(word=>text.includes(word))
  }
}
