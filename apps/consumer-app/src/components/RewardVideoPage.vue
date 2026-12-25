<template>
  <AppPageLayout class="rv-page" :show-tab-bar="false">
    <template #nav>
      <AppNavBar
        title="激励视频"
        manual-back
        :back-icon="assetUrl('static/reward-video/back.svg')"
        @back="back"
      />
    </template>

    <view class="rv-body">
        <view class="rv-banner" aria-hidden="false">
          <image
            class="rv-banner-art"
            :src="assetUrl('static/reward-video/banner-art.svg')"
            mode="aspectFill"
          />
          <text class="rv-banner-caption">{{ bannerCaption }}</text>
        </view>

        <view class="rv-rules">
          <view class="rv-row">
            <view class="rv-icon-box">
              <image
                class="rv-icon"
                :src="assetUrl('static/reward-video/rule-video.svg')"
                mode="aspectFit"
              />
            </view>
            <view class="rv-divider" aria-hidden="true" />
            <text class="rv-row-text">{{ watchRuleText }}</text>
          </view>
          <view class="rv-row">
            <view class="rv-icon-box">
              <image
                class="rv-icon"
                :src="assetUrl('static/reward-video/points.svg')"
                mode="aspectFit"
              />
            </view>
            <view class="rv-divider" aria-hidden="true" />
            <text class="rv-row-text">{{ rewardRuleText }}</text>
          </view>
        </view>

        <AppListState
          v-if="loading"
          kind="loading"
          title="正在加载激励视频…"
        />
        <AppListState
          v-else-if="error"
          kind="error"
          :title="error"
          action-label="重试"
          @action="reload"
        />
        <AppListState
          v-else-if="realApi && !clips.length"
          kind="empty"
          title="暂无已发布激励视频"
          description="暂时没有可观看的视频，请稍后再来。"
        />
        <view v-else class="rv-list">
          <view v-for="clip in clips" :key="clip.video_key" class="rv-card">
            <view v-if="activeKey === clip.video_key" class="rv-player-wrap">
              <video
                class="rv-player"
                :src="playUrl(clip)"
                controls
                :show-center-play-btn="true"
                object-fit="contain"
                @timeupdate="onTimeUpdate"
                @play="onPlay"
                @pause="onPause"
                @ended="onEnded"
              />
              <text class="rv-watch-progress">已观看 {{ watchedSeconds }} / {{ minWatch }} 秒</text>
            </view>
            <template v-else>
              <image class="rv-cover" :src="assetUrl('static/reward-video/banner-art.svg')" mode="aspectFill" />
            </template>
            <view class="rv-card-copy">
              <text class="rv-card-title">{{ clip.title }}</text>
              <text class="rv-card-meta">{{ clip.duration_text || `${clip.duration_seconds}s` }} · 平台片源</text>
              <HomeButton
                v-if="activeKey !== clip.video_key"
                class="rv-watch"
                @click="selectClip(clip)"
              >
                开始观看
              </HomeButton>
              <HomeButton
                v-else
                class="rv-watch"
                :class="{ 'is-disabled': !canClaim }"
                :disabled="!canClaim || claiming"
                @click="claimReward"
              >
                {{ claiming ? '领取中…' : (canClaim ? '领取消费值' : `继续观看（还差 ${remain} 秒）`) }}
              </HomeButton>
            </view>
          </view>
        </view>

        <text class="rv-demo-note">{{ footerNote }}</text>

        <HomeButton class="rv-records" @click="openRecords">
          观看记录 ›
        </HomeButton>
    </view>
  </AppPageLayout>
</template>

<script setup>
import {showConsumerToast} from "../utils/consumer-toast.js";

import { computed, onMounted, onUnmounted, ref } from 'vue'
import AppListState from './AppListState.vue'
import AppNavBar from './AppNavBar.vue'
import AppPageLayout from './AppPageLayout.vue'
import HomeButton from './HomeButton.vue'
import { consumerApi } from '../api/consumer.js'
import { getConsumerToken } from '../api/client.js' // used for <video src> query token
import { assetUrl } from '../utils/assets.js'
import { hasRealConsumerApi } from '../utils/consumer-api-mode.js'
import { customerFacingError } from '../utils/display-labels.js'
import { openTabPage } from '../utils/tab.js'

const realApi = hasRealConsumerApi()
const loading = ref(false)
const claiming = ref(false)
const error = ref('')
const clips = ref([])
const rule = ref(null)
const rewardEnabled = ref(false)
const catalogNote = ref('')
const activeKey = ref('')
const watchedSeconds = ref(0)
const playing = ref(false)
let tickTimer = null

const demoClips = [
  { video_key: 'demo_a', title: '演示片源 A', duration_seconds: 30, duration_text: '0:30' },
  { video_key: 'demo_b', title: '演示片源 B', duration_seconds: 45, duration_text: '0:45' },
]

