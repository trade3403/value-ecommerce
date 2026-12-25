<template>
  <AppPageLayout class="sf-page" :show-tab-bar="false" adapt-keyboard footer-visible>
    <template #nav>
      <AppNavBar title="账号注销" :back-icon="icon('back')" manual-back @back="goBack" />
    </template>

    <view class="sf-body">
      <AppListState v-if="bootLoading" kind="loading" title="正在加载…" />
      <AppListState
        v-else-if="fatalError"
        kind="error"
        :title="fatalError.title"
        :description="fatalError.description"
        :icon-src="icon('info')"
        action-label="重新加载"
        @action="reload"
      />
      <view v-else class="sf-card">
        <text class="sf-lead">{{ meta.lead || '账号注销不可恢复。须完成身份验证并通过正式注销接口，禁止伪造成功。' }}</text>
        <view v-for="(risk, idx) in risks" :key="idx" class="sf-field">
          <text class="sf-hint">• {{ risk }}</text>
        </view>

        <view class="sf-field">
          <text class="sf-label">已绑定手机号</text>
          <text class="sf-hint">{{ meta.masked_phone || '尚未绑定手机号' }}</text>
        </view>

        <view class="sf-field">
          <text class="sf-label">当前登录密码</text>
          <input
            class="sf-input"
            :disabled="submitting || sending"
            password
            maxlength="72"
            :value="password"
            placeholder="请输入当前登录密码"
            @input="onPassword"
          />
        </view>
        <view class="sf-field">
          <text class="sf-label">验证码确认</text>
          <view class="sf-input-row">
            <input
              class="sf-input"
            :disabled="submitting || sending"
              type="number"
              maxlength="6"
              :value="code"
              placeholder="请输入验证码"
              @input="onCode"
            />
            <HomeButton
              class="sf-code-btn"
              :class="{ 'is-disabled': !canSendCode }"
              :disabled="!canSendCode"
              @click="sendCode"
            >
              {{ countdown > 0 ? `${countdown}s` : '获取验证码' }}
            </HomeButton>
          </view>
        </view>
        <text class="sf-hint">{{ meta.hint || meta.note || '当前注销写接口未开通，确认按钮保持不可用。' }}</text>
      </view>
    </view>

    <template #footer>
      <view class="sf-footer">
        <HomeButton class="sf-submit" :class="{ 'is-disabled': !canSubmit }" :disabled="!canSubmit" @click="submit">
          {{ submitting ? '提交中…' : '确认注销' }}
        </HomeButton>
      </view>
    </template>
  
    <view v-if="closureDialogVisible" class="closure-mask" @tap.stop>
      <view class="closure-dialog" @tap.stop>
        <view class="closure-symbol">!</view>

        <text class="closure-title">确定注销账号？</text>
        <text class="closure-subtitle">注销前，请确认您的剩余账户权益</text>

        <view class="closure-assets">
          <view class="closure-asset-row">
            <view class="closure-icon gold">贡</view>
            <text class="closure-label">剩余贡献值</text>
            <text class="closure-value">{{ closureContribution }}</text>
          </view>
          <view class="closure-divider" />
          <view class="closure-asset-row">
            <view class="closure-icon red">券</view>
            <text class="closure-label">剩余代金券</text>
            <text class="closure-value red-text">{{ closureVoucher }}</text>
          </view>
        </view>

        <view class="closure-notice">
          注销后，您将无法继续登录或使用剩余账户权益。
          未完成订单及退款仍需处理，相关业务记录将保留。
        </view>

        <view class="closure-confirm" @tap.stop="resolveClosureDialog(true)">
          确认注销
        </view>

        <view class="closure-cancel" @tap.stop="resolveClosureDialog(false)">
          暂不注销
        </view>
      </view>
    </view>
</AppPageLayout>
</template>

<script setup>
import {showConsumerToast} from "../utils/consumer-toast.js";

import { computed, onUnmounted, ref } from 'vue'
import { onLoad } from '@dcloudio/uni-app'
import AppListState from './AppListState.vue'
import AppNavBar from './AppNavBar.vue'
import AppPageLayout from './AppPageLayout.vue'
import HomeButton from './HomeButton.vue'
import { consumerApi } from '../api/consumer.js'
import { clearClosedAccountState } from '../utils/global-state.js'
import { assetUrl } from '../utils/assets.js'

