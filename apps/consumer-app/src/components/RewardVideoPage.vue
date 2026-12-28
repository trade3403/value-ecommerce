<template>
  <AppPageLayout class="rv-page" :show-tab-bar="false">
    <template #nav>
      <AppNavBar
        title="激励视频"
        manual-back
        :back-icon="assetUrl('static/reward-video/back.svg')"
        @back="back"
      />
    </template>

    <view class="rv-body">
        <view class="rv-banner" aria-hidden="false">
          <image
            class="rv-banner-art"
            :src="assetUrl('static/reward-video/banner-art.svg')"
            mode="aspectFill"
          />
          <text class="rv-banner-caption">{{ bannerCaption }}</text>
        </view>

        <view class="rv-rules">
          <view class="rv-row">
            <view class="rv-icon-box">
              <image
                class="rv-icon"
                :src="assetUrl('static/reward-video/rule-video.svg')"
                mode="aspectFit"
              />
            </view>
            <view class="rv-divider" aria-hidden="true" />
            <text class="rv-row-text">{{ watchRuleText }}</text>
          </view>
          <view class="rv-row">
            <view class="rv-icon-box">
              <image
                class="rv-icon"
                :src="assetUrl('static/reward-video/points.svg')"
                mode="aspectFit"
              />
            </view>
            <view class="rv-divider" aria-hidden="true" />
            <text class="rv-row-text">{{ rewardRuleText }}</text>
          </view>
        </view>

        <view v-if="dailyUsed !== null && rule?.configured"
          class="rv-daily-summary">
          <text>今日已获得消费值</text>
          <text class="rv-daily-value">
            {{ dailyUsed }} / {{ rule.daily_cap_units }}
          </text>
        </view>

        <view v-if="playerError" class="rv-player-error">
          <text>{{ playerError }}</text>
        </view>

        <AppListState
          v-if="loading"
          kind="loading"
          title="正在加载激励视频…"
        />
        <AppListState
          v-else-if="error"
          kind="error"
          :title="error"
          action-label="重试"
          @action="reload"
        />
        <AppListState
          v-else-if="realApi && !clips.length && !campaigns.length"
          kind="empty"
          title="暂无已发布激励视频"
          description="暂时没有可观看的视频，请稍后再来。"
        />
        <view v-else class="rv-list">
          <view v-for="clip in clips" :key="clip.video_key" class="rv-card"
            :class="{ 'rv-card-active': activeKey === clip.video_key }">
            <view v-if="activeKey === clip.video_key" class="rv-player-wrap">
              <video
                class="rv-player"
                :src="playbackPath"
                controls
                :show-center-play-btn="true"
                object-fit="contain"
                @timeupdate="onTimeUpdate"
                @play="onPlay"
                @pause="onPause"
                @ended="onEnded"
                @seeking="onSeeking"
                @error="onPlayerError"
                :show-progress="false"
                :enable-progress-gesture="false"
              />
              <text class="rv-watch-progress">有效观看 {{ watchedSeconds }} / {{ minWatch }} 秒</text>
            </view>
            <template v-else>
              <image class="rv-cover" :src="assetUrl('static/reward-video/banner-art.svg')" mode="aspectFill" />
            </template>
            <view class="rv-card-copy">
              <text class="rv-card-title">{{ clip.title }}</text>
              <text class="rv-card-meta">{{ clip.duration_text || `${clip.duration_seconds}s` }} · 平台片源</text>
              <HomeButton
                v-if="activeKey !== clip.video_key"
                class="rv-watch"
                :disabled="starting || claiming || !rewardEnabled"
                @click="selectClip(clip)"
              >
                {{ starting ? '正在准备…' : '开始观看' }}
              </HomeButton>
              <HomeButton
                v-else
                class="rv-watch"
                :class="{ 'is-disabled': !canClaim }"
                :disabled="!canClaim || claiming"
                @click="claimReward"
              >
                {{ claimed ? '本次奖励已到账' : claiming ? '领取中…' : canClaim ? '领取消费值' : `继续观看（还差 ${remain} 秒）` }}
              </HomeButton>
            </view>
          </view>
        </view>

        <view v-if="campaigns.length" class="rv-list">
          <text class="rv-card-title">商家激励广告</text>
          <view v-for="item in campaigns" :key="item.campaign_id" class="rv-card">
            <view class="rv-card-copy">
              <text class="rv-card-title">{{ item.title }}</text>
              <text class="rv-card-meta">商家激励广告 · 有效观看 {{ item.min_watch_seconds }} 秒 · 奖励 {{ item.reward_units }} 消费值</text>
              <HomeButton
                class="rv-watch"
                :disabled="campaignStarting || campaignClaiming || campaignCancelBusy || !!campaignSession"
                @click="startCampaign(item)"
              >
                {{ campaignStarting ? '正在准备…' : campaignSession ? '观看进行中' : '开始观看商家广告' }}
              </HomeButton>
            </view>
          </view>
          <view v-if="campaignSession" class="rv-player-wrap">
            <video
              id="rv-campaign-player"
              class="rv-player"
              :src="campaignPath"
              controls
              object-fit="contain"
              :show-progress="false"
              :enable-progress-gesture="false"
              @timeupdate="onCampaignTime"
              @play="onCampaignPlay"
              @ended="onCampaignEnded"
              @pause="onCampaignPause"
              @seeking="onCampaignSeeking"
              @seeked="onCampaignSeeked"
              @error="onCampaignError"
              @loadedmetadata="onCampaignMeta"
            />
            <text class="rv-watch-progress">有效观看 {{ campaignWatched }} / {{ campaignSession.min_watch_seconds }} 秒</text>
            <HomeButton class="rv-watch" :disabled="!campaignReady || campaignClaiming" @click="claimCampaign">
              {{ campaignClaimed ? '本次奖励已到账' : campaignReady ? '领取消费值' : '继续观看' }}
            </HomeButton>
            <HomeButton class="rv-watch" :disabled="campaignCancelBusy || campaignClaiming" @click="() => cancelCampaign()">取消观看</HomeButton>
          </view>
        </view>
        <view v-else-if="realApi && campaignNote" class="rv-daily-summary">
          <text>{{ campaignNote }}</text>
        </view>

        <text class="rv-demo-note">{{ footerNote }}</text>

        <HomeButton class="rv-records" @click="openRecords">
          观看记录 ›
        </HomeButton>
    </view>
  </AppPageLayout>
