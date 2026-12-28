<template>
  <AppPageLayout
    class="ac-page"
    :show-tab-bar="false"
    adapt-keyboard
    :footer-visible="false"
    :scroll-into-view="scrollIntoView"
  >
    <view class="ac-body">
      <view class="ac-brand-hero">
        <image class="ac-hero-image"
          :src="assetUrl('static/account-v2/hero.webp')"
          mode="widthFix" aria-hidden="true" />
        <HomeButton class="ac-back"
          aria-label="返回" @click="back">
          <image class="ac-back-icon"
            :src="assetUrl('static/account-v2/back.svg')"
            mode="aspectFit" />
        </HomeButton>
        <view class="ac-brand-copy">
          <text class="ac-brand-name">价值电商</text>
          <text class="ac-brand-slogan">消费创造价值 · 让生活更美好</text>
        </view>
      </view>
      <view class="ac-card">
        <view class="ac-heading">
          <text class="ac-title">{{ accountMode === 'login' ? '欢迎登录' : '欢迎注册' }}</text>
          <text class="ac-subtitle">{{ accountMode === 'login' ? '登录您的价值电商账号' : '创建您的价值电商账号' }}</text>
        </view>

        <label class="ac-field" id="ac-field-account">
          <image class="ac-field-icon" :src="assetUrl('static/account-v2/user.svg')" mode="aspectFit" aria-hidden="true" />
          <input
            class="ac-input"
            v-model="account"
            maxlength="100"
            autocomplete="username"
            placeholder="请输入账号"
            aria-label="账号"
            @focus="focusField('ac-field-account')"
          />
        </label>

        <label class="ac-field" id="ac-field-password">
          <image class="ac-field-icon" :src="assetUrl('static/account-v2/lock.svg')" mode="aspectFit" aria-hidden="true" />
          <input
            class="ac-input"
            v-model="password"
            :password="!showPassword"
            maxlength="72"
            :autocomplete="accountMode === 'register' ? 'new-password' : 'current-password'"
            :placeholder="accountMode === 'register' ? '请输入密码' : '请输入登录密码'"
            aria-label="密码"
            @focus="focusField('ac-field-password')"
          />
          <HomeButton class="ac-eye"
            :aria-label="showPassword ? '隐藏密码' : '显示密码'"
            @click.stop="showPassword = !showPassword">
            <image class="ac-eye-icon"
              :src="assetUrl('static/account-v2/' + (showPassword ? 'eye' : 'eye-off') + '.svg')"
              mode="aspectFit" />
          </HomeButton>
        </label>

        <label
          v-if="accountMode === 'register'"
          class="ac-field"
          id="ac-field-confirm"
        >
          <image class="ac-field-icon" :src="assetUrl('static/account-v2/lock.svg')" mode="aspectFit" aria-hidden="true" />
          <input
            class="ac-input"
            v-model="confirmPassword"
            password
            maxlength="128"
            autocomplete="new-password"
            placeholder="请再次输入密码"
            aria-label="确认密码"
            @focus="focusField('ac-field-confirm')"
          />
        </label>

        <view class="ac-links">
          <HomeButton
            v-if="accountMode === 'login'"
            class="ac-link"
            @click="goForgot"
          >
            忘记密码
          </HomeButton>
          <view v-else class="ac-link-spacer" />
        </view>

        <view class="ac-agreement" role="group" aria-label="协议">
          <view
            class="ac-checkbox-hit"
            role="checkbox"
            tabindex="0"
            :aria-checked="agreed ? 'true' : 'false'"
            aria-label="同意用户协议与隐私政策"
            @click="toggleAgreed"
            @keydown.enter.prevent="toggleAgreed"
            @keydown.space.prevent="toggleAgreed"
          >
            <image
              v-if="agreed"
              class="ac-checkbox is-checked"
              :src="assetUrl('static/account/checkbox-checked.svg')"
              mode="aspectFit"
              aria-hidden="true"
            />
            <image
              v-else
              class="ac-checkbox"
              :src="assetUrl('static/account/checkbox-default.svg')"
              mode="aspectFit"
              aria-hidden="true"
            />
          </view>
          <view class="ac-agreement-copy">
            <text class="ac-agreement-text">我已阅读并同意</text>
            <view class="ac-agreement-docs">
              <HomeButton class="ac-doc-link" @click="goDoc('agreement')">《用户协议》</HomeButton>
              <text class="ac-agreement-text">和</text>
              <HomeButton class="ac-doc-link" @click="goDoc('privacy')">《隐私政策》</HomeButton>
            </view>
          </view>
        </view>

        <text class="ac-notice" aria-live="polite"
          v-if="accountMessage !== '请输入账号和密码登录。'">
          {{ accountMessage }}
        </text>
        <HomeButton
          class="ac-submit"
          :class="{ 'is-disabled': !canSubmit || busy }"
          :disabled="busy || !canSubmit"
          :aria-disabled="busy || !canSubmit ? 'true' : 'false'"
          @click="submitAccount"
        >
          {{ submitLabel }}
        </HomeButton>
      </view>

      <view class="ac-mode-bottom">
        <text>{{ accountMode === 'login' ? '还没有账号？' : '已有账号？' }}</text>
        <HomeButton class="ac-mode-link"
          :disabled="busy"
          @click="setMode(accountMode === 'login' ? 'register' : 'login')">
          {{ accountMode === 'login' ? '立即注册' : '立即登录' }}
        </HomeButton>
      </view>

      <view class="ac-security">
        <image class="ac-security-icon"
          :src="assetUrl('static/account-v2/shield.svg')"
          mode="aspectFit" />
        <text>安全登录 · 保护您的账户信息</text>
      </view>

      <image class="ac-bottom-wave"
        :src="assetUrl('static/account-v2/footer.webp')"
        mode="widthFix" aria-hidden="true" />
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


