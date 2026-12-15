import { cloneElement, createElement, Fragment, isValidElement, type ReactNode } from "react"
import {
  Archive, ArrowLeft, ArrowRight, ArrowRightLeft, Ban, BookOpen, Boxes, Building2,
  Calculator, CalendarDays, ChartNoAxesColumn, Check, CircleCheck, CircleHelp,
  ClipboardCheck, ClipboardList, Clock3, Copy, Download, Eraser, Eye, EyeOff,
  Factory, FileText, History, Link2, ListChecks, LogIn, MessageCircle,
  MousePointerClick, Navigation, PackageCheck, Paperclip, Pause, Pencil, Phone, Play, Plus, Printer,
  RefreshCw, RotateCcw, Route, Save, Search, Send, Settings2, ShoppingCart,
  SlidersHorizontal, Square, Trash2, Truck, Undo2, Upload, UserPlus, Users, Wallet, X, type LucideIcon,
} from "lucide-react"

// Specific destinations before common verbs. Match the visible action, never an
// aria-label that might describe an icon-only trigger or include a record name.
const actions: [RegExp, LucideIcon][] = [
  [/^(выручка и затраты|рентабельность|выработка|сводка)/, ChartNoAxesColumn],
  [/^(загрузка производства|занять станок|освободить станок)/, Factory],
  [/^(исполнители|сотрудники|техники)/, Users],
  [/^фильтры/, SlidersHorizontal],
  [/^позвонить/, Phone],
  [/^навигатор/, Navigation],
  [/^оценить время/, Clock3],
  [/^(версия |мои черновики|операция|на примерку|вставить задание)/, ClipboardList],
  [/^(новое обращение|прочитать все)/, MessageCircle],
  [/^(обратный забор)/, Truck],
  [/^(прислали ссылку|подключиться)/, Link2],
  [/^возобновить/, Play],
  [/^стоп$/, Square],
  [/^откатить/, Undo2],
  [/^требуют внимания/, CircleHelp],
  [/^(csv|pdf)/, Download],
  [/^(назад|вернуться|предыдущ|прошлый|более ранние|к |ко |в начало)/, ArrowLeft],
  [/^(далее|дальше|следующ|более новые|перейти|продолжить)/, ArrowRight],
  [/^(отмена|закрыть|close$)/, X],
  [/^в архив/, Archive],
  [/^(удалить|убрать|отбросить)/, Trash2],
  [/^(запретить|отозвать|отключить|выключить|блокировать|исключить|отклонить|без начисления)/, Ban],
  [/^(вернуть|отменить|сторнировать|снять (зачет|назначение|допуск|вопрос))/, Undo2],
  [/^(сбросить|восстановить)/, RotateCcw],
  [/^(очистить|снять выбор|снять все)/, Eraser],
  [/^(обновить|повторить|пересчитать)/, RefreshCw],
  [/^(сохран|зафиксировать)/, Save],
  [/^(напечатать|распечатать|печать)/, Printer],
  [/^(скопир|копир|как в прошлый раз)/, Copy],
  [/^(связать|связь|привязать|ссылка|совместить)/, Link2],
  [/^(пригласить|создать приглашение|еще приглашение|назначить|сменить курьера)/, UserPlus],
  [/^(выдать|выдавать|выдача|сдать|передать|принять отправлен|зарегистрировать)/, PackageCheck],
  [/^(записать оплат|учесть|оплат|платеж|поступления|зачесть|сверка|подписка|отметить оплат)/, Wallet],
  [/^(поставщик|клиник)/, Building2],
  [/^(материал|заготовка|изделие|склад)/, Boxes],
  [/^закуп/, ShoppingCart],
  [/^(маршрут|рассчитать маршрут)/, Route],
  [/^(курьер|вызвать курьера|оформить забор|оформить доставку)/, Truck],
  [/^(общи[ей] чат|сообщени|переписка|обращения|ответить|мессенджеры|входящие)/, MessageCircle],
  [/^(отправ|сообщить|запросить|опубликовать|предложить)/, Send],
  [/^(прикрепить|приложить)/, Paperclip],
  [/^(загрузить|импорт)/, Upload],
  [/^(скачать|экспорт|выгрузить)/, Download],
  [/^(добавить|создать|новый|новая|еще |в новый|в отдельный)/, Plus],
  [/^(войти|кабинет|активировать)/, LogIn],
  [/^(настроить|автоподбор|дополнительно|дополнительные)/, Settings2],
  [/^(редактировать|изменить|исправить|скорректировать|указать|ввести|заполнить|задать|уточнить)/, Pencil],
  [/^(заменить|перенести|разъединить|перевести|по отдельности)/, ArrowRightLeft],
  [/^(найти|искать|поиск)/, Search],
  [/^(скрыть|свернуть)/, EyeOff],
  [/^(открыть|показать|предпросмотр|рассмотреть)/, Eye],
  [/^(выбрать|выбрано|отметить|все изделия|все места)/, ListChecks],
  [/^(провер|сверить|сравнить|контроль|повторный контроль|слепок проверен)/, ClipboardCheck],
  [/^(принять|готово|подтвердить|завершить|согласовать|разрешить|сверено)/, CircleCheck],
  [/^(применить|оставить|понятно|включить|взять сумму)/, Check],
  [/^(прайс|каталог)|· прайс$/, BookOpen],
  [/^(счет|акт |документ|файлы|выпустить|оформить|подготов|сформировать|текущая редакция)/, FileText],
  [/^(заказ|наряд|позиции|операции|листы|состав|собрать|все |по заказам)/, ClipboardList],
  [/^(рассчитать|считаем|данные для расчета|скидка)/, Calculator],
  [/^(история|последн)/, History],
  [/^календарь/, CalendarDays],
  [/^(пауза|приостановить|поставить на паузу)/, Pause],
  [/^(взять|запустить|первый запуск|начать)/, Play],
  [/^(ожидание|отложить|ждем|поставить в очередь)/, Clock3],
  [/^(обратиться|подать рекламацию|рекламация|нужна|решить|разобрать)/, CircleHelp],
]

// Only plain text and inline text wrappers are eligible. Any other child
// (including a Lucide component, loading indicator or SVG) owns its own layout.
function plainLabel(node: ReactNode): string | null {
  if (node == null || typeof node === "boolean") return ""
  if (typeof node === "string" || typeof node === "number") return String(node)
  if (Array.isArray(node)) {
    const parts = node.map(plainLabel)
    return parts.includes(null) ? null : parts.join("")
  }
  if (isValidElement<{ children?: ReactNode }>(node) && (node.type === Fragment || node.type === "span"))
    return plainLabel(node.props.children)
  return null
}

export function actionContent(children: ReactNode, asChild: boolean, submit: boolean) {
  const link = asChild && isValidElement<{ children?: ReactNode }>(children) && children.type === "a" ? children : null
  if (asChild && !link) return children
  const content = link ? link.props.children : children
  const label = plainLabel(content)?.trim().toLowerCase().replace(/ё/g, "е")
  if (!label || !/[а-яa-z]/.test(label) || /^(сегодня|завтра|этот месяц)$/.test(label)) return children
  const Icon = actions.find(([pattern]) => pattern.test(label))?.[1] ??
    (link ? ArrowRight : submit ? Check : MousePointerClick)
  const icon = createElement(Icon, { "aria-hidden": true })
  return link ? cloneElement(link, {}, icon, content) : createElement(Fragment, null, icon, content)
}
