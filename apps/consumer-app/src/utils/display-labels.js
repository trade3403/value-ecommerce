/**
 * 接口原始编码 → 客户可读中文。
 * 已知编码走映射；已是中文的文案保留；未知内部编码不展示给客户。
 */

const AFTER_SALES_STATE = {
  submitted: '已提交',
  pending: '待处理',
  processing: '处理中',
  merchant_reviewing: '商家审核中',
  approved: '已通过',
  rejected: '未通过',
  closed: '已关闭',
  cancelled: '已取消',
  completed: '已完成',
  withdrawn: '已撤回',
  dispatch_pending: '退款处理中',
  refund_success_observed: '退款结果待核对',
  verified_refunded: '退款已确认',
}

const AFTER_SALES_KIND = {
  refund: '仅退款',
  refund_only: '仅退款',
  full_order: '整单退款',
  return_refund: '退货退款',
  exchange: '换货',
}

const AFTER_SALES_REASON = {
  quality: '商品质量问题',
  quality_issue: '商品质量问题',
  not_as_described: '与描述不符',
  wrong_item: '发错商品',
  damaged: '商品破损',
  no_longer_needed: '不想要了',
  buyer_cancel: '买家取消',
  other: '其他原因',
}

const AFTER_SALES_EVENT = {
  submit: '提交申请',
  review: '审核处理',
  withdraw: '撤回申请',
  dispatch_claim: '开始退款处理',
  dispatch_binding: '退款处理登记',
  wechat_refund_callback: '支付渠道退款结果',
  apply_observed: '退款结果核对',
}

const ONBOARDING_STATE = {
  pending: '审核中',
  submitted: '已提交',
  reviewing: '审核中',
  approved: '已通过',
  rejected: '未通过',
  supplement: '待补充资料',
}

const MERCHANT_KIND = {
  enterprise: '企业',
  company: '企业',
  individual: '个人',
  personal: '个人',
  sole: '个体工商户',
  sole_proprietor: '个体工商户',
}

const ORDER_STATUS = {
  draft: '待支付',
  reserved: '待支付',
  paid: '待发货',
  shipped: '待收货',
  received: '已收货',
  cancelled: '已取消',
  expired: '已关闭',
  pending_payment: '待付款',
  pending_shipment: '待发货',
  pending_receipt: '待收货',
  pending_review: '待评价',
  completed: '已完成',
  closed: '已关闭',
  refunding: '退款处理中',
  refunded: '已退款',
  submitted: '已提交',
}

const ORDER_TIMELINE_STATUS = {
  ...ORDER_STATUS,
  paid: '已支付',
  shipped: '已发货',
  received: '已收货',
}

const VOUCHER_EVENT = {
  gift_grant: '礼包发放',
  release: '消费值释放',
  dispatch: '平台发放',
  ownership: '消费券确权',
  redeem: '消费券核销',
  destroy: '消费券销毁',
  draft: '消费券记录',
}

const VOUCHER_STATE = {
  draft: '待确认',
  released: '已入账',
}

const TASK_KIND = {
  checkin: '签到',
  browse: '浏览',
  share: '分享',
  video: '观看视频',
  follow: '关注店铺',
}

const TASK_STATE = {
  unverified: '未核验',
  verified: '已核验',
  evidence_accepted: '证据已通过',
  evidence_rejected: '证据未通过',
  draft: '草稿',
  pending: '待处理',
}

const SECURITY_EVENT = {
  login: '登录',
  logout: '退出登录',
  register: '注册',
  password_change: '修改密码',
  password_reset: '重置密码',
  session_revoke: '会话撤销',
}

const SECURITY_OUTCOME = {
  success: '成功',
  failure: '失败',
  observed: '已记录',
}

const SECURITY_CHANNEL = {
  password: '密码登录',
  app: 'APP',
  h5: 'H5',
  sms: '短信验证码',
  wechat: '微信',
  consumer: '消费者端',
}

const SHIPMENT_STATE = {
  pending: '待发货',
  shipped: '已发货',
  in_transit: '运输中',
  transit: '运输中',
  out_for_delivery: '派送中',
  delivered: '已送达',
  returned: '已退回',
  exception: '运输异常',
}

const TRACK_EVENT = {
  picked_up: '已揽收',
  in_transit: '运输中',
  transit: '运输中',
  shipped: '已发货',
  arrived: '到达中转站',
  out_for_delivery: '派送中',
  delivered: '已签收',
  exception: '运输异常',
}

