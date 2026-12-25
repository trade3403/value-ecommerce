<template>
  <text v-if="node.type === 'text'" class="detail-rich-text">{{ node.text }}</text>
  <view v-else-if="node.tag === 'br'" class="detail-rich-br" />
  <image
    v-else-if="node.tag === 'img'"
    class="detail-rich-img"
    :src="mediaUrl(node.src)"
    :alt="node.alt || '商品详情图片'"
    mode="widthFix"
  />
  <view v-else :class="'detail-rich-' + node.tag" :style="node.style">
    <DetailRichNode v-for="(child, index) in node.children" :key="index" :node="child" />
  </view>
</template>

<script setup>
import { catalogMediaUrl } from '../utils/assets.js'

defineProps({
  node: { type: Object, required: true },
})

function mediaUrl(src) {
  return catalogMediaUrl(src)
}
</script>
