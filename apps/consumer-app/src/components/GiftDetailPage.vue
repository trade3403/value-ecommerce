<template>
  <AppPageLayout class="b16d-page gift-detail-page" :show-tab-bar="false" :footer-visible="!!item && !fatalError">
    <template #nav>
      <AppNavBar title="礼包详情" :back-icon="icon('back')" manual-back @back="goBack" />
    </template>

    <view class="b16d-body">
      <AppListState v-if="bootLoading" kind="loading" title="正在加载礼包详情…" />
      <AppListState
        v-else-if="fatalError"
        kind="error"
        :title="fatalError.title"
        :description="fatalError.description"
        :icon-src="icon(fatalError.code === 'UNAVAILABLE' ? 'document' : 'error')"
        :action-label="fatalError.retryable !== false ? '重新加载' : ''"
        @action="reload"
      />
      <template v-else-if="item">
        <view class="b16d-card">
          <view class="b16d-media gift-detail-media">
            <image
              class="gift-detail-art"
              :src="giftArt(item)"
              mode="aspectFit"
              :aria-label="item.title_display || item.title || '礼包图'"
            />
          </view>
          <text class="b16d-title">{{ item.title_display || item.title || '礼包名称：暂未提供' }}</text>
          <text v-if="item.subtitle" class="b16d-text">{{ item.subtitle }}</text>
        </view>
        <view class="b16d-card">
          <text class="b16d-heading">礼包内容</text>
          <text v-for="(c, idx) in item.contents || []" :key="idx" class="b16d-text">• {{ c }}</text>
          <text v-if="!(item.contents || []).length" class="b16d-text">内容清单待服务端返回</text>
        </view>
        <view class="b16d-card">
          <text class="b16d-heading">领取条件</text>
          <text class="b16d-text">{{ item.eligibility || '礼包奖励规则待确认，暂不可领取' }}</text>
          <text class="b16d-text">当前状态：{{ item.state === 'archived' ? '已下架' : (item.claimed ? '已领取' : (item.claim_enabled ? '可领取' : (item.claim_blocked_reason || '暂不可领取'))) }}</text>
          <text class="b16d-text">奖励：{{ item.reward_kind_label || (item.reward_kind === 'voucher' ? '消费券' : '消费值') }} {{ item.reward_units || '' }}</text>
          <text class="b16d-text">使用说明：礼包奖励规则尚未确认，当前不开放领取。历史领取记录可在「我的礼包记录」查看。</text>
        </view>
        <text v-if="previewNote" class="b16d-note">{{ previewNote }}</text>
      </template>
    </view>

    <template #footer>
      <view v-if="item" class="b16d-footer">
        <HomeButton
          class="b16d-action"
          :class="{ 'is-disabled': !canClaim }"
          :disabled="!canClaim"
          @click="onClaim"
        >
          {{ claiming ? '领取中…' : claimButtonLabel }}
        </HomeButton>
      </view>
    </template>

    <ConsumerConfirmDialog
      :options="consumerConfirmOptions"
      @choose="chooseConsumerConfirm"
    />
  </AppPageLayout>
</template>

<script setup>
import {showConsumerToast} from "../utils/consumer-toast.js";

import ConsumerConfirmDialog from './ConsumerConfirmDialog.vue'
import {useConsumerConfirm} from '../utils/use-consumer-confirm.js'

const {
  options: consumerConfirmOptions,
  show: showConsumerConfirm,
  choose: chooseConsumerConfirm
} = useConsumerConfirm()

import { computed, ref } from 'vue'
import { onLoad, onShow } from '@dcloudio/uni-app'
import AppListState from './AppListState.vue'
import AppNavBar from './AppNavBar.vue'
import AppPageLayout from './AppPageLayout.vue'
import HomeButton from './HomeButton.vue'
import { consumerApi } from '../api/consumer.js'
import { assetUrl, catalogMediaUrl } from '../utils/assets.js'
import { customerFacingError } from '../utils/display-labels.js'
import { goConsumerLogin, isConsumerUnauthenticated, needsConsumerLogin } from '../utils/consumer-login.js'

const giftId = ref('')
const bootLoading = ref(true)
const payload = ref(null)
const forceFail = ref(false)
const forceUnavailable = ref(false)
const claiming = ref(false)

const item = computed(() => payload.value?.item || null)
const previewNote = computed(() => payload.value?.note || '')
const canClaim = computed(() => !claiming.value && item.value?.claim_enabled === true)
const claimButtonLabel = computed(() => {
  if (needsConsumerLogin() && item.value?.claim_enabled) return '登录后领取'
  return item.value?.claim_label || '领取'
})
const fatalError = computed(() => {
  if (payload.value?.query_ok === true && item.value) return null
  const err = payload.value?.error
  if (!err && !payload.value) return null
  return {
    title: err?.title || '礼包详情加载失败',
    description: err?.description || '请稍后重试',
    retryable: err?.retryable !== false,
    code: err?.code,
  }
})

