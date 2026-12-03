/**
 * 遍历 admin_ui 所有菜单页面（CDP，headless Edge），收集契约问题。
 *
 * 每个页面：切 hash → 等 2.5s → 抓 innerText 摘要、表格行数、该页触发的 4xx/5xx、console 错误。
 * 结果写 `OUT/pages.json`（默认 runtime/ui/pages.json）。
 */
import fs from 'node:fs'
import path from 'node:path'

const BASE = process.env.BASE || 'http://127.0.0.1:9030'
const CDP = process.env.CDP || 'http://127.0.0.1:9222'
const OUT = process.env.OUT || 'runtime/ui'
const PAGES = process.env.PAGES ? JSON.parse(process.env.PAGES) : null

class Session {
  constructor(wsUrl) {
    this.wsUrl = wsUrl
    this.id = 0
    this.pending = new Map()
    this.events = []
  }
  async open() {
    this.ws = new WebSocket(this.wsUrl)
    await new Promise((res, rej) => {
      this.ws.addEventListener('open', res)
      this.ws.addEventListener('error', rej)
    })
    this.ws.addEventListener('message', (ev) => {
      const msg = JSON.parse(ev.data)
      if (msg.id && this.pending.has(msg.id)) {
        const p = this.pending.get(msg.id)
        this.pending.delete(msg.id)
        msg.error ? p.reject(new Error(JSON.stringify(msg.error))) : p.resolve(msg.result)
      } else if (msg.method) this.events.push(msg)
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
      }, 20000)
    })
  }
  async eval(expression) {
    const r = await this.send('Runtime.evaluate', { expression, returnByValue: true, userGesture: true })
    if (r.exceptionDetails) throw new Error(r.exceptionDetails.exception?.description || r.exceptionDetails.text)
    return r.result.value
  }
  drain() {
    const net = []
    const err = []
    while (this.events.length) {
      const ev = this.events.shift()
      if (ev.method === 'Network.responseReceived') {
        const { status, url } = ev.params.response
        if (status >= 400) net.push({ status, url })
      }
      if (ev.method === 'Network.loadingFailed') net.push({ status: 'FAILED', url: ev.params.errorText })
      if (ev.method === 'Runtime.consoleAPICalled' && ev.params.type === 'error') {
        err.push(ev.params.args.map((a) => a.value ?? a.description ?? '').join(' ').slice(0, 260))
      }
      if (ev.method === 'Runtime.exceptionThrown') {
        err.push(('EXC: ' + (ev.params.exceptionDetails.exception?.description || ev.params.exceptionDetails.text)).slice(0, 320))
      }
    }
    return { net, err }
  }
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
const pages = PAGES || [
  '/home/dashboard',
  '/website/lang/index',
  '/website/platform/index',
  '/website/bannerCate/index',
  '/website/banner/index',
  '/website/downloadCate/index',
  '/website/download/index',
  '/website/feedback/index',
  '/website/friendLink/index',
  '/website/jobOffers/index',
  '/website/newsCate/index',
  '/website/news/index',
  '/website/productCate/index',
  '/website/product/index',
  '/website/seo/index',
  '/website/videoCate/index',
  '/website/video/index',
  '/website/message/index',
  '/system/monitor/index',
  '/system/admin/index',
  '/system/permission/index',
  '/system/group/index',
  '/system/config/index',
  '/system/log/index',
  '/system/apiLog/index'
]

const res = await fetch(`${CDP}/json/new?${encodeURIComponent('about:blank')}`, { method: 'PUT' })
const target = await res.json()
const s = await new Session(target.webSocketDebuggerUrl).open()
await s.send('Page.enable')
await s.send('Runtime.enable')
await s.send('Network.enable')

await s.send('Page.navigate', { url: `${BASE}/#${pages[0]}` })
await sleep(4000)
s.drain()

const out = []
for (const path of pages) {
  await s.eval(`location.hash = ${JSON.stringify('#' + path)}`)
  await sleep(2500)
  let view = {}
  try {
    view = await s.eval(`(() => {
      const rows = document.querySelectorAll('.el-table__body tbody tr').length;
      const total = (document.querySelector('.el-pagination__total')?.innerText || '').trim();
      const empty = !!document.querySelector('.el-table__empty-text');
      return { rows, total, empty, text: document.body.innerText.slice(0, 260).replace(/\\n+/g, ' | ') };
    })()`)
  } catch (e) {
    view = { error: String(e.message).slice(0, 200) }
  }
  const d = s.drain()
  out.push({ path, ...view, net: d.net, err: d.err })
  console.log(`${d.net.length || d.err.length ? 'ERR' : 'OK '} ${path} rows=${view.rows ?? '?'} total=${view.total || '-'} net=${d.net.length} console=${d.err.length}`)
}

fs.mkdirSync(OUT, { recursive: true })
fs.writeFileSync(path.join(OUT, 'pages.json'), JSON.stringify(out, null, 2))
s.close?.()
process.exit(0)
