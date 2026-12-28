<template>
  <AppPageLayout class="detail-page" :show-tab-bar="false">
    <template #nav>
      <AppNavBar title="商品详情" manual-back @back="back">
        <template #right>
          <HomeButton class="detail-nav-btn" aria-label="分享" @click="share">
            <view class="detail-nav-icon"><HomeIcon name="share-white" inherit-size /></view>
          </HomeButton>
        </template>
      </AppNavBar>
    </template>

    <view class="detail-scroll">
      <view v-if="loading" class="detail-state">正在读取商品详情…</view>
      <view v-else-if="error || !product" class="detail-state">
        <text>{{ error || '商品详情暂不可用。' }}</text>
        <HomeButton class="detail-retry" @click="loadProduct">重试</HomeButton>
      </view>

      <template v-else>
        <view class="detail-hero-wrap">
          <view class="detail-hero">
            <swiper
              v-if="gallery.length"
              class="detail-swiper"
              circular
              :current="slide"
              @change="onSlide"
            >
              <swiper-item v-for="(img, index) in gallery" :key="index">
                <image class="detail-hero-img" :src="resolveCover(img)" mode="aspectFill" />
              </swiper-item>
            </swiper>
            <view v-else class="detail-hero-fallback"><HomeIcon name="bag" /></view>
            <text v-if="gallery.length" class="detail-counter">{{ slide + 1 }}/{{ gallery.length }}</text>
          </view>
        </view>

        <view class="detail-info">
          <view class="detail-price-row">
            <view class="detail-price-main">
              <text class="detail-price">
                <text class="detail-price-symbol">{{ priceParts.symbol }}</text>
                <text class="detail-price-amount">{{ priceParts.amount }}</text>
              </text>
              <text v-if="originalPrice" class="detail-price-origin">{{ originalPrice }}</text>
            </view>
            <text v-if="salesText" class="detail-sales">{{ salesText }}</text>
          </view>

          <view class="detail-title-row">
            <text v-if="badge" class="detail-badge">{{ badge }}</text>
            <text class="detail-title">{{ product.name }}</text>
          </view>
          <text v-if="subtitle" class="detail-subtitle">{{ subtitle }}</text>
          <text v-if="metaText" class="detail-meta">{{ metaText }}</text>
        </view>

        <view v-if="services.length" class="detail-services">
          <view v-for="item in services" :key="item.label" class="detail-service">
            <image
              class="detail-service-icon"
              :src="assetUrl('static/icons/service-check.svg')"
              mode="aspectFit"
            />
            <text class="detail-service-label">{{ item.label }}</text>
          </view>
        </view>

        <view class="detail-options">
          <HomeButton class="detail-option" @click="openSku">
            <view class="detail-option-main">
              <text class="detail-option-key">选择</text>
              <text class="detail-option-value">{{ skuLabel }}</text>
            </view>
            <image
              class="detail-option-chevron"
              :src="assetUrl('static/icons/next.svg')"
              mode="aspectFit"
            />
          </HomeButton>
          <HomeButton class="detail-option" @click="openDelivery">
            <view class="detail-option-main">
              <text class="detail-option-key">配送</text>
              <text class="detail-option-value">{{ deliveryRegion || '配送信息暂未提供' }}</text>
            </view>
            <image
              class="detail-option-chevron"
              :src="assetUrl('static/icons/next.svg')"
              mode="aspectFit"
            />
          </HomeButton>
          <HomeButton class="detail-option" @click="openReviews">
            <view class="detail-option-main">
              <text class="detail-option-key">评价</text>
              <text class="detail-option-value">{{ reviewEntryLabel }}</text>
            </view>
            <image
              class="detail-option-chevron"
              :src="assetUrl('static/icons/next.svg')"
              mode="aspectFit"
            />
          </HomeButton>
          <HomeButton
            v-if="storeEntry"
            class="detail-option"
            :aria-label="'进入店铺' + storeEntry.name"
            @click="openStore"
          >
            <view class="detail-option-main">
              <text class="detail-option-key">店铺</text>
              <text class="detail-option-value">{{ storeEntry.name }} · 进店收藏</text>
            </view>
            <image
              class="detail-option-chevron"
              :src="assetUrl('static/icons/next.svg')"
              mode="aspectFit"
            />
          </HomeButton>
        </view>

        <view v-if="packItems.length" class="detail-intro">
          <text class="detail-intro-title">礼包内容</text>
          <text v-for="item in packItems" :key="item.sku_id" class="detail-intro-text">
            {{ item.product_name }} {{ item.spec_label || '' }} × {{ item.quantity }}
          </text>
        </view>

        <view v-if="introVisible" class="detail-intro">
          <text class="detail-intro-title">商品介绍</text>
          <text v-if="introText" class="detail-intro-text">
            {{ introText }}
            <text v-if="product.preview">（UI 预览样例，非正式可售目录）</text>
          </text>
          <view v-if="parameters.length" class="detail-params">
            <view v-for="item in parameters" :key="item.parameter_name" class="detail-param">
              <text class="detail-param-name">{{ item.parameter_name }}</text>
              <text class="detail-param-value">{{ item.parameter_value }}</text>
            </view>
          </view>
          <DetailRichHtml v-if="detailHtml" :html="detailHtml" />
          <view v-else-if="detailImages.length" class="detail-intro-gallery">
            <image
              v-for="(img, index) in detailImages"
              :key="img + index"
              class="detail-intro-img"
              :src="resolveCover(img)"
              mode="widthFix"
            />
          </view>
        </view>
      </template>
    </view>

    <template #footer>
    <view v-if="product" class="detail-footer">
      <HomeButton class="detail-foot-icon" aria-label="客服" @click="openSupport">
        <view class="detail-foot-glyph"><HomeIcon name="headset-ink" inherit-size /></view>
        <text class="detail-foot-label">客服</text>
      </HomeButton>
      <HomeButton
        class="detail-foot-icon"
        :aria-label="favorited ? '取消收藏' : '收藏'"
        :aria-pressed="favorited ? 'true' : 'false'"
        :disabled="favoriteBusy"
        @click="toggleFavorite"
      >
        <view class="detail-foot-glyph"><HomeIcon :name="favorited ? 'heart-fill' : 'heart'" inherit-size /></view>
        <text class="detail-foot-label">{{ favorited ? '已收藏' : '收藏' }}</text>
      </HomeButton>
      <HomeButton class="detail-foot-icon" aria-label="购物车" @click="goCart">
        <CartBadge :count="cartCount" icon="cart-ink" />
        <text class="detail-foot-label">购物车</text>
      </HomeButton>
      <HomeButton class="detail-action detail-add" @click="addCart">加入购物车</HomeButton>
      <HomeButton class="detail-action detail-buy" @click="buyNow">立即购买</HomeButton>
    </view>
    </template>
  </AppPageLayout>

  <SkuSelectorSheet
      :open="skuOpen"
      :product="product"
      :intent="skuIntent"
      @close="closeSku"
      @confirm="onSkuConfirm"
      @update:selection="onSkuSelection"
    />
