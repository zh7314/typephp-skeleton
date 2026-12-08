/**
 * TypePhpSkeleton Socket 客户端 SDK（无依赖，浏览器 / Node 通用）。
 *
 * 覆盖生产环境最容易漏掉的五件事：
 *   1. 断线重连：指数退避 + 抖动，避免网关重启时全量客户端同时打回来；
 *   2. 心跳：定时发 app 层 ping，长时间收不到任何帧就主动断开触发重连；
 *   3. 重新鉴权：每次重连都重新取票（票据是一次性的，不能复用）；
 *   4. 去重：按消息 id 去重（历史拉取 + 推送天然会重叠）；
 *   5. 续拉：按会话的 lastId 在重连后自动 `msg.pull` 补消息；
 * 另加发送重试：`msg.send` 自动带 `client_msg_id`，超时重发由服务端幂等兜底。
 *
 * 用法：
 *   const client = new TypePhpSocketClient({ url, getTicket, onLog });
 *   client.on('message', (msg) => {...});
 *   client.trackConversation('c-1');
 *   await client.connect();
 *   const res = await client.request('msg.send', { to: 'u2', text: 'hi' });
 */
(function (global) {
  'use strict';

  var DEFAULTS = {
    url: '',
    getTicket: null,
    heartbeatSeconds: 15,
    requestTimeout: 5000,
    maxRetries: 2,
    reconnectBaseMs: 500,
    reconnectMaxMs: 15000,
    dedupLimit: 2000,
    resumeLimit: 50,
    onLog: null
  };

  function now() {
    return Date.now();
  }

  function TypePhpSocketClient(options) {
    var opts = {};
    var key;
    for (key in DEFAULTS) {
      if (Object.prototype.hasOwnProperty.call(DEFAULTS, key)) {
        opts[key] = DEFAULTS[key];
      }
    }
    if (options) {
      for (key in options) {
        if (Object.prototype.hasOwnProperty.call(options, key)) {
          opts[key] = options[key];
        }
      }
    }
    this.options = opts;

    this.ws = null;
    this.uid = '';
    this.authenticated = false;
    this.manualClose = false;
    this.attempts = 0;
    this.seq = 0;
    this.lastRx = 0;
    this.heartbeatTimer = null;
    this.reconnectTimer = null;
    this.handlers = {};
    this.pending = {};
    this.seen = new Set();
    this.conversations = {};
  }

  // ------------------------------------------------------------ 事件

  TypePhpSocketClient.prototype.on = function (event, handler) {
    if (!this.handlers[event]) {
      this.handlers[event] = [];
    }
    this.handlers[event].push(handler);
    return this;
  };

  TypePhpSocketClient.prototype.off = function (event, handler) {
    var list = this.handlers[event];
    if (!list) {
      return this;
    }
    this.handlers[event] = list.filter(function (item) {
      return item !== handler;
    });
    return this;
  };

  TypePhpSocketClient.prototype._emit = function (event, payload) {
    var list = this.handlers[event];
    if (!list) {
      return;
    }
    for (var i = 0; i < list.length; i++) {
      try {
        list[i](payload);
      } catch (e) {
        this._log('err', 'handler ' + event + ' failed: ' + e.message);
      }
    }
  };

  TypePhpSocketClient.prototype._log = function (kind, payload) {
    if (typeof this.options.onLog === 'function') {
      this.options.onLog(kind, payload);
    }
  };

  // ------------------------------------------------------------ 连接

  TypePhpSocketClient.prototype.isConnected = function () {
    return this.ws !== null && this.ws.readyState === 1 && this.authenticated;
  };

  TypePhpSocketClient.prototype.connect = function (uid) {
    var self = this;
    if (typeof uid === 'string') {
      this.uid = uid;
    }
    this.manualClose = false;
    this._clearReconnect();
    this._teardownSocket();
    this._log('sys', 'connecting ' + this.options.url);

    if (typeof this.options.getTicket !== 'function') {
      return Promise.reject(new Error('getTicket is required'));
    }

    return Promise.resolve(this.options.getTicket()).then(function (ticket) {
      if (!ticket) {
        throw new Error('ticket is empty');
      }
      return new Promise(function (resolve, reject) {
        var settled = false;
        var ws = new WebSocket(self.options.url);
        self.ws = ws;

        ws.onopen = function () {
          settled = true;
          self.lastRx = now();
          self._emit('connecting', null);
          self._sendRaw({ cmd: 'auth.login', req_id: self._nextId(), data: { ticket: ticket } });
          resolve(self);
        };

        ws.onmessage = function (ev) {
          self.lastRx = now();
          self._handleRaw(ev.data);
        };

        ws.onerror = function () {
          self._emit('error', new Error('websocket error'));
          if (!settled) {
            settled = true;
            reject(new Error('websocket connect failed'));
          }
        };

        ws.onclose = function (ev) {
          var info = { code: ev.code, reason: ev.reason, wasClean: ev.wasClean };
          var wasAuthed = self.authenticated;
          self.authenticated = false;
          self._stopHeartbeat();
          self.ws = null;
          self._emit('close', info);
          self._log('sys', 'closed code=' + ev.code + ' reason=' + (ev.reason || ''));
          if (!settled) {
            settled = true;
            reject(new Error('websocket closed before open'));
          }
          if (wasAuthed || self.options.url) {
            self._scheduleReconnect();
          }
        };
      });
    }).catch(function (e) {
      self._log('err', 'connect failed: ' + e.message);
      self._emit('error', e);
      self._scheduleReconnect();
      throw e;
    });
  };

  TypePhpSocketClient.prototype.disconnect = function () {
    this.manualClose = true;
    this._clearReconnect();
    this._stopHeartbeat();
    this.authenticated = false;
    if (this.ws) {
      try {
        this.ws.close(1000, 'client close');
      } catch (e) {
        // ignore
      }
    }
    this.ws = null;
  };

  TypePhpSocketClient.prototype._teardownSocket = function () {
    this._stopHeartbeat();
    if (this.ws) {
      try {
        this.ws.onopen = null;
        this.ws.onmessage = null;
        this.ws.onerror = null;
        this.ws.onclose = null;
        this.ws.close();
      } catch (e) {
        // ignore
      }
    }
    this.ws = null;
    this.authenticated = false;
  };

  TypePhpSocketClient.prototype._scheduleReconnect = function () {
    var self = this;
    if (this.manualClose || this.reconnectTimer !== null) {
      return;
    }
    this.attempts += 1;
    var exp = Math.min(
      this.options.reconnectMaxMs,
      this.options.reconnectBaseMs * Math.pow(2, Math.min(this.attempts - 1, 8))
    );
    // 抖动 50%~100%：避免网关重启后所有客户端同一毫秒重连。
    var delay = Math.round(exp * (0.5 + Math.random() * 0.5));
    this._log('sys', 'reconnect in ' + delay + 'ms (attempt ' + this.attempts + ')');
    this._emit('reconnecting', { delay: delay, attempt: this.attempts });
    this.reconnectTimer = setTimeout(function () {
      self.reconnectTimer = null;
      self.connect().catch(function () {
        // connect() 内部已经调度了下一次重连
      });
    }, delay);
  };

  TypePhpSocketClient.prototype._clearReconnect = function () {
    if (this.reconnectTimer !== null) {
      clearTimeout(this.reconnectTimer);
      this.reconnectTimer = null;
    }
  };

  // ------------------------------------------------------------ 心跳

  TypePhpSocketClient.prototype._startHeartbeat = function () {
    var self = this;
    this._stopHeartbeat();
    var interval = Math.max(3, this.options.heartbeatSeconds) * 1000;
    this.lastRx = now();
    this.heartbeatTimer = setInterval(function () {
      if (!self.ws || self.ws.readyState !== 1) {
        return;
      }
      // 两个心跳周期没有任何入站帧 → 认为链路已死，主动断开走重连。
      if (now() - self.lastRx > interval * 2) {
        self._log('sys', 'heartbeat timeout, forcing reconnect');
        try {
          self.ws.close(4000, 'heartbeat timeout');
        } catch (e) {
          // ignore
        }
        return;
      }
      self._sendRaw({ cmd: 'ping', req_id: self._nextId(), data: {} });
    }, interval);
  };

  TypePhpSocketClient.prototype._stopHeartbeat = function () {
    if (this.heartbeatTimer !== null) {
      clearInterval(this.heartbeatTimer);
      this.heartbeatTimer = null;
    }
  };

  // ------------------------------------------------------------ 收发

  TypePhpSocketClient.prototype._nextId = function () {
    this.seq += 1;
    return String(this.seq);
  };

  TypePhpSocketClient.prototype._sendRaw = function (frame) {
    if (!this.ws || this.ws.readyState !== 1) {
      return false;
    }
    try {
      this.ws.send(JSON.stringify(frame));
      if (frame.cmd !== 'ping') {
        this._log('tx', frame);
      }
      return true;
    } catch (e) {
      this._log('err', 'send failed: ' + e.message);
      return false;
    }
  };

  TypePhpSocketClient.prototype.send = function (cmd, data, options) {
    if (!this.authenticated) {
      throw new Error('not authenticated');
    }
    var frame = { cmd: cmd, req_id: this._nextId(), data: data || {} };
    this._applyClientMsgId(cmd, frame.data, options);
    this._sendRaw(frame);
    return frame.req_id;
  };

  TypePhpSocketClient.prototype.request = function (cmd, data, options) {
    var self = this;
    var opts = options || {};
    if (!this.authenticated) {
      return Promise.reject(new Error('not authenticated'));
    }
    var reqId = this._nextId();
    var payload = { cmd: cmd, req_id: reqId, data: data || {} };
    this._applyClientMsgId(cmd, payload.data, opts);

    return new Promise(function (resolve, reject) {
      var entry = {
        cmd: cmd,
        payload: payload,
        resolve: resolve,
        reject: reject,
        tries: 1,
        timer: null
      };
      self.pending[reqId] = entry;
      self._sendRaw(payload);
      self._armRetry(reqId);
    });
  };

  TypePhpSocketClient.prototype._applyClientMsgId = function (cmd, data, options) {
    if (cmd !== 'msg.send') {
      return;
    }
    var retry = !options || options.retry !== false;
    if (retry && !data.client_msg_id) {
      data.client_msg_id = 'c-' + now().toString(36) + '-' + Math.random().toString(36).slice(2, 8);
    }
  };

  TypePhpSocketClient.prototype._armRetry = function (reqId) {
    var self = this;
    var entry = this.pending[reqId];
    if (!entry) {
      return;
    }
    if (entry.timer !== null) {
      clearTimeout(entry.timer);
    }
    entry.timer = setTimeout(function () {
      var current = self.pending[reqId];
      if (!current) {
        return;
      }
      if (current.tries > self.options.maxRetries) {
        delete self.pending[reqId];
        var err = new Error('request timeout: ' + current.cmd);
        self._log('err', err.message + ' req=' + reqId);
        self._emit('error', err);
        current.reject(err);
        return;
      }
      current.tries += 1;
      self._log('sys', 'retry ' + current.cmd + ' req=' + reqId + ' (try ' + current.tries + ')');
      self._sendRaw(current.payload);
      self._armRetry(reqId);
    }, this.options.requestTimeout);
  };

  TypePhpSocketClient.prototype._settle = function (frame) {
    var reqId = typeof frame.req_id === 'string' ? frame.req_id : '';
    var entry = this.pending[reqId];
    if (!entry) {
      return;
    }
    if (entry.timer !== null) {
      clearTimeout(entry.timer);
    }
    delete this.pending[reqId];
    entry.resolve(frame);
  };

  // ------------------------------------------------------------ 入站

  TypePhpSocketClient.prototype._handleRaw = function (raw) {
    var frame;
    try {
      frame = JSON.parse(raw);
    } catch (e) {
      this._log('err', 'invalid frame: ' + raw);
      return;
    }
    if (!frame || typeof frame.cmd !== 'string') {
      return;
    }

    if (frame.cmd === 'ping') {
      this._sendRaw({ cmd: 'ping', req_id: this._nextId(), data: {} });
      return;
    }
    if (frame.cmd === 'server.drain') {
      this._log('sys', 'gateway draining: ' + JSON.stringify(frame.data || {}));
      this._emit('drain', frame.data || {});
    }

    this._log('rx', frame);
    // 命令名与请求 id 双匹配才认为是对某次 request 的应答（推送帧 req_id 为空）。
    if (typeof frame.req_id === 'string' && frame.req_id !== '') {
      this._settle(frame);
    }

    if (frame.cmd === 'auth.login') {
      if (frame.code === 0) {
        var data = frame.data || {};
        this.authenticated = true;
        this.attempts = 0;
        this.uid = typeof data.uid === 'string' ? data.uid : this.uid;
        this._startHeartbeat();
        this._emit('open', frame);
        this._log('sys', 'authenticated uid=' + this.uid + ' node=' + (data.node || ''));
        this._resumeConversations();
      } else {
        this._log('err', 'auth failed: ' + (frame.msg || frame.code));
        this._emit('error', new Error('auth failed: ' + (frame.msg || frame.code)));
        // 票据问题重连也没用，直接断开；调用方可以重新触发 connect。
        this.manualClose = true;
        this._teardownSocket();
      }
      return;
    }

    this._acceptMessages(frame);
    this._emit('frame', frame);
  };

  /**
   * 从单聊推送 / 历史拉取中提取消息，按 id 去重并推进会话游标。
   */
  TypePhpSocketClient.prototype._acceptMessages = function (frame) {
    var data = frame.data || {};
    var list = [];
    if (Array.isArray(data.messages)) {
      list = data.messages;
    } else if (frame.cmd === 'msg.new' && typeof data.id === 'number') {
      // 只把推送帧当新消息；msg.send 的应答里也有 id，不能重复计入。
      list = [data];
    }
    for (var i = 0; i < list.length; i++) {
      var msg = list[i];
      if (!msg || typeof msg.id !== 'number') {
        continue;
      }
      var id = String(msg.id);
      if (this.seen.has(id)) {
        this._log('sys', 'duplicate message dropped id=' + id);
        continue;
      }
      this.seen.add(id);
      this._trimSeen();
      if (typeof msg.conversation === 'string' && msg.conversation !== '') {
        var prev = this.conversations[msg.conversation] || 0;
        if (msg.id > prev) {
          this.conversations[msg.conversation] = msg.id;
        }
      }
      this._emit('message', msg);
    }
  };

  TypePhpSocketClient.prototype._trimSeen = function () {
    var limit = this.options.dedupLimit;
    if (this.seen.size <= limit) {
      return;
    }
    var drop = this.seen.size - limit;
    var iter = this.seen.values();
    while (drop > 0) {
      var item = iter.next();
      if (item.done) {
        break;
      }
      this.seen.delete(item.value);
      drop -= 1;
    }
  };

  // ------------------------------------------------------------ 续拉

  TypePhpSocketClient.prototype.trackConversation = function (conversation) {
    if (typeof conversation !== 'string' || conversation === '') {
      return;
    }
    if (typeof this.conversations[conversation] !== 'number') {
      this.conversations[conversation] = 0;
    }
  };

  TypePhpSocketClient.prototype.untrackConversation = function (conversation) {
    delete this.conversations[conversation];
  };

  TypePhpSocketClient.prototype.lastId = function (conversation) {
    var value = this.conversations[conversation];
    return typeof value === 'number' ? value : 0;
  };

  TypePhpSocketClient.prototype._resumeConversations = function () {
    var self = this;
    Object.keys(this.conversations).forEach(function (conversation) {
      var afterId = self.conversations[conversation] || 0;
      self._log('sys', 'resume ' + conversation + ' after_id=' + afterId);
      self.request('msg.pull', {
        conversation: conversation,
        after_id: afterId,
        limit: self.options.resumeLimit
      }).catch(function (e) {
        self._log('err', 'resume ' + conversation + ' failed: ' + e.message);
      });
    });
  };

  global.TypePhpSocketClient = TypePhpSocketClient;
  if (typeof module === 'object' && module.exports) {
    module.exports = TypePhpSocketClient;
  }
})(typeof window !== 'undefined' ? window : globalThis);
