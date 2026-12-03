/**
 * admin_ui 登录流（CDP，headless Edge）。
 *
 * 验证：验证码 → login → 路由跳转 → 菜单渲染。
 * 验证码 key 从网络响应里抓（页面自己请求的那一次），答案从后端 file 缓存读，
 * 算法：sha1("cache:captcha:<key>")，与 FileStore::pathFor() 一致。
 */
import { execFileSync } from 'node:child_process'
import { createHash } from 'node:crypto'

const BASE = process.env.BASE || 'http://127.0.0.1:9030'
const CDP = process.env.CDP || 'http://127.0.0.1:9222'
const OUT = process.env.OUT || 'runtime/ui'
// 验证码答案要进容器读 file 缓存，容器名允许覆盖（compose 项目名不同时会变）
const CONTAINER = process.env.CMS_CONTAINER || 'typephp-skeleton-app'
// CMS_USER/CMS_PASS 用来验「低权限账号登录后菜单被裁」；默认还是超管 admin
const USER = process.env.CMS_USER || 'admin'
const PASS = process.env.CMS_PASS || 'admin'
const SHOT = process.env.SHOT || 'after-login'

class Session {
  constructor(wsUrl) {
    this.wsUrl = wsUrl
    this.id = 0
    this.pending = new Map()
    this.events = []
    this.bodies = []
  }

  async open() {
    this.ws = new WebSocket(this.wsUrl)
    await new Promise((resolve, reject) => {
      this.ws.addEventListener('open', resolve)
      this.ws.addEventListener('error', reject)
    })
    this.ws.addEventListener('message', (ev) => {
      const msg = JSON.parse(ev.data)
      if (msg.id && this.pending.has(msg.id)) {
        const { resolve, reject } = this.pending.get(msg.id)
        this.pending.delete(msg.id)
        msg.error ? reject(new Error(JSON.stringify(msg.error))) : resolve(msg.result)
      } else if (msg.method) {
        this.events.push(msg)
      }
    })
    return this
  }

  send(method, params = {}) {
    const id = ++this.id
    this.ws.send(JSON.stringify({ id, method, params }))
    return new Promise((resolve, reject) => {
      this.pending.set(id, { resolve, reject })
      setTimeout(() => {
        if (this.pending.has(id)) {
          this.pending.delete(id)
          reject(new Error('timeout: ' + method))
        }
      }, 30000)
    })
  }

  async eval(expression, awaitPromise = false) {
    const r = await this.send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise, userGesture: true })
    if (r.exceptionDetails) {
      throw new Error('JS: ' + (r.exceptionDetails.exception?.description || r.exceptionDetails.text))
    }
    return r.result.value
  }

  async shot(name) {
    const r = await this.send('Page.captureScreenshot', { format: 'png' })
    const fs = await import('node:fs')
    fs.mkdirSync(OUT, { recursive: true })
    fs.writeFileSync(`${OUT}/${name}.png`, Buffer.from(r.data, 'base64'))
  }

  /** 处理事件：收集 4xx/5xx、console 错误、captcha 响应体 */
  async drain(minutes = 0) {
    const netFail = []
    const consoleErr = []
    while (this.events.length) {
      const ev = this.events.shift()
      if (ev.method === 'Network.responseReceived') {
        const { status, url } = ev.params.response
        if (status >= 400) netFail.push({ status, url })
        if (url.includes('/api/admin/getCaptcha')) {
          try {
            const body = await this.send('Network.getResponseBody', { requestId: ev.params.requestId })
            this.bodies.push({ url, body: body.body })
          } catch (e) {
            this.bodies.push({ url, error: String(e.message) })
          }
        }
      }
      if (ev.method === 'Network.loadingFailed') netFail.push({ status: 'FAILED', url: ev.params.errorText })
      if (ev.method === 'Runtime.consoleAPICalled' && ev.params.type === 'error') {
        consoleErr.push(ev.params.args.map((a) => a.value ?? a.description ?? '').join(' ').slice(0, 300))
      }
      if (ev.method === 'Runtime.exceptionThrown') {
        consoleErr.push(('EXC: ' + (ev.params.exceptionDetails.exception?.description || ev.params.exceptionDetails.text)).slice(0, 400))
      }
    }
    return { netFail, consoleErr }
  }
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

