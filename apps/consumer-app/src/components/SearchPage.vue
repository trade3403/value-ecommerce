<template>
  <view class="search-page-root">
  <AppPageLayout class="search-page" :show-tab-bar="false" @reach-bottom="loadMore">
    <template #nav>
      <AppNavBar manual-back @back="back">
        <template #center>
          <view class="search-input">
            <view class="search-input-icon"><HomeIcon name="search" inherit-size /></view>
            <input
              v-model="query"
              aria-label="搜索商品、品牌、店铺"
              placeholder="搜索商品、品牌、店铺"
              confirm-type="search"
              :maxlength="80"
              @confirm="submitSearch"
            />
          </view>
        </template>
        <template #right>
          <HomeButton class="search-submit" @click="submitSearch">搜索</HomeButton>
        </template>
      </AppNavBar>
    </template>

    <template #sticky>
    <view class="search-sort" role="tablist" aria-label="排序与筛选">
      <HomeButton
        class="search-sort-item"
        :class="{ 'is-active': sortKey === 'comprehensive' }"
        aria-label="综合"
        @click="setSort('comprehensive')"
      >
        综合
      </HomeButton>
      <HomeButton
        class="search-sort-item"
        :class="{ 'is-active': sortKey === 'sales' }"
        aria-label="销量"
        @click="setSort('sales')"
      >
        销量
      </HomeButton>
      <HomeButton
        class="search-sort-item"
        :class="{ 'is-active': sortKey === 'price' }"
        :aria-label="priceSortLabel"
        @click="setSort('price')"
      >
        <text>价格</text>
        <view class="search-sort-icon"><HomeIcon name="price-sort" inherit-size /></view>
      </HomeButton>
      <HomeButton
        class="search-sort-item"
        :class="{ 'is-active': filterActive }"
        aria-label="筛选"
        :aria-expanded="filterOpen ? 'true' : 'false'"
        @click="openFilter"
      >
        <text>筛选</text>
        <view class="search-sort-icon is-filter"><HomeIcon name="filter" inherit-size /></view>
      </HomeButton>
    </view>
    </template>

    <view class="search-list-inner">
        <AppListState
          v-if="loading && !products.length"
          kind="loading"
          title="正在搜索商品…"
        />
        <AppListState
          v-else-if="error && !products.length"
          kind="error"
          :title="error"
          action-label="重试"
          @action="reload"
        />
        <AppListState
          v-else-if="!products.length"
          kind="empty"
          :title="emptyText"
        />
        <template v-else>
          <HomeButton
            v-for="item in products"
            :key="item.id"
            class="search-row"
            :aria-label="item.name"
            @click="openDetail(item)"
          >
            <view class="search-cover">
              <image
                v-if="item.cover_url"
                :src="resolveCover(item.cover_url)"
                mode="aspectFill"
              />
              <view v-else class="search-cover-fallback"><HomeIcon name="bag" /></view>
            </view>
            <view class="search-info">
              <text class="search-title">{{ item.name }}</text>
              <text v-if="item.summary" class="search-desc">{{ item.summary }}</text>
              <view class="search-footer">
                <text class="search-price">{{ displayPrice(item) }}</text>
                <HomeButton
                  class="search-cart"
                  aria-label="加入购物车"
                  @click.stop="addCart(item)"
                >
                  <view class="search-cart-icon"><HomeIcon name="cart-white" inherit-size /></view>
                </HomeButton>
              </view>
            </view>
          </HomeButton>
          <AppListState v-if="loadingMore" kind="more" title="正在加载更多…" />
          <AppListState v-else-if="!hasMore" kind="end" title="没有更多商品" />
          <AppListState v-else kind="more" title="上拉加载更多" />
        </template>
    </view>
  </AppPageLayout>

    <view v-if="filterOpen" class="search-filter-mask" role="presentation" @click="closeFilter">
      <view class="search-filter-sheet" role="dialog" aria-modal="true" aria-label="筛选商品" @click.stop>
        <view class="search-filter-head">
          <text class="search-filter-title">筛选</text>
          <HomeButton class="search-filter-close" aria-label="关闭筛选" @click="closeFilter">关闭</HomeButton>
        </view>
        <scroll-view scroll-y class="search-filter-body">
          <text class="search-filter-label">分类</text>
          <view class="search-filter-chips">
            <HomeButton
              class="search-filter-chip"
              :class="{ 'is-on': draftCategoryId === '' }"
              aria-label="全部分类"
              :aria-pressed="draftCategoryId === '' ? 'true' : 'false'"
              @click="draftCategoryId = ''"
            >全部分类</HomeButton>
            <HomeButton
              v-for="cat in filterCategories"
              :key="cat.id"
              class="search-filter-chip"
              :class="{ 'is-on': draftCategoryId === cat.id }"
              :aria-label="cat.label"
              :aria-pressed="draftCategoryId === cat.id ? 'true' : 'false'"
              @click="draftCategoryId = cat.id"
            >{{ cat.label }}</HomeButton>
          </view>
          <text class="search-filter-label">价格区间</text>
          <view class="search-filter-price">
            <input
              class="search-filter-input"
              type="digit"
              :value="draftMinPrice"
              maxlength="12"
              aria-label="最低价"
              placeholder="最低价"
              @input="draftMinPrice = $event.detail.value"
            />
            <text class="search-filter-dash">-</text>
            <input
              class="search-filter-input"
              type="digit"
              :value="draftMaxPrice"
              maxlength="12"
              aria-label="最高价"
              placeholder="最高价"
              @input="draftMaxPrice = $event.detail.value"
            />
          </view>
          <text class="search-filter-label">配送</text>
          <view class="search-filter-chips">
            <HomeButton
              class="search-filter-chip"
              :class="{ 'is-on': draftFreeShipping === '' }"
              aria-label="不限包邮"
              @click="draftFreeShipping = ''"
            >不限</HomeButton>
            <HomeButton
              class="search-filter-chip"
              :class="{ 'is-on': draftFreeShipping === '1' }"
              aria-label="只看包邮"
              @click="draftFreeShipping = '1'"
            >包邮</HomeButton>
            <HomeButton
              class="search-filter-chip"
              :class="{ 'is-on': draftShippingMode === 'express' }"
              aria-label="快递配送"
              @click="draftShippingMode = draftShippingMode === 'express' ? '' : 'express'"
            >快递配送</HomeButton>
            <HomeButton
              class="search-filter-chip"
              :class="{ 'is-on': draftShippingMode === 'pickup' }"
              aria-label="到店自提"
              @click="draftShippingMode = draftShippingMode === 'pickup' ? '' : 'pickup'"
            >到店自提</HomeButton>
          </view>
        </scroll-view>
        <view class="search-filter-actions">
          <HomeButton class="search-filter-reset" aria-label="重置筛选" @click="resetDraftFilter">重置</HomeButton>
          <HomeButton class="search-filter-apply" aria-label="确定筛选" @click="applyFilter">确定</HomeButton>
        </view>
      </view>
    </view>
  </view>
