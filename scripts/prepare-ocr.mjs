import { copyFile, mkdir } from 'node:fs/promises'

const output = new URL('../public/ocr/', import.meta.url)
const modules = new URL('../node_modules/', import.meta.url)
await mkdir(new URL('lang/',output), { recursive:true })

const files = [
  ['tesseract.js/dist/worker.min.js','worker.min.js'],
  ...['lstm','simd-lstm','relaxedsimd-lstm'].flatMap(variant => ['wasm','wasm.js'].map(extension => {
    const name='tesseract-core-'+variant+'.'+extension
    return ['tesseract.js-core/'+name,name]
  })),
  ...['rus','eng'].map(language => {
    const filename=language+'.traineddata.gz'
    return ['@tesseract.js-data/'+language+'/4.0.0_best_int/'+filename,'lang/'+filename]
  }),
]
await Promise.all(files.map(([source,target])=>copyFile(new URL(source,modules),new URL(target,output))))