</template>

<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { onHide } from '@dcloudio/uni-app'
import { showConsumerToast } from '../utils/consumer-toast.js'
import AppListState from './AppListState.vue'
import AppNavBar from './AppNavBar.vue'
import AppPageLayout from './AppPageLayout.vue'
import HomeButton from './HomeButton.vue'
import { consumerApi } from '../api/consumer.js'
import { assetUrl, catalogMediaUrl } from '../utils/assets.js'
import { hasRealConsumerApi } from '../utils/consumer-api-mode.js'
import { customerFacingError } from '../utils/display-labels.js'
import { openTabPage } from '../utils/tab.js'
import {
  nextCampaignProgressPayload,
  restoreCampaignWatchState,
  boundCancelTarget
} from '../utils/reward-campaign-progress.js'

const realApi = hasRealConsumerApi()
const loading = ref(false)
const starting = ref(false)
const claiming = ref(false)
const error = ref('')
const playerError = ref('')
const clips = ref([])
const rule = ref(null)
const rewardEnabled = ref(false)
const catalogNote = ref('')
const activeKey = ref('')
const session = ref(null)
const playbackPath = ref('')
const playing = ref(false)
const claimed = ref(false)
const dailyUsed = ref(null)
const campaigns = ref([])
const campaignNote = ref('')
const campaignSession = ref(null)
const campaignPath = ref('')
const campaignStarting = ref(false)
const campaignClaiming = ref(false)
const campaignClaimed = ref(false)
const campaignReady = ref(false)
const campaignWatched = ref(0)
const campaignPlaying = ref(false)
let campaignPosition = 0
let campaignGeneration = 0
let campaignQueue = Promise.resolve()
let campaignTimer = null
let campaignHeartbeatPending = false
let campaignPendingProgress = null
let campaignCancelBusy = false
let campaignRestorePhase = 'idle'
let campaignRestoreTimer = null
let campaignPlayer = null
const CAMPAIGN_RESTORE_TIMEOUT_MS = 8000
const CAMPAIGN_RESTORE_TOLERANCE_MS = 800
const CAMPAIGN_RESUME_KEY = 've_campaign_watch_resume'

