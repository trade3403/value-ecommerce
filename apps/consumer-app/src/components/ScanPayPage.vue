<template>
  <AppPageLayout class="sp-page" :show-tab-bar="false">
    <template #nav>
      <AppNavBar
        title="扫码支付"
        manual-back
        :back-icon="assetUrl('static/scan-pay/back.svg')"
        @back="back"
      />
    </template>

    <view class="sp-body">
        <view class="sp-card">
          <image
            class="sp-frame"
            :src="assetUrl('static/scan-pay/scan-frame.svg')"
            mode="aspectFit"
            aria-hidden="true"
          />
          <text class="sp-caption">{{ metaNote }}</text>
          <HomeButton class="sp-disabled" :class="{ 'is-ready': enabled && !scanning }" :disabled="!enabled || scanning" @click="startScan">
            {{ scanning ? '正在扫码…' : '打开摄像头扫码' }}
          </HomeButton>
        </view>

        <view class="sp-rules">
          <view class="sp-row">
            <view class="sp-icon-box">
              <image class="sp-icon" :src="assetUrl('static/scan-pay/payment-card.svg')" mode="aspectFit" />
            </view>
            <view class="sp-row-divider" aria-hidden="true" />
            <input
              class="sp-row-text"
              v-model="merchantId"
              placeholder="扫码结果或商家编号"
              aria-label="商家编号"
            />
          </view>
          <view class="sp-row">
            <view class="sp-icon-box">
              <image class="sp-icon" :src="assetUrl('static/scan-pay/shield-check.svg')" mode="aspectFit" />
            </view>
            <view class="sp-row-divider" aria-hidden="true" />
            <input
              class="sp-row-text"
              v-model="amount"
              placeholder="金额，如 100.00"
              aria-label="支付金额"
            />
          </view>
          <view class="sp-row">
            <view class="sp-icon-box">
              <image class="sp-icon" :src="assetUrl('static/scan-pay/warning.svg')" mode="aspectFit" />
            </view>
            <view class="sp-row-divider" aria-hidden="true" />
            <input
              class="sp-row-text"
              v-model="scanRaw"
              placeholder="摄像头不可用时粘贴二维码内容"
              aria-label="二维码内容"
              @blur="applyScanRaw"
            />
          </view>
        </view>

        <HomeButton
          class="sp-disabled"
          :class="{ 'is-ready': canPay }"
          :disabled="!canPay"
          @click="submitPay"
        >
          {{ paying ? '支付中…' : (enabled ? '确认扫码支付' : '扫码支付未开放') }}
        </HomeButton>

        <HomeButton class="sp-records" @click="openRecords">
          查看交易记录 ›
        </HomeButton>

        <view class="sp-hint">
          <image class="sp-hint-icon" :src="assetUrl('static/scan-pay/info.svg')" mode="aspectFit" />
          <text class="sp-hint-text">打开摄像头扫描商家码。摄像头不可用时，可粘贴二维码内容。</text>
        </view>
    </view>
  </AppPageLayout>
</template>

<script setup>
import {showConsumerToast} from "../utils/consumer-toast.js";

import { computed, onMounted, ref } from 'vue'
import AppNavBar from './AppNavBar.vue'
import AppPageLayout from './AppPageLayout.vue'
import HomeButton from './HomeButton.vue'
import { assetUrl } from '../utils/assets.js'
import { consumerApi } from '../api/consumer.js'
import { hasRealConsumerApi } from '../utils/consumer-api-mode.js'
import { customerFacingError, customerScanPayNote } from '../utils/display-labels.js'
import { openTabPage } from '../utils/tab.js'

const realApi = hasRealConsumerApi()
const enabled = ref(false)
const metaNote = ref('加载中…')
const merchantId = ref('')
const amount = ref('')
const scanRaw = ref('')
const paying = ref(false)
const scanning = ref(false)

const canPay = computed(() => (
  realApi && enabled.value && !paying.value
  && /^[A-Za-z0-9_-]{8,64}$/.test(merchantId.value.trim())
  && /^([1-9][0-9]{0,11}|0)\.[0-9]{2}$/.test(amount.value.trim())
))

onMounted(async () => {
  if (!realApi) {
    metaNote.value = '请先登录后使用扫码支付。'
    return
  }
  try {
    const data = await consumerApi.scanPay.meta()
    enabled.value = data?.enabled === true
    metaNote.value = customerScanPayNote(data?.note, data?.enabled === true)
  } catch (err) {
    metaNote.value = err?.message || '无法读取扫码能力'
  }
})

