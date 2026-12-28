<template>
  <AppPageLayout class="su-page" :show-tab-bar="false" adapt-keyboard>
    <template #nav>
    <view class="su-chrome">
      <AppNavBar
        title="客服中心"
        manual-back
        :back-icon="assetUrl('static/support/back.svg')"
        @back="back"
      />
    </view>
    </template>

    <view class="su-banner">
      <view class="su-banner-copy">
        <text class="su-banner-title">客服中心</text>
        <text class="su-banner-sub">为您提供服务支持</text>
      </view>
      <image
        class="su-art"
        :src="assetUrl('static/support/support-illustration.svg')"
        mode="aspectFit"
        aria-hidden="true"
      />
    </view>

    <view class="su-main">
        <HomeButton
          v-for="item in supportItems"
          :key="item.id"
          class="su-card"
          :class="{ 'is-disabled': !item.available }"
          :aria-disabled="!item.available"
          :disabled="!item.available"
          @click="openItem(item)"
        >
          <view class="su-icon-bg">
            <image class="su-icon" :src="assetUrl(item.icon)" mode="aspectFit" />
          </view>
          <view class="su-copy">
            <text class="su-title">{{ item.title }}</text>
            <text class="su-sub">{{ item.subtitle }}</text>
          </view>
          <image
            class="su-chevron"
            :src="assetUrl('static/support/chevron.svg')"
            mode="aspectFit"
            aria-hidden="true"
          />
        </HomeButton>

        <view v-if="useRealTickets" class="su-ticket-block">
          <text class="su-ticket-heading">提交客服工单</text>
          <view class="su-form">
            <input class="su-input" :value="ticketForm.subject" placeholder="主题（必填）" placeholder-class="su-placeholder" aria-label="工单主题" @input="e => ticketForm.subject = e.detail.value" />
            <textarea class="su-textarea" :value="ticketForm.body_text" placeholder="问题说明" placeholder-class="su-placeholder" aria-label="问题说明" maxlength="500" @input="e => ticketForm.body_text = e.detail.value" />
            <input class="su-input" :value="ticketForm.order_public_id" placeholder="关联订单号（可选）" placeholder-class="su-placeholder" aria-label="关联订单号" @input="e => ticketForm.order_public_id = e.detail.value.trim()" />
            <HomeButton class="su-submit" :disabled="ticketSubmitting" @click="createTicket">
              {{ ticketSubmitting ? '提交中…' : '提交工单' }}
            </HomeButton>
            <text class="su-form-hint">站内工单，客服在后台处理，不依赖第三方在线客服。</text>
          </view>
          <text v-if="ticketFormError" class="su-ticket-meta is-error">{{ ticketFormError }}</text>

          <text class="su-ticket-heading">我的工单</text>
          <text v-if="ticketError" class="su-ticket-meta">{{ ticketError }}</text>
          <text v-else-if="ticketLoading" class="su-ticket-meta">工单加载中…</text>
          <text v-else-if="!tickets.length" class="su-ticket-meta">暂无工单记录</text>
          <HomeButton
            v-for="ticket in tickets"
            :key="ticket.public_id || ticket.ticket_id"
            class="su-card su-ticket-row"
            @click="openTicket(ticket)"
          >
            <view class="su-copy su-copy-flush">
              <text class="su-title">{{ ticket.subject || '工单' }}</text>
              <text class="su-sub">状态 {{ supportStateLabel(ticket.state) }} · {{ supportCategoryLabel(ticket.category_code) }}</text>
            </view>
            <image
              class="su-chevron"
              :src="assetUrl('static/support/chevron.svg')"
              mode="aspectFit"
              aria-hidden="true"
            />
          </HomeButton>
          <view v-if="activeTicket" class="su-form su-ticket-detail">
            <text class="su-ticket-heading">工单详情</text>
            <text class="su-detail-title">{{ activeTicket.subject }}</text>
            <text class="su-ticket-meta">{{ supportStateLabel(activeTicket.state) }}</text>
            <text class="su-detail-body">{{ activeTicket.body_text || '无补充说明' }}</text>
            <text v-for="post in activeTicket.posts || []" :key="post.message_key" class="su-ticket-meta">{{ formatDisplayTime(post.created_at, '') }} · {{ post.body_text }}</text>
            <textarea class="su-textarea" :value="followup" placeholder="继续补充说明" placeholder-class="su-placeholder" aria-label="工单补充说明" maxlength="500" @input="e => followup = e.detail.value" />
            <HomeButton class="su-submit" :disabled="followupSubmitting" @click="sendFollowup">
              {{ followupSubmitting ? '发送中…' : '发送补充' }}
            </HomeButton>
          </view>
        </view>

        <text class="su-demo-note">{{ footerNote }}</text>
    </view>
  </AppPageLayout>
</template>

<script setup>
import {showConsumerToast} from "../utils/consumer-toast.js";

import { computed, onMounted, ref } from 'vue'
import AppNavBar from './AppNavBar.vue'
import AppPageLayout from './AppPageLayout.vue'
import HomeButton from './HomeButton.vue'
import { getConsumerToken } from '../api/client.js'
import { consumerApi } from '../api/consumer.js'
import { assetUrl } from '../utils/assets.js'
import { hasRealConsumerApi } from '../utils/consumer-api-mode.js'
import { formatDisplayTime, supportCategoryLabel, supportStateLabel } from '../utils/display-labels.js'
import { openTabPage } from '../utils/tab.js'