let generation = 0
let timer = null
let positionMs = 0
let queue = Promise.resolve()
let heartbeatPending = false

const minWatch = computed(() =>
  Number(session.value?.required_watch_ms ||
    Number(rule.value?.min_watch_seconds || 0)*1000)/1000
)

const watchedSeconds = computed(() =>
  Math.floor(Number(session.value?.valid_watch_ms || 0)/1000)
)

const remain = computed(() =>
  Math.max(0,Math.ceil(
    minWatch.value -
    Number(session.value?.valid_watch_ms || 0)/1000
  ))
)

const canClaim = computed(() =>
  realApi &&
  rewardEnabled.value &&
  session.value?.state === 'ready' &&
  session.value?.can_claim === true &&
  !claiming.value &&
  !claimed.value
)

const bannerCaption = computed(() =>
  rewardEnabled.value
    ? '有效观看视频 · 领取消费值奖励'
    : (catalogNote.value || '激励视频奖励暂未开放')
)

const watchRuleText = computed(() =>
  minWatch.value > 0
    ? `有效观看不少于 ${minWatch.value} 秒`
    : '有效观看条件暂未公布'
)

const rewardRuleText = computed(() =>
  rule.value?.configured
    ? `每次奖励 ${rule.value.reward_units} 消费值，日上限 ${rule.value.daily_cap_units}`
    : '消费值规则待配置'
)

const footerNote = computed(() =>
  '有效观看时间及奖励以服务端核验结果为准。'
)

function toast(title) {
  showConsumerToast({title,icon:'none'})
}

function stopTick() {
  if(timer !== null) {
    clearInterval(timer)
    timer = null
  }
}

function resetPlayer(message = '') {
  generation++
  stopTick()
  playing.value = false
  activeKey.value = ''
  playbackPath.value = ''
  session.value = null
  claimed.value = false
  positionMs = 0
  playerError.value = message
  queue = Promise.resolve()
  heartbeatPending = false
}

function validSession(data) {
  return data &&
    /^[a-f0-9]{64}$/.test(data.session_key || '') &&
    Number.isSafeInteger(data.valid_watch_ms) &&
    Number.isSafeInteger(data.required_watch_ms) &&
    Number.isSafeInteger(data.last_sequence) &&
    data.valid_watch_ms >= 0 &&
    data.required_watch_ms > 0 &&
    data.valid_watch_ms <= data.required_watch_ms &&
    data.last_sequence >= 0 &&
    ['created','playing','paused','ready','cancelled','claimed']
      .includes(data.state)
}

function safePlaybackPath(path,key) {
  if(typeof path !== 'string') return false

  const prefix =
    `/api/app/v1/reward-videos/${encodeURIComponent(key)}/content?playback_token=`

  return path.startsWith(prefix) &&
    /^[a-f0-9]{64}$/.test(path.slice(prefix.length))
}

