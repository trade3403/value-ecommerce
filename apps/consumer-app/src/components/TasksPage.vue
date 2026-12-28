<template>
  <AppPageLayout
    class="tasks-page"
    show-tab-bar
    tab-current="tasks"
  >
    <template #nav>
      <view class="tasks-hero">
        <view class="tasks-brand">
          <view class="tasks-brand-left">
            <image
              class="tasks-brand-logo"
              :src="assetUrl('static/home/brand-logo.png')"
              mode="aspectFit"
              aria-hidden="true"
            />
            <view class="tasks-brand-copy">
              <text class="tasks-brand-title">价值电商</text>
              <text class="tasks-brand-sub">消费创造价值·让生活更美好</text>
            </view>
          </view>
          <HomeButton class="tasks-bell" aria-label="消息" @click="goMessages">
            <view class="tasks-bell-icon"><HomeIcon name="bell-white" inherit-size /></view>
          </HomeButton>
        </view>

        <view class="tasks-banner">
          <text class="tasks-banner-title">每日任务</text>
          <text class="tasks-banner-sub">完成任务获得消费值</text>
          <image
            class="tasks-hero-art"
            :src="assetUrl('static/tasks/task-illustration-reference.png')"
            mode="aspectFit"
            aria-hidden="true"
          />
        </view>

        <view class="tasks-clouds" aria-hidden="true">
          <view class="tasks-cloud tasks-cloud-a" />
          <view class="tasks-cloud tasks-cloud-b" />
          <view class="tasks-cloud tasks-cloud-c" />
          <view class="tasks-cloud tasks-cloud-d" />
        </view>
      </view>
    </template>

    <template #sticky>
      <view class="tasks-segment-bar">
        <view class="tasks-segment" role="tablist" aria-label="任务状态">
          <HomeButton
            class="tasks-seg-btn"
            :class="{ 'is-active': tab === 'pending' }"
            role="tab"
            :aria-selected="tab === 'pending'"
            @click="switchTab('pending')"
          >
            待完成
          </HomeButton>
          <HomeButton
            class="tasks-seg-btn"
            :class="{ 'is-active': tab === 'done' }"
            role="tab"
            :aria-selected="tab === 'done'"
            @click="switchTab('done')"
          >
            已完成
          </HomeButton>
        </view>
      </view>
    </template>

    <view class="tasks-body">
      <AppListState
        v-if="loading"
        kind="loading"
        title="正在加载任务…"
      />
      <AppListState
        v-else-if="needLogin"
        kind="unauthorized"
        title="请先登录"
        description="登录后可查看任务。"
        action-label="立即登录"
        @action="goLogin"
      />
      <AppListState
        v-else-if="error"
        kind="error"
        :title="error"
        action-label="重试"
        @action="reload"
      />
      <AppListState
        v-else-if="!visibleTasks.length"
        kind="empty"
        :title="tab === 'done' ? '暂无已完成任务' : '暂无待完成任务'"
        :description="tab === 'done' ? '今日完成的任务会出现在这里' : '已发布任务完成后会移入已完成'"
        :action-label="tab === 'done' ? '查看完成记录' : ''"
        @action="goRecords"
      />
      <view v-else class="tasks-list">
        <view v-for="item in visibleTasks" :key="item.key" class="tasks-row">
          <view class="tasks-row-icon"><HomeIcon :name="item.icon" inherit-size /></view>
          <view class="tasks-row-copy">
            <text class="tasks-row-title">{{ item.title }}</text>
            <text class="tasks-row-desc">{{ item.desc }}</text>
          </view>
          <HomeButton
            v-if="tab === 'pending'"
            class="tasks-go"
            :aria-label="'去完成' + item.title"
            @click="goTask(item)"
          >去完成</HomeButton>
          <text v-else class="tasks-done-label">已完成</text>
        </view>
      </view>

      <HomeButton class="tasks-records-entry" @click="goRecords">任务完成记录 ›</HomeButton>

      <view class="tasks-tip">
        <view class="tasks-tip-icon"><HomeIcon name="info" inherit-size /></view>
        <text class="tasks-tip-text">温馨提示：具体任务以页面实际显示为准；完成以服务端核验为准。</text>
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
import { assetUrl } from '../utils/assets.js'
import { consumerApi } from '../api/consumer.js'
import { taskDisplayTitle } from '../utils/display-labels.js'
import { goConsumerLogin, isConsumerUnauthenticated, needsConsumerLogin } from '../utils/consumer-login.js'

