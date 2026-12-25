<template>
  <view class="confirm-shell">
  <AppPageLayout class="confirm-page" :show-tab-bar="false">
    <template #nav>
      <AppNavBar
        title="确认订单"
        manual-back
        :back-icon="assetUrl('static/confirm/back.svg')"
        @back="back"
      />
    </template>

    <view class="confirm-scroll-inner">
        <AppListState
          v-if="loading"
          kind="loading"
          title="正在核验结算信息…"
        />
        <AppListState
          v-else-if="error"
          kind="error"
          :title="error"
          action-label="重试"
          @action="loadPreview"
        />
        <template v-else>
          <HomeButton class="confirm-address" aria-label="选择收货地址" @click="goAddresses">
            <view class="confirm-address-body">
              <image
                class="confirm-location"
                :src="assetUrl('static/confirm/location.svg')"
                mode="aspectFit"
              />
              <view class="confirm-address-copy">
                <template v-if="address">
                  <view class="confirm-address-head">
                    <text class="confirm-address-name">{{ address.recipient_name }}</text>
                    <text class="confirm-address-phone">{{ addressPhone }}</text>
                  </view>
                  <text class="confirm-address-line">{{ addressLine }}</text>
                </template>
                <template v-else>
                  <text class="confirm-address-name">请添加收货地址</text>
                  <text class="confirm-address-line">提交订单前需选择有效收货地址</text>
                </template>
              </view>
              <image
                class="confirm-chevron"
                :src="assetUrl('static/confirm/chevron.svg')"
                mode="aspectFit"
              />
            </view>
            <view class="confirm-address-stripe" aria-hidden="true" />
          </HomeButton>

          <view class="confirm-card">
            <text class="confirm-card-title">商品信息</text>
            <view v-if="!items.length" class="confirm-empty-items">暂无可结算商品</view>
            <view v-for="item in items" :key="item.id" class="confirm-product">
              <image
                class="confirm-product-cover"
                :src="resolveCover(item.cover_url)"
                mode="aspectFill"
              />
              <view class="confirm-product-copy">
                <text class="confirm-product-name">{{ item.name }}</text>
                <view class="confirm-product-meta">
                  <text class="confirm-product-spec">{{ item.spec_label || '规格待确认' }}</text>
                  <text class="confirm-product-qty">×{{ item.quantity }}</text>
                </view>
                <text class="confirm-product-price">{{ item.display_price }}</text>
              </view>
            </view>

            <HomeButton class="confirm-row" @click="openDelivery">
              <text class="confirm-row-key">配送方式</text>
              <view class="confirm-row-value">
                <text>{{ deliveryLabel }}</text>
                <image
                  class="confirm-row-chevron"
                  :src="assetUrl('static/confirm/chevron-muted.svg')"
                  mode="aspectFit"
                />
              </view>
            </HomeButton>

            <view class="confirm-row is-static">
              <text class="confirm-row-key">运费</text>
              <text class="confirm-row-plain">{{ shippingLabel }}</text>
            </view>

            <HomeButton class="confirm-row" @click="openVoucher">
              <text class="confirm-row-key">消费券</text>
              <view class="confirm-row-value">
                <text :class="{ 'is-discount': voucherIsDiscount }">{{ voucherLabel }}</text>
                <image
                  class="confirm-row-chevron"
                  :src="assetUrl('static/confirm/chevron-muted.svg')"
                  mode="aspectFit"
                />
              </view>
            </HomeButton>

            <HomeButton class="confirm-row" @click="openRemark">
              <text class="confirm-row-key">备注</text>
              <view class="confirm-row-value">
                <text class="confirm-row-placeholder">{{ remarkPreview }}</text>
                <image
                  class="confirm-row-chevron"
                  :src="assetUrl('static/confirm/chevron-muted.svg')"
                  mode="aspectFit"
                />
              </view>
            </HomeButton>
          </view>

          <view v-if="previewNote" class="confirm-note">{{ previewNote }}</view>
        </template>
    </view>

    <template #footer>
    <view v-if="!loading && !error" class="confirm-footer">
      <view class="confirm-payable">
        <text class="confirm-payable-label">{{ directMode ? '商品小计：' : '应付：' }}</text>
        <text class="confirm-payable-value">{{ payableLabel }}</text>
      </view>
      <HomeButton
        class="confirm-submit"
        :class="{ 'is-disabled': submitting || !canAttemptSubmit }"
        :disabled="submitting || !canAttemptSubmit"
        @click="submitOrder"
      >
        {{ submitting ? '提交中…' : '提交订单' }}
      </HomeButton>
    </view>
    </template>
  </AppPageLayout>

    <view v-if="remarkOpen" class="confirm-mask" @click="remarkOpen = false">
      <view class="confirm-sheet" @click.stop>
        <text class="confirm-sheet-title">订单备注</text>
        <textarea
          v-model="remark"
          class="confirm-remark-input"
          :maxlength="remarkMax"
          placeholder="选填：留言给商家"
          placeholder-class="confirm-remark-placeholder"
          aria-label="订单备注"
          :show-confirm-bar="false"
        />
        <text class="confirm-remark-count">{{ remark.length }} / {{ remarkMax }}</text>
        <HomeButton class="confirm-sheet-done" aria-label="完成备注" @click="remarkOpen = false">完成</HomeButton>
      </view>
    </view>
  </view>
