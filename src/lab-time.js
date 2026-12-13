// The session identifies the active laboratory, including after a doctor switches clinics.
const fallback = 'Asia/Yekaterinburg'
let current = fallback
let city = 'Екатеринбург'

export function selectLabTime(profile) {
  current = profile?.time_zone || fallback
  city = profile?.zone_label || (current === fallback ? 'Екатеринбург' : current)
}
export const labTimeZone = () => current
export const labCity = () => city

// Module-level formatters must follow workspace changes without a page reload.
export function zonedFormatter(locale, options = {}) {
  let formatter, zone
  return {
    format(value) {
      if (!formatter || zone !== current) {
        formatter = new Intl.DateTimeFormat(locale, { ...options, timeZone: current })
        zone = current
      }
      return formatter.format(value)
    },
  }
}
const calendar = zonedFormatter('sv-SE')
export const labDay = (value = new Date()) => calendar.format(value)
