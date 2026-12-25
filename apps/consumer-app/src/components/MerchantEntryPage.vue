<template>
  <AppPageLayout class="me-page" :show-tab-bar="false" adapt-keyboard>
    <template #nav>
    <view class="me-chrome">
      <AppNavBar
        title="商家入驻"
        manual-back
        :back-icon="assetUrl('static/merchant-entry/back.svg')"
        @back="back"
      />

      <view class="me-banner">
        <view class="me-wave" aria-hidden="true" />
        <text class="me-banner-title">商家入驻申请</text>
        <image
          class="me-art"
          :src="assetUrl('static/merchant-entry/storefront.svg')"
          mode="aspectFit"
          aria-hidden="true"
        />
      </view>
    </view>
    </template>

    <view class="me-body">
        <view class="me-card">
          <view class="me-card-heading">
            <image
              class="me-heading-icon"
              :src="assetUrl('static/merchant-entry/store.svg')"
              mode="aspectFit"
            />
            <text class="me-heading-text">提交入驻资料</text>
          </view>

          <label class="me-field">
            <text class="me-field-label">店铺名称</text>
            <input class="me-input" v-model="shopName" maxlength="160" placeholder="请输入店铺名称" aria-label="店铺名称" />
          </label>
          <label class="me-field">
            <text class="me-field-label">登记主体</text>
            <input class="me-input" v-model="legalName" maxlength="200" placeholder="请输入登记主体名称" aria-label="登记主体" />
          </label>
          <label class="me-field">
            <text class="me-field-label">联系人</text>
            <input class="me-input" v-model="contactName" maxlength="100" placeholder="请输入联系人" aria-label="联系人" />
          </label>
          <label class="me-field">
            <text class="me-field-label">联系电话</text>
            <input class="me-input" v-model="contactPhone" maxlength="32" placeholder="请输入联系电话" aria-label="联系电话" />
          </label>
          <label class="me-field">
            <text class="me-field-label">经营地址</text>
            <input class="me-input" v-model="businessAddress" maxlength="500" placeholder="请输入经营地址" aria-label="经营地址" />
          </label>
        </view>

        <text class="me-demo-note">{{ message }}</text>

        <HomeButton class="me-apply" :class="{ 'is-ready': canSubmit }" :disabled="!canSubmit || busy" :aria-disabled="!canSubmit || busy ? 'true' : 'false'" @click="submit">
          {{ busy ? '正在提交…' : '提交入驻申请' }}
        </HomeButton>

        <HomeButton class="me-progress" @click="openProgress">
          查看入驻进度 ›
        </HomeButton>
    </view>
  </AppPageLayout>
</template>

<script setup>
import {showConsumerToast} from "../utils/consumer-toast.js";

import { computed, ref } from 'vue'
import { onShow } from '@dcloudio/uni-app'
import AppNavBar from './AppNavBar.vue'
import AppPageLayout from './AppPageLayout.vue'
import HomeButton from './HomeButton.vue'
import { consumerApi } from '../api/consumer.js'
import { getConsumerToken } from '../api/client.js'
import { assetUrl } from '../utils/assets.js'
import { openTabPage } from '../utils/tab.js'

const shopName = ref('')
const legalName = ref('')
const contactName = ref('')
const contactPhone = ref('')
const businessAddress = ref('')
const busy = ref(false)
const message = ref('登录后可提交入驻申请。审核通过后可用原账号登录商家工作台发布商品。')

function refreshJoinMessage() {
  message.value = getConsumerToken()
    ? '请填写店铺资料后提交入驻申请。审核通过后可用原账号登录商家工作台。'
    : '登录后可提交入驻申请。审核通过后可用原账号登录商家工作台。'
}

onShow(() => {
  refreshJoinMessage()
})

const canSubmit = computed(() => (
  shopName.value.trim() && legalName.value.trim() && contactName.value.trim()
  && contactPhone.value.trim() && businessAddress.value.trim() && !busy.value
))

async function submit() {
  if (!canSubmit.value) return
  if (!getConsumerToken()) {
    message.value = '请先登录后再提交入驻申请。'
    uni.navigateTo({ url: '/pages/account/index?mode=login' })
    return
  }
  busy.value = true
  message.value = '正在提交入驻申请…'
  try {
    const result = await consumerApi.merchantOnboarding.apply({
      shop_name: shopName.value.trim(),
      legal_name: legalName.value.trim(),
      merchant_kind: 'enterprise',
      contact_name: contactName.value.trim(),
      contact_phone: contactPhone.value.trim(),
      business_address: businessAddress.value.trim(),
    })
    message.value = '申请已提交，等待平台审核。申请编号 ' + (result?.request_id || '')
    showConsumerToast({ title: '申请已提交', icon: 'success' })
    openProgress()
  } catch (error) {
    message.value = error?.code === 'ALREADY_APPLIED'
      ? '你已有进行中或已通过的入驻申请，请查看进度。'
      : (error?.message || '提交失败，请稍后重试。')
  } finally {
    busy.value = false
  }
}

function openProgress() {
  uni.navigateTo({
    url: '/pages/merchant-progress/index',
    fail: () => showConsumerToast({ title: '入驻进度尚未接通', icon: 'none' }),
  })
}

function back() {
  uni.navigateBack({ fail: () => openTabPage('/pages/home/index') })
}
</script>

<style scoped src="./merchant-entry-page.css"></style>