import { computed, ref, watch } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import AppPageLayout from './AppPageLayout.vue'
import HomeButton from './HomeButton.vue'
import { consumerApi } from '../api/consumer.js'
import { isConsumerApiConfigured } from '../api/client.js'
import { assetUrl } from '../utils/assets.js'
import { isTabPage, openTabPage, safeHideTabBar } from '../utils/tab.js'
import { isRestoreRouteAllowed, takePendingRestoreRoute } from '../utils/global-state.js'

/**
 * B8-01 / B15-01：注册登录共用页，无 TabBar。
 * 登录和注册走真实消费者 API；注册须勾选协议；不默认勾选、不记明文密码。
 */
const accountMode = ref('login')
const account = ref('')
const password = ref('')
const showPassword = ref(false)
const confirmPassword = ref('')
const agreed = ref(false)
const busy = ref(false)
const scrollIntoView = ref('')
const accountMessage = ref('请输入账号和密码登录。')
const redirectRoute = ref('')

const submitLabel = computed(() => {
  if (busy.value) return '正在连接…'
  return accountMode.value === 'register' ? '注册账号' : '登录'
})

const canSubmit = computed(() => {
  if (busy.value || account.value.trim().length === 0 || password.value.length === 0) return false
  if (accountMode.value === 'login') return true
  return password.value.length >= 8
    && password.value === confirmPassword.value
})

watch(accountMode, (mode) => {
  accountMessage.value = mode === 'login'
    ? '请输入账号和密码登录。'
    : '请设置 8 至 72 位密码，并勾选同意用户协议与隐私政策后注册。'
  confirmPassword.value = ''
  showPassword.value = false
})

function setMode(mode) {
  if (busy.value) return
  accountMode.value = mode
}

function back() {
  uni.navigateBack({ fail: () => openTabPage('/pages/mine/index') })
}

function focusField(id) {
  scrollIntoView.value = ''
  setTimeout(() => { scrollIntoView.value = id }, 16)
}

function goForgot() {
  uni.navigateTo({
    url: '/pages/forgot-password/index',
    fail: () => toast('忘记密码页尚未接通'),
  })
}

function toggleAgreed() {
  if (busy.value) return
  agreed.value = !agreed.value
}

function goDoc(kind) {
  const path = kind === 'privacy' ? '/pages/privacy/index' : '/pages/agreement/index'
  uni.navigateTo({
    url: path,
    fail: () => toast('文档页尚未接通'),
  })
}

function toast(title) {
  showConsumerToast({ title, icon: 'none' })
}

async function submitAccount() {
  if (busy.value) return

  if (agreed.value !== true) {
    showConsumerConfirm({
      title: '温馨提示',
      content: '请先阅读并勾选同意《用户协议》和《隐私政策》后再继续。',
      showCancel: false,
      confirmText: '我知道了',
      confirmColor: '#e60026',
    })
    return
  }

  if (!canSubmit.value) {
    if (accountMode.value === 'register') {
      if (password.value.length < 8) accountMessage.value = '密码至少 8 位。'
      else if (password.value !== confirmPassword.value) accountMessage.value = '两次输入的密码不一致。'
    }
    return
  }

  busy.value = true
  accountMessage.value = isConsumerApiConfigured()
    ? '正在登录…'
    : '登录服务尚未配置。'

  const loginName = account.value.trim()
  const secret = password.value
  try {
    if (accountMode.value === 'register') {
      await consumerApi.auth.register({ account: loginName, password: secret })
    }
    await consumerApi.auth.login({
      account: loginName,
      password: secret,
    })
    password.value = ''
    confirmPassword.value = ''
    await consumerApi.auth.me()
    accountMessage.value = accountMode.value === 'register' ? '注册并登录成功。' : '登录成功。'
    showConsumerToast({ title: accountMode.value === 'register' ? '注册成功' : '登录成功', icon: 'success' })
    openAfterLogin()
  } catch (error) {
    accountMessage.value = error?.message || (accountMode.value === 'register' ? '注册失败，请稍后重试。' : '登录失败，请稍后重试。')
  } finally {
    busy.value = false
  }
}

function openAfterLogin() {
  const pending = takePendingRestoreRoute()
  const target = isRestoreRouteAllowed(redirectRoute.value)
    ? redirectRoute.value
    : (isRestoreRouteAllowed(pending) ? pending : '')
  if (!target) {
    openTabPage('/pages/mine/index')
    return
  }
  const path = String(target).split('?')[0]
  if (isTabPage(path)) {
    openTabPage(path)
    return
  }
  uni.redirectTo({
    url: target,
    fail: () => uni.reLaunch({ url: target }),
  })
}

onLoad((query) => {
  safeHideTabBar()
  if (query?.mode === 'register') accountMode.value = 'register'
  if (query?.mode === 'login') accountMode.value = 'login'
  const raw = String(query?.redirect || '')
  let decoded = raw
  for (let i = 0; i < 2; i += 1) {
    try {
      const next = decodeURIComponent(decoded)
      if (next === decoded) break
      decoded = next
    } catch {
      break
    }
  }
  redirectRoute.value = decoded
})
</script>

<style scoped src="./account-page.css"></style>
