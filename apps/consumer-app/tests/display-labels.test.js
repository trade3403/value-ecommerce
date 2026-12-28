import test from 'node:test'
import assert from 'node:assert/strict'
import {
  afterSalesEventLabel,
  afterSalesKindLabel,
  afterSalesReasonLabel,
  afterSalesStateLabel,
  currencyAmountLabel,
  customerFacingError,
  customerDistanceLabel,
  customerFacingDescription,
  customerScanPayNote,
  mapVoucherIntent,
  maskAccount,
  merchantKindLabel,
  orderStatusLabel,
  orderTimelineStatusLabel,
  securityEventLabel,
  taskDisplayTitle,
  taskKindLabel,
  taskStateLabel,
  reviewModerationLabel,
  supportCategoryLabel,
  supportStateLabel,
  trackEventLabel,
  voucherEventLabel,
  yesNoLabel,
} from '../src/utils/display-labels.js'

test('known internal codes become Chinese labels', () => {
  assert.equal(voucherEventLabel('gift_grant'), '礼包发放')
  assert.equal(voucherEventLabel('release'), '消费值释放')
  assert.equal(taskKindLabel('checkin'), '签到')
  assert.equal(taskKindLabel('browse'), '浏览')
  assert.equal(afterSalesReasonLabel('quality_issue'), '商品质量问题')
  assert.equal(afterSalesReasonLabel('buyer_cancel'), '买家取消')
  assert.equal(afterSalesKindLabel('full_order'), '整单退款')
  assert.equal(afterSalesKindLabel('refund'), '仅退款')
  assert.equal(afterSalesEventLabel('dispatch_claim'), '开始退款处理')
  assert.equal(afterSalesStateLabel('dispatch_pending'), '退款处理中')
  assert.equal(merchantKindLabel('enterprise'), '企业')
  assert.equal(securityEventLabel('password_change'), '修改密码')
  assert.equal(trackEventLabel('transit'), '运输中')
  assert.equal(trackEventLabel('mystery_track'), '轨迹更新')
  assert.equal(orderStatusLabel('paid'), '待发货')
  assert.equal(orderTimelineStatusLabel('paid'), '已支付')
  assert.equal(supportStateLabel('submitted'), '已提交')
  assert.equal(supportCategoryLabel('general'), '一般咨询')
  assert.equal(reviewModerationLabel('pending'), '待审核')
  assert.equal(yesNoLabel('1'), '是')
  assert.equal(yesNoLabel('0'), '否')
})

test('unknown internal codes are not shown to customers', () => {
  assert.equal(voucherEventLabel('unknown_grant_code'), '消费券记录')
  assert.equal(taskKindLabel('mystery_kind'), '任务')
  assert.equal(taskStateLabel('mystery_state'), '状态待确认')
  assert.equal(afterSalesReasonLabel('mystery_reason'), '其他原因')
  assert.equal(afterSalesEventLabel('mystery_event'), '状态变更')
  assert.equal(securityEventLabel('mystery_event'), '账户操作')
  assert.equal(merchantKindLabel('mystery_kind'), '主体类型待确认')
  assert.equal(orderTimelineStatusLabel('mystery_status'), '状态待确认')
  assert.equal(supportStateLabel('mystery_state'), '状态待确认')
  assert.equal(supportCategoryLabel('mystery_cat'), '其他咨询')
  assert.equal(reviewModerationLabel('mystery_mod'), '状态待确认')
  assert.equal(voucherEventLabel('已有中文'), '已有中文')
})

test('voucher intent mapping never uses raw event codes as titles', () => {
  const mapped = mapVoucherIntent({
    id: 12,
    event_kind: 'gift_grant',
    planned_units: '20',
    state: 'released',
    created_at: '2026-12-21 07:23:02',
  })
  assert.equal(mapped.title, '礼包发放')
  assert.equal(mapped.amount_label, '消费券')
  assert.equal(mapped.condition_label.includes('gift_grant'), false)
  assert.equal(mapped.condition_label, '已计入消费券账户')
  assert.equal(mapped.expiry_label, '记录于 2026-12-21 15:23')
})

test('customer errors never show raw API codes', () => {
  assert.equal(customerFacingError({ code: 'NOTHING_TO_RELEASE', message: 'NOTHING_TO_RELEASE' }, '释放失败'), '当前消费值不足，暂时无法释放消费券')
  assert.equal(customerFacingError({ code: 'UNKNOWN_CODE', message: 'UNKNOWN_CODE' }, '释放失败'), '释放失败')
  assert.equal(customerFacingError({ message: '余额不足' }, '释放失败'), '余额不足')
})

test('CNY amounts use the yuan mark instead of the currency code', () => {
  assert.equal(currencyAmountLabel('12.50', 'CNY'), '¥12.50')
  assert.equal(currencyAmountLabel('12.50', ''), '¥12.50')
})

test('customer identity, task titles and distance labels stay customer-facing', () => {
  assert.equal(maskAccount('13800138000'), '138****8000')
  assert.equal(maskAccount('shopper01'), 'sh****01')
  assert.equal(taskDisplayTitle('测试·每日签到任务01', 'checkin'), '每日签到')
  assert.equal(taskDisplayTitle('周末签到', 'checkin'), '周末签到')
  assert.equal(customerFacingDescription('预约意向登记示例'), '')
  assert.equal(customerFacingDescription('到店洗车'), '到店洗车')
  assert.equal(customerDistanceLabel('附近', false), '距离待授权')
  assert.equal(customerDistanceLabel('附近', true), '距离待授权')
  assert.equal(customerScanPayNote('可输入商家编号与金额完成本地扫码核验；微信参数可在后台配置。', true), '扫描商家码，确认金额后完成支付。')
})