const SUPPORT_STATE = {
  submitted: '已提交',
  accepted: '处理中',
  replied: '已回复',
  closed: '已关闭',
  cancelled: '已取消',
}

const SUPPORT_CATEGORY = {
  general: '一般咨询',
  order: '订单问题',
  payment: '支付问题',
  logistics: '物流问题',
  after_sales: '售后问题',
  account: '账户问题',
}

const REVIEW_MODERATION = {
  pending: '待审核',
  approved: '已通过',
  rejected: '未通过',
}

const DELIVERY_METHOD = {
  express: '快递配送',
  self_pickup: '到店自提',
  same_day: '当日达',
  local: '同城配送',
}

function normalizeKey(value) {
  return value == null ? '' : String(value).trim().toLowerCase()
}

function hasChinese(value) {
  return /[\u4e00-\u9fff]/.test(String(value || ''))
}

function pick(map, value, fallback = '') {
  const raw = value == null ? '' : String(value).trim()
  if (!raw) return fallback
  const mapped = map[normalizeKey(raw)]
  if (mapped) return mapped
  if (hasChinese(raw)) return raw
  return fallback
}

export function afterSalesStateLabel(value) {
  return pick(AFTER_SALES_STATE, value, '状态待确认')
}

export function afterSalesKindLabel(value) {
  return pick(AFTER_SALES_KIND, value, '售后申请')
}

export function afterSalesReasonLabel(value) {
  return pick(AFTER_SALES_REASON, value, '其他原因')
}

export function afterSalesEventLabel(value) {
  return pick(AFTER_SALES_EVENT, value, '状态变更')
}

export function onboardingStateLabel(value) {
  return pick(ONBOARDING_STATE, value, '已记录')
}

export function merchantKindLabel(value) {
  return pick(MERCHANT_KIND, value, '主体类型待确认')
}

export function orderStatusLabel(value) {
  return pick(ORDER_STATUS, value, '')
}

export function orderTimelineStatusLabel(value) {
  return pick(ORDER_TIMELINE_STATUS, value, '状态待确认')
}

export function voucherEventLabel(value) {
  return pick(VOUCHER_EVENT, value, '消费券记录')
}

export function voucherStateLabel(value) {
  return pick(VOUCHER_STATE, value, '状态待确认')
}

const API_ERROR = {
  NOTHING_TO_RELEASE: '当前消费值不足，暂时无法释放消费券',
  INSUFFICIENT_VOUCHER: '消费券余额不足',
  CAPABILITY_DISABLED: '这项服务暂未开放',
  RULE_NOT_CONFIGURED: '礼包奖励规则尚未确认，当前不开放领取',
  IDENTITY_COLLECTION_DISABLED: '实名认证采集通道未开放',
  SELF_INVITE: '不能邀请自己',
  ALREADY_BOUND: '已绑定邀请关系，不能重复绑定',
  INVITE_NOT_FOUND: '邀请码不存在',
  INVITE_CYCLE: '不能形成循环邀请',
  INVALID_CODE: '邀请码格式不正确',
  GIFT_PUBLISH_BLOCKED: '礼包奖励规则尚未确认，当前不能发布或入账',
  UNAUTHENTICATED: '请重新登录',
  INVALID_REQUEST: '请求不正确，请稍后重试',
  SERVICE_UNAVAILABLE: '服务暂时不可用，请稍后重试',
  IDEMPOTENCY_CONFLICT: '请勿重复提交',
  ACCOUNT_NOT_FOUND: '暂无账户',
  HTTP_401: '请重新登录',
  HTTP_403: '没有访问权限',
  HTTP_404: '记录不存在',
  HTTP_422: '请求不正确，请稍后重试',
  HTTP_503: '服务暂时不可用，请稍后重试',
}

export function looksLikeInternalCode(value) {
  const raw = value == null ? '' : String(value).trim()
  if (!raw) return false
  if (hasChinese(raw)) return false
  return /^[A-Za-z][A-Za-z0-9_]*$/.test(raw) && (/_/.test(raw) || raw === raw.toUpperCase() || /^[a-z]+$/.test(raw))
}