</template>

<script setup>
import {showConsumerToast} from "../utils/consumer-toast.js";

import { computed, ref } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import AppNavBar from './AppNavBar.vue'
import AppPageLayout from './AppPageLayout.vue'
import CartBadge from './CartBadge.vue'
import HomeButton from './HomeButton.vue'
import HomeIcon from './HomeIcon.vue'
import SkuSelectorSheet from './SkuSelectorSheet.vue'
import DetailRichHtml from './DetailRichHtml.vue'
import { consumerApi } from '../api/consumer.js'
import { getConsumerToken } from '../api/client.js'
import { buildProductFixtureDetail } from '../api/product-fixtures.js'
import { assetUrl, catalogMediaUrl } from '../utils/assets.js'
import { hasRealConsumerApi } from '../utils/consumer-api-mode.js'
import { catalogDisplayPrice } from '../utils/cart-snapshot-map.js'
import { formatAmountLabel } from '../utils/checkout-preview-map.js'

const productId = ref('')
const product = ref(null)
const loading = ref(false)
const error = ref('')
const slide = ref(0)
const skuOpen = ref(false)
const skuIntent = ref('select')
const selectedSku = ref('')
const selectedVariantId = ref('')
const selectedQuantity = ref(1)
const cartCount = ref(0)
const favorited = ref(false)
const favoriteMerchantId = ref('')
const favoriteBusy = ref(false)