</template>

<script setup>
import {showConsumerToast} from "../utils/consumer-toast.js";

import { computed, ref } from 'vue'
import { onLoad, onShow } from '@dcloudio/uni-app'
import AppListState from './AppListState.vue'
import AppNavBar from './AppNavBar.vue'
import AppPageLayout from './AppPageLayout.vue'
import HomeButton from './HomeButton.vue'
import { consumerApi } from '../api/consumer.js'
import { getConsumerToken } from '../api/client.js'
import { assetUrl, catalogMediaUrl } from '../utils/assets.js'
import { adaptCheckoutPreview } from '../utils/checkout-preview-map.js'
import { hasRealConsumerApi } from '../utils/consumer-api-mode.js'

const VOUCHER_STORAGE_KEY = 'consumer_order_voucher_selection'
const DRAFT_IDEMPOTENCY_KEY = 'consumer_order_draft_idempotency'

const itemIds = ref([])
const directMode = ref(false)
const directRequest = ref(null)
const directInvalid = ref(false)
const directDraftKey = ref('')
const directDraftContext = ref('')
const directCreatedOrder = ref('')

const checkoutContext = ref(null)
const loading = ref(false)
const error = ref('')
const submitting = ref(false)
const preview = ref(null)
const selectedAddress = ref(null)
const selectedVoucher = ref(null)
const remark = ref('')
const remarkOpen = ref(false)

const items = computed(() => (Array.isArray(preview.value?.items) ? preview.value.items : []))
const summary = computed(() => preview.value?.summary || null)
const fixtureAddress = computed(() => (
  hasRealConsumerApi() ? null : (preview.value?.address || null)
))

const address = computed(() => selectedAddress.value || fixtureAddress.value || null)

const addressPhone = computed(() => {
  const a = address.value
  if (!a) return ''
  if (a.recipient_phone_masked) return a.recipient_phone_masked
  return maskPhone(a.recipient_phone)
})

const addressLine = computed(() => {
  const a = address.value
  if (!a) return ''
  if (a.full_address) return a.full_address
  return `${a.province_name || ''}${a.city_name || ''}${a.district_name || ''}${a.street_address || ''}`
})