</template>

<script setup>
import {showConsumerToast} from "../utils/consumer-toast.js";

import { computed, ref } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import AppListState from './AppListState.vue'
import AppNavBar from './AppNavBar.vue'
import AppPageLayout from './AppPageLayout.vue'
import HomeButton from './HomeButton.vue'
import HomeIcon from './HomeIcon.vue'
import { consumerApi } from '../api/consumer.js'
import { assetUrl, catalogMediaUrl } from '../utils/assets.js'
import { catalogDisplayPrice } from '../utils/cart-snapshot-map.js'
import { hasRealConsumerApi } from '../utils/consumer-api-mode.js'
import { runCatalogAddToCart } from '../utils/add-to-cart.js'


const PAGE_SIZE = 10
const query = ref('')
const categoryId = ref('')
const sortKey = ref('comprehensive')
const priceOrder = ref('asc')
const minPrice = ref('')
const maxPrice = ref('')
const freeShipping = ref('')
const shippingMode = ref('')
const products = ref([])
const page = ref(1)
const total = ref(0)
const serverHasMore = ref(null)
const loading = ref(false)
const loadingMore = ref(false)
const error = ref('')
const filterOpen = ref(false)
const filterCategories = ref([])
const draftCategoryId = ref('')
const draftMinPrice = ref('')
const draftMaxPrice = ref('')
const draftFreeShipping = ref('')
const draftShippingMode = ref('')
let requestSeq = 0

