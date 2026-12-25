<template>
  <AppPageLayout class="mine-page" :class="{ 'mine-guest': !authLoggedIn }" show-tab-bar tab-current="mine">
    <view class="mine-hero">
      <image class="mine-hero-bg" :src="assetUrl('static/mine-v2/header.svg')" mode="scaleToFill" aria-hidden="true" />
      <view class="mine-top">
        <view class="mine-brand">
          <image
            class="mine-brand-logo"
            :src="assetUrl('static/home/brand-logo.png')"
            mode="aspectFit"
            aria-hidden="true"
          />
          <view class="mine-brand-copy">
            <text class="mine-brand-title">价值电商</text>
            <text class="mine-brand-sub">消费创造价值·让生活更美好</text>
          </view>
        </view>
        <view class="mine-top-actions">
          <HomeButton class="mine-icon-btn" aria-label="设置" @click="go('/pages/settings/index')">
            <view class="mine-top-glyph"><image class="mine-svg-icon"
          :src="assetUrl('static/mine-icons-v3/settings-white.svg')"
          mode="aspectFit" aria-hidden="true" /></view>
          </HomeButton>
          <HomeButton class="mine-icon-btn" aria-label="消息" @click="go('/pages/messages/index')">
            <view class="mine-top-glyph"><image class="mine-svg-icon"
          :src="assetUrl('static/mine-icons-v3/bell-white.svg')"
          mode="aspectFit" aria-hidden="true" /></view>
          </HomeButton>
        </view>
      </view>

      <view class="mine-user-row">
        <view class="mine-avatar" @click="goProfileOrAccount">
          <image :src="avatarSrc" mode="aspectFill" />
        </view>
        <HomeButton class="mine-user-meta" @click="goProfileOrAccount">
          <text class="mine-user-name">{{ displayName }}</text>
          <text class="mine-user-hint">{{ displayHint }}</text>
        </HomeButton>
        <HomeButton
          v-if="!authLoggedIn"
          class="mine-login-btn"
          @click="go('/pages/account/index')"
        >
          立即登录
        </HomeButton>
        <HomeButton v-else class="mine-login-btn" @click="goProfileOrAccount">个人资料 ›</HomeButton>
      </view>
    </view>

    <view class="mine-main">
      <view class="mine-asset-card">
        <HomeButton class="mine-asset-item" @click="openAccount('我的消费值')">
          <image class="mine-asset-icon" :src="assetUrl('static/mine-v2/coins.png')" mode="aspectFit" aria-hidden="true" />
          <view class="mine-asset-copy">
            <text class="mine-asset-label">我的消费值</text>
            <text class="mine-asset-value" :class="{ 'is-text': !/^[-0-9.,]+$/.test(contributionLabel) }">{{ authLoggedIn ? contributionLabel : '--' }}</text>
            <text v-if="!authLoggedIn"
              class="mine-guest-asset-hint">登录后查看</text>
          </view>
          <view class="mine-asset-chevron"><image class="mine-svg-icon"
          :src="assetUrl('static/mine-icons-v3/next.svg')"
          mode="aspectFit" aria-hidden="true" /></view>
        </HomeButton>
        <HomeButton class="mine-asset-item" @click="openAccount('可用消费券')">
          <image class="mine-asset-icon" :src="assetUrl('static/mine-v2/voucher.png')" mode="aspectFit" aria-hidden="true" />
          <view class="mine-asset-copy">
            <text class="mine-asset-label">可用消费券</text>
            <text class="mine-asset-value" :class="{ 'is-text': !/^[-0-9.,]+$/.test(voucherLabel) }">{{ authLoggedIn ? voucherLabel : '--' }}</text>
            <text v-if="!authLoggedIn"
              class="mine-guest-asset-hint">登录后查看</text>
          </view>
          <view class="mine-asset-chevron"><image class="mine-svg-icon"
          :src="assetUrl('static/mine-icons-v3/next.svg')"
          mode="aspectFit" aria-hidden="true" /></view>
        </HomeButton>
      </view>

      <view class="mine-order-card">
        <view class="mine-order-head">
          <text class="mine-order-title">我的订单</text>
          <HomeButton class="mine-order-all" @click="goOrders()">全部订单 ›</HomeButton>
        </view>
        <view class="mine-order-grid">
          <HomeButton
            v-for="item in orderEntries"
            :key="item.label"
            class="mine-order-item"
            @click="openOrderEntry(item)"
          >
            <view class="mine-order-icon"><image class="mine-svg-icon"
          :src="assetUrl('static/mine-icons-v3/' + (item.label === '交易记录' ? 'transaction' : item.icon) + '.svg')"
          mode="aspectFit" aria-hidden="true" /></view>
            <text class="mine-order-label">{{ item.label }}</text>
          </HomeButton>
        </view>
      </view>

      <view v-for="(group, index) in menuGroups" :key="index" class="mine-menu-card">
        <HomeButton
          v-for="item in group"
          :key="item.label"
          class="mine-menu-row"
          @click="openMenu(item)"
        >
          <view class="mine-menu-icon"><image class="mine-svg-icon"
          :src="assetUrl('static/mine-icons-v3/' + (item.label === '交易记录' ? 'transaction' : item.icon) + '.svg')"
          mode="aspectFit" aria-hidden="true" /></view>
          <text class="mine-menu-label">{{ item.label }}</text>
          <view class="mine-menu-chevron"><image class="mine-svg-icon"
          :src="assetUrl('static/mine-icons-v3/next.svg')"
          mode="aspectFit" aria-hidden="true" /></view>
        </HomeButton>
      </view>
      <view v-if="authLoggedIn" class="mine-logout-card">
        <HomeButton class="mine-logout-btn"
          aria-label="退出登录"
          @click="confirmMineLogout">
          <image class="mine-logout-icon"
            :src="assetUrl('static/mine-icons-v3/logout.svg')"
            mode="aspectFit" aria-hidden="true" />
          <text class="mine-logout-label">退出登录</text>
        </HomeButton>
      </view>
    </view>
  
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
}=useConsumerConfirm()