function captchaAnswer(key) {
  const file = createHash('sha1').update(`cache:captcha:${key}`).digest('hex') + '.cache'
  const raw = execFileSync('docker', ['exec', CONTAINER, 'sh', '-c', `cat runtime/cache/${file}`], {
    encoding: 'utf8'
  })
  const m = raw.match(/"answer":"([^"]+)"/)
  if (!m) throw new Error('缓存里没有 answer: ' + file)
  return m[1]
}

// --- 打开页面
const res = await fetch(`${CDP}/json/new?${encodeURIComponent('about:blank')}`, { method: 'PUT' })
const page = await res.json()
const s = await new Session(page.webSocketDebuggerUrl).open()
await s.send('Page.enable')
await s.send('Runtime.enable')
await s.send('Network.enable')

await s.send('Page.navigate', { url: `${BASE}/#/login` })
// 等输入框出现
for (let i = 0; i < 60; i++) {
  await sleep(500)
  try {
    const n = await s.eval(`document.querySelectorAll('.login-form input').length`)
    if (n >= 3) break
  } catch {}
}
await sleep(1500)

// 抓 captcha key（页面上一次请求；如果没有就手动触发一次刷新）
let key = null
let net = await s.drain()
for (const b of s.bodies) {
  try {
    const j = JSON.parse(b.body)
    if (j?.data?.key) key = j.data.key
  } catch {}
}
if (!key) {
  console.log(JSON.stringify({ step: 'captcha', note: '页面未自动取验证码，点击刷新', bodies: s.bodies, net }, null, 2))
  await s.eval(`document.querySelector('.login-code-img')?.click()`)
  await sleep(1500)
  await s.drain()
  for (const b of s.bodies) {
    try {
      const j = JSON.parse(b.body)
      if (j?.data?.key) key = j.data.key
    } catch {}
  }
}
if (!key) {
  console.log(JSON.stringify({ ok: false, step: 'captcha', net, bodies: s.bodies }, null, 2))
  process.exit(2)
}

const answer = captchaAnswer(key)

// --- 填表并提交
const filled = await s.eval(`(() => {
  const inputs = [...document.querySelectorAll('.login-form input')];
  const setVal = (el, v) => {
    const setter = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set;
    setter.call(el, v);
    el.dispatchEvent(new Event('input', { bubbles: true }));
    el.dispatchEvent(new Event('change', { bubbles: true }));
  };
  setVal(inputs[0], ${JSON.stringify(USER)});
  setVal(inputs[1], ${JSON.stringify(PASS)});
  setVal(inputs[2], ${JSON.stringify(answer)});
  return inputs.map(i => i.value);
})()`)

await s.eval(`document.querySelector('.login-submit')?.click()`)
await sleep(4000)

let hash = ''
for (let i = 0; i < 20; i++) {
  hash = await s.eval('location.hash')
  if (!hash.includes('/login')) break
  await sleep(700)
}
await s.shot(SHOT)
const state = await s.eval(`(() => ({
  hash: location.hash,
  token: (document.cookie.match(/(?:^|;\\s*)TOKEN=([^;]+)/) || [])[1] || '',
  menu: [...document.querySelectorAll('.el-menu .el-sub-menu__title, .el-menu .el-menu-item')].map(e => e.innerText.trim()).filter(Boolean).slice(0, 40),
  text: document.body.innerText.slice(0, 600)
}))()`)
net = await s.drain()

console.log(JSON.stringify({
  ok: !state.hash.includes('/login'),
  captchaKey: key,
  answer,
  filled,
  state,
  netFail: net.netFail,
  consoleErr: net.consoleErr
}, null, 2))
s.ws.close()
process.exit(0)
