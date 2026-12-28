// UTC API timestamps -> Beijing display time.
// Display only. Never use for payment or expiry calculations.
export function formatBeijingTime(value, fallback = '—') {
  if (value === null || value === undefined || value === '') return fallback
  if (typeof value !== 'string') return fallback
  const raw = value.trim()
  if (/^\d{4}-\d{2}-\d{2}$/.test(raw)) return raw
  const bare = /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d{1,3})?$/
  const explicit = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/i
  const normalized = bare.test(raw) ? raw.replace(' ', 'T') + 'Z' : explicit.test(raw) ? raw : null
  if (!normalized) return fallback
  const ms = Date.parse(normalized)
  if (!Number.isFinite(ms)) return fallback
  const d = new Date(ms + 28800000)
  const pad = n => String(n).padStart(2, '0')
  return d.getUTCFullYear() + '-' + pad(d.getUTCMonth() + 1) + '-' + pad(d.getUTCDate()) + ' ' + pad(d.getUTCHours()) + ':' + pad(d.getUTCMinutes()) + ':' + pad(d.getUTCSeconds())
}