function parseScanPayload(raw) {
  const text = String(raw || '').trim()
  if (!text) return null
  try {
    const json = JSON.parse(text)
    if (json && typeof json === 'object') {
      const merchant = String(json.merchant_public_id || json.merchant || '').trim()
      const payAmount = String(json.amount || '').trim()
      if (merchant) return { merchant, amount: payAmount }
    }
  } catch { /* not json */ }
  try {
    const url = new URL(text)
    const merchant = (url.searchParams.get('merchant_public_id') || url.searchParams.get('merchant') || '').trim()
    const payAmount = (url.searchParams.get('amount') || '').trim()
    if (merchant) return { merchant, amount: payAmount }
  } catch { /* not url */ }
  if (/^[A-Za-z0-9_-]{8,64}$/.test(text)) return { merchant: text, amount: '' }
  return null
}

function applyParsed(parsed) {
  if (!parsed) {
    showConsumerToast({ title: '无法识别商家码', icon: 'none' })
    return
  }
  merchantId.value = parsed.merchant
  if (parsed.amount) amount.value = parsed.amount
}

function applyScanRaw() {
  if (!scanRaw.value.trim()) return
  applyParsed(parseScanPayload(scanRaw.value))
}

async function scanWithBrowserCamera() {
  if (typeof navigator === 'undefined' || !navigator.mediaDevices?.getUserMedia) {
    throw new Error('NO_CAMERA')
  }
  const Detector = typeof window !== 'undefined' ? window.BarcodeDetector : null
  if (!Detector) throw new Error('NO_DETECTOR')
  const stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } })
  const video = document.createElement('video')
  video.setAttribute('playsinline', 'true')
  video.srcObject = stream
  await video.play()
  const detector = new Detector({ formats: ['qr_code', 'code_128', 'ean_13'] })
  const deadline = Date.now() + 12000
  try {
    while (Date.now() < deadline) {
      const codes = await detector.detect(video)
      const value = codes?.[0]?.rawValue
      if (value) return String(value)
      await new Promise((resolve) => setTimeout(resolve, 250))
    }
    throw new Error('SCAN_TIMEOUT')
  } finally {
    stream.getTracks().forEach((track) => track.stop())
    video.srcObject = null
  }
}

async function startScan() {
  if (!enabled.value || scanning.value) return
  scanning.value = true
  try {
    let raw = ''
    try {
      const result = await new Promise((resolve, reject) => {
        uni.scanCode({
          onlyFromCamera: false,
          scanType: ['qrCode', 'barCode'],
          success: resolve,
          fail: reject,
        })
      })
      raw = String(result?.result || '')
    } catch {
      raw = await scanWithBrowserCamera()
    }
    scanRaw.value = raw
    applyParsed(parseScanPayload(scanRaw.value))
  } catch {
    metaNote.value = '当前环境无法调起摄像头，请粘贴二维码内容后支付。'
    showConsumerToast({ title: '请粘贴二维码内容', icon: 'none' })
  } finally {
    scanning.value = false
  }
}

async function submitPay() {
  if (!canPay.value) return
  paying.value = true
  try {
    const data = await consumerApi.scanPay.pay({
      merchant_public_id: merchantId.value.trim(),
      amount: amount.value.trim(),
      idempotency_key: `scan_${Date.now().toString(36)}`,
    })
    showConsumerToast({
      title: data?.state === 'verified_paid' ? `已支付 ${data.amount}` : '已提交',
      icon: 'none',
    })
  } catch (err) {
    showConsumerToast({ title: customerFacingError(err, '支付失败'), icon: 'none' })
  } finally {
    paying.value = false
  }
}

function openRecords() {
  uni.navigateTo({
    url: '/pages/transaction-records/index',
    fail: () => showConsumerToast({ title: '交易记录尚未接通', icon: 'none' }),
  })
}

function back() {
  uni.navigateBack({ fail: () => openTabPage('/pages/home/index') })
}
</script>

<style scoped src="./scan-pay-page.css"></style>
<style scoped>
.sp-row-text { flex: 1; min-width: 0; min-height: 48px; border: 0; background: transparent; font-size: 14px; font-weight: 650; color: #222; }
.sp-disabled.is-ready { color: #fff; background: var(--brand); pointer-events: auto; }
.sp-card .sp-disabled { margin-top: 12px; }
</style>
