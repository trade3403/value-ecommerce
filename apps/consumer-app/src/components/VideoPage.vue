<template>
  <AppPageLayout
    class="video-page"
    show-tab-bar
    tab-current="video"
    v-model:scroll-top="scrollTop"
    @reach-bottom="onReachBottom"
  >
    <template #nav>
      <view class="video-hero">
        <view class="video-brand">
          <view class="video-brand-left">
            <image
              class="video-brand-logo"
              :src="assetUrl('static/home/brand-logo.png')"
              mode="aspectFit"
              aria-hidden="true"
            />
            <view class="video-brand-copy">
              <text class="video-brand-title">价值电商</text>
              <text class="video-brand-sub">消费创造价值·让生活更美好</text>
            </view>
          </view>
          <HomeButton class="video-bell" aria-label="消息" @click="goMessages">
            <view class="video-bell-icon"><HomeIcon name="bell-white" inherit-size /></view>
          </HomeButton>
        </view>
      </view>
    </template>

    <template #sticky>
      <view class="video-channels">
        <scroll-view
          scroll-x
          class="video-channels-inner"
          :show-scrollbar="false"
          :scroll-into-view="'video-channel-' + selected"
          scroll-with-animation
        >
          <HomeButton
            v-for="channel in channels"
            :key="channel.key"
            :id="'video-channel-' + channel.key"
            class="video-channel"
            :aria-pressed="selected === channel.key"
            :class="{ 'is-active': selected === channel.key }"
            @click="selectChannel(channel)"
          >
            <text class="video-channel-label">{{ channel.label }}</text>
            <view v-if="selected === channel.key" class="video-channel-underline" />
          </HomeButton>
        </scroll-view>
      </view>
    </template>

    <view class="video-body">
      <AppListState
        v-if="loading && !videos.length"
        kind="loading"
        title="正在加载视频…"
        description="读取已发布短视频与关联商品"
      />

      <AppListState
        v-else-if="error && !videos.length"
        kind="error"
        :title="errorTitle"
        :description="error"
        action-label="重新加载"
        @action="reloadVideos"
      />

      <AppListState
        v-else-if="!videos.length"
        kind="empty"
        title="暂无已发布视频"
        :description="hasRealConsumerApi()
          ? '当前暂无已发布视频。'
          : `当前频道「${selectedLabel}」暂无视频。`"
      />

      <template v-else>
        <view class="video-list">
          <view v-for="item in videos" :key="item.id" class="video-card">
            <HomeButton class="video-cover" aria-label="播放视频" @click="playVideo(item)">
              <image
                v-if="item.coverUrl"
                class="video-cover-img"
                :src="resolveMedia(item.coverUrl)"
                mode="aspectFill"
              />
              <view v-else class="video-cover-fallback"><HomeIcon name="video" /></view>
              <view class="video-cover-shade" aria-hidden="true" />
              <view class="video-play" aria-hidden="true"><view class="video-play-triangle" /></view>
              <text v-if="item.durationLabel" class="video-duration">{{ item.durationLabel }}</text>
            </HomeButton>

            <view class="video-meta">
              <text class="video-meta-title">{{ item.title }}</text>
              <text class="video-meta-source">{{ item.source }}</text>
            </view>

            <view v-if="item.productId" class="video-product">
              <view class="video-product-thumb" aria-hidden="true">
                <image
                  v-if="item.productThumb"
                  :src="resolveMedia(item.productThumb)"
                  mode="aspectFill"
                />
                <view v-else class="video-product-thumb-fallback">
                  <HomeIcon name="bag" />
                </view>
              </view>
              <view class="video-product-copy">
                <text class="video-product-label">关联商品</text>
                <text class="video-product-name">{{ item.productName || '商品信息待接口提供' }}</text>
              </view>
              <HomeButton
                class="video-product-btn"
                :class="{ 'is-disabled': !item.productId }"
                @click="openProduct(item)"
              >
                查看商品
              </HomeButton>
            </view>
          </view>
        </view>

        <AppListState
          v-if="loadingMore"
          kind="more"
          title="正在加载更多…"
        />
        <HomeButton
          v-else-if="hasMore"
          class="video-load-more"
          @click="onReachBottom"
        >
          加载更多
        </HomeButton>
        <AppListState
          v-else
          kind="end"
          title="— 没有更多视频 —"
        />
      </template>

      <text v-if="previewNote" class="video-note">{{ previewNote }}</text>
    </view>
  </AppPageLayout>
