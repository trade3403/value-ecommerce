<template>
  <AppPageLayout class="b16d-page" :show-tab-bar="false" :footer-visible="!!item && !fatalError">
    <template #nav>
      <AppNavBar title="大牌点餐品牌详情" :back-icon="icon('back')" manual-back @back="goBack" />
    </template>

    <view class="b16d-body">
      <AppListState v-if="bootLoading" kind="loading" title="正在加载品牌详情…" />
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
          <view class="b16d-media" :class="{ 'has-cover': !!item.cover_src }">
            <image
              v-if="item.cover_src"
              class="b16d-cover"
              :src="item.cover_src"
              mode="aspectFill"
            />
            <image v-else class="b16d-media-icon" :src="icon('document')" mode="aspectFit" aria-hidden="true" />
          </view>
          <text class="b16d-title">{{ item.name_display || item.name || '品牌名称：暂未提供' }}</text>
          <text class="b16d-text">{{ item.intro_note }}</text>
        </view>
        <view class="b16d-card">
          <text class="b16d-heading">{{ item.channel_label || '点餐' }}</text>
          <text class="b16d-text">{{ item.channel_value || '可提交点餐意向' }}</text>
          <text class="b16d-text">{{ item.channel_hint || '提交后仅登记意向，不会直接扣款。' }}</text>
        </view>
        <view class="b16d-card">
          <text class="b16d-heading">菜单</text>
          <text v-if="!(item.menu || []).length" class="b16d-text">暂无已发布菜品</text>
          <HomeButton
            v-for="row in item.menu || []"
            :key="row.public_id"
            class="b16d-menu-item"
            :class="{ 'is-selected': selectedItemId === row.public_id }"
            @click="selectedItemId = row.public_id"
          >
            <text class="b16d-list-title">{{ row.title }}</text>
            <text class="b16d-menu-price">¥{{ row.price_display }}</text>
          </HomeButton>
        </view>
        <text class="b16d-note">价格与可点菜品以本页展示为准。提交后仅登记意向，不会直接扣款。</text>
        <text v-if="previewNote" class="b16d-note">{{ previewNote }}</text>
      </template>
    </view>

    <template #footer>
      <view v-if="item" class="b16d-footer">
        <HomeButton
          class="b16d-action"
          :class="{ 'is-disabled': !item.order_enabled || ordering }"
          :disabled="!item.order_enabled || ordering"
          @click="onOrder"
        >{{ ordering ? '提交中…' : (item.order_label || '提交点餐') }}</HomeButton>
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
import { onLoad } from '@dcloudio/uni-app'
import AppListState from './AppListState.vue'
import AppNavBar from './AppNavBar.vue'
import AppPageLayout from './AppPageLayout.vue'
import HomeButton from './HomeButton.vue'
import { consumerApi } from '../api/consumer.js'
import { hasRealConsumerApi } from '../utils/consumer-api-mode.js'
import { assetUrl, catalogMediaUrl } from '../utils/assets.js'
import { customerFacingDescription } from '../utils/display-labels.js'
import { goConsumerLogin, isConsumerUnauthenticated, needsConsumerLogin } from '../utils/consumer-login.js'

const brandId = ref('')
const bootLoading = ref(true)
const payload = ref(null)
const forceFail = ref(false)
const forceUnavailable = ref(false)
const forcePartial = ref(false)
const ordering = ref(false)
const selectedItemId = ref('')

const item = computed(() => payload.value?.item || null)
const previewNote = computed(() => (payload.value?.preview ? (payload.value.note || '') : ''))
const fatalError = computed(() => {
  if (payload.value?.query_ok === true && item.value) return null
  const err = payload.value?.error
  if (!err && !payload.value) return null
  return {
    title: err?.title || '品牌详情加载失败',
    description: err?.description || '请稍后重试',
    retryable: err?.retryable !== false,
    code: err?.code,
  }
})

function icon(name) {
  return assetUrl(`static/food-brand/${String(name || 'back').replace(/[^a-z0-9_-]/gi, '') || 'back'}.svg`)
}

