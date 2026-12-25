import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'

test('support banner scrolls with the page instead of staying in the fixed nav', () => {
  const page = readFileSync(new URL('../src/components/SupportPage.vue', import.meta.url), 'utf8')
  const nav = page.slice(page.indexOf('<template #nav>'), page.indexOf('</template>'))
  assert.equal(nav.includes('su-banner'), false)
  assert.match(page, /<view class="su-banner">/)
  assert.match(page, /class="su-submit"/)
  assert.equal(page.includes('su-ticket-card'), false)
})
