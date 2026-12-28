<template>
  <view class="signin-body">
    <view v-if="!status" class="signin-card">
      <text class="signin-heading">每日签到</text>
      <text class="signin-note">
        {{ error || '正在读取签到状态…' }}
      </text>
      <HomeButton
        v-if="error"
        class="signin-retry"
        @click="load()"
      >重新加载</HomeButton>
    </view>

    <template v-else>
      <view class="signin-card signin-hero">
        <view class="signin-symbol">
          <text class="signin-symbol-mark">✓</text>
        </view>

        <text class="signin-heading">每日签到</text>

        <text class="signin-note">
          {{ status.signed_today
            ? '今日签到奖励已到账'
            : status.legacy_reward_today
              ? '今日已领取过签到相关奖励'
              : '每天签到，积累消费值' }}
        </text>

        <view
          v-if="status.today_record"
          class="signin-reward"
        >
          <text class="signin-number">
            +{{ status.today_record.reward_units }}
          </text>
          <text>消费值</text>
        </view>

        <view
          v-else-if="status.enabled && !status.legacy_reward_today"
          class="signin-reward"
        >
          <text class="signin-number">
            {{ status.reward_units }}
          </text>
          <text>消费值 / 次</text>
        </view>

        <text
          v-if="!status.enabled && !status.signed_today"
          class="signin-note"
        >签到奖励暂未开放</text>

        <HomeButton
          class="signin-action"
          :class="{
            'is-disabled': !canSignin
          }"
          :disabled="!canSignin"
          @click="submit"
        >{{ actionLabel }}</HomeButton>

        <text
          v-if="error"
          class="signin-error"
        >{{ error }}</text>

        <HomeButton
          v-if="error"
          class="signin-retry"
          @click="load()"
        >刷新签到状态</HomeButton>
      </view>

      <view class="signin-card">
        <view class="signin-calendar-head">
          <HomeButton
            class="signin-month-button"
            :disabled="loading || busy"
            @click="moveMonth(-1)"
          >‹</HomeButton>

          <text class="signin-calendar-title">
            {{ monthLabel }}
          </text>

          <HomeButton
            class="signin-month-button"
            :disabled="loading || busy || isCurrentMonth"
            @click="moveMonth(1)"
          >›</HomeButton>
        </view>

        <view class="signin-calendar">
          <text
            v-for="day in weekdays"
            :key="day"
            class="signin-weekday"
          >{{ day }}</text>

          <view
            v-for="(day,index) in calendar"
            :key="index"
            class="signin-day"
            :class="{
              'is-today': day && day.date === status.business_date,
              'is-signed': day && day.signed
            }"
          >
            <text v-if="day">{{ day.number }}</text>
            <text
              v-if="day && day.signed"
              class="signin-day-mark"
            >✓</text>
          </view>
        </view>

        <view class="signin-calendar-summary">
          <text>本月签到</text>
          <text class="signin-summary-value">
            {{ status.records.length }} 天
          </text>
        </view>
      </view>

      <view class="signin-card">
        <text class="signin-card-title">本月签到记录</text>

        <text
          v-if="!status.records.length"
          class="signin-empty"
        >本月暂无签到记录</text>

        <view
          v-for="record in orderedRecords"
          :key="record.signin_date"
          class="signin-record"
        >
          <text>{{ record.signin_date }}</text>
          <text class="signin-record-reward">
            +{{ record.reward_units }} 消费值
          </text>
        </view>
      </view>

      <view class="signin-card">
        <text class="signin-card-title">签到规则</text>
        <text class="signin-rule">
          1. 每日可签到一次，以北京时间为准。
        </text>
        <text class="signin-rule">
          2. 签到奖励以平台实际配置为准。
        </text>
        <text class="signin-rule">
          3. 签到成功后，消费值自动入账。
        </text>
        <text class="signin-rule">
          4. 签到不直接发放消费券。
        </text>
      </view>
    </template>
  </view>
</template>