export function customerFacingError(err, fallback = '操作失败，请稍后重试') {
  const code = err?.code == null ? '' : String(err.code).trim()
  if (code && API_ERROR[code]) return API_ERROR[code]
  const message = err?.message == null ? '' : String(err.message).trim()
  if (message && API_ERROR[message]) return API_ERROR[message]
  if (message && hasChinese(message)) return message
  if (message && !looksLikeInternalCode(message) && !/^[A-Z0-9_]+$/.test(message)) return message
  return fallback
}

export function taskKindLabel(value) {
  return pick(TASK_KIND, value, '任务')
}

export function taskStateLabel(value) {
  return pick(TASK_STATE, value, '状态待确认')
}

export function securityEventLabel(value) {
  return pick(SECURITY_EVENT, value, '账户操作')
}

export function securityOutcomeLabel(value) {
  return pick(SECURITY_OUTCOME, value, '结果待确认')
}

export function securityChannelLabel(value) {
  if (value == null || value === '') return '未记录'
  return pick(SECURITY_CHANNEL, value, '其他渠道')
}

export function shipmentStateLabel(value) {
  if (value == null || String(value).trim() === '') return ''
  return pick(SHIPMENT_STATE, value, '物流状态待确认')
}

export function trackEventLabel(value) {
  if (value == null || String(value).trim() === '') return ''
  return pick(TRACK_EVENT, value, '轨迹更新')
}

export function deliveryMethodLabel(value) {
  return pick(DELIVERY_METHOD, value, '配送方式待确认')
}

export function supportStateLabel(value) {
  return pick(SUPPORT_STATE, value, '状态待确认')
}

export function supportCategoryLabel(value) {
  return pick(SUPPORT_CATEGORY, value, '其他咨询')
}

export function reviewModerationLabel(value) {
  return pick(REVIEW_MODERATION, value, '状态待确认')
}

export function yesNoLabel(value) {
  const raw = value == null ? '' : String(value).trim().toLowerCase()
  if (!raw) return '—'
  if (['1', 'true', 'yes', 'y'].includes(raw)) return '是'
  if (['0', 'false', 'no', 'n'].includes(raw)) return '否'
  if (hasChinese(value)) return String(value)
  return '—'
}

export function currencyAmountLabel(amount, currency) {
  const value = amount == null ? '' : String(amount).trim()
  if (!value) return '—'
  const code = currency == null ? '' : String(currency).trim().toUpperCase()
  if (!code || code === 'CNY' || code === 'RMB') return `¥${value}`
  return `${value}`
}

function padTime(n) {
  return String(n).padStart(2, '0')
}

function beijingClock(ms) {
  const d = new Date(ms + 8 * 60 * 60 * 1000)
  return `${d.getUTCFullYear()}-${padTime(d.getUTCMonth() + 1)}-${padTime(d.getUTCDate())} ${padTime(d.getUTCHours())}:${padTime(d.getUTCMinutes())}`
}

function storedTimeMs(raw) {
  const naive = raw.match(/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})(?:\.\d{1,6})?$/)
  if (naive) {
    const ms = Date.parse(`${naive[1]}T${naive[2]}Z`)
    return Number.isNaN(ms) ? null : ms
  }
  if (/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})$/i.test(raw)) {
    const ms = Date.parse(raw)
    return Number.isNaN(ms) ? null : ms
  }
  return null
}

/**
 * 库内 UTC 时间显示为北京时间。
 * 无时区的 DATETIME 按 UTC 解释；已带 Z / 偏移的 ISO 先解析再转东八区。
 * 仅到分钟、不含秒的字符串视为已经格式化的展示值，避免二次换算。
 */
export function formatDisplayTime(value, empty = '—') {
  if (value == null || value === '') return empty
  const raw = String(value).trim()
  if (/^\d{4}-\d{2}-\d{2}$/.test(raw)) return raw
  if (/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/.test(raw)) return raw
  const ms = storedTimeMs(raw)
  if (ms == null) return raw
  return beijingClock(ms)
}

export function formatDisplayDate(value, empty = '') {
  const time = formatDisplayTime(value, '')
  return time ? time.slice(0, 10) : empty
}

