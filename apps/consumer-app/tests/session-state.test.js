import test from 'node:test'
import assert from 'node:assert/strict'
import {
  handleSessionExpired,
  handleSessionRestored,
  subscribeGlobalState,
} from '../src/utils/global-state.js'

test('session restore clears the expired prompt without requiring a new route', async () => {
  const events = []
  const unsubscribe = subscribeGlobalState((event) => events.push(event?.type))
  try {
    handleSessionExpired({ restoreRoute: '/pages/mine/index' })
    handleSessionRestored()
    assert.deepEqual(events, ['session', 'session-clear'])
  } finally {
    unsubscribe()
  }
})