const packItems = computed(() => Array.isArray(product.value?.pack_items) ? product.value.pack_items : [])

const gallery = computed(() => {
  const images = []
  const cover = typeof product.value?.cover_url === 'string' ? product.value.cover_url.trim() : ''
  if (cover) images.push(cover)
  const galleryImages = Array.isArray(product.value?.gallery_images) ? product.value.gallery_images : []
  for (const item of galleryImages) {
    const url = typeof item === 'string' ? item.trim() : ''
    if (url && !images.includes(url)) images.push(url)
  }
  return images
})

const detailImages = computed(() => {
  const images = product.value?.detail_images
  return Array.isArray(images) ? images.filter(Boolean) : []
})

const detailHtml = computed(() => {
  const html = product.value?.detail_html
  return typeof html === 'string' && html.trim() ? html : ''
})

const metaText = computed(() => {
  const parts = [
    product.value?.merchant_name,
    product.value?.brand_name,
    product.value?.category_name,
    product.value?.unit_name ? `单位 ${product.value.unit_name}` : '',
  ].map((value) => (typeof value === 'string' ? value.trim() : '')).filter(Boolean)
  return parts.join(' · ')
})

const storeEntry = computed(() => {
  const skus = Array.isArray(product.value?.skus) ? product.value.skus : []
  const selected = realCartSku()
  const sku = selected || skus.find((row) => row?.store_id != null && String(row.store_id).trim())
  const storeId = sku?.store_id == null ? '' : String(sku.store_id).trim()
  if (!storeId) return null
  const name = String(sku.store_name || product.value?.merchant_name || '店铺').trim() || '店铺'
  return { id: storeId, name }
})

const displayPrice = computed(() => catalogDisplayPrice(product.value))

const priceParts = computed(() => {
  const raw = displayPrice.value || '¥ —'
  const matched = String(raw).match(/^([¥￥$€£]?)\s*(.*)$/)
  if (!matched) return { symbol: '¥', amount: raw }
  return {
    symbol: matched[1] || '¥',
    amount: (matched[2] || '').trim() || '—',
  }
})

function moneyNumber(value) {
  const raw = String(value ?? '').replace(/[^\d.]/g, '')
  const amount = Number(raw)
  return Number.isFinite(amount) ? amount : null
}

const originalPrice = computed(() => {
  const selected = Array.isArray(product.value?.skus)
    ? product.value.skus.find((sku) => String(sku.id) === String(selectedSkuId()))
    : null
  const value = selected?.list_price || product.value?.original_price || product.value?.list_price || ''
  if (typeof value !== 'string' || !value.trim()) return ''
  const listAmount = moneyNumber(value)
  const saleAmount = moneyNumber(selected?.price || product.value?.min_price || product.value?.price)
  if (listAmount == null || saleAmount == null || listAmount <= saleAmount) return ''
  return formatAmountLabel(value.trim()) || value.trim()
})

const salesText = computed(() => {
  const value = product.value?.sales_text || product.value?.sold_text || ''
  return typeof value === 'string' ? value.trim() : ''
})

const badge = computed(() => {
  const value = product.value?.badge || product.value?.tag || ''
  return typeof value === 'string' ? value.trim() : ''
})

const subtitle = computed(() => {
  const value = product.value?.subtitle || product.value?.selling_points || ''
  return typeof value === 'string' ? value.trim() : ''
})

const services = computed(() => {
  const list = product.value?.services
  const items = Array.isArray(list)
    ? list
      .map((item) => {
        if (typeof item === 'string') return { label: item }
        if (item && typeof item.label === 'string') return { label: item.label }
        return null
      })
      .filter(Boolean)
    : []
  const warranty = typeof product.value?.warranty_summary === 'string' ? product.value.warranty_summary.trim() : ''
  if (warranty && !items.some((item) => item.label === warranty)) items.push({ label: warranty })
  return items
})

