<template>
  <AppPageLayout
    class="mall-page"
    show-tab-bar
    tab-current="mall"
  >
    <template #nav>
      <view class="mall-hero">
        <view class="mall-brand">
          <image class="mall-header-gift" :src="assetUrl('static/mall/premium-v2/header-gift.png')" mode="aspectFit" aria-hidden="true" />
          <view class="mall-brand-left">
            <image
              class="mall-brand-logo"
              :src="assetUrl('static/home/brand-logo.png')"
              mode="aspectFit"
              aria-hidden="true"
            />
            <view class="mall-brand-copy">
              <text class="mall-brand-title">价值电商</text>
              <text class="mall-brand-sub">消费创造价值·让生活更美好</text>
            </view>
          </view>
          <view class="mall-actions">
            <HomeButton class="mall-action" aria-label="购物车" @click="go('cart')">
              <view class="mall-action-icon"><HomeIcon name="bag-white" inherit-size /></view>
            </HomeButton>
            <HomeButton class="mall-action" aria-label="消息" @click="goMessages">
              <view class="mall-action-icon"><HomeIcon name="bell-white" inherit-size /></view>
            </HomeButton>
          </view>
        </view>

        <view class="mall-search">
          <view class="mall-search-icon"><HomeIcon name="search" inherit-size /></view>
          <input
            v-model="keyword"
            aria-label="搜索商品、商家、服务"
            placeholder="搜索商品、商家、服务"
            confirm-type="search"
            :maxlength="80"
            @confirm="search"
          />
          <HomeButton class="mall-search-btn" @click="search">搜索</HomeButton>
        </view>
      </view>
    </template>

    <view class="mall-body">
      <scroll-view scroll-x class="mall-categories-scroll" :show-scrollbar="false">
        <view class="mall-categories">
          <HomeButton
            v-for="cat in categories"
            :key="cat.label"
            class="mall-category"
            :class="{ 'is-active': selectedCategory === cat.label }"
            :aria-label="cat.label"
            :aria-pressed="selectedCategory === cat.label"
            @click="selectCategory(cat)"
          >
            <view class="mall-category-icon" :class="'tone-' + cat.tone">
              <image v-if="premiumIcon(cat.label)" class="mall-premium-icon" :src="premiumIcon(cat.label)" mode="aspectFit" />
              <view v-else class="mall-category-glyph"><HomeIcon :name="cat.icon" inherit-size /></view>
            </view>
            <text class="mall-category-label">{{ cat.label }}</text>
          </HomeButton>
        </view>
      </scroll-view>

      <HomeButton class="mall-promo" aria-label="品质好物优选商城，立即选购" @click="go('search')">
        <view class="mall-promo-copy">
          <text class="mall-promo-title">品质好物 优选商城</text>
          <text class="mall-promo-sub">精选商品 · 放心选购</text>
          <view class="mall-promo-cta">立即选购 ›</view>
        </view>
        <image
          class="mall-promo-art"
          :src="assetUrl('static/mall/premium-v2/promo-products.webp')"
          mode="aspectFit"
          aria-hidden="true"
        />
      </HomeButton>

      <view class="mall-section">
        <view class="mall-section-left">
          <HomeIcon name="flame" class="mall-flame" />
          <text class="mall-section-title">热门推荐</text>
        </view>
        <HomeButton class="mall-more" @click="go('category')">查看更多 ›</HomeButton>
      </view>

      <AppListState
        v-if="catalogLoading && !visibleProducts.length"
        kind="loading"
        title="正在读取商品目录…"
      />
      <AppListState
        v-else-if="catalogError && !visibleProducts.length"
        kind="error"
        title="商品目录暂不可用"
        :description="catalogError"
        action-label="重试"
        @action="loadProducts"
      />
      <AppListState
        v-else-if="!visibleProducts.length"
        kind="empty"
        title="当前暂无可展示商品"
      />
      <view v-else class="mall-grid">
        <text v-if="usingUiFixture" class="mall-preview-note">
          {{ catalogNote || '接口返回 UI 预览样例 · 正式价格与库存以上线目录为准' }}
        </text>
        <HomeButton
          v-for="product in visibleProducts"
          :key="product.id"
          class="mall-product"
          :aria-label="product.name"
          @click="openProduct(product)"
        >
          <view class="mall-cover">
            <image
              v-if="product.cover_url"
              :src="resolveCover(product.cover_url)"
              mode="aspectFill"
            />
            <view v-else class="mall-cover-fallback"><HomeIcon name="bag" /></view>
            <view
              class="mall-cart-btn"
              aria-label="加入购物车"
              @click.stop="addCart(product)"
            >
              <view class="mall-cart-glyph"><HomeIcon name="cart" inherit-size /></view>
            </view>
          </view>
          <view class="mall-product-body">
            <text class="mall-product-name">{{ product.name }}</text>
            <text v-if="product.summary" class="mall-product-desc">{{ product.summary }}</text>
            <view class="mall-product-foot">
              <text class="mall-product-price">{{ formatPrice(product) }}</text>
            </view>
          </view>
        </HomeButton>
      </view>
    </view>
  </AppPageLayout>
