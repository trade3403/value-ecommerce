import test from 'node:test'
import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import {fileURLToPath} from 'node:url'

const root = fileURLToPath(
  new URL('../src/', import.meta.url)
)

function files(dir) {
  const result = []

  for (const entry of fs.readdirSync(
    dir, {withFileTypes:true}
  )) {
    const file = path.join(dir,entry.name)

    if (entry.isDirectory()) {
      result.push(...files(file))
    } else if (/\.(vue|js|ts|mjs)$/.test(file)) {
      result.push(file)
    }
  }

  return result
}

test('消费者禁止直接调用原生业务弹窗', () => {
  const violations = []

  for (const file of files(root)) {
    const text = fs.readFileSync(file,'utf8')

    const pattern =
      /\b(?:uni\s*\.\s*(?:showModal|showActionSheet)|window\s*\.\s*(?:alert|confirm|prompt))\s*\(/g

    for (const match of text.matchAll(pattern)) {
      const line = text.slice(
        0,match.index
      ).split('\n').length

      violations.push(
        path.relative(root,file)+':'+line
      )
    }
  }

  assert.deepEqual(violations,[])
})

test('普通轻提示必须使用统一服务', () => {
  const violations = []

  for (const file of files(root)) {
    const relative = path.relative(root,file)

    if (relative === 'utils/consumer-toast.js') {
      continue
    }

    const text = fs.readFileSync(file,'utf8')

    if (/\buni\s*\.\s*showToast\s*\(/.test(text)) {
      violations.push(relative)
    }
  }

  assert.deepEqual(violations,[])
})

test('消费者专用弹窗组件必须存在', () => {
  for (const name of [
    'components/ConsumerConfirmDialog.vue',
    'components/ConsumerChoiceDialog.vue',
    'utils/consumer-confirm-core.mjs',
    'utils/use-consumer-confirm.js',
    'utils/consumer-toast.js'
  ]) {
    assert.ok(
      fs.existsSync(path.join(root,name)),
      name
    )
  }
})