function brandCoverSrc(data) {
  const url = data?.cover_url || ''
  if (url) return catalogMediaUrl(url)
  const key = String(data?.cover_object_key || '')
  if (/^\/?static\/(?:home|food)\/[A-Za-z0-9._-]+\.(?:png|jpe?g|webp)$/.test(key)) {
    return catalogMediaUrl(key.startsWith('/') ? key : `/${key}`)
  }
  return ''
}

function mapFormalBrand(data) {
  if (!data || typeof data !== 'object') return null
  if (data.query_ok === true && data.item) {
    const row = data.item
    return {
      ...data,
      item: {
        ...row,
        intro_note: customerFacingDescription(row.intro_note || row.intro) || '已发布的餐饮品牌',
        cover_src: brandCoverSrc(row),
        menu: Array.isArray(row.menu) ? row.menu : [],
      },
    }
  }
  return data
}

async function reload() {
  bootLoading.value = true
  try {
    const data = await consumerApi.food.brand(brandId.value, hasRealConsumerApi()
      ? {}
      : {
        query_failed: forceFail.value ? 1 : undefined,
        unavailable: forceUnavailable.value ? 1 : undefined,
        partial: forcePartial.value ? 1 : undefined,
      })
    payload.value = hasRealConsumerApi() ? mapFormalBrand(data) : data
    const menu = payload.value?.item?.menu || []
    if (!menu.some((row) => row.public_id === selectedItemId.value)) {
      selectedItemId.value = menu[0]?.public_id || ''
    }
  } catch (err) {
    const code = err?.code || ''
    payload.value = {
      query_ok: false,
      error: {
        title: code === 'CAPABILITY_DISABLED' ? '大牌点餐尚未开放' : '品牌详情加载失败',
        description: err?.message || '请稍后重试',
        retryable: true,
        code,
      },
    }
  } finally {
    bootLoading.value = false
  }
}

function confirmOrder(content) {
  return new Promise((resolve) => {
    showConsumerConfirm({
      title: '提交点餐意向',
      content,
      confirmText: '确认提交',
      cancelText: '再想想',
      success: (res) => resolve(Boolean(res?.confirm)),
      fail: () => resolve(false),
    })
  })
}

async function onOrder() {
  if (!item.value?.order_enabled) {
    showConsumerToast({ title: item.value?.order_blocked_reason || '当前为仅浏览', icon: 'none' })
    return
  }
  if (needsConsumerLogin()) {
    goConsumerLogin()
    return
  }
  const menu = item.value.menu || []
  if (menu.length && !selectedItemId.value) {
    showConsumerToast({ title: '请先选择菜品', icon: 'none' })
    return
  }
  const chosen = menu.find((row) => row.public_id === selectedItemId.value)
  const confirmed = await confirmOrder(
    chosen
      ? `确认提交「${chosen.title}」点餐意向？不会直接扣款，待门店确认。`
      : `确认提交「${item.value.name_display || item.value.name}」点餐意向？不会直接扣款，待门店确认。`
  )
  if (!confirmed) return
  ordering.value = true
  try {
    const data = await consumerApi.food.order(brandId.value, {
      idempotency_key: `food_${Date.now().toString(36)}`,
      item_public_id: selectedItemId.value || undefined,
      quantity: 1,
    })
    showConsumerToast({ title: data?.note || '点餐意向已登记，待门店确认。', icon: 'none' })
  } catch (err) {
    if (isConsumerUnauthenticated(err)) {
      goConsumerLogin()
      return
    }
    showConsumerToast({ title: err?.message || '点餐失败', icon: 'none' })
  } finally {
    ordering.value = false
  }
}

function goBack() {
  uni.navigateBack({ fail: () => uni.redirectTo({ url: '/pages/food/index' }) })
}

onLoad((query) => {
  try { if (typeof uni.hideTabBar === 'function') uni.hideTabBar({ animation: false }) } catch { /* */ }
  brandId.value = String(query?.id || 'fixture-food-burger').trim()
  forceFail.value = query?.demo === 'error' || query?.query_failed === '1'
  forceUnavailable.value = query?.demo === 'unavailable' || query?.unavailable === '1'
  forcePartial.value = query?.demo === 'partial' || query?.partial === '1'
  reload()
})
</script>

<style scoped src="./b16-detail-page.css"></style>