const bootLoading = ref(true)
const meta = ref({})
const writesEnabled = ref(false)
const code = ref('')
const password = ref('')
const challengeId = ref('')
const sending = ref(false)
const submitting = ref(false)
const countdown = ref(0)
let timer = null

const risks = computed(() => Array.isArray(meta.value?.risks) && meta.value.risks.length
  ? meta.value.risks
  : ['注销后无法登录', '订单与售后记录将按平台规则处理', '未完成交易需先处理完毕'])

const fatalError = computed(() => {
  if (meta.value?.query_ok === false) {
    return { title: meta.value?.error?.title || '页面加载失败', description: meta.value?.error?.description || '请稍后重试' }
  }
  return null
})

const passwordValid = computed(() => {
  try {
    const bytes = encodeURIComponent(password.value)
      .replace(/%[0-9A-F]{2}/gi, 'x').length
    return bytes >= 8 && bytes <= 72
  } catch {
    return false
  }
})

const canSendCode = computed(() =>
  writesEnabled.value &&
  passwordValid.value &&
  !sending.value &&
  !submitting.value &&
  countdown.value <= 0
)

const canSubmit = computed(() =>
  writesEnabled.value &&
  passwordValid.value &&
  !sending.value &&
  !submitting.value &&
  /^[a-f0-9]{32}$/.test(challengeId.value) &&
  /^\d{6}$/.test(code.value)
)

function icon(name) {
  return assetUrl(`static/delete-account/${String(name || 'back').replace(/[^a-z0-9_-]/gi, '') || 'back'}.svg`)
}
function onCode(e) { code.value = String(e?.detail?.value || '').replace(/\D/g, '').slice(0, 6) }
function onPassword(e) {
  password.value = String(e?.detail?.value || '')
  challengeId.value = ''
  code.value = ''
}

function clearSecrets() {
  code.value = ''
  password.value = ''
  challengeId.value = ''
}

function startCountdown(sec = 60) {
  countdown.value = sec
  if (timer) clearInterval(timer)
  timer = setInterval(() => {
    countdown.value -= 1
    if (countdown.value <= 0) { clearInterval(timer); timer = null; countdown.value = 0 }
  }, 1000)
}

async function reload() {
  bootLoading.value = true
  try {
    const data = await consumerApi.accountSecurity.deleteAccountMeta()
    meta.value = data || {}
    writesEnabled.value = data?.writes_enabled === true
  } catch (err) {
    meta.value = { query_ok: false, error: { title: '页面加载失败', description: err?.message || '请稍后重试', retryable: true } }
  } finally {
    bootLoading.value = false
  }
}


async function sendCode() {
  if (!canSendCode.value) {
    toast(meta.value?.note || '请填写当前密码')
    return
  }

  sending.value = true
  challengeId.value = ''
  code.value = ''

  const requestedPassword = password.value

  try {
    const res = await consumerApi.accountSecurity.sendCode({
      scene: 'delete_account',
      password: requestedPassword
    })

    if (
      /^[a-f0-9]{32}$/.test(res?.challenge_id || '') &&
      requestedPassword === password.value
    ) {
      challengeId.value = res.challenge_id
      startCountdown(Number(res.retry_after) || 60)
      toast('验证码已发送，请注意查收')
    } else {
      toast('请重新获取验证码')
    }
  } catch (err) {
    toast(err?.message || '验证码发送失败')
  } finally {
    sending.value = false
  }
}

async function submit() {
  if (!canSubmit.value) {
    toast(meta.value?.note || '请完整填写注销信息')
    return
  }

  const payload = {
    password: password.value,
    challenge_id: challengeId.value,
    code: code.value,
    confirmation: 'CONFIRM_CLOSURE'
  }

  submitting.value = true

  try {
    const confirmed = await confirmClosureDialog()

    if (!confirmed) return

    const res = await consumerApi.accountSecurity.deleteAccount(payload)

    clearSecrets()

    if (res?.ok === true) {
      toast('账号已注销')
      // 由现有登录状态清理方法完成本地退出。
      await finishClosure()
    } else {
      toast(res?.message || '注销失败')
    }
  } catch (err) {
    clearSecrets()
    toast(err?.message || '注销失败')
  } finally {
    submitting.value = false
  }
}


