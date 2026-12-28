import test from 'node:test'
import assert from 'node:assert/strict'
import {
  nextCampaignProgressPayload,
  restoreCampaignWatchState,
  boundCancelTarget
} from '../src/utils/reward-campaign-progress.js'

test('heartbeat retry reuses the same sequence and body', async () => {
  const session = {
    session_key: 'a'.repeat(64),
    playback_token: 'b'.repeat(64),
    last_sequence: 3
  }
  const first = nextCampaignProgressPayload(session, null, 1200, 'watching')
  assert.equal(first.sequence, 4)

  let attempts = 0
  let pending = first
  const seen = []

  async function send(payload) {
    attempts += 1
    seen.push({ ...payload })
    if (attempts === 1) {
      const err = new Error('NETWORK_ERROR')
      err.code = 'NETWORK_ERROR'
      throw err
    }
    return { last_sequence: payload.sequence, valid_watch_ms: 900, state: 'watching' }
  }

  let result = null
  for (let i = 0; i < 3; i++) {
    try {
      result = await send(nextCampaignProgressPayload(session, pending, 1800, 'watching'))
      pending = null
      break
    } catch {
      pending = first
    }
  }

  assert.equal(attempts, 2)
  assert.deepEqual(seen[0], seen[1])
  assert.equal(seen[1].sequence, 4)
  assert.equal(seen[1].position_ms, 1200)
  assert.equal(result.last_sequence, 4)
})

test('restore keeps confirmed sequence and position', () => {
  const restored = restoreCampaignWatchState({
    state: 'watching',
    last_sequence: 5,
    last_position_ms: 2400,
    valid_watch_ms: 1800
  })
  assert.equal(restored.last_sequence, 5)
  assert.equal(restored.last_position_ms, 2400)
  assert.equal(restored.valid_watch_ms, 1800)
  assert.equal(restored.ready, false)
})

test('ready restore stays claimable', () => {
  const restored = restoreCampaignWatchState({
    state: 'ready',
    last_sequence: 8,
    last_position_ms: 3000,
    valid_watch_ms: 3000,
    can_claim: true
  })
  assert.equal(restored.ready, true)
  assert.equal(restored.last_sequence, 8)
})

test('cancel retry stays bound to original session', () => {
  const current = { session_key: 'new-session' }
  const bound = boundCancelTarget(current, 'old-session', 2, 9)
  assert.equal(bound.session_key, 'old-session')
  assert.equal(bound.generation, 2)
})
