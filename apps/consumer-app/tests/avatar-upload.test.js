import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { consumerApi } from '../src/api/consumer.js'
import { setConsumerToken, clearConsumerToken } from '../src/api/client.js'

const TOKEN = 'd'.repeat(64)

test('profile page opens real avatar upload instead of a closed toast', () => {
  const profile = readFileSync(new URL('../src/components/ProfilePage.vue', import.meta.url), 'utf8')
  const mine = readFileSync(new URL('../src/components/MinePage.vue', import.meta.url), 'utf8')
  assert.equal(profile.includes('头像上传尚未开放'), false)
  assert.match(profile, /uploadAvatar/)
  assert.match(profile, /chooseImage/)
  assert.match(mine, /avatar_url/)
})

test('avatar upload posts image bytes to the consumer profile avatar route', async () => {
  const previousFetch = globalThis.fetch
  let seen
  globalThis.uni = {
    getStorageSync: () => TOKEN,
    setStorageSync() {},
    removeStorageSync() {},
  }
  setConsumerToken(TOKEN)
  globalThis.fetch = async (url, options) => {
    seen = { url, options }
    return {
      status: 200,
      async text() {
        return JSON.stringify({
          data: {
            public_id: 'pub-1',
            nickname: '小红',
            avatar_url: '/api/app/v1/avatars/' + 'a'.repeat(32) + '.jpg',
          },
        })
      },
    }
  }
  try {
    const bytes = new Uint8Array([0xff, 0xd8, 0xff]).buffer
    const data = await consumerApi.profile.uploadAvatar(bytes, 'image/jpeg')
    assert.equal(seen.url, '/api/app/v1/profile/avatar')
    assert.equal(seen.options.method, 'POST')
    assert.equal(seen.options.headers.Authorization, `Bearer ${TOKEN}`)
    assert.equal(seen.options.headers['Content-Type'], 'image/jpeg')
    assert.equal(data.avatar_url.startsWith('/api/app/v1/avatars/'), true)
  } finally {
    globalThis.fetch = previousFetch
    clearConsumerToken()
  }
})
