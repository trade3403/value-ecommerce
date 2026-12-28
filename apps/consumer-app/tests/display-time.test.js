import test from 'node:test'
import assert from 'node:assert/strict'
import { formatDisplayDate, formatDisplayTime } from '../src/utils/display-labels.js'
import { mapContributionEntry } from '../src/utils/contribution-map.js'

test('UTC timestamps display in Beijing time', () => {
  assert.equal(formatDisplayTime('2026-12-25 08:44:12'), '2026-12-25 16:44')
  assert.equal(formatDisplayTime('2026-12-23T09:08:19Z'), '2026-12-23 17:08')
  assert.equal(formatDisplayTime('2026-12-23T17:08:19+08:00'), '2026-12-23 17:08')
  assert.equal(formatDisplayTime('2026-12-23 20:30:00'), '2026-12-24 04:30')
  assert.equal(formatDisplayTime('2026-12-21 07:23'), '2026-12-21 07:23')
  assert.equal(formatDisplayDate('2026-12-21 16:00:00'), '2026-12-22')
})

test('contribution entries show Beijing occurrence time', () => {
  const mapped = mapContributionEntry({
    revision: '5',
    delta_units: '30',
    created_at: '2026-12-25 08:44:12',
  })
  assert.equal(mapped.occurred_at, '2026-12-25 16:44')
})