/** 演示夹具编号不对客户展示；正式编号过长时折叠中间 */
export function friendlyRef(value, prefix = '') {
  const raw = value == null ? '' : String(value).trim()
  if (!raw) return '—'
  if (raw.startsWith('fixture-order-detail-')) return `${prefix}${raw.replace('fixture-order-detail-', '')}`
  if (raw.startsWith('fixture-order-pay-')) return `${prefix}${raw.replace('fixture-order-pay-', '')}`
  if (raw.startsWith('refund_demo_')) return `${prefix}${raw.replace('refund_demo_', '')}`
  if (raw.length <= 14) return raw
  return `${raw.slice(0, 6)}…${raw.slice(-4)}`
}

export function maskAccount(value) {
  const raw = value == null ? '' : String(value).trim()
  if (!raw) return ''
  if (/^1\d{10}$/.test(raw)) return `${raw.slice(0, 3)}****${raw.slice(-4)}`
  if (raw.length <= 2) return `${raw[0]}*`
  if (raw.length <= 4) return `${raw.slice(0, 1)}**${raw.slice(-1)}`
  return `${raw.slice(0, 2)}****${raw.slice(-2)}`
}

export function taskDisplayTitle(title, kind) {
  const raw = title == null ? '' : String(title).trim()
  if (!raw) return taskKindLabel(kind) === '任务' ? '任务' : `每日${taskKindLabel(kind)}`
  if (/^测试[·.\s_-]/.test(raw) || raw.includes('测试任务') || /任务\d+$/.test(raw) && raw.includes('测试')) {
    if (normalizeKey(kind) === 'checkin') return '每日签到'
    const kindLabel = taskKindLabel(kind)
    return kindLabel === '任务' ? '任务' : kindLabel
  }
  return raw.replace(/^测试[·.\s_-]+/, '')
}

export function customerFacingDescription(value) {
  const raw = value == null ? '' : String(value).trim()
  if (!raw) return ''
  if (/示例|演示|测试资料|内部/.test(raw)) return ''
  return raw
}

export function customerDistanceLabel(label, authorized) {
  if (authorized !== true) return '距离待授权'
  const raw = label == null ? '' : String(label).trim()
  if (!raw || raw === '附近') return '距离待授权'
  return raw
}

export function customerScanPayNote(note, enabled) {
  if (enabled === false) return '扫码支付暂未开放。'
  const raw = note == null ? '' : String(note).trim()
  if (!raw) return '扫描商家码，确认金额后完成支付。'
  if (/微信|后台|凭证|接口|本地核验|参数/.test(raw)) {
    return enabled ? '扫描商家码，确认金额后完成支付。' : '扫码支付暂未开放。'
  }
  return raw
}

export function mapVoucherIntent(row) {
  const state = row?.state === 'released' ? 'released' : 'draft'
  const units = row?.planned_units == null ? '' : String(row.planned_units)
  return {
    public_id: row?.id == null ? '' : String(row.id),
    status: state,
    currency_prefix: '',
    display_amount: units,
    amount: units,
    amount_label: '消费券',
    title: voucherEventLabel(row?.event_kind),
    condition_label: state === 'released'
      ? '已计入消费券账户'
      : '记录待确认，不能当作可用余额',
    expiry_label: row?.created_at ? `记录于 ${formatDisplayTime(row.created_at, '')}` : '',
    action: null,
    event_kind: row?.event_kind == null ? '' : String(row.event_kind),
    created_at: row?.created_at == null ? '' : String(row.created_at),
  }
}

export function mapVoucherIntentDetail(row) {
  const item = mapVoucherIntent(row)
  if (!item.public_id) return null
  return {
    public_id: item.public_id,
    status: item.status,
    display_amount: item.display_amount,
    amount: item.amount,
    amount_label: item.amount_label,
    title: item.title,
    condition_label: item.condition_label,
    currency_prefix: '',
    unit_record: true,
    scope: {
      title: '使用范围',
      icon: 'scope',
      text: '当前消费券按账户余额记账。',
    },
    validity: {
      title: '记录时间',
      icon: 'calendar',
      text: item.created_at ? formatDisplayTime(item.created_at) : '时间未记录',
    },
    restrictions: {
      title: '使用说明',
      icon: 'shield',
      bullets: [
        item.status === 'released' ? '已计入消费券账户。' : '这条记录还不能当作可用余额。',
        '下单让利是否用券，以支付结算结果为准。',
      ],
    },
    footer_note: '消费券数量以账户余额为准。',
    action: {
      can_use: false,
      label: '暂不可直接使用',
      blocked_reason: '当前记录不能单独核销，请回到消费券页操作账户余额。',
    },
  }
}