</template>

<script setup>
import {showConsumerToast} from "../utils/consumer-toast.js";

import { computed, ref } from 'vue'
import { onHide, onShow } from '@dcloudio/uni-app'
import AppPageLayout from './AppPageLayout.vue'
import AppListState from './AppListState.vue'
import HomeButton from './HomeButton.vue'
import HomeIcon from './HomeIcon.vue'
import { consumerApi } from '../api/consumer.js'
import { reportVideoEvent } from '../utils/video-engagement.js'
import { assetUrl, catalogMediaUrl } from '../utils/assets.js'
import { hasRealConsumerApi } from '../utils/consumer-api-mode.js'
import { usePagedList } from '../composables/usePagedList.js'

// VE_DYNAMIC_VIDEO_CHANNELS
const channels = ref([
  { key: 'recommend', label: '推荐' },
])

const selected = ref('recommend')
const previewNote = ref('')
const restoredOnce = ref(false)

const {
  items: videos,
  hasMore,
  loading,
  loadingMore,
  error: fetchError,
  scrollTop,
  reload,
  loadMore,
  resetAndReload,
} = usePagedList({ pageSize: 20, keyOf: (item) => item?.id })

const selectedLabel = computed(() => {
  return channels.value.find((item) => item.key === selected.value)?.label || '推荐'
})

const error = computed(() => {
  const err = fetchError.value
  if (!err) return ''
  return isUnavailable(err)
    ? '正式视频发布接口尚未开放，无法展示真实封面与媒资。'
    : (err?.message || '视频服务暂不可用。')
})

const errorTitle = computed(() => (
  isUnavailable(fetchError.value) ? '视频服务尚未接入' : '视频内容暂不可用'
))

function toast(title) {
  showConsumerToast({ title, icon: 'none' })
}

function resolveMedia(url) {
  if (typeof url === 'string' &&
      /^\/api\/app\/v1\/videos\/[1-9][0-9]{0,19}\/cover$/.test(url)) {
    // #ifdef H5
    return url
    // #endif
  }

  return catalogMediaUrl(url)
}

function formatDuration(value) {
  if (value == null || value === '') return ''
  if (typeof value === 'string' && /^\d{1,2}:\d{2}(:\d{2})?$/.test(value.trim())) {
    return value.trim()
  }
  const seconds = Number(value)
  if (!Number.isFinite(seconds) || seconds < 0) return ''
  const total = Math.floor(seconds)
  const mm = String(Math.floor(total / 60)).padStart(2, '0')
  const ss = String(total % 60).padStart(2, '0')
  return `${mm}:${ss}`
}

function pickProduct(item) {
  const product = item?.product || item?.products?.[0] || item?.related_product || null
  if (!product || typeof product !== 'object') {
    return { id: '', thumb: '', title: '', source: '' }
  }
  const id = product.id == null ? '' : String(product.id).trim()
  const thumb = product.cover_url || product.thumb_url || product.image_url || ''
  const title = typeof product.name === 'string' ? product.name : ''
  const source = typeof product.shop_name === 'string'
    ? product.shop_name
    : (typeof product.merchant_name === 'string' ? product.merchant_name : '')
  return { id, thumb, title, source }
}

