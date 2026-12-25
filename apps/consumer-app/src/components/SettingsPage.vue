<template>
  <AppPageLayout class="st-page" :show-tab-bar="false">
    <template #nav>
      <AppNavBar
        :title="props.mode === 'preferences' ? '通知偏好' : '设置'"
        manual-back
        :back-icon="assetUrl('static/settings/back.svg')"
        @back="back"
      />
    </template>

    <view class="st-body">
        <view v-if="props.mode === 'center'" class="st-card" role="list">
          <HomeButton
            v-for="item in settingItems"
            :key="item.id"
            class="st-row"
            role="listitem"
            :aria-label="`${item.title}，${item.status}`"
            @click="onSettingClick(item)"
          >
            <view class="st-icon-wrap">
              <image class="st-icon" :src="assetUrl(item.icon)" mode="aspectFit" />
            </view>
            <view class="st-copy">
              <text class="st-title">{{ item.title }}</text>
              <text class="st-subtitle">{{ item.status }}</text>
            </view>
            <image
              class="st-chevron"
              :src="assetUrl('static/settings/chevron.svg')"
              mode="aspectFit"
              aria-hidden="true"
            />
          </HomeButton>
        </view>

        <view
          v-if="props.mode === 'preferences' && showPreferencePanel && !prefLoading && !prefError"
          class="st-card st-pref-card"
          role="list"
          aria-label="通知偏好明细"
        >
          <text class="st-pref-heading">应用内通知</text>
          <view
            v-for="pref in preferenceItems"
            :key="prefKey(pref)"
            class="st-row st-pref-row"
          >
            <view class="st-copy">
              <text class="st-title">{{ pref.label }}</text>
              <text class="st-subtitle">{{ pref.hint }}</text>
            </view>
            <switch
              :key="prefKey(pref) + ':' + pref.enabled + ':' + switchRevision"
              :checked="pref.enabled"
              :disabled="prefSaving || prefLoading"
              color="#c91e1e"
              class="st-switch"
              :aria-label="pref.label"
              @change="togglePreference(pref, $event)"
            />
          </view>
          <text v-if="!preferenceItems.length" class="st-pref-empty">暂无通知偏好记录</text>
        </view>

        <view
          v-if="props.mode === 'preferences' && (authChecking || prefLoading)"
          class="st-card st-message"
        >正在加载通知偏好…</view>

        <view
          v-else-if="props.mode === 'preferences' && !authenticated"
          class="st-card st-message"
        >请登录后管理通知偏好</view>

        <view
          v-else-if="props.mode === 'preferences' && (prefError || !prefsCapability)"
          class="st-card st-message"
        >
          <text>{{ prefError || '通知服务暂不可用' }}</text>
          <HomeButton class="st-retry" @click="refreshAuth">重新加载</HomeButton>
        </view>

        <text
          v-if="props.mode === 'preferences' && showPreferencePanel && !prefLoading && !prefError"
          class="st-pref-note"
        >根据需要开启或关闭消息提醒。</text>

        <HomeButton
          v-if="props.mode === 'center'"
          class="st-logout" 
          :class="{ 'is-disabled': !canLogout }"
          :disabled="!canLogout || loggingOut"
          :aria-disabled="!canLogout || loggingOut ? 'true' : 'false'"
          :aria-label="logoutLabel"
          @click="onLogout"
        >
          <text class="st-logout-title">
            {{ loggingOut ? '正在退出…' : '退出登录' }}
          </text>
        </HomeButton>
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
import AppNavBar from './AppNavBar.vue'
import AppPageLayout from './AppPageLayout.vue'
import HomeButton from './HomeButton.vue'
import { consumerApi } from '../api/consumer.js'
import { clearConsumerToken, getConsumerToken } from '../api/client.js'
import { hasRealConsumerApi } from '../utils/consumer-api-mode.js'
import { assetUrl } from '../utils/assets.js'
import { openTabPage } from '../utils/tab.js'

/**
 * B8-03 设置：二级页，无底部 TabBar。
 * 四项入口保持真实待接入状态；退出登录按会话状态启用，走既有 auth.logout，不伪造成功。
 */
const props = defineProps({
  mode: { type: String, default: 'center' },
})
const prefLoading = ref(false)
const prefError = ref('')
const switchRevision = ref(0)
const authenticated = ref(false)
const authChecking = ref(false)
const loggingOut = ref(false)

const notificationStatus = ref('设置项待配置')
const preferenceItems = ref([])
const prefSaving = ref(false)
const prefSavingKey = ref('')
const prefsCapability = ref(true)
const privacyStatus = ref('查看全文')

const TOPIC_LABELS = {
  order: '订单通知',
  promo: '活动通知',
  system: '系统通知',
  chat: '私信通知',
}

const TOPIC_HINTS = {
  order: '下单、发货、退款进度变化时提醒你',
  promo: '优惠和活动消息',
  system: '系统公告和账号提醒',
  chat: '有新私信时提醒你',
}

const CHANNEL_HINTS = {
  in_app: '应用内提醒',
}

const showPreferencePanel = computed(() => (
  hasRealConsumerApi() && authenticated.value && prefsCapability.value
))

const settingItems = computed(() => [
  {
    id: 'security',
    title: '账号与安全',
    status: '查看安全入口',
    icon: 'static/settings/shield.svg',
    path: '/pages/security/index',
  },
  {
    id: 'notifications',
    title: '通知偏好',
    status: notificationStatus.value,
    icon: 'static/settings/bell.svg',
    path: '/pages/notification-preferences/index',
  },
  {
    id: 'privacy',
    title: '隐私政策',
    status: privacyStatus.value,
    icon: 'static/settings/lock.svg',
    path: '/pages/privacy/index',
  },
  {
    id: 'about',
    title: '关于我们',
    status: '版本与协议入口',
    icon: 'static/settings/info.svg',
    path: '/pages/about/index',
  },
])