const deliveryLabel = computed(() => preview.value?.delivery?.label || '待确认')
const shippingLabel = computed(() => summary.value?.display_shipping || '待核验')
const voucherLabel = computed(() => {
  // 正式抵扣以结算预览服务端字段为准；本地选择仅展示待核验文案，禁止用面额改应付。
  if (Number(summary.value?.voucher_amount || 0) > 0 && summary.value?.display_voucher) {
    return summary.value.display_voucher
  }
  if (selectedVoucher.value?.selection === 'none') return '不使用'
  if (selectedVoucher.value?.display_discount) {
    return selectedVoucher.value.preview
      ? `${selectedVoucher.value.display_discount}·待核验`
      : selectedVoucher.value.display_discount
  }
  return summary.value?.display_voucher || '请选择'
})
const voucherIsDiscount = computed(() => {
  if (Number(summary.value?.voucher_amount || 0) > 0) return true
  return Boolean(selectedVoucher.value?.voucher_id && selectedVoucher.value?.display_discount)
})
const payableLabel = computed(() => directMode.value
  ? moneyLabel(summary.value?.goods_amount)
  : (summary.value?.display_total || '¥ —'))
const remarkMax = computed(() => Number(preview.value?.remark_max_length) || 100)
const remarkPreview = computed(() => {
  const text = remark.value.trim()
  return text || '选填：留言给商家'
})
const previewNote = computed(() => {
  if (!preview.value?.preview) return ''
  return preview.value.note || '当前为 UI 预览结算，非正式下单。'
})

const canAttemptSubmit = computed(() => {
  if (loading.value || submitting.value || directCreatedOrder.value) {
    return false
  }

  if (directMode.value) {
    return Boolean(
      items.value.length === 1
      && address.value?.id
      && checkoutContext.value?.direct
      && checkoutContext.value?.quote_fingerprint
    )
  }

  return items.value.length > 0
})

onLoad((query) => {
  directMode.value = query?.mode === 'direct'

  if (directMode.value) {
    const product_id = String(query?.product_id || '')
    const sku_id = String(query?.sku_id || '')
    const store_id = String(query?.store_id || '')
    const quantity = Number(query?.quantity)

    const validId = value => /^[1-9][0-9]{0,18}$/.test(value)

    if (![product_id, sku_id, store_id].every(validId)
        || !Number.isInteger(quantity)
        || quantity < 1 || quantity > 1000) {
      directInvalid.value = true
    } else {
      directRequest.value = {
        product_id,
        sku_id,
        store_id,
        quantity,
      }
    }
  }
  const raw = query?.item_ids == null ? '' : String(query.item_ids)
  itemIds.value = raw
    .split(',')
    .map((id) => id.trim())
    .filter(Boolean)
})

onShow(() => {
  readSelectedAddress()
  loadPreview()
})

function fingerprintIds(ids) {
  return [...ids].map(String).sort().join(',')
}

function readSelectedVoucher(currentIds) {
  try {
    const raw = typeof uni.getStorageSync === 'function' ? uni.getStorageSync(VOUCHER_STORAGE_KEY) : ''
    if (!raw) {
      selectedVoucher.value = null
      return
    }
    const data = typeof raw === 'string' ? JSON.parse(raw) : raw
    if (!data || typeof data !== 'object') {
      selectedVoucher.value = null
      return
    }
    const fp = fingerprintIds(currentIds || itemIds.value)
    if (data.fingerprint && fp && data.fingerprint !== fp) {
      // 商品上下文变化后作废旧选择，需重新核验
      selectedVoucher.value = null
      if (typeof uni.removeStorageSync === 'function') uni.removeStorageSync(VOUCHER_STORAGE_KEY)
      return
    }
    selectedVoucher.value = data
  } catch {
    selectedVoucher.value = null
  }
}

function maskPhone(value) {
  const phone = String(value || '').replace(/\s+/g, '')
  if (/^\d{11}$/.test(phone)) return `${phone.slice(0, 3)}****${phone.slice(7)}`
  return phone
}

function resolveCover(url) {
  return catalogMediaUrl(url)
}

function readSelectedAddress() {
  try {
    const raw = typeof uni.getStorageSync === 'function' ? uni.getStorageSync('consumer_selected_address') : ''
    if (!raw) {
      selectedAddress.value = null
      return
    }
    selectedAddress.value = typeof raw === 'string' ? JSON.parse(raw) : raw
  } catch {
    selectedAddress.value = null
  }
}

