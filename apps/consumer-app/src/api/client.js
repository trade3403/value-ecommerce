import {
  ensureDemoSession,
  isApiUnavailableError,
  resolveDemoFallback,
} from './demo-client-fallback.js'
import { hasRealConsumerApi } from '../utils/consumer-api-mode.js'

const TOKEN_KEY = 'consumer_app_session_token'
const APP_ENV = import.meta.env || {}
const API_BASE = String(APP_ENV.VITE_CONSUMER_API_BASE_URL || '/api/app/v1').trim().replace(/\/+$/, '')

const MESSAGES = {
  API_NOT_CONFIGURED: '消费者 API 地址尚未配置。',
  NETWORK_ERROR: '无法连接消费者服务，请检查网络后重试。',
  CAPABILITY_DISABLED: '服务暂不可用。',
  SERVICE_UNAVAILABLE: '服务暂不可用，请稍后重试。',
  MAINTENANCE: '服务维护中。',
  INVALID_CREDENTIALS: '账号或密码不正确。',
  ACCOUNT_UNAVAILABLE: '该账号不可用，请更换账号或直接登录。',
  INVALID_REQUEST: '请求参数不正确。',
  VALIDATION_ERROR: '请求参数不正确。',
  INVALID_IMAGE: '请上传清晰的 JPG 或 PNG 图片。',
  IMAGE_INPUT_SIZE: '图片过大，请换一张较小的图片。',
  IMAGE_UNSUPPORTED_TYPE: '请上传 JPG 或 PNG 图片。',
  IMAGE_MIME_MISMATCH: '图片格式与内容不一致，请重新选择。',
  IMAGE_DIMENSIONS: '图片尺寸不符合要求，请换一张。',
  IMAGE_DECODE_FAILED: '图片无法读取，请重新选择。',
  IMAGE_ENCODE_FAILED: '图片处理失败，请重新选择。',
  RATE_LIMITED: '操作过于频繁，请稍后再试。',
  UNAUTHENTICATED: '登录状态已失效，请重新登录。',
  FORBIDDEN: '当前账号没有访问权限。',
  ACCESS_DENIED: '当前账号没有访问权限。',
  CATALOG_UNAVAILABLE: '正式商品目录接口尚未开放。',
  HTTP_404: '消费者服务尚未部署该接口。',
  HTTP_401: '登录状态已失效，请重新登录。',
  HTTP_403: '当前账号没有访问权限。',
  HTTP_422: '请求参数不正确。',
  HTTP_503: '服务暂不可用，请稍后重试。',
  NOT_FOUND: '记录不存在或不可访问。',
  ALREADY_APPLIED: '你已有进行中或已通过的入驻申请。',
  TASK_NOT_READY: '任务条件尚未完成，请先按说明完成操作。',
  REWARD_NOT_CONFIGURED: '该任务奖励尚未配置。',
  RULE_NOT_CONFIGURED: '礼包奖励规则尚未确认，当前不开放领取。',
  USE_SIGNIN_ENDPOINT: '请通过每日签到完成该任务。',
  USE_COMPLETE_ENDPOINT: '请通过任务完成入口领取奖励。',
}

export class ConsumerApiError extends Error {
  constructor(code, message, status = 0, payload = undefined) {
    super(message || MESSAGES[code] || '服务暂时无法处理请求，请稍后重试。')
    this.name = 'ConsumerApiError'
    this.code = code
    this.status = status
    if (payload !== undefined) this.payload = payload
  }
}

export function isConsumerApiConfigured() {
  return API_BASE.length > 0
}

const TOKEN_RE = /^[a-f0-9]{64}$/

function readStoredConsumerToken(read) {
  try {
    const value = read() || ''
    return TOKEN_RE.test(value) ? value : ''
  } catch {
    return ''
  }
}