import { computed, ref } from 'vue'
import { onShow } from '@dcloudio/uni-app'
import AppPageLayout from './AppPageLayout.vue'
import HomeButton from './HomeButton.vue'
import HomeIcon from './HomeIcon.vue'
import { consumerApi } from '../api/consumer.js'
import { clearConsumerToken, getConsumerToken, isConsumerApiConfigured } from '../api/client.js'
import { assetUrl, catalogMediaUrl } from '../utils/assets.js'
import { maskAccount } from '../utils/display-labels.js'

const authLoggedIn = ref(false)
const authMessage = ref('登录后享受更多服务 ›')
const profileNickname = ref('')
const profileLogin = ref('')
const profileAvatarUrl = ref('')
const contributionLabel = ref('查看')
const voucherLabel = ref('查看')

const orderEntries = [
  { label: '待付款', icon: 'order-pay', status: 'pending_payment' },
  { label: '待发货', icon: 'order-ship', status: 'pending_shipment' },
  { label: '待收货', icon: 'order-receive', status: 'pending_receipt' },
  { label: '待评价', icon: 'order-review', status: 'pending_review' },
  { label: '退款/售后', icon: 'order-after', path: '/pages/after-sales-records/index', afterSales: true },
]

const menu = [
  { label: '我的收藏', icon: 'heart', path: '/pages/favorites/index' },
  { label: '浏览记录', icon: 'history', path: '/pages/browsing-history/index' },
  { label: '收货地址', icon: 'location', path: '/pages/addresses/index' },
  { label: '会员记录', icon: 'user', path: '/pages/membership/index' },
  { label: '发票申请', icon: 'clip', path: '/pages/invoices/index' },
  { label: '支付记录', icon: 'order-pay', path: '/pages/payment-observations/index' },
  { label: '交易记录', icon: 'order-pay', path: '/pages/transaction-records/index' },
  { label: '商家入驻', icon: 'store', path: '/pages/merchant-join/index' },
  { label: '客服中心', icon: 'headset', path: '/pages/support/index' },
  { label: '帮助与反馈', icon: 'help', path: '/pages/faq/index' },
]

const menuGroups = computed(() => {
  const groups = [[], [], []]
  for (const item of menu) {
    const index = ['我的收藏','浏览记录','收货地址'].includes(item.label) ? 0
      : ['会员记录','发票申请','支付记录','交易记录'].includes(item.label) ? 1 : 2
    groups[index].push(item)
  }
  groups[2].push({ label: '账户设置', icon: 'user', path: '/pages/settings/index' })
  return groups.filter(group => group.length)
})

