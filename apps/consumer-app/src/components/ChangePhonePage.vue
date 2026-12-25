<template>
  <AppPageLayout class="sf-page" :show-tab-bar="false" adapt-keyboard footer-visible>
    <template #nav>
      <AppNavBar :title="bound ? '更换手机号' : '绑定手机号'" :back-icon="icon('back')" manual-back @back="goBack" />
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
        <text class="sf-lead">{{ meta.lead || (bound ? '验证原手机号、新手机号及登录密码。' : '验证手机号及当前登录密码后完成绑定。') }}</text>
        <view v-if="bound" class="sf-field">
          <text class="sf-label">当前手机号</text>
          <view class="sf-input-row">
            <text class="sf-input">{{ maskedPhone || '未绑定' }}</text>
          </view>
        </view>
        <view v-if="bound" class="sf-field">
          <text class="sf-label">当前手机验证码</text>
          <view class="sf-input-row">
            <input class="sf-input" type="number" maxlength="6" :value="oldCode" placeholder="请输入验证码" @input="onOldCode" />
            <HomeButton class="sf-code-btn" :class="{ 'is-disabled': !canSendOld }" :disabled="!canSendOld" @click="sendOld">
              {{ oldCountdown > 0 ? `${oldCountdown}s` : '获取验证码' }}
            </HomeButton>
          </view>
        </view>
        <view class="sf-field">
          <text class="sf-label">{{ bound ? '新手机号' : '手机号' }}</text>
          <view class="sf-input-row">
            <input class="sf-input" type="number" maxlength="11" :value="newPhone" placeholder="请输入新手机号" @input="onNewPhone" />
          </view>
        </view>
        <view class="sf-field">
          <text class="sf-label">新手机验证码</text>
          <view class="sf-input-row">
            <input class="sf-input" type="number" maxlength="6" :value="newCode" placeholder="请输入验证码" @input="onNewCode" />
            <HomeButton class="sf-code-btn" :class="{ 'is-disabled': !canSendNew }" :disabled="!canSendNew" @click="sendNew">
              {{ newCountdown > 0 ? `${newCountdown}s` : '获取验证码' }}
            </HomeButton>
          </view>
        </view>
        <view class="sf-field">
          <text class="sf-label">当前登录密码</text>
          <view class="sf-input-row">
            <input class="sf-input"
              :password="true"
              maxlength="72"
              :value="password"
              :disabled="!writesEnabled || submitting"
              placeholder="请输入当前登录密码"
              @input="onPassword" />
          </view>
        </view>
        <text class="sf-hint">{{ meta.hint || '完整手机号与验证码不会写入页面文案或调试输出。' }}</text>
      </view>
    </view>

    <template #footer>
      <view class="sf-footer">
        <HomeButton class="sf-submit" :class="{ 'is-disabled': !canSubmit }" :disabled="!canSubmit" @click="submit">
          {{ submitting ? '提交中…' : (bound ? '确认更换' : '确认绑定') }}
        </HomeButton>
      </view>
    </template>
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
import { assetUrl } from '../utils/assets.js'

const bootLoading = ref(true)
const meta = ref({})
const writesEnabled = ref(false)
const maskedPhone = ref('')
const bound = ref(false)
const password = ref('')
const oldChallenge = ref('')
const newChallenge = ref('')
const challengePhone = ref('')
const sending = ref(false)
const oldCode = ref('')
const newPhone = ref('')
const newCode = ref('')
const submitting = ref(false)
const oldCountdown = ref(0)
const newCountdown = ref(0)
const forceFail = ref(false)
let oldTimer = null
let newTimer = null

const fatalError = computed(() => {
  if (meta.value?.query_ok === false) {
    return { title: meta.value?.error?.title || '页面加载失败', description: meta.value?.error?.description || '请稍后重试' }
  }
  return null
})
const canSendOld = computed(() => writesEnabled.value && !submitting.value && !sending.value && bound.value && oldCountdown.value <= 0 && !!maskedPhone.value)
const canSendNew = computed(() => writesEnabled.value && !submitting.value && !sending.value && newCountdown.value <= 0 && /^1[3-9]\d{9}$/.test(newPhone.value))
const canSubmit = computed(() => (
  writesEnabled.value
  && !submitting.value
  && !sending.value
  && (!bound.value || (oldCode.value.length === 6 && !!oldChallenge.value))
  && password.value.length > 0
  && /^1[3-9]\d{9}$/.test(newPhone.value)
  && newCode.value.length === 6
  && !!newChallenge.value
  && challengePhone.value === newPhone.value
))