export function getConsumerToken() {
  try {
    if (typeof globalThis.uni?.getStorageSync === 'function') {
      const fromUni = readStoredConsumerToken(() => globalThis.uni.getStorageSync(TOKEN_KEY))
      if (fromUni) return fromUni
    }
    const fromLocal = readStoredConsumerToken(() => globalThis.localStorage?.getItem(TOKEN_KEY))
    if (fromLocal) return fromLocal
    return readStoredConsumerToken(() => globalThis.sessionStorage?.getItem(TOKEN_KEY))
  } catch { return '' }
}

export function setConsumerToken(token) {
  if (typeof token !== 'string' || !TOKEN_RE.test(token)) {
    throw new ConsumerApiError('INVALID_SESSION', '登录响应缺少有效会话凭据。')
  }
  let saved = false
  try {
    if (typeof globalThis.uni?.setStorageSync === 'function') {
      globalThis.uni.setStorageSync(TOKEN_KEY, token)
      saved = true
    }
  } catch { /* continue with browser storage */ }
  try {
    if (globalThis.localStorage) {
      globalThis.localStorage.setItem(TOKEN_KEY, token)
      saved = true
    }
  } catch { /* continue with session storage */ }
  try {
    if (globalThis.sessionStorage) {
      globalThis.sessionStorage.setItem(TOKEN_KEY, token)
      saved = true
    }
  } catch { /* ignore unavailable session storage */ }
  if (!saved) throw new ConsumerApiError('INVALID_SESSION', '当前浏览器无法安全保存登录状态。')
  queueMicrotask(() => {
    import('../utils/global-state.js')
      .then(({ handleSessionRestored }) => handleSessionRestored())
      .catch(() => { /* optional host */ })
  })
}

export function clearConsumerToken() {
  try { globalThis.uni?.removeStorageSync?.(TOKEN_KEY) } catch { /* storage can be unavailable during teardown */ }
  try { globalThis.localStorage?.removeItem(TOKEN_KEY) } catch { /* ignore */ }
  try { globalThis.sessionStorage?.removeItem(TOKEN_KEY) } catch { /* ignore */ }
}

function apiError(response, hadToken = false) {
  const status = response?.statusCode || 0
  const body = response?.data
  const code = typeof body?.code === 'string' ? body.code : `HTTP_${status}`
  const payload = body && typeof body === 'object' && body.data !== undefined ? body.data : undefined
  const statusMessage = MESSAGES[`HTTP_${status}`]
  const unauthenticated = status === 401 || code === 'UNAUTHENTICATED' || code === 'HTTP_401'
  const message = unauthenticated && !hadToken
    ? '请先登录。'
    : (MESSAGES[code] || statusMessage || body?.message || '服务暂时无法处理请求，请稍后重试。')
  return new ConsumerApiError(
    code,
    message,
    status,
    payload,
  )
}

async function fetchResponse(options) {
  const controller = new AbortController()
  const timeout = setTimeout(() => controller.abort(), options.timeout)
  try {
    const response = await fetch(options.url, {
      method: options.method,
      headers: options.header,
      body: options.data === undefined ? undefined : JSON.stringify(options.data),
      signal: controller.signal,
      credentials: 'same-origin',
    })
    const raw = await response.text()
    let data = raw
    try { data = raw ? JSON.parse(raw) : null } catch { /* preserve non-JSON error text for status-based handling */ }
    return { statusCode: response.status, data }
  } finally {
    clearTimeout(timeout)
  }
}

function tryDemoFallback(path, method, data, cause) {
  try {
    if (hasRealConsumerApi()) return undefined
    if (cause && !isApiUnavailableError(cause, cause.__response, method)) return undefined
    const payload = resolveDemoFallback(path, method, data)
    if (payload === undefined) return undefined
    ensureDemoSession()
    return payload
  } catch {
    return undefined
  }
}