async function reload() {
  loading.value = true
  error.value = ''

  try {
    if(!realApi) {
      clips.value = []
      rewardEnabled.value = false
      return
    }

    const data = await consumerApi.rewardVideos.catalog()

    clips.value = Array.isArray(data?.items)
      ? data.items : []

    try {
      const ads = await consumerApi.rewardCampaigns.catalog()
      campaigns.value = Array.isArray(ads?.items) ? ads.items : []
      campaignNote.value = ads?.delivery_enabled
        ? (campaigns.value.length ? '' : '暂无可投放的商家激励广告')
        : '商家激励广告尚未正式启用'
      await resumeCampaignAfterReload()
    } catch {
      campaigns.value = []
      campaignNote.value = '商家激励广告暂时无法加载'
    }

    rule.value = data?.rule || null
    rewardEnabled.value = data?.reward_enabled === true
    catalogNote.value = data?.note || ''

    dailyUsed.value = data?.daily_used == null
      ? null : String(data.daily_used)

    if(activeKey.value &&
      !clips.value.some(c=>c.video_key===activeKey.value)) {
      resetPlayer('当前视频已下架')
    }

  } catch(err) {
    error.value = customerFacingError(
      err,'无法加载激励视频'
    )

    clips.value = []
    rewardEnabled.value = false
    resetPlayer()

  } finally {
    loading.value = false
  }
}

async function selectClip(clip) {
  if(starting.value || claiming.value) return

  if(!rewardEnabled.value) {
    toast('激励视频奖励暂未开放')
    return
  }

  resetPlayer()

  const current = generation
  starting.value = true

  try {
    const data = await consumerApi.rewardVideos.watchStart({
      video_key: clip.video_key
    })

    if(current !== generation) return

    if(!validSession(data) ||
      !safePlaybackPath(data.play_path,clip.video_key)) {
      throw new Error('INVALID_WATCH_SESSION')
    }

    session.value = data
    playbackPath.value = catalogMediaUrl(data.play_path)
    activeKey.value = clip.video_key

  } catch(err) {
    if(current === generation) {
      resetPlayer(customerFacingError(
        err,'暂时无法开始观看'
      ))
    }

  } finally {
    starting.value = false
  }
}

function onTimeUpdate(e) {
  const seconds = Number(
    e?.detail?.currentTime ??
    e?.target?.currentTime ??
    0
  )

  if(Number.isFinite(seconds) && seconds >= 0) {
    positionMs = Math.floor(seconds*1000)
  }
}

function sendProgress(action) {
  const current = generation
  const position = positionMs

  queue = queue.then(async () => {
    if(current !== generation || !session.value) return

    const before = session.value

    if(['ready','claimed','cancelled'].includes(before.state)) {
      return
    }

    const sequence = before.last_sequence+1

    const data = await consumerApi.rewardVideos.watchProgress({
      session_key: before.session_key,
      sequence,
      position_ms: position,
      action
    })

    if(current !== generation) return

    if(!validSession(data) ||
      data.session_key !== before.session_key ||
      data.last_sequence !== sequence ||
      data.valid_watch_ms < before.valid_watch_ms) {
      throw new Error('INVALID_WATCH_PROGRESS')
    }

    session.value = data

    if(data.state === 'cancelled') {
      resetPlayer('播放中断或进度异常，请重新观看')
      return
    }

    if(data.state === 'ready') {
      stopTick()
    }

  }).catch(err => {
    if(current === generation) {
      resetPlayer(customerFacingError(
        err,'观看核验中断，请重新观看'
      ))
    }
  })

  return queue
}

async function onPlay() {
  if(playing.value || !session.value) return

  playing.value = true

  const current = generation

  await sendProgress('play')

  if(current !== generation ||
    !playing.value ||
    session.value?.state !== 'playing') return

  stopTick()

  timer = setInterval(() => {
    if(playing.value &&
      session.value?.state==='playing' &&
      !heartbeatPending) {
      heartbeatPending = true
      const activeGeneration = generation
      sendProgress('heartbeat').finally(()=>{
        if(activeGeneration===generation) {
          heartbeatPending = false
        }
      })
    }
  },2000)
}

function onPause() {
  if(!playing.value) return

  playing.value = false
  stopTick()

  sendProgress('pause')
}

function onEnded() {
  playing.value = false
  stopTick()

  if(session.value?.state === 'playing') {
    sendProgress('ended')
  }
}