function normalizeVideo(item) {
  if (!item || typeof item !== 'object') return null
  const id = item.id == null ? '' : String(item.id).trim()
  if (!id) return null
  const product = pickProduct(item)
  const title = typeof item.title === 'string' && item.title.trim()
    ? item.title.trim()
    : (product.title || '未命名视频')
  const source = typeof item.source === 'string' && item.source.trim()
    ? item.source.trim()
    : (product.source
      ? (product.source.startsWith('来自') ? product.source : `来自${product.source}`)
      : '已发布视频')
  return {
    id,
    versionId: String(item.version_id || ''),
    title,
    source,
    coverUrl: item.cover_url || item.poster_url || item.thumbnail_url || '',
    durationLabel: formatDuration(
      item.duration_ms != null && item.duration_ms !== ''
        ? Number(item.duration_ms) / 1000
        : (item.duration || item.duration_seconds || item.duration_text),
    ),
    playUrl: item.play_url || item.video_url || item.media_url || '',
    productId: product.id || (item.product_id == null ? '' : String(item.product_id).trim()),
    productThumb: product.thumb || item.product_cover_url || '',
    productName: product.title || '',
    channel: item.channel || item.category || item.tag || '',
  }
}

function isUnavailable(err) {
  return err?.status === 404
    || err?.status === 503
    || err?.code === 'HTTP_404'
    || err?.code === 'HTTP_503'
    || err?.code === 'NOT_FOUND'
    || err?.code === 'CAPABILITY_DISABLED'
    || err?.code === 'CATALOG_UNAVAILABLE'
}

async function attachPublishedProducts(item) {
  if (!hasRealConsumerApi() || !item?.id) return item
  try {
    const products = await consumerApi.videos.products(item.id)
    const first = Array.isArray(products?.items) ? products.items[0] : null
    if (first && (first.id || first.public_id)) {
      return {
        ...item,
        product: {
          id: String(first.id || first.public_id),
          name: first.name || first.title || '',
          shop_name: first.shop_name || first.store_name || '',
          cover_url: first.cover_url || first.thumb || '',
        },
      }
    }
  } catch {
    /* 目录门禁关闭时列表仍展示已发布标题 */
  }
  return item
}

async function fetchPage({ page, pageSize }) {
  const params = { page, page_size: pageSize }
  const requestedChannel = selected.value

  if (hasRealConsumerApi()) {
    if (requestedChannel === 'recommend') {
      params.recommended = '1'
    } else {
      params.category_id = requestedChannel
    }
  }

  const result = await consumerApi.videos.list(params)

  if (hasRealConsumerApi()
      && requestedChannel === selected.value) {
    if (!Array.isArray(result?.categories)) {
      throw new Error('视频分类暂不可用，请稍后重试。')
    }

    const seen = new Set()
    const enabled = result.categories
      .filter(item => {
        const id = String(item?.id ?? '')
        if (!/^[1-9][0-9]{0,19}$/.test(id)
            || typeof item?.name !== 'string'
            || !item.name.trim()
            || seen.has(id)) return false
        seen.add(id)
        return true
      })
      .map(item => ({
        key: String(item.id),
        label: item.name.trim()
      }))

    channels.value = [
      { key: 'recommend', label: '推荐' },
      ...enabled
    ]
  }

  const raw = Array.isArray(result?.items)
    ? result.items
    : (Array.isArray(result?.data) ? result.data : (Array.isArray(result) ? result : null))
  if (!raw) throw new Error('视频列表返回格式尚未确认。')
  const hydrated = hasRealConsumerApi()
    ? await Promise.all(raw.map((item) => attachPublishedProducts(item)))
    : raw
  previewNote.value = hasRealConsumerApi()
    ? ''
    : (result?.preview ? (result.note || '') : '')
  return {
    ...result,
    items: hydrated.map(normalizeVideo).filter(Boolean),
    has_more: result?.has_more ?? result?.truncated,
    page: result?.page ?? page,
    page_size: result?.page_size ?? pageSize,
    total: result?.total,
  }
}

function reloadVideos() {
  return reload(fetchPage).catch(() => {}).finally(syncDebug)
}

function selectChannel(channel) {
  if (selected.value === channel.key) return
  if (loading.value || loadingMore.value) return
  selected.value = channel.key
  resetAndReload(fetchPage).catch(() => {}).finally(syncDebug)
}

