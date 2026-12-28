<template>
  <AppPageLayout class="home-shell" show-tab-bar tab-current="home">
    <template #nav>
    <view class="masthead">
      <view class="brand-row">
        <!-- V2 brand mark from design visual-fixture (white plate + smile bag) -->
        <image
          class="logo"
          :src="assetUrl('static/home/brand-logo.png')"
          mode="aspectFit"
          aria-hidden="true"
        />
        <view class="brand-copy">
          <text class="brand-title">价值电商</text>
          <text class="tagline">优质商品 · 价值消费 · 共享成长</text>
        </view>
        <view class="header-actions">
          <HomeButton
            v-for="action in headerActions"
            :key="action.label"
            class="header-action"
            :aria-label="action.label"
            @click="openFeature(action.label)"
          >
            <HomeIcon :name="action.icon" />
          </HomeButton>
        </view>
      </view>

      <view class="search">
        <HomeIcon class="search-icon" name="search" />
        <input
          v-model="keyword"
          aria-label="搜索商品、品牌、服务"
          placeholder="搜索商品、品牌、服务"
          confirm-type="search"
          :maxlength="80"
          @confirm="search"
        />
        <HomeButton class="search-submit" @click="search">搜索</HomeButton>
      </view>
    </view>
    </template>

    <view class="home-v2">
    <view class="content">
      <view class="promotion">
        <swiper
          class="banner"
          :current="slide"
          :duration="280"
          :indicator-dots="false"
          circular
          @change="slide = $event.detail.current"
        >
          <swiper-item v-for="item in banners" :key="item.id || item.title">
            <image
              v-if="item.src"
              class="banner-art"
              :src="item.src"
              mode="aspectFill"
              :aria-label="item.title"
            />
            <view v-else class="banner-fallback" :aria-label="item.title" />
          </swiper-item>
        </swiper>
        <view class="banner-controls" aria-hidden="false">
          <HomeButton
            v-for="(item, index) in banners"
            :key="item.id || item.title"
            class="banner-control"
            :aria-label="'切换横幅：' + item.title"
            :aria-pressed="slide === index"
            @click="slide = index"
          >
            <view :class="['dot', { active: slide === index }]" />
          </HomeButton>
        </view>
      </view>

      <view class="features">
        <HomeButton
          v-for="feature in features"
          :key="feature.label"
          class="feature"
          :aria-label="feature.label"
          @click="activateFeature(feature)"
        >
          <view class="feature-icon">
            <image class="feature-art" :src="assetUrl(feature.art)" mode="aspectFit" aria-hidden="true" />
          </view>
          <text class="feature-label">{{ feature.label }}</text>
        </HomeButton>
      </view>

      <view class="local-life">
        <view class="local-header">
          <text class="local-title">本地生活</text>
          <view class="local-divider" aria-hidden="true" />
          <text class="local-subtitle">吃喝玩乐 · 身边好店</text>
          <HomeButton class="local-more" @click="activateFeature({ label: '本地生活' })">查看更多 ›</HomeButton>
        </view>
        <view class="local-cards">
          <HomeButton
            v-for="item in localItems"
            :key="item.label"
            class="local-card"
            :aria-label="item.label"
            @click="openLocalLifeCard(item)"
          >
            <!-- full crop already contains white pill labels -->
            <image class="local-art" :src="assetUrl(item.art)" mode="aspectFill" aria-hidden="true" />
          </HomeButton>
        </view>
      </view>

      <HomeButton class="food-brands-banner" aria-label="大牌点餐" @click="activateFeature({ label: '大牌点餐' })">
        <image
          class="food-brands-art"
          :src="assetUrl('static/home/food-brands-banner.webp')"
          mode="aspectFill"
          aria-hidden="true"
        />
      </HomeButton>

      <HomeButton class="gift-banner" aria-label="大礼包专区" @click="activateFeature({ label: '礼包专区' })">
        <image class="gift-art" :src="assetUrl('static/home/gift.webp')" mode="aspectFill" aria-hidden="true" />
      </HomeButton>

      <view class="daily-task">
        <view class="daily-task-copy">
          <text class="daily-task-title">每日任务</text>
          <text class="daily-task-sub">完成任务获得消费值</text>
        </view>
        <HomeButton class="daily-task-go" aria-label="去完成每日任务" @click="openTabPage('/pages/tasks/index')">
          去完成
        </HomeButton>
      </view>

      <view class="recommendations">
        <view class="categories" role="tablist" aria-label="商品分类">
          <HomeButton
            v-for="category in categories"
            :key="category.label"
            class="category"
            role="tab"
            :aria-pressed="selectedCategory === category.label"
            :class="{ selected: selectedCategory === category.label }"
            @click="selectCategory(category)"
          >
            <text class="category-label">{{ category.label }}</text>
            <!-- Absolute underline: does not affect text baseline alignment -->
            <view
              v-if="selectedCategory === category.label"
              class="category-underline"
              aria-hidden="true"
            />
          </HomeButton>
        </view>

        <view v-if="catalogLoading" class="catalog-state" role="status">正在连接正式商品目录…</view>
        <view v-else-if="visibleProducts.length" class="cards">
          <view v-for="product in visibleProducts" :key="product.id" class="product">
            <HomeButton class="product-detail" @click="openProduct(product)">
              <view class="product-photo-wrap">
                <image
                  v-if="product.cover_url"
                  class="product-photo"
                  :src="product.cover_url"
                  mode="aspectFill"
                  lazy-load
                  aria-hidden="true"
                />
                <view v-else class="product-photo-fallback" aria-hidden="true">
                  <HomeIcon name="bag" />
                </view>
                <!-- Fixture photos already include badges; only overlay for live API products -->
                <view v-if="!product.preview && product.badges?.length" class="product-badges">
                  <text v-for="badge in product.badges" :key="badge" class="product-badge">{{ badge }}</text>
                </view>
              </view>
              <view class="product-body">
                <text class="product-name">{{ product.name }}</text>
                <text class="product-description">{{ product.summary }}</text>
                <text class="price">{{ product.display_price }}</text>
              </view>
            </HomeButton>
            <HomeButton class="product-cart" :aria-label="'加入购物车：' + product.name" @click="addCart(product)">
              <view class="product-cart-glyph"><HomeIcon name="cart" /></view>
            </HomeButton>
          </view>
        </view>
        <view v-else-if="products.length" class="catalog-state" role="status">
          <text>当前分类暂无商品</text>
          <text class="secondary">可切换其他分类继续浏览</text>
        </view>
        <view v-else-if="catalogError && !usingDesignPreview" class="catalog-state" role="status">
          <text>暂未获取到正式商品信息</text>
          <text class="secondary">{{ catalogError }}</text>
          <HomeButton class="retry" @click="loadProducts">重试</HomeButton>
        </view>

        <view v-if="usingDesignPreview" class="preview-note" role="note">
          当前展示为设计稿视觉预览样例，非正式商品目录数据。
        </view>
      </view>
    </view>
    </view>
  </AppPageLayout>
