import { getConsumerToken } from '../api/client.js'
import { hasRealConsumerApi } from './consumer-api-mode.js'

const validId = value =>
  /^[1-9][0-9]{0,19}$/.test(String(value ?? ''))

export async function reportVideoEvent(
  videoId, versionId, eventType, productId
) {
  // H5同源事件采集。原生APP另行验证。
  // #ifdef H5
  try {
    if (!hasRealConsumerApi()) return false

    const token = getConsumerToken()

    if (!token || !validId(videoId) ||
        !validId(versionId)) return false

    if (!['play_start', 'product_click']
      .includes(eventType)) return false

    if (eventType === 'product_click' &&
        !validId(productId)) return false

    const bytes = new Uint8Array(16)
    globalThis.crypto.getRandomValues(bytes)

    const eventKey = Array.from(
      bytes, b => b.toString(16).padStart(2, '0')
    ).join('')

    const body = {
      event_key: eventKey,
      event_type: eventType,
      version_id: String(versionId),
    }

    if (eventType === 'product_click') {
      body.product_id = String(productId)
    }

    const response = await fetch(
      `/api/app/v1/videos/${encodeURIComponent(videoId)}/events`,
      {
        method: 'POST',
        credentials: 'same-origin',
        keepalive: true,
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
          Authorization: `Bearer ${token}`,
        },
        body: JSON.stringify(body),
      }
    )

    if (!response.ok) return false

    const result = await response.json()

    return result?.data?.recorded === true

  } catch {
    // 统计失败不阻断播放和商品跳转。
    return false
  }
  // #endif

  // #ifndef H5
  return false
  // #endif
}