/**
 * B7-03 客服中心：二级页，无底部 TabBar。
 * 真实 API 时加载本人工单列表；帮助入口仍走 FAQ。
 */
const useRealTickets = computed(() => hasRealConsumerApi() && Boolean(getConsumerToken()))
const tickets = ref([])
const ticketLoading = ref(false)
const ticketError = ref('')
const ticketSubmitting = ref(false)
const ticketFormError = ref('')
const ticketForm = ref({
  order_public_id: '',
  subject: '',
  body_text: '',
  category_code: 'general',
})
const activeTicket = ref(null)
const followup = ref('')
const followupSubmitting = ref(false)

const supportItems = computed(() => [
  {
    id: 'online',
    title: '在线客服',
    subtitle: '提交站内工单，由平台处理',
    icon: 'static/support/headset.svg',
    available: true,
    path: '',
    message: '',
  },
  {
    id: 'ticket',
    title: '售后进度',
    subtitle: useRealTickets.value ? '查看售后申请' : '查看演示售后记录',
    icon: 'static/support/work-order.svg',
    available: true,
    path: '/pages/after-sales-records/index',
    message: '',
  },
  {
    id: 'help',
    title: '常见问题',
    subtitle: '帮助中心',
    icon: 'static/support/help.svg',
    available: true,
    path: '/pages/faq/index',
    message: '',
  },
  {
    id: 'feedback',
    title: '意见反馈',
    subtitle: '提交建议与问题',
    icon: 'static/support/work-order.svg',
    available: true,
    path: '/pages/feedback/index',
    message: '',
  },
])

const footerNote = computed(() => (
  useRealTickets.value
    ? '客服以站内工单和常见问题提供支持；处理结果在工单详情查看。'
    : '请登录后提交工单；常见问题可先自行查阅。'
))

async function loadTickets() {
  if (!useRealTickets.value) return
  ticketLoading.value = true
  ticketError.value = ''
  try {
    const data = await consumerApi.support.listInquiries({ page: 1, page_size: 20 })
    tickets.value = Array.isArray(data?.items) ? data.items : []
  } catch (error) {
    const code = error?.code || error?.message || ''
    if (code === 'CAPABILITY_DISABLED' || String(error?.status) === '503') {
      ticketError.value = '工单能力暂未开放'
      tickets.value = []
    } else if (code === 'UNAUTHENTICATED' || String(error?.status) === '401') {
      ticketError.value = '请先登录后查看工单'
      tickets.value = []
    } else {
      ticketError.value = '工单加载失败，请稍后重试'
      tickets.value = []
    }
  } finally {
    ticketLoading.value = false
  }
}

async function createTicket() {
  if (!useRealTickets.value || ticketSubmitting.value) return
  const order = String(ticketForm.value.order_public_id || '').trim().toLowerCase()
  const subject = String(ticketForm.value.subject || '').trim()
  const bodyText = String(ticketForm.value.body_text || '').trim()
  const category = String(ticketForm.value.category_code || '').trim() || 'general'
  if (!subject) {
    ticketFormError.value = '请填写主题'
    return
  }
  ticketSubmitting.value = true
  ticketFormError.value = ''
  try {
    const data = await consumerApi.support.createInquiry({
      inquiry_key: `ui_${Date.now().toString(36)}`,
      category_code: category,
      subject,
      body_text: bodyText,
      order_public_id: order || undefined,
    })
    showConsumerToast({
      title: data?.replayed ? '工单已存在（幂等）' : '工单已提交',
      icon: 'none',
    })
    ticketForm.value.subject = ''
    ticketForm.value.body_text = ''
    await loadTickets()
  } catch (error) {
    ticketFormError.value = error?.message || error?.code || '提交失败'
  } finally {
    ticketSubmitting.value = false
  }
}

async function openTicket(ticket) {
  if (!ticket?.public_id) return
  try {
    activeTicket.value = await consumerApi.support.inquiryDetail(ticket.public_id)
  } catch {
    showConsumerToast({ title: '工单详情暂不可用', icon: 'none' })
  }
}

async function sendFollowup() {
  const text = String(followup.value || '').trim()
  if (!activeTicket.value?.public_id || !text || followupSubmitting.value) return
  followupSubmitting.value = true
  try {
    activeTicket.value = await consumerApi.support.inquiryPost(activeTicket.value.public_id, {
      message_key: `ui_${Date.now().toString(36)}`,
      body_text: text,
    })
    followup.value = ''
    await loadTickets()
  } catch (error) {
    showConsumerToast({ title: error?.message || '补充失败', icon: 'none' })
  } finally {
    followupSubmitting.value = false
  }
}

function openItem(item) {
  if (item?.id === 'online') {
    showConsumerToast({ title: '请在下方提交工单', icon: 'none' })
    return
  }
  if (!item?.available || !item?.path) {
    showConsumerToast({ title: item?.message || '请使用工单或常见问题', icon: 'none' })
    return
  }
  uni.navigateTo({
    url: item.path,
    fail: () => showConsumerToast({ title: item.message || '入口尚未接通', icon: 'none' }),
  })
}

function back() {
  uni.navigateBack({ fail: () => openTabPage('/pages/home/index') })
}

onMounted(() => {
  loadTickets()
})
</script>

<style scoped src="./support-page.css"></style>