const skuLabel = computed(() => {
  if (selectedSku.value) return `规格：${selectedSku.value}`
  const value = product.value?.sku_label || product.value?.spec_label || ''
  if (typeof value === 'string' && value.trim()) return value.trim()
  const skus = Array.isArray(product.value?.skus) ? product.value.skus : []
  if (skus.length === 1 && typeof skus[0]?.spec_label === 'string' && skus[0].spec_label.trim()) {
    return `规格：${skus[0].spec_label.trim()}`
  }
  return '请选择规格'
})

const hasSkuContract = computed(() => {
  const selector = product.value?.sku_selector
  if (!selector || typeof selector !== 'object') return false
  if (selector.contract_ready === false) return false
  return Array.isArray(selector.groups)
    && selector.groups.length > 0
    && Array.isArray(selector.variants)
    && selector.variants.length > 0
})

const deliveryRegion = computed(() => {
  const mode = product.value?.shipping_mode
  const free = product.value?.free_shipping
  const parts = []
  if (mode === 'express') parts.push('快递配送')
  else if (mode === 'pickup') parts.push('到店自提')
  if (free === 1 || free === '1') parts.push('包邮')
  else if (free === 0 || free === '0') parts.push('不包邮')
  if (parts.length) return parts.join(' · ')
  const value = product.value?.delivery_region || product.value?.ship_from || ''
  return typeof value === 'string' && value.trim() && value.trim() !== '配送信息待接口提供' ? value.trim() : ''
})

const parameters = computed(() => {
  const list = product.value?.parameters
  if (!Array.isArray(list)) return []
  return list.filter((item) => item && typeof item.parameter_name === 'string' && item.parameter_name.trim() && typeof item.parameter_value === 'string' && item.parameter_value.trim())
})

const introText = computed(() => {
  const value = product.value?.summary || ''
  return typeof value === 'string' ? value.trim() : ''
})

const introVisible = computed(() => Boolean(introText.value || detailHtml.value || detailImages.value.length || parameters.value.length || product.value?.preview))

const reviewEntryLabel = computed(() => {
  const summary = product.value?.review_summary
  if (!summary || typeof summary !== 'object') return '查看评价'
  if (typeof summary.summary === 'string' && summary.summary.trim()) return summary.summary.trim()
  if (summary.has_reviews && summary.score) return `${summary.score}分`
  return '暂无评价'
})

function resolveCover(url) {
  return catalogMediaUrl(url)
}

function skuOptionLabel(sku) {
  const spec = typeof sku?.spec_label === 'string' ? sku.spec_label.trim() : ''
  return spec || `规格 ${sku.id}`
}

function buildRealSkuSelector(item, skus) {
  const valid = skus.filter((sku) =>
    sku && sku.id != null && sku.store_id != null
    && String(sku.id).trim()
    && String(sku.store_id).trim()
    && typeof sku.price === 'string'
    && /^[0-9]+([.][0-9]{1,2})?$/.test(sku.price)
  )

  if (!valid.length) return null

  const skuOptions = new Map()
  const storeOptions = new Map()

  for (const sku of valid) {
    const skuId = String(sku.id)
    const storeId = String(sku.store_id)

    skuOptions.set(skuId, {
      value: skuId,
      label: skuOptionLabel(sku),
    })

    storeOptions.set(storeId, {
      value: storeId,
      label: sku.store_name || `门店 ${storeId}`,
    })
  }

  return {
    contract_ready: true,
    purchasable: true,
    product_name: item.name,
    cover_url: item.cover_url,
    groups: [
      {
        key: 'sku',
        name: '规格',
        options: Array.from(skuOptions.values()),
      },
      {
        key: 'store',
        name: '门店',
        options: Array.from(storeOptions.values()),
      },
    ],
    variants: valid.map((sku) => ({
      id: `${sku.id}:${sku.store_id}`,
      attrs: {
        sku: String(sku.id),
        store: String(sku.store_id),
      },
      sellable: sku.sellable !== false,
      display_price: `¥${sku.price}`,
      stock: sku.stock ?? null,
      cover_url: sku.cover_url || item.cover_url,
    })),
    quantity_rules: { min: 1, step: 1, max: null },
  }
}