function onSeeking() {
  if(session.value &&
    !['ready','claimed'].includes(session.value.state)) {
    resetPlayer('请正常播放视频，快进后需要重新观看')
  }
}

function onPlayerError() {
  resetPlayer('视频播放失败，请重新观看')
}

async function claimReward() {
  if(!canClaim.value) return

  const current = generation
  const key = session.value.session_key

  claiming.value = true

  try {
    const data = await consumerApi.rewardVideos.claim({
      session_key:key
    })

    if(data?.credited !== true ||
      !/^[1-9][0-9]*$/.test(
        String(data.contribution_entry_id || '')
      ) ||
      !/^[1-9][0-9]*$/.test(
        String(data.reward_units || '')
      )) {
      throw new Error('REWARD_NOT_CONFIRMED')
    }

    if(current !== generation) return

    claimed.value = true
    stopTick()

    if(data.daily_used != null) {
      dailyUsed.value = String(data.daily_used)
    }

    toast(data.replayed
      ? '本次奖励已到账'
      : `已到账 ${data.reward_units} 消费值`
    )

    await reload()

  } catch(err) {
    if(current === generation) {
      toast(customerFacingError(err,'领取失败，请重试'))
    }

  } finally {
    claiming.value = false
  }
}

function interrupt(releaseCampaign=false) {
  if(activeKey.value || starting.value) {
    resetPlayer('观看已中断，请重新开始')
  }

  if(
    releaseCampaign
    && (campaignSession.value || campaignStarting.value)
  ) {
    cancelCampaign(true)
  }
}

function pauseCampaignForHide() {
  if(!campaignSession.value) return
  campaignPlaying.value = false
  stopCampaignTick()
  sendCampaignProgress('paused')
}

function visibilityChanged() {
  if(typeof document !== 'undefined' && document.hidden) {
    interrupt()
    pauseCampaignForHide()
  }
}

function safeCampaignPath(path) {
  const prefix = '/api/app/v1/reward-campaigns/content?playback_token='
  return typeof path === 'string' &&
    path.startsWith(prefix) &&
    /^[a-f0-9]{64}$/.test(path.slice(prefix.length))
}

function stopCampaignTick() {
  if(campaignTimer) {
    clearInterval(campaignTimer)
    campaignTimer = null
  }
}

function persistCampaignResume(item) {
  if(typeof sessionStorage === 'undefined' || !item) return
  const merchantId = String(item.merchant_id || '')
  const campaignId = String(item.campaign_id || '')
  if(!merchantId || !campaignId) return
  sessionStorage.setItem(CAMPAIGN_RESUME_KEY, JSON.stringify({
    merchant_id: merchantId,
    campaign_id: campaignId
  }))
}

function clearCampaignResume() {
  if(typeof sessionStorage === 'undefined') return
  sessionStorage.removeItem(CAMPAIGN_RESUME_KEY)
}

function readCampaignResume() {
  if(typeof sessionStorage === 'undefined') return null
  try {
    const saved = JSON.parse(sessionStorage.getItem(CAMPAIGN_RESUME_KEY) || 'null')
    if(!saved?.merchant_id || !saved?.campaign_id) return null
    return saved
  } catch {
    return null
  }
}

function campaignVideoElement() {
  if(typeof document === 'undefined') return null
  const root = document.getElementById('rv-campaign-player')
  if(!root) return null
  if(root.tagName === 'VIDEO') return root
  return root.querySelector('video')
}

function readNativeCampaignPosition() {
  const video = campaignVideoElement()
  if(!video || !Number.isFinite(video.currentTime)) return null
  return Math.floor(video.currentTime * 1000)
}

function armCampaignRestoreTimeout() {
  if(campaignRestoreTimer) clearTimeout(campaignRestoreTimer)
  campaignRestoreTimer = setTimeout(() => {
    if(campaignRestorePhase !== 'restoring') return
    const reached = readNativeCampaignPosition()
    if(reached != null) campaignRestoreReached(reached)
    if(campaignRestorePhase === 'restoring') failCampaignRestore()
  }, CAMPAIGN_RESTORE_TIMEOUT_MS)
}

