<template>
  <AppPageLayout class="b16d-page member-gift-page" :show-tab-bar="false">
    <template #nav>
      <AppNavBar title="会员大礼包" manual-back @back="goBack" />
    </template>
    <view class="b16d-body">
      <AppListState v-if="loading" kind="loading" title="正在读取达标进度…" />
      <AppListState
        v-else-if="error"
        kind="error"
        title="进度加载失败"
        :description="error"
        action-label="重试"
        @action="reload"
      />
      <template v-else-if="progress">
        <view class="b16d-card">
          <text class="b16d-title">普通会员大礼包</text>
          <text class="b16d-text">须同时满足：任意消费、实名认证、分享 3 人消费。</text>
          <text class="b16d-text">{{ progress.blocked_reason }}</text>
        </view>
        <view class="b16d-card">
          <text class="b16d-heading">任意消费</text>
          <text class="b16d-text">{{ progress.conditions.any_consumption.done ? '已观察到真实消费' : '尚未观察到真实消费' }}</text>
          <text class="b16d-text">{{ progress.conditions.any_consumption.note }}</text>
        </view>
        <view class="b16d-card">
          <text class="b16d-heading">实名认证</text>
          <text class="b16d-text">当前状态：{{ identityLabel }}</text>
          <text class="b16d-text">{{ progress.conditions.real_name.note }}</text>
        </view>
        <view class="b16d-card">
          <text class="b16d-heading">分享 3 人消费</text>
          <text class="b16d-text">已消费被邀请人 {{ progress.conditions.share_three_consumers.consuming_invitee_count }} / 3</text>
          <text class="b16d-text">{{ progress.conditions.share_three_consumers.note }}</text>
        </view>
        <view class="b16d-card">
          <text class="b16d-heading">我的邀请</text>
          <text class="b16d-text">邀请码：{{ invite?.invite_code || '读取中' }}</text>
          <HomeButton class="b16d-action" @click="copyInvite">复制邀请码</HomeButton>
          <view class="member-gift-bind">
            <input class="member-gift-input" v-model="bindCode" placeholder="填写他人邀请码" />
            <HomeButton class="b16d-action" @click="bindInvite">绑定邀请关系</HomeButton>
          </view>
          <text v-if="invite?.bound" class="b16d-text">已绑定邀请人 {{ invite.bound.inviter_user_id }}</text>
        </view>
        <text class="b16d-note">奖励内容和数量确认前不开放领取。</text>
      </template>
    </view>
  </AppPageLayout>
</template>

<script setup>
import { computed, ref } from 'vue'
import { onLoad, onShow } from '@dcloudio/uni-app'
import AppListState from './AppListState.vue'
import AppNavBar from './AppNavBar.vue'
import AppPageLayout from './AppPageLayout.vue'
import HomeButton from './HomeButton.vue'
import { consumerApi } from '../api/consumer.js'
import { showConsumerToast } from '../utils/consumer-toast.js'
import { goConsumerLogin, isConsumerUnauthenticated, needsConsumerLogin } from '../utils/consumer-login.js'
import { customerFacingError } from '../utils/display-labels.js'

const loading = ref(true)
const error = ref('')
const progress = ref(null)
const invite = ref(null)
const bindCode = ref('')
const pendingInvite = ref('')

const identityLabel = computed(() => {
  const status = progress.value?.conditions?.real_name?.status
  if (status === 'verified') return '已通过'
  if (status === 'pending') return '待审核'
  if (status === 'rejected') return '未通过'
  return '未认证'
})

async function reload() {
  if (needsConsumerLogin()) {
    goConsumerLogin()
    return
  }
  loading.value = true
  error.value = ''
  try {
    progress.value = await consumerApi.memberGift.progress()
    invite.value = await consumerApi.memberGift.invite()
    if (pendingInvite.value && !invite.value?.bound) {
      bindCode.value = pendingInvite.value
    }
  } catch (err) {
    if (isConsumerUnauthenticated(err)) {
      goConsumerLogin()
      return
    }
    error.value = customerFacingError(err, '请稍后重试')
    progress.value = null
  } finally {
    loading.value = false
  }
}

async function bindInvite() {
  const code = String(bindCode.value || '').trim()
  if (!code) {
    showConsumerToast({ title: '请填写邀请码', icon: 'none' })
    return
  }
  try {
    invite.value = await consumerApi.memberGift.bind({ invite_code: code })
    showConsumerToast({ title: '邀请关系已绑定', icon: 'none' })
    await reload()
  } catch (err) {
    showConsumerToast({ title: customerFacingError(err, '绑定失败'), icon: 'none' })
  }
}

function copyInvite() {
  const code = invite.value?.invite_code
  if (!code) return
  uni.setClipboardData({
    data: code,
    success: () => showConsumerToast({ title: '邀请码已复制', icon: 'none' }),
  })
}

function goBack() {
  uni.navigateBack({ fail: () => uni.redirectTo({ url: '/pages/gifts/index' }) })
}

onLoad((query) => {
  pendingInvite.value = String(query?.invite || '').trim()
})

onShow(() => {
  reload()
})
</script>

<style scoped src="./b16-detail-page.css"></style>
<style scoped>
.member-gift-page { font-size: 1rem; }
.member-gift-bind { margin-top: 12px; }
.member-gift-input {
  min-height: 48px;
  padding: 0 12px;
  border: 1px solid #e4e0de;
  border-radius: 8px;
  margin-bottom: 12px;
  background: #fff;
}
.member-gift-page :deep(.b16d-action) {
  min-height: 48px;
}
</style>
