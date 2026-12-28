<template>
  <AppPageLayout
    class="td-page"
    :show-tab-bar="false"
    :footer-visible="!bootLoading && !fatalError && !isSignin"
  >
    <template #nav>
      <AppNavBar
        :title="isSignin ? '每日签到' : (item?.title || '任务详情')"
        :back-icon="icon('back')"
        fallback-tab="/pages/tasks/index"
        manual-back
        @back="goBack"
      />
    </template>

    <view class="td-body">
      <AppListState v-if="bootLoading" kind="loading" title="正在加载任务…" />
      <AppListState
        v-else-if="fatalError"
        kind="error"
        :title="fatalError.title"
        :description="fatalError.description"
        :icon-src="icon('error')"
        :action-label="fatalError.retryable !== false ? '重新加载' : '返回'"
        @action="fatalError.retryable !== false ? reload() : goBack()"
      />
      <DailySigninPanel
        v-else-if="isSignin"
        :key="taskId"
        :task-id="taskId"
      />

      <template v-else-if="item">
        <view class="td-card">
          <view class="td-head">
            <image class="td-icon" :src="icon('task')" mode="aspectFit" aria-hidden="true" />
            <view class="td-head-copy">
              <text class="td-title">{{ item.title }}</text>
              <text class="td-status">{{ item.status_label }}</text>
            </view>
          </view>
          <text class="td-summary">{{ item.summary }}</text>
          <view class="td-reward-row">
            <text class="td-label">奖励说明</text>
            <text class="td-value">{{ item.reward_display }}</text>
          </view>
          <text v-if="item.progress_label" class="td-hint">{{ item.progress_label }}</text>
        </view>

        <view class="td-card">
          <text class="td-heading">完成规则</text>
          <text v-for="(rule, i) in item.rules || []" :key="'r'+i" class="td-line">{{ rule }}</text>
        </view>

        <view class="td-card">
          <text class="td-heading">操作说明</text>
          <text v-for="(line, i) in item.instructions || []" :key="'i'+i" class="td-line">{{ line }}</text>
        </view>

        <HomeButton class="td-card td-link" @click="openRecords">
          <text class="td-link-title">完成记录</text>
          <image class="td-chevron" :src="icon('chevron')" mode="aspectFit" aria-hidden="true" />
        </HomeButton>
      </template>
    </view>

    <template #footer>
      <view class="td-footer">
        <HomeButton
          class="td-action"
          :class="{ 'is-disabled': !actionEnabled || submitting }"
          :disabled="!actionEnabled || submitting"
          :aria-disabled="actionEnabled && !submitting ? 'false' : 'true'"
          @click="doAction"
        >
          {{ submitting ? '提交中…' : actionLabel }}
        </HomeButton>
      </view>
    </template>
  </AppPageLayout>
</template>

<script setup>
import {showConsumerToast} from "../utils/consumer-toast.js";

import { computed, ref } from 'vue'
import { onLoad, onShow } from '@dcloudio/uni-app'
import AppListState from './AppListState.vue'
import AppNavBar from './AppNavBar.vue'
import AppPageLayout from './AppPageLayout.vue'
import HomeButton from './HomeButton.vue'
import DailySigninPanel from './DailySigninPanel.vue'
import { consumerApi } from '../api/consumer.js'
import { assetUrl } from '../utils/assets.js'
import { goConsumerLogin, isConsumerUnauthenticated, needsConsumerLogin } from '../utils/consumer-login.js'
import { taskDisplayTitle } from '../utils/display-labels.js'

const taskId = ref('')
const isSignin = ref(false)
const bootLoading = ref(true)
const payload = ref(null)
const submitting = ref(false)
const loadedOnce = ref(false)
let loginRedirected = false

function requireLogin() {
  payload.value = {
    query_ok: false,
    error: { title: '请先登录', description: '登录后可查看任务详情。', retryable: false },
  }
  bootLoading.value = false
  if (!loginRedirected) {
    loginRedirected = true
    goConsumerLogin()
  }
}

const item = computed(() => payload.value?.item || null)
const actionEnabled = computed(() => item.value?.action_enabled === true)
const actionLabel = computed(() => item.value?.action_label || '暂不可用')
const fatalError = computed(() => {
  if (payload.value?.query_ok === true && item.value) return null
  const err = payload.value?.error
  if (!err && !payload.value) return null
  return {
    title: err?.title || '任务详情加载失败',
    description: err?.description || '请检查网络后重试',
    retryable: err?.retryable !== false,
  }
})

function icon(name) {
  const key = String(name || 'back').replace(/[^a-z0-9_-]/gi, '') || 'back'
  return assetUrl(`static/task-detail/${key}.svg`)
}

function rulesFor(kind, completion) {
  const target = Number(completion?.progress?.target_count || 1)
  if (kind === 'browse') {
    return [
      `今日浏览至少 ${target} 个商品详情后，可领取奖励。`,
      '浏览记录以服务端当日记录为准，按北京时间计算。',
    ]
  }
  if (kind === 'video') {
    if (completion?.specified_video_id) {
      return [
        '今日观看后台指定的短视频后，可领取奖励。',
        '需实际打开并播放该视频，按北京时间计算。',
      ]
    }
    return [
      `今日观看至少 ${target} 个已发布短视频后，可领取奖励。`,
      '需实际打开并播放视频，按北京时间计算。',
    ]
  }
  if (kind === 'follow') {
    return [
      `今日在店铺页收藏至少 ${target} 家店铺后，可领取奖励。`,
      '打开商品详情进入店铺，收藏后返回本页核验，按北京时间计算。',
    ]
  }
  return ['按页面说明完成任务，奖励以服务端核验结果为准。']
}