function persistSelectedAddress(item) {
  selectedAddress.value = item || null
  try {
    if (!item) {
      if (typeof uni.removeStorageSync === 'function') uni.removeStorageSync('consumer_selected_address')
      return
    }
    if (typeof uni.setStorageSync === 'function') uni.setStorageSync('consumer_selected_address', item)
  } catch {
    /* keep in-memory selection even if storage write fails */
  }
}

async function restoreAddressFromList() {
  const result = await consumerApi.addresses.list({ page: 1, page_size: 20 })
  const items = Array.isArray(result?.items) ? result.items : []
  const chosen = items.find((row) => row && row.is_default && row.id != null)
    || items.find((row) => row && row.id != null)
    || null
  persistSelectedAddress(chosen)
  return chosen
}

function isMissingRecord(err) {
  return err?.status === 404 || err?.code === 'NOT_FOUND'
}

function moneyLabel(amount) {
  const raw = String(amount ?? '').trim()
  if (!/^(0|[1-9][0-9]{0,11})\.[0-9]{2}$/.test(raw)) return '¥ —'
  return `¥ ${raw}`
}

async function cartPreviewWithoutAddress() {
  const cart = await consumerApi.cart.get({ page: 1, page_size: 50 })
  const rows = Array.isArray(cart?.items) ? cart.items.filter((row) => row && row.selected && row.available !== false) : []
  let cents = 0
  const items = rows.map((row) => {
    const price = String(row.price || '')
    const matched = price.match(/^(0|[1-9][0-9]{0,11})\.([0-9]{2})$/)
    const qty = Number(row.quantity) || 0
    if (matched && qty > 0) cents += (Number(matched[1]) * 100 + Number(matched[2])) * qty
    return {
      id: String(row.id || ''),
      product_id: row.product_id == null ? '' : String(row.product_id),
      name: typeof row.name === 'string' ? row.name : '',
      spec_label: typeof row.spec_label === 'string' ? row.spec_label : '',
      cover_url: typeof row.cover_url === 'string' ? row.cover_url : '',
      display_price: moneyLabel(row.price),
      quantity: row.quantity,
      sku_id: row.sku_id == null ? '' : String(row.sku_id),
    }
  })
  const goods = `${Math.floor(cents / 100)}.${String(cents % 100).padStart(2, '0')}`
  return {
    preview: false,
    items,
    summary: {
      display_total: items.length ? moneyLabel(goods) : '¥ —',
      display_shipping: items.length ? '¥ 0.00' : '待核验',
      display_voucher: '请选择',
      goods_amount: goods,
      payable_amount: items.length ? goods : null,
    },
    delivery: { label: items.length ? '快递配送' : '待确认', note: '提交订单前需选择收货地址' },
  }
}

function checkoutErrorMessage(err) {
  if (err?.status === 401) return err?.message || '登录状态已失效，请重新登录。'
  if (err?.status === 403) return err?.message || '当前账号没有访问权限。'
  if (err?.status === 404) return err?.message || '结算预览接口尚未开放。'
  if (err?.status === 409) return err?.message || '结算信息已变更，请重试。'
  if (err?.status === 422) return err?.message || '请求参数不正确。'
  if (err?.status === 503) return err?.message || '结算服务暂不可用。'
  return err?.message || '暂时无法核验结算信息。'
}

