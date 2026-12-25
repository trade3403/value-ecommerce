<template>
  <view class="screen">
    <view class="top safe-top">
      <HomeButton class="top-icon" aria-label="返回" @click="back"><HomeIcon name="next" /></HomeButton>
      <text class="top-title">{{ isReward ? '激励视频' : '扫码支付' }}</text>
      <view class="top-icon" />
    </view>

    <scroll-view scroll-y class="page-scroll">
      <view class="demo-note">{{ bannerNote }}</view>

      <template v-if="isReward">
        <view class="video-preview">
          <view class="video-art"><HomeIcon name="video" /></view>
          <text class="preview-title">{{ previewTitle }}</text>
        </view>
        <view class="info-card">
          <view class="info-row">
            <view class="info-icon"><HomeIcon name="video" /></view>
            <text>{{ watchRuleText }}</text>
          </view>
          <view class="info-row">
            <view class="info-icon"><HomeIcon name="coin" /></view>
            <text>{{ rewardRuleText }}</text>
          </view>
        </view>
        <view class="notice"><HomeIcon name="bell" /><text>{{ noticeText }}</text></view>
        <HomeButton
          class="disabled-action"
          :class="{ 'is-ready': canClaim }"
          :disabled="!canClaim"
          @click="claimReward"
        >
          {{ claimLabel }}
        </HomeButton>
        <HomeButton class="records-link" @click="openRecords">领取记录 ›</HomeButton>
      </template>

      <template v-else>
        <view class="scanner-card">
          <view class="viewfinder" aria-hidden="true">
            <view class="finder-corners"><i /><i /><i /><i /></view>
            <HomeIcon name="qr" />
          </view>
          <text>相机扫码能力待接入</text>
        </view>
        <view class="info-card payment-info">
          <view class="info-row">
            <view class="info-icon"><HomeIcon name="cart" /></view>
            <text>支付通道由后台配置（微信 / 本地测试）</text>
          </view>
          <view class="info-row">
            <view class="info-icon"><HomeIcon name="store" /></view>
            <text>正式商户号与回调凭证接入后可实付</text>
          </view>
          <view class="info-row">
            <view class="info-icon warning"><HomeIcon name="bell" /></view>
            <text>请勿使用真实付款码测试</text>
          </view>
        </view>
        <HomeButton class="disabled-action" disabled>相机扫码待接入</HomeButton>
        <view class="transaction-note"><HomeIcon name="bell" /><text>本页不发起真实扫码扣款。</text></view>
      </template>
    </scroll-view>

    <AppTabBar current="home" />
  </view>
</template>

<script setup>
import {showConsumerToast} from "../utils/consumer-toast.js";

import { computed, onMounted, ref } from 'vue'
import AppTabBar from './AppTabBar.vue'
import HomeButton from './HomeButton.vue'
import HomeIcon from './HomeIcon.vue'
import { consumerApi } from '../api/consumer.js'
import { hasRealConsumerApi } from '../utils/consumer-api-mode.js'
import { customerFacingError } from '../utils/display-labels.js'

const props = defineProps({ mode: { type: String, required: true } })
const isReward = computed(() => props.mode === 'reward')
const realApi = hasRealConsumerApi()
const loading = ref(false)
const claiming = ref(false)
const rule = ref(null)
const rewardEnabled = ref(false)
const loadError = ref('')

const bannerNote = computed(() => {
  if (!isReward.value) return '功能预览 · 支付通道可后台配置；相机扫码待接入'
  if (!realApi) return '功能预览 · 激励视频需连接正式接口'
  if (loadError.value) return loadError.value
  return rewardEnabled.value
    ? '达到有效观看时长后可领取消费值；支付仍未开放。'
    : '激励视频规则未配置或入账已关闭。'
})
const previewTitle = computed(() => (rewardEnabled.value ? '完成有效观看后领取' : '视频内容待接入'))
const watchRuleText = computed(() => {
  const sec = rule.value?.min_watch_seconds
  return sec ? `有效观看不少于 ${sec} 秒` : '有效观看条件待配置'
})
const rewardRuleText = computed(() => {
  if (!rule.value?.configured) return '消费值规则待配置'
  return `每次奖励 ${rule.value.reward_units} 消费值，日上限 ${rule.value.daily_cap_units}`
})
const noticeText = computed(() => (
  rewardEnabled.value
    ? '本页以配置时长记为已完成观看，用于领取消费值；不含广告播放 SDK。'
    : '规则配置并开放入账后可领取。'
))
const canClaim = computed(() => (
  isReward.value && realApi && rewardEnabled.value && !claiming.value && !loading.value
    && Number(rule.value?.min_watch_seconds || 0) > 0
))
const claimLabel = computed(() => {
  if (!isReward.value) return '扫码功能待接入'
  if (claiming.value) return '领取中…'
  if (!rewardEnabled.value) return '观看功能待接入'
  return '领取消费值'
})

onMounted(() => {
  if (isReward.value) loadRewardMeta()
})

async function loadRewardMeta() {
  if (!realApi) return
  loading.value = true
  loadError.value = ''
  try {
    const data = await consumerApi.rewardVideos.records()
    rule.value = data?.rule || null
    rewardEnabled.value = data?.reward_enabled === true
  } catch (err) {
    loadError.value = err?.message || '无法读取激励视频规则'
    rewardEnabled.value = false
  } finally {
    loading.value = false
  }
}

