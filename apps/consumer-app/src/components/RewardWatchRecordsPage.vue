<template>
  <AppPageLayout class="rwr-page" :show-tab-bar="false">
    <template #nav>
      <AppNavBar title="激励视频奖励记录" :back-icon="icon('back')" manual-back @back="goBack" />
    </template>
    <template #sticky>
      <view class="rwr-summary">
        <view class="rwr-summary-content">
          <text class="rwr-summary-label">累计领取消费值</text>
          <text class="rwr-summary-value">{{ totalReward }}</text>
          <text class="rwr-summary-count">共 {{ totalCount ?? '—' }} 条奖励记录</text>
        </view>
        <HomeButton
          class="rwr-refresh"
          :disabled="bootLoading"
          @click="reload"
        >{{ bootLoading ? '加载中' : '刷新' }}</HomeButton>
      </view>
    </template>

    <view class="rwr-body">
      <AppListState v-if="bootLoading" kind="loading" title="正在加载观看记录…" />
      <template v-else>
        <AppListState
          v-if="fatalError"
          kind="error"
          :title="fatalError.title"
          :description="fatalError.description"
          :icon-src="icon('error')"
          action-label="重新加载"
          @action="reload"
        />
        <template v-else>
          <AppListState
            v-if="emptyState"
            kind="empty"
            :title="emptyState.title"
            :description="emptyState.description"
            :icon-src="icon('document')"
          />
          <template v-else>
            <view v-for="item in items" :key="item.id" class="rwr-card">
              <view class="rwr-row-head">
                <image class="rwr-icon" :src="icon('document')" mode="aspectFit" aria-hidden="true" />
                <text class="rwr-title">{{ item.title }}</text>
              </view>
              <text class="rwr-status" :class="`is-${item.status_tone}`">核验状态：{{ item.status_label }}</text>
              <text class="rwr-meta">时间：{{ formatDisplayTime(item.watched_at_label || item.created_at, '以服务端为准') }}</text>
              <text class="rwr-reward">{{ item.verification === 'unverified' ? item.reward_units + ' 消费值（待核查）' : item.reward_display }}</text>
              <text
                v-if="item.contribution_entry_id"
                class="rwr-meta"
              >流水编号：{{ item.contribution_entry_id }}</text>
              <text class="rwr-hint">{{ item.note || '观看不等于奖励到账' }}</text>
            </view>
          </template>
          <AppPagination
            v-if="showPager"
            :page="page"
            :page-size="pageSize"
            :total="totalCount"
            :has-more="hasMore"
            :disabled="bootLoading"
            @prev="goPrev"
            @next="goNext"
          />
          <text v-if="previewNote" class="rwr-note">{{ previewNote }}</text>
        </template>
      </template>
    </view>
  </AppPageLayout>
</template>

<script setup>
import { computed, ref, onUnmounted } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import AppListState from './AppListState.vue'
import AppNavBar from './AppNavBar.vue'
import AppPageLayout from './AppPageLayout.vue'
import AppPagination from './AppPagination.vue'
import HomeButton from './HomeButton.vue'
import { consumerApi } from '../api/consumer.js'
import { assetUrl } from '../utils/assets.js'
import { customerFacingError, formatDisplayTime } from '../utils/display-labels.js'

const bootLoading = ref(false)
const payload = ref(null)
const items = ref([])
const page = ref(1)
const pageSize = 10
let generation = 0

const hasMore = computed(
  () => payload.value?.has_more === true
)

const totalCount = computed(() => {
  const raw = payload.value?.total
  if (raw == null) return null
  const n = Number(raw)
  return Number.isSafeInteger(n) && n >= 0 ? n : null
})

const totalReward = computed(() => {
  const raw = payload.value?.total_reward_units
  return typeof raw === 'string' && /^\d+$/.test(raw)
    ? raw
    : '—'
})

const showPager = computed(() =>
  !bootLoading.value &&
  !fatalError.value &&
  (items.value.length > 0 || page.value > 1)
)

