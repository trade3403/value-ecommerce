import test from 'node:test'
import assert from 'node:assert/strict'
import { eventKindLabel, financeLabel, voucherKindLabel, voucherStateLabel } from '../src/display-labels.mjs'

test('merchant labels hide raw internal codes', () => {
  assert.equal(voucherKindLabel('gift_grant'), '礼包发放')
  assert.equal(voucherStateLabel('released'), '已入账')
  assert.equal(eventKindLabel('mystery_event'), '其他记录')
  assert.equal(financeLabel('unknown_finance_code'), '其他')
})
