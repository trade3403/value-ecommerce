<template>
  <view v-if="nodes.length" class="detail-rich">
    <DetailRichNode v-for="(node, index) in nodes" :key="index" :node="node" />
  </view>
</template>

<script setup>
import { computed } from 'vue'
import DetailRichNode from './DetailRichNode.vue'
import { parseDetailHtml } from '../utils/detail-html.js'

const props = defineProps({
  html: { type: String, default: '' },
})

const nodes = computed(() => parseDetailHtml(props.html))
</script>
