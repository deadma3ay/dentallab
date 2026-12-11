function labeled(lines, expressions) {
  for (const expression of expressions) {
    for (const line of lines) {
      const match=line.match(expression)
      if (match?.[1]?.trim()) return match[1].trim()
    }
  }
  return ''
}

function digits(text, label, lengths) {
  const match=text.match(new RegExp('(?:^|[^а-яё])(?:'+label+')[\\s:№.]*([0-9][0-9 \\t-]*)','iu'))
  const value=match?.[1].replace(/[^0-9]/g,'')??''
  return lengths.includes(value.length)?value:''
}

export function extractRequisites(input) {
  const text=input.replace(/\r/g,'').replace(/\u00a0/g,' ')
  const lines=text.split(/\n|;/).map(line=>line.trim()).filter(Boolean)
  const legalName=labeled(lines,[
    /^(?:полное\s+наименование|юридическое\s+наименование|наименование\s+организации|название|наименование)\s*[:–—-]\s*(.+)$/iu,
  ]) || lines.find(line=>/^(?:ООО|АО|ПАО|ИП|АНО|ГБУЗ|ФГБУ|Общество\s+с\s+ограниченной\s+ответственностью|Индивидуальный\s+предприниматель)\s+/iu.test(line)) || ''
  const address=labeled(lines,[/^(?:юр\.?\s*адрес|юридический адрес|адрес регистрации)\s*[:–—-]\s*(.+)$/iu,
    /^адрес\s*[:–—-]\s*(.+)$/iu])
  const delivery=labeled(lines,[/^(?:адрес доставки|фактический адрес)\s*[:–—-]\s*(.+)$/iu])
  const bank=labeled(lines,[/^(?:банк получателя|наименование банка|банк)\s*[:–—-]\s*(.+)$/iu])
  const mailing=labeled(lines,[/^почтовый адрес\s*[:–—-]\s*(.+)$/iu])
  const email=text.match(/[\w.+-]+@[\w.-]+\.[a-z]{2,}/i)?.[0]
  const phone=labeled(lines,[/^(?:контактный телефон|телефон|тел\.?)\s*[:–—-]\s*(.+)$/iu])
  return {
    name:legalName.slice(0,100),legal_name:legalName.slice(0,160),
    inn:digits(text,'ИНН',[10,12]),kpp:digits(text,'КПП',[9]),ogrn:digits(text,'ОГРНИП|ОГРН',[13,15]),
    bik:digits(text,'БИК',[9]),bank_account:digits(text,'расч[её]тный сч[её]т|р\\s*\\/\\s*с|р\\.\\s*сч\\.',[20]),
    correspondent_account:digits(text,'корреспондентский сч[её]т|корр\\.\\s*сч[её]т|к\\s*\\/\\s*с',[20]),
    address:address.slice(0,240),delivery_address:delivery.slice(0,240),bank_name:bank.slice(0,160),
    mailing_address:mailing.slice(0,240),phone:phone.slice(0,40),email:email?.slice(0,254)??'',
    signer_name:labeled(lines,[/^фио\s+(?:подписанта|руководителя)\s*[:–—-]\s*(.+)$/iu]).slice(0,160),
    signer_position:labeled(lines,[/^должность(?:\s+подписанта)?\s*[:–—-]\s*(.+)$/iu]).slice(0,100),
    signer_authority:labeled(lines,[/^основание(?:\s+полномочий)?\s*[:–—-]\s*(.+)$/iu]).slice(0,240),
  }
}