function mapDetail(data) {
  const completion = data?.completion || null
  const completed = data?.completed_today === true || completion?.completed_today === true
  const ready = completion?.can_complete === true
  const reward = completion?.reward_units || data?.reward_units
  const progress = completion?.progress
  return {
    query_ok: true,
    item: {
      title: taskDisplayTitle(data?.title, data?.kind),
      status_label: completed ? '今日已完成' : (ready ? '条件已满足，可领取' : '待完成'),
      summary: data?.description || completion?.description || '完成任务获得消费值',
      reward_display: reward ? `${reward} 消费值` : '奖励以后台配置为准',
      progress_label: progress
        ? `当前进度 ${progress.current_count}/${progress.target_count}`
        : '',
      rules: rulesFor(data?.kind, completion),
      instructions: completed
        ? ['今日任务已完成，奖励已按后台配置发放。']
        : ready
          ? ['服务端已核验完成条件，点击下方领取奖励。']
          : ['先前往对应页面完成任务，返回本页后由服务端核验。'],
      action_enabled: !completed,
      action_label: completed ? '今日已完成' : (ready ? '领取奖励' : '去完成'),
      action_mode: completed ? 'done' : (ready ? 'claim' : 'go'),
      action_path: completion?.action_path || '',
      action_tab: completion?.action_tab === true,
      kind: data?.kind,
    },
  }
}

async function reload() {
  if (!taskId.value) return
  if (needsConsumerLogin()) {
    requireLogin()
    return
  }
  loginRedirected = false
  bootLoading.value = !loadedOnce.value
  try {
    const data = await consumerApi.tasks.detail(taskId.value)
    isSignin.value = data?.kind === 'checkin' || data?.item?.kind === 'checkin'
    if (isSignin.value) {
      payload.value = {
        query_ok: true,
        item: { title: '每日签到' },
      }
      loadedOnce.value = true
      return
    }
    if (data && (data.id != null || data.title != null)) {
      payload.value = mapDetail(data)
    } else {
      throw new Error('任务详情响应无法识别')
    }
    loadedOnce.value = true
    if (typeof window !== 'undefined') {
      window.__taskDetailDebug = {
        id: taskId.value,
        kind: data?.kind || null,
        completed: payload.value?.item?.action_mode === 'done',
        action: payload.value?.item?.action_mode || null,
      }
    }
  } catch (err) {
    if (isConsumerUnauthenticated(err)) {
      requireLogin()
      return
    }
    const status = Number(err?.status || 0)
    const code = err?.code || err?.data?.code || ''
    payload.value = {
      query_ok: false,
      error: {
        title: status === 503 || code === 'CAPABILITY_DISABLED' ? '任务能力尚未开放' : '任务详情加载失败',
        description: err?.message || '请检查网络后重试',
        retryable: status !== 404,
      },
    }
  } finally {
    bootLoading.value = false
  }
}

function openActionPath(path, asTab) {
  if (!path) {
    toast('任务入口尚未接通')
    return
  }
  if (asTab) {
    uni.switchTab({
      url: path,
      fail: () => uni.navigateTo({ url: path, fail: () => toast('任务入口尚未接通') }),
    })
    return
  }
  uni.navigateTo({
    url: path,
    fail: () => toast('任务入口尚未接通'),
  })
}

async function doAction() {
  const current = item.value
  if (!current || current.action_mode === 'done' || submitting.value) return
  if (current.action_mode === 'go') {
    openActionPath(current.action_path, current.action_tab)
    return
  }
  submitting.value = true
  try {
    const data = await consumerApi.tasks.complete(taskId.value)
    toast(data?.replayed ? '今日奖励已领取' : '任务已完成，消费值已入账')
    await reload()
  } catch (err) {
    toast(err?.message || '领取失败')
    await reload()
  } finally {
    submitting.value = false
  }
}

function openRecords() {
  uni.navigateTo({
    url: '/pages/task-records/index',
    fail: () => toast('完成记录尚未接通'),
  })
}

function goBack() {
  uni.navigateBack({ fail: () => uni.switchTab({ url: '/pages/tasks/index' }) })
}

function toast(title) {
  showConsumerToast({ title, icon: 'none' })
}

onLoad((query) => {
  try {
    if (typeof uni.hideTabBar === 'function') uni.hideTabBar({ animation: false })
  } catch { /* */ }
  taskId.value = String(query?.id || '').trim()
  if (!taskId.value) {
    payload.value = {
      query_ok: false,
      error: { title: '缺少任务编号', description: '请从任务列表重新进入', retryable: false },
    }
    bootLoading.value = false
    return
  }
  reload()
})

onShow(() => {
  if (loadedOnce.value && taskId.value) reload()
})
</script>

<style scoped src="./task-detail-page.css"></style>
