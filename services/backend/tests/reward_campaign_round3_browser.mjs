#!/usr/bin/env node
import {spawn, spawnSync} from 'node:child_process'
import {createHash} from 'node:crypto'
import {mkdirSync, writeFileSync, readFileSync} from 'node:fs'
import {setTimeout as delay} from 'node:timers/promises'

const chrome = process.env.CHROME_BIN
const origin = process.env.H5_ORIGIN
const seed = JSON.parse(readFileSync(process.env.SEED_OUT, 'utf8'))
const shotDir = process.env.SHOT_DIR
const mysqlCnf = process.env.MYSQL_CNF
const mysqlBin = process.env.MYSQL_BIN
const mysqlLib = process.env.MYSQL_LIB
const testDb = process.env.TEST_DB
mkdirSync(shotDir, {recursive: true})

let count = 0
function check(ok, label, detail) {
  if (!ok) {
    throw new Error('FAIL: ' + label + (detail ? ' ' + JSON.stringify(detail) : ''))
  }
  count += 1
  console.log('PASS:', label)
}

function mysql(sql) {
  const out = spawnSyncText(mysqlBin, [
    '--defaults-extra-file=' + mysqlCnf, testDb, '-N', '-e', sql
  ], {LD_LIBRARY_PATH: mysqlLib})
  return out.trim()
}

function spawnSyncText(cmd, args, extraEnv) {
  const res = spawnSync(cmd, args, {
    encoding: 'utf8',
    env: {...process.env, ...extraEnv}
  })
  if (res.status !== 0) {
    throw new Error((res.stderr || res.stdout || 'mysql failed').slice(0, 400))
  }
  return res.stdout || ''
}

class Cdp {
  constructor(ws) {
    this.ws = ws
    this.id = 0
    this.pending = new Map()
    this.events = []
    this.ws.addEventListener('message', ev => {
      const msg = JSON.parse(typeof ev.data === 'string' ? ev.data : ev.data.toString())
      if (msg.id && this.pending.has(msg.id)) {
        const {resolve, reject} = this.pending.get(msg.id)
        this.pending.delete(msg.id)
        if (msg.error) reject(new Error(JSON.stringify(msg.error)))
        else resolve(msg.result || {})
      } else if (msg.method) {
        this.events.push(msg)
      }
    })
  }
  send(method, params = {}) {
    const id = ++this.id
    this.ws.send(JSON.stringify({id, method, params}))
    return new Promise((resolve, reject) => {
      this.pending.set(id, {resolve, reject})
      setTimeout(() => {
        if (this.pending.has(id)) {
          this.pending.delete(id)
          reject(new Error('CDP timeout ' + method))
        }
      }, 20000)
    })
  }
  async eval(expression) {
    const result = await this.send('Runtime.evaluate', {
      expression,
      awaitPromise: true,
      returnByValue: true
    })
    if (result.exceptionDetails) {
      throw new Error(result.exceptionDetails.text || 'evaluate failed')
    }
    return result.result?.value
  }
}

async function waitFor(cdp, expression, timeout = 15000) {
  const start = Date.now()
  let lastError = null
  while (Date.now() - start < timeout) {
    try {
      const value = await cdp.eval(expression)
      if (value) return value
    } catch (err) {
      lastError = err
    }
    await delay(200)
  }
  throw new Error('timeout waiting for ' + expression + (lastError ? ' ' + lastError.message : ''))
}

async function shot(cdp, name) {
  const {data} = await cdp.send('Page.captureScreenshot', {format: 'png'})
  const buf = Buffer.from(data, 'base64')
  const file = shotDir + '/' + name + '.png'
  writeFileSync(file, buf)
  const hash = createHash('sha256').update(buf).digest('hex')
  console.log('SHOT', name, buf.length, hash)
}

