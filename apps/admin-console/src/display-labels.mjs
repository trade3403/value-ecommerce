const CODE_LABELS = {
  gift_grant: '礼包发放',
  release: '消费值释放',
  dispatch: '平台发放',
  ownership: '消费券确权',
  redeem: '消费券核销',
  destroy: '消费券销毁',
  draft: '待确认',
  released: '已入账',
  submitted: '已提交',
  pending: '待处理',
  approved: '已通过',
  rejected: '未通过',
  closed: '已关闭',
  cancelled: '已取消',
  completed: '已完成',
  paid: '已支付',
  shipped: '已发货',
  received: '已收货',
  reserved: '已预占',
  expired: '已过期',
  delivered: '已送达',
  user: '用户',
  merchant: '商家',
  checkin: '签到',
  browse: '浏览',
  share: '分享',
  video: '观看视频',
  follow: '关注店铺',
  unverified: '待验证',
  pending_review: '待审核',
  not_requested: '未申请审核',
  published: '已发布',
  unpublished: '未发布',
  recorded: '已确认',
  replied: '已回复',
  general: '一般咨询',
  order: '订单问题',
  payment: '支付问题',
  logistics: '物流问题',
  after_sales: '售后问题',
  account: '账户问题',
  login: '登录',
  logout: '退出登录',
  register: '注册',
  password_change: '修改密码',
  password_reset: '重置密码',
  session_revoke: '会话撤销',
  success: '成功',
  failure: '失败',
  observed: '已记录',
  password: '密码登录',
  h5: 'H5',
  sms: '短信验证码',
  wechat: '微信',
  consumer: '消费者端',
  submit: '提交申请',
  review: '审核处理',
  withdraw: '撤回申请',
  dispatch_claim: '开始退款处理',
  dispatch_binding: '退款处理登记',
  wechat_refund_callback: '支付渠道退款结果',
  apply_observed: '退款结果核对',
  dispatch_pending: '退款处理中',
  verified_refunded: '退款已确认',
  picked_up: '已揽收',
  in_transit: '运输中',
  transit: '运输中',
  arrived: '到达中转站',
  out_for_delivery: '派送中',
  exception: '运输异常',
  returned: '已退回',
  quality: '商品质量问题',
  quality_issue: '商品质量问题',
  not_as_described: '与描述不符',
  wrong_item: '发错商品',
  damaged: '商品破损',
  no_longer_needed: '不想要了',
  buyer_cancel: '买家取消',
  other: '其他原因',
  purchase: '购买',
  browse_only: '仅浏览',
  book: '预约',
  burger: '汉堡',
  coffee: '咖啡',
  salad: '轻食',
  noodles: '面食',
  follow_global: '跟随全局',
  contribution: '消费值',
  voucher: '消费券',
  enterprise: '企业',
  company: '企业',
  individual: '个人',
  personal: '个人',
  sole: '个体工商户',
  sole_proprietor: '个体工商户',
  business_license: '营业执照',
  id_card: '身份证件',
  legal_id: '法人证件',
  disabled: '已停用',
  enabled: '已启用',
  supplier_create: '创建供应商',
  sku_map: '商品映射',
  sync_draft: '创建同步草稿',
  supplier_disable: '停用供应商',
  creator: '达人',
  admin: '平台',
  system: '系统',
  carrier: '承运商',
  manual: '人工登记',
}

function hasChinese(value) {
  return /[\u4e00-\u9fff]/.test(String(value || ''))
}

export function looksLikeInternalCode(value) {
  const raw = value == null ? '' : String(value).trim()
  if (!raw || hasChinese(raw)) return false
  return /^[A-Za-z][A-Za-z0-9_]*$/.test(raw)
}

export function mappedLabel(value, fallback = '其他') {
  if (value == null || value === '') return '—'
  const raw = String(value).trim()
  const mapped = CODE_LABELS[raw] || CODE_LABELS[raw.toLowerCase()]
  if (mapped) return mapped
  if (hasChinese(raw)) return raw
  if (looksLikeInternalCode(raw)) return fallback
  return raw
}

export function voucherKindLabel(value) {
  return mappedLabel(value, '其他记录')
}

export function voucherStateLabel(value) {
  if (value === 'draft') return '待确认'
  if (value === 'released') return '已入账'
  return mappedLabel(value, '其他状态')
}

export function eventKindLabel(value) {
  return mappedLabel(value, '其他记录')
}

export function eventSourceLabel(value) {
  return mappedLabel(value, '其他来源')
}

export function reasonCodeLabel(value) {
  return mappedLabel(value, '其他原因')
}

export function financeLabel(value) {
  return mappedLabel(value, '其他')
}

export function fieldDisplay(dataIndex, value) {
  if (value == null || value === '') return '—'
  const key = String(dataIndex || '')
  if (['event_kind', 'kind', 'source_kind', 'reward_kind', 'trade_mode', 'operation', 'creator_kind', 'owner_type'].includes(key)) {
    return mappedLabel(value, '其他')
  }
  if (['state', 'status', 'from_state', 'to_state', 'from_status', 'to_status', 'review_state', 'supplier_state', 'tier_status', 'latest_membership_record_status', 'latest_membership_tier_status'].includes(key)) {
    if (key.includes('status') && (value === 1 || value === '1')) return '启用'
    if (key.includes('status') && (value === 0 || value === '0')) return '未启用'
    return mappedLabel(value, '其他状态')
  }
  if (['reason_code', 'category_code', 'category'].includes(key)) return mappedLabel(value, '其他')
  if (['channel', 'registration_channel', 'event_source'].includes(key)) return mappedLabel(value, '其他')
  if (key === 'outcome') return mappedLabel(value, '结果待确认')
  return String(value)
}
