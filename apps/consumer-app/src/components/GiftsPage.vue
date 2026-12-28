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
          <text class="gf-banner-title">精选商品礼包</text>
          <text class="gf-banner-sub">品质好物 · 精选组合</text>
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
        <view class="gf-footer gf-quick-actions">
          <HomeButton class="gf-records gf-member-entry"
            @click="openMemberGift">
            <view class="gf-entry-copy">
              <text class="gf-entry-title">会员大礼包</text>
              <text class="gf-entry-sub">查看达标进度</text>
            </view>
            <text class="gf-entry-arrow">›</text>
          </HomeButton>
          <HomeButton class="gf-records"
            @click="openRecords">
            <view class="gf-entry-copy">
              <text class="gf-entry-title">历史礼包记录</text>
              <text class="gf-entry-sub">查询领取明细</text>
            </view>
            <text class="gf-entry-arrow">›</text>
          </HomeButton>
        </view>

        <view class="gf-section">
          <view>
            <text class="gf-section-title">精选礼包</text>
            <text class="gf-section-sub">商城商品 · 真实交易</text>
          </view>
          <text v-if="!catalogLoading && !catalogError"
            class="gf-count">共 {{ total }} 件</text>
        </view>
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
          v-if="!realApi"
          kind="error"
          title="礼包目录暂不可用"
          description="当前环境未接通正式礼包接口，不会展示演示礼包。"
        />
        <AppListState
          v-else-if="catalogLoading"
          kind="loading"
          title="正在读取礼包目录…"
        />
        <AppListState
          v-else-if="catalogError"
          kind="error"
          title="礼包目录加载失败"
          :description="catalogError"
          action-label="重试"
          @action="loadCatalog"
        />
        <AppListState
          v-else-if="!visibleGifts.length"
          kind="empty"
          title="暂无已上架礼包商品"
          description="更多精选商品礼包，敬请期待。"
        />
        <view v-else class="gf-list">
          <HomeButton
            v-for="item in visibleGifts"
            :key="item.id"
            class="gf-card"
            :aria-label="(item.title || '礼包') + '，' + giftStatusText(item)"
            @click="openDetail(item)"
          >
            <view class="gf-picture">
              <image
                v-if="item.cover_url"
                class="gf-picture-img"
                :src="giftArt(item)"
                mode="aspectFill"
              />
              <text v-else class="gf-no-image">
                暂无商品图片
              </text>
              <text class="gf-product-tag">精选礼包</text>
            </view>
            <view class="gf-copy">
              <text class="gf-title">{{ item.title }}</text>
              <text v-if="item.subtitle &&
          item.subtitle !== priceText(item)"
          class="gf-subtitle">{{ item.subtitle }}</text>
        <view class="gf-price-line">
          <text class="gf-price">{{ priceText(item) }}</text>
          <text v-if="item.list_price &&
            Number(item.list_price)>Number(item.min_price)"
            class="gf-original-price">
            ¥{{ item.list_price }}
          </text>
        </view>
              <text v-if="item.pack_items?.length"
          class="gf-status">
          包含 {{ item.pack_items.length }} 类商品
        </text>
              <text class="gf-detail">查看详情 ›</text>
            </view>
          </HomeButton>
        </view>

        <view v-if="realApi && !catalogError &&
          !catalogLoading && total > pageSize"
          class="gf-pagination">
          <HomeButton
            class="gf-page-button"
            :disabled="page <= 1"
            @click="changePage(-1)">
            上一页
          </HomeButton>
          <text class="gf-page-number">
            {{ page }} / {{ Math.ceil(total / pageSize) }}
          </text>
          <HomeButton
            class="gf-page-button"
            :disabled="!hasMore"
            @click="changePage(1)">
            下一页
          </HomeButton>
        </view>

        <text v-if="realApi && visibleGifts.length"
          class="gf-demo-note">
          商品价格及消费权益以实际订单和平台规则为准。
        </text>
    </view>


  </AppPageLayout>
</template>

<script setup>
import {showConsumerToast} from "../utils/consumer-toast.js";

