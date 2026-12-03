/**
 * 在 headless Edge 当前页执行一段表达式并打印结果（CDP）。
 * 用法：node .doubao/ui/eval.mjs "localStorage.getItem('PERMISSIONS')"
 */
const CDP = process.env.CDP || 'http://127.0.0.1:9222'
const expr = process.argv[2]
if (!expr) {
  console.error('用法：node eval.mjs "<js expression>"')
  process.exit(2)
}

class Session {
  constructor(wsUrl) {
    this.wsUrl = wsUrl
    this.id = 0
    this.pending = new Map()
  }
  open() {
    return new Promise((resolve, reject) => {
      this.ws = new WebSocket(this.wsUrl)
      this.ws.onopen = resolve
      this.ws.onerror = reject
      this.ws.onmessage = (e) => {
        const msg = JSON.parse(e.data)
        if (msg.id && this.pending.has(msg.id)) {
          const { resolve: r } = this.pending.get(msg.id)
          this.pending.delete(msg.id)
          r(msg)
        }
      }
    })
  }
  send(method, params = {}) {
    const id = ++this.id
    return new Promise((resolve) => {
      this.pending.set(id, { resolve })
      this.ws.send(JSON.stringify({ id, method, params }))
    })
  }
  async eval(expression) {
    const r = await this.send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true })
    return r.result?.result?.value ?? r.result?.exceptionDetails?.text
  }
  close() { this.ws.close() }
}

const targets = await (await fetch(`${CDP}/json`)).json()
const page = targets.find(t => t.type === 'page')
if (!page) {
  console.error('没有可用的页面 target')
  process.exit(1)
}
const s = new Session(page.webSocketDebuggerUrl)
await s.open()
const value = await s.eval(expr)
console.log(typeof value === 'string' ? value : JSON.stringify(value, null, 2))
s.close()
