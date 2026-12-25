<template>
  <AppPageLayout class="vc-page" :show-tab-bar="false" @reach-bottom="loadMore">
    <template #nav>
      <view class="vc-hero">
        <view class="vc-wave" aria-hidden="true" />
        <view class="vc-wave second" aria-hidden="true" />
        <AppNavBar
          title="我的消费券"
          manual-back
          :back-icon="assetUrl('static/vouchers/back.svg')"
          @back="back"
        />
        <image
          class="vc-ticket-art"
          :src="assetUrl('static/vouchers/hero-ticket.svg')"
          mode="aspectFit"
        />
      </view>
    </template>

    <template #sticky>
      <view class="vc-tabs">
        <HomeButton
          v-for="tab in tabs"
          :key="tab.id"
          class="vc-tab"
          :class="{ active: activeTab === tab.id }"
          @click="switchTab(tab.id)"
        >
          {{ tab.label_with_count || tab.label }}
        </HomeButton>
      </view>
    </template>

    <view class="vc-scroll-inner">
      <view v-if="accountBalance != null" class="vc-summary">
        <view class="vc-summary-main">
          <text class="vc-summary-label">可用消费券</text>
          <view class="vc-summary-value">
            <text class="vc-summary-number">{{ accountBalance }}</text>
            <text class="vc-summary-unit">消费券</text>
          </view>
        </view>
        <view class="vc-summary-side">
          <text class="vc-summary-meta">今日券价</text>
          <text class="vc-summary-price">{{ dailyPrice || '暂无' }}</text>
        </view>
      </view>

      <view v-if="accountBalance != null" class="vc-actions">
        <HomeButton class="vc-action" :disabled="busy" @click="releaseVoucher">从消费值释放</HomeButton>
        <HomeButton
          class="vc-action vc-action-secondary"
          :class="{ 'is-disabled': !canRedeem }"
          :disabled="!canRedeem || busy"
          @click="redeemOne"
        >核销 1 消费券</HomeButton>
      </view>

      <AppListState
        v-if="loading && !vouchers.length"
        kind="loading"
        title="正在读取消费券…"
      />
      <AppListState
        v-else-if="error"
        :kind="needLogin ? 'unauthorized' : 'error'"
        :title="error"
        :action-label="needLogin ? '立即登录' : '重试'"
        @action="needLogin ? goLogin() : reload()"
      />
      <AppListState
        v-else-if="!vouchers.length"
        kind="empty"
        :title="emptyTitle"
        :description="emptyDescription"
      />
      <view v-else class="vc-list">
        <HomeButton
          v-for="item in vouchers"
          :key="item.public_id"
          class="vc-card"
          :class="{ 'is-muted': item.status !== 'released' }"
          @click="openDetail(item)"
        >
          <view class="vc-amount">
            <view class="vc-amount-value">
              <text class="vc-number">{{ item.display_amount || item.amount }}</text>
            </view>
            <text class="vc-amount-label">{{ item.amount_label || '消费券' }}</text>
          </view>

          <view class="vc-content">
            <text class="vc-title">{{ item.title }}</text>
            <text class="vc-condition">{{ item.condition_label }}</text>
            <text class="vc-expiry">{{ item.expiry_label }}</text>
          </view>
        </HomeButton>
      </view>

      <AppListState v-if="loadingMore" kind="more" title="加载中…" />
      <AppListState v-else-if="!truncated && vouchers.length" kind="end" title="没有更多了" />

      <view v-if="footerNote" class="vc-foot-note">
        <image
          class="vc-notice-icon"
          :src="assetUrl('static/vouchers/info.svg')"
          mode="aspectFit"
        />
        <text class="vc-notice-text">{{ footerNote }}</text>
      </view>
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
import { consumerApi } from '../api/consumer.js'
import { assetUrl } from '../utils/assets.js'
import { customerFacingError, mapVoucherIntent } from '../utils/display-labels.js'
import { goConsumerLogin, isConsumerUnauthenticated, needsConsumerLogin } from '../utils/consumer-login.js'

const DEFAULT_TABS = [
  { id: 'available', label: '券记录', count: 0, label_with_count: '券记录' },
  { id: 'used', label: '已使用', count: 0, label_with_count: '已使用' },
  { id: 'expired', label: '已失效', count: 0, label_with_count: '已失效' },
]

const tabs = ref(DEFAULT_TABS.map((tab) => ({ ...tab })))
const activeTab = ref('available')
const vouchers = ref([])
const loading = ref(false)
const loadingMore = ref(false)
const error = ref('')
const needLogin = ref(false)
let loginRedirected = false
const page = ref(1)
const truncated = ref(false)
const footerNote = ref('')
const accountBalance = ref(null)
const dailyPrice = ref('')
const redeemable = ref(false)
const busy = ref(false)
const pageSize = 20
let requestSeq = 0

const canRedeem = computed(() => redeemable.value && Number(accountBalance.value || 0) > 0)
const emptyTitle = computed(() => {
  if (activeTab.value === 'used') return '暂无已使用明细'
  if (activeTab.value === 'expired') return '暂无已失效明细'
  return '暂无消费券记录'
})
const emptyDescription = computed(() => {
  if (activeTab.value === 'used') return '核销会减少账户余额，已使用明细暂不能按张查询。'
  if (activeTab.value === 'expired') return '当前没有按张失效的消费券记录。'
  return '领取礼包或从消费值释放后，记录会显示在这里。'
})

