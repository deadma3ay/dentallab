const content = (element,tag) => element.querySelector(':scope > '+tag)?.textContent.trim() || ''

export function readConstructionInfo(text) {
  if (/<!DOCTYPE|<!ENTITY/i.test(text)) throw new Error('В файле есть неподдерживаемые объявления XML.')
  const xml=new DOMParser().parseFromString(text,'application/xml')
  const root=xml.documentElement
  if (!['ConstuctionInfo','ConstructionInfo'].includes(root.tagName)||xml.querySelector('parsererror'))
    throw new Error('Выберите .constructionInfo, сохранённый в exocad.')
  const design=content(root,'DesignGUID').toLowerCase().replace(/^\{|\}$/g,'')
  if (!/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/.test(design))
    throw new Error('В файле отсутствует идентификатор конструкции exocad.')
  const files=[...root.querySelectorAll(':scope > ConstructionFileList > ConstructionFile')]
  if (!files.length||files.length>100) throw new Error('В файле должно быть от 1 до 100 деталей.')
  const parts=files.map(file=>({
    material:(content(file,'MaterialName')||content(file,'Material')).slice(0,120),
    type:content(file,'PartType').slice(0,80),
    teeth:[...new Set([...file.querySelectorAll(':scope > ToothNumbers > int')]
      .map(node=>node.textContent.trim()).filter(value=>/^[1-4][1-8]$/.test(value)))],
  }))
  return {design,parts}
}
