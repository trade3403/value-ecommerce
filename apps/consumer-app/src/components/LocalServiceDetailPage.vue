<template>
  <AppPageLayout class="b16d-page" :show-tab-bar="false" :footer-visible="!!item && !fatalError">
    <template #nav>
      <AppNavBar title="本地生活服务详情" :back-icon="icon('back')" manual-back @back="goBack" />
    </template>

    <view class="b16d-body">
      <AppListState v-if="bootLoading" kind="loading" title="正在加载服务详情…" />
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
          <view class="b16d-media">
            <image class="b16d-media-icon" :src="icon('document')" mode="aspectFit" aria-hidden="true" />
          </view>
          <text class="b16d-title">{{ item.title_display || item.title || '服务名称：暂未提供' }}</text>
          <text class="b16d-text">{{ item.intro_note }}</text>
        </view>
        <view class="b16d-card">
          <text class="b16d-heading">价格与条件</text>
          <text v-if="item.price_display" class="b16d-title">{{ item.price_display }}</text>
          <text class="b16d-text">{{ item.price_note }}</text>
          <text v-for="(c, idx) in item.conditions || []" :key="idx" class="b16d-text">• {{ c }}</text>
        </view>
        <text v-if="previewNote" class="b16d-note">{{ previewNote }}</text>
      </template>
    </view>

    <template #footer>
      <view v-if="item" class="b16d-footer">
        <HomeButton
          class="b16d-action"
          :class="{ 'is-disabled': !item.purchase_enabled }"
          :disabled="!item.purchase_enabled || purchasing"
          @click="onPurchase"
        >
          {{ item.purchase_label || '服务暂未开放' }}
        </HomeButton>
      </view>
    </template>
  </AppPageLayout>
</template>

<script setup>
import {showConsumerToast} from "../utils/consumer-toast.js";

import { computed, ref } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import AppListState from './AppListState.vue'
import AppNavBar from './AppNavBar.vue'
import AppPageLayout from './AppPageLayout.vue'
import HomeButton from './HomeButton.vue'
import { consumerApi } from '../api/consumer.js'
import { hasRealConsumerApi } from '../utils/consumer-api-mode.js'
import { assetUrl } from '../utils/assets.js'
import { customerFacingDescription } from '../utils/display-labels.js'

const serviceId = ref('')
const bootLoading = ref(true)
const payload = ref(null)
const forceFail = ref(false)
const forceUnavailable = ref(false)
const purchasing = ref(false)

const item = computed(() => payload.value?.item || null)
const previewNote = computed(() => (payload.value?.preview ? (payload.value.note || '') : (payload.value?.note || '')))
const fatalError = computed(() => {
  if (payload.value?.query_ok === true && item.value) return null
  const err = payload.value?.error
  if (!err && !payload.value) return null
  return {
    title: err?.title || '服务详情加载失败',
    description: err?.description || '请稍后重试',
    retryable: err?.retryable !== false,
    code: err?.code,
  }
})

function icon(name) {
  return assetUrl(`static/local-service/${String(name || 'back').replace(/[^a-z0-9_-]/gi, '') || 'back'}.svg`)
}

function mapFormalService(data) {
  if (!data || typeof data !== 'object') return null
  if (data.query_ok === true && data.item) return data
  if (!data.public_id && !data.title) return data
  return {
    query_ok: true,
    preview: false,
    note: data.location?.note
      || (data.distance_policy_confirmed ? '定位可选：未授权前不计算距离。' : '定位关闭：不展示距离。'),
    item: {
      title: data.title,
      title_display: data.title,
      intro_note: customerFacingDescription(data.description) || '本地生活服务',
      price_display: data.price_display ? `¥${data.price_display}` : '',
      price_note: data.action?.available
        ? (data.action?.trade_mode === 'book' ? '可提交预约' : '可购买或下单')
        : (data.action?.blocked_reason || '当前仅可浏览'),
      conditions: [
        data.has_coordinates ? '' : '暂不显示距离',
        data.action?.available ? '可按页面提示操作' : (data.action?.blocked_reason || ''),
      ].filter(Boolean),
      purchase_enabled: !!data.action?.available,
      purchase_label: data.action?.label || '服务暂未开放',
      purchase_blocked_reason: data.action?.blocked_reason || '',
      distance_m: data.distance_m,
      raw: data,
    },
  }
}

async function reload() {
  bootLoading.value = true
  try {
    const data = await consumerApi.localLife.serviceDetail(serviceId.value, hasRealConsumerApi()
      ? {}
      : {
        query_failed: forceFail.value ? 1 : undefined,
        unavailable: forceUnavailable.value ? 1 : undefined,
      })
    payload.value = hasRealConsumerApi() ? mapFormalService(data) : data
  } catch (err) {
    const code = err?.code || ''
    payload.value = {
      query_ok: false,
      error: {
        title: code === 'CAPABILITY_DISABLED' ? '本地生活尚未开放' : '服务详情加载失败',
        description: err?.message || '请稍后重试',
        retryable: true,
        code,
      },
    }
  } finally {
    bootLoading.value = false
  }
}

async function onPurchase() {
  if (!item.value?.purchase_enabled) {
    showConsumerToast({ title: item.value?.purchase_blocked_reason || '服务暂未开放', icon: 'none' })
    return
  }
  purchasing.value = true
  try {
    const key = `ll_book_${serviceId.value}_${Date.now().toString(36)}`
    const data = await consumerApi.localLife.book(serviceId.value, { idempotency_key: key })
    showConsumerToast({ title: data?.note || '已登记', icon: 'none' })
  } catch (err) {
    showConsumerToast({ title: err?.message || '操作失败', icon: 'none' })
  } finally {
    purchasing.value = false
  }
}

function goBack() {
  uni.navigateBack({ fail: () => uni.redirectTo({ url: '/pages/local-life/index' }) })
}

onLoad((query) => {
  try { if (typeof uni.hideTabBar === 'function') uni.hideTabBar({ animation: false }) } catch { /* */ }
  serviceId.value = String(query?.id || 'fixture-local-food').trim()
  forceFail.value = query?.demo === 'error' || query?.query_failed === '1'
  forceUnavailable.value = query?.demo === 'unavailable' || query?.unavailable === '1'
  reload()
})
</script>

<style scoped src="./b16-detail-page.css"></style>