async function main() {
  const port = 9333
  const userDir = process.env.CHROME_USER_DIR
  const chromeProc = spawn(chrome, [
    '--headless=new',
    '--disable-gpu',
    '--no-sandbox',
    '--autoplay-policy=no-user-gesture-required',
    '--remote-debugging-port=' + port,
    '--user-data-dir=' + userDir,
    '--window-size=390,844',
    'about:blank'
  ], {stdio: 'ignore'})

  try {
    let version
    for (let i = 0; i < 40; i++) {
      try {
        version = await fetch('http://127.0.0.1:' + port + '/json/version').then(r => r.json())
        break
      } catch {
        await delay(150)
      }
    }
    if (!version) throw new Error('chrome debug port unavailable')
    const pageInfo = await fetch('http://127.0.0.1:' + port + '/json/new?about:blank', {method: 'PUT'}).then(r => r.json())
    const ws = new WebSocket(pageInfo.webSocketDebuggerUrl)
    await new Promise((resolve, reject) => {
      ws.addEventListener('open', resolve)
      ws.addEventListener('error', reject)
    })
    const cdp = new Cdp(ws)
    await cdp.send('Page.enable')
    await cdp.send('Runtime.enable')
    await cdp.send('Network.enable')
    await cdp.send('Emulation.setDeviceMetricsOverride', {
      width: 390, height: 844, deviceScaleFactor: 2, mobile: true
    })

    await cdp.send('Page.navigate', {url: origin + '/#/pages/account/index?mode=login'})
    await waitFor(cdp, `document.body && document.body.innerText.includes('欢迎登录')`)
    await shot(cdp, '01-login')
    await cdp.eval(`(() => {
      const inputs = [...document.querySelectorAll('input')]
      const account = inputs.find(el => (el.getAttribute('aria-label') || el.placeholder || '').includes('账号')) || inputs[0]
      const password = inputs.find(el => (el.getAttribute('aria-label') || '').includes('密码') || el.type === 'password') || inputs[1]
      const setter = Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value').set
      const set = (el, value) => {
        el.focus()
        setter.call(el, value)
        el.dispatchEvent(new Event('input', {bubbles: true}))
        el.dispatchEvent(new Event('change', {bubbles: true}))
      }
      set(account, ${JSON.stringify(seed.consumer_login)})
      set(password, ${JSON.stringify(seed.consumer_password)})
      const btn = [...document.querySelectorAll('button, uni-button, .ac-submit, *')].find(el => (el.innerText || '').trim() === '登录')
      if (btn) btn.click()
      return {inputs: inputs.length, account: account && account.value, password: password && password.value}
    })()`)
    let loggedIn = false
    try {
      await waitFor(cdp, `!!(window.uni && uni.getStorageSync && uni.getStorageSync('consumer_app_session_token')) || !!localStorage.getItem('consumer_app_session_token') || document.body.innerText.includes('登录成功')`, 8000)
      loggedIn = true
    } catch {}
    if (!loggedIn) {
      const apiLogin = await cdp.eval(`(async () => {
        const resp = await fetch('/api/app/v1/auth/login', {
          method: 'POST',
          headers: {'Content-Type': 'application/json', Accept: 'application/json'},
          body: JSON.stringify({login: ${JSON.stringify(seed.consumer_login)}, password: ${JSON.stringify(seed.consumer_password)}})
        })
        const body = await resp.json()
        const token = body && body.data && body.data.access_token
        if (!token) return {ok:false, status: resp.status, body}
        localStorage.setItem('consumer_app_session_token', token)
        sessionStorage.setItem('consumer_app_session_token', token)
        if (window.uni && uni.setStorageSync) uni.setStorageSync('consumer_app_session_token', token)
        return {ok:true}
      })()`)
      check(apiLogin && apiLogin.ok, 'browser consumer login', apiLogin)
    } else {
      check(true, 'browser consumer login')
    }

    await cdp.send('Page.navigate', {url: origin + '/#/pages/reward-video/index'})
    await waitFor(cdp, `document.body && document.body.innerText.includes('商家激励广告')`)
    await waitFor(cdp, `document.body.innerText.includes('开始观看商家广告')`)
    await shot(cdp, '02-catalog')
    await cdp.eval(`(() => {
      const btn = [...document.querySelectorAll('*')].find(el => (el.innerText || '').trim() === '开始观看商家广告')
      if (!btn) throw new Error('start button missing')
      btn.click()
      return true
    })()`)
    await waitFor(cdp, `!!document.querySelector('#rv-campaign-player video, video#rv-campaign-player, video')`)
    check(true, 'browser campaign player opened')

    const playState = await cdp.eval(`(async () => {
      const video = document.querySelector('#rv-campaign-player video, video#rv-campaign-player, video')
      if (!video) return {ok:false, error:'missing video'}
      video.muted = true
      try {
        await video.play()
        return {ok:true, duration: video.duration, t: video.currentTime}
      } catch (err) {
        return {ok:false, error:String(err), mediaError: video.error && video.error.message, networkState: video.networkState}
      }
    })()`)
    check(playState && playState.ok, 'normal watch play', playState)
    await delay(1200)
    const watching = await cdp.eval(`(() => {
      const video = document.querySelector('#rv-campaign-player video, video#rv-campaign-player, video')
      return {paused: video.paused, t: video.currentTime, text: document.body.innerText}
    })()`)
    check(watching.t > 0.3, 'normal watch advances', watching)
    check(!watching.text.includes('快进后需要重新观看'), 'normal watch not treated as skip')
    await shot(cdp, '03-playing')

    await cdp.eval(`(() => {
      const video = document.querySelector('#rv-campaign-player video, video#rv-campaign-player, video')
      video.pause()
      return video.paused
    })()`)
    await delay(800)
    const pausedAt = await cdp.eval(`document.querySelector('#rv-campaign-player video, video#rv-campaign-player, video').currentTime`)
    await cdp.eval(`document.querySelector('#rv-campaign-player video, video#rv-campaign-player, video').play()`)
    await delay(900)
    const resumed = await cdp.eval(`(() => {
      const video = document.querySelector('#rv-campaign-player video, video#rv-campaign-player, video')
      return {paused: video.paused, t: video.currentTime, text: document.body.innerText, session: !!document.body.innerText.includes('有效观看')}
    })()`)
    check(resumed.session && resumed.t + 0.05 >= pausedAt, 'pause resume continues', {pausedAt, resumed})
    check(!resumed.text.includes('快进后需要重新观看'), 'pause resume not treated as skip')
    await shot(cdp, '04-pause-resume')

    const beforeReload = await cdp.eval(`(() => {
      const video = document.querySelector('#rv-campaign-player video, video#rv-campaign-player, video')
      return {t: video.currentTime, text: document.body.innerText}
    })()`)
    check(beforeReload.t > 0.4, 'position available before reload', beforeReload)
    await delay(2200)
    await cdp.send('Page.reload', {ignoreCache: true})
    await waitFor(cdp, `document.body && (document.body.innerText.includes('有效观看') || document.body.innerText.includes('开始观看商家广告') || document.body.innerText.includes('欢迎登录'))`, 20000)
    const restoredUi = await waitFor(cdp, `(() => {
      if (!document.body) return null
      const text = document.body.innerText || ''
      const video = document.querySelector('#rv-campaign-player video, video#rv-campaign-player, video')
      if (text.includes('有效观看') && video) return {text, t: video.currentTime, hasVideo:true}
      if (text.includes('开始观看商家广告') || text.includes('无法恢复') || text.includes('暂时无法')) return {text, t: -1, hasVideo:false}
      return null
    })()`, 20000)
    const afterRestore = await waitFor(cdp, `(() => {
      if (!document.body) return null
      const video = document.querySelector('#rv-campaign-player video, video#rv-campaign-player, video')
      const text = document.body.innerText || ''
      if (text.includes('无法恢复播放位置') || text.includes('快进后需要重新观看')) {
        return {text, t: video ? video.currentTime : -1, cancelled:true, restored:false}
      }
      if (video && video.currentTime >= 0.3 && text.includes('有效观看')) {
        return {text, t: video.currentTime, cancelled:false, restored:true}
      }
      return null
    })()`, 10000)
    check(afterRestore.restored, 'page refresh restores player', afterRestore)
    check(!afterRestore.cancelled, 'restore seek is not treated as skip', afterRestore)
    check(afterRestore.text.includes('有效观看'), 'refresh keeps watch session', afterRestore)
    check(afterRestore.t >= 0.3, 'restore seek reaches saved position', afterRestore)
    await shot(cdp, '05-refresh-restore')

    await delay(500)
    await cdp.eval(`(() => {
      const video = document.querySelector('#rv-campaign-player video, video#rv-campaign-player, video')
      const next = Math.min((video.duration || 3) - 0.05, (video.currentTime || 0) + 1.5)
      video.currentTime = next
      video.dispatchEvent(new Event('seeking', {bubbles: true}))
      return video.currentTime
    })()`)
    await delay(1200)
    const skipped = await cdp.eval(`document.body.innerText`)
    check(
      skipped.includes('快进后需要重新观看') || skipped.includes('开始观看商家广告'),
      'user skip remains restricted',
      {snippet: skipped.slice(0, 240)}
    )
    await shot(cdp, '06-user-skip')

    if (skipped.includes('开始观看商家广告')) {
      await cdp.eval(`(() => {
        const btn = [...document.querySelectorAll('*')].find(el => (el.innerText || '').trim() === '开始观看商家广告')
        if (btn) btn.click()
        return true
      })()`)
      await waitFor(cdp, `!!document.querySelector('#rv-campaign-player video, video#rv-campaign-player, video')`)
    } else {
      await waitFor(cdp, `document.body.innerText.includes('开始观看商家广告')`)
      await cdp.eval(`(() => {
        const btn = [...document.querySelectorAll('*')].find(el => (el.innerText || '').trim() === '开始观看商家广告')
        if (btn) btn.click()
        return true
      })()`)
      await waitFor(cdp, `!!document.querySelector('#rv-campaign-player video, video#rv-campaign-player, video')`)
    }

    await cdp.eval(`(() => {
      const video = document.querySelector('#rv-campaign-player video, video#rv-campaign-player, video')
      video.muted = true
      return video.play()
    })()`)
    await delay(1000)
    await cdp.send('Network.emulateNetworkConditions', {
      offline: true, latency: 0, downloadThroughput: 0, uploadThroughput: 0
    })
    await delay(7000)
    await cdp.send('Network.emulateNetworkConditions', {
      offline: false, latency: 0, downloadThroughput: -1, uploadThroughput: -1
    })
    await delay(2500)
    const afterNet = await cdp.eval(`document.body.innerText`)
    const reserved = mysql(
      "SELECT COUNT(*) FROM reward_campaign_funding_holds WHERE state='reserved'"
    )
    const openSessions = mysql(
      "SELECT COUNT(*) FROM reward_campaign_watch_sessions WHERE state IN ('created','watching','paused','ready')"
    )
    const recovered = afterNet.includes('有效观看')
    const released = reserved === '0' && (afterNet.includes('开始观看商家广告') || afterNet.includes('观看核验中断') || afterNet.includes('取消观看失败'))
    check(recovered || released, 'network failure recovers or releases funds', {
      recovered, reserved, openSessions, snippet: afterNet.slice(0, 240)
    })
    await shot(cdp, '07-network')

    if (afterNet.includes('有效观看')) {
      await cdp.eval(`(() => {
        const btn = [...document.querySelectorAll('*')].find(el => (el.innerText || '').trim() === '取消观看')
        if (btn) btn.click()
        return true
      })()`)
      await delay(1000)
    }
    const finalReserved = mysql(
      "SELECT COUNT(*) FROM reward_campaign_funding_holds WHERE state='reserved'"
    )
    check(finalReserved === '0', 'browser session funds released at end', {finalReserved})

    ws.close()
    console.log('TOTAL', count)
  } finally {
    chromeProc.kill('SIGTERM')
  }
}

main().catch(err => {
  console.error(err && err.stack ? err.stack : err)
  process.exit(1)
})