async function loadDirectPreview() {
  if (directInvalid.value || !directRequest.value) {
    throw new Error('立即购买参数无效，请返回商品详情重新选择')
  }

  if (!getConsumerToken()) {
    throw new Error('请先登录后再结算')
  }

  selectedVoucher.value = null

  if (!address.value?.id) {
    await restoreAddressFromList()
  }

  if (!address.value?.id) {
    preview.value = {
      items: [],
      summary: {
        display_total: '待核验',
        display_shipping: '待核验',
        display_voucher: '待核验',
      },
      delivery: {
        label: '请选择收货地址',
      },
    }
    return
  }

  const request = {
    ...directRequest.value,
    address_id: String(address.value.id),
  }

  const result = await consumerApi.orders.directPreview(request)
  const quote = result?.quote
  const line = quote?.items?.[0]

  if (result?.mode !== 'direct'
      || String(result.product_id) !== request.product_id
      || String(result.store_id) !== request.store_id
      || String(result.address_id) !== request.address_id
      || !Array.isArray(quote?.items)
      || quote.items.length !== 1
      || String(line?.sku_id) !== request.sku_id
      || Number(line?.quantity) !== request.quantity
      || !quote.quote_fingerprint
      || !quote.confirmation_token
      || !result.merchant_id
      || String(quote.merchant_id) !== String(result.merchant_id)
      || String(quote.store_id) !== request.store_id
      || String(quote.address_id) !== request.address_id
      || !/^[0-9]+[.][0-9]{2}$/.test(String(quote.merchandise_subtotal))) {
    throw new Error('立即购买报价数据核验失败')
  }

  const payload = {
    merchant_id: String(result.merchant_id),
    store_id: request.store_id,
    address_id: request.address_id,
    items: [{
      sku_id: request.sku_id,
      quantity: request.quantity,
    }],
  }

  checkoutContext.value = {
    direct: true,
    payload,
    quote_fingerprint: quote.quote_fingerprint,
    confirmation_token: quote.confirmation_token,
  }

  preview.value = {
    preview: false,
    items: [{
      id: request.sku_id,
      product_id: request.product_id,
      sku_id: request.sku_id,
      name: line.product_name,
      spec_label: line.spec_label,
      cover_url: `/api/app/v1/products/${request.product_id}/cover`,
      display_price: moneyLabel(line.unit_price),
      quantity: request.quantity,
    }],
    summary: {
      display_total: '待核验',
      display_shipping: '待核验',
      display_voucher: '待核验',
      goods_amount: quote.merchandise_subtotal,
    },
    delivery: {
      label: '待确认',
    },
  }
}

async function loadPreview() {
  loading.value = true
  error.value = ''
  checkoutContext.value = null
  try {
    if (directMode.value) {
      if (!hasRealConsumerApi()) {
        throw new Error('立即购买服务暂不可用')
      }
      await loadDirectPreview()
      return
    }

    if (hasRealConsumerApi()) {
      if (!getConsumerToken()) {
        preview.value = null
        error.value = '请先登录后再结算。'
        return
      }
      readSelectedAddress()
      if (!address.value?.id) {
        await restoreAddressFromList()
      }
      if (!address.value?.id) {
        preview.value = await cartPreviewWithoutAddress()
        return
      }
      let raw
      try {
        raw = await consumerApi.cart.checkoutPreview({ address_id: String(address.value.id) })
      } catch (previewErr) {
        if (!isMissingRecord(previewErr)) throw previewErr
        persistSelectedAddress(null)
        await restoreAddressFromList()
        if (!address.value?.id) throw previewErr
        raw = await consumerApi.cart.checkoutPreview({ address_id: String(address.value.id) })
      }
      const adapted = adaptCheckoutPreview(raw)
      if (!adapted?.items) throw new Error('结算预览响应格式无法识别。')
      preview.value = adapted
      checkoutContext.value = {
        snapshot_token: adapted.snapshot_token,
        store_id: adapted.store_id,
        merchant_id: adapted.merchant_id,
        quote_items: adapted.quote_items,
        address_id: adapted.address_id || String(address.value.id),
      }
      readSelectedVoucher([])
      return
    }

    const ids = itemIds.value.length ? itemIds.value : null
    const data = await consumerApi.cart.checkoutPreview(ids)
    if (!data || !Array.isArray(data.items)) {
      throw new Error('结算预览响应格式无法识别。')
    }
    if (!data.summary?.display_total) {
      throw new Error('结算金额核验失败')
    }
    preview.value = data
    if (Array.isArray(data.item_ids) && data.item_ids.length) {
      itemIds.value = data.item_ids.map(String)
    }
    readSelectedVoucher(itemIds.value)
  } catch (err) {
    preview.value = null
    error.value = checkoutErrorMessage(err)
  } finally {
    loading.value = false
  }
}