const previewNote = computed(() =>
  payload.value?.preview
    ? (payload.value.note || '')
    : ''
)

const fatalError = computed(() => {
  if (payload.value?.query_ok === false) {
    return payload.value.error || {
      title: '奖励记录加载失败',
      description: '请检查网络后重试'
    }
  }
  return null
})

const emptyState = computed(() => {
  if (
    bootLoading.value ||
    fatalError.value ||
    items.value.length
  ) return null

  return {
    title: page.value > 1
      ? '本页暂无记录'
      : '暂无奖励记录',
    description: page.value > 1
      ? '可以返回上一页或刷新'
      : '完成有效观看并领取奖励后将在此显示'
  }
})

function icon(name) {
  return assetUrl(
    `static/reward-records/${String(name || 'back').replace(/[^a-z0-9_-]/gi, '') || 'back'}.svg`
  )
}

async function fetchPage(nextPage) {
  if (
    bootLoading.value ||
    !Number.isInteger(nextPage) ||
    nextPage < 1 ||
    nextPage > 10000
  ) return

  const current = ++generation
  bootLoading.value = true

  try {
    const data = await consumerApi.rewardVideos.records({
      page: nextPage,
      page_size: pageSize
    })

    let merchantItems = []
    try {
      const ads = await consumerApi.rewardCampaigns.records({
        page: nextPage,
        page_size: pageSize
      })
      merchantItems = Array.isArray(ads?.items) ? ads.items.map(row => ({
        id: `campaign-${row.claim_id}`,
        title: `商家激励广告 · ${row.campaign_name || row.campaign_id}`,
        status_label: '已入账',
        status_tone: 'verified',
        verification: 'verified',
        contribution_entry_id: row.contribution_entry_id,
        watched_at_label: row.created_at,
        reward_display: `+${row.reward_units} 消费值`,
        note: '商家激励广告奖励',
        reward_units: row.reward_units,
        created_at: row.created_at
      })) : []
    } catch {
      merchantItems = []
    }

    if (current !== generation) return

    if (
      data?.query_ok !== true ||
      !Array.isArray(data.items) ||
      Number(data.page) !== nextPage ||
      Number(data.page_size) !== pageSize ||
      data.items.length > pageSize ||
      !/^\d+$/.test(String(data.total)) ||
      typeof data.total_reward_units !== 'string' ||
      !/^\d+$/.test(data.total_reward_units) ||
      typeof data.has_more !== 'boolean'
    ) {
      throw new Error('奖励记录返回格式异常')
    }

    payload.value = {
      ...data,
      total: Number(data.total) + merchantItems.length,
      total_reward_units: String(
        BigInt(data.total_reward_units || '0') +
        merchantItems.reduce(
          (sum, row) => sum + BigInt(row.reward_units || '0'),
          0n
        )
      )
    }
    items.value = [...merchantItems, ...data.items]
    page.value = nextPage

  } catch (err) {
    if (current !== generation) return

    items.value = []
    payload.value = {
      query_ok: false,
      error: {
        title: '奖励记录加载失败',
        description: customerFacingError(
          err, '请检查网络后重试'
        )
      }
    }
  } finally {
    if (current === generation) {
      bootLoading.value = false
    }
  }
}

function reload() {
  fetchPage(1)
}

function goPrev() {
  if (page.value > 1) {
    fetchPage(page.value - 1)
  }
}

function goNext() {
  if (hasMore.value && page.value < 10000) {
    fetchPage(page.value + 1)
  }
}

function goBack() {
  uni.navigateBack({
    fail: () => uni.redirectTo({
      url: '/pages/reward-video/index'
    })
  })
}

onLoad(() => {
  try {
    if (typeof uni.hideTabBar === 'function') {
      uni.hideTabBar({ animation: false })
    }
  } catch { /* */ }

  reload()
})

onUnmounted(() => {
  generation++
})
</script>

<style scoped src="./reward-watch-records-page.css"></style>