function icon(name) {
  return assetUrl(`static/change-phone/${String(name || 'back').replace(/[^a-z0-9_-]/gi, '') || 'back'}.svg`)
}
function onOldCode(e) { oldCode.value = String(e?.detail?.value || '').replace(/\D/g, '').slice(0, 6) }
function onNewPhone(e) {
  const next = String(e?.detail?.value || '').replace(/\D/g, '').slice(0, 11)
  if (next !== newPhone.value) {
    newChallenge.value = ''
    challengePhone.value = ''
    newCode.value = ''
  }
  newPhone.value = next
}
function onPassword(e) {
  password.value = String(e?.detail?.value || '').slice(0, 72)
}
function onNewCode(e) { newCode.value = String(e?.detail?.value || '').replace(/\D/g, '').slice(0, 6) }
function clearSecrets() {
  oldCode.value = ''
  newCode.value = ''
  newPhone.value = ''
  password.value = ''
  oldChallenge.value = ''
  newChallenge.value = ''
  challengePhone.value = ''
}

function startCount(kind, sec = 60) {
  if (kind === 'old') {
    oldCountdown.value = sec
    if (oldTimer) clearInterval(oldTimer)
    oldTimer = setInterval(() => {
      oldCountdown.value -= 1
      if (oldCountdown.value <= 0) { clearInterval(oldTimer); oldTimer = null; oldCountdown.value = 0 }
    }, 1000)
  } else {
    newCountdown.value = sec
    if (newTimer) clearInterval(newTimer)
    newTimer = setInterval(() => {
      newCountdown.value -= 1
      if (newCountdown.value <= 0) { clearInterval(newTimer); newTimer = null; newCountdown.value = 0 }
    }, 1000)
  }
}

async function reload() {
  bootLoading.value = true
  try {
    const data = await consumerApi.accountSecurity.changePhoneMeta({ query_failed: forceFail.value ? 1 : undefined })
    meta.value = data || {}
    writesEnabled.value = data?.writes_enabled === true
    maskedPhone.value = data?.masked_phone || ''
    bound.value = data?.bound === true
  } catch (err) {
    meta.value = { query_ok: false, error: { title: '页面加载失败', description: err?.message || '请稍后重试', retryable: true } }
  } finally {
    bootLoading.value = false
  }
}

async function sendOld() {
  if (!canSendOld.value) return

  sending.value = true

  try {
    const res = await consumerApi.accountSecurity.sendCode({
      scene: 'change_phone_old',
    })

    if (/^[a-f0-9]{32}$/.test(res?.challenge_id || '')) {
      oldChallenge.value = res.challenge_id
      oldCode.value = ''
      startCount('old', Number(res.retry_after) || 60)
      toast('验证码请求已受理，请查收')
    } else {
      toast('验证码发送失败')
    }
  } catch (err) {
    toast(err?.message || '验证码发送失败')
  } finally {
    sending.value = false
  }
}

async function sendNew() {
  if (!canSendNew.value) return

  sending.value = true
  const target = newPhone.value

  try {
    const res = await consumerApi.accountSecurity.sendCode({
      scene: bound.value ? 'change_phone_new' : 'bind_phone',
      phone: target,
    })

    if (/^[a-f0-9]{32}$/.test(res?.challenge_id || '')) {
      startCount('new', Number(res.retry_after) || 60)

      if (newPhone.value === target) {
        newChallenge.value = res.challenge_id
        challengePhone.value = target
        newCode.value = ''
      }

      toast('验证码请求已受理，请查收')
    } else {
      toast('验证码发送失败')
    }
  } catch (err) {
    toast(err?.message || '验证码发送失败')
  } finally {
    sending.value = false
  }
}

async function submit() {
  if (!canSubmit.value) return

  submitting.value = true

  try {
    const body = {
      new_phone: newPhone.value,
      new_challenge_id: newChallenge.value,
      new_code: newCode.value,
      password: password.value,
    }

    if (bound.value) {
      body.old_code = oldCode.value
      body.old_challenge_id = oldChallenge.value
    }

    const res = await consumerApi.accountSecurity.changePhone(body)

    if (res?.ok) {
      toast(bound.value ? '手机号已更换' : '手机号已绑定')
      clearSecrets()
      setTimeout(() => goBack(), 500)
    } else {
      toast(res?.error?.description || res?.message || '验证失败')
    }
  } catch (err) {
    toast(err?.message || '验证失败，请检查后重试')
  } finally {
    password.value = ''
    submitting.value = false
  }
}

function goBack() {
  uni.navigateBack({ fail: () => uni.redirectTo({ url: '/pages/security/index' }) })
}
function toast(title) { showConsumerToast({ title, icon: 'none' }) }

onLoad((query) => {
  try { if (typeof uni.hideTabBar === 'function') uni.hideTabBar({ animation: false }) } catch { /* */ }
  forceFail.value = query?.demo === 'error' || query?.query_failed === '1'
  reload()
})
onUnmounted(() => {
  if (oldTimer) clearInterval(oldTimer)
  if (newTimer) clearInterval(newTimer)
  clearSecrets()
})
</script>

<style scoped src="./security-form-page.css"></style>