function onReachBottom() {
  loadMore(fetchPage)
    .catch((err) => {
      toast(err?.message || '加载更多失败')
    })
    .finally(syncDebug)
}

function playVideo(item) {
  if (!item?.id) {
    toast('视频尚未接入')
    return
  }
  // B14-01 视频播放详情；激励视频页（B6-01）仍为待接入占位，不在此冒充奖励
  uni.navigateTo({
    url: `/pages/video-detail/index?id=${encodeURIComponent(item.id)}`,
    fail: () => toast('视频详情暂不可用'),
  })
}

function openProduct(item) {
  const id = item?.productId == null ? '' : String(item.productId).trim()
  if (!id) {
    toast('关联商品尚未接入')
    return
  }
  void reportVideoEvent(
    item.id,
    item.versionId,
    'product_click',
    id
  )

  uni.navigateTo({ url: `/pages/detail/index?id=${encodeURIComponent(id)}` })
}

function goMessages() {
  uni.navigateTo({
    url: '/pages/messages/index',
    fail: () => toast('消息中心尚未接通'),
  })
}

function syncDebug() {
  if (typeof window === 'undefined') return
  window.__videoPageDebug = {
    channel: selected.value,
    count: videos.value.length,
    hasMore: hasMore.value,
    loading: loading.value,
    loadingMore: loadingMore.value,
    scrollTop: scrollTop.value,
  }
  window.__videoLoadMore = () => onReachBottom()
}

onShow(() => {
  // 首次进入或空列表时加载；从子页返回保留筛选、数据与滚动
  if (!restoredOnce.value || !videos.value.length) {
    restoredOnce.value = true
    reloadVideos().finally(syncDebug)
    return
  }
  syncDebug()
})

onHide(syncDebug)
</script>

<style scoped src="./video-page.css"></style>


<style scoped>
/* VE_DYNAMIC_VIDEO_CHANNELS_STYLE */
.video-channels {
  width: 100%;
  min-width: 0;
  overflow: hidden;
  background: #ffffff;
}

.video-channels-inner {
  width: 100%;
  white-space: nowrap;
  overflow-y: hidden;
  scrollbar-width: none;
}

.video-channels-inner::-webkit-scrollbar {
  display: none;
  width: 0;
  height: 0;
}

.video-channels-inner .video-channel {
  position: relative;
  display: inline-flex !important;
  flex: 0 0 auto !important;
  width: auto !important;
  min-width: 104rpx;
  max-width: none;
  height: 84rpx;
  padding: 0 24rpx !important;
  margin: 0 !important;
  box-sizing: border-box;
  align-items: center;
  justify-content: center;
  vertical-align: middle;
  white-space: nowrap;
  background: transparent;
  border-radius: 0;
}

.video-channel-label {
  color: #333333;
  font-size: 28rpx;
  white-space: nowrap;
}

.video-channel.is-active .video-channel-label {
  color: #c91d23;
  font-weight: 600;
}

.video-channel.is-active .video-channel-underline {
  position: absolute;
  left: 50%;
  bottom: 8rpx;
  width: 36rpx;
  height: 5rpx;
  transform: translateX(-50%);
  border-radius: 5rpx;
  background: #c91d23;
}


/* VE_VIDEO_TAB_CENTER_FIX */
.video-channels-inner .video-channel {
  position: relative !important;
  display: inline-flex !important;
  flex-direction: column !important;
  align-items: center !important;
  justify-content: center !important;
  flex-shrink: 0 !important;
  box-sizing: border-box;
}

.video-channels-inner .video-channel-underline {
  position: absolute !important;
  left: 50% !important;
  right: auto !important;
  bottom: 6rpx !important;
  width: 36rpx !important;
  height: 5rpx !important;
  margin: 0 !important;
  padding: 0 !important;
  transform: translateX(-50%) !important;
  border-radius: 999rpx;
  background: #c91d23;
}
</style>