<script setup>
import {
  computed, ref, onMounted, onBeforeUnmount
} from 'vue'
import HomeButton from './HomeButton.vue'
import { consumerApi } from '../api/consumer.js'
import { showConsumerToast } from '../utils/consumer-toast.js'

const props = defineProps({
  taskId: { type: String, required: true }
})

const status = ref(null)
const loading = ref(false)
const busy = ref(false)
const error = ref('')
let generation = 0

const weekdays = ['一','二','三','四','五','六','日']

const canSignin = computed(() =>
  status.value?.can_signin === true &&
  !loading.value && !busy.value && !error.value
)

const actionLabel = computed(() => {
  if (busy.value) return '签到中…'
  if (loading.value) return '正在加载…'
  if (status.value?.signed_today) return '今日已签到'
  if (status.value?.legacy_reward_today) return '今日奖励已领取'
  if (!status.value?.enabled) return '签到暂未开放'
  return '立即签到'
})

const monthLabel = computed(() => {
  const [y,m] = String(status.value?.month || '').split('-')
  return y ? `${y}年${Number(m)}月` : ''
})

const isCurrentMonth = computed(() =>
  status.value?.month === status.value?.business_date?.slice(0,7)
)

const orderedRecords = computed(() =>
  [...(status.value?.records || [])].reverse()
)

const calendar = computed(() => {
  const month = status.value?.month
  if (!month) return []

  const [year,m] = month.split('-').map(Number)
  const first = new Date(Date.UTC(year,m-1,1))
  const offset = (first.getUTCDay()+6)%7
  const count = new Date(Date.UTC(year,m,0)).getUTCDate()

  const signed = new Set(
    status.value.records.map(row=>row.signin_date)
  )

  const cells = Array(offset).fill(null)

  for (let day=1;day<=count;day++) {
    const date = `${month}-${String(day).padStart(2,'0')}`

    cells.push({
      date,
      number:day,
      signed:signed.has(date)
    })
  }

  return cells
})

function message(err) {
  const code=err?.code || err?.data?.code || err?.message

  return ({
    SIGNIN_DISABLED:'签到奖励暂未开放',
    LEGACY_REWARD_EXISTS:'今日已领取过签到相关奖励',
    CAPABILITY_DISABLED:'签到功能暂未开放',
    UNAUTHENTICATED:'请登录后签到',
    SERVICE_UNAVAILABLE:'签到服务暂不可用，请稍后重试'
  })[code] || '操作失败，请刷新后重试'
}

async function load(month) {
  const current=++generation

  loading.value=true
  error.value=''

  try {
    const data=await consumerApi.tasks.signinStatus(
      props.taskId,month ? {month} : {}
    )

    if (current!==generation) return false

    if (
      !data ||
      String(data.task_id)!==props.taskId ||
      !Array.isArray(data.records) ||
      !/^\d{4}-\d{2}-\d{2}$/.test(data.business_date) ||
      !/^\d{4}-\d{2}$/.test(data.month)
    ) {
      throw new Error('INVALID_SIGNIN_RESPONSE')
    }

    status.value=data

    return true

  } catch (err) {
    if (current===generation) {
      error.value=message(err)
    }
    return false

  } finally {
    if (current===generation) loading.value=false
  }
}

async function moveMonth(delta) {
  if (!status.value || busy.value || loading.value) return

  const [y,m]=status.value.month.split('-').map(Number)
  const date=new Date(Date.UTC(y,m-1+delta,1))

  const month=
    `${date.getUTCFullYear()}-`+
    String(date.getUTCMonth()+1).padStart(2,'0')

  if (month>status.value.business_date.slice(0,7)) return
  if (date.getUTCFullYear()<2000) return

  await load(month)
}