const minWatch = computed(() => Number(rule.value?.min_watch_seconds || 0))
const remain = computed(() => Math.max(0, minWatch.value - watchedSeconds.value))
const canClaim = computed(() => (
  realApi
  && rewardEnabled.value
  && !!activeKey.value
  && watchedSeconds.value >= minWatch.value
  && minWatch.value > 0
  && !claiming.value
))

const bannerCaption = computed(() => {
  if (!realApi) return '演示预览 · 配置正式接口后可播放平台片源'
  if (error.value) return error.value
  return rewardEnabled.value
    ? '平台上传片源 · 有效观看后领取消费值'
    : (catalogNote.value || '暂时没有可观看的激励视频')
})
const watchRuleText = computed(() => (
  minWatch.value > 0 ? `有效观看不少于 ${minWatch.value} 秒` : '有效观看条件暂未公布'
))
const rewardRuleText = computed(() => {
  if (!rule.value?.configured) return '消费值规则待配置'
  return `每次奖励 ${rule.value.reward_units} 消费值，日上限 ${rule.value.daily_cap_units}`
})
const footerNote = computed(() => (
  realApi
    ? '观看平台视频，达到时长后可领取消费值。'
    : '以上为界面演示样例，非正式片源。'
))

onMounted(() => {
  if (realApi) reload()
  else clips.value = demoClips
})

onUnmounted(() => {
  stopTick()
})

function playUrl(clip) {
  const token = getConsumerToken() || ''
  const base = clip.play_path || `/api/app/v1/reward-videos/${encodeURIComponent(clip.video_key)}/content`
  if (!token) return base
  return `${base}${base.includes('?') ? '&' : '?'}access_token=${encodeURIComponent(token)}`
}

async function reload() {
  loading.value = true
  error.value = ''
  try {
    const data = await consumerApi.rewardVideos.catalog()
    clips.value = Array.isArray(data?.items) ? data.items : []
    rule.value = data?.rule || null
    rewardEnabled.value = data?.reward_enabled === true
    catalogNote.value = data?.note || ''
    if (activeKey.value && !clips.value.some((c) => c.video_key === activeKey.value)) {
      activeKey.value = ''
      watchedSeconds.value = 0
    }
  } catch (err) {
    error.value = customerFacingError(err, '无法加载激励视频')
    clips.value = []
    rewardEnabled.value = false
  } finally {
    loading.value = false
  }
}

function selectClip(clip) {
  activeKey.value = clip.video_key
  watchedSeconds.value = 0
  playing.value = false
  stopTick()
}

function onTimeUpdate(e) {
  const t = Math.floor(Number(e?.detail?.currentTime ?? e?.target?.currentTime ?? 0))
  if (Number.isFinite(t) && t > watchedSeconds.value) {
    watchedSeconds.value = t
  }
}

function onPlay() {
  playing.value = true
  startTick()
}

function onPause() {
  playing.value = false
  stopTick()
}

function onEnded() {
  playing.value = false
  stopTick()
  if (minWatch.value > 0 && watchedSeconds.value < minWatch.value) {
    watchedSeconds.value = minWatch.value
  }
}

function startTick() {
  stopTick()
  tickTimer = setInterval(() => {
    if (playing.value) watchedSeconds.value += 1
  }, 1000)
}

function stopTick() {
  if (tickTimer) {
    clearInterval(tickTimer)
    tickTimer = null
  }
}

async function claimReward() {
  if (!canClaim.value) return
  claiming.value = true
  try {
    const data = await consumerApi.rewardVideos.claim({
      idempotency_key: `rv_${activeKey.value}_${Date.now().toString(36)}`,
      video_key: activeKey.value,
      watch_seconds: Math.max(watchedSeconds.value, minWatch.value),
    })
    showConsumerToast({
      title: data?.credited ? `已到账 ${data.reward_units || ''} 消费值` : '领取完成',
      icon: 'none',
    })
  } catch (err) {
    showConsumerToast({ title: customerFacingError(err, '领取失败'), icon: 'none' })
  } finally {
    claiming.value = false
  }
}

function openRecords() {
  uni.navigateTo({
    url: '/pages/reward-watch-records/index',
    fail: () => showConsumerToast({ title: '观看记录页尚未接通', icon: 'none' }),
  })
}

function back() {
  uni.navigateBack({ fail: () => openTabPage('/pages/home/index') })
}
</script>

<style scoped src="./reward-video-page.css"></style>
<style scoped>
.rv-player-wrap { width: 100%; }
.rv-player { width: 100%; height: 200px; background: #111; border-radius: 12px; }
.rv-watch-progress { display: block; margin-top: 8px; font-size: 12px; color: #666; }
.rv-watch.is-disabled { opacity: 0.55; }
</style>
