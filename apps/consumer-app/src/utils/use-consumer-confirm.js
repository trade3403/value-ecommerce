import { shallowRef, onUnmounted } from 'vue'
import { onHide, onUnload } from '@dcloudio/uni-app'
import {
  createConsumerConfirm
} from './consumer-confirm-core.mjs'

export function useConsumerConfirm() {
  const options = shallowRef(null)

  const controller = createConsumerConfirm(
    value => {
      options.value = value
    }
  )

  onHide(() => controller.choose(false))
  onUnload(() => controller.dispose())
  onUnmounted(() => controller.dispose())

  return {
    options,
    show: controller.show,
    choose: controller.choose
  }
}
