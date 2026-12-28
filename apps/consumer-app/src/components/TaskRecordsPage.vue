<template>
  <AppPageLayout class="trc-page" :show-tab-bar="false">
    <template #nav>
      <AppNavBar
        title="任务完成记录"
        :back-icon="icon('back')"
        fallback-tab="/pages/tasks/index"
        manual-back
        @back="goBack"
      />
    </template>
    <view class="trc-body">
      <AppListState v-if="bootLoading && !payload" kind="loading" title="正在加载记录…" />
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
            :action-label="emptyState.action_label || ''"
            @action="openTasks"
          />
          <template v-else>
            <HomeButton
              v-for="item in items"
              :key="item.id"
              class="trc-card"
              @click="openDetail(item)"
            >
              <view class="trc-row-head">
                <text class="trc-title">{{ item.title }}</text>
                <text class="trc-status" :class="`is-${item.status_tone}`">{{ item.status_label }}</text>
              </view>
              <text class="trc-meta">完成 {{ item.submitted_at_label }}</text>
              <text class="trc-reward">{{ item.reward_display }}</text>
              <text v-if="!item.reward_confirmed" class="trc-hint">{{ item.note || '提交≠完成；奖励待核验' }}</text>
            </HomeButton>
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
          <text v-if="previewNote" class="trc-note">{{ previewNote }}</text>
        </template>
      </template>
    </view>
  </AppPageLayout>
</template>

<script setup>
import {showConsumerToast} from "../utils/consumer-toast.js";

import { computed, ref } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import AppListState from './AppListState.vue'
import AppNavBar from './AppNavBar.vue'
import AppPageLayout from './AppPageLayout.vue'
import AppPagination from './AppPagination.vue'
import HomeButton from './HomeButton.vue'
import { consumerApi } from '../api/consumer.js'
import { assetUrl } from '../utils/assets.js'
import { formatDisplayTime, taskDisplayTitle, taskKindLabel } from '../utils/display-labels.js'

const bootLoading = ref(false)
const payload = ref(null)
const items = ref([])
const page = ref(1)
const pageSize = 4

const hasMore = computed(() => Boolean(payload.value?.has_more))
const totalCount = computed(() => {
  const raw = payload.value?.total
  return raw == null || !Number.isFinite(Number(raw)) ? null : Number(raw)
})
const showPager = computed(() => !bootLoading.value && !fatalError.value && !emptyState.value && (items.value.length > 0 || page.value > 1))
const previewNote = computed(() => (payload.value?.preview ? (payload.value.note || '') : ''))
const fatalError = computed(() => {
  if (payload.value?.query_ok === false || payload.value?.error) {
    return {
      title: payload.value?.error?.title || '任务记录加载失败',
      description: payload.value?.error?.description || '请检查网络后重试',
    }
  }
  return null
})
const emptyState = computed(() => {
  if (fatalError.value || items.value.length) return null
  return payload.value?.empty || (payload.value?.total === 0 ? { title: '暂无任务记录', description: '完成任务并经服务端核验后显示' } : null)
})

function icon(name) {
  return assetUrl(`static/task-records/${String(name || 'back').replace(/[^a-z0-9_-]/gi, '') || 'back'}.svg`)
}

async function fetchPage(nextPage) {
  bootLoading.value = true
  try {
    const data = await consumerApi.tasks.completions({
      page: nextPage,
      page_size: pageSize,
    })
    const rows = Array.isArray(data?.items) ? data.items : []
    const mapped = rows.map((row) => ({
      id: String(row.id),
      title: taskDisplayTitle(row.title, row.kind),
      status: row.state || 'verified',
      status_label: '已完成',
      status_tone: 'ok',
      subtitle: row.kind ? `类型：${taskKindLabel(row.kind)}` : '',
      created_at: formatDisplayTime(row.created_at, ''),
      submitted_at_label: formatDisplayTime(row.created_at, ''),
      reward_display: row.reward_units ? `已发放 ${row.reward_units} 消费值` : '奖励已按配置发放',
      reward_confirmed: true,
      note: '',
      detail: row.task_id ? { path: `/pages/task-detail/index?id=${encodeURIComponent(row.task_id)}` } : null,
    }))
    payload.value = {
      query_ok: true,
      preview: false,
      items: mapped,
      total: data?.total,
      page: data?.page || nextPage,
      has_more: Number(data?.total || 0) > nextPage * pageSize,
      empty: mapped.length ? null : { title: '暂无任务记录', description: '完成任务并经服务端核验后显示' },
    }
    items.value = mapped
    page.value = Number(data?.page) || nextPage
    if (typeof window !== 'undefined') {
      window.__taskRecordsDebug = {
        count: items.value.length,
        total: data?.total,
        page: page.value,
        showPager: true,
      }
    }
  } catch (err) {
    items.value = []
    const status = Number(err?.status || 0)
    const code = err?.code || err?.data?.code || ''
    payload.value = {
      query_ok: false,
      error: {
        title: status === 503 || code === 'CAPABILITY_DISABLED' ? '任务记录尚未开放' : '任务记录加载失败',
        description: err?.message || '请检查网络后重试',
        retryable: true,
      },
    }
  } finally {
    bootLoading.value = false
  }
}

function reload() { page.value = 1; fetchPage(1) }
function canGoNext() {
  if (totalCount.value != null) return page.value < Math.max(1, Math.ceil(totalCount.value / pageSize))
  return hasMore.value
}
function goPrev() { if (page.value > 1 && !bootLoading.value) fetchPage(page.value - 1) }
function goNext() { if (!bootLoading.value && canGoNext()) fetchPage(page.value + 1) }
function openDetail(item) {
  const path = item?.detail?.path
  if (path) uni.navigateTo({ url: path, fail: () => toast('任务详情尚未接通') })
  else toast('任务详情尚未接入')
}
function openTasks() {
  uni.switchTab({ url: '/pages/tasks/index', fail: () => toast('无法打开任务中心') })
}
function goBack() {
  uni.navigateBack({ fail: () => uni.switchTab({ url: '/pages/tasks/index' }) })
}
function toast(title) { showConsumerToast({ title, icon: 'none' }) }

onLoad(() => {
  try { if (typeof uni.hideTabBar === 'function') uni.hideTabBar({ animation: false }) } catch { /* */ }
  reload()
})
</script>

<style scoped src="./task-records-page.css"></style>