function applyCampaignSession(data, item=null) {
  campaignSession.value = data
  campaignPath.value = catalogMediaUrl(data.play_path)
  const restored = restoreCampaignWatchState(data)
  campaignWatched.value = Math.floor(restored.valid_watch_ms/1000)
  campaignReady.value = restored.ready
  campaignPosition = restored.last_position_ms
  campaignPendingProgress = null
  persistCampaignResume(item || {
    merchant_id: data.merchant_id,
    campaign_id: data.campaign_id
  })
  clearCampaignRestore()
  if(restored.last_position_ms > 0) {
    campaignRestorePhase = 'restoring'
    armCampaignRestoreTimeout()
  }
}

function clearCampaignRestore() {
  campaignRestorePhase = 'idle'
  if(campaignRestoreTimer) {
    clearTimeout(campaignRestoreTimer)
    campaignRestoreTimer = null
  }
}

function failCampaignRestore() {
  clearCampaignRestore()
  cancelCampaign(true)
  toast('无法恢复播放位置，请重新观看')
}

function campaignRestoreReached(positionMs) {
  if(campaignRestorePhase !== 'restoring' || !campaignSession.value) return
  const target = Number(campaignSession.value.last_position_ms||0)
  if(
    Math.abs(positionMs - target) <= CAMPAIGN_RESTORE_TOLERANCE_MS
    || positionMs >= target
  ) {
    clearCampaignRestore()
  }
}

function resetCampaign(message) {
  campaignGeneration += 1
  stopCampaignTick()
  campaignPlaying.value = false
  campaignHeartbeatPending = false
  campaignPendingProgress = null
  campaignSession.value = null
  campaignPath.value = ''
  campaignReady.value = false
  campaignClaimed.value = false
  campaignWatched.value = 0
  campaignPosition = 0
  clearCampaignRestore()
  campaignCancelBusy = false
  clearCampaignResume()
  if(message) toast(message)
}

function campaignRequestKey() {
  return `cs${Date.now().toString(36)}${Math.random().toString(36).slice(2,10)}`
}

async function startCampaign(item) {
  if(campaignStarting.value || campaignClaiming.value || campaignCancelBusy || campaignSession.value) return
  const current = campaignGeneration
  campaignStarting.value = true
  campaignClaimed.value = false
  campaignReady.value = false
  campaignWatched.value = 0
  const requestKey = campaignRequestKey()
  try {
    const data = await consumerApi.rewardCampaigns.watchStart({
      merchant_id: item.merchant_id,
      campaign_id: item.campaign_id,
      request_key: requestKey
    })
    if(current !== campaignGeneration) {
      if(data?.session_key) {
        await consumerApi.rewardCampaigns.watchCancel({
          session_key: data.session_key
        }).catch(() => {})
      }
      return
    }
    if(!data?.session_key || !safeCampaignPath(data.play_path) || !data.playback_token) {
      throw new Error('INVALID_WATCH_SESSION')
    }
    applyCampaignSession(data, item)
  } catch(err) {
    if(current === campaignGeneration) {
      clearCampaignResume()
      toast(customerFacingError(err,'暂时无法开始观看商家广告'))
    }
  } finally {
    campaignStarting.value = false
  }
}

async function resumeCampaignAfterReload() {
  if(campaignSession.value || campaignStarting.value) return
  const saved = readCampaignResume()
  if(!saved) return
  const item = campaigns.value.find(entry =>
    String(entry.merchant_id) === String(saved.merchant_id)
    && String(entry.campaign_id) === String(saved.campaign_id)
  )
  if(!item) {
    clearCampaignResume()
    return
  }
  await startCampaign(item)
}

