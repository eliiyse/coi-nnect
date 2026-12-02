<?php
require_once __DIR__ . '/../../src/messaging.php';
require_login();
chat_ensure_schema();

$with = (int)($_GET['with'] ?? 0);
$isStudent = chat_is_student();
$page_title = 'Messages';
require_once __DIR__ . '/../../src/header.php';
?>

<div class="msg-app" id="msgApp"
     data-with="<?= $with ?>"
     data-api="<?= e(u('messages/api.php')) ?>"
     data-base="<?= e(u('messages/index.php')) ?>"
     data-token="<?= e(csrf_token()) ?>"
     data-max="<?= CHAT_MAX_FILE ?>"
     data-body-max="<?= CHAT_MAX_BODY ?>">

  <aside class="msg-side" aria-label="Conversations">
    <div class="msg-side-head">
      <h2 class="msg-side-title">Chats</h2>
      <button type="button" class="btn btn-orange btn-sm text-nowrap" id="msgNewBtn"><i class="bi bi-pencil-square"></i> New message</button>
    </div>
    <div class="msg-search">
      <i class="bi bi-search" aria-hidden="true"></i>
      <input type="search" id="msgFilter" placeholder="Search conversations" autocomplete="off" aria-label="Search conversations">
    </div>
    <div class="msg-list" id="msgList" aria-live="polite"></div>

    <div class="msg-new" id="msgNew" hidden>
      <div class="msg-new-head">
        <button type="button" class="msg-icon-btn" id="msgNewBack" aria-label="Back to chats"><i class="bi bi-arrow-left"></i></button>
        <strong>New message</strong>
      </div>
      <div class="msg-search">
        <i class="bi bi-search" aria-hidden="true"></i>
        <input type="search" id="msgContactQ" placeholder="Search officers or students by name" autocomplete="off" aria-label="Search people">
      </div>
      <div class="msg-list" id="msgContacts"></div>
    </div>
  </aside>

  <section class="msg-main">
    <div class="msg-empty" id="msgEmpty">
      <span class="msg-empty-icon"><i class="bi bi-chat-dots"></i></span>
      <h3>Your messages</h3>
      <p>Send a private message to any officer or student.</p>
      <button type="button" class="btn btn-orange btn-sm" id="msgEmptyNew"><i class="bi bi-pencil-square"></i> New message</button>
    </div>

    <div class="msg-thread" id="msgThread" hidden>
      <div class="msg-thread-head">
        <button type="button" class="msg-icon-btn msg-back" id="msgBack" aria-label="Back to chats"><i class="bi bi-arrow-left"></i></button>
        <span class="msg-av" id="msgHeadAv"></span>
        <div class="msg-head-text">
          <strong id="msgHeadName"></strong>
          <span id="msgHeadRole"></span>
        </div>
      </div>

      <div class="msg-scroll" id="msgScroll">
        <button type="button" class="msg-earlier" id="msgEarlier" hidden>Load earlier messages</button>
        <div class="msg-stream" id="msgStream"></div>
        <button type="button" class="msg-jump" id="msgJump" hidden><i class="bi bi-arrow-down"></i> New messages</button>
      </div>

      <form class="msg-composer" id="msgForm" autocomplete="off">
        <div class="msg-closed" id="msgClosed" hidden>This person's account is no longer active, so you can't send new messages.</div>
        <div class="msg-file" id="msgFile" hidden>
          <i class="bi bi-paperclip"></i><span id="msgFileName"></span>
          <button type="button" class="msg-icon-btn" id="msgFileClear" aria-label="Remove attachment"><i class="bi bi-x-lg"></i></button>
        </div>
        <div class="msg-error" id="msgError" role="alert" hidden></div>
        <div class="msg-row">
          <input type="file" id="msgFileInput" hidden accept=".jpg,.jpeg,.png,.gif,.webp,.pdf,.txt,.docx,.xlsx,.pptx">
          <button type="button" class="msg-icon-btn msg-attach" id="msgAttach" aria-label="Attach a file"><i class="bi bi-paperclip"></i></button>
          <textarea id="msgBody" rows="1" maxlength="<?= CHAT_MAX_BODY ?>" placeholder="Type a message" aria-label="Message"></textarea>
          <button type="submit" class="msg-send" id="msgSend" aria-label="Send message"><i class="bi bi-send-fill"></i></button>
        </div>
      </form>
    </div>
  </section>