function goLogin() {
  goConsumerLogin()
}

onShow(() => {
  reload()
})

async function fetchPage(nextPage, { append = false } = {}) {
  const seq = ++requestSeq
  if (append) loadingMore.value = true
  else loading.value = true
  if (!append) error.value = ''
  if (!append) needLogin.value = false

  try {
    if (needsConsumerLogin()) {
      if (seq !== requestSeq) return
      vouchers.value = []
      needLogin.value = true
      error.value = '请先登录后查看消费券。'
      if (!loginRedirected) {
        loginRedirected = true
        goConsumerLogin()
      }
      return
    }
    loginRedirected = false
    if (!append) {
      try {
        const account = await consumerApi.vouchers.account()
        accountBalance.value = String(account?.balance_units ?? '0')
        redeemable.value = account?.redeemable === true
      } catch {
        accountBalance.value = null
        redeemable.value = false
      }
      try {
        const price = await consumerApi.vouchers.dailyPrice()
        dailyPrice.value = price?.price ? String(price.price) : ''
      } catch {
        dailyPrice.value = ''
      }
    }
    if (activeTab.value !== 'available') {
      if (seq !== requestSeq) return
      vouchers.value = []
      tabs.value = DEFAULT_TABS.map((tab) => ({ ...tab }))
      truncated.value = false
      footerNote.value = '消费券余额以页面显示为准。'
      return
    }
    const data = await consumerApi.vouchers.intents({
      page: nextPage,
      page_size: pageSize,
      sort: 'newest',
    })
    if (seq !== requestSeq) return
    if (!data || !Array.isArray(data.items)) {
      throw new Error('消费券响应格式无法识别。')
    }
    const draftTotal = Number(data.total) || 0
    tabs.value = [
      { id: 'available', label: '券记录', count: draftTotal, label_with_count: `券记录(${draftTotal})` },
      { id: 'used', label: '已使用', count: 0, label_with_count: '已使用' },
      { id: 'expired', label: '已失效', count: 0, label_with_count: '已失效' },
    ]
    const mapped = data.items.map(mapVoucherIntent).filter((item) => item.public_id)
    vouchers.value = append ? vouchers.value.concat(mapped) : mapped
    page.value = Number(data.page) || nextPage
    truncated.value = draftTotal > vouchers.value.length
    footerNote.value = '消费券余额以页面显示为准。下单是否用券，以支付结算结果为准。'
  } catch (err) {
    if (seq !== requestSeq) return
    if (!append) {
      vouchers.value = []
      if (isConsumerUnauthenticated(err)) {
        needLogin.value = true
        error.value = '请先登录后查看消费券。'
        if (!loginRedirected) {
          loginRedirected = true
          goConsumerLogin()
        }
        return
      }
      error.value = err?.status === 404 || err?.status === 503
        ? '消费券暂不可用。'
        : customerFacingError(err, '暂时无法读取消费券。')
    } else {
      toast(customerFacingError(err, '加载更多失败'))
    }
  } finally {
    if (seq === requestSeq) {
      loading.value = false
      loadingMore.value = false
    }
  }
}

async function releaseVoucher() {
  if (busy.value) return
  busy.value = true
  try {
    const data = await consumerApi.vouchers.release({
      idempotency_key: `vrel_${Date.now().toString(36)}`,
    })
    toast(data?.released ? `已释放 ${data.units} 消费券` : '释放完成')
    await reload()
  } catch (err) {
    toast(customerFacingError(err, '释放失败'))
  } finally {
    busy.value = false
  }
}

async function redeemOne() {
  if (!canRedeem.value || busy.value) return
  busy.value = true
  try {
    const data = await consumerApi.vouchers.redeem({
      idempotency_key: `vred_${Date.now().toString(36)}`,
      units: 1,
    })
    toast(data?.redeemed ? `已核销，剩余 ${data.after_units}` : '核销完成')
    await reload()
  } catch (err) {
    toast(customerFacingError(err, '核销失败'))
  } finally {
    busy.value = false
  }
}

function reload() {
  page.value = 1
  truncated.value = false
  return fetchPage(1, { append: false })
}

function switchTab(tabId) {
  if (activeTab.value === tabId) return
  activeTab.value = tabId
  reload()
}

function loadMore() {
  if (loading.value || loadingMore.value || !truncated.value) return
  fetchPage(page.value + 1, { append: true })
}

function openDetail(item) {
  const id = item?.public_id
  if (!id) return
  uni.navigateTo({
    url: `/pages/coupon/index?id=${encodeURIComponent(id)}`,
    fail: () => toast('消费券详情暂时打不开'),
  })
}

function back() {
  uni.navigateBack({ fail: () => uni.reLaunch({ url: '/pages/contribution/index' }) })
}

function toast(title) {
  showConsumerToast({ title, icon: 'none' })
}
</script>

<style scoped src="./my-vouchers-page.css"></style>