async function submit() {
  if (!canSignin.value) return

  busy.value=true
  error.value=''

  try {
    const data=await consumerApi.tasks.signin(props.taskId)

    if (
      data?.credited!==true ||
      !data.record?.contribution_entry_id ||
      !/^[1-9]\d*$/.test(String(data.record.reward_units))
    ) {
      throw new Error('SIGNIN_NOT_CONFIRMED')
    }

    // A confirmed ledger-linked record is required for success.
    status.value={
      ...status.value,
      signed_today:true,
      can_signin:false,
      today_record:data.record
    }

    showConsumerToast({
      title:data.replayed
        ? '今日已签到'
        : `签到成功，获得${data.record.reward_units}消费值`,
      icon:'none'
    })

    await load()

  } catch (err) {
    const reason=message(err)

    // A timeout may occur after commit; reconcile server state.
    await load()

    if (!status.value?.signed_today) {
      error.value=reason

      showConsumerToast({
        title:reason,
        icon:'none'
      })
    }

  } finally {
    busy.value=false
  }
}

onMounted(()=>load())

onBeforeUnmount(()=>{
  generation++
})
</script>

<style scoped>
.signin-body {
  display: flex;
  flex-direction: column;
  gap: 20rpx;
  padding-bottom: 24rpx;
}

.signin-card {
  display: flex;
  flex-direction: column;
  gap: 20rpx;
  padding: 28rpx;
  background: #fff;
  border-radius: 16rpx;
}

.signin-hero {
  align-items: center;
  padding: 40rpx 32rpx 32rpx;
}

.signin-symbol {
  width: 112rpx;
  height: 112rpx;
  border-radius: 50%;
  background: #fff0ed;
  display: flex;
  align-items: center;
  justify-content: center;
}

.signin-symbol-mark {
  font-size: 64rpx;
  font-weight: 700;
  color: #c91d23;
}

.signin-heading {
  font-size: 36rpx;
  font-weight: 700;
  color: #333;
}

.signin-note {
  color: #888;
  font-size: 25rpx;
  text-align: center;
}

.signin-reward {
  display: flex;
  align-items: baseline;
  gap: 10rpx;
  color: #c91d23;
  font-size: 26rpx;
}

.signin-number {
  font-size: 60rpx;
  font-weight: 700;
  line-height: 1.3;
}

.signin-action {
  width: 100%;
  min-height: 88rpx;
  border-radius: 44rpx;
  background: #c91d23;
  color: #fff;
  font-size: 30rpx;
  font-weight: 600;
  display: flex;
  align-items: center;
  justify-content: center;
}

.signin-action.is-disabled {
  background: #e9e9e9;
  color: #999;
}

.signin-calendar-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
}

.signin-calendar-title,
.signin-card-title {
  font-size: 30rpx;
  font-weight: 600;
  color: #333;
}

.signin-month-button {
  width: 64rpx;
  height: 64rpx;
  font-size: 40rpx;
  color: #666;
  display: flex;
  align-items: center;
  justify-content: center;
}

.signin-calendar {
  display: grid;
  grid-template-columns: repeat(7,minmax(0,1fr));
  gap: 8rpx;
}

.signin-weekday {
  text-align: center;
  font-size: 24rpx;
  color: #999;
  padding: 10rpx 0;
}

.signin-day {
  height: 72rpx;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  border-radius: 12rpx;
  font-size: 26rpx;
  color: #333;
  box-sizing: border-box;
}

.signin-day.is-today {
  border: 2rpx solid #c91d23;
  color: #c91d23;
}

.signin-day.is-signed {
  background: #fff0ed;
  color: #c91d23;
  font-weight: 600;
}

.signin-day-mark {
  font-size: 20rpx;
  line-height: 1;
}

.signin-calendar-summary,
.signin-record {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16rpx;
  font-size: 26rpx;
  color: #666;
  border-top: 1rpx solid #f0f0f0;
  padding-top: 20rpx;
}

.signin-summary-value,
.signin-record-reward {
  color: #c91d23;
  font-weight: 600;
}

.signin-empty {
  color: #999;
  font-size: 26rpx;
  text-align: center;
  padding: 24rpx 0;
}

.signin-rule {
  color: #666;
  font-size: 26rpx;
  line-height: 1.7;
}

.signin-error {
  color: #c91d23;
  font-size: 24rpx;
}

.signin-retry {
  color: #c91d23;
  font-size: 26rpx;
  padding: 16rpx;
}
</style>
