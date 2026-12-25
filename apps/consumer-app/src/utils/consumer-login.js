import { getConsumerToken } from '../api/client.js'
import { hasRealConsumerApi } from './consumer-api-mode.js'

export function needsConsumerLogin() {
  return hasRealConsumerApi() && !getConsumerToken()
}

export function isConsumerUnauthenticated(err) {
  const status = Number(err?.status) || 0
  const code = String(err?.code || '')
  return status === 401 || code === 'UNAUTHENTICATED' || code === 'HTTP_401'
}

export function goConsumerLogin() {
  uni.navigateTo({
    url: '/pages/account/index?mode=login',
    fail: () => uni.reLaunch({ url: '/pages/account/index?mode=login' }),
  })
}
