import test from 'node:test'
import assert from 'node:assert/strict'
import { eventKindLabel, fieldDisplay, financeLabel, voucherKindLabel, voucherStateLabel } from '../src/display-labels.mjs'

test('admin labels hide raw internal codes', () => {
  assert.equal(voucherKindLabel('gift_grant'), '礼包发放')
  assert.equal(voucherStateLabel('released'), '已入账')
  assert.equal(eventKindLabel('mystery_event'), '其他记录')
  assert.equal(financeLabel('gift_grant'), '礼包发放')
  assert.equal(financeLabel('unknown_finance_code'), '其他')
  assert.equal(fieldDisplay('event_kind', 'gift_grant'), '礼包发放')
  assert.equal(fieldDisplay('state', 'draft'), '待确认')
  assert.equal(fieldDisplay('reason_code', 'quality_issue'), '商品质量问题')
})