</template>

<script setup>
import {showConsumerToast} from "../utils/consumer-toast.js";

import { computed, ref } from 'vue'
import { onShow } from '@dcloudio/uni-app'
import AppPageLayout from './AppPageLayout.vue'
import AppListState from './AppListState.vue'
import HomeButton from './HomeButton.vue'
import HomeIcon from './HomeIcon.vue'
import { consumerApi } from '../api/consumer.js'
import { assetUrl, catalogMediaUrl } from '../utils/assets.js'
import { catalogDisplayPrice } from '../utils/cart-snapshot-map.js'
import { hasRealConsumerApi } from '../utils/consumer-api-mode.js'
import { runCatalogAddToCart } from '../utils/add-to-cart.js'

const FALLBACK_CATEGORIES = [
  { id: '', label: '全部分类', icon: 'cat-grid-white', tone: 'all' },
  { id: '', label: '食品生鲜', icon: 'cat-fresh-white', tone: 'fresh' },
  { id: '', label: '日用百货', icon: 'cat-daily-white', tone: 'daily' },
  { id: '', label: '数码家电', icon: 'cat-digital-white', tone: 'digital' },
  { id: '', label: '服饰鞋包', icon: 'cat-apparel-white', tone: 'fashion' },
]
const CATEGORY_TONES = [
  { icon: 'cat-fresh-white', tone: 'fresh' },
  { icon: 'cat-daily-white', tone: 'daily' },
  { icon: 'cat-digital-white', tone: 'digital' },
  { icon: 'cat-apparel-white', tone: 'fashion' },
]

function premiumIcon(label) {
  const name = String(label || '')
  const key = name === '全部分类' ? 'all' : /本地生活/.test(name) ? 'local' : /食品|生鲜|果蔬/.test(name) ? 'food' : /电脑|办公/.test(name) ? 'computer' : /手机|数码/.test(name) ? 'phone' : ''
  return key ? assetUrl(`static/mall/premium-v2/category-${key}.png`) : ''
}

const categories = ref(FALLBACK_CATEGORIES.map((item) => ({ ...item })))
const keyword = ref('')
const selectedCategory = ref('全部分类')
const selectedCategoryId = ref('')
const catalogLoading = ref(false)
const cartBusy = ref(false)
const catalogError = ref('')
const catalogNote = ref('')
const catalogSource = ref('')
const products = ref([])

const usingUiFixture = computed(() => catalogSource.value === 'ui_fixture'
  || products.value.some((item) => item.preview))

const visibleProducts = computed(() => products.value)

function normalizeProduct(item) {
  if (!item || typeof item.name !== 'string') return null
  const id = item.id == null ? '' : String(item.id).trim()
  return id ? { ...item, id, display_price: catalogDisplayPrice(item) } : null
}

function formatPrice(product) {
  const price = catalogDisplayPrice(product)
  if (price === '价格待确认') return '待确认'
  return price
}

function resolveCover(url) {
  return catalogMediaUrl(url)
}

function categoryRows(payload) {
  if (Array.isArray(payload?.items)) return payload.items
  if (Array.isArray(payload)) return payload
  return []
}

function findCategoryIdByName(nodes, name) {
  for (const node of nodes || []) {
    if (node?.name === name && node?.id != null) return String(node.id)
    const nested = findCategoryIdByName(node?.children, name)
    if (nested) return nested
  }
  return ''
}

