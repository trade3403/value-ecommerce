<script>
import { clearConsumerToken, getConsumerToken, setConsumerToken } from './api/client.js'
import { hasRealConsumerApi } from './utils/consumer-api-mode.js'

const DEMO_TOKEN = 'a'.repeat(64)

export default {
  onLaunch() {
    // 仅无真实 API 的静态演示预置会话。真实目录环境不得写入演示凭据，
    // 否则未登录浏览商品会带上无效 Bearer，收藏接口 401 后弹出“登录状态已失效”。
    try {
      if (hasRealConsumerApi()) {
        if (getConsumerToken() === DEMO_TOKEN) clearConsumerToken()
        return
      }
      if (!getConsumerToken()) setConsumerToken(DEMO_TOKEN)
    } catch {
      /* ignore storage failures */
    }
  },
}
</script>

<style>
@import './styles/app-tokens.css';

page {
  --brand: var(--app-brand);
  --surface: var(--app-surface);
  --background: var(--app-bg);
  --ink: var(--app-text);
  --secondary: var(--app-muted);
  color: var(--ink);
  background: var(--background);
  font-family: system-ui, -apple-system, "PingFang SC", "Microsoft YaHei", sans-serif;
}

button, uni-button {
  padding: 0;
  margin: 0;
  border-radius: 0;
  line-height: inherit;
  font-size: inherit;
  color: inherit;
  background: transparent;
}

button::after, uni-button::after { border: 0; }
button:focus-visible, uni-button:focus-visible, input:focus-visible {
  outline: 2px solid currentColor;
  outline-offset: -3px;
}
</style>