function normalizeProduct(item, fromRealApi = false) {
  if (!item || typeof item.name !== 'string') return null
  const id = item.id == null ? '' : String(item.id).trim()
  if (!id) return null

  const skus = Array.isArray(item.skus) ? item.skus : []
  const existing = item.sku_selector

  const usable = existing
    && typeof existing === 'object'
    && existing.contract_ready !== false
    && Array.isArray(existing.groups)
    && existing.groups.length > 0
    && Array.isArray(existing.variants)
    && existing.variants.length > 0

  const blocked = existing?.contract_ready === false
    || existing?.purchasable === false

  const skuSelector = usable || blocked
    ? existing
    : (fromRealApi && item.preview !== true
      ? buildRealSkuSelector(item, skus)
      : null)

  return {
    ...item,
    id,
    skus,
    sku_selector: skuSelector,
    display_price: catalogDisplayPrice(item),
  }
}

function realCartSku() {
  const skus = Array.isArray(product.value?.skus) ? product.value.skus : []
  if (selectedVariantId.value) {
    const [skuId, storeId] = String(selectedVariantId.value).split(':')
    return skus.find((sku) => String(sku.id) === String(skuId) && (!storeId || String(sku.store_id) === String(storeId))) || null
  }
  return skus.length === 1 ? skus[0] : null
}

async function putRealCartItem() {
  const sku = realCartSku()
  if (!sku?.id || !sku.store_id) {
    toast(Array.isArray(product.value?.skus) && product.value.skus.length > 1
      ? '请先选择可售规格'
      : '当前商品缺少可售规格或门店')
    return false
  }
  await consumerApi.cart.putItem({
    sku_id: String(sku.id),
    store_id: String(sku.store_id),
    quantity: selectedQuantity.value,
    selected: true,
  })
  return true
}

function applyProduct(record, fromRealApi = false) {
  const normalized = normalizeProduct(record, fromRealApi)
  if (!normalized) return false
  product.value = normalized
  selectedSku.value = ''
  selectedVariantId.value = ''
  selectedQuantity.value = 1
  slide.value = 0
  error.value = ''
  return true
}

async function syncFavoriteState() {
  if (!hasRealConsumerApi() || !product.value?.id || !getConsumerToken()) {
    favorited.value = false
    favoriteMerchantId.value = ''
    return
  }
  try {
    const data = await consumerApi.favorites.list({ page: 1, page_size: 100 })
    const list = Array.isArray(data?.items) ? data.items : []
    const row = list.find((item) => String(item.product_id) === String(product.value.id))
    favorited.value = Boolean(row)
    favoriteMerchantId.value = row?.merchant_id == null ? '' : String(row.merchant_id)
  } catch {
    favorited.value = false
    favoriteMerchantId.value = ''
  }
}

function catalogErrorMessage(err) {
  if (err?.status === 401) return err?.message || '登录状态已失效，请重新登录。'
  if (err?.status === 403) return err?.message || '当前账号没有访问权限。'
  if (err?.status === 404) return '商品不存在或目录接口尚未开放。'
  if (err?.status === 422) return err?.message || '请求参数不正确。'
  if (err?.status === 503) return err?.message || '商品目录服务暂不可用。'
  return err?.message || '商品详情服务暂不可用。'
}

async function loadProduct() {
  if (!productId.value) {
    error.value = '缺少商品编号。'
    product.value = null
    return
  }
  loading.value = true
  error.value = ''
  favorited.value = false
  if (!hasRealConsumerApi()) {
    const demo = buildProductFixtureDetail(productId.value)
    if (demo && applyProduct(demo)) {
      loading.value = false
      return
    }
  }
  try {
    const result = await consumerApi.products.detail(productId.value)
    const record = result?.record && typeof result.record === 'object' ? result.record : result
    if (!applyProduct(record, true)) throw new Error('商品详情响应格式待确认。')
    await syncFavoriteState()
    if (getConsumerToken() && productId.value) {
      const payload = { product_id: String(productId.value) }
      const merchantId = record?.merchant_id ?? record?.merchantId
      if (merchantId != null && String(merchantId).trim() !== '') payload.merchant_id = String(merchantId)
      consumerApi.browsingHistory.record(payload).catch(() => { /* browse record is best-effort when gate off */ })
    }
  } catch (err) {
    product.value = null
    error.value = catalogErrorMessage(err)
  } finally {
    loading.value = false
  }
}