async function loadCategories() {
  try {
    const result = await consumerApi.categories.list()
    const rows = categoryRows(result)
    if (!rows.length) return
    if (hasRealConsumerApi()) {
      categories.value = [
        { id: '', label: '全部分类', icon: 'cat-grid-white', tone: 'all' },
        ...rows.map((row, index) => {
          const tone = CATEGORY_TONES[index % CATEGORY_TONES.length]
          return {
            id: row?.id == null ? '' : String(row.id),
            label: String(row?.name || '').trim(),
            icon: tone.icon,
            tone: tone.tone,
          }
        }).filter((row) => row.id && row.label),
      ]
    } else {
      categories.value = FALLBACK_CATEGORIES.map((item) => ({
        ...item,
        id: item.label === '全部分类' ? '' : findCategoryIdByName(rows, item.label),
      }))
    }
    const current = categories.value.find((item) => item.label === selectedCategory.value)
    selectedCategoryId.value = current?.id || ''
  } catch {
    /* 分类树失败时仍展示商品，点分类再按名称回退 */
  }
}

async function loadProducts() {
  const showBlockingLoad = !products.value.length
  if (showBlockingLoad) catalogLoading.value = true
  catalogError.value = ''
  catalogNote.value = ''
  catalogSource.value = ''
  try {
    const params = { page: 1, page_size: hasRealConsumerApi() ? 100 : 12 }
    if (selectedCategoryId.value) params.category_id = selectedCategoryId.value
    else if (!hasRealConsumerApi() && selectedCategory.value && selectedCategory.value !== '全部分类') {
      params.category = selectedCategory.value
    }
    const result = await consumerApi.products.list(params)
    if (!Array.isArray(result?.items)) throw new Error('商品目录返回格式尚未确认。')
    const items = result.items.map(normalizeProduct).filter(Boolean)
    products.value = items
    catalogSource.value = typeof result.source === 'string' ? result.source : ''
    catalogNote.value = typeof result.note === 'string' ? result.note : ''
  } catch (error) {
    if (!products.value.length) {
      products.value = []
      catalogSource.value = ''
      catalogNote.value = ''
    }
    catalogError.value = error?.message || '商品目录服务暂不可用。'
  } finally {
    catalogLoading.value = false
  }
}

async function selectCategory(cat) {
  selectedCategory.value = cat.label
  selectedCategoryId.value = cat.id || ''
  if (!selectedCategoryId.value && cat.label !== '全部分类') {
    try {
      const result = await consumerApi.categories.list()
      selectedCategoryId.value = findCategoryIdByName(categoryRows(result), cat.label)
    } catch { /* keep empty id; list stays unfiltered only if still missing */ }
  }
  loadProducts()
}

function go(target, value = '') {
  const routes = {
    search: '/pages/search/index',
    category: '/pages/category/index',
    detail: '/pages/detail/index',
    cart: '/pages/cart/index',
  }
  const url = routes[target]
  if (!url) return
  const param = target === 'detail' ? 'id' : 'q'
  uni.navigateTo({ url: url + (value ? '?' + param + '=' + encodeURIComponent(value) : '') })
}

function search() {
  const query = keyword.value.trim()
  if (!query) {
    toast('请输入搜索关键词')
    return
  }
  go('search', query)
}

function openProduct(product) {
  const id = product?.id == null ? '' : String(product.id).trim()
  if (!id) {
    toast('商品信息无效')
    return
  }
  // 预览样例也可进入详情页（详情页标明非正式目录）；加购仍按预览拦截。
  go('detail', id)
}

async function addCart(product) {
  if (cartBusy.value) return
  cartBusy.value = true
  try {
    await runCatalogAddToCart(product, {
      toast,
      goLogin: () => uni.navigateTo({ url: '/pages/account/index' }),
      goDetail: (id) => go('detail', id),
    })
  } finally {
    cartBusy.value = false
  }
}

function goMessages() {
  uni.navigateTo({
    url: '/pages/messages/index',
    fail: () => toast('消息中心尚未接通'),
  })
}

function toast(title) {
  showConsumerToast({ title, icon: 'none' })
}

onShow(async () => {
  await loadCategories()
  await loadProducts()
})
</script>

<style scoped src="./mall-page.css"></style>