const tab = ref('pending')
const allTasks = ref([])
const loading = ref(false)
const error = ref('')
const needLogin = ref(false)
let loginRedirected = false

const visibleTasks = computed(() => allTasks.value.filter((item) => (
  tab.value === 'done' ? item.completed : !item.completed
)))

function iconForKind(kind) {
  const key = String(kind || '').toLowerCase()
  if (key.includes('video')) return 'task-play'
  if (key.includes('browse') || key.includes('product')) return 'task-browse'
  if (key.includes('follow') || key.includes('store')) return 'task-follow'
  return 'task-check'
}

function defaultDesc(kind) {
  if (kind === 'checkin') return '登录完成每日签到'
  if (kind === 'video') return '观看已发布短视频'
  if (kind === 'browse') return '浏览推荐商品页面'
  if (kind === 'follow') return '关注感兴趣的店铺'
  return '完成任务获得消费值'
}

function describeTask(row) {
  if (row.kind === 'checkin' && row.signin) {
    if (row.signin.signed_today) return '今日已签到'
    if (row.signin.legacy_reward_today) return '今日奖励已领取'
    return defaultDesc('checkin')
  }
  const progress = row.completion?.progress
  if (row.completed_today) {
    return row.reward_units ? `今日已完成，已发放 ${row.reward_units} 消费值` : '今日已完成'
  }
  const videoDesc = row.kind === 'video'
    ? (row.completion?.specified_video_id ? '观看指定视频内容' : '观看已发布短视频')
    : ''
  if (progress && Number(progress.target_count) > 0) {
    const current = Number(progress.current_count || 0)
    const target = Number(progress.target_count)
    const base = row.description || videoDesc || defaultDesc(row.kind)
    return `${base}（${Math.min(current, target)}/${target}）`
  }
  return row.description || videoDesc || defaultDesc(row.kind)
}

function goLogin() {
  goConsumerLogin()
}

async function reload() {
  if (needsConsumerLogin()) {
    needLogin.value = true
    allTasks.value = []
    error.value = ''
    loading.value = false
    if (!loginRedirected) {
      loginRedirected = true
      goConsumerLogin()
    }
    return
  }
  needLogin.value = false
  loginRedirected = false
  loading.value = true
  error.value = ''
  try {
    const data = await consumerApi.tasks.list({ page: 1, page_size: 50 })
    const items = Array.isArray(data?.items) ? data.items : []
    allTasks.value = items.map((row) => ({
      key: String(row.id),
      taskId: String(row.id),
      title: taskDisplayTitle(row.title, row.kind),
      desc: describeTask(row),
      icon: iconForKind(row.kind),
      completed: row.completed_today === true,
    }))
    if (typeof window !== 'undefined') {
      window.__tasksDebug = {
        tab: tab.value,
        total: allTasks.value.length,
        pending: allTasks.value.filter((item) => !item.completed).length,
        done: allTasks.value.filter((item) => item.completed).length,
      }
    }
  } catch (err) {
    allTasks.value = []
    if (isConsumerUnauthenticated(err)) {
      needLogin.value = true
      error.value = ''
      if (!loginRedirected) {
        loginRedirected = true
        goConsumerLogin()
      }
      return
    }
    const status = Number(err?.status || 0)
    const code = err?.code || err?.data?.code || ''
    error.value = status === 503 || code === 'CAPABILITY_DISABLED'
      ? '任务能力尚未开放'
      : (err?.message || '暂时无法加载任务')
  } finally {
    loading.value = false
  }
}

function switchTab(next) {
  if (tab.value === next) return
  tab.value = next
}

function toast(title) {
  showConsumerToast({ title, icon: 'none' })
}

function goMessages() {
  uni.navigateTo({
    url: '/pages/messages/index',
    fail: () => toast('消息中心尚未接通'),
  })
}

function goTask(item) {
  const id = item?.taskId || item?.key
  if (!id) {
    toast('任务服务尚未接入')
    return
  }
  uni.navigateTo({
    url: `/pages/task-detail/index?id=${encodeURIComponent(id)}`,
    fail: () => toast('任务详情尚未接通'),
  })
}

function goRecords() {
  uni.navigateTo({
    url: '/pages/task-records/index',
    fail: () => toast('完成记录尚未接通'),
  })
}

onShow(() => {
  reload()
})
</script>

<style scoped src="./tasks-page.css"></style>