function sendCampaignProgress(state) {
  const current = campaignGeneration

  campaignQueue = campaignQueue.then(async () => {
    if(current !== campaignGeneration || !campaignSession.value) return
    const before = campaignSession.value
    if(['ready','claimed','cancelled'].includes(before.state)) return

    if(!campaignPendingProgress) {
      campaignPendingProgress = nextCampaignProgressPayload(
        before, null, campaignPosition, state
      )
    }

    const payload = { ...campaignPendingProgress }
    let lastError = null

    for(let attempt=0; attempt<3; attempt++) {
      try {
        const data = await consumerApi.rewardCampaigns.watchProgress(payload)
        if(current !== campaignGeneration) return
        campaignPendingProgress = null
        campaignSession.value = { ...before, ...data, playback_token: before.playback_token, play_path: before.play_path }
        campaignWatched.value = Math.floor(Number(data.valid_watch_ms||0)/1000)
        campaignReady.value = data.state === 'ready'
        if(data.state === 'ready') stopCampaignTick()
        return
      } catch(err) {
        lastError = err
        const code = String(err?.code || err?.message || '')
        if(['WATCH_SEQUENCE_CONFLICT','WATCH_SEQUENCE_GAP','WATCH_POSITION_JUMP','WATCH_POSITION_REGRESS','SESSION_CLOSED','SESSION_EXPIRED','FORBIDDEN','UNAUTHENTICATED','CAMPAIGN_DELIVERY_DISABLED','FUNDING_SOURCE_UNAVAILABLE','CAMPAIGN_POLICY_CHANGED','CAMPAIGN_NOT_AUTHORIZED','CAMPAIGN_NOT_ACTIVE','CAMPAIGN_OUTSIDE_SCHEDULE','REVIEW_REQUIRED','FUNDING_HOLD_REQUIRED'].includes(code)) {
          break
        }
        await new Promise(resolve => setTimeout(resolve, 400 * (attempt+1)))
        if(current !== campaignGeneration) return
      }
    }

    campaignPendingProgress = null
    if(current === campaignGeneration) {
      await cancelCampaign(true, before.session_key, current)
      toast(customerFacingError(lastError,'商家广告观看核验中断'))
    }
  })

  return campaignQueue
}

function onCampaignTime(event) {
  const seconds = Number(event?.detail?.currentTime ?? event?.target?.currentTime ?? 0)
  if(Number.isFinite(seconds) && seconds >= 0) {
    campaignPosition = Math.floor(seconds*1000)
    campaignRestoreReached(campaignPosition)
  }
}

async function onCampaignPlay() {
  if(campaignPlaying.value || !campaignSession.value) return
  campaignPlaying.value = true
  const current = campaignGeneration
  await sendCampaignProgress('watching')
  if(current !== campaignGeneration || !campaignPlaying.value) return
  stopCampaignTick()
  campaignTimer = setInterval(() => {
    if(campaignPlaying.value && campaignSession.value && !campaignHeartbeatPending) {
      campaignHeartbeatPending = true
      const active = campaignGeneration
      sendCampaignProgress('watching').finally(() => {
        if(active === campaignGeneration) campaignHeartbeatPending = false
      })
    }
  }, 2000)
}

function onCampaignPause() {
  if(!campaignPlaying.value) return
  campaignPlaying.value = false
  stopCampaignTick()
  sendCampaignProgress('paused')
}

function onCampaignEnded() {
  campaignPlaying.value = false
  stopCampaignTick()
  sendCampaignProgress('ended')
}

function onCampaignMeta() {
  if(campaignRestorePhase !== 'restoring' || !campaignSession.value) return
  const target = Number(campaignSession.value.last_position_ms||0)/1000
  if(!(target > 0)) {
    clearCampaignRestore()
    return
  }
  try {
    const ctx = typeof uni !== 'undefined' && uni.createVideoContext
      ? uni.createVideoContext('rv-campaign-player')
      : null
    if(!ctx || !ctx.seek) {
      failCampaignRestore()
      return
    }
    ctx.seek(target)
    const native = campaignVideoElement()
    if(native && typeof native.currentTime === 'number') {
      try { native.currentTime = target } catch {}
    }
    armCampaignRestoreTimeout()
  } catch {
    failCampaignRestore()
  }
}