function onSlide(event) {
  slide.value = Number(event?.detail?.current || 0)
}

function back() {
  uni.navigateBack({ fail: () => uni.reLaunch({ url: '/pages/home/index' }) })
}

function share() {
  toast('分享服务尚未接入')
}

function openStore() {
  const storeId = storeEntry.value?.id
  if (!storeId) {
    toast('当前商品暂无店铺入口')
    return
  }
  uni.navigateTo({
    url: `/pages/store/index?id=${encodeURIComponent(storeId)}`,
    fail: () => toast('店铺首页暂不可用'),
  })
}

async function openSupport() {
  if (!hasRealConsumerApi()) {
    uni.navigateTo({
      url: '/pages/support/index',
      fail: () => toast('客服入口尚未接通'),
    })
    return
  }
  if (!getConsumerToken()) {
    toast('请先登录后再联系商家')
    return
  }
  if (!productId.value) {
    toast('缺少商品编号')
    return
  }
  try {
    const data = await consumerApi.chatSessions.open({ product_id: String(productId.value) })
    if (!data?.public_id) {
      toast('未能打开商家会话')
      return
    }
    uni.navigateTo({
      url: `/pages/message-chat/index?id=${encodeURIComponent(data.public_id)}`,
      fail: () => toast('私信聊天页尚未接通'),
    })
  } catch (err) {
    if (err?.status === 401) toast(err?.message || '登录状态已失效')
    else if (err?.status === 503) toast(err?.message || '聊天发送暂未开放')
    else toast(err?.message || '联系商家失败')
  }
}

function goCart() {
  uni.navigateTo({ url: '/pages/cart/index' })
}

async function toggleFavorite() {
  if (!product.value?.id || favoriteBusy.value) return
  if (!getConsumerToken()) {
    toast('请先登录后再收藏')
    return
  }
  favoriteBusy.value = true
  try {
    if (favorited.value) {
      if (!favoriteMerchantId.value) {
        await syncFavoriteState()
      }
      if (!favoriteMerchantId.value) {
        toast('取消收藏失败，请到收藏列表处理')
        return
      }
      const data = await consumerApi.favorites.remove(favoriteMerchantId.value, product.value.id)
      if (data?.removed === true) {
        favorited.value = false
        favoriteMerchantId.value = ''
        toast('已取消收藏')
      } else {
        toast('取消收藏结果待确认')
      }
      return
    }
    const data = await consumerApi.favorites.add(product.value.id)
    if (data?.product_id || data?.created_at) {
      favorited.value = true
      favoriteMerchantId.value = data?.merchant_id == null ? favoriteMerchantId.value : String(data.merchant_id)
      toast(data?.preview ? '演示收藏已记录（非正式）' : '已收藏')
    } else {
      toast('收藏结果待确认')
    }
  } catch (err) {
    if (err?.status === 503) toast(err?.message || '收藏写入暂未开放')
    else if (err?.status === 404) toast(err?.message || '商品不可收藏或不存在')
    else if (err?.status === 401) toast(err?.message || '登录状态已失效')
    else toast(err?.message || (favorited.value ? '取消收藏失败' : '收藏失败'))
  } finally {
    favoriteBusy.value = false
  }
}

function openSku(intent = 'select') {
  skuIntent.value = intent
  skuOpen.value = true
}

function closeSku() {
  skuOpen.value = false
}

function onSkuSelection(payload) {
  if (!payload || typeof payload !== 'object') return
  if (typeof window !== 'undefined') {
    window.__skuSelectorDebug = {
      complete: !!payload.complete,
      sellable: !!payload.sellable,
      labels: Array.isArray(payload.labels) ? payload.labels : [],
      quantity: payload.quantity,
      variantId: payload.variant?.id || null,
      intent: skuIntent.value,
    }
  }
}

