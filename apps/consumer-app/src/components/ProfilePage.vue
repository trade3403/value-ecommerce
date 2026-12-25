<template>
  <AppPageLayout
    class="pf-page"
    :show-tab-bar="false"
    :footer-visible="false"
    adapt-keyboard
  >
    <template #nav>
      <AppNavBar
        title="个人资料"
        manual-back
        :back-icon="assetUrl('static/profile/back.svg')"
        @back="back"
      />
    </template>

    <view class="pf-body">
      <view class="pf-card">
        <HomeButton class="pf-row pf-avatar-row"
          aria-label="上传头像"
          :disabled="loading || uploadingAvatar"
          @click="chooseAvatar">
          <text class="pf-label">头像</text>
          <view class="pf-avatar-wrap">
            <image class="pf-avatar" :src="avatarSrc"
              mode="aspectFill" aria-label="用户头像" />
          </view>
        </HomeButton>

        <HomeButton class="pf-row pf-action-row"
          aria-label="修改昵称"
          :disabled="loading || savingNickname"
          @click="openNicknameDialog">
          <text class="pf-label">昵称</text>
          <text class="pf-value">{{ nickname || '未设置' }}</text>
          <image class="pf-chevron"
            :src="assetUrl('static/profile/chevron.svg')"
            mode="aspectFit" aria-hidden="true" />
        </HomeButton>

        <view class="pf-row">
          <text class="pf-label">账号</text>
          <text class="pf-value">{{ maskedLogin || '登录后查看' }}</text>
        </view>

        <view class="pf-row">
          <text class="pf-label">联系方式</text>
          <text class="pf-value">暂不可修改</text>
        </view>
      </view>

      <view v-if="loading || !authenticated"
        class="pf-notice" role="status">
        <text class="pf-notice-text">
          {{ loading ? '正在加载…' : noticeText }}
        </text>
      </view>
    </view>
  
<ConsumerChoiceDialog
 :options="consumerChoiceOptions"
 @choose="finishConsumerChoice"
/>
</AppPageLayout>
</template>

<script setup>
import {showConsumerToast} from "../utils/consumer-toast.js";

import ConsumerChoiceDialog from './ConsumerChoiceDialog.vue'
import {shallowRef as choiceRef,onUnmounted as choiceUnmounted} from 'vue'
import {onHide as choiceHide,onUnload as choiceUnload} from '@dcloudio/uni-app'

const consumerChoiceOptions=choiceRef(null)

function openConsumerChoice(options){
 if(consumerChoiceOptions.value)return
 consumerChoiceOptions.value=options
}

function finishConsumerChoice(result){
 const current=consumerChoiceOptions.value
 if(!current)return
 consumerChoiceOptions.value=null

 if(result.confirm){
  current.success?.(result)
 }
}

function closeConsumerChoice(){
 consumerChoiceOptions.value=null
}

choiceHide(closeConsumerChoice)
choiceUnload(closeConsumerChoice)
choiceUnmounted(closeConsumerChoice)


import { computed, ref } from 'vue'
import { onShow } from '@dcloudio/uni-app'
import AppNavBar from './AppNavBar.vue'
import AppPageLayout from './AppPageLayout.vue'
import HomeButton from './HomeButton.vue'
import { consumerApi } from '../api/consumer.js'
import { getConsumerToken } from '../api/client.js'
import { assetUrl, catalogMediaUrl } from '../utils/assets.js'
import { openTabPage } from '../utils/tab.js'
import { maskAccount } from '../utils/display-labels.js'
import { beginWriteGuard, endWriteGuard } from '../utils/global-state.js'

/**
 * B8-02 / C05-1：个人资料二级页。
 * GET /profile 读取本人公开编号、昵称与头像；PATCH 仅改昵称。
 * 头像走真实上传接口；手机/邮箱修改未开放，不得模拟成功。
 */
const loading = ref(false)
const authenticated = ref(false)
const publicId = ref('')
const loginName = ref('')
const nickname = ref('')
const createdAt = ref('')
const updatedAt = ref('')
const statusMessage = ref('登录后可查看个人资料。')
const editingNickname = ref(false)
const nicknameDraft = ref('')
const savingNickname = ref(false)
const uploadingAvatar = ref(false)
const avatarUrl = ref('')