</div>

<style>
.msg-app { display: grid; grid-template-columns: minmax(280px, 340px) minmax(0, 1fr); height: clamp(480px, calc(100dvh - 11.5rem), 880px); border: 1px solid #e1e7ef; border-radius: 16px; background: #fff; overflow: hidden; }
.msg-side { position: relative; display: flex; flex-direction: column; min-height: 0; border-right: 1px solid #e8edf3; background: #fbfcfe; }
.msg-side-head { display: flex; align-items: center; justify-content: space-between; gap: .5rem; padding: .9rem 1rem .5rem; }
.msg-side-title { margin: 0; font-family: 'Bricolage Grotesque', sans-serif; font-size: 1.1rem; font-weight: 700; color: #0b1f3a; }
.msg-search { position: relative; margin: .4rem 1rem .6rem; }
.msg-search .bi { position: absolute; top: 50%; left: .75rem; transform: translateY(-50%); color: #8b97a8; font-size: .85rem; pointer-events: none; }
.msg-search input { width: 100%; padding: .5rem .75rem .5rem 2.1rem; border: 1px solid #dfe5ed; border-radius: 10px; background: #fff; font-size: .85rem; color: #0e1a2e; }
.msg-search input:focus { outline: none; border-color: #f5821f; box-shadow: 0 0 0 .2rem rgba(245, 130, 31, .15); }
.msg-list { flex: 1 1 auto; min-height: 0; overflow-y: auto; padding: 0 .5rem .5rem; }
.msg-item { display: flex; align-items: center; gap: .7rem; width: 100%; padding: .65rem .6rem; border: 0; border-radius: 12px; background: transparent; text-align: left; cursor: pointer; transition: background-color .12s ease; }
.msg-item:hover { background: #f1f4f8; }
.msg-item:focus-visible { outline: 2px solid #f5821f; outline-offset: -2px; }
.msg-item.is-active { background: #e9eef6; }
.msg-av { display: grid; place-items: center; flex: 0 0 auto; width: 42px; height: 42px; border-radius: 50%; background: #0b1f3a; color: #fff; font-size: .8rem; font-weight: 700; overflow: hidden; }
.msg-av img { width: 100%; height: 100%; object-fit: cover; }
.msg-item-text { flex: 1 1 auto; min-width: 0; }
.msg-item-top { display: flex; align-items: baseline; justify-content: space-between; gap: .5rem; }
.msg-item-name { font-size: .86rem; font-weight: 700; color: #0e1a2e; overflow-wrap: anywhere; }
.msg-item-time { flex: 0 0 auto; font-size: .68rem; color: #8b97a8; white-space: nowrap; }
.msg-item-bottom { display: flex; align-items: center; justify-content: space-between; gap: .5rem; margin-top: .1rem; }
.msg-item-preview { font-size: .78rem; color: #6b7a90; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.msg-item.is-unread .msg-item-preview { color: #0e1a2e; font-weight: 600; }
.msg-item-role { display: block; font-size: .66rem; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: #d97a1a; }
.msg-count { flex: 0 0 auto; min-width: 20px; height: 20px; padding: 0 .4rem; border-radius: 999px; background: #f28c28; color: #0b1f3a; font-size: .68rem; font-weight: 800; line-height: 20px; text-align: center; }
.msg-none { padding: 2rem 1rem; text-align: center; font-size: .82rem; color: #7b8798; }
.msg-new { position: absolute; inset: 0; z-index: 2; display: flex; flex-direction: column; background: #fbfcfe; }
.msg-new[hidden] { display: none; }
.msg-new-head { display: flex; align-items: center; gap: .5rem; padding: .9rem 1rem .4rem; color: #0b1f3a; }
.msg-icon-btn { display: inline-grid; place-items: center; flex: 0 0 auto; width: 36px; height: 36px; padding: 0; border: 0; border-radius: 10px; background: transparent; color: #526177; cursor: pointer; }
.msg-icon-btn:hover { background: #eef1f6; color: #0b1f3a; }
.msg-icon-btn:focus-visible { outline: 2px solid #f5821f; outline-offset: 1px; }
.msg-main { display: flex; flex-direction: column; min-width: 0; min-height: 0; }
.msg-empty { display: flex; flex: 1 1 auto; flex-direction: column; align-items: center; justify-content: center; gap: .4rem; padding: 2rem; text-align: center; }
.msg-empty[hidden] { display: none; }
.msg-empty h3 { margin: .3rem 0 0; font-family: 'Bricolage Grotesque', sans-serif; font-size: 1.15rem; font-weight: 700; color: #0b1f3a; }
.msg-empty p { max-width: 340px; margin: 0 0 .6rem; font-size: .85rem; color: #6b7a90; }
.msg-empty-icon { display: grid; place-items: center; width: 64px; height: 64px; border-radius: 20px; background: #fff3e3; color: #d97a1a; font-size: 1.7rem; }
.msg-thread { display: flex; flex: 1 1 auto; flex-direction: column; min-height: 0; }
.msg-thread[hidden] { display: none; }
.msg-thread-head { flex: 0 0 auto; display: flex; align-items: center; gap: .75rem; padding: .7rem 1rem; border-bottom: 1px solid #e8edf3; background: #fff; }
.msg-head-text { display: flex; flex-direction: column; min-width: 0; }
.msg-head-text strong { font-size: .95rem; color: #0e1a2e; overflow-wrap: anywhere; }
.msg-head-text span { font-size: .68rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: #d97a1a; }
.msg-back { display: none; }
.msg-scroll { position: relative; flex: 1 1 auto; min-height: 0; overflow-y: auto; padding: 1rem; background: #f6f8fb; }
.msg-earlier { display: block; margin: 0 auto .8rem; padding: .3rem .8rem; border: 1px solid #dfe5ed; border-radius: 999px; background: #fff; color: #4a5a72; font-size: .75rem; font-weight: 600; cursor: pointer; }
.msg-earlier[hidden] { display: none; }
.msg-stream { display: flex; flex-direction: column; gap: .25rem; }
.msg-day { align-self: center; margin: .7rem 0 .4rem; padding: .15rem .7rem; border-radius: 999px; background: #e6ebf2; color: #5b6b84; font-size: .68rem; font-weight: 700; }
.msg-bubble { max-width: min(75%, 560px); padding: .5rem .8rem; border-radius: 16px; font-size: .88rem; line-height: 1.45; overflow-wrap: anywhere; }
.msg-bubble.is-them { align-self: flex-start; border-bottom-left-radius: 5px; background: #fff; border: 1px solid #e4e9f0; color: #0e1a2e; }
.msg-bubble.is-me { align-self: flex-end; border-bottom-right-radius: 5px; background: #0b1f3a; color: #fff; }
.msg-text { white-space: pre-wrap; }
.msg-meta { display: flex; justify-content: flex-end; gap: .4rem; margin-top: .15rem; font-size: .64rem; opacity: .65; }
.msg-img { display: block; max-width: 100%; max-height: 260px; margin-bottom: .3rem; border-radius: 10px; }
.msg-doc { display: flex; align-items: center; gap: .6rem; margin-bottom: .3rem; padding: .5rem .65rem; border-radius: 10px; background: rgba(11, 31, 58, .07); color: inherit; text-decoration: none; }
.msg-bubble.is-me .msg-doc { background: rgba(255, 255, 255, .14); }
.msg-doc .bi { font-size: 1.3rem; color: #d97a1a; }
.msg-doc-name { display: block; font-size: .8rem; font-weight: 600; overflow-wrap: anywhere; }
.msg-doc-size { display: block; font-size: .68rem; opacity: .7; }
.msg-jump { position: sticky; bottom: .2rem; display: block; margin: .5rem auto 0; padding: .3rem .85rem; border: 0; border-radius: 999px; background: #0b1f3a; color: #fff; font-size: .75rem; font-weight: 600; box-shadow: 0 6px 16px rgba(11, 31, 58, .25); cursor: pointer; }
.msg-jump[hidden] { display: none; }
.msg-composer { flex: 0 0 auto; padding: .7rem 1rem .9rem; border-top: 1px solid #e8edf3; background: #fff; }
.msg-row { display: flex; align-items: flex-end; gap: .5rem; }
.msg-row textarea { flex: 1 1 auto; min-width: 0; min-height: 42px; max-height: 140px; padding: .6rem .9rem; border: 1px solid #dfe5ed; border-radius: 14px; background: #f8f9fb; font: inherit; font-size: .9rem; line-height: 1.4; color: #0e1a2e; resize: none; }
.msg-row textarea:focus { outline: none; border-color: #f5821f; background: #fff; box-shadow: 0 0 0 .2rem rgba(245, 130, 31, .15); }
.msg-attach { width: 42px; height: 42px; font-size: 1.1rem; }
.msg-send { display: inline-grid; place-items: center; flex: 0 0 auto; width: 42px; height: 42px; border: 0; border-radius: 50%; background: #f28c28; color: #fff; font-size: 1rem; cursor: pointer; transition: background-color .15s ease, opacity .15s ease; }
.msg-send:hover:not(:disabled) { background: #d97a1a; }
.msg-send:focus-visible { outline: 2px solid #0b1f3a; outline-offset: 2px; }
.msg-send:disabled { opacity: .5; cursor: default; }
.msg-file { display: flex; align-items: center; gap: .5rem; margin-bottom: .5rem; padding: .3rem .4rem .3rem .75rem; border: 1px solid #dfe5ed; border-radius: 10px; background: #f8f9fb; font-size: .8rem; color: #0e1a2e; }
.msg-file[hidden], .msg-error[hidden], .msg-closed[hidden] { display: none; }
.msg-file span { flex: 1 1 auto; min-width: 0; overflow-wrap: anywhere; }
.msg-error { margin-bottom: .5rem; padding: .45rem .75rem; border-radius: 10px; background: #fdeaea; color: #b53a34; font-size: .8rem; }
.msg-closed { margin-bottom: .5rem; padding: .45rem .75rem; border-radius: 10px; background: #f1f4f8; color: #5b6b84; font-size: .8rem; }
.msg-composer.is-closed .msg-row { display: none; }
@media (max-width: 991.98px) {
  .msg-app { display: block; position: relative; height: calc(100dvh - 9.5rem); min-height: 440px; }
  .msg-side, .msg-main { position: absolute; inset: 0; width: 100%; border-right: 0; }
  .msg-main { display: none; background: #fff; }
  .msg-app.is-thread .msg-side { display: none; }
  .msg-app.is-thread .msg-main { display: flex; }
  .msg-back { display: inline-grid; }
}
@media (max-width: 575.98px) {
  .msg-bubble { max-width: 88%; }
  .msg-scroll { padding: .75rem; }
  .msg-composer { padding: .6rem .7rem .75rem; }
  .msg-row textarea { font-size: 1rem; }
}
@media (prefers-reduced-motion: reduce) { .msg-item, .msg-send { transition: none; } }
</style>

<script>
(function () {
  var app = document.getElementById('msgApp');
  var cfg = {
    api: app.dataset.api,
    base: app.dataset.base,
    token: app.dataset.token,
    maxFile: parseInt(app.dataset.max, 10),
    maxBody: parseInt(app.dataset.bodyMax, 10),
    initialWith: parseInt(app.dataset.with, 10) || 0
  };
  var allowedExt = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'txt', 'docx', 'xlsx', 'pptx'];

  var el = {};
  ['msgList', 'msgFilter', 'msgNew', 'msgNewBtn', 'msgNewBack', 'msgContactQ', 'msgContacts', 'msgEmpty', 'msgEmptyNew', 'msgThread',
   'msgBack', 'msgHeadAv', 'msgHeadName', 'msgHeadRole', 'msgScroll', 'msgStream', 'msgEarlier', 'msgJump', 'msgForm', 'msgClosed',
   'msgFile', 'msgFileName', 'msgFileClear', 'msgError', 'msgFileInput', 'msgAttach', 'msgBody', 'msgSend'].forEach(function (id) {
    el[id] = document.getElementById(id);
  });

  var state = { threads: [], active: null, messages: [], seenId: 0, hasMore: false, file: null, sending: false, canSend: true, loadingThread: 0 };
  var threadTimer = null;

  function request(action, params, passive) {
    var qs = new URLSearchParams(Object.assign({ action: action }, params || {}));
    if (passive) qs.set('passive', '1');
    return fetch(cfg.api + '?' + qs.toString(), { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' } }).then(parse);
  }

  function parse(res) {
    var type = res.headers.get('content-type') || '';
    if (type.indexOf('application/json') === -1) {
      window.location.reload();
      return new Promise(function () {});
    }
    return res.json().then(function (data) {
      if (res.status === 401) { window.location.reload(); return new Promise(function () {}); }
      if (!res.ok || data.ok === false) { var err = new Error(data.message || 'Something went wrong.'); err.status = res.status; throw err; }
      return data;
    });
  }

  function setBadges(total) {
    document.querySelectorAll('.js-msg-badge').forEach(function (b) {
      b.textContent = total > 99 ? '99+' : String(total);
      b.hidden = total <= 0;
    });
  }

  function initials(user) { return user.initials || '?'; }

  function avatar(user) {
    var span = document.createElement('span');
    span.className = 'msg-av';
    fillAvatar(span, user);
    return span;
  }

  function fillAvatar(span, user) {
    span.textContent = '';
    if (user.avatar) {
      var img = document.createElement('img');
      img.src = user.avatar;
      img.alt = '';
      span.appendChild(img);
    } else {
      span.textContent = initials(user);
    }
  }

  function startOfDay(ts) { var d = new Date(ts * 1000); d.setHours(0, 0, 0, 0); return d.getTime(); }

  function clock(ts) { return new Date(ts * 1000).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }); }

  function listTime(ts) {
    var days = Math.round((startOfDay(Date.now() / 1000) - startOfDay(ts)) / 86400000);
    if (days <= 0) return clock(ts);
    if (days === 1) return 'Yesterday';
    if (days < 7) return new Date(ts * 1000).toLocaleDateString([], { weekday: 'short' });
    return new Date(ts * 1000).toLocaleDateString([], { month: 'short', day: 'numeric' });
  }

  function dayLabel(ts) {
    var days = Math.round((startOfDay(Date.now() / 1000) - startOfDay(ts)) / 86400000);
    if (days <= 0) return 'Today';
    if (days === 1) return 'Yesterday';
    return new Date(ts * 1000).toLocaleDateString([], { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' });
  }

  function formatSize(bytes) {
    if (bytes >= 1048576) return (bytes / 1048576).toFixed(1) + ' MB';
    if (bytes >= 1024) return Math.round(bytes / 1024) + ' KB';
    return bytes + ' B';
  }

  function renderThreads() {
    var q = el.msgFilter.value.trim().toLowerCase();
    el.msgList.textContent = '';
    var shown = state.threads.filter(function (t) { return !q || t.user.name.toLowerCase().indexOf(q) !== -1; });
    if (!shown.length) {
      var none = document.createElement('div');
      none.className = 'msg-none';
      none.textContent = state.threads.length ? 'No conversations match your search.' : 'No conversations yet. Start one with New message.';
      el.msgList.appendChild(none);
      return;
    }
    shown.forEach(function (t) {
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'msg-item' + (state.active && state.active.id === t.user.id ? ' is-active' : '') + (t.unread ? ' is-unread' : '');
      btn.appendChild(avatar(t.user));
      var text = document.createElement('span');
      text.className = 'msg-item-text';
      var top = document.createElement('span');
      top.className = 'msg-item-top';
      var name = document.createElement('span');
      name.className = 'msg-item-name';
      name.textContent = t.user.name;
      var time = document.createElement('span');
      time.className = 'msg-item-time';
      time.textContent = listTime(t.last.ts);
      top.appendChild(name);
      top.appendChild(time);
      var role = document.createElement('span');
      role.className = 'msg-item-role';
      role.textContent = t.user.role;
      var bottom = document.createElement('span');
      bottom.className = 'msg-item-bottom';
      var prev = document.createElement('span');
      prev.className = 'msg-item-preview';
      prev.textContent = (t.last.mine ? 'You: ' : '') + t.last.preview;
      bottom.appendChild(prev);
      if (t.unread) {
        var c = document.createElement('span');
        c.className = 'msg-count';
        c.textContent = t.unread > 99 ? '99+' : String(t.unread);
        bottom.appendChild(c);
      }
      text.appendChild(top);
      text.appendChild(role);
      text.appendChild(bottom);
      btn.appendChild(text);
      btn.addEventListener('click', function () { openThread(t.user.id); });
      el.msgList.appendChild(btn);
    });
  }

  function loadThreads() {
    return request('threads', {}, true).then(function (d) {
      state.threads = d.threads;
      setBadges(d.unread_total);
      renderThreads();
    }).catch(function () {});
  }

  function bubble(m) {
    var b = document.createElement('div');
    b.className = 'msg-bubble ' + (m.mine ? 'is-me' : 'is-them');
    b.dataset.id = m.id;
    if (m.attachment) {
      if (m.attachment.image) {
        var link = document.createElement('a');
        link.href = m.attachment.url;
        link.target = '_blank';
        link.rel = 'noopener';
        var img = document.createElement('img');
        img.className = 'msg-img';
        img.src = m.attachment.url;
        img.alt = m.attachment.name;
        img.loading = 'lazy';
        img.addEventListener('load', function () { if (stick) scrollBottom(); });
        link.appendChild(img);
        b.appendChild(link);
      } else {
        var doc = document.createElement('a');
        doc.className = 'msg-doc';
        doc.href = m.attachment.url;
        doc.target = '_blank';
        doc.rel = 'noopener';
        var ic = document.createElement('i');
        ic.className = 'bi bi-file-earmark-text';
        var info = document.createElement('span');
        var dn = document.createElement('span');
        dn.className = 'msg-doc-name';
        dn.textContent = m.attachment.name;
        var ds = document.createElement('span');
        ds.className = 'msg-doc-size';
        ds.textContent = formatSize(m.attachment.size);
        info.appendChild(dn);
        info.appendChild(ds);
        doc.appendChild(ic);
        doc.appendChild(info);
        b.appendChild(doc);
      }
    }
    if (m.body) {
      var t = document.createElement('div');
      t.className = 'msg-text';
      t.textContent = m.body;
      b.appendChild(t);
    }
    var meta = document.createElement('div');
    meta.className = 'msg-meta';
    var time = document.createElement('span');
    time.textContent = clock(m.ts);
    meta.appendChild(time);
    if (m.mine && m.id === lastMineId) {
      var st = document.createElement('span');
      st.textContent = m.id <= state.seenId ? 'Seen' : 'Sent';
      meta.appendChild(st);
    }
    b.appendChild(meta);
    return b;
  }

  var stick = true;

  function nearBottom() {
    var s = el.msgScroll;
    return s.scrollHeight - s.scrollTop - s.clientHeight < 120;
  }

  function scrollBottom() {
    el.msgScroll.scrollTop = el.msgScroll.scrollHeight;
  }

  var lastMineId = 0;

  function renderMessages() {
    el.msgStream.textContent = '';
    lastMineId = 0;
    state.messages.forEach(function (m) { if (m.mine) lastMineId = m.id; });
    var lastDay = null;
    state.messages.forEach(function (m) {
      var day = startOfDay(m.ts);
      if (day !== lastDay) {
        var d = document.createElement('div');
        d.className = 'msg-day';
        d.textContent = dayLabel(m.ts);
        el.msgStream.appendChild(d);
        lastDay = day;
      }
      el.msgStream.appendChild(bubble(m));
    });
    el.msgEarlier.hidden = !state.hasMore;
  }

  function showThreadPane(on) {
    el.msgThread.hidden = !on;
    el.msgEmpty.hidden = on;
    app.classList.toggle('is-thread', on);
  }

  function setComposer() {
    el.msgForm.classList.toggle('is-closed', !state.canSend);
    el.msgClosed.hidden = state.canSend;
    el.msgSend.disabled = !state.canSend || state.sending;
  }

  function setError(text) {
    el.msgError.hidden = !text;
    el.msgError.textContent = text || '';
  }

  function openThread(id, keepNew) {
    var token = ++state.loadingThread;
    if (!keepNew) el.msgNew.hidden = true;
    return request('thread', { with: id }).then(function (d) {
      if (token !== state.loadingThread) return;
      state.active = d.user;
      state.messages = d.messages;
      state.hasMore = d.has_more;
      state.seenId = d.seen_id;
      state.canSend = d.can_send;
      state.file = null;
      el.msgFile.hidden = true;
      el.msgBody.value = '';
      setError('');
      fillAvatar(el.msgHeadAv, d.user);
      el.msgHeadName.textContent = d.user.name;
      el.msgHeadRole.textContent = d.user.role;
      stick = true;
      showThreadPane(true);
      autosize();
      el.msgJump.hidden = true;
      renderMessages();
      scrollBottom();
      setComposer();
      setBadges(d.unread_total);
      var t = state.threads.filter(function (x) { return x.user.id === d.user.id; })[0];
      if (t) t.unread = 0;
      renderThreads();
      if (window.history && history.replaceState) history.replaceState(null, '', cfg.base + '?with=' + d.user.id);
      if (!window.matchMedia('(max-width: 991.98px)').matches) el.msgBody.focus();
      startThreadPoll();
    }).catch(function () {
      if (token !== state.loadingThread) return;
      closeThread();
    });
  }

  function closeThread() {
    state.active = null;
    state.messages = [];
    stopThreadPoll();
    showThreadPane(false);
    if (window.history && history.replaceState) history.replaceState(null, '', cfg.base);
    renderThreads();
  }

  function mergeMessages(list) {
    var known = {};
    state.messages.forEach(function (m) { known[m.id] = true; });
    var fresh = list.filter(function (m) { return !known[m.id]; });
    if (fresh.length) state.messages = state.messages.concat(fresh).sort(function (a, b) { return a.id - b.id; });
    return fresh;
  }

  function lastId() {
    return state.messages.length ? state.messages[state.messages.length - 1].id : 0;
  }

  function pollThread() {
    if (!state.active || document.hidden) return;
    var id = state.active.id;
    request('thread', { with: id, after: lastId() }, true).then(function (d) {
      if (!state.active || state.active.id !== id) return;
      var wasNear = nearBottom();
      var fresh = mergeMessages(d.messages);
      var seenChanged = d.seen_id !== state.seenId;
      state.seenId = d.seen_id;
      state.canSend = d.can_send;
      setComposer();
      setBadges(d.unread_total);
      if (fresh.length || seenChanged) {
        stick = wasNear;
        renderMessages();
        if (wasNear) scrollBottom();
        else if (fresh.some(function (m) { return !m.mine; })) el.msgJump.hidden = false;
      }
      if (fresh.length) loadThreads();
    }).catch(function () {});
  }

  function startThreadPoll() {
    stopThreadPoll();
    threadTimer = setInterval(pollThread, 4000);
  }

  function stopThreadPoll() {
    if (threadTimer) { clearInterval(threadTimer); threadTimer = null; }
  }

  function loadEarlier() {
    if (!state.active || !state.messages.length) return;
    var id = state.active.id;
    var s = el.msgScroll;
    var before = s.scrollHeight - s.scrollTop;
    el.msgEarlier.disabled = true;
    request('thread', { with: id, before: state.messages[0].id }).then(function (d) {
      if (!state.active || state.active.id !== id) return;
      mergeMessages(d.messages);
      state.hasMore = d.has_more;
      stick = false;
      renderMessages();
      s.scrollTop = s.scrollHeight - before;
    }).catch(function (err) { setError(err.message); }).then(function () { el.msgEarlier.disabled = false; });
  }

  function autosize() {
    el.msgBody.style.height = 'auto';
    el.msgBody.style.height = Math.min(el.msgBody.scrollHeight, 140) + 'px';
  }

  function pickFile(file) {
    setError('');
    if (!file) { state.file = null; el.msgFile.hidden = true; return; }
    var ext = (file.name.split('.').pop() || '').toLowerCase();
    if (allowedExt.indexOf(ext) === -1) { setError('Allowed files: images, PDF, Word, Excel, PowerPoint and text.'); el.msgFileInput.value = ''; return; }
    if (file.size > cfg.maxFile) { setError('The file is too large. The maximum is 5 MB.'); el.msgFileInput.value = ''; return; }
    state.file = file;
    el.msgFileName.textContent = file.name + ' (' + formatSize(file.size) + ')';
    el.msgFile.hidden = false;
  }

  function submit(e) {
    e.preventDefault();
    if (!state.active || state.sending || !state.canSend) return;
    var body = el.msgBody.value.trim();
    if (!body && !state.file) return;
    var fd = new FormData();
    fd.append('action', 'send');
    fd.append('_token', cfg.token);
    fd.append('to', state.active.id);
    fd.append('body', body);
    if (state.file) fd.append('file', state.file);
    state.sending = true;
    setComposer();
    setError('');
    var id = state.active.id;
    fetch(cfg.api, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' } })
      .then(parse)
      .then(function (d) {
        if (state.active && state.active.id === id) {
          mergeMessages([d.message]);
          el.msgBody.value = '';
          autosize();
          state.file = null;
          el.msgFileInput.value = '';
          el.msgFile.hidden = true;
          stick = true;
          renderMessages();
          scrollBottom();
        }
        setBadges(d.unread_total);
        loadThreads();
      })
      .catch(function (err) { setError(err.message); })
      .then(function () { state.sending = false; setComposer(); el.msgBody.focus(); });
  }

  var contactTimer = null;

  function loadContacts() {
    request('contacts', { q: el.msgContactQ.value.trim() }).then(function (d) {
      el.msgContacts.textContent = '';
      if (!d.contacts.length) {
        var none = document.createElement('div');
        none.className = 'msg-none';
        none.textContent = 'No one found.';
        el.msgContacts.appendChild(none);
        return;
      }
      d.contacts.forEach(function (u) {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'msg-item';
        btn.appendChild(avatar(u));
        var text = document.createElement('span');
        text.className = 'msg-item-text';
        var name = document.createElement('span');
        name.className = 'msg-item-name';
        name.textContent = u.name;
        var role = document.createElement('span');
        role.className = 'msg-item-role';
        role.textContent = u.role;
        text.appendChild(name);
        text.appendChild(role);
        btn.appendChild(text);
        btn.addEventListener('click', function () { openThread(u.id); });
        el.msgContacts.appendChild(btn);
      });
    }).catch(function () {});
  }

  function openNew() {
    el.msgNew.hidden = false;
    el.msgContactQ.value = '';
    loadContacts();
    if (!window.matchMedia('(max-width: 991.98px)').matches) el.msgContactQ.focus();
    if (window.matchMedia('(max-width: 991.98px)').matches) app.classList.remove('is-thread');
  }

  el.msgNewBtn.addEventListener('click', openNew);
  el.msgEmptyNew.addEventListener('click', openNew);
  el.msgNewBack.addEventListener('click', function () {
    el.msgNew.hidden = true;
    if (state.active && window.matchMedia('(max-width: 991.98px)').matches) app.classList.add('is-thread');
  });
  el.msgContactQ.addEventListener('input', function () {
    clearTimeout(contactTimer);
    contactTimer = setTimeout(loadContacts, 250);
  });
  el.msgFilter.addEventListener('input', renderThreads);
  el.msgBack.addEventListener('click', closeThread);
  el.msgEarlier.addEventListener('click', loadEarlier);
  el.msgJump.addEventListener('click', function () { scrollBottom(); el.msgJump.hidden = true; });
  el.msgScroll.addEventListener('scroll', function () { if (nearBottom()) el.msgJump.hidden = true; });
  el.msgAttach.addEventListener('click', function () { el.msgFileInput.click(); });
  el.msgFileInput.addEventListener('change', function () { pickFile(el.msgFileInput.files[0]); });
  el.msgFileClear.addEventListener('click', function () { el.msgFileInput.value = ''; pickFile(null); });
  el.msgBody.addEventListener('input', autosize);
  el.msgBody.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); el.msgForm.requestSubmit(); }
  });
  el.msgForm.addEventListener('submit', submit);

  document.addEventListener('visibilitychange', function () {
    if (!document.hidden) { loadThreads(); pollThread(); }
  });

  loadThreads().then(function () {
    if (cfg.initialWith) openThread(cfg.initialWith);
  });
  setInterval(function () { if (!document.hidden) loadThreads(); }, 8000);
})();
</script>
<?php require_once __DIR__ . '/../../src/footer.php'; ?>
