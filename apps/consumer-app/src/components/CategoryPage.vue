<template>
  <AppPageLayout class="category-page" :show-tab-bar="false">
    <template #nav>
      <AppNavBar title="商品分类" manual-back @back="back">
        <template #right>
          <HomeButton class="category-nav-btn" aria-label="搜索" @click="goSearch">
            <view class="category-nav-icon is-search"><HomeIcon name="search-white" inherit-size /></view>
          </HomeButton>
        </template>
      </AppNavBar>
    </template>

    <view class="category-stage">
    <AppListState
      v-if="loading"
      kind="loading"
      title="正在读取商品分类…"
    />
    <AppListState
      v-else-if="error || !parents.length"
      kind="error"
      :title="error || '分类目录暂不可用。'"
      action-label="重试"
      @action="loadCategories"
    />

    <view v-else class="category-body">
      <scroll-view scroll-y class="category-sidebar" :show-scrollbar="false">
        <HomeButton
          v-for="item in parents"
          :key="item.id"
          class="category-side-item"
          :class="{ 'is-active': item.id === activeId }"
          :aria-pressed="item.id === activeId"
          @click="selectParent(item)"
        >
          <text class="category-side-label">{{ item.name }}</text>
        </HomeButton>
      </scroll-view>

      <scroll-view
        scroll-y
        class="category-main"
        :scroll-top="mainScrollTop"
        :show-scrollbar="false"
      >
        <view class="category-panel">
          <AppListState
            v-if="childrenLoading"
            kind="loading"
            title="正在加载子分类…"
          />
          <view v-else-if="!children.length && activeParent" class="category-grid">
            <HomeButton
              class="category-tile"
              :aria-label="activeParent.name"
              @click="openChild(activeParent)"
            >
              <view class="category-image-wrap">
                <image
                  v-if="showCover(activeParent)"
                  class="category-image"
                  :src="resolveCover(activeParent.cover_url)"
                  mode="aspectFit"
                  @error="markCoverFailed(activeParent.id)"
                />
                <HomeIcon v-else class="category-image-fallback" name="bag" />
              </view>
              <text class="category-name">{{ activeParent.name }}</text>
            </HomeButton>
          </view>
          <view v-else>
            <view
              v-for="child in children"
              :key="child.id"
              class="category-group"
            >
              <text v-if="child.children.length" class="category-group-title">{{ child.name }}</text>
              <view class="category-grid">
                <HomeButton
                  v-for="tile in tilesOf(child)"
                  :key="tile.id"
                  class="category-tile"
                  :aria-label="tile.name"
                  @click="openChild(tile)"
                >
                  <view class="category-image-wrap">
                    <image
                      v-if="showCover(tile)"
                      class="category-image"
                      :src="resolveCover(tile.cover_url)"
                      mode="aspectFit"
                      @error="markCoverFailed(tile.id)"
                    />
                    <HomeIcon v-else class="category-image-fallback" name="bag" />
                  </view>
                  <text class="category-name">{{ tile.name }}</text>
                </HomeButton>
              </view>
            </view>
          </view>
        </view>
      </scroll-view>
    </view>
    </view>
  </AppPageLayout>
</template>

<script setup>
import {showConsumerToast} from "../utils/consumer-toast.js";

import { computed, nextTick, ref } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import AppListState from './AppListState.vue'
import AppNavBar from './AppNavBar.vue'
import AppPageLayout from './AppPageLayout.vue'
import HomeButton from './HomeButton.vue'
import HomeIcon from './HomeIcon.vue'
import { consumerApi } from '../api/consumer.js'
import { catalogMediaUrl } from '../utils/assets.js'

const loading = ref(false)
const childrenLoading = ref(false)
const error = ref('')
const parents = ref([])
const activeId = ref('')
const preview = ref(false)
const mainScrollTop = ref(0)
const failedCovers = ref({})

const activeParent = computed(() => parents.value.find((item) => item.id === activeId.value) || null)
const children = computed(() => {
  const list = activeParent.value?.children
  return Array.isArray(list) ? list : []
})

function normalizeNode(item) {
  if (!item || typeof item !== 'object') return null
  const id = item.id == null ? '' : String(item.id).trim()
  const name = typeof item.name === 'string' ? item.name.trim() : ''
  if (!id || !name) return null
  const kids = Array.isArray(item.children) ? item.children.map(normalizeNode).filter(Boolean) : []
  return {
    id,
    name,
    cover_url: typeof item.cover_url === 'string' ? item.cover_url : '',
    children: kids,
    preview: Boolean(item.preview),
  }
}

function tilesOf(child) {
  return child?.children?.length ? child.children : [child]
}

function resolveCover(url) {
  return catalogMediaUrl(url)
}

function showCover(tile) {
  return Boolean(tile?.cover_url) && !failedCovers.value[tile.id]
}

function markCoverFailed(id) {
  if (!id) return
  failedCovers.value = { ...failedCovers.value, [id]: true }
}

async function loadCategories(preferredId = '') {
  loading.value = true
  error.value = ''
  try {
    const result = await consumerApi.categories.list()
    const items = Array.isArray(result?.items) ? result.items : []
    const normalized = items.map(normalizeNode).filter(Boolean)
    if (!normalized.length) throw new Error('分类响应格式待确认。')
    failedCovers.value = {}
    parents.value = normalized
    preview.value = Boolean(result?.preview || result?.source === 'ui_fixture')
    const preferred = preferredId
      ? normalized.find((item) => item.id === preferredId)
      : null
    activeId.value = preferred?.id || normalized[0].id
    await resetMainScroll()
  } catch (err) {
    parents.value = []
    activeId.value = ''
    error.value = err?.status === 404
      ? '分类接口尚未开放，等待正式目录契约。'
      : (err?.message || '分类服务暂不可用。')
  } finally {
    loading.value = false
  }
}

async function resetMainScroll() {
  mainScrollTop.value = 1
  await nextTick()
  mainScrollTop.value = 0
}

async function selectParent(item) {
  if (!item?.id || item.id === activeId.value) return
  childrenLoading.value = true
  activeId.value = item.id
  await resetMainScroll()
  childrenLoading.value = false
}

function openChild(child) {
  const id = child?.id == null ? '' : String(child.id).trim()
  if (!id) {
    toast('缺少分类编号')
    return
  }
  uni.navigateTo({
    url: `/pages/search/index?category_id=${encodeURIComponent(id)}`,
    fail: () => toast('商品列表入口尚未接通'),
  })
}

function goSearch() {
  uni.navigateTo({
    url: '/pages/search/index',
    fail: () => toast('搜索入口尚未接通'),
  })
}

function back() {
  uni.navigateBack({ fail: () => uni.reLaunch({ url: '/pages/home/index' }) })
}

function toast(title) {
  showConsumerToast({ title, icon: 'none' })
}

onLoad((query) => {
  const preferred = query?.category_id != null ? String(query.category_id) : ''
  loadCategories(preferred)
})
</script>

<style scoped src="./category-page.css"></style>