const placeholderAvatar = assetUrl('static/profile/avatar-placeholder.svg')
const avatarSrc = computed(() => catalogMediaUrl(avatarUrl.value) || placeholderAvatar)

const heroCaption = computed(() => {
  if (loading.value) return '正在加载个人资料…'
  if (authenticated.value) {
    return nickname.value ? nickname.value : '未设置昵称'
  }
  return '当前为未登录状态'
})

const noticeText = computed(() => statusMessage.value)
const maskedLogin = computed(() => maskAccount(loginName.value))

const canSaveNickname = computed(() => {
  const trimmed = String(nicknameDraft.value || '').trim()
  if (!trimmed || trimmed.length > 80) return false
  if (/[\u0000-\u001F\u007F]/.test(trimmed)) return false
  return trimmed !== String(nickname.value || '').trim()
})

const profileRows = computed(() => {
  const loggedIn = authenticated.value
  return [
    {
      id: 'avatar',
      label: '头像',
      icon: 'static/profile/user.svg',
      value: loggedIn ? '暂不可修改' : '登录后查看',
      editable: false,
    },
    {
      id: 'nickname',
      label: '昵称',
      icon: 'static/profile/edit.svg',
      value: loggedIn
        ? (nickname.value || '未设置昵称')
        : '登录后查看',
      editable: loggedIn,
    },
    {
      id: 'contact',
      label: '联系方式',
      icon: 'static/profile/phone.svg',
      value: loggedIn ? '暂不可修改' : '登录后查看',
      editable: false,
    },
  ]
})

function back() {
  if (editingNickname.value) {
    cancelNicknameEdit()
    return
  }
  uni.navigateBack({ fail: () => openTabPage('/pages/mine/index') })
}

function goAccount() {
  uni.navigateTo({ url: '/pages/account/index' })
}

function toast(title) {
  showConsumerToast({ title, icon: 'none' })
}

function applyProfile(data = {}) {
  publicId.value = data.public_id == null ? '' : String(data.public_id)
  loginName.value = data.login == null ? '' : String(data.login)
  nickname.value = data.nickname == null ? '' : String(data.nickname)
  avatarUrl.value = data.avatar_url == null ? '' : String(data.avatar_url)
  createdAt.value = data.created_at == null ? '' : String(data.created_at)
  updatedAt.value = data.updated_at == null ? '' : String(data.updated_at)
}

function onRowClick(row) {
  if (!authenticated.value) {
    goAccount()
    return
  }
  if (row.id === 'nickname' && row.editable) {
    editingNickname.value = true
    nicknameDraft.value = nickname.value
    statusMessage.value = '昵称须为 1–80 个字符，去除首尾空白，不可含控制字符。'
    return
  }
  if (row.id === 'avatar') {
    chooseAvatar()
    return
  }
  if (row.id === 'contact') {
    toast('手机号与邮箱修改尚未开放')
    return
  }
}

function openNicknameDialog() {
  if (loading.value || savingNickname.value) return
  if (!authenticated.value) {
    goAccount()
    return
  }
  openConsumerChoice({
    title: '修改昵称',
    kind: 'input',
    content: nickname.value || '',
    placeholderText: '请输入昵称',
    confirmText: '保存',
    cancelText: '取消',
    confirmColor: '#C5221F',
    success: async (res) => {
      if (!res.confirm) return
      nicknameDraft.value = String(res.content || '').trim()
      if (!canSaveNickname.value) {
        if (nicknameDraft.value !== nickname.value) {
          toast('请输入有效昵称（1–80字）')
        }
        return
      }
      await saveNickname()
    }
  })
}

function cancelNicknameEdit() {
  editingNickname.value = false
  nicknameDraft.value = nickname.value
  statusMessage.value = nickname.value
    ? '已展示授权账户资料。'
    : '可设置昵称和头像；联系方式尚未开放。'
}

