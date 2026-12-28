import { getConsumerToken } from '../api/client.js'
import { hasRealConsumerApi } from './consumer-api-mode.js'
import { isRestoreRouteAllowed } from './global-state.js'

export function needsConsumerLogin() {
  return hasRealConsumerApi() && !getConsumerToken()
}

export function isConsumerUnauthenticated(err) {
  const status = Number(err?.status) || 0
  const code = String(err?.code || '')
  return status === 401 || code === 'UNAUTHENTICATED' || code === 'HTTP_401'
}

export function currentConsumerRoute() {
  try {
    const pages = typeof getCurrentPages === 'function' ? getCurrentPages() : []
    const current = pages[pages.length - 1]
    if (current?.route) {
      const options = current.options && typeof current.options === 'object' ? current.options : {}
      const query = Object.keys(options)
        .filter((key) => options[key] != null && String(options[key]) !== '')
        .map((key) => `${encodeURIComponent(key)}=${encodeURIComponent(String(options[key]))}`)
        .join('&')
      return `/${current.route}${query ? `?${query}` : ''}`
    }
  } catch {
    /* fall through to hash */
  }
  if (typeof location !== 'undefined') {
    const hash = String(location.hash || '').replace(/^#/, '')
    if (hash.startsWith('/pages/')) return hash
  }
  return ''
}

export function goConsumerLogin(redirect) {
  const route = String(redirect || currentConsumerRoute() || '')
  const query = isRestoreRouteAllowed(route)
    ? `?mode=login&redirect=${encodeURIComponent(route)}`
    : '?mode=login'
  uni.navigateTo({
    url: `/pages/account/index${query}`,
    fail: () => uni.reLaunch({ url: `/pages/account/index${query}` }),
  })
}