import { computed, ref } from 'vue'
import { onShow } from '@dcloudio/uni-app'
import AppListState from './AppListState.vue'
import AppNavBar from './AppNavBar.vue'
import AppPageLayout from './AppPageLayout.vue'
import HomeButton from './HomeButton.vue'
import { assetUrl, catalogMediaUrl } from '../utils/assets.js'
import { consumerApi } from '../api/consumer.js'
import { hasRealConsumerApi } from '../utils/consumer-api-mode.js'
import { goConsumerLogin, needsConsumerLogin } from '../utils/consumer-login.js'
import { openTabPage } from '../utils/tab.js'

const tabs = [
  { id: 'all', label: '全部' },
]

const activeTab = ref('all')
const realApi = hasRealConsumerApi()
const catalogLoading = ref(false)
const catalogError = ref('')
const catalogNote = ref('')
const gifts = ref([])
const page = ref(1)
const pageSize = 20
const total = ref(0)
const hasMore = ref(false)
let requestSequence = 0

onShow(() => {
  loadCatalog()
})

async function loadCatalog() {
  const sequence = ++requestSequence
  if (!realApi) {
    gifts.value = []
    catalogError.value = ''
    return
  }
  catalogLoading.value = true
  catalogError.value = ''
  try {
    const data = await consumerApi.gifts.list({
      page: page.value,
      page_size: pageSize
    })

    if (sequence !== requestSequence) return

    if (!Array.isArray(data?.items) ||
        !Number.isSafeInteger(Number(data.total)) ||
        Number(data.total) < 0) {
      throw new Error('礼包目录数据格式异常')
    }

    total.value = Number(data.total)
    hasMore.value = data.has_more === true

    const lastPage = Math.max(
      1, Math.ceil(total.value / pageSize)
    )

    if (page.value > lastPage) {
      page.value = lastPage
      return loadCatalog()
    }
    gifts.value = data.items.filter(
      item => item?.kind === 'gift_product' &&
        item.product_id
    )
    catalogNote.value = data?.note || '礼包专区展示已关联的商城商品。奖励比例确认前购买不会额外发放礼包消费值。'
  } catch (err) {
    if (sequence !== requestSequence) return
    catalogError.value = err?.message || '请稍后重试'
    gifts.value = []
    total.value = 0
    hasMore.value = false
  } finally {
    if (sequence === requestSequence) {
      catalogLoading.value = false
    }
  }
}

const visibleGifts = computed(() => gifts.value)

function changePage(delta) {
  if (catalogLoading.value) return
  if (delta < 0 && page.value <= 1) return
  if (delta > 0 && !hasMore.value) return
  page.value += delta
  loadCatalog()
}

function giftArt(item) {
  return catalogMediaUrl(item?.cover_url || '')
}

function priceText(item) {
  if (item?.min_price !== null &&
      item?.min_price !== undefined &&
      item?.min_price !== '') {
    return `¥${item.min_price}`
  }
  return '暂无报价'
}

function giftStatusText(item) {
  if (item?.kind === 'gift_product') return '查看商品详情'
  if (item?.claimed) return '已领取'
  if (!item?.claim_enabled) return item?.claim_blocked_reason || item?.claim_label || '暂不可领取'
  if (needsConsumerLogin()) return '登录后查看记录'
  return item?.eligibility || '暂不可领取'
}

function openDetail(item) {
  if (!item?.id) return
  if (item.kind === 'gift_product' || item.product_id) {
    uni.navigateTo({
      url: `/pages/detail/index?id=${encodeURIComponent(item.product_id || item.id)}`,
      fail: () => showConsumerToast({ title: '礼包详情尚未接通', icon: 'none' }),
    })
    return
  }
  uni.navigateTo({
    url: `/pages/gift-detail/index?id=${encodeURIComponent(item.id)}`,
    fail: () => showConsumerToast({ title: '礼包详情尚未接通', icon: 'none' }),
  })
}

function openMemberGift() {
  if (needsConsumerLogin()) {
    goConsumerLogin()
    return
  }
  uni.navigateTo({
    url: '/pages/member-gift/index',
    fail: () => showConsumerToast({ title: '会员大礼包进度尚未接通', icon: 'none' }),
  })
}

function openRecords() {
  if (needsConsumerLogin()) {
    goConsumerLogin()
    return
  }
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
