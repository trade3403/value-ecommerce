const APP_ENV = (typeof import.meta !== 'undefined' && import.meta.env) ? import.meta.env : {}
const version = String(APP_ENV.VITE_CONSUMER_H5_ASSET_VERSION || 'preview')

export function catalogMediaUrl(url) {
  if (!url) return ''
  const value = String(url)
  if (/^https?:\/\//i.test(value) || value.startsWith('data:')) return value
  if (value.startsWith('/api/')) {
    const origin = typeof location !== 'undefined' && location.origin ? location.origin : ''
    return origin + value
  }
  return assetUrl(value.replace(/^\/+/, ''))
}

export function assetUrl(path) {
  const base = String(APP_ENV.BASE_URL || '/')
  const relative = String(path).replace(/^\/+/, '').replace(/^static\//, '')
  // Local/dev and root builds use Vite's /static. Release builds set
  // CONSUMER_H5_BASE=/consumer-app/releases/<sha>/ so base already scopes assets.
  const normalizedBase = base.endsWith('/') ? base : `${base}/`
  const assetRoot = normalizedBase === '/' ? '/static/' : `${normalizedBase}static/`
  const url = `${assetRoot}${relative}`
  const separator = url.includes('?') ? '&' : '?'
  return `${url}${separator}v=${encodeURIComponent(version)}`
}