async function finishClosure() {
  clearClosedAccountState()

  uni.reLaunch({
    url: '/pages/account/index'
  })
}

function goBack() {
  uni.navigateBack({ fail: () => uni.redirectTo({ url: '/pages/security/index' }) })
}
function toast(title) { showConsumerToast({ title, icon: 'none' }) }

onLoad((query) => {
  try { if (typeof uni.hideTabBar === 'function') uni.hideTabBar({ animation: false }) } catch { /* */ }
  reload()
})
onUnmounted(() => {
  if (timer) clearInterval(timer)
  clearSecrets()
})


const closureDialogVisible = ref(false)
let closureDialogResolver = null

function formatClosureUnits(value) {
  const raw = String(value ?? '')
  return /^\d+$/.test(raw)
    ? raw.replace(/\B(?=(\d{3})+(?!\d))/g, ',')
    : '暂不可用'
}

const closureContribution = computed(() =>
  formatClosureUnits(
    meta.value?.closure_notice?.assets?.contribution_units
  )
)

const closureVoucher = computed(() => {
  const value = formatClosureUnits(
    meta.value?.closure_notice?.assets?.voucher_units
  )
  return value === '暂不可用' ? value : value + ' 单位'
})

function confirmClosureDialog() {
  return new Promise(resolve => {
    closureDialogResolver = resolve
    closureDialogVisible.value = true
  })
}

function resolveClosureDialog(confirmed) {
  closureDialogVisible.value = false
  const resolve = closureDialogResolver
  closureDialogResolver = null
  if (resolve) resolve(confirmed === true)
}

onUnmounted(() => resolveClosureDialog(false))

</script>

<style scoped src="./security-form-page.css"></style>

<style scoped>
.closure-mask {
  position: fixed;
  inset: 0;
  z-index: 9999;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 28px;
  background: rgba(0,0,0,.46);
  box-sizing: border-box;
}
.closure-dialog {
  width: 100%;
  max-width: 340px;
  max-height: 85vh;
  overflow-y: auto;
  box-sizing: border-box;
  padding: 24px 20px 20px;
  border-radius: 24px;
  background: #fff;
  box-shadow: 0 16px 48px rgba(0,0,0,.12);
}
.closure-symbol {
  width: 58px;
  height: 58px;
  margin: 0 auto 16px;
  border-radius: 50%;
  background: #fff0ee;
  color: #d93632;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 30px;
  font-weight: 600;
}
.closure-title {
  display: block;
  text-align: center;
  font-size: 21px;
  font-weight: 700;
  color: #262626;
}
.closure-subtitle {
  display: block;
  margin-top: 8px;
  text-align: center;
  color: #888;
  font-size: 13px;
  line-height: 1.6;
}
.closure-assets {
  margin-top: 20px;
  padding: 6px 12px;
  border-radius: 14px;
  background: #f8f8fa;
}
.closure-asset-row {
  display: flex;
  align-items: center;
  min-height: 60px;
  gap: 10px;
}
.closure-icon {
  width: 34px;
  height: 34px;
  flex-shrink: 0;
  border-radius: 10px;
  display: flex;
  align-items: center;
  justify-content: center;
  font-size: 15px;
  font-weight: 600;
}
.closure-icon.gold {
  background: #fff1df;
  color: #c78c30;
}
.closure-icon.red {
  background: #fde8e6;
  color: #d93632;
}
.closure-label {
  flex: 1;
  font-size: 14px;
  color: #555;
}
.closure-value {
  max-width: 50%;
  overflow-wrap: anywhere;
  text-align: right;
  font-size: 18px;
  font-weight: 600;
  color: #262626;
}
.closure-value.red-text {
  color: #d93632;
}
.closure-divider {
  height: 1px;
  background: #eaeaea;
}
.closure-notice {
  margin: 16px 0 20px;
  color: #888;
  font-size: 12px;
  line-height: 1.8;
}
.closure-confirm,
.closure-cancel {
  min-height: 46px;
  display: flex;
  align-items: center;
  justify-content: center;
  border-radius: 24px;
  font-size: 15px;
  font-weight: 500;
}
.closure-confirm {
  background: #d93232;
  color: #fff;
}
.closure-cancel {
  margin-top: 10px;
  background: #f5f5f7;
  color: #555;
}
</style>