function onSkuConfirm(payload) {
  if (!payload?.variant?.id) {
    toast('请选择完整可售规格')
    return
  }
  selectedSku.value = payload.labelText || ''
  selectedVariantId.value = String(payload.variant.id)
  selectedQuantity.value = Number(payload.quantity) > 0 ? Number(payload.quantity) : 1
  closeSku()

  if (payload.intent === 'select') {
    toast('已选择规格')
    return
  }

  if (product.value?.preview || payload.preview) {
    toast(payload.intent === 'buy' ? '预览样例，不可下单' : '预览样例，不可加入购物车')
    return
  }

  if (!requireLogin()) return

  if (payload.intent === 'cart') {
    if (hasRealConsumerApi()) {
      putRealCartItem().then((ok) => { if (ok) toast('已加入购物车') }).catch((err) => toast(err?.message || '加入购物车失败'))
      return
    }
    toast('购物车写入接口尚未接入')
    return
  }
  if (payload.intent === 'buy') {
    if (hasRealConsumerApi()) {
      buyNow()
      return
    }
    toast('下单接口尚未接入')
  }
}

function selectedSkuId() {
  if (selectedVariantId.value) return String(selectedVariantId.value).split(':')[0]
  const skus = Array.isArray(product.value?.skus) ? product.value.skus : []
  return skus.length === 1 ? String(skus[0].id) : ''
}

function openDelivery() {
  toast(deliveryRegion.value || '配送信息暂未提供')
}

function openReviews() {
  if (!product.value?.id) return
  const summary = product.value?.review_summary
  if (summary && summary.available === false) {
    toast(summary.summary || '评价暂不可用')
    return
  }
  uni.navigateTo({
    url: `/pages/reviews/index?product_id=${encodeURIComponent(product.value.id)}`,
    fail: () => toast('评价列表页尚未接通'),
  })
}

function requireLogin() {
  if (getConsumerToken()) return true
  uni.navigateTo({ url: '/pages/account/index' })
  return false
}

async function addCart() {
  if (hasRealConsumerApi()) {
    if (product.value?.preview) {
      toast('预览样例，不可加入购物车')
      return
    }
    if (!requireLogin()) return
    if (!realCartSku()) {
      openSku('cart')
      return
    }
    try {
      const ok = await putRealCartItem()
      if (ok) toast('已加入购物车')
    } catch (err) {
      toast(err?.message || '加入购物车失败')
    }
    return
  }
  if (!hasSkuContract.value) {
    openSku('cart')
    return
  }
  if (!selectedVariantId.value) {
    openSku('cart')
    return
  }
  if (product.value?.preview) {
    toast('预览样例，不可加入购物车')
    return
  }
  if (!requireLogin()) return
  toast('购物车写入接口尚未接入')
}

async function buyNow() {
  if (hasRealConsumerApi()) {
    if (!requireLogin()) return
    if (!realCartSku()) {
      openSku('buy')
      return
    }
    try {
      const sku = realCartSku()
      const quantity = Number(selectedQuantity.value)

      if (product.value?.preview
          || product.value?.sku_selector?.purchasable === false
          || product.value?.sku_selector?.contract_ready === false
          || !sku?.id || !sku.store_id
          || !Number.isInteger(quantity)
          || quantity < 1 || quantity > 1000) {
        toast('当前商品规格不可购买')
        return
      }

      const params = [
        ['mode', 'direct'],
        ['product_id', product.value.id],
        ['sku_id', sku.id],
        ['store_id', sku.store_id],
        ['quantity', quantity],
      ].map(([key, value]) =>
        `${key}=${encodeURIComponent(String(value))}`
      ).join('&')

      uni.navigateTo({
        url: `/pages/confirm/index?${params}`
      })
    } catch (err) {
      toast(err?.message || '暂时无法进入结算')
    }
    return
  }
  if (!hasSkuContract.value) {
    openSku('buy')
    return
  }
  if (!selectedVariantId.value) {
    openSku('buy')
    return
  }
  if (product.value?.preview) {
    toast('预览样例，不可下单')
    return
  }
  if (!requireLogin()) return
  toast('下单接口尚未接入')
}

function toast(title) {
  showConsumerToast({ title, icon: 'none' })
}

onLoad((query) => {
  if (query?.id != null) productId.value = String(query.id)
  loadProduct()
})
</script>

<style scoped src="./detail-page.css"></style>