</template>

<script setup>
import {showConsumerToast} from "../../utils/consumer-toast.js";

import HomeButton from '../../components/HomeButton.vue'
import { computed, ref } from 'vue'
import { onShow } from '@dcloudio/uni-app'
import HomeIcon from '../../components/HomeIcon.vue'
import AppPageLayout from '../../components/AppPageLayout.vue'
import { consumerApi } from '../../api/consumer.js'
import { PRODUCT_UI_FIXTURES } from '../../api/product-fixtures.js'
import { assetUrl, catalogMediaUrl } from '../../utils/assets.js'
import { catalogDisplayPrice } from '../../utils/cart-snapshot-map.js'
import { hasRealConsumerApi } from '../../utils/consumer-api-mode.js'
import { goConsumerLogin, isConsumerUnauthenticated, needsConsumerLogin } from '../../utils/consumer-login.js'
import { openTabPage } from '../../utils/tab.js'
import { runCatalogAddToCart } from '../../utils/add-to-cart.js'

const headerActions = [
  { label: '消息', icon: 'message-white' },
  { label: '扫码', icon: 'scan-white' },
]

const fallbackBanners = [
  { id: 'fallback-1', title: '价值消费 让生活更有价值', src: assetUrl('static/home/hero.webp') },
  { id: 'fallback-2', title: '发现生活好物', src: assetUrl('static/home/carousel-gift.webp') },
  { id: 'fallback-3', title: '探索本地生活', src: assetUrl('static/home/carousel-food.webp') },
]
const banners = ref(fallbackBanners.map((item) => ({ ...item })))