export function consumerRequest(path, { method = 'GET', data, headers = {}, auth = true } = {}) {
  if (!API_BASE) return Promise.reject(new ConsumerApiError('API_NOT_CONFIGURED'))
  const requestHeaders = { Accept: 'application/json', ...headers }
  if (data !== undefined) requestHeaders['Content-Type'] = 'application/json'
  const token = auth ? getConsumerToken() : ''
  if (token) requestHeaders.Authorization = `Bearer ${token}`

  const options = {
      url: `${API_BASE}${path.startsWith('/') ? path : `/${path}`}`,
      method,
      data,
      header: requestHeaders,
      timeout: 12000,
  }
  const finish = (response, resolve, reject) => {
        const body = response?.data
        if (response.statusCode >= 200 && response.statusCode < 300 && body && typeof body === 'object' && body.data !== undefined) {
          resolve(body.data)
          return
        }
        if (response.statusCode === 401) {
          const hadToken = Boolean(token)
          const currentToken = getConsumerToken()
          // 未携带凭据的 401 是未登录，不是会话失效；避免商品详情被全局弹窗挡住。
          // 旧请求的 401 不得清掉刚登录写入的新会话。
          if (hadToken && currentToken === token) {
            clearConsumerToken()
            queueMicrotask(() => {
              import('../utils/global-state.js')
                .then(({ handleSessionExpired }) => {
                  let restore = ''
                  try {
                    const pages = typeof getCurrentPages === 'function' ? getCurrentPages() : []
                    const cur = pages?.[pages.length - 1]
                    if (cur?.route) restore = `/${cur.route}`
                    if (cur?.options && typeof cur.options === 'object') {
                      const q = new URLSearchParams()
                      Object.keys(cur.options).forEach((k) => {
                        if (cur.options[k] != null) q.set(k, String(cur.options[k]))
                      })
                      const qs = q.toString()
                      if (qs) restore += `?${qs}`
                    }
                  } catch { /* */ }
                  handleSessionExpired({ restoreRoute: restore, expiredToken: token })
                })
                .catch(() => { /* optional host */ })
            })
          }
        }
        const err = apiError(response, Boolean(token))
        err.__response = response
        reject(err)
  }

  return new Promise((resolve, reject) => {
    const failToDemo = (err) => {
      const demo = tryDemoFallback(path, method, data, err)
      if (demo !== undefined) resolve(demo)
      else reject(err)
    }
    if (typeof globalThis.uni?.request === 'function') {
      globalThis.uni.request({
        ...options,
        success: (response) => {
          const body = response?.data
          if (response.statusCode >= 200 && response.statusCode < 300 && body && typeof body === 'object' && body.data !== undefined) {
            resolve(body.data)
            return
          }
          finish(response, resolve, failToDemo)
        },
        fail: () => failToDemo(new ConsumerApiError('NETWORK_ERROR')),
      })
      return
    }
    fetchResponse(options)
      .then((response) => {
        const body = response?.data
        if (response.statusCode >= 200 && response.statusCode < 300 && body && typeof body === 'object' && body.data !== undefined) {
          resolve(body.data)
          return
        }
        finish(response, resolve, failToDemo)
      })
      .catch(() => failToDemo(new ConsumerApiError('NETWORK_ERROR')))
  })
}

export function consumerUpload(path, bytes, mime) {
  if (!API_BASE) return Promise.reject(new ConsumerApiError('API_NOT_CONFIGURED'))
  const token = getConsumerToken()
  if (!token) return Promise.reject(new ConsumerApiError('UNAUTHENTICATED', '请先登录。', 401))
  const url = `${API_BASE}${path.startsWith('/') ? path : `/${path}`}`
  return fetch(url, {
    method: 'POST',
    headers: {
      Accept: 'application/json',
      Authorization: `Bearer ${token}`,
      'Content-Type': mime || 'application/octet-stream',
    },
    body: bytes,
    credentials: 'same-origin',
  }).then(async (response) => {
    const raw = await response.text()
    let data = raw
    try { data = raw ? JSON.parse(raw) : null } catch { /* keep text */ }
    if (response.status >= 200 && response.status < 300 && data && typeof data === 'object' && data.data !== undefined) {
      return data.data
    }
    if (response.status === 401 && getConsumerToken() === token) {
      clearConsumerToken()
    }
    throw apiError({ statusCode: response.status, data }, true)
  }).catch((error) => {
    if (error instanceof ConsumerApiError) throw error
    throw new ConsumerApiError('NETWORK_ERROR')
  })
}
