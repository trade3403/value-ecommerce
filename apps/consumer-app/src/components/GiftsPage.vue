<template>
  <AppPageLayout class="gf-page" :show-tab-bar="false">
    <template #nav>
    <view class="gf-chrome">
      <AppNavBar
        title="礼包专区"
        manual-back
        :back-icon="assetUrl('static/gifts/back.svg')"
        @back="back"
      />

      <view class="gf-banner">
        <view class="gf-wave" aria-hidden="true" />
        <view class="gf-banner-copy">
          <text class="gf-banner-title">礼包专区</text>
          <text class="gf-banner-sub">优选礼包 · 精心呈现</text>
        </view>
        <image
          class="gf-banner-art"
          :src="assetUrl('static/gifts/gift-banner.svg')"
          mode="aspectFit"
          aria-hidden="true"
        />
      </view>
    </view>
    </template>

    <view class="gf-body">
        <view class="gf-tabs">
          <HomeButton
            v-for="tab in tabs"
            :key="tab.id"
            class="gf-tab"
            :class="{ active: activeTab === tab.id }"
            @click="activeTab = tab.id"
          >
            {{ tab.label }}
          </HomeButton>
        </view>

        <AppListState
          v-if="realApi && catalogLoading"
          kind="loading"
          title="正在读取礼包目录…"
        />
        <AppListState
          v-else-if="realApi && catalogError"
          kind="error"
          title="礼包目录加载失败"
          :description="catalogError"
          action-label="重试"
          @action="loadCatalog"
        />
        <AppListState
          v-else-if="realApi && !visibleGifts.length"
          kind="empty"
          title="暂无可领礼包"
          :description="catalogNote || '当前没有可展示的礼包。'"
        />
        <view v-else-if="visibleGifts.length" class="gf-list">
          <HomeButton
            v-for="item in visibleGifts"
            :key="item.id"
            class="gf-card"
            :class="{ 'is-selected': String(item.id) === String(selectedId) }"
            :aria-pressed="String(item.id) === String(selectedId) ? 'true' : 'false'"
            @click="selectGift(item)"
          >
            <view class="gf-picture">
              <image
                class="gf-picture-img"
                :src="assetUrl(item.art || 'static/gifts/gift-red.svg')"
                mode="aspectFit"
              />
            </view>
            <view class="gf-copy">
              <text class="gf-title">{{ item.title }}</text>
              <text class="gf-subtitle">{{ item.subtitle || item.eligibility || '' }}</text>
              <text class="gf-detail" @click.stop="openDetail(item)">查看详情</text>
            </view>
          </HomeButton>
        </view>

        <text v-if="!realApi" class="gf-demo-note">以上为界面演示样例，非正式可领活动；领取入口保持关闭。</text>
        <text v-else-if="catalogNote" class="gf-demo-note">{{ catalogNote }}</text>

        <text v-if="visibleGifts.length && !selectedGift" class="gf-select-hint">请先选择一个礼包</text>
        <HomeButton
          class="gf-claim"
          :class="{ 'is-ready': canClaimSelected }"
          :disabled="!canClaimSelected"
          :aria-disabled="canClaimSelected ? 'false' : 'true'"
          @click="claimSelected"
        >
          {{ claimButtonLabel }}
        </HomeButton>

        <HomeButton class="gf-records" @click="openRecords">
          我的礼包记录 ›
        </HomeButton>
    </view>
  </AppPageLayout>
</template>

<script setup>
import {showConsumerToast} from "../utils/consumer-toast.js";

import { computed, onMounted, ref } from 'vue'
import AppListState from './AppListState.vue'
import AppNavBar from './AppNavBar.vue'
import AppPageLayout from './AppPageLayout.vue'
import HomeButton from './HomeButton.vue'
import { assetUrl } from '../utils/assets.js'
import { consumerApi } from '../api/consumer.js'
import { hasRealConsumerApi } from '../utils/consumer-api-mode.js'
import { customerFacingError } from '../utils/display-labels.js'
import { openTabPage } from '../utils/tab.js'

const tabs = [
  { id: 'all', label: '全部' },
  { id: 'new', label: '新人' },
  { id: 'vip', label: '会员' },
]