function prefKey(pref) {
  return `${pref?.channel_kind || ''}:${pref?.topic_code || ''}`
}

function mapPreference(row) {
  const topic = String(row?.topic_code || '').trim()
  const channel = String(row?.channel_kind || 'in_app').trim() || 'in_app'
  return {
    channel_kind: channel,
    topic_code: topic,
    enabled: row?.enabled === true,
    label: TOPIC_LABELS[topic] || '其他通知',
    hint: TOPIC_HINTS[topic] || CHANNEL_HINTS[channel] || '应用内提醒',
  }
}

const canLogout = computed(() => authenticated.value && !authChecking.value && !loggingOut.value)
const logoutSubtitle = computed(() => {
  if (authChecking.value) return '正在确认登录状态…'
  if (loggingOut.value) return '正在退出…'
  if (authenticated.value) return '退出当前消费者账号'
  return '登录后可用'
})
const logoutLabel = computed(() => `退出登录，${logoutSubtitle.value}`)

function back() {
  uni.navigateBack({
    fail: () => {
      if (props.mode === 'preferences') {
        uni.redirectTo({ url: '/pages/settings/index' })
      } else {
        openTabPage('/pages/mine/index')
      }
    },
  })
}

function toast(title) {
  showConsumerToast({ title, icon: 'none' })
}

function onSettingClick(item) {
  if (item?.path) {
    uni.navigateTo({
      url: item.path,
      fail: () => toast('页面加载失败，请重试'),
    })
  }
}

async function togglePreference(pref, event) {
  const enabled = event?.detail?.value

  if (!pref?.topic_code || prefSaving.value) return
  if (typeof enabled !== 'boolean') return
  if (enabled === pref.enabled) return

  prefSaving.value = true
  prefSavingKey.value = prefKey(pref)

  try {
    await consumerApi.notificationPreferences.update({
      channel_kind: pref.channel_kind || 'in_app',
      topic_code: pref.topic_code,
      enabled,
    })

    await refreshNotificationHint()

    const saved = preferenceItems.value.find(
      row => prefKey(row) === prefKey(pref)
    )

    if (!saved || saved.enabled !== enabled) {
      throw new Error('暂时无法确认保存结果，请重新加载')
    }
  } catch (err) {
    toast(err?.message || '保存失败')
    await refreshNotificationHint()
  } finally {
    prefSaving.value = false
    prefSavingKey.value = ''
    switchRevision.value += 1
  }
}

async function refreshNotificationHint() {
  notificationStatus.value = '设置项待配置'
  preferenceItems.value = []
  prefsCapability.value = true
  prefError.value = ''

  if (!getConsumerToken()) return

  if (!hasRealConsumerApi()) {
    prefError.value = '通知服务暂不可用'
    return
  }

  prefLoading.value = true

  try {
    const data = await consumerApi.notificationPreferences.list()

    if (!Array.isArray(data?.items)) {
      throw new Error('通知偏好响应格式异常')
    }

    const items = data.items.map(mapPreference)
      .filter(row => row.topic_code)

    preferenceItems.value = items

    const enabled = items.filter(row => row.enabled).length

    notificationStatus.value = items.length
      ? `已配置 ${items.length} 项（${enabled} 项开启）`
      : '暂无偏好记录'

  } catch (err) {
    if (err?.status === 503 || err?.code === 'CAPABILITY_DISABLED') {
      prefsCapability.value = false
    }

    notificationStatus.value = '服务暂不可用'
    prefError.value = '通知偏好加载失败，请重试'
  } finally {
    prefLoading.value = false
  }
}

async function refreshAuth() {
  authChecking.value = true
  authenticated.value = false
  if (!getConsumerToken()) {
    authChecking.value = false
    await refreshNotificationHint()
    return
  }
  try {
    await consumerApi.auth.me()
    authenticated.value = true
    await refreshNotificationHint()
  } catch {
    authenticated.value = false
  } finally {
    authChecking.value = false
  }
}

async function onLogout() {
  if (!canLogout.value) return

  const confirmed = await new Promise((resolve) => {
    showConsumerConfirm({
      title: '退出登录',
      content: '确认退出当前消费者账号？',
      confirmText: '退出',
      cancelText: '取消',
      success: (res) => resolve(Boolean(res?.confirm)),
      fail: () => resolve(false),
    })
  })
  if (!confirmed) return

  loggingOut.value = true
  try {
    await consumerApi.auth.logout()
  } catch (_) {
    /* 与我的页一致：无论远端是否成功都清理本地会话 */
  } finally {
    clearConsumerToken()
    authenticated.value = false
    loggingOut.value = false
    toast('已退出登录')
    openTabPage('/pages/mine/index')
  }
}

async function refreshPrivacyStatus() {
  try {
    const data = await consumerApi.accountSecurity.privacy()
    const item = data?.item || data || {}
    privacyStatus.value = item.published === true && String(item.body || '').trim()
      ? '查看全文'
      : '正式文本尚未发布'
  } catch {
    privacyStatus.value = '查看全文'
  }
}

onShow(() => {
  if (!prefSaving.value) refreshAuth()
  if (props.mode === 'center') refreshPrivacyStatus()
})
</script>

<style scoped src="./settings-page.css"></style>