function openDelivery() {
  const note = preview.value?.delivery?.note || '配送方式待正式规则接入'
  toast(note)
}

function openVoucher() {
  if (directMode.value) {
    toast('立即购买的消费券抵扣暂未接入')
    return
  }
  const ids = itemIds.value.join(',')
  const address = address.value?.id ? `&address_id=${encodeURIComponent(address.value.id)}` : ''
  const selected = selectedVoucher.value?.selection
    ? `&selected=${encodeURIComponent(selectedVoucher.value.selection)}`
    : ''
  uni.navigateTo({
    url: `/pages/order-voucher/index?item_ids=${encodeURIComponent(ids)}${address}${selected}`,
    fail: () => toast('消费券选择页尚未接通'),
  })
}

function openRemark() {
  remarkOpen.value = true
}

function goAddresses() {
  if (!getConsumerToken()) {
    uni.navigateTo({ url: '/pages/account/index' })
    return
  }
  uni.navigateTo({ url: '/pages/addresses/index?select=1' })
}

function draftIdempotencyKey() {
  try {
    if (typeof uni.getStorageSync !== 'function') return `draft-${Date.now()}`
    const existing = uni.getStorageSync(DRAFT_IDEMPOTENCY_KEY)
    if (typeof existing === 'string' && existing.trim()) return existing.trim()
    const key = `draft-${Date.now()}`
    uni.setStorageSync(DRAFT_IDEMPOTENCY_KEY, key)
    return key
  } catch {
    return `draft-${Date.now()}`
  }
}

async function completeTestPayment(draft) {
  if (draft?.can_pay !== true || !draft?.public_id) {
    return null
  }

  try {
    await consumerApi.payments.selectMethod({
      order_public_id: draft.public_id,
      method: 'local_test',
    })

    return await consumerApi.payments.attempt({
      order_public_id: draft.public_id,
      idempotency_key: `pay_${draft.public_id}`,
      method: 'local_test',
    })
  } catch (err) {
    toast(err?.message || '测试支付未完成，订单已创建')
    return null
  }
}

async function submitDirectOrder() {
  if (directCreatedOrder.value) {
    uni.redirectTo({
      url: `/pages/order/index?id=${encodeURIComponent(directCreatedOrder.value)}`,
    })
    return
  }

  const context = checkoutContext.value

  if (!context?.direct || !context.payload) {
    throw new Error('立即购买报价已失效，请重试')
  }

  if (String(address.value?.id) !== context.payload.address_id) {
    throw new Error('收货地址已变更，请重新核验报价')
  }

  const fingerprint = JSON.stringify(context.payload)

  if (!directDraftKey.value) {
    directDraftContext.value = fingerprint
    directDraftKey.value = 'direct-' + Date.now().toString(36)
      + '-' + Math.random().toString(36).slice(2, 14)
  }

  if (directDraftContext.value !== fingerprint) {
    throw new Error('购买信息已变化，请返回重新确认')
  }

  const draft = await consumerApi.orders.createDraft({
    ...context.payload,
    quote_fingerprint: context.quote_fingerprint,
    confirmation_token: context.confirmation_token,
    idempotency_key: directDraftKey.value,
  })

  if (!draft?.public_id) {
    throw new Error('订单创建结果待确认，请勿重复购买')
  }

  directCreatedOrder.value = String(draft.public_id)

  const payResult = await completeTestPayment(draft)

  toast(
    payResult?.payment_state === 'verified_paid'
      ? '测试支付成功'
      : '订单已创建',
  )

  uni.redirectTo({
    url: `/pages/order/index?id=${encodeURIComponent(draft.public_id)}`,
    fail: () => uni.navigateTo({
      url: '/pages/orders/index'
    }),
  })
}