function guessImageMime(path, file) {
  const hinted = String(file?.type || '').toLowerCase()
  if (hinted === 'image/jpeg' || hinted === 'image/png' || hinted === 'image/webp') return hinted
  const name = String(file?.name || path || '').toLowerCase()
  if (name.endsWith('.png')) return 'image/png'
  if (name.endsWith('.webp')) return 'image/webp'
  return 'image/jpeg'
}

async function readChosenImage(path) {
  const response = await fetch(path)
  if (!response.ok) throw new Error('图片读取失败，请重新选择。')
  return response.arrayBuffer()
}

function chooseAvatar() {
  if (loading.value || uploadingAvatar.value) return
  if (!authenticated.value) {
    goAccount()
    return
  }
  uni.chooseImage({
    count: 1,
    sizeType: ['compressed'],
    sourceType: ['album', 'camera'],
    success: async (res) => {
      const path = Array.isArray(res.tempFilePaths) ? res.tempFilePaths[0] : ''
      const file = Array.isArray(res.tempFiles) ? res.tempFiles[0] : null
      if (!path) {
        toast('未选择图片')
        return
      }
      await uploadAvatar(path, file)
    },
    fail: () => toast('未选择图片'),
  })
}

async function uploadAvatar(path, file) {
  if (!beginWriteGuard('profile-avatar')) {
    toast('正在上传，请稍候')
    return
  }
  uploadingAvatar.value = true
  try {
    const bytes = await readChosenImage(path)
    const data = await consumerApi.profile.uploadAvatar(bytes, guessImageMime(path, file))
    applyProfile(data || {})
    statusMessage.value = '头像已更新。'
    toast('头像已保存')
  } catch (error) {
    if (error?.status === 401) {
      authenticated.value = false
      statusMessage.value = error?.message || '登录状态已失效，请重新登录。'
    } else {
      statusMessage.value = error?.message || '头像上传失败，请稍后重试。'
    }
    toast(statusMessage.value)
  } finally {
    uploadingAvatar.value = false
    endWriteGuard('profile-avatar')
  }
}

async function saveNickname() {
  if (!canSaveNickname.value || savingNickname.value) return
  const next = String(nicknameDraft.value || '').trim()
  if (!beginWriteGuard('profile-nickname')) {
    toast('正在保存，请稍候')
    return
  }
  savingNickname.value = true
  try {
    const data = await consumerApi.profile.updateNickname(next)
    applyProfile(data || {})
    editingNickname.value = false
    statusMessage.value = '昵称已更新。'
    toast('昵称已保存')
  } catch (error) {
    if (error?.status === 422) {
      statusMessage.value = error?.message || '昵称不符合要求，请修改后重试。'
    } else if (error?.status === 401) {
      authenticated.value = false
      statusMessage.value = error?.message || '登录状态已失效，请重新登录。'
      editingNickname.value = false
    } else {
      statusMessage.value = error?.message || '昵称保存失败，请稍后重试。'
    }
    toast(statusMessage.value)
  } finally {
    savingNickname.value = false
    endWriteGuard('profile-nickname')
  }
}

async function refreshProfile() {
  loading.value = true
  authenticated.value = false
  publicId.value = ''
  loginName.value = ''
  nickname.value = ''
  avatarUrl.value = ''
  createdAt.value = ''
  updatedAt.value = ''

  if (!getConsumerToken()) {
    statusMessage.value = '账户信息待授权'
    editingNickname.value = false
    loading.value = false
    return
  }

  try {
    const data = await consumerApi.profile.get()
    authenticated.value = true
    applyProfile(data || {})
    statusMessage.value = nickname.value
      ? '已展示授权账户资料。'
      : '可设置昵称和头像；联系方式尚未开放。'
  } catch (error) {
    authenticated.value = false
    editingNickname.value = false
    if (error?.status === 404 || error?.status === 503) {
      statusMessage.value = error?.message || '个人资料接口尚未可用。'
    } else {
      statusMessage.value = error?.message || '消费者服务当前无法验证登录状态。'
    }
  } finally {
    loading.value = false
  }
}

onShow(() => {
  refreshProfile()
})
</script>

<style scoped src="./profile-page.css"></style>