const hasMore = computed(() => (
  typeof serverHasMore.value === 'boolean'
    ? serverHasMore.value
    : products.value.length < total.value
))
const filterActive = computed(() => Boolean(
  categoryId.value || minPrice.value || maxPrice.value || freeShipping.value || shippingMode.value
))
const emptyText = computed(() => {
  if (filterActive.value) return '没有符合筛选条件的商品。'
  if (query.value.trim()) return `没有找到与“${query.value.trim()}”相关的商品。`
  if (categoryId.value) return '这个分类暂无商品。'
  return '请输入关键词搜索商品。'
})
const priceSortLabel = computed(() => (
  sortKey.value === 'price'
    ? (priceOrder.value === 'asc' ? '价格从低到高' : '价格从高到低')
    : '价格'
))

function displayPrice(item) {
  return catalogDisplayPrice(item)
}

function resolveCover(url) {
  return catalogMediaUrl(url)
}

function normalizeProduct(item) {
  if (!item || typeof item.name !== 'string') return null
  const id = item.id == null ? '' : String(item.id).trim()
  return id ? { ...item, id, display_price: catalogDisplayPrice(item) } : null
}

function moneyText(value) {
  const raw = String(value || '').trim()
  return /^(?:0|[1-9]\d{0,11})(?:\.\d{1,2})?$/.test(raw) ? raw : ''
}

function buildParams(nextPage) {
  const params = {
    page: nextPage,
    page_size: PAGE_SIZE,
  }
  const keyword = query.value.trim()
  if (keyword) params.keyword = keyword
  if (categoryId.value && /^\d+$/.test(categoryId.value)) params.category_id = categoryId.value
  if (sortKey.value === 'sales') params.sort = 'sales'
  if (sortKey.value === 'price') {
    params.sort = 'price'
    params.order = priceOrder.value
  }
  if (sortKey.value === 'comprehensive') params.sort = 'comprehensive'
  const min = moneyText(minPrice.value)
  const max = moneyText(maxPrice.value)
  if (min) params.min_price = min
  if (max) params.max_price = max
  if (freeShipping.value === '1' || freeShipping.value === '0') params.free_shipping = freeShipping.value
  if (shippingMode.value === 'express' || shippingMode.value === 'pickup') params.shipping_mode = shippingMode.value
  if (hasRealConsumerApi()) return params
  // fixture/数值 ID 待正式目录按 ID 过滤；当前仅类目名称可走 category 参数。
  if (categoryId.value && !/^fixture-/i.test(categoryId.value) && !/^\d+$/.test(categoryId.value)) {
    params.category = categoryId.value
  }
  return params
}

async function fetchPage(nextPage, { append = false } = {}) {
  const seq = ++requestSeq
  if (append) loadingMore.value = true
  else loading.value = true
  error.value = ''
  try {
    const params = buildParams(nextPage)
    const result = hasRealConsumerApi() && params.keyword
      ? await consumerApi.search(params)
      : await consumerApi.products.list(params)
    if (seq !== requestSeq) return
    if (!Array.isArray(result?.items)) throw new Error('搜索响应格式待确认。')
    const mapped = result.items.map(normalizeProduct).filter(Boolean)
    products.value = append ? products.value.concat(mapped) : mapped
    page.value = nextPage
    // 目录响应有 total、无 has_more；用 total 判断是否还有下一页，不另造 has_more。
    if (typeof result.has_more === 'boolean') {
      serverHasMore.value = result.has_more
    } else {
      serverHasMore.value = null
    }
    const reportedTotal = Number(result.total)
    total.value = Number.isFinite(reportedTotal) ? reportedTotal : mapped.length
  } catch (err) {
    if (seq !== requestSeq) return
    if (!append) {
      products.value = []
      serverHasMore.value = null
    }
    error.value = err?.status === 404
      ? '正式商品目录接口尚未开放，等待 A 线确认公开规则。'
      : (err?.message || '搜索服务暂不可用。')
  } finally {
    if (seq === requestSeq) {
      loading.value = false
      loadingMore.value = false
    }
  }
}