async function claimReward() {
  if (!canClaim.value) return
  claiming.value = true
  try {
    const watch = Number(rule.value.min_watch_seconds)
    const data = await consumerApi.rewardVideos.claim({
      idempotency_key: `rv_${Date.now().toString(36)}`,
      video_key: 'home_reward_slot',
      watch_seconds: watch,
    })
    showConsumerToast({
      title: data?.credited ? `已到账 ${data.reward_units || ''} 消费值` : '领取完成',
      icon: 'none',
    })
    await loadRewardMeta()
  } catch (err) {
    showConsumerToast({ title: customerFacingError(err, '领取失败'), icon: 'none' })
  } finally {
    claiming.value = false
  }
}

function openRecords() {
  uni.navigateTo({
    url: '/pages/reward-records/index',
    fail: () => showConsumerToast({ title: '记录页尚未接通', icon: 'none' }),
  })
}

function back() {
  uni.navigateBack({ fail: () => uni.reLaunch({ url: '/pages/home/index' }) })
}
</script>

<style scoped>
.screen { --or: calc(min(100vw, 600px) / 750); height: 100vh; max-width: 600px; margin: 0 auto; padding-bottom: calc(var(--or) * 113 + env(safe-area-inset-bottom, 0px)); box-sizing: border-box; background: #f7f6f5; }
.safe-top { padding-top: env(safe-area-inset-top, 0px); }
.top { height: calc(56px + env(safe-area-inset-top, 0px)); display: flex; align-items: center; justify-content: space-between; padding: 0 8px 0; color: #fff; background: var(--brand); box-sizing: border-box; }
.top-icon { width: 48px; height: 48px; display: grid; place-items: center; }
.top-title { font-size: 18px; font-weight: 700; }
.page-scroll { height: calc(100vh - 112px - env(safe-area-inset-top, 0px) - env(safe-area-inset-bottom, 0px)); padding: 12px; box-sizing: border-box; }
.demo-note { margin-bottom: 10px; padding: 9px 10px; border-radius: 8px; color: #743b26; background: #fff0e8; font-size: 13px; line-height: 1.45; }
.video-preview { min-height: 244px; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 14px; overflow: hidden; border-radius: 14px; color: #fff; background: linear-gradient(145deg, #f5b39a 0%, #f58b68 60%, #e7674c 100%); }
.video-art { width: 112px; height: 112px; display: grid; place-items: center; border-radius: 24px; color: #fff; background: #bd432d; box-shadow: 0 10px 24px #8c382a30; }
.video-art .home-icon { width: 54px; height: 54px; }
.preview-title { font-size: 17px; font-weight: 700; }
.info-card { margin-top: 12px; padding: 4px 14px; border-radius: 12px; background: #fff; }
.info-row { display: flex; min-height: 64px; align-items: center; gap: 12px; border-bottom: 1px solid #eee9e6; color: #222; font-size: 15px; font-weight: 600; }
.info-row:last-child { border-bottom: 0; }
.info-icon { width: 42px; height: 42px; display: grid; flex: none; place-items: center; border-radius: 11px; background: #fff0ed; }
.info-icon.warning { background: #fff3e5; }
.notice, .transaction-note { display: flex; min-height: 48px; align-items: center; gap: 8px; margin: 12px 2px 8px; padding: 0 10px; border-radius: 8px; color: #595959; background: #f0efed; font-size: 13px; }
.notice .home-icon, .transaction-note .home-icon { width: 20px; height: 20px; }
.disabled-action { display: flex; width: 100%; min-height: 54px; align-items: center; justify-content: center; margin: 12px 0; border-radius: 28px; color: #707070; background: #e5e4e3; font-size: 16px; font-weight: 700; }
.disabled-action.is-ready { color: #fff; background: var(--brand); }
.disabled-action[disabled] { opacity: 1; }
.records-link { display: block; margin: 0 auto 12px; padding: 12px; color: var(--brand); text-align: center; font-weight: 650; }
.scanner-card { min-height: 300px; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 20px; padding: 16px; border-radius: 14px; color: #595959; background: #fff; text-align: center; font-size: 15px; font-weight: 650; }
.viewfinder { position: relative; width: min(68vw, 242px); aspect-ratio: 1; display: grid; place-items: center; border-radius: 14px; background: #faf9f8; }
.viewfinder > .home-icon { width: 76px; height: 76px; opacity: .56; }
.finder-corners { position: absolute; inset: 24px; }
.finder-corners i { position: absolute; width: 32px; height: 32px; border-color: #777; border-style: solid; }
.finder-corners i:nth-child(1) { top: 0; left: 0; border-width: 4px 0 0 4px; border-radius: 8px 0 0; }
.finder-corners i:nth-child(2) { top: 0; right: 0; border-width: 4px 4px 0 0; border-radius: 0 8px 0 0; }
.finder-corners i:nth-child(3) { bottom: 0; left: 0; border-width: 0 0 4px 4px; border-radius: 0 0 0 8px; }
.finder-corners i:nth-child(4) { right: 0; bottom: 0; border-width: 0 4px 4px 0; border-radius: 0 0 8px; }
.payment-info { margin-top: 12px; }
.payment-info .info-row { min-height: 58px; font-size: 14px; }
.transaction-note { justify-content: center; margin-top: 2px; background: transparent; }
@media (max-width: 360px) {
  .page-scroll { padding: 10px; }
  .video-preview { min-height: 210px; }
  .scanner-card { min-height: 264px; }
  .payment-info .info-row { gap: 8px; font-size: 13px; }
}
</style>