const displayName = computed(() => {
  if (!authLoggedIn.value) return '您好，欢迎登录'
  if (profileNickname.value) return profileNickname.value
  return '消费者账号已登录'
})
const displayHint = computed(() => {
  if (!authLoggedIn.value) return authMessage.value
  const masked = maskAccount(profileLogin.value)
  if (masked) return `账号：${masked}`
  return authMessage.value
})
const avatarSrc = computed(() => catalogMediaUrl(profileAvatarUrl.value) || assetUrl('static/mine/avatar-guest.png'))

function go(url) {
  uni.navigateTo({ url })
}

function goAccount() {
  go('/pages/account/index')
}

function goProfileOrAccount() {
  if (authLoggedIn.value) {
    go('/pages/profile/index')
    return
  }
  goAccount()
}

function goOrders(status) {
  const tab = typeof status === 'string' ? status.trim() : ''
  const q = tab ? `?status=${encodeURIComponent(tab)}` : ''
  go(`/pages/orders/index${q}`)
}

function openOrderEntry(item) {
  if (item?.afterSales) {
    go(item.path || '/pages/after-sales-records/index')
    return
  }
  goOrders(item?.status)
}

function openAccount(label) {
  if (label === '我的消费值') {
    go('/pages/contribution/index')
    return
  }
  if (label === '可用消费券') {
    go('/pages/coupons/index')
    return
  }
  toast(label + '服务尚未接入')
}

function openMenu(item) {
  if (item.path) {
    go(item.path)
    return
  }
  toast(item.label + '服务尚未接入')
}

async function refreshAssets() {
  if (!authLoggedIn.value) {
    contributionLabel.value = '登录后查看'
    voucherLabel.value = '登录后查看'
    return
  }
  contributionLabel.value = '加载中'
  voucherLabel.value = '加载中'
  try {
    const account = await consumerApi.contribution.account()
    const raw =
      account?.balance_units ??
      account?.display_balance ??
      account?.balance
    const balance = raw == null || raw === '' ? '' : String(raw)
    contributionLabel.value = balance || '暂无'
  } catch (err) {
    contributionLabel.value = err?.status === 404 ? '暂无账户' : '查看明细'
  }
  try {
    const account = await consumerApi.vouchers.account()
    const raw = account?.balance_units
    const balance = raw == null || raw === '' ? '' : String(raw)
    voucherLabel.value = balance === '' ? '暂无' : balance
  } catch (err) {
    const status = Number(err?.status || 0)
    voucherLabel.value = status === 503 || status === 404 ? '暂未开放' : '查看'
  }
}

async function refreshAuth() {
  profileNickname.value = ''
  profileLogin.value = ''
  profileAvatarUrl.value = ''
  if (!getConsumerToken()) {
    authLoggedIn.value = false
    authMessage.value = isConsumerApiConfigured()
      ? '登录后享受更多服务 ›'
      : '消费者 API 地址尚未配置'
    await refreshAssets()
    return
  }
  try {
    // C05-1：优先本人资料；失败再回退 auth/me 确认会话，不伪造昵称/头像
    try {
      const profile = await consumerApi.profile.get()
      authLoggedIn.value = true
      profileNickname.value = profile?.nickname == null ? '' : String(profile.nickname)
      profileLogin.value = profile?.login == null ? '' : String(profile.login)
      profileAvatarUrl.value = profile?.avatar_url == null ? '' : String(profile.avatar_url)
      authMessage.value = profileNickname.value
        ? '点击头像可编辑昵称'
        : '身份已由消费者服务确认'
      await refreshAssets()
      return
    } catch (profileError) {
      if (profileError?.status === 401) throw profileError
    }
    await consumerApi.auth.me()
    authLoggedIn.value = true
    authMessage.value = '身份已由消费者服务确认'
    await refreshAssets()
  } catch (error) {
    authLoggedIn.value = false
    authMessage.value = error?.message || '登录状态无法确认，请重新登录'
    await refreshAssets()
  }
}

function confirmMineLogout() {
  showConsumerConfirm({ title: '退出登录', content: '确定退出当前账号？', confirmColor: '#C5221F', success: res => { if (res.confirm) logout() } })
}

async function logout() {
  try {
    await consumerApi.auth.logout()
  } catch (_) {
    /* local clear still required */
  } finally {
    clearConsumerToken()
    authLoggedIn.value = false
    profileAvatarUrl.value = ''
    authMessage.value = '已退出登录'
    contributionLabel.value = '登录后查看'
    voucherLabel.value = '登录后查看'
  }
}

function toast(title) {
  showConsumerToast({ title, icon: 'none' })
}

onShow(refreshAuth)
</script>

<style scoped src="./mine-page.css"></style>