function reload() {
  return fetchPage(1, { append: false })
}

function submitSearch() {
  return reload()
}

function setSort(key) {
  if (key === 'price') {
    if (sortKey.value === 'price') {
      priceOrder.value = priceOrder.value === 'asc' ? 'desc' : 'asc'
    } else {
      sortKey.value = 'price'
      priceOrder.value = 'asc'
    }
    return reload()
  }
  if (sortKey.value === key) return
  sortKey.value = key
  return reload()
}

function openFilter() {
  draftCategoryId.value = categoryId.value
  draftMinPrice.value = minPrice.value
  draftMaxPrice.value = maxPrice.value
  draftFreeShipping.value = freeShipping.value
  draftShippingMode.value = shippingMode.value
  filterOpen.value = true
  if (!filterCategories.value.length) loadFilterCategories()
}

function closeFilter() {
  filterOpen.value = false
}

function resetDraftFilter() {
  draftCategoryId.value = ''
  draftMinPrice.value = ''
  draftMaxPrice.value = ''
  draftFreeShipping.value = ''
  draftShippingMode.value = ''
}

function applyFilter() {
  const min = moneyText(draftMinPrice.value)
  const max = moneyText(draftMaxPrice.value)
  if ((draftMinPrice.value && !min) || (draftMaxPrice.value && !max)) {
    toast('请输入正确的价格')
    return
  }
  if (min && max && Number(min) > Number(max)) {
    toast('最低价不能高于最高价')
    return
  }
  categoryId.value = draftCategoryId.value
  minPrice.value = min
  maxPrice.value = max
  freeShipping.value = draftFreeShipping.value
  shippingMode.value = draftShippingMode.value
  filterOpen.value = false
  return reload()
}

async function loadFilterCategories() {
  try {
    const result = await consumerApi.categories.list()
    const rows = Array.isArray(result?.items) ? result.items : (Array.isArray(result) ? result : [])
    filterCategories.value = rows.map((row) => ({
      id: row?.id == null ? '' : String(row.id),
      label: String(row?.name || '').trim(),
    })).filter((row) => row.id && row.label)
  } catch {
    filterCategories.value = []
  }
}

function openDetail(item) {
  const id = item?.id == null ? '' : String(item.id).trim()
  if (!id) return
  uni.navigateTo({ url: `/pages/detail/index?id=${encodeURIComponent(id)}` })
}

async function addCart(item) {
  await runCatalogAddToCart(item, {
    toast,
    goLogin: () => uni.navigateTo({ url: '/pages/account/index' }),
    goDetail: (id) => openDetail({ id }),
  })
}

function loadMore() {
  if (loading.value || loadingMore.value || !hasMore.value) return
  return fetchPage(page.value + 1, { append: true })
}

function back() {
  uni.navigateBack({ fail: () => uni.reLaunch({ url: '/pages/home/index' }) })
}

function toast(title) {
  showConsumerToast({ title, icon: 'none' })
}

onLoad((q) => {
  if (q?.q != null) query.value = String(q.q)
  if (q?.keyword != null && !query.value) query.value = String(q.keyword)
  if (q?.category_id != null) categoryId.value = String(q.category_id)
  if (q?.category != null && !categoryId.value) categoryId.value = String(q.category)
  loadFilterCategories()
  reload()
})
</script>

<style scoped src="./search-page.css"></style>