const features = [
  { label: '贡献值', art: 'static/home/coin.webp' },
  { label: '券包', art: 'static/home/ticket-customer-v3.webp' },
  { label: '本地生活', art: 'static/home/location-customer-v3.webp' },
  { label: '激励视频', art: 'static/home/video-customer-v3.webp' },
  { label: '签到', art: 'static/home/checkin-customer-v3.webp' },
]

const localItems = [
  { label: '附近美食', art: 'static/home/local_food-full.png' },
  { label: '酒店住宿', art: 'static/home/local_hotel-full.png' },
  { label: '休闲娱乐', art: 'static/home/local_leisure-full.png' },
]

const HOME_TABS = [
  { label: '品质好物', aliases: [] },
  { label: '生活用品', aliases: ['日用百货', '本地生活'] },
  { label: '食品生鲜', aliases: [] },
  { label: '数码家电', aliases: ['手机数码', '家用电器', '电脑办公'] },
]
const FIXTURE_CATEGORIES = ['精选好物', '热门推荐', '日用百货', '食品饮品', '家居生活']
  .map((label) => ({ label, id: '' }))

// 目录未开放时的视觉兜底：复用已有详情 fixture id，点击可进详情（非正式可售）。
const designPreviewProducts = PRODUCT_UI_FIXTURES.slice(0, 6).map((item, index) => ({
  ...item,
  cover_url: assetUrl(String(item.cover_url || '').replace(/^\//, '')),
  category_name: index < 2 ? '精选好物' : item.category_name,
  preview: true,
}))

const keyword = ref('')
const slide = ref(0)
const categories = ref(
  (hasRealConsumerApi() ? HOME_TABS : FIXTURE_CATEGORIES).map((item) => ({ ...item })),
)
const selectedCategory = ref(categories.value[0].label)
const selectedCategoryId = ref('')
const catalogLoading = ref(false)
const catalogError = ref('')
const products = ref([])
const usingDesignPreview = ref(false)

const visibleProducts = computed(() => {
  const list = products.value
  if (hasRealConsumerApi()) return list
  if (selectedCategory.value === categories.value[0].label) return list
  return list.filter((product) => product.category_name === selectedCategory.value)
})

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

function resolveHomeTabId(tab, rows) {
  const names = [tab.label, ...(tab.aliases || [])]
  for (const name of names) {
    const id = findCategoryIdByName(rows, name)
    if (id) return id
  }
  return ''
}

async function loadCategories() {
  if (!hasRealConsumerApi()) {
    categories.value = FIXTURE_CATEGORIES.map((item) => ({ ...item }))
    return
  }
  try {
    const rows = categoryRows(await consumerApi.categories.list())
    categories.value = HOME_TABS.map((tab, index) => ({
      label: tab.label,
      aliases: tab.aliases,
      id: index === 0 ? '' : resolveHomeTabId(tab, rows),
    }))
    const current = categories.value.find((item) => item.label === selectedCategory.value)
    selectedCategoryId.value = current?.id || ''
  } catch {
    categories.value = HOME_TABS.map((tab, index) => ({
      label: tab.label,
      aliases: tab.aliases,
      id: '',
    }))
  }
}

async function selectCategory(category) {
  selectedCategory.value = category.label
  selectedCategoryId.value = category.id || ''
  if (hasRealConsumerApi() && category.label !== categories.value[0].label && !selectedCategoryId.value) {
    await loadCategories()
    const current = categories.value.find((item) => item.label === category.label)
    selectedCategoryId.value = current?.id || ''
  }
  if (hasRealConsumerApi()) await loadProducts()
}

function normalizeProduct(item) {
  if (!item || typeof item.name !== 'string') return null
  const id = item.id == null ? '' : String(item.id).trim()
  if (!id) return null
  return { ...item, id, cover_url: catalogMediaUrl(item.cover_url), display_price: catalogDisplayPrice(item) }
}

function isCatalogUnavailable(error) {
  return error?.status === 404
    || error?.code === 'HTTP_404'
    || error?.code === 'CATALOG_UNAVAILABLE'
    || error?.code === 'NOT_FOUND'
}

async function loadProducts() {
  catalogLoading.value = true
  catalogError.value = ''
  const realApi = hasRealConsumerApi()
  if (!realApi) {
    products.value = designPreviewProducts
    usingDesignPreview.value = true
  } else {
    products.value = []
    usingDesignPreview.value = false
  }
  try {
    const params = { page: 1, page_size: realApi ? 12 : 6 }
    if (realApi && selectedCategoryId.value) params.category_id = selectedCategoryId.value
    const result = await consumerApi.products.list(params)
    if (!Array.isArray(result?.items)) {
      if (realApi) catalogError.value = '商品目录返回格式尚未确认。'
      return
    }
    const items = result.items.map(normalizeProduct).filter(Boolean)
    if (!items.length) {
      if (realApi) {
        products.value = []
        usingDesignPreview.value = false
      }
      return
    }
    const isPreview = result.source === 'ui_fixture'
      || result.preview === true
      || items.some((item) => item.preview === true)
    products.value = items
    usingDesignPreview.value = realApi ? false : isPreview
    catalogError.value = ''
  } catch (error) {
    catalogError.value = isCatalogUnavailable(error)
      ? '正式商品目录接口尚未开放，等待 A 线确认公开规则。'
      : error?.message || '商品目录服务暂不可用。'
    if (!realApi) {
      products.value = designPreviewProducts
      usingDesignPreview.value = true
    } else {
      products.value = []
      usingDesignPreview.value = false
    }
  } finally {
    catalogLoading.value = false
  }
}

async function addCart(product) {
  await runCatalogAddToCart(product, {
    toast: (title) => showConsumerToast({ title, icon: 'none' }),
    goLogin: () => uni.navigateTo({ url: '/pages/account/index' }),
    goDetail: (id) => openProduct({ id }),
  })
}

function openProduct(product) {
  const id = product?.id == null ? '' : String(product.id).trim()
  if (!id) {
    catalogError.value = '商品详情接口尚未提供可用商品编号。'
    return
  }
  // 预览样例也可进入详情页查看（详情页会标明 UI 预览）；不再拦截为 toast。
  uni.navigateTo({ url: '/pages/detail/index?id=' + encodeURIComponent(id) })
}

async function loadBanners() {
  if (!hasRealConsumerApi()) {
    banners.value = fallbackBanners.map((item) => ({ ...item }))
    slide.value = 0
    return
  }
  try {
    const result = await consumerApi.homeBanners.list()
    const items = Array.isArray(result?.items) ? result.items : []
    const next = items.map((item) => {
      const id = item?.id == null ? '' : String(item.id).trim()
      const title = typeof item?.title === 'string' ? item.title.trim() : ''
      const src = catalogMediaUrl(item?.image_url)
      if (!id || !title || !src) return null
      return { id, title, src }
    }).filter(Boolean)
    banners.value = next.length ? next : fallbackBanners.map((item) => ({ ...item }))
    if (slide.value >= banners.value.length) slide.value = 0
  } catch {
    banners.value = fallbackBanners.map((item) => ({ ...item }))
    slide.value = 0
  }
}

onShow(async () => {
  await loadBanners()
  await loadCategories()
  await loadProducts()
})

async function openCheckin() {
  if (hasRealConsumerApi() && needsConsumerLogin()) {
    goConsumerLogin()
    return
  }
  if (hasRealConsumerApi()) {
    try {
      const data = await consumerApi.tasks.list({ page: 1, page_size: 50 })
      const items = Array.isArray(data?.items) ? data.items : []
      const checkin = items.find((row) => String(row?.kind || '') === 'checkin' && row?.id != null)
      if (checkin) {
        uni.navigateTo({
          url: '/pages/task-detail/index?id=' + encodeURIComponent(String(checkin.id)),
          fail: () => showConsumerToast({ title: '暂时无法打开页面', icon: 'none' }),
        })
        return
      }
    } catch (err) {
      if (isConsumerUnauthenticated(err)) {
        goConsumerLogin()
        return
      }
    }
  }
  openTabPage('/pages/tasks/index')
}

function openLocalLifeCard(item) {
  const categoryByLabel = {
    附近美食: 'food',
    休闲娱乐: 'entertainment',
  }
  const category = categoryByLabel[item?.label]
  const url = category
    ? `/pages/local-life/index?category=${encodeURIComponent(category)}`
    : '/pages/local-life/index'
  uni.navigateTo({
    url,
    fail: () => showConsumerToast({ title: '暂时无法打开页面', icon: 'none' }),
  })
}

function activateFeature(feature) {
  const tabRoutes = {
    商品商城: '/pages/mall/index',
    短视频: '/pages/video/index',
    任务中心: '/pages/tasks/index',
  }
  if (tabRoutes[feature.label]) {
    openTabPage(tabRoutes[feature.label])
    return
  }
  if (feature.label === '签到') {
    void openCheckin()
    return
  }
  const routes = {
    消费值: '/pages/contribution/index',
    贡献值: '/pages/contribution/index',
    券包: '/pages/coupons/index',
    本地生活: '/pages/local-life/index',
    激励视频: '/pages/reward-video/index',
    礼包专区: '/pages/gifts/index',
    大牌点餐: '/pages/food/index',
    商家入驻: '/pages/merchant-join/index',
    扫码支付: '/pages/scan-pay/index',
    客服中心: '/pages/support/index',
  }
  if (routes[feature.label]) {
    uni.navigateTo({
      url: routes[feature.label],
      fail: () => showConsumerToast({ title: '暂时无法打开页面', icon: 'none' }),
    })
    return
  }
  openFeature(feature.label)
}

function openFeature(title, options = {}) {
  if (title === '消息') {
    uni.navigateTo({
      url: '/pages/messages/index',
      fail: () => showConsumerToast({ title: '暂时无法打开消息中心', icon: 'none' }),
    })
    return
  }
  if (title === '扫码' || title === '扫码支付') {
    uni.navigateTo({
      url: '/pages/scan-pay/index',
      fail: () => showConsumerToast({ title: '暂时无法打开扫码支付', icon: 'none' }),
    })
    return
  }
  const known = {
    大牌点餐: '/pages/food/index',
    商家入驻: '/pages/merchant-join/index',
    客服中心: '/pages/support/index',
  }
  if (known[title]) {
    uni.navigateTo({
      url: known[title],
      fail: () => showConsumerToast({ title: '暂时无法打开页面', icon: 'none' }),
    })
    return
  }
  const params = [['kind', 'unavailable'], ['feature', title], ['title', title], ...Object.entries(options)]
    .map(([key, value]) => key + '=' + encodeURIComponent(value))
    .join('&')
  uni.navigateTo({
    url: '/pages/unavailable/index?' + params,
    fail: () => showConsumerToast({ title: '暂时无法打开页面', icon: 'none' }),
  })
}

function search() {
  const query = keyword.value.trim()
  if (!query) {
    showConsumerToast({ title: '请输入搜索关键词', icon: 'none' })
    return
  }
  uni.navigateTo({ url: '/pages/search/index?q=' + encodeURIComponent(query) })
}

</script>

<style scoped src="./home.css"></style>
