export async function resizedPhoto(file) {
  if (!file?.size||file.size>20000000||!['image/jpeg','image/png'].includes(file.type))
    throw new Error('Выберите JPEG или PNG размером до 20 МБ.')
  const original=await createImageBitmap(file)
  const canvas=document.createElement('canvas')
  const scale=Math.min(1,1400/Math.max(original.width,original.height))
  canvas.width=Math.max(1,Math.round(original.width*scale))
  canvas.height=Math.max(1,Math.round(original.height*scale))
  try {
    const context=canvas.getContext('2d',{alpha:false})
    context.fillStyle='#fff'
    context.fillRect(0,0,canvas.width,canvas.height)
    context.drawImage(original,0,0,canvas.width,canvas.height)
  } finally { original.close() }
  const url=canvas.toDataURL('image/jpeg',0.78)
  const encoded=url.slice(url.indexOf(',')+1)
  if (!encoded||encoded.length>1000000) throw new Error('Выберите фотографию меньшего размера.')
  return encoded
}