function icon(name) {
  return assetUrl(`static/gift-detail/${String(name || 'back').replace(/[^a-z0-9_-]/gi, '') || 'back'}.svg`)
}

function giftArt(item) {
  return catalogMediaUrl(item?.art || 'static/gifts/gift-red.svg')
}

async function reload() {
  bootLoading.value = true
  try {
    const data = await consumerApi.gifts.detail(giftId.value, {
      query_failed: forceFail.value ? 1 : undefined,
      unavailable: forceUnavailable.value ? 1 : undefined,
    })
    if (data?.item?.kind === 'gift_product') {
      uni.redirectTo({ url: `/pages/detail/index?id=${encodeURIComponent(data.item.product_id || data.item.id)}` })
      return
    }
    payload.value = data
  } catch (err) {
    payload.value = {
      query_ok: false,
      error: { title: '礼包详情加载失败', description: err?.message || '请稍后重试', retryable: true },
    }
  } finally {
    bootLoading.value = false
  }
}

function confirmClaim(item) {
  const label = item?.reward_kind === 'voucher' ? '消费券' : '消费值'
  const units = item?.reward_units || ''
  return new Promise((resolve) => {
    showConsumerConfirm({
      title: '确认领取礼包',
      content: `确认领取「${item?.title_display || item?.title || '礼包'}」？当前奖励规则尚未确认，未开放发放。`,
      confirmText: '确认领取',
      cancelText: '再想想',
      success: (res) => resolve(Boolean(res?.confirm)),
      fail: () => resolve(false),
    })
  })
}

async function onClaim() {
  if (claiming.value || !item.value?.id) return
  if (needsConsumerLogin()) {
    goConsumerLogin()
    return
  }
  if (!canClaim.value) {
    showConsumerToast({ title: item.value?.claim_blocked_reason || item.value?.claim_label || '暂不可领取', icon: 'none' })
    return
  }
  const confirmed = await confirmClaim(item.value)
  if (!confirmed) return
  claiming.value = true
  try {
    const key = `gift_${item.value.id}`
    const data = await consumerApi.gifts.claim(item.value.id, { idempotency_key: key })
    if (data?.credited !== true) {
      showConsumerToast({ title: '领取结果未确认，请稍后在礼包记录中核对', icon: 'none' })
      await reload()
      return
    }
    const label = data?.reward_kind_label || (data?.reward_kind === 'voucher' ? '消费券' : '消费值')
    showConsumerToast({
      title: data?.replayed || data?.already_claimed
        ? `该礼包已领取，已发放 ${data.reward_units || ''} ${label}`
        : `已到账 ${data.reward_units || ''} ${label}`,
      icon: 'none',
    })
    try {
      if (data?.reward_kind === 'voucher') await consumerApi.vouchers.account()
      else await consumerApi.contribution.account()
    } catch { /* 余额以账户页再次读取为准，领取结果仍以后端 credited 为准 */ }
    await reload()
  } catch (err) {
    if (isConsumerUnauthenticated(err)) {
      goConsumerLogin()
      return
    }
    await reload()
    if (payload.value?.item?.claimed) {
      showConsumerToast({ title: '该礼包已领取', icon: 'none' })
      return
    }
    showConsumerToast({ title: customerFacingError(err, '领取失败'), icon: 'none' })
  } finally {
    claiming.value = false
  }
}

function goBack() {
  uni.navigateBack({ fail: () => uni.redirectTo({ url: '/pages/gifts/index' }) })
}

onLoad((query) => {
  try { if (typeof uni.hideTabBar === 'function') uni.hideTabBar({ animation: false }) } catch { /* */ }
  giftId.value = String(query?.id || '').trim()
  forceFail.value = query?.demo === 'error' || query?.query_failed === '1'
  forceUnavailable.value = query?.demo === 'unavailable' || query?.unavailable === '1'
  if (!/^[1-9][0-9]{0,19}$/.test(giftId.value)) {
    payload.value = {
      query_ok: false,
      error: { title: '礼包不存在', description: '请返回礼包专区重新选择', retryable: false },
    }
    bootLoading.value = false
  }
})

onShow(() => {
  if (/^[1-9][0-9]{0,19}$/.test(giftId.value)) reload()
})
</script>

<style scoped src="./b16-detail-page.css"></style>
<style scoped>
.gift-detail-page {
  font-size: 1rem;
}
.gift-detail-media {
  height: calc(var(--or) * 220);
}
.gift-detail-art {
  width: calc(var(--or) * 180);
  height: calc(var(--or) * 164);
  display: block;
}
.gift-detail-page :deep(.b16d-title),
.gift-detail-page :deep(.b16d-heading) {
  font-size: max(calc(var(--or) * 34), 1.0625em);
}
.gift-detail-page :deep(.b16d-text) {
  font-size: max(calc(var(--or) * 28), 0.875em);
}
.gift-detail-page :deep(.b16d-note) {
  font-size: max(calc(var(--or) * 24), 0.75em);
}
.gift-detail-page :deep(.b16d-action) {
  font-size: max(calc(var(--or) * 32), 1em);
}
</style>
