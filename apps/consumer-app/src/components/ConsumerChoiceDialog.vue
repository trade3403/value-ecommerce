<template>
  <view
    v-if="options"
    class="ve-choice-mask"
    :class="{'ve-choice-bottom': isSheet}"
    @tap.stop
  >
    <view
      class="ve-choice-card"
      :class="{'ve-choice-sheet': isSheet}"
      role="dialog"
      aria-modal="true"
      @tap.stop
    >
      <view class="ve-choice-header">
        <text class="ve-choice-title">
          {{ options.title }}
        </text>
        <button
          class="ve-choice-close"
          aria-label="关闭"
          @tap="cancel"
        >×</button>
      </view>

      <template v-if="!isSheet">
        <view class="ve-choice-inputbox">
          <input
            v-model="draft"
            class="ve-choice-input"
            :placeholder="options.placeholderText"
            :maxlength="80"
            confirm-type="done"
            @confirm="save"
          />
          <text class="ve-choice-count">
            {{ Array.from(draft).length }} / 80
          </text>
        </view>

        <text class="ve-choice-hint">
          请输入1–80个字符的有效昵称
        </text>

        <view class="ve-choice-actions">
          <button
            class="ve-choice-btn ve-choice-cancel"
            @tap="cancel"
          >取消</button>

          <button
            class="ve-choice-btn ve-choice-ok"
            :disabled="!valid"
            @tap="save"
          >保存</button>
        </view>
      </template>

      <template v-else>
        <scroll-view
          scroll-y
          class="ve-choice-list"
        >
          <button
            v-for="(item,index) in options.items"
            :key="String(item.id)"
            class="ve-choice-row"
            @tap="pick(index)"
          >
            <text>{{ item.label }}</text>
            <view
              class="ve-choice-radio"
              :class="{
                've-choice-selected':
                  item.id === options.selected
              }"
            >
              <text
                v-if="item.id === options.selected"
              >✓</text>
            </view>
          </button>
        </scroll-view>

        <button
          class="ve-choice-btn ve-choice-cancel ve-choice-sheet-cancel"
          @tap="cancel"
        >取消</button>
      </template>
    </view>
  </view>
</template>

<script setup>
import { computed, ref, watch } from 'vue'

const props = defineProps({
  options: {
    type: Object,
    default: null
  }
})

const emit = defineEmits(['choose'])

const draft = ref('')
let settled = false

const isSheet = computed(() =>
  props.options?.kind === 'sheet'
)

const valid = computed(() => {
  const value = draft.value.trim()
  const length = Array.from(value).length

  return length >= 1 &&
    length <= 80 &&
    !/[\u0000-\u001f\u007f-\u009f]/.test(value)
})

watch(
  () => props.options,
  value => {
    settled = false
    draft.value = String(value?.content || '')
  },
  { immediate: true }
)

function finish(result) {
  if (settled || !props.options) return
  settled = true
  emit('choose', result)
}

function cancel() {
  finish({
    confirm: false,
    cancel: true
  })
}

function save() {
  if (!valid.value) return

  finish({
    confirm: true,
    cancel: false,
    content: draft.value.trim()
  })
}

function pick(index) {
  if (!props.options?.items?.[index]) return

  finish({
    confirm: true,
    cancel: false,
    tapIndex: index
  })
}
</script>

<style scoped>
.ve-choice-mask {
  position: fixed;
  inset: 0;
  z-index: 99990;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 40rpx;
  box-sizing: border-box;
  background: rgba(0,0,0,.48);
}

.ve-choice-card {
  box-sizing: border-box;
  width: 600rpx;
  max-width: 340px;
  max-height: 85vh;
  padding: 36rpx 32rpx 32rpx;
  border-radius: 32rpx;
  background: #fff;
  box-shadow: 0 12rpx 60rpx rgba(0,0,0,.14);
  animation: ve-choice-enter .18s ease-out;
}

.ve-choice-header {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 64rpx;
  margin-bottom: 24rpx;
}

.ve-choice-title {
  color: #191919;
  font-size: 34rpx;
  font-weight: 700;
}

.ve-choice-close {
  position: absolute;
  right: -12rpx;
  top: 0;
  width: 64rpx;
  height: 64rpx;
  padding: 0;
  margin: 0;
  background: transparent;
  color: #999;
  font-size: 44rpx;
  line-height: 64rpx;
}

.ve-choice-close::after,
.ve-choice-btn::after,
.ve-choice-row::after {
  border: 0;
}

.ve-choice-inputbox {
  padding: 20rpx 24rpx 14rpx;
  border: 1px solid #eee;
  border-radius: 20rpx;
  background: #f8f8f8;
}

.ve-choice-input {
  width: 100%;
  height: 64rpx;
  font-size: 30rpx;
  color: #222;
}

.ve-choice-count {
  display: block;
  text-align: right;
  color: #999;
  font-size: 22rpx;
}

.ve-choice-hint {
  display: block;
  margin-top: 16rpx;
  color: #999;
  font-size: 24rpx;
}

.ve-choice-actions {
  display: flex;
  gap: 16rpx;
  margin-top: 36rpx;
}

.ve-choice-btn {
  flex: 1;
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 84rpx;
  margin: 0;
  padding: 12rpx;
  border-radius: 999rpx;
  font-size: 28rpx;
  font-weight: 600;
  line-height: 1.4;
}

.ve-choice-cancel {
  background: #f4f4f4;
  color: #333;
}

.ve-choice-ok {
  color: #fff;
  background: linear-gradient(
    110deg,#ff2637,#e60012
  );
}

.ve-choice-ok[disabled] {
  opacity: .45;
  color: #fff;
}

.ve-choice-bottom {
  align-items: flex-end;
  padding: 0;
}

.ve-choice-sheet {
  width: 100%;
  max-width: 600px;
  padding-bottom: 28rpx;
  padding-bottom: calc(
    28rpx + env(safe-area-inset-bottom)
  );
  border-radius: 32rpx 32rpx 0 0;
  animation: ve-sheet-enter .2s ease-out;
}

.ve-choice-list {
  max-height: 50vh;
  overscroll-behavior: contain;
}

.ve-choice-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  width: 100%;
  min-height: 100rpx;
  padding: 24rpx 8rpx;
  margin: 0;
  background: #fff;
  border-bottom: 1px solid #f1f1f1;
  border-radius: 0;
  text-align: left;
  font-size: 28rpx;
  line-height: 1.5;
  color: #333;
}

.ve-choice-radio {
  flex-shrink: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  width: 36rpx;
  height: 36rpx;
  margin-left: 20rpx;
  border: 1px solid #ccc;
  border-radius: 50%;
  color: #fff;
}

.ve-choice-selected {
  background: #e60012;
  border-color: #e60012;
}

.ve-choice-sheet-cancel {
  margin-top: 24rpx;
}

@keyframes ve-choice-enter {
  from { opacity: 0; transform: scale(.96); }
  to { opacity: 1; transform: scale(1); }
}

@keyframes ve-sheet-enter {
  from { transform: translateY(100%); }
  to { transform: translateY(0); }
}
</style>