const demoGifts = [
  {
    id: 'gift-demo-fresh',
    title: '生鲜尝鲜礼包',
    subtitle: '含苹果示例 · 演示预览',
    art: 'static/gifts/gift-cream.svg',
    category: 'new',
  },
  {
    id: 'gift-demo-daily',
    title: '日用清洁礼包',
    subtitle: '洗衣液示例 · 演示预览',
    art: 'static/gifts/gift-red.svg',
    category: 'vip',
  },
  {
    id: 'gift-demo-home',
    title: '居家舒适礼包',
    subtitle: '毛巾示例 · 演示预览',
    art: 'static/gifts/gift-cream.svg',
    category: 'all',
  },
]

const activeTab = ref('all')
const realApi = hasRealConsumerApi()
const catalogLoading = ref(false)
const catalogError = ref('')
const catalogNote = ref('')
const claimEnabled = ref(false)
const gifts = ref([])
const selectedId = ref('')
const claiming = ref(false)

onMounted(() => {
  loadCatalog()
})

async function loadCatalog() {
  if (!realApi) return
  catalogLoading.value = true
  catalogError.value = ''
  try {
    const data = await consumerApi.gifts.list()
    gifts.value = Array.isArray(data?.items) ? data.items : []
    catalogNote.value = /后台|单位/.test(String(data?.note || ''))
      ? '礼包领取后发放消费值或消费券。'
      : (data?.note || '')
    claimEnabled.value = data?.claim_enabled === true
    if (selectedId.value && !gifts.value.some((g) => String(g.id) === String(selectedId.value))) {
      selectedId.value = ''
    }
  } catch (err) {
    catalogError.value = err?.message || '请稍后重试'
    gifts.value = []
  } finally {
    catalogLoading.value = false
  }
}

const visibleGifts = computed(() => {
  if (realApi) {
    if (activeTab.value === 'all') return gifts.value
    return gifts.value.filter((item) => (item.category || 'all') === activeTab.value || (item.category || 'all') === 'all')
  }
  if (activeTab.value === 'all') return demoGifts
  return demoGifts.filter((item) => item.category === activeTab.value || item.category === 'all')
})

const selectedGift = computed(() => visibleGifts.value.find((g) => String(g.id) === String(selectedId.value)) || null)
const canClaimSelected = computed(() => (
  realApi && !claiming.value && claimEnabled.value && selectedGift.value?.claim_enabled === true
))
const claimButtonLabel = computed(() => {
  if (!realApi) return '演示预览 · 领取未开放'
  if (claiming.value) return '领取中…'
  if (!selectedGift.value) return '请先选择礼包'
  if (!claimEnabled.value) return '领取未开放'
  if (selectedGift.value.claimed) return '已领取'
  return selectedGift.value.claim_label || '领取消费值'
})

function selectGift(item) {
  if (!item?.id) return
  selectedId.value = item.id
}

function openDetail(item) {
  if (!item?.id) return
  selectedId.value = item.id
  uni.navigateTo({
    url: `/pages/gift-detail/index?id=${encodeURIComponent(item.id)}`,
    fail: () => showConsumerToast({ title: '礼包详情尚未接通', icon: 'none' }),
  })
}

async function claimSelected() {
  if (!canClaimSelected.value || !selectedGift.value) return
  claiming.value = true
  try {
    const key = `gift_${selectedGift.value.id}_${Date.now().toString(36)}`
    const data = await consumerApi.gifts.claim(selectedGift.value.id, { idempotency_key: key })
    showConsumerToast({
      title: data?.credited ? `已到账 ${data.reward_units || ''} 消费值` : '领取完成',
      icon: 'none',
    })
    await loadCatalog()
  } catch (err) {
    showConsumerToast({ title: customerFacingError(err, '领取失败'), icon: 'none' })
  } finally {
    claiming.value = false
  }
}

function openRecords() {
  uni.navigateTo({
    url: '/pages/gift-records/index',
    fail: () => showConsumerToast({ title: '礼包记录尚未接通', icon: 'none' }),
  })
}

function back() {
  uni.navigateBack({ fail: () => openTabPage('/pages/home/index') })
}
</script>

<style scoped src="./gifts-page.css"></style>