async function submitOrderReal() {
  if (directMode.value) {
    await submitDirectOrder()
    return
  }
  const addrId = String(address.value.id)
  const snapshotToken = checkoutContext.value?.snapshot_token
  if (!snapshotToken) throw new Error('结算快照已失效，请重试')

  const confirmedRaw = await consumerApi.cart.checkoutConfirmation({
    address_id: addrId,
    snapshot_token: snapshotToken,
  })
  const confirmed = adaptCheckoutPreview(confirmedRaw)
  if (!confirmed?.quote_items?.length) throw new Error('结算确认响应格式无法识别。')

  preview.value = confirmed
  checkoutContext.value = {
    ...checkoutContext.value,
    snapshot_token: confirmed.snapshot_token || snapshotToken,
    store_id: confirmed.store_id || checkoutContext.value.store_id,
    merchant_id: confirmed.merchant_id || checkoutContext.value.merchant_id,
    quote_items: confirmed.quote_items,
  }

  const merchantId = confirmed.merchant_id || checkoutContext.value.merchant_id
  const storeId = confirmed.store_id || checkoutContext.value.store_id
  if (!merchantId || !storeId) throw new Error('结算商户信息不完整。')

  const quotePayload = {
    merchant_id: String(merchantId),
    store_id: String(storeId),
    address_id: addrId,
    items: confirmed.quote_items,
  }
  const quote = await consumerApi.orders.quote(quotePayload)
  if (!quote?.quote_fingerprint || !quote?.confirmation_token) {
    throw new Error('报价响应格式无法识别。')
  }

  const draft = await consumerApi.orders.createDraft({
    ...quotePayload,
    quote_fingerprint: quote.quote_fingerprint,
    confirmation_token: quote.confirmation_token,
    idempotency_key: draftIdempotencyKey(),
  })

  if (!draft?.public_id) {
    toast(draft?.note || '下单失败')
    return
  }

  const payResult = await completeTestPayment(draft)

  try {
    await consumerApi.cart.removeSelected()
  } catch { /* order already exists; cart cleanup is best-effort */ }
  toast(
    payResult?.payment_state === 'verified_paid'
      ? `支付成功，实付 ${payResult.payable_amount || ''}`
      : (draft.can_pay ? '订单已创建' : '订单已创建，支付通道未开放'),
  )
  try {
    if (typeof uni.removeStorageSync === 'function') uni.removeStorageSync(DRAFT_IDEMPOTENCY_KEY)
  } catch { /* keep going even if storage cleanup fails */ }
  uni.redirectTo({
    url: `/pages/order/index?id=${encodeURIComponent(draft.public_id)}`,
    fail: () => uni.navigateTo({ url: '/pages/orders/index' }),
  })
}

async function submitOrder() {
  if (submitting.value || !canAttemptSubmit.value) return
  if (!address.value) {
    toast('请先选择收货地址')
    goAddresses()
    return
  }

  submitting.value = true
  try {
    if (hasRealConsumerApi()) {
      await submitOrderReal()
      return
    }

    const latest = await consumerApi.cart.checkoutPreview(itemIds.value)
    if (!latest?.summary?.display_total) {
      throw new Error('结算金额核验失败')
    }
    preview.value = latest

    if (latest.can_submit === false || latest.preview) {
      toast(latest.submit_blocked_reason || '正式下单尚未开放，未创建订单')
      return
    }

    toast('下单接口尚未开放')
  } catch (err) {
    toast(checkoutErrorMessage(err))
  } finally {
    submitting.value = false
  }
}

function back() {
  uni.navigateBack({ fail: () => uni.reLaunch({ url: '/pages/cart/index' }) })
}

function toast(title) {
  showConsumerToast({ title, icon: 'none' })
}
</script>

<style scoped src="./confirm-page.css"></style>