function onCampaignSeeked(event) {
  const seconds = Number(event?.detail?.currentTime ?? event?.target?.currentTime ?? campaignPosition/1000)
  if(Number.isFinite(seconds) && seconds >= 0) {
    campaignPosition = Math.floor(seconds*1000)
  }
  campaignRestoreReached(campaignPosition)
}

function onCampaignSeeking() {
  if(campaignRestorePhase === 'restoring') return
  if(campaignSession.value && !['ready','claimed'].includes(campaignSession.value.state)) {
    cancelCampaign(true)
    toast('请正常播放广告，快进后需要重新观看')
  }
}

function onCampaignError() {
  cancelCampaign(true)
  toast('商家广告播放失败，请重新观看')
}

async function claimCampaign() {
  if(!campaignSession.value || campaignClaiming.value || !campaignReady.value) return
  const current = campaignGeneration
  campaignClaiming.value = true
  try {
    const data = await consumerApi.rewardCampaigns.claim({
      session_key: campaignSession.value.session_key,
      playback_token: campaignSession.value.playback_token
    })
    if(current !== campaignGeneration) return
    campaignClaimed.value = data?.credited === true
    toast(campaignClaimed.value ? '消费值已到账' : '领取未完成')
  } catch(err) {
    if(current === campaignGeneration) {
      toast(customerFacingError(err,'领取失败'))
    }
  } finally {
    campaignClaiming.value = false
  }
}

async function cancelCampaign(fromInterrupt=false, boundKey=null, boundGeneration=null) {
  const bound = boundCancelTarget(
    campaignSession.value, boundKey, boundGeneration, campaignGeneration
  )
  const sessionKey = bound.session_key
  const current = bound.generation

  stopCampaignTick()
  campaignPlaying.value = false
  campaignHeartbeatPending = false
  campaignPendingProgress = null

  if(!sessionKey) {
    if(current === campaignGeneration) resetCampaign()
    return
  }

  if(campaignCancelBusy && boundKey == null) return
  campaignCancelBusy = true

  let lastError = null
  for(let attempt=0; attempt<3; attempt++) {
    try {
      await consumerApi.rewardCampaigns.watchCancel({
        session_key: sessionKey
      })
      if(current === campaignGeneration) resetCampaign()
      else campaignCancelBusy = false
      return
    } catch(err) {
      lastError = err
      await new Promise(resolve => setTimeout(resolve, 800 * (attempt+1)))
    }
  }

  campaignCancelBusy = false
  if(current === campaignGeneration) {
    toast(customerFacingError(lastError,'取消观看失败，资金释放将由超时清理处理'))
  }
}

function openRecords() {
  interrupt(true)

  uni.navigateTo({
    url:'/pages/reward-watch-records/index',
    fail:()=>toast('暂时无法打开观看记录')
  })
}

function back() {
  interrupt(true)

  uni.navigateBack({
    fail:()=>openTabPage('/pages/home/index')
  })
}

onMounted(()=>{
  reload()

  if(typeof document !== 'undefined') {
    document.addEventListener(
      'visibilitychange',visibilityChanged
    )
  }
})

onHide(()=>interrupt())

onUnmounted(()=>{
  resetPlayer()
  stopCampaignTick()

  if(typeof document !== 'undefined') {
    document.removeEventListener(
      'visibilitychange',visibilityChanged
    )
  }
})
</script>

<style scoped src="./reward-video-page.css"></style>
<style scoped>
.rv-player-wrap { width: 100%; }
.rv-player { width: 100%; height: 200px; background: #111; border-radius: 12px; }
.rv-watch-progress { display: block; margin-top: 8px; font-size: 12px; color: #666; }
.rv-watch.is-disabled { opacity: 0.55; }
</style>
