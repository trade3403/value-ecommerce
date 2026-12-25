<template>
  <view
    v-if="options"
    class="ve-confirm-mask"
    @touchmove.stop.prevent
    @tap.stop
  >
    <view
      class="ve-confirm-card"
      role="dialog"
      aria-modal="true"
      @tap.stop
    >
      <view
        v-if="options.showCancel !== false"
        class="ve-confirm-close"
        role="button"
        aria-label="关闭"
        @tap="choose(false)"
      >×</view>

      <view
        class="ve-confirm-symbol"
        :class="{
          've-confirm-symbol-danger': danger
        }"
      >
        <view v-if="danger" class="ve-trash">
          <view class="ve-trash-handle"/>
          <view class="ve-trash-lid"/>
          <view class="ve-trash-body"/>
        </view>
        <text v-else>!</text>
      </view>

      <text class="ve-confirm-title">
        {{ options.title || '温馨提示' }}
      </text>

      <scroll-view
        v-if="options.content"
        scroll-y
        class="ve-confirm-scroll"
      >
        <text class="ve-confirm-content">
          {{ options.content }}
        </text>
      </scroll-view>

      <view class="ve-confirm-actions">
        <button
          v-if="options.showCancel !== false"
          class="ve-confirm-button ve-confirm-cancel"
          @tap="choose(false)"
        >
          {{ options.cancelText || '取消' }}
        </button>

        <button
          class="ve-confirm-button ve-confirm-ok"
          @tap="choose(true)"
        >
          {{ options.confirmText || '确定' }}
        </button>
      </view>
    </view>
  </view>
</template>

<script setup>
import { computed } from 'vue'

const props = defineProps({
  options: {
    type: Object,
    default: null
  }
})

const emit = defineEmits(['choose'])

const danger = computed(() =>
  /删除|清空|移除/.test(
    (props.options?.title || '') +
    (props.options?.content || '')
  )
)

function choose(value) {
  emit('choose', value)
}
</script>

<style scoped>
.ve-confirm-mask {
  position: fixed;
  inset: 0;
  z-index: 99990;
  display: flex;
  align-items: center;
  justify-content: center;
  box-sizing: border-box;
  padding: 40rpx;
  background: rgba(0, 0, 0, .48);
}

.ve-confirm-card {
  position: relative;
  display: flex;
  flex-direction: column;
  align-items: center;
  box-sizing: border-box;
  width: 600rpx;
  max-width: 340px;
  max-height: 80vh;
  padding: 48rpx 32rpx 32rpx;
  border-radius: 32rpx;
  background: #fff;
  box-shadow: 0 12rpx 60rpx rgba(0,0,0,.14);
  animation: ve-confirm-enter .18s ease-out;
}

.ve-confirm-close {
  position: absolute;
  top: 12rpx;
  right: 16rpx;
  width: 64rpx;
  height: 64rpx;
  line-height: 64rpx;
  text-align: center;
  font-size: 44rpx;
  color: #999;
}

.ve-confirm-symbol {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 96rpx;
  height: 96rpx;
  margin-bottom: 24rpx;
  border-radius: 50%;
  background: #fff1e1;
  color: #f59b24;
  font-size: 60rpx;
  font-weight: 700;
}

.ve-confirm-symbol-danger {
  background: #fff0f0;
  color: #e91624;
}

.ve-trash {
  position: relative;
  width: 44rpx;
  height: 48rpx;
}

.ve-trash-handle {
  position: absolute;
  top: 0;
  left: 15rpx;
  width: 14rpx;
  height: 8rpx;
  border: 4rpx solid #e91624;
  border-radius: 4rpx;
  box-sizing: border-box;
}

.ve-trash-lid {
  position: absolute;
  top: 8rpx;
  width: 44rpx;
  height: 5rpx;
  border-radius: 4rpx;
  background: #e91624;
}

.ve-trash-body {
  position: absolute;
  top: 15rpx;
  left: 6rpx;
  width: 32rpx;
  height: 30rpx;
  border: 4rpx solid #e91624;
  border-radius: 0 0 6rpx 6rpx;
  box-sizing: border-box;
}

.ve-confirm-title {
  color: #191919;
  font-size: 34rpx;
  font-weight: 700;
  line-height: 1.5;
  text-align: center;
}

.ve-confirm-scroll {
  width: 100%;
  max-height: 32vh;
  margin-top: 18rpx;
}

.ve-confirm-content {
  display: block;
  color: #666;
  font-size: 28rpx;
  line-height: 1.75;
  text-align: center;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.ve-confirm-actions {
  display: flex;
  flex-shrink: 0;
  gap: 16rpx;
  width: 100%;
  margin-top: 36rpx;
}

.ve-confirm-button {
  display: flex;
  align-items: center;
  justify-content: center;
  flex: 1;
  min-width: 0;
  min-height: 80rpx;
  margin: 0;
  padding: 12rpx;
  border: 0;
  border-radius: 999rpx;
  font-size: 28rpx;
  font-weight: 600;
  line-height: 1.4;
}

.ve-confirm-button::after {
  border: 0;
}

.ve-confirm-cancel {
  background: #f4f4f4;
  color: #333;
}

.ve-confirm-ok {
  background: linear-gradient(
    110deg,#ff2637,#e60012
  );
  color: #fff;
}

@keyframes ve-confirm-enter {
  from {
    opacity: 0;
    transform: scale(.96);
  }
  to {
    opacity: 1;
    transform: scale(1);
  }
}
</style>
