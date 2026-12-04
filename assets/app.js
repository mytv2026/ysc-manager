/* 影视仓管理台 前端逻辑 */
'use strict';

const BASE = (window.__BASE__ || '').replace(/\/$/, '');
const $ = (sel, root = document) => root.querySelector(sel);
const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));
const esc = (value) => String(value == null ? '' : value)
  .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
  .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
const fmtTime = (ts) => {
  if (!ts) return '—';
  const d = new Date(Number(ts) * 1000);
  const p = (n) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}`;
};
const fmtDate = (ts) => (ts ? fmtTime(ts).slice(0, 10) : '—');
const todayStamp = () => { const d = new Date(); return Math.floor(d.getTime() / 1000); };

const state = {
  line: '1',
  lines: [],
  emby: [],
  common: { sites: [], parse_servers: [] },
  resources: [],
  apis: [],
  live: [],
  jars: { jars: [], active: {} },
  py: [],
  mainline: { sites: [], groups: [], custom_order: false },
  cards: [],
  cardCalls: {},
  currentView: 'line-select',
  sel: { mainline: new Set(), emby: new Set(), common: new Set(), resource: new Set(), api: new Set(), live: new Set(), jars: new Set(), cards: new Set() },
  embyDirty: false,
  orderDirty: false,
  dragKey: null,
  copy: { kind: '', ids: [] },
  liveChannelState: { id: '', channels: [], order: [] },
  cardEditing: null,
  lineGroups: {},
  lineLive: {},
};

/* ------------------------------------------------------------ 基础 */

let toastTimer = null;
function toast(message, kind = '') {
  const node = $('#toast');
  node.textContent = message;
  node.className = 'toast' + (kind === 'error' ? ' error' : '');
  node.hidden = false;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { node.hidden = true; }, 3200);
}

class ApiError extends Error {
  constructor(message, payload, status) { super(message); this.payload = payload; this.status = status; }
}

async function api(file, action, data = {}, options = {}) {
  let body;
  const headers = { 'X-Main-Line': state.line };
  if (options.form) {
    body = data;
  } else {
    headers['Content-Type'] = 'application/json';
    body = JSON.stringify(Object.assign({ action }, data));
  }
  const response = await fetch(BASE + '/' + file, { method: 'POST', headers, body, credentials: 'same-origin' });
  const text = await response.text();
  let payload = {};
  try { payload = text ? JSON.parse(text) : {}; } catch (e) { payload = { error: text.slice(0, 200) }; }
  if (!response.ok) {
    if (response.status === 401) { bootAuth(); }
    throw new ApiError(payload.error || '请求失败', payload, response.status);
  }
  return payload;
}

async function apiLine(file, action, data = {}, lineId = '1') {
  const headers = { 'Content-Type': 'application/json', 'X-Main-Line': String(lineId) };
  const response = await fetch(BASE + '/' + file, { method: 'POST', headers, credentials: 'same-origin', body: JSON.stringify(Object.assign({ action }, data)) });
  const text = await response.text();
  let payload = {};
  try { payload = text ? JSON.parse(text) : {}; } catch (e) { payload = { error: text.slice(0, 200) }; }
  if (!response.ok) throw new ApiError(payload.error || '请求失败', payload, response.status);
  return payload;
}

async function ensureLineMeta() {
  for (const line of state.lines) {
    const id = String(line.id);
    try {
      if (!state.lineGroups[id]) {
        const groups = await apiLine('main-line-admin-api.php', 'groups', {}, id);
        state.lineGroups[id] = groups.groups || [];
      }
      if (!state.lineLive[id]) {
        const lives = await apiLine('live-admin-api.php', 'list', {}, id);
        state.lineLive[id] = lives.sources || [];
      }
    } catch (e) { state.lineGroups[id] = state.lineGroups[id] || []; state.lineLive[id] = state.lineLive[id] || []; }
  }
}

function openDialog(id) {
  const node = $('#' + id);
  if (!node) return;
  if (node.tagName === 'DIALOG') {
    if (node.open) return;
    if (typeof node.showModal === 'function') node.showModal();
    else node.setAttribute('open', '');
  }
}
function closeDialog(id) {
  const node = $('#' + id);
  if (!node) return;
  if (node.tagName === 'DIALOG') node.close ? node.close() : node.removeAttribute('open');
}
document.addEventListener('click', (event) => {
  const closer = event.target.closest('[data-close]');
  if (closer) closeDialog(closer.dataset.close);
});

function copyText(text) {
  if (!text) return;
  if (navigator.clipboard && window.isSecureContext) {
    navigator.clipboard.writeText(text).then(() => toast('已复制'), () => fallbackCopy(text));
  } else {
    fallbackCopy(text);
  }
}
function fallbackCopy(text) {
  const area = document.createElement('textarea');
  area.value = text;
  area.style.position = 'fixed';
  area.style.opacity = '0';
  document.body.appendChild(area);
  area.select();
  try { document.execCommand('copy'); toast('已复制'); } catch (e) { toast('复制失败，请手动复制', 'error'); }
  document.body.removeChild(area);
}
function errorToast(error) {
  const message = error instanceof ApiError ? (error.payload && (error.payload.hint || error.payload.error)) : (error.message || '操作失败');
  toast(message || '操作失败', 'error');
}

/* ------------------------------------------------------------ 登录 */

function showAuth() {
  $('#appShell').hidden = true;
  $('#authScreen').hidden = false;
  showAuthCard('loginForm');
}
function showAuthCard(id) {
  ['setupForm', 'loginForm', 'registerForm', 'activateForm'].forEach((name) => { $('#' + name).hidden = name !== id; });
  $('#authScreen').hidden = false;
  $('#appShell').hidden = true;
  const first = $('#' + id + ' input');
  if (first) setTimeout(() => first.focus(), 60);
}

async function bootAuth() {
  try {
    const status = await api('admin-auth.php', 'status');
    if (status.needs_setup) { showAuthCard('setupForm'); return; }
    if (status.authorized) { enterApp(status); return; }
    if (status.activation_required) {
      $('#activateTitle').textContent = status.admin && status.admin.expired ? '续期激活' : '激活账号';
      $('#activateText').textContent = status.admin && status.admin.expired ? '账号已到期，输入新的激活码继续使用' : '输入激活码后即可使用后台';
      showAuthCard('activateForm');
      return;
    }
    showAuthCard('loginForm');
  } catch (error) {
    showAuthCard('loginForm');
    $('loginStatus').textContent = '无法连接后台，请检查 PHP 服务是否运行';
  }
}

$('#setupForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  const status = $('#setupStatus');
  status.textContent = '创建中…';
  try {
    const result = await api('admin-auth.php', 'setup', {
      username: $('#setupUser').value.trim(),
      password: $('#setupPass').value,
      name: $('#setupName').value.trim() || '站长',
    });
    enterApp(result);
  } catch (error) {
    status.textContent = error.payload && error.payload.error === 'invalid_field' ? '用户名或密码格式不正确' : '创建失败，请稍后重试';
  }
});

$('#loginForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  const status = $('#loginStatus');
  status.textContent = '';
  try {
    const result = await api('admin-auth.php', 'login', {
      username: $('#loginUser').value.trim(),
      password: $('#loginPass').value,
    });
    if (result.activation_required) {
      $('#activateTitle').textContent = result.admin && result.admin.expired ? '续期激活' : '激活账号';
      showAuthCard('activateForm');
      return;
    }
    enterApp(result);
  } catch (error) {
    if (error.payload && error.payload.error === 'login_locked') {
      status.textContent = '该 IP 已锁定，请 24 小时后再试';
    } else if (error.payload && error.payload.attempts_left != null) {
      status.textContent = `用户名或密码错误，还可尝试 ${error.payload.attempts_left} 次`;
    } else {
      status.textContent = '用户名或密码错误';
    }
  }
});

$('#toRegister').addEventListener('click', (event) => { event.preventDefault(); showAuthCard('registerForm'); });
$('#toLogin').addEventListener('click', (event) => { event.preventDefault(); showAuthCard('loginForm'); });
$('#activateLogout').addEventListener('click', async (event) => {
  event.preventDefault();
  await api('admin-auth.php', 'logout');
  showAuthCard('loginForm');
});

$('#registerForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  const status = $('#regStatus');
  if ($('#regPass').value !== $('#regPass2').value) { status.textContent = '两次密码不一致'; return; }
  status.textContent = '';
  try {
    const result = await api('admin-auth.php', 'register', {
      name: $('#regName').value.trim(),
      username: $('#regUser').value.trim(),
      password: $('#regPass').value,
    });
    $('#activateTitle').textContent = '激活账号';
    showAuthCard('activateForm');
    if (result.admin) $('#activateText').textContent = `账号 ${result.admin.name || result.admin.username} 注册成功，请输入激活码`;
  } catch (error) {
    const errorCode = error.payload && error.payload.error;
    status.textContent = errorCode === 'username_exists' ? '用户名已被占用' :
      errorCode === 'invalid_field' ? '用户名或密码格式不正确' : '注册失败';
  }
});

$('#activateForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  const status = $('#activateStatus');
  status.textContent = '';
  try {
    const result = await api('admin-auth.php', 'activate', { code: $('#activateCode').value.trim(), years: 1 });
    enterApp(result);
  } catch (error) {
    const code = error.payload && error.payload.error;
    status.textContent = code === 'activation_code_invalid' ? '激活码无效或已被使用' :
      code === 'activate_limited' ? '错误次数过多，请稍后再试' : '激活失败';
  }
});

function enterApp(status) {
  $('#authScreen').hidden = true;
  $('#appShell').hidden = false;
  const admin = status.admin || {};
  $('#appStatus').textContent = `${admin.name || admin.username || '管理员'} · 已登录`;
  $('#identityBadge').hidden = false;
  $('#identityBadge').textContent = '管理员';
  $('#identityBadge').className = 'badge active';
  const saved = localStorage.getItem('ysc_line');
  state.line = saved || '1';
  showView('line-select');
}

/* ------------------------------------------------------------ 导航 */

function showView(name) {
  state.currentView = name;
  $$('.view').forEach((view) => { view.hidden = view.id !== 'view-' + name; });
  $$('.nav-link').forEach((link) => link.classList.toggle('on', link.dataset.view === name));
  const lineViews = ['main-line', 'common-sites', 'resource-sites', 'api-sites', 'lines', 'live-sources', 'jars', 'py', 'wallpaper'];
  $('#lineBanner').hidden = !lineViews.includes(name);
  updateLineBanner();
  loadView(name);
}

$$('.nav-link').forEach((link) => {
  link.addEventListener('click', () => {
    $$('.nav-group').forEach((group) => group.classList.toggle('on', group.dataset.group === link.dataset.group));
    showView(link.dataset.view);
  });
});
$$('.nav-group').forEach((group) => {
  group.addEventListener('click', () => {
    $$('.nav-group').forEach((item) => item.classList.toggle('on', item === group));
    const first = $(`.nav-link[data-group="${group.dataset.group}"]`);
    if (first) showView(first.dataset.view);
  });
});

function updateLineBanner() {
  const line = state.lines.find((item) => String(item.id) === String(state.line));
  $('#lineBannerName').textContent = line ? line.name : '线路' + state.line;
}

async function loadView(name) {
  try {
    if (name === 'line-select') await loadLines();
    else if (name === 'main-line') { await loadLines(); await loadMainLine(); }
    else if (name === 'lines') await loadEmby();
    else if (name === 'common-sites') await loadCommon();
    else if (name === 'resource-sites') await loadResources();
    else if (name === 'api-sites') await loadApis();
    else if (name === 'live-sources') await loadLive();
    else if (name === 'jars') await loadJars();
    else if (name === 'py') await loadPy();
    else if (name === 'wallpaper') await loadAppearance();
    else if (name === 'cards') await loadCards();
  } catch (error) { errorToast(error); }
}

function setLine(lineId) {
  state.line = String(lineId);
  localStorage.setItem('ysc_line', state.line);
  updateLineBanner();
  const line = state.lines.find((item) => String(item.id) === state.line);
  if (line) toast('已切换到 ' + line.name);
}

/* ------------------------------------------------------------ 线路 */

async function loadLines() {
  const result = await api('main-line-admin-api.php', 'lines');
  state.lines = result.lines || [];
  $('#navMainLine').textContent = state.lines.length;
  if (!state.lines.some((item) => String(item.id) === state.line)) {
    state.line = String(state.lines[0] ? state.lines[0].id : 1);
  }
  updateLineBanner();
  renderLineGrid();
  fillLineSelects();
}

function renderLineGrid() {
  const box = $('#lineGrid');
  if (!state.lines.length) { box.innerHTML = '<div class="empty-state">还没有线路，先创建一个</div>'; return; }
  box.innerHTML = state.lines.map((line) => `
    <div class="line-card ${String(line.id) === state.line ? 'current' : ''} ${line.enabled ? '' : 'off'}">
      <h3>${esc(line.name)} ${String(line.id) === state.line ? '<span class="badge count">当前</span>' : ''} ${line.enabled ? '' : '<span class="badge inactive">停用</span>'}</h3>
      <div class="meta">
        卡号 ${line.cards} 张 · 站源 ${line.counts.common + line.counts.api + line.counts.emby + line.counts.resource} 个<br>
        普通接口 ${line.counts.common} · 线路导入 ${line.counts.api} · EMBY ${line.counts.emby} · 资源站 ${line.counts.resource} · 直播 ${line.counts.live}
        ${line.disabled_sites ? ' · 停用 ' + line.disabled_sites : ''}
      </div>
      <div class="actions">
        <button class="btn sm primary" data-enter="${line.id}">进入管理</button>
        <button class="btn sm" data-toggle="${line.id}">${line.enabled ? '停用' : '启用'}</button>
        ${line.id > 1 ? `<button class="btn sm danger" data-del="${line.id}">删除</button>` : ''}
      </div>
    </div>`).join('');
  $$('[data-enter]', box).forEach((button) => button.addEventListener('click', () => {
    setLine(button.dataset.enter); showView('main-line');
  }));
  $$('[data-toggle]', box).forEach((button) => button.addEventListener('click', async () => {
    const line = state.lines.find((item) => String(item.id) === button.dataset.toggle);
    try {
      await api('main-line-admin-api.php', 'update_line', { line: Number(button.dataset.toggle), enabled: !line.enabled });
      await loadLines(); toast('已更新线路状态');
    } catch (error) { errorToast(error); }
  }));
  $$('[data-del]', box).forEach((button) => button.addEventListener('click', async () => {
    if (!confirm('删除这条线路？该线路下的站源、直播、JAR 配置都会删除，已分配给它的卡号会回到默认线路。')) return;
    try {
      await api('main-line-admin-api.php', 'delete_line', { line: Number(button.dataset.del) });
      await loadLines(); toast('线路已删除');
    } catch (error) { errorToast(error); }
  }));
}

$('#addLineForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  const name = $('#addLineName').value.trim();
  if (!name) return;
  try {
    await api('main-line-admin-api.php', 'add_line', { name });
    $('#addLineName').value = '';
    await loadLines(); toast('已创建线路');
  } catch (error) { errorToast(error); }
});

$('#switchLineBtn').addEventListener('click', () => showView('line-select'));

function fillLineSelects() {
  const targets = ['#jsonLine', '#copyTarget'];
  targets.forEach((sel) => {
    const node = $(sel);
    if (!node) return;
    node.innerHTML = state.lines.map((line) => `<option value="${line.id}">${esc(line.name)}${line.enabled ? '' : '（停用）'}</option>`).join('');
    node.value = state.line;
  });
}

/* ------------------------------------------------------------ 站源列表 */

async function loadMainLine() {
  const result = await api('main-line-admin-api.php', 'preview', { line: Number(state.line) });
  state.mainline = { sites: result.sites || [], groups: result.groups || [], custom_order: !!result.custom_order, saved_at: result.saved_at };
  state.orderDirty = false;
  renderMainLineFilterGroups();
  renderMainLine();
}

function renderMainLineFilterGroups() {
  const box = $('#filterGroup');
  const current = box.value;
  const groups = state.mainline.groups || [];
  box.innerHTML = '<option value="">全部分组</option><option value="__none__">未分组</option>' + groups.map((group) => `<option value="${esc(group)}">${esc(group)}</option>`).join('');
  box.value = groups.includes(current) ? current : '';
}

function filteredSites() {
  const section = $('#filterSection').value;
  const group = $('#filterGroup').value;
  const status = $('#filterStatus').value;
  return state.mainline.sites.filter((site) => {
    if (section && site.section !== section) return false;
    if (group === '__none__' && site.group) return false;
    if (group && group !== '__none__' && site.group !== group) return false;
    if (status === 'on' && !site.enabled) return false;
    if (status === 'off' && site.enabled) return false;
    return true;
  });
}

const SECTION_LABEL = { common: '普通接口', apis: '线路导入', lines: 'EMBY', resources: '资源站' };

function renderMainLine() {
  const body = $('#mainLineBody');
  const sites = filteredSites();
  $('#mainLineCount').textContent = `共 ${state.mainline.sites.length} 个站源`;
  $('#mainLineOrderState').textContent = state.orderDirty ? '排序未保存' : (state.mainline.custom_order ? '自定义顺序' : '默认顺序');
  $('#mainLineOrderState').className = 'badge ' + (state.orderDirty ? 'expired' : '');
  $('#saveMainOrderBtn').disabled = !state.orderDirty;
  if (!sites.length) {
    body.innerHTML = '<tr><td colspan="10"><div class="empty-state">当前筛选下没有站源</div></td></tr>';
  } else {
    body.innerHTML = sites.map((site, index) => `
      <tr draggable="true" data-key="${esc(site.key)}">
        <td><input type="checkbox" data-check="${esc(site.key)}" ${state.sel.mainline && state.sel.mainline.has(site.key) ? 'checked' : ''}></td>
        <td>${index + 1}</td>
        <td><input type="checkbox" data-enable="${esc(site.key)}" ${site.enabled ? 'checked' : ''}></td>
        <td class="primary-cell">${esc(site.name)}</td>
        <td class="secondary">${esc(site.key)}</td>
        <td><select data-group-key="${esc(site.key)}">${['', ...state.mainline.groups].map((g) => `<option value="${esc(g)}" ${site.group === g ? 'selected' : ''}>${g ? esc(g) : '未分组'}</option>`).join('')}</select></td>
        <td>${SECTION_LABEL[site.section] || site.section}</td>
        <td>${site.type}</td>
        <td class="secondary" title="${esc(site.api)}">${esc(site.api).slice(0, 46)}</td>
        <td class="actions-cell">
          <button class="icon-btn" data-up="${esc(site.key)}" title="上移">↑</button>
          <button class="icon-btn" data-down="${esc(site.key)}" title="下移">↓</button>
          ${site.section === 'apis' ? `<button class="icon-btn" data-rename="${esc(site.key)}" title="改名">✎</button><button class="icon-btn" data-setjar="${esc(site.key)}" title="指定 JAR">J</button>` : ''}
        </td>
      </tr>`).join('');
  }
  bindMainLineEvents();
}

function bindMainLineEvents() {
  $$('[data-enable]', $('#mainLineBody')).forEach((input) => input.addEventListener('change', async () => {
    try {
      await api('main-line-admin-api.php', 'set_enabled', { keys: [input.dataset.enable], enabled: input.checked });
      await loadMainLine(); toast('站源状态已更新');
    } catch (error) { errorToast(error); }
  }));
  $$('[data-group-key]', $('#mainLineBody')).forEach((select) => select.addEventListener('change', async () => {
    try {
      await api('main-line-admin-api.php', 'set_group', { keys: [select.dataset.groupKey], group: select.value });
      await loadMainLine(); toast('分组已更新');
    } catch (error) { errorToast(error); }
  }));
  $$('[data-up]', $('#mainLineBody')).forEach((button) => button.addEventListener('click', () => moveSite(button.dataset.up, -1)));
  $$('[data-down]', $('#mainLineBody')).forEach((button) => button.addEventListener('click', () => moveSite(button.dataset.down, 1)));
  $$('[data-setjar]', $('#mainLineBody')).forEach((button) => button.addEventListener('click', () => openJarPick(button.dataset.setjar)));
  $$('[data-rename]', $('#mainLineBody')).forEach((button) => button.addEventListener('click', async () => {
    const site = state.mainline.sites.find((item) => item.key === button.dataset.rename);
    const name = prompt('修改站源名称', site ? (site.original_name || site.name) : '');
    if (!name) return;
    try { await api('main-line-admin-api.php', 'rename', { key: button.dataset.rename, name }); await loadMainLine(); toast('名称已更新'); } catch (error) { errorToast(error); }
  }));
  $$('[data-check]', $('#mainLineBody')).forEach((input) => input.addEventListener('change', () => {
    if (input.checked) state.sel.mainline.add(input.dataset.check); else state.sel.mainline.delete(input.dataset.check);
    updateSelBadges(); updateSaveBtn();
  }));
  // 拖动排序
  $$('#mainLineBody tr[draggable]').forEach((row) => {
    row.addEventListener('dragstart', () => { state.dragKey = row.dataset.key; row.style.opacity = '.45'; });
    row.addEventListener('dragend', () => { state.dragKey = null; row.style.opacity = ''; });
    row.addEventListener('dragover', (event) => event.preventDefault());
    row.addEventListener('drop', (event) => {
      event.preventDefault();
      const target = row.dataset.key;
      if (!state.dragKey || state.dragKey === target) return;
      reorderSites(state.dragKey, target);
    });
  });
}

async function openJarPick(key) {
  state.jarPickKey = key;
  try {
    const result = await api('jar-admin-api.php', 'list');
    const jars = result.jars || [];
    $('#jarPickSelect').innerHTML = '<option value="">跟随线路 JAR</option>' + jars.map((jar) => `<option value="${esc(jar.id)}">${esc(jar.name)}</option>`).join('');
    const site = state.mainline.sites.find((item) => item.key === key);
    $('#jarPickSelect').value = site && site.jar_id ? site.jar_id : '';
    openDialog('jarPickDialog');
  } catch (error) { errorToast(error); }
}
$('#confirmJarPick').addEventListener('click', async () => {
  try {
    await api('main-line-admin-api.php', 'set_jar', { key: state.jarPickKey, jar_id: $('#jarPickSelect').value });
    closeDialog('jarPickDialog'); await loadMainLine(); toast('JAR 设置已更新');
  } catch (error) { errorToast(error); }
});

function moveSite(key, direction) {
  const sites = state.mainline.sites;
  const index = sites.findIndex((site) => site.key === key);
  const target = index + direction;
  if (index < 0 || target < 0 || target >= sites.length) return;
  const temp = sites[index];
  sites[index] = sites[target];
  sites[target] = temp;
  state.orderDirty = true;
  renderMainLine();
}

function reorderSites(fromKey, toKey) {
  const sites = state.mainline.sites;
  const from = sites.findIndex((site) => site.key === fromKey);
  const to = sites.findIndex((site) => site.key === toKey);
  if (from < 0 || to < 0) return;
  const [moved] = sites.splice(from, 1);
  sites.splice(to, 0, moved);
  state.orderDirty = true;
  renderMainLine();
}

$('#saveMainOrderBtn').addEventListener('click', async () => {
  try {
    await api('main-line-admin-api.php', 'save_order', { keys: state.mainline.sites.map((site) => site.key) });
    await loadMainLine(); toast('排序已保存');
  } catch (error) { errorToast(error); }
});

['#filterSection', '#filterGroup', '#filterStatus'].forEach((sel) => $(sel).addEventListener('change', renderMainLine));
$('#selectAllSites').addEventListener('change', (event) => {
  state.sel.mainline = state.sel.mainline || new Set();
  filteredSites().forEach((site) => { if (event.target.checked) state.sel.mainline.add(site.key); else state.sel.mainline.delete(site.key); });
  renderMainLine(); updateSelBadges();
});

function updateSelBadges() {
  const map = [
    ['mainline', '#selCount', '已选', '个'], ['emby', '#lineSelCount', '已选', '条'],
    ['common', '#commonSelCount', '已选', '个'], ['resource', '#resourceSelCount', '已选', '个'],
    ['api', '#apiSelCount', '已选', '个'], ['live', '#liveSelCount', '已选', '个'],
    ['jars', '#jarSelCount', '已选', '个'], ['cards', '#cardSelCount', '已选', '张'],
  ];
  map.forEach(([key, badge, label, unit]) => {
    const node = $(badge);
    if (!node) return;
    const count = state.sel[key] ? state.sel[key].size : 0;
    node.hidden = count === 0;
    node.textContent = `${label} ${count} ${unit}`;
  });
}
function updateSaveBtn() {
  $('#saveEmbyTableBtn').disabled = !state.embyDirty;
}

/* 订阅输出顺序 */
const SUB_ORDER_LABEL = { common: '普通接口（含线路导入）', lines: 'EMBY', resources: '资源站' };
let subOrder = ['common', 'lines', 'resources'];
$('#openSubOrderBtn').addEventListener('click', async () => {
  try {
    const result = await api('subscription-order-admin-api.php', 'list');
    subOrder = result.order || ['common', 'lines', 'resources'];
    renderSubOrder();
    openDialog('subOrderDialog');
  } catch (error) { errorToast(error); }
});
function renderSubOrder() {
  $('#subOrderList').innerHTML = subOrder.map((name, index) => `
    <div class="order-row">
      <span class="handle">≡</span>
      <strong style="flex:1">${SUB_ORDER_LABEL[name] || name}</strong>
      <button class="icon-btn" data-so-up="${index}" ${index === 0 ? 'disabled' : ''}>↑</button>
      <button class="icon-btn" data-so-down="${index}" ${index === subOrder.length - 1 ? 'disabled' : ''}>↓</button>
    </div>`).join('');
  $$('[data-so-up]').forEach((button) => button.addEventListener('click', () => moveSubOrder(Number(button.dataset.soUp), -1)));
  $$('[data-so-down]').forEach((button) => button.addEventListener('click', () => moveSubOrder(Number(button.dataset.soDown), 1)));
}
function moveSubOrder(index, direction) {
  const target = index + direction;
  if (target < 0 || target >= subOrder.length) return;
  [subOrder[index], subOrder[target]] = [subOrder[target], subOrder[index]];
  renderSubOrder();
}
$('#saveSubOrder').addEventListener('click', async () => {
  try {
    await api('subscription-order-admin-api.php', 'save', { order: subOrder });
    closeDialog('subOrderDialog'); toast('输出顺序已保存');
  } catch (error) { errorToast(error); }
});

/* 分组 / 线路管理弹窗 */
$('#openGroupsBtn').addEventListener('click', () => { renderGroupsDialog(); openDialog('groupsDialog'); });
function renderGroupsDialog() {
  const box = $('#groupList');
  const groups = state.mainline.groups || [];
  box.innerHTML = groups.length ? groups.map((group, index) => `
    <div class="order-row">
      <span class="handle">≡</span>
      <strong style="flex:1">${esc(group)}</strong>
      <button class="icon-btn" data-gup="${index}" ${index === 0 ? 'disabled' : ''}>↑</button>
      <button class="icon-btn" data-gdown="${index}" ${index === groups.length - 1 ? 'disabled' : ''}>↓</button>
      <button class="btn sm" data-grename="${esc(group)}">改名</button>
      <button class="icon-btn danger" data-gdel="${esc(group)}">🗑</button>
    </div>`).join('') : '<div class="empty-state">还没有自定义分组</div>';
  $$('[data-gup]', box).forEach((button) => button.addEventListener('click', () => moveGroup(Number(button.dataset.gup), -1)));
  $$('[data-gdown]', box).forEach((button) => button.addEventListener('click', () => moveGroup(Number(button.dataset.gdown), 1)));
  $$('[data-grename]', box).forEach((button) => button.addEventListener('click', async () => {
    const name = prompt('新的分组名称', button.dataset.grename);
    if (!name) return;
    try { await api('main-line-admin-api.php', 'rename_group', { from: button.dataset.grename, to: name.trim() }); await loadMainLine(); renderGroupsDialog(); toast('分组已改名'); } catch (error) { errorToast(error); }
  }));
  $$('[data-gdel]', box).forEach((button) => button.addEventListener('click', async () => {
    if (!confirm('删除分组「' + button.dataset.gdel + '」？该分组的站源会变为未分组。')) return;
    try { await api('main-line-admin-api.php', 'delete_group', { name: button.dataset.gdel }); await loadMainLine(); renderGroupsDialog(); toast('分组已删除'); } catch (error) { errorToast(error); }
  }));
}
async function moveGroup(index, direction) {
  const groups = (state.mainline.groups || []).slice();
  const target = index + direction;
  if (target < 0 || target >= groups.length) return;
  [groups[index], groups[target]] = [groups[target], groups[index]];
  try { await api('main-line-admin-api.php', 'reorder_groups', { names: groups }); await loadMainLine(); renderGroupsDialog(); } catch (error) { errorToast(error); }
}
$('#addGroupForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  const name = $('#newGroupName').value.trim();
  if (!name) return;
  try { await api('main-line-admin-api.php', 'add_group', { name }); $('#newGroupName').value = ''; await loadMainLine(); renderGroupsDialog(); toast('分组已创建'); } catch (error) { errorToast(error); }
});

$('#openLinesBtn').addEventListener('click', () => { renderLinesDialog(); openDialog('linesDialog'); });
function renderLinesDialog() {
  const box = $('#lineList');
  box.innerHTML = state.lines.map((line) => `
    <div class="order-row">
      <strong style="flex:1">${esc(line.name)} ${String(line.id) === state.line ? '<span class="badge count">当前</span>' : ''}</strong>
      <span class="hint">卡号 ${line.cards}</span>
      <button class="btn sm" data-lswitch="${line.id}">切换</button>
      <button class="btn sm" data-ltoggle="${line.id}">${line.enabled ? '停用' : '启用'}</button>
      ${line.id > 1 ? `<button class="btn sm danger" data-ldel="${line.id}">删除</button>` : ''}
    </div>`).join('');
  $$('[data-lswitch]', box).forEach((button) => button.addEventListener('click', () => { setLine(button.dataset.lswitch); renderLinesDialog(); showView('main-line'); }));
  $$('[data-ltoggle]', box).forEach((button) => button.addEventListener('click', async () => {
    const line = state.lines.find((item) => String(item.id) === button.dataset.ltoggle);
    try { await api('main-line-admin-api.php', 'update_line', { line: Number(line.id), enabled: !line.enabled }); await loadLines(); renderLinesDialog(); } catch (error) { errorToast(error); }
  }));
  $$('[data-ldel]', box).forEach((button) => button.addEventListener('click', async () => {
    if (!confirm('删除这条线路？')) return;
    try { await api('main-line-admin-api.php', 'delete_line', { line: Number(button.dataset.ldel) }); await loadLines(); renderLinesDialog(); toast('线路已删除'); } catch (error) { errorToast(error); }
  }));
}
$('#addLineDialogForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  const name = $('#newLineName').value.trim();
  if (!name) return;
  try { await api('main-line-admin-api.php', 'add_line', { name }); $('#newLineName').value = ''; await loadLines(); renderLinesDialog(); toast('线路已创建'); } catch (error) { errorToast(error); }
});

/* JSON 预览 */
$('#openLineJsonBtn').addEventListener('click', async () => {
  const card = prompt('输入卡号查看这条线路的 JSON', state.cards[0] ? state.cards[0].card_value : '');
  if (!card) return;
  try {
    const result = await api('main-line-admin-api.php', 'card_json', { card_value: card, line: Number(state.line) });
    openJsonResult(result.subscription_url, result.json);
  } catch (error) { errorToast(error); }
});
$('#jsonForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  try {
    const result = await api('main-line-admin-api.php', 'card_json', { card_value: $('#jsonCard').value.trim(), line: Number($('#jsonLine').value) });
    openJsonResult(result.subscription_url, result.json);
  } catch (error) { errorToast(error); }
});
function openJsonResult(url, json) {
  $('#jsonResult').hidden = false;
  $('#jsonUrl').value = url;
  $('#jsonText').value = json;
  $('#copyJsonText').disabled = false;
  openDialog('jsonDialog');
}
$('#copyJsonUrl').addEventListener('click', () => copyText($('#jsonUrl').value));
$('#copyJsonText').addEventListener('click', () => copyText($('#jsonText').value));

/* ------------------------------------------------------------ EMBY */

async function loadEmby() {
  const result = await api('admin-api.php', 'list');
  state.emby = result.lines || [];
  state.sel.emby.clear(); state.embyDirty = false; updateSaveBtn(); updateSelBadges();
  renderEmbyGroups();
  renderEmby();
}

function renderEmbyGroups() {
  const groups = Array.from(new Set(state.emby.map((line) => line.group).filter(Boolean))).sort();
  const node = $('#lineGroupFilter');
  const current = node.value;
  node.innerHTML = '<option value="">全部分组</option>' + groups.map((group) => `<option value="${esc(group)}">${esc(group)}</option>`).join('');
  node.value = groups.includes(current) ? current : '';
  const filter = node.value;
  const count = filter ? state.emby.filter((line) => line.group === filter).length : state.emby.length;
  $('#lineGroupSummary').textContent = (filter ? `分组 ${filter}：${count} 条` : `全部 ${state.emby.length} 条`);
}

function visibleEmby() {
  const filter = $('#lineGroupFilter').value;
  const mode = $('#lineSortMode').value;
  let rows = state.emby.slice();
  if (filter) rows = rows.filter((line) => line.group === filter);
  if (mode === 'date_desc') rows.sort((a, b) => (b.created_at || 0) - (a.created_at || 0));
  if (mode === 'date_asc') rows.sort((a, b) => (a.created_at || 0) - (b.created_at || 0));
  if (mode === 'name_asc') rows.sort((a, b) => a.name.localeCompare(b.name, 'zh'));
  if (mode === 'name_desc') rows.sort((a, b) => b.name.localeCompare(a.name, 'zh'));
  if (mode === 'address_asc') rows.sort((a, b) => a.address.localeCompare(b.address));
  if (mode === 'address_desc') rows.sort((a, b) => b.address.localeCompare(a.address));
  return rows;
}

function renderEmby() {
  const rows = visibleEmby();
  const body = $('#embyBody');
  if (!rows.length) {
    body.innerHTML = '<tr><td colspan="12"><div class="empty-state">还没有 Emby 线路，点右上角“新增线路”</div></td></tr>';
  } else {
    body.innerHTML = rows.map((line, index) => `
      <tr data-key="${esc(line.key)}">
        <td><input type="checkbox" data-emb-check="${esc(line.key)}" ${state.sel.emby.has(line.key) ? 'checked' : ''}></td>
        <td>${index + 1}</td>
        <td><input data-field="date" value="${esc(line.date)}" maxlength="5" style="width:76px"></td>
        <td><input data-field="group" value="${esc(line.group)}" maxlength="60" style="width:100px"></td>
        <td><input data-field="name" value="${esc(line.name)}" maxlength="80" style="min-width:140px"></td>
        <td><select data-field="route_mode"><option value="direct" ${line.route_mode === 'direct' ? 'selected' : ''}>直连</option><option value="proxy" ${line.route_mode === 'proxy' ? 'selected' : ''}>转发</option></select></td>
        <td><select data-field="protocol"><option value="HTTPS" ${line.protocol === 'HTTPS' ? 'selected' : ''}>HTTPS</option><option value="HTTP" ${line.protocol === 'HTTP' ? 'selected' : ''}>HTTP</option></select></td>
        <td><input data-field="address" value="${esc(line.address)}" style="min-width:150px"></td>
        <td><input data-field="port" value="${esc(line.port)}" maxlength="5" style="width:66px"></td>
        <td><input data-field="username" value="${esc(line.username)}" style="min-width:110px"></td>
        <td><input data-field="password" type="password" value="${esc(line.password)}" style="min-width:110px"></td>
        <td class="actions-cell">
          <button class="icon-btn" data-emb-edit="${esc(line.key)}" title="编辑">✎</button>
          <button class="icon-btn danger" data-emb-del="${esc(line.key)}" title="删除">🗑</button>
        </td>
      </tr>`).join('');
  }
  $$('[data-field]', body).forEach((input) => input.addEventListener('input', () => { state.embyDirty = true; updateSaveBtn(); }));
  $$('[data-field]', body).forEach((input) => input.addEventListener('change', () => { state.embyDirty = true; updateSaveBtn(); }));
  $$('[data-emb-check]', body).forEach((input) => input.addEventListener('change', () => {
    if (input.checked) state.sel.emby.add(input.dataset.embCheck); else state.sel.emby.delete(input.dataset.embCheck);
    updateSelBadges(); toggleEmbyBulk();
  }));
  $$('[data-emb-edit]', body).forEach((button) => button.addEventListener('click', () => {
    const line = state.emby.find((item) => item.key === button.dataset.embEdit);
    if (line) openLineDialog(line);
  }));
  $$('[data-emb-del]', body).forEach((button) => button.addEventListener('click', async () => {
    if (!confirm('删除这条 Emby 线路？')) return;
    const key = button.dataset.embDel;
    if (state.embyDirty) {
      const saved = await saveEmbyTable(true);
      if (!saved) return;
    }
    try { await api('admin-api.php', 'delete', { key }); await loadEmby(); toast('线路已删除'); } catch (error) { errorToast(error); }
  }));
  toggleEmbyBulk();
  $('#navLines').textContent = state.emby.length;
}

function toggleEmbyBulk() {
  ['#dupNumberBtn', '#bulkEditEmbyBtn', '#copyEmbyBtn'].forEach((sel) => { $(sel).disabled = state.sel.emby.size === 0; });
}

async function saveEmbyTable(silent = false) {
  const edits = {};
  $$('#embyBody tr[data-key]').forEach((row) => {
    const original = state.emby.find((item) => item.key === row.dataset.key) || {};
    const data = { key: row.dataset.key, date: original.date, group: original.group, name: original.name,
      route_mode: original.route_mode, protocol: original.protocol, address: original.address, port: original.port,
      username: original.username, password: original.password, jar: original.jar || '', created_at: original.created_at };
    $$('[data-field]', row).forEach((input) => { data[input.dataset.field] = input.value; });
    edits[row.dataset.key] = data;
  });
  const rows = state.emby.map((line) => Object.assign({}, line, edits[line.key] || {}));
  try {
    const result = await api('admin-api.php', 'bulk_save', { lines: rows, expected_keys: state.emby.map((line) => line.key) });
    state.emby = rows;
    state.embyDirty = false; updateSaveBtn();
    if (!silent) { await loadEmby(); toast(`已保存 ${result.updated || rows.length} 条线路`); }
    return true;
  } catch (error) {
    if (error.payload && error.payload.error === 'lines_changed') toast('线路列表已被其他操作修改，已刷新，请重新编辑', 'error');
    else errorToast(error);
    if (error.payload && error.payload.error === 'lines_changed') await loadEmby();
    return false;
  }
}
$('#saveEmbyTableBtn').addEventListener('click', () => saveEmbyTable());

function openLineDialog(line) {
  $('#lineDialogTitle').textContent = line ? '编辑 Emby 线路' : '新增线路';
  $('#lineForm').dataset.key = line ? line.key : '';
  $('#lineName').value = line ? line.name : '';
  $('#lineKey').value = line ? line.key : randomKey();
  $('#lineGroup').value = line ? line.group : '';
  $('#lineRoute').value = line ? line.route_mode : 'direct';
  $('#lineServer').value = line ? (line.protocol.toLowerCase() + '://' + line.address + (line.port ? ':' + line.port : '')) : '';
  $('#lineUser').value = line ? line.username : '';
  $('#linePass').value = line ? line.password : '';
  $('#pasteText').value = '';
  openDialog('lineDialog');
}
function randomKey() {
  const chars = 'abcdefghijkmnpqrstuvwxyz23456789';
  let out = 'e';
  for (let i = 0; i < 8; i++) out += chars[Math.floor(Math.random() * chars.length)];
  return out;
}
$('#addLineEmbyBtn').addEventListener('click', () => { openLineDialog(null); openDialog('lineDialog'); });

$('#parsePasteBtn').addEventListener('click', () => {
  const text = $('#pasteText').value;
  const map = {};
  text.split(/\r?\n/).forEach((row) => {
    const match = row.match(/^\s*([^:：]+)\s*[:：]\s*(.+?)\s*$/);
    if (!match) return;
    map[match[1].trim().toLowerCase()] = match[2].trim();
  });
  const server = map['地址'] || map['服务器'] || map['address'] || map['url'] || map['host'] || '';
  if (server) {
    $('#lineServer').value = /^https?:\/\//i.test(server) ? server : 'http://' + server;
  }
  if (map['端口'] || map['port']) $('#lineServer').value = ($('#lineServer').value || 'http://').replace(/:\d+$/, '') + ':' + (map['端口'] || map['port']);
  if (map['协议'] || map['protocol']) {
    $('#lineServer').value = $('#lineServer').value.replace(/^https?/i, (map['协议'] || map['protocol']).toLowerCase());
  }
  if (map['用户名'] || map['username'] || map['user']) $('#lineUser').value = map['用户名'] || map['username'] || map['user'];
  if (map['密码'] || map['password'] || map['pass']) $('#linePass').value = map['密码'] || map['password'] || map['pass'];
  if (map['名称'] || map['name']) $('#lineName').value = map['名称'] || map['name'];
  if (map['分组'] || map['group']) $('#lineGroup').value = map['分组'] || map['group'];
  toast('已解析粘贴内容');
});

$('#lineForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  const server = $('#lineServer').value.trim();
  let protocol = 'HTTP';
  let address = server;
  let port = '';
  if (/^https?:\/\//i.test(server)) {
    const url = new URL(server);
    protocol = url.protocol.replace(':', '').toUpperCase();
    address = url.hostname;
    port = url.port;
  } else {
    const parts = server.split(':');
    address = parts[0];
    port = parts[1] || '';
  }
  const line = {
    key: $('#lineForm').dataset.key || $('#lineKey').value.trim(),
    name: $('#lineName').value.trim(),
    group: $('#lineGroup').value.trim(),
    route_mode: $('#lineRoute').value,
    protocol,
    address,
    port,
    username: $('#lineUser').value.trim(),
    password: $('#linePass').value,
    jar: '',
    date: new Date().toISOString().slice(5, 10).replace('-', '-'),
  };
  if (state.embyDirty) {
    const saved = await saveEmbyTable(true);
    if (!saved) return;
  }
  try {
    await api('admin-api.php', 'save', { line });
    closeDialog('lineDialog');
    await loadEmby(); toast('线路已保存');
  } catch (error) { errorToast(error); }
});

$('#batchLineBtn').addEventListener('click', () => { $('#batchLineJson').value = ''; openDialog('batchLineDialog'); });
$('#batchLineForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  let payload;
  try { payload = JSON.parse($('#batchLineJson').value); } catch (e) { toast('JSON 格式不正确', 'error'); return; }
  const lines = Array.isArray(payload) ? payload : [payload];
  try {
    const result = await api('admin-api.php', 'batch_import', {
      lines, group: $('#batchLineGroup').value.trim(), route_mode: $('#batchLineRoute').value,
      overwrite: $('#batchLineOverwrite').checked,
    });
    closeDialog('batchLineDialog');
    await loadEmby();
    toast(`导入完成：新增 ${result.created}，覆盖 ${result.updated}${result.skipped.length ? '，跳过重复 ' + result.skipped.length : ''}`);
  } catch (error) { errorToast(error); }
});

$('#pasteLineBtn').addEventListener('click', () => {
  openLineDialog(null);
  setTimeout(() => $('#pasteText').focus(), 100);
});

$('#lineGroupFilter').addEventListener('change', () => { renderEmbyGroups(); renderEmby(); });
$('#lineSortMode').addEventListener('change', renderEmby);
$('#selectAllEmby').addEventListener('change', (event) => {
  visibleEmby().forEach((line) => { if (event.target.checked) state.sel.emby.add(line.key); else state.sel.emby.delete(line.key); });
  renderEmby(); updateSelBadges();
});

$('#dupNumberBtn').addEventListener('click', async () => {
  const selected = Array.from(state.sel.emby);
  const seen = {};
  const rows = state.emby.map((line) => {
    if (!selected.includes(line.key)) return line;
    seen[line.name] = (seen[line.name] || 0) + 1;
    const index = seen[line.name];
    return Object.assign({}, line, { name: index > 1 ? `${line.name} ${index}` : line.name });
  });
  try {
    await api('admin-api.php', 'bulk_save', { lines: rows, expected_keys: state.emby.map((line) => line.key) });
    await loadEmby(); toast('重复名称已编号');
  } catch (error) { errorToast(error); }
});

$('#bulkEditEmbyBtn').addEventListener('click', () => {
  $('#bulkEmbySummary').textContent = `将修改已选的 ${state.sel.emby.size} 条线路`;
  ['bulkUseDate', 'bulkUseGroup', 'bulkUseName', 'bulkUseRoute'].forEach((id) => { $('#' + id).checked = false; });
  ['bulkDate', 'bulkGroup', 'bulkName', 'bulkRoute'].forEach((id) => { $('#' + id).disabled = true; $('#' + id).value = $('#' + id).tagName === 'SELECT' ? 'direct' : ''; });
  openDialog('bulkEmbyDialog');
});
[['bulkUseDate', 'bulkDate'], ['bulkUseGroup', 'bulkGroup'], ['bulkUseName', 'bulkName'], ['bulkUseRoute', 'bulkRoute']].forEach(([check, field]) => {
  $('#' + check).addEventListener('change', () => { $('#' + field).disabled = !$('#' + check).checked; });
});
$('#bulkEmbyForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  const fields = {};
  if ($('#bulkUseDate').checked) fields.date = $('#bulkDate').value.trim();
  if ($('#bulkUseGroup').checked) fields.group = $('#bulkGroup').value.trim();
  if ($('#bulkUseName').checked) fields.name = $('#bulkName').value.trim();
  if ($('#bulkUseRoute').checked) fields.route_mode = $('#bulkRoute').value;
  if (!Object.keys(fields).length) { toast('没有选择要修改的字段', 'error'); return; }
  try {
    await api('admin-api.php', 'bulk_edit', { keys: Array.from(state.sel.emby), fields });
    closeDialog('bulkEmbyDialog'); await loadEmby(); toast('批量修改已保存');
  } catch (error) { errorToast(error); }
});
$('#bulkDeleteEmby').addEventListener('click', async () => {
  if (!confirm(`删除已选的 ${state.sel.emby.size} 条线路？`)) return;
  try {
    const rows = state.emby.filter((line) => !state.sel.emby.has(line.key));
    await api('admin-api.php', 'bulk_save', { lines: rows, expected_keys: state.emby.map((line) => line.key) });
    closeDialog('bulkEmbyDialog'); await loadEmby(); toast('已删除所选线路');
  } catch (error) { errorToast(error); }
});

/* 通用复制到线路 */
function openCopyDialog(kind, ids, title) {
  if (!ids.length) return;
  state.copy = { kind, ids };
  $('#copyLineTitle').textContent = title;
  $('#copyLineHelp').textContent = `将选中的 ${ids.length} 项复制到目标线路；同 Key / 同地址的条目会自动跳过。`;
  $('#copyTarget').innerHTML = state.lines.filter((line) => String(line.id) !== state.line).map((line) => `<option value="${line.id}">${esc(line.name)}</option>`).join('');
  openDialog('copyLineDialog');
}
$('#confirmCopyLine').addEventListener('click', async () => {
  const target = Number($('#copyTarget').value);
  if (!target) return;
  const endpoints = { emby: 'admin-api.php', common: 'common-site-admin-api.php', resource: 'resource-site-admin-api.php', api: 'api-admin-api.php', live: 'live-admin-api.php', jar: 'jar-admin-api.php', py: 'py-admin-api.php', wallpaper: 'wallpaper-admin-api.php' };
  const bodyKey = state.copy.kind === 'emby' ? 'keys' : 'ids';
  try {
    await api(endpoints[state.copy.kind], 'copy_to_line', { [bodyKey]: state.copy.ids, target_line: target });
    closeDialog('copyLineDialog'); toast('已复制到目标线路');
  } catch (error) { errorToast(error); }
});
$('#copyEmbyBtn').addEventListener('click', () => openCopyDialog('emby', Array.from(state.sel.emby), '复制线路到其他线路'));

/* ------------------------------------------------------------ 普通接口 */

async function loadCommon() {
  const result = await api('common-site-admin-api.php', 'list');
  state.common = { sites: result.sites || [], parse_servers: result.parse_servers || [], spider: result.spider || '' };
  state.sel.common.clear(); updateSelBadges(); toggleSiteBatch();
  renderParseList();
  renderCommon();
  $('#navCommon').textContent = state.common.sites.length;
}

function renderParseList() {
  const box = $('#parseList');
  if (!state.common.parse_servers.length) state.common.parse_servers.push({ id: '', name: '', url: '', enabled: true });
  box.innerHTML = state.common.parse_servers.map((server, index) => `
    <div class="parse-row">
      <span class="num">${index + 1}</span>
      <input type="text" value="${esc(server.name)}" placeholder="解析名称" data-parse-name="${index}" style="flex:0 0 160px">
      <input type="url" value="${esc(server.url)}" placeholder="https://…/parse.php?url=" data-parse-url="${index}" style="flex:1">
      <button class="icon-btn danger" data-parse-del="${index}" title="删除">🗑</button>
    </div>`).join('');
  $$('[data-parse-name]', box).forEach((input) => input.addEventListener('input', () => { state.common.parse_servers[Number(input.dataset.parseName)].name = input.value; }));
  $$('[data-parse-url]', box).forEach((input) => input.addEventListener('input', () => { state.common.parse_servers[Number(input.dataset.parseUrl)].url = input.value; }));
  $$('[data-parse-del]', box).forEach((button) => button.addEventListener('click', () => {
    state.common.parse_servers.splice(Number(button.dataset.parseDel), 1);
    if (!state.common.parse_servers.length) state.common.parse_servers.push({ id: '', name: '', url: '', enabled: true });
    renderParseList();
  }));
}
$('#addParseBtn').addEventListener('click', () => {
  state.common.parse_servers.push({ id: '', name: '', url: '', enabled: true });
  renderParseList();
});
$('#saveParseBtn').addEventListener('click', async () => {
  const servers = state.common.parse_servers.filter((server) => server.name.trim() || server.url.trim());
  try {
    const result = await api('common-site-admin-api.php', 'save_parse_config', { parse_servers: servers });
    state.common.parse_servers = result.parse_servers || [];
    renderParseList(); toast('解析配置已保存');
  } catch (error) { errorToast(error); }
});

function renderCommon() {
  const body = $('#commonBody');
  const sites = state.common.sites;
  if (!sites.length) { body.innerHTML = '<tr><td colspan="11"><div class="empty-state">还没有普通接口</div></td></tr>'; }
  else {
    body.innerHTML = sites.map((record, index) => `
      <tr data-id="${record.id}">
        <td><input type="checkbox" data-c-check="${record.id}" ${state.sel.common.has(record.id) ? 'checked' : ''}></td>
        <td>${index + 1}</td>
        <td class="primary-cell">${esc(record.site.name)}</td>
        <td>${record.group ? `<span class="badge">${esc(record.group)}</span>` : '<span class="hint">未分组</span>'}</td>
        <td class="secondary">${esc(record.site.key)}</td>
        <td class="secondary" title="${esc(record.site.api)}">${esc(record.site.api).slice(0, 40)}</td>
        <td class="secondary">${record.site.jar ? esc(record.site.jar).slice(0, 20) : '—'}</td>
        <td><label class="check-row" style="margin:0"><input type="checkbox" data-c-parse="${record.id}" ${record.parse_enabled ? 'checked' : ''}></label></td>
        <td><input type="checkbox" data-c-enable="${record.id}" ${record.enabled ? 'checked' : ''}></td>
        <td class="secondary">${fmtTime(record.updated_at)}</td>
        <td class="actions-cell">
          <button class="icon-btn" data-c-up="${record.id}" title="上移">↑</button>
          <button class="icon-btn" data-c-down="${record.id}" title="下移">↓</button>
          <button class="icon-btn" data-c-edit="${record.id}" title="编辑">✎</button>
          <button class="icon-btn danger" data-c-del="${record.id}" title="删除">🗑</button>
        </td>
      </tr>`).join('');
  }
  $$('[data-c-enable]', body).forEach((input) => input.addEventListener('change', async () => {
    try { await api('common-site-admin-api.php', 'set_enabled', { ids: [input.dataset.cEnable], enabled: input.checked }); await loadCommon(); } catch (error) { errorToast(error); }
  }));
  $$('[data-c-parse]', body).forEach((input) => input.addEventListener('change', async () => {
    try { await api('common-site-admin-api.php', 'set_parse', { id: input.dataset.cParse, parse_enabled: input.checked }); await loadCommon(); } catch (error) { errorToast(error); }
  }));
  $$('[data-c-edit]', body).forEach((button) => button.addEventListener('click', () => {
    const record = state.common.sites.find((item) => item.id === button.dataset.cEdit);
    openSiteDialog('common', record);
  }));
  $$('[data-c-del]', body).forEach((button) => button.addEventListener('click', async () => {
    if (!confirm('删除这个普通接口？')) return;
    try { await api('common-site-admin-api.php', 'delete', { id: button.dataset.cDel }); await loadCommon(); toast('已删除'); } catch (error) { errorToast(error); }
  }));
  $$('[data-c-up]', body).forEach((button) => button.addEventListener('click', () => moveRecord('common', button.dataset.cUp, -1)));
  $$('[data-c-down]', body).forEach((button) => button.addEventListener('click', () => moveRecord('common', button.dataset.cDown, 1)));
  $$('[data-c-check]', body).forEach((input) => input.addEventListener('change', () => {
    if (input.checked) state.sel.common.add(input.dataset.cCheck); else state.sel.common.delete(input.dataset.cCheck);
    updateSelBadges(); toggleSiteBatch();
  }));
  toggleSiteBatch();
}

function toggleSiteBatch() {
  ['#enableCommonBtn', '#disableCommonBtn', '#deleteCommonBtn', '#copyCommonBtn'].forEach((sel) => { $(sel).disabled = state.sel.common.size === 0; });
  ['#enableResourceBtn', '#disableResourceBtn', '#deleteResourceBtn', '#copyResourceBtn'].forEach((sel) => { $(sel).disabled = state.sel.resource.size === 0; });
  ['#enableApiBtn', '#disableApiBtn', '#deleteApiBtn', '#copyApiBtn'].forEach((sel) => { $(sel).disabled = state.sel.api.size === 0; });
  ['#enableLiveBtn', '#disableLiveBtn', '#deleteLiveBtn', '#copyLiveBtn', '#saveLiveOrderBtn'].forEach((sel) => { $(sel).disabled = state.sel.live.size === 0; });
  $('#copyJarBtn').disabled = state.sel.jars.size === 0;
  $('#bulkCardBtn').disabled = state.sel.cards.size === 0;
}

function openSiteDialog(kind, record) {
  state.siteKind = kind;
  $('#siteDialogTitle').textContent = (record ? '编辑' : '新增') + (kind === 'common' ? '普通接口' : '资源站');
  $('#siteForm').dataset.id = record ? record.id : '';
  $('#siteEnabled').checked = record ? !!record.enabled : true;
  $('#siteGroup').value = record ? record.group || '' : '';
  $('#siteParse').checked = record ? !!record.parse_enabled : false;
  $('#siteParseField').hidden = kind !== 'common';
  $('#siteJson').value = record ? JSON.stringify(record.site, null, 2) : (kind === 'common'
    ? JSON.stringify({ key: '', name: '', type: 3, api: '', searchable: 1, quickSearch: 1, filterable: 1 }, null, 2)
    : JSON.stringify({ key: '', name: '', type: 1, api: '' }, null, 2));
  openDialog('siteDialog');
}
$('#addCommonBtn').addEventListener('click', () => openSiteDialog('common', null));
$('#addResourceBtn').addEventListener('click', () => openSiteDialog('resource', null));
$('#siteForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  let site;
  try { site = JSON.parse($('#siteJson').value); } catch (e) { toast('站点 JSON 格式不正确', 'error'); return; }
  const kind = state.siteKind;
  const endpoint = kind === 'common' ? 'common-site-admin-api.php' : 'resource-site-admin-api.php';
  const body = { site, enabled: $('#siteEnabled').checked, group: $('#siteGroup').value.trim(), parse_enabled: $('#siteParse').checked };
  if ($('#siteForm').dataset.id) body.id = $('#siteForm').dataset.id;
  try {
    await api(endpoint, body.id ? 'update' : 'create', body);
    closeDialog('siteDialog');
    if (kind === 'common') await loadCommon(); else await loadResources();
    toast('已保存');
  } catch (error) { errorToast(error); }
});

$('#batchCommonBtn').addEventListener('click', () => { $('#batchSiteJson').value = ''; $('#batchSiteResult').textContent = ''; $('#batchSiteTitle').textContent = 'JSON 批量导入普通接口'; openDialog('batchSiteDialog'); });
$('#batchResourceBtn').addEventListener('click', () => { $('#batchSiteJson').value = ''; $('#batchSiteResult').textContent = ''; $('#batchSiteTitle').textContent = 'JSON 批量导入资源站'; openDialog('batchSiteDialog'); });
$('#batchSiteForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  let payload;
  try { payload = JSON.parse($('#batchSiteJson').value); } catch (e) { toast('JSON 格式不正确', 'error'); return; }
  const sites = Array.isArray(payload) ? payload : [payload];
  const kind = $('#batchSiteTitle').textContent.includes('资源站') ? 'resource' : 'common';
  const endpoint = kind === 'common' ? 'common-site-admin-api.php' : 'resource-site-admin-api.php';
  try {
    const result = await api(endpoint, 'batch_create', { sites, enabled: $('#batchSiteEnabled').checked, group: $('#batchSiteGroup').value.trim() });
    $('#batchSiteResult').innerHTML = `成功 ${result.added} 条` + (result.results || []).filter((row) => !row.ok).map((row) => `<br>第 ${row.index + 1} 条：${row.error === 'duplicate_key' ? 'Key 重复' : '格式错误'}`).join('');
    if (kind === 'common') await loadCommon(); else await loadResources();
    toast(`导入完成，成功 ${result.added} 条`);
  } catch (error) { errorToast(error); }
});

$('#enableCommonBtn').addEventListener('click', () => bulkSite('common', 'set_enabled', true));
$('#disableCommonBtn').addEventListener('click', () => bulkSite('common', 'set_enabled', false));
$('#deleteCommonBtn').addEventListener('click', () => bulkSite('common', 'batch_delete'));
$('#enableResourceBtn').addEventListener('click', () => bulkSite('resource', 'set_enabled', true));
$('#disableResourceBtn').addEventListener('click', () => bulkSite('resource', 'set_enabled', false));
$('#deleteResourceBtn').addEventListener('click', () => bulkSite('resource', 'batch_delete'));
$('#copyCommonBtn').addEventListener('click', () => openCopyDialog('common', Array.from(state.sel.common), '复制普通接口到其他线路'));
$('#copyResourceBtn').addEventListener('click', () => openCopyDialog('resource', Array.from(state.sel.resource), '复制资源站到其他线路'));
$('#copyApiBtn').addEventListener('click', () => openCopyDialog('api', Array.from(state.sel.api), '复制导入线路到其他线路'));
$('#copyLiveBtn').addEventListener('click', () => openCopyDialog('live', Array.from(state.sel.live), '复制直播源到其他线路'));

async function bulkSite(kind, action, enabled) {
  const ids = Array.from(state.sel[kind]);
  if (!ids.length) return;
  if (action === 'batch_delete' && !confirm(`删除已选的 ${ids.length} 项？`)) return;
  const endpoint = kind === 'common' ? 'common-site-admin-api.php' : 'resource-site-admin-api.php';
  try {
    await api(endpoint, action, { ids, enabled });
    if (kind === 'common') await loadCommon(); else await loadResources();
    toast('操作已完成');
  } catch (error) { errorToast(error); }
}

$('#saveCommonOrderBtn').addEventListener('click', saveSiteOrder);
$('#saveResourceOrderBtn').addEventListener('click', saveSiteOrder);
async function saveSiteOrder() {
  const kind = state.currentView === 'common-sites' ? 'common' : 'resource';
  const endpoint = kind === 'common' ? 'common-site-admin-api.php' : 'resource-site-admin-api.php';
  const ids = kind === 'common' ? state.common.sites.map((s) => s.id) : state.resources.map((s) => s.id);
  try { await api(endpoint, 'reorder', { ids }); toast('排序已保存'); } catch (error) { errorToast(error); }
}
async function moveRecord(kind, id, direction) {
  let list;
  let endpoint;
  let idKey;
  if (kind === 'common') { list = state.common.sites.slice(); endpoint = 'common-site-admin-api.php'; idKey = 'ids'; }
  else if (kind === 'resource') { list = state.resources.slice(); endpoint = 'resource-site-admin-api.php'; idKey = 'ids'; }
  else { list = state.live.slice(); endpoint = 'live-admin-api.php'; idKey = 'ids'; }
  const index = list.findIndex((item) => String(item.id) === String(id));
  const target = index + direction;
  if (index < 0 || target < 0 || target >= list.length) return;
  [list[index], list[target]] = [list[target], list[index]];
  try {
    await api(endpoint, kind === 'live' ? 'reorder' : 'reorder', { [idKey]: list.map((item) => item.id) });
    if (kind === 'common') await loadCommon();
    else if (kind === 'resource') await loadResources();
    else await loadLive();
    toast('顺序已保存');
  } catch (error) { errorToast(error); }
}

$('#selectAllCommon').addEventListener('change', (event) => {
  state.common.sites.forEach((record) => { if (event.target.checked) state.sel.common.add(record.id); else state.sel.common.delete(record.id); });
  renderCommon(); updateSelBadges();
});

/* ------------------------------------------------------------ 资源站 */

async function loadResources() {
  const result = await api('resource-site-admin-api.php', 'list');
  state.resources = result.sites || [];
  state.sel.resource.clear(); updateSelBadges(); toggleSiteBatch();
  renderResources();
  $('#navResource').textContent = state.resources.length;
}

function renderResources() {
  const body = $('#resourceBody');
  if (!state.resources.length) { body.innerHTML = '<tr><td colspan="9"><div class="empty-state">还没有资源站</div></td></tr>'; return; }
  body.innerHTML = state.resources.map((record, index) => `
    <tr data-id="${record.id}">
      <td><input type="checkbox" data-r-check="${record.id}" ${state.sel.resource.has(record.id) ? 'checked' : ''}></td>
      <td>${index + 1}</td>
      <td class="primary-cell">${esc(record.site.name)}</td>
      <td>${record.group ? `<span class="badge">${esc(record.group)}</span>` : '<span class="hint">未分组</span>'}</td>
      <td class="secondary">${esc(record.site.key)}</td>
      <td class="secondary" title="${esc(record.site.api)}">${esc(record.site.api).slice(0, 52)}</td>
      <td><input type="checkbox" data-r-enable="${record.id}" ${record.enabled ? 'checked' : ''}></td>
      <td class="secondary">${fmtTime(record.updated_at)}</td>
      <td class="actions-cell"><button class="icon-btn" data-r-up="${record.id}">↑</button><button class="icon-btn" data-r-down="${record.id}">↓</button><button class="icon-btn" data-r-edit="${record.id}">✎</button><button class="icon-btn danger" data-r-del="${record.id}">🗑</button></td>
    </tr>`).join('');
  $$('[data-r-enable]', body).forEach((input) => input.addEventListener('change', async () => {
    try { await api('resource-site-admin-api.php', 'set_enabled', { ids: [input.dataset.rEnable], enabled: input.checked }); await loadResources(); } catch (error) { errorToast(error); }
  }));
  $$('[data-r-edit]', body).forEach((button) => button.addEventListener('click', () => {
    const record = state.resources.find((item) => item.id === button.dataset.rEdit);
    openSiteDialog('resource', record);
  }));
  $$('[data-r-del]', body).forEach((button) => button.addEventListener('click', async () => {
    if (!confirm('删除这个资源站？')) return;
    try { await api('resource-site-admin-api.php', 'delete', { id: button.dataset.rDel }); await loadResources(); } catch (error) { errorToast(error); }
  }));
  $$('[data-r-up]', body).forEach((button) => button.addEventListener('click', () => moveRecord('resource', button.dataset.rUp, -1)));
  $$('[data-r-down]', body).forEach((button) => button.addEventListener('click', () => moveRecord('resource', button.dataset.rDown, 1)));
  $$('[data-r-check]', body).forEach((input) => input.addEventListener('change', () => {
    if (input.checked) state.sel.resource.add(input.dataset.rCheck); else state.sel.resource.delete(input.dataset.rCheck);
    updateSelBadges(); toggleSiteBatch();
  }));
}
$('#selectAllResource').addEventListener('change', (event) => {
  state.resources.forEach((record) => { if (event.target.checked) state.sel.resource.add(record.id); else state.sel.resource.delete(record.id); });
  renderResources(); updateSelBadges();
});

/* ------------------------------------------------------------ 线路导入 */

async function loadApis() {
  const result = await api('api-admin-api.php', 'list');
  state.apis = result.sites || [];
  state.sel.api.clear(); updateSelBadges(); toggleSiteBatch();
  renderApis();
  $('#navApi').textContent = state.apis.length;
}

function renderApis() {
  const body = $('#apiBody');
  if (!state.apis.length) { body.innerHTML = '<tr><td colspan="8"><div class="empty-state">还没有导入线路</div></td></tr>'; return; }
  body.innerHTML = state.apis.map((record, index) => `
    <tr data-id="${record.id}">
      <td><input type="checkbox" data-a-check="${record.id}" ${state.sel.api.has(record.id) ? 'checked' : ''}></td>
      <td>${index + 1}</td>
      <td class="primary-cell">${esc(record.site.name)}</td>
      <td>${record.selected_source_count || 0} / ${(record.upstream_sites || []).length}</td>
      <td class="secondary" title="${esc(record.site.api)}">${esc(record.site.api).slice(0, 60)}</td>
      <td><input type="checkbox" data-a-enable="${record.id}" ${record.enabled ? 'checked' : ''}></td>
      <td class="secondary">${record.synced_at ? fmtTime(record.synced_at) : '未同步'}</td>
      <td class="actions-cell">
        <button class="btn sm" data-a-sources="${record.id}">站源</button>
        <button class="btn sm" data-a-edit="${record.id}">编辑</button>
        <button class="icon-btn danger" data-a-del="${record.id}">🗑</button>
      </td>
    </tr>`).join('');
  $$('[data-a-enable]', body).forEach((input) => input.addEventListener('change', async () => {
    try { await api('api-admin-api.php', 'set_enabled', { ids: [input.dataset.aEnable], enabled: input.checked }); await loadApis(); } catch (error) { errorToast(error); }
  }));
  $$('[data-a-sources]', body).forEach((button) => button.addEventListener('click', () => openApiSources(button.dataset.aSources)));
  $$('[data-a-edit]', body).forEach((button) => button.addEventListener('click', () => openApiDialog(state.apis.find((item) => item.id === button.dataset.aEdit))));
  $$('[data-a-del]', body).forEach((button) => button.addEventListener('click', async () => {
    if (!confirm('删除这个导入线路？')) return;
    try { await api('api-admin-api.php', 'delete', { id: button.dataset.aDel }); await loadApis(); } catch (error) { errorToast(error); }
  }));
  $$('[data-a-check]', body).forEach((input) => input.addEventListener('change', () => {
    if (input.checked) state.sel.api.add(input.dataset.aCheck); else state.sel.api.delete(input.dataset.aCheck);
    updateSelBadges(); toggleSiteBatch();
  }));
}
async function bulkApi(action, enabled) {
  const ids = Array.from(state.sel.api);
  if (!ids.length) return;
  if (action === 'batch_delete' && !confirm('删除所选导入线路？')) return;
  try { await api('api-admin-api.php', action, { ids, enabled }); await loadApis(); toast('操作已完成'); } catch (error) { errorToast(error); }
}

$('#addApiBtn').addEventListener('click', () => openApiDialog(null));
function openApiDialog(record) {
  $('#apiDialogTitle').textContent = record ? '编辑导入线路' : '导入线路';
  $('#apiForm').dataset.id = record ? record.id : '';
  $('#apiName').value = record ? record.site.name : '';
  $('#apiUrl').value = record ? record.site.api : '';
  $('#apiEnabled').checked = record ? !!record.enabled : true;
  openDialog('apiDialog');
}
$('#apiForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  const body = { name: $('#apiName').value.trim(), url: $('#apiUrl').value.trim(), enabled: $('#apiEnabled').checked };
  const id = $('#apiForm').dataset.id;
  try {
    if (id) {
      await api('api-admin-api.php', 'update', Object.assign(body, { id }));
      closeDialog('apiDialog'); await loadApis(); toast('已保存');
    } else {
      const result = await api('api-admin-api.php', 'create', body);
      closeDialog('apiDialog'); await loadApis();
      openApiSources(result.record.id);
    }
  } catch (error) { errorToast(error); }
});

let apiSourceState = { id: '', sources: [], selected: [] };
async function openApiSources(id) {
  apiSourceState = { id, sources: [], selected: [] };
  $('#apiSourcesTitle').textContent = '站源管理';
  $('#apiSourcesSummary').textContent = '读取中…';
  openDialog('apiSourcesDialog');
  try {
    const result = await api('api-admin-api.php', 'sources', { id });
    apiSourceState.sources = result.sources || [];
    apiSourceState.selected = result.selected || [];
    $('#apiSourcesSummary').textContent = `共 ${apiSourceState.sources.length} 个上游站源，已选 ${apiSourceState.selected.length} 个`;
    renderApiSources();
  } catch (error) {
    $('#apiSourcesSummary').textContent = '读取失败：' + (error.payload && error.payload.error === 'api_upstream_fetch_failed' ? '无法访问上游地址' : '配置格式不正确');
  }
}
function renderApiSources() {
  const keyword = $('#apiSourceSearch').value.trim().toLowerCase();
  const rows = apiSourceState.sources.filter((source) => !keyword || source.name.toLowerCase().includes(keyword) || source.key.toLowerCase().includes(keyword));
  $('#apiSourceBody').innerHTML = rows.map((source) => `
    <tr>
      <td><input type="checkbox" data-src="${esc(source.key)}" ${apiSourceState.selected.includes(source.key) ? 'checked' : ''}></td>
      <td class="primary-cell">${esc(source.name)}</td>
      <td class="secondary">${esc(source.key)}</td>
      <td>${source.type}</td>
      <td class="secondary">${esc(source.api).slice(0, 60)}</td>
    </tr>`).join('') || '<tr><td colspan="5"><div class="empty-state">没有匹配的站源</div></td></tr>';
  $$('[data-src]', $('#apiSourceBody')).forEach((input) => input.addEventListener('change', () => {
    const key = input.dataset.src;
    apiSourceState.selected = input.checked
      ? Array.from(new Set([...apiSourceState.selected, key]))
      : apiSourceState.selected.filter((item) => item !== key);
    $('#apiSourcesSummary').textContent = `共 ${apiSourceState.sources.length} 个上游站源，已选 ${apiSourceState.selected.length} 个`;
  }));
}
$('#apiSourceSearch').addEventListener('input', renderApiSources);
$('#apiAllOn').addEventListener('click', () => { apiSourceState.selected = apiSourceState.sources.map((source) => source.key); renderApiSources(); });
$('#apiAllOff').addEventListener('click', () => { apiSourceState.selected = []; renderApiSources(); });
$('#apiRefreshSources').addEventListener('click', () => openApiSources(apiSourceState.id));
$('#saveApiSources').addEventListener('click', async () => {
  try {
    await api('api-admin-api.php', 'save_sources', { id: apiSourceState.id, source_ids: apiSourceState.selected });
    closeDialog('apiSourcesDialog'); await loadApis(); toast('站源设置已保存');
  } catch (error) { errorToast(error); }
});
$('#selectAllApi').addEventListener('change', (event) => {
  state.apis.forEach((record) => { if (event.target.checked) state.sel.api.add(record.id); else state.sel.api.delete(record.id); });
  renderApis(); updateSelBadges();
});

/* ------------------------------------------------------------ 直播 */

async function loadLive() {
  const result = await api('live-admin-api.php', 'list');
  state.live = result.sources || [];
  state.sel.live.clear(); updateSelBadges(); toggleSiteBatch();
  renderLive();
  $('#navLive').textContent = state.live.length;
}
function renderLive() {
  const body = $('#liveBody');
  if (!state.live.length) { body.innerHTML = '<tr><td colspan="8"><div class="empty-state">还没有直播源</div></td></tr>'; return; }
  body.innerHTML = state.live.map((source, index) => `
    <tr data-id="${source.id}">
      <td><input type="checkbox" data-l-check="${source.id}" ${state.sel.live.has(source.id) ? 'checked' : ''}></td>
      <td>${index + 1}</td>
      <td class="primary-cell">${esc(source.name)}</td>
      <td class="secondary" title="${esc(source.url)}">${esc(source.url).slice(0, 56)}</td>
      <td><input type="checkbox" data-l-enable="${source.id}" ${source.enabled ? 'checked' : ''}></td>
      <td>${source.device_count || 0}</td>
      <td class="secondary">${fmtTime(source.updated_at)}</td>
      <td class="actions-cell">
        <button class="icon-btn" data-l-up="${source.id}">↑</button>
        <button class="icon-btn" data-l-down="${source.id}">↓</button>
        <button class="btn sm" data-l-channels="${source.id}">频道</button>
        <button class="btn sm" data-l-output="${source.id}">M3U</button>
        <button class="btn sm" data-l-copy="${source.id}">复制地址</button>
        <button class="btn sm" data-l-edit="${source.id}">编辑</button>
        <button class="icon-btn danger" data-l-del="${source.id}">🗑</button>
      </td>
    </tr>`).join('');
  $$('[data-l-enable]', body).forEach((input) => input.addEventListener('change', async () => {
    try { await api('live-admin-api.php', 'set_enabled', { ids: [input.dataset.lEnable], enabled: input.checked }); await loadLive(); } catch (error) { errorToast(error); }
  }));
  $$('[data-l-channels]', body).forEach((button) => button.addEventListener('click', () => openLiveChannels(button.dataset.lChannels)));
  $$('[data-l-output]', body).forEach((button) => button.addEventListener('click', () => openLiveOutput(button.dataset.lOutput)));
  $$('[data-l-copy]', body).forEach((button) => button.addEventListener('click', () => {
    const source = state.live.find((item) => item.id === button.dataset.lCopy);
    copyText(source.public_url);
  }));
  $$('[data-l-edit]', body).forEach((button) => button.addEventListener('click', () => openLiveDialog(state.live.find((item) => item.id === button.dataset.lEdit))));
  $$('[data-l-del]', body).forEach((button) => button.addEventListener('click', async () => {
    if (!confirm('删除这个直播源？')) return;
    try { await api('live-admin-api.php', 'delete', { id: button.dataset.lDel }); await loadLive(); } catch (error) { errorToast(error); }
  }));
  $$('[data-l-up]', body).forEach((button) => button.addEventListener('click', () => moveRecord('live', button.dataset.lUp, -1)));
  $$('[data-l-down]', body).forEach((button) => button.addEventListener('click', () => moveRecord('live', button.dataset.lDown, 1)));
  $$('[data-l-check]', body).forEach((input) => input.addEventListener('change', () => {
    if (input.checked) state.sel.live.add(input.dataset.lCheck); else state.sel.live.delete(input.dataset.lCheck);
    updateSelBadges(); toggleSiteBatch();
  }));
}
async function bulkLive(action, enabled) {
  const ids = Array.from(state.sel.live);
  if (!ids.length) return;
  if (action === 'batch_delete' && !confirm('删除所选直播源？')) return;
  try { await api('live-admin-api.php', action, { ids, enabled }); await loadLive(); toast('操作已完成'); } catch (error) { errorToast(error); }
}
$('#addLiveBtn').addEventListener('click', () => openLiveDialog(null));
function openLiveDialog(source) {
  $('#liveDialogTitle').textContent = source ? '编辑直播源' : '新增直播源';
  $('#liveForm').dataset.id = source ? source.id : '';
  $('#liveName').value = source ? source.name : '';
  $('#liveUrl').value = source ? source.url : '';
  $('#liveFetch').value = source ? source.fetch_url || '' : '';
  $('#livePass').value = source ? source.access_password : '';
  $('#liveEnabled').checked = source ? !!source.enabled : true;
  openDialog('liveDialog');
}
$('#liveForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  const body = { name: $('#liveName').value.trim(), url: $('#liveUrl').value.trim(), fetch_url: $('#liveFetch').value.trim(), access_password: $('#livePass').value.trim(), enabled: $('#liveEnabled').checked };
  const id = $('#liveForm').dataset.id;
  try {
    await api('live-admin-api.php', id ? 'update' : 'create', Object.assign(body, id ? { id } : {}));
    closeDialog('liveDialog'); await loadLive(); toast('直播源已保存');
  } catch (error) { errorToast(error); }
});

$('#saveLiveOrderBtn').addEventListener('click', async () => {
  try { await api('live-admin-api.php', 'reorder', { ids: state.live.map((source) => source.id) }); toast('排序已保存'); } catch (error) { errorToast(error); }
});

async function openLiveChannels(id) {
  state.liveChannelState = { id, channels: [], order: [] };
  $('#liveChannelsSummary').textContent = '读取中…';
  openDialog('liveChannelsDialog');
  await reloadLiveChannels(false);
}
async function reloadLiveChannels(refresh) {
  try {
    const result = await api('live-admin-api.php', 'channels', { id: state.liveChannelState.id, refresh });
    state.liveChannelState.channels = result.channels || [];
    state.liveChannelState.order = result.group_order || [];
    $('#liveChannelsSummary').textContent = `共 ${state.liveChannelState.channels.length} 个频道`;
    renderLiveChannels();
  } catch (error) { $('#liveChannelsSummary').textContent = '读取失败：上游 M3U 无法访问'; }
}
function renderLiveChannels() {
  const keyword = $('#liveChannelSearch').value.trim().toLowerCase();
  const groups = {};
  state.liveChannelState.channels.forEach((channel) => {
    if (keyword && !(channel.name.toLowerCase().includes(keyword) || channel.group.toLowerCase().includes(keyword))) return;
    const group = channel.group || '未分组';
    if (!groups[group]) groups[group] = [];
    groups[group].push(channel);
  });
  const order = state.liveChannelState.order || [];
  const names = Object.keys(groups).sort((a, b) => {
    const pa = order.indexOf(a); const pb = order.indexOf(b);
    return (pa < 0 ? 9999 : pa) - (pb < 0 ? 9999 : pb) || a.localeCompare(b, 'zh');
  });
  $('#liveChannelGroups').innerHTML = names.map((group) => `
    <div class="panel" style="margin-bottom:10px">
      <h3 class="panel-title">${esc(group)} <span class="badge">${groups[group].length}</span></h3>
      <div class="chip-list">
        ${groups[group].map((channel) => `<label class="chip ${channel.enabled ? 'on' : ''}"><input type="checkbox" data-ch="${esc(channel.key)}" ${channel.enabled ? 'checked' : ''}>${esc(channel.name)}</label>`).join('')}
      </div>
    </div>`).join('') || '<div class="empty-state">没有频道</div>';
  $$('[data-ch]', $('#liveChannelGroups')).forEach((input) => input.addEventListener('change', () => {
    const channel = state.liveChannelState.channels.find((item) => item.key === input.dataset.ch);
    if (!channel) return;
    channel.enabled = input.checked;
    channel.draftEnabled = input.checked;
    input.closest('.chip').classList.toggle('on', input.checked);
  }));
}
$('#liveChannelSearch').addEventListener('input', renderLiveChannels);
$('#liveAllOn').addEventListener('click', () => { state.liveChannelState.channels.forEach((channel) => { channel.enabled = true; }); renderLiveChannels(); });
$('#liveAllOff').addEventListener('click', () => { state.liveChannelState.channels.forEach((channel) => { channel.enabled = false; }); renderLiveChannels(); });
$('#liveRefreshChannels').addEventListener('click', () => reloadLiveChannels(true));
$('#saveLiveChannels').addEventListener('click', async () => {
  const disabled = state.liveChannelState.channels.filter((channel) => !channel.enabled).map((channel) => channel.key);
  try {
    await api('live-admin-api.php', 'save_channels', { id: state.liveChannelState.id, disabled_keys: disabled, group_order: state.liveChannelState.order });
    closeDialog('liveChannelsDialog'); await loadLive(); toast('频道设置已保存');
  } catch (error) { errorToast(error); }
});

let liveOutputId = '';
async function openLiveOutput(id) {
  liveOutputId = id;
  $('#liveOutputText').value = '读取中…';
  $('#liveOutputText').readOnly = true;
  $('#saveLiveOutput').disabled = true;
  $('#resetLiveOutput').disabled = true;
  $('#liveOutputState').textContent = '';
  openDialog('liveOutputDialog');
  try {
    const result = await api('live-admin-api.php', 'output', { id });
    $('#liveOutputText').value = result.output || '';
    $('#liveOutputText').readOnly = false;
    $('#saveLiveOutput').disabled = false;
    $('#resetLiveOutput').disabled = !result.manual;
    $('#liveOutputState').textContent = result.manual ? '当前为手工编辑的最终 M3U' : '当前为自动生成（保存后转为手工 M3U）';
  } catch (error) { $('#liveOutputText').value = ''; $('#liveOutputState').textContent = '读取失败：上游 M3U 无法访问'; $('#liveOutputText').readOnly = false; $('#saveLiveOutput').disabled = false; }
}
$('#saveLiveOutput').addEventListener('click', async () => {
  try {
    await api('live-admin-api.php', 'save_output', { id: liveOutputId, output: $('#liveOutputText').value });
    closeDialog('liveOutputDialog'); await loadLive(); toast('最终 M3U 已保存');
  } catch (error) { errorToast(error); }
});
$('#resetLiveOutput').addEventListener('click', async () => {
  if (!confirm('恢复为自动生成？保存的手工 M3U 会被清空。')) return;
  try {
    await api('live-admin-api.php', 'reset_output', { id: liveOutputId });
    closeDialog('liveOutputDialog'); await loadLive(); toast('已恢复自动生成');
  } catch (error) { errorToast(error); }
});
$('#selectAllLive').addEventListener('change', (event) => {
  state.live.forEach((source) => { if (event.target.checked) state.sel.live.add(source.id); else state.sel.live.delete(source.id); });
  renderLive(); updateSelBadges();
});

/* ------------------------------------------------------------ JAR */

async function loadJars() {
  const result = await api('jar-admin-api.php', 'list');
  state.jars = result;
  state.sel.jars.clear(); updateSelBadges(); toggleSiteBatch();
  renderJars();
  $('#navJars').textContent = (result.jars || []).length;
}
function renderJars() {
  const jars = state.jars.jars || [];
  const active = state.jars.active || {};
  const nameOf = (id) => { const hit = jars.find((jar) => jar.id === id); return hit ? hit.name : '未启用'; };
  $('#jarActiveLine').textContent = nameOf(active.line);
  $('#jarActiveGlobal').textContent = nameOf(active.global);
  const body = $('#jarBody');
  if (!jars.length) { body.innerHTML = '<tr><td colspan="9"><div class="empty-state">还没有 JAR</div></td></tr>'; return; }
  body.innerHTML = jars.map((jar) => `
    <tr data-id="${jar.id}">
      <td><input type="checkbox" data-j-check="${jar.id}" ${state.sel.jars.has(jar.id) ? 'checked' : ''}></td>
      <td class="primary-cell">${esc(jar.name)}</td>
      <td>${jar.type === 'file' ? '上传文件' : (jar.type === 'import' ? '线路导入' : '远程地址')}</td>
      <td class="secondary" title="${esc(jar.url)}">${esc(jar.file || jar.url).slice(0, 56)}</td>
      <td>${jar.size ? (jar.size / 1024 / 1024).toFixed(2) + ' MB' : '—'}</td>
      <td class="secondary">${esc(jar.md5 || '—')}</td>
      <td class="secondary">${fmtTime(jar.uploaded_at)}</td>
      <td>${jar.active && jar.active.length ? jar.active.map((slot) => `<span class="badge active">${slot === 'line' ? '线路' : '全局'}</span>`).join(' ') : '<span class="hint">—</span>'}</td>
      <td class="actions-cell">
        <button class="btn sm" data-j-line="${jar.id}">设为线路</button>
        <button class="btn sm" data-j-global="${jar.id}">设为全局</button>
        <button class="icon-btn danger" data-j-del="${jar.id}">🗑</button>
      </td>
    </tr>`).join('');
  $$('[data-j-line]', body).forEach((button) => button.addEventListener('click', () => activateJar(button.dataset.jLine, 'line')));
  $$('[data-j-global]', body).forEach((button) => button.addEventListener('click', () => activateJar(button.dataset.jGlobal, 'global')));
  $$('[data-j-del]', body).forEach((button) => button.addEventListener('click', async () => {
    if (!confirm('删除这个 JAR？')) return;
    try { await api('jar-admin-api.php', 'delete', { id: button.dataset.jDel }); await loadJars(); toast('已删除'); } catch (error) { errorToast(error); }
  }));
  $$('[data-j-check]', body).forEach((input) => input.addEventListener('change', () => {
    if (input.checked) state.sel.jars.add(input.dataset.jCheck); else state.sel.jars.delete(input.dataset.jCheck);
    updateSelBadges(); toggleSiteBatch();
  }));
}
async function activateJar(id, slot) {
  try {
    await api('jar-admin-api.php', 'activate', { id, slot });
    await loadJars(); toast(slot === 'line' ? '已设为线路 JAR' : '已设为全局 JAR');
  } catch (error) { errorToast(error); }
}
$('#jarUploadForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  const file = $('#jarFile').files[0];
  if (!file) { toast('请选择 JAR 文件', 'error'); return; }
  const form = new FormData();
  form.append('action', 'upload');
  form.append('jar', file);
  form.append('name', $('#jarName').value.trim());
  try {
    const result = await api('jar-admin-api.php', 'upload', form, { form: true });
    $('#jarFile').value = ''; $('#jarName').value = '';
    await loadJars();
    toast(result.existed ? '相同 JAR 已存在' : 'JAR 已上传');
  } catch (error) { errorToast(error); }
});
$('#jarUrlForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  try {
    await api('jar-admin-api.php', 'add_url', { url: $('#jarUrl').value.trim(), name: $('#jarUrlName').value.trim() });
    $('#jarUrl').value = ''; $('#jarUrlName').value = '';
    await loadJars(); toast('JAR 地址已添加');
  } catch (error) { errorToast(error); }
});
$('#copyJarBtn').addEventListener('click', () => openCopyDialog('jar', Array.from(state.sel.jars), '复制 JAR 到其他线路'));
$('#selectAllJars').addEventListener('change', (event) => {
  (state.jars.jars || []).forEach((jar) => { if (event.target.checked) state.sel.jars.add(jar.id); else state.sel.jars.delete(jar.id); });
  renderJars(); updateSelBadges();
});

/* ------------------------------------------------------------ PY */

async function loadPy() {
  const result = await api('py-admin-api.php', 'list');
  state.py = result.files || [];
  renderPy();
  $('#navPy').textContent = state.py.length;
}
function renderPy() {
  const body = $('#pyBody');
  if (!state.py.length) { body.innerHTML = '<tr><td colspan="6"><div class="empty-state">还没有 PY 文件</div></td></tr>'; return; }
  body.innerHTML = state.py.map((file) => `
    <tr>
      <td class="primary-cell">${esc(file.name)}</td>
      <td class="secondary">${esc(file.original || file.file)}</td>
      <td>${(file.size / 1024).toFixed(1)} KB</td>
      <td class="secondary">${fmtTime(file.uploaded_at)}</td>
      <td>${(file.sites || []).length ? file.sites.map((site) => `<span class="badge">${esc(site.name)}</span>`).join(' ') : '<span class="hint">未使用</span>'}</td>
      <td class="actions-cell">
        <button class="btn sm" data-py-add="${esc(file.file)}">加入站源</button>
        <button class="btn sm" data-py-rename="${esc(file.file)}">改名</button>
        <button class="icon-btn danger" data-py-del="${esc(file.file)}">🗑</button>
      </td>
    </tr>`).join('');
  $$('[data-py-add]', body).forEach((button) => button.addEventListener('click', async () => {
    try { await api('py-admin-api.php', 'add_site', { file: button.dataset.pyAdd }); await loadPy(); toast('已加入当前线路站源'); } catch (error) { errorToast(error); }
  }));
  $$('[data-py-rename]', body).forEach((button) => button.addEventListener('click', async () => {
    const file = state.py.find((item) => item.file === button.dataset.pyRename);
    const name = prompt('新的显示名称', file ? file.name : '');
    if (!name) return;
    try { await api('py-admin-api.php', 'rename', { file: button.dataset.pyRename, name }); await loadPy(); toast('已改名'); } catch (error) { errorToast(error); }
  }));
  $$('[data-py-del]', body).forEach((button) => button.addEventListener('click', async () => {
    const file = state.py.find((item) => item.file === button.dataset.pyDel);
    const used = (file.sites || []).length;
    if (!confirm(used ? `这个 PY 正被 ${used} 个站点使用，删除时一并删除这些站点？` : '删除这个 PY 文件？')) return;
    try { await api('py-admin-api.php', 'delete', { file: button.dataset.pyDel, with_sites: used > 0 }); await loadPy(); toast('已删除'); } catch (error) { errorToast(error); }
  }));
}
$('#pyUploadForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  const file = $('#pyFile').files[0];
  if (!file) { toast('请选择 PY 文件', 'error'); return; }
  const form = new FormData();
  form.append('action', 'upload');
  form.append('py', file);
  form.append('name', $('#pyName').value.trim());
  form.append('add_site', $('#pyAddSite').checked ? '1' : '0');
  form.append('searchable', $('#pySearchable').checked ? '1' : '0');
  try {
    await api('py-admin-api.php', 'upload', form, { form: true });
    $('#pyFile').value = ''; $('#pyName').value = '';
    await loadPy(); await refreshCounts(); toast('PY 已上传');
  } catch (error) { errorToast(error); }
});

/* ------------------------------------------------------------ 外观 */

async function loadAppearance() {
  const logo = await api('logo-admin-api.php', 'status');
  const walls = await api('wallpaper-admin-api.php', 'status');
  state.logo = logo;
  state.wallpapers = walls.wallpapers || [];
  renderLogo();
  renderWallpapers();
}

function renderLogo() {
  const logo = state.logo.logo;
  $('#logoEnabled').checked = !!(state.logo.enabled);
  $('#logoBox').innerHTML = logo ? `
    <div class="wp-card">
      <img src="${esc(logo.url)}" alt="logo">
      <div class="body">${logo.width} × ${logo.height} · ${(logo.size / 1024).toFixed(1)} KB</div>
      <div class="ops"><button class="btn sm danger" id="delLogoBtn">删除</button></div>
    </div>` : '<div class="empty-state">还没有上传 Logo</div>';
  const del = $('#delLogoBtn');
  if (del) del.addEventListener('click', async () => {
    if (!confirm('删除 Logo？')) return;
    try { await api('logo-admin-api.php', 'delete'); await loadAppearance(); toast('Logo 已删除'); } catch (error) { errorToast(error); }
  });
}
$('#logoForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  const file = $('#logoFile').files[0];
  if (!file) { toast('请选择图片文件', 'error'); return; }
  const form = new FormData();
  form.append('action', 'upload');
  form.append('logo', file);
  try {
    await api('logo-admin-api.php', 'upload', form, { form: true });
    $('#logoFile').value = '';
    await loadAppearance(); toast('Logo 已上传');
  } catch (error) { errorToast(error); }
});
$('#logoEnabled').addEventListener('change', async () => {
  try { await api('logo-admin-api.php', 'toggle', { enabled: $('#logoEnabled').checked }); toast('Logo 状态已更新'); } catch (error) { errorToast(error); }
});

function renderWallpapers() {
  const box = $('#wallpaperBox');
  if (!state.wallpapers.length) { box.innerHTML = '<div class="empty-state">还没有上传壁纸</div>'; return; }
  box.innerHTML = state.wallpapers.map((wall, index) => `
    <div class="wp-card">
      <img src="${esc(wall.url)}" alt="壁纸">
      <div class="body">${wall.width} × ${wall.height} · ${(wall.size / 1024).toFixed(1)} KB ${index === 0 ? '<span class="badge active">默认</span>' : ''}</div>
      <div class="ops">
        <button class="btn sm" data-wp-up="${index}" ${index === 0 ? 'disabled' : ''}>↑</button>
        <button class="btn sm" data-wp-down="${index}" ${index === state.wallpapers.length - 1 ? 'disabled' : ''}>↓</button>
        <button class="btn sm danger" data-wp-del="${esc(wall.filename)}">删除</button>
      </div>
    </div>`).join('');
  $$('[data-wp-up]', box).forEach((button) => button.addEventListener('click', () => moveWallpaper(Number(button.dataset.wpUp), -1)));
  $$('[data-wp-down]', box).forEach((button) => button.addEventListener('click', () => moveWallpaper(Number(button.dataset.wpDown), 1)));
  $$('[data-wp-del]', box).forEach((button) => button.addEventListener('click', async () => {
    if (!confirm('删除这张壁纸？')) return;
    try { await api('wallpaper-admin-api.php', 'delete', { filename: button.dataset.wpDel }); await loadAppearance(); } catch (error) { errorToast(error); }
  }));
}
async function moveWallpaper(index, direction) {
  const files = state.wallpapers.slice();
  const target = index + direction;
  if (target < 0 || target >= files.length) return;
  [files[index], files[target]] = [files[target], files[index]];
  try {
    await api('wallpaper-admin-api.php', 'reorder', { filenames: files.map((item) => item.filename) });
    await loadAppearance(); toast('壁纸顺序已更新');
  } catch (error) { errorToast(error); }
}
$('#wallpaperForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  const files = Array.from($('#wallpaperFile').files || []);
  if (!files.length) { toast('请选择壁纸图片', 'error'); return; }
  const form = new FormData();
  form.append('action', 'upload');
  files.forEach((file) => form.append('wallpapers[]', file));
  try {
    await api('wallpaper-admin-api.php', 'upload', form, { form: true });
    $('#wallpaperFile').value = '';
    await loadAppearance(); toast('壁纸已上传');
  } catch (error) { errorToast(error); }
});

/* ------------------------------------------------------------ 卡号 */

async function loadCards() {
  const result = await api('card-admin-api.php', 'list');
  state.cards = result.cards || [];
  try {
    const calls = await api('card-call-api.php', 'list');
    state.cardCalls = calls.summary || {};
  } catch (e) { state.cardCalls = {}; }
  renderCardFilters();
  renderCards();
  $('#navCards').textContent = state.cards.length;
}
function renderCardFilters() {
  const groups = Array.from(new Set(state.cards.map((card) => card.group).filter(Boolean))).sort();
  const node = $('#cardGroupFilter');
  const current = node.value;
  node.innerHTML = '<option value="">全部分组</option>' + groups.map((group) => `<option value="${esc(group)}">${esc(group)}</option>`).join('');
  node.value = groups.includes(current) ? current : '';
}
function filteredCards() {
  const group = $('#cardGroupFilter').value;
  const keyword = ($('#cardSearch').value || '').trim().toLowerCase();
  return state.cards.filter((card) => {
    if (group && (card.group || '') !== group) return false;
    if (!keyword) return true;
    return [card.card_value, card.label, card.group, cardStatus(card).label].join(' ').toLowerCase().includes(keyword);
  });
}
function cardStatus(card) {
  if (!card.enabled) return { className: 'inactive', label: '已停用' };
  if (card.expires_at && Number(card.expires_at) * 1000 < Date.now()) return { className: 'expired', label: '已过期' };
  return { className: 'active', label: '启用中' };
}
function cardSummaryText(card) {
  const lines = state.lines.filter((line) => (card.main_lines || []).map(String).includes(String(line.id)));
  const groups = card.main_groups || [];
  const lives = card.live_sources || [];
  const extras = [];
  extras.push(card.include_resources ? '资源站已开' : '资源站关闭');
  extras.push(card.include_emby ? 'EMBY 显示' : 'EMBY 隐藏');
  return `${lines.map((line) => esc(line.name)).join(' + ') || '默认线路'}${groups.length ? ' · 分组 ' + groups.length : ''}${lives.length ? ' · 直播 ' + lives.length : ''}<br><span class="hint">${extras.join(' · ')}</span>`;
}
function renderCards() {
  const cards = filteredCards();
  const body = $('#cardBody');
  $('#cardSummary').textContent = `全部 ${state.cards.length} 张${cards.length !== state.cards.length ? ' · 筛选 ' + cards.length : ''}`;
  if (!cards.length) { body.innerHTML = '<tr><td colspan="10"><div class="empty-state">还没有卡号</div></td></tr>'; return; }
  body.innerHTML = cards.map((card) => {
    const status = cardStatus(card);
    return `
    <tr data-id="${card.id}">
      <td><input type="checkbox" data-k-check="${card.id}" ${state.sel.cards.has(card.id) ? 'checked' : ''}></td>
      <td><div class="primary-cell mono">${esc(card.card_value)}</div><div class="hint">${esc(card.token || '')}</div></td>
      <td>${card.group ? `<span class="badge">${esc(card.group)}</span>` : '<span class="hint">未分组</span>'}</td>
      <td style="min-width:200px">${cardSummaryText(card)}</td>
      <td class="secondary">${esc(card.label || '—')}</td>
      <td><span class="badge ${status.className}">${status.label}</span></td>
      <td class="secondary">${card.expires_at ? fmtDate(card.expires_at) : '永久'}</td>
      <td style="min-width:150px"><span class="hint">激活 ${card.activations_used || 0} / ${card.max_activations || '不限'}<br>今日 ${(state.cardCalls[card.id] || {}).daily_total || 0} 次 · 累计 ${(state.cardCalls[card.id] || {}).total || 0} 次</span></td>
      <td class="secondary">IP ${card.ip_count || 0} · 设备 ${card.device_count || 0}<br>上限 ${card.max_devices || 1}</td>
      <td class="actions-cell">
        <button class="btn sm" data-k-edit="${card.id}">编辑</button>
        <button class="btn sm" data-k-calls="${card.id}">调用</button>
        <button class="btn sm" data-k-sub="${card.id}">订阅</button>
        <button class="btn sm" data-k-config="${card.id}">详情</button>
        <button class="icon-btn danger" data-k-del="${card.id}">🗑</button>
      </td>
    </tr>`;
  }).join('');
  $$('[data-k-edit]', body).forEach((button) => button.addEventListener('click', () => openCardDialog(state.cards.find((card) => card.id === button.dataset.kEdit))));
  $$('[data-k-calls]', body).forEach((button) => button.addEventListener('click', () => openCardCalls(button.dataset.kCalls)));
  $$('[data-k-sub]', body).forEach((button) => button.addEventListener('click', async () => {
    const card = state.cards.find((item) => item.id === button.dataset.kSub);
    try {
      const result = await api('card-admin-api.php', 'subscription', { id: card.id });
      copyText(result.subscription_url);
      toast('订阅地址已复制');
    } catch (error) { errorToast(error); }
  }));
  $$('[data-k-config]', body).forEach((button) => button.addEventListener('click', () => showCardConfig(button.dataset.kConfig)));
  $$('[data-k-del]', body).forEach((button) => button.addEventListener('click', async () => {
    if (!confirm('删除这张卡号？')) return;
    try { await api('card-admin-api.php', 'delete', { id: button.dataset.kDel }); await loadCards(); toast('卡号已删除'); } catch (error) { errorToast(error); }
  }));
  $$('[data-k-check]', body).forEach((input) => input.addEventListener('change', () => {
    if (input.checked) state.sel.cards.add(input.dataset.kCheck); else state.sel.cards.delete(input.dataset.kCheck);
    updateSelBadges(); toggleSiteBatch();
  }));
}
$('#cardGroupFilter').addEventListener('change', renderCards);
$('#cardSearch').addEventListener('input', renderCards);
$('#selectAllCards').addEventListener('change', (event) => {
  filteredCards().forEach((card) => { if (event.target.checked) state.sel.cards.add(card.id); else state.sel.cards.delete(card.id); });
  renderCards(); updateSelBadges();
});

function showCardConfig(id) {
  const card = state.cards.find((item) => item.id === id);
  if (!card) return;
  $('#cardConfigTitle').textContent = card.card_value;
  const rows = [
    ['备注', card.label || '—'], ['分组', card.group || '未分组'], ['状态', cardStatus(card).label],
    ['到期时间', card.expires_at ? fmtTime(card.expires_at) : '永久'],
    ['可用线路', (card.main_lines || []).join(', ') || '1'],
    ['线路分组', (card.main_groups || []).length ? card.main_groups.join('、') : '未分组（全部可用）'],
    ['可用直播源', (card.live_sources || []).length ? card.live_sources.map((id) => { const hit = Object.values(state.lineLive).flat().find((s) => String(s.id) === String(id)); return hit ? hit.name : id; }).join('、') : '未指定'],
    ['资源站', card.include_resources ? '已开启' : '已关闭'], ['EMBY', card.include_emby ? '显示' : '隐藏'],
    ['设备上限', card.max_devices || 1], ['今日调用', '—'],
    ['门禁 Token', card.token || '—'],
  ];
  $('#cardConfigBody').innerHTML = rows.map(([key, value]) => `<tr><th>${key}</th><td>${esc(String(value))}</td></tr>`).join('');
  openDialog('cardConfigDialog');
}

async function openCardCalls(id) {
  const card = state.cards.find((item) => item.id === id);
  $('#cardCallTitle').textContent = '卡号调用信息 · ' + (card ? card.card_value : '');
  $('#cardCallBody').innerHTML = '<div class="empty-state">读取中…</div>';
  $('#clearCardCalls').disabled = true;
  $('#clearCardCalls').dataset.id = id;
  openDialog('cardCallDialog');
  try {
    const result = await api('card-call-api.php', 'get', { id });
    $('#clearCardCalls').disabled = false;
    $('#cardCallBody').innerHTML = `
      <div class="stats">
        <div class="stat"><span>今日总调用</span><strong>${result.summary.daily_total || 0}</strong></div>
        <div class="stat"><span>累计调用</span><strong>${result.summary.total || 0}</strong></div>
        <div class="stat"><span>最近调用</span><strong style="font-size:13px">${result.summary.last_at ? fmtTime(result.summary.last_at) : '—'}</strong></div>
      </div>
      <div class="panel"><h3 class="panel-title">已绑定 IP</h3>${(result.bound_ips || []).length ? `<div class="chip-list">${result.bound_ips.map((ip) => `<span class="chip">${esc(ip.ip)}${ip.location ? ' · ' + esc(ip.location) : ''}${ip.is_primary ? ' · 主' : ''} · 设备 ${ip.device_count}</span>`).join('')}</div>` : '<div class="empty-state">暂无绑定 IP</div>'}</div>
      <div class="panel"><h3 class="panel-title">按线路汇总</h3>${(result.lines || []).length ? `<table class="kv"><tbody>${result.lines.map((line) => `<tr><th>${esc(line.name)}</th><td>${line.count} 次 · 最近 ${line.last_at ? fmtTime(line.last_at) : '—'}</td></tr>`).join('')}</tbody></table>` : '<div class="empty-state">暂无调用</div>'}</div>
      <div class="panel"><h3 class="panel-title">最近 50 条</h3>${(result.recent || []).length ? `<div class="table-wrap"><table><thead><tr><th>时间</th><th>IP</th><th>线路</th><th>类型</th></tr></thead><tbody>${result.recent.map((row) => `<tr><td>${fmtTime(row.at)}</td><td>${esc(row.ip || '—')}</td><td>${esc(row.line_name || row.line || '—')}</td><td>${esc(row.type || '—')}</td></tr>`).join('')}</tbody></table></div>` : '<div class="empty-state">暂无调用</div>'}</div>`;
  } catch (error) {
    $('#cardCallBody').innerHTML = '<div class="empty-state">读取失败</div>';
  }
}
$('#clearCardCalls').addEventListener('click', async () => {
  const id = $('#clearCardCalls').dataset.id;
  if (!id || !confirm('清空这张卡号的全部调用记录？')) return;
  try { await api('card-call-api.php', 'clear', { id }); closeDialog('cardCallDialog'); toast('调用记录已清空'); } catch (error) { errorToast(error); }
});

/* 卡号弹窗 */
function pickChips(container, items, selected, onChange) {
  $(container).innerHTML = items.map((item) => `<label class="chip ${selected.includes(String(item.value)) ? 'on' : ''}"><input type="checkbox" value="${esc(String(item.value))}" ${selected.includes(String(item.value)) ? 'checked' : ''}>${esc(item.label)}</label>`).join('') || '<span class="hint">暂无可选项</span>';
  $$(container + ' input').forEach((input) => input.addEventListener('change', () => {
    input.closest('.chip').classList.toggle('on', input.checked);
    if (onChange) onChange();
  }));
}
function chipValues(container) {
  return $$(container + ' input').filter((input) => input.checked).map((input) => input.value);
}

async function openCardDialog(card) {
  await ensureLineMeta();
  state.cardEditing = card || null;
  $('#cardDialogTitle').textContent = card ? '编辑卡号' : '新增卡号';
  $('#cardValueLabel').textContent = card ? '卡号' : '卡号（留空自动生成）';
  $('#cardValue').value = card ? card.card_value : '';
  $('#cardValue').readOnly = !!card;
  $('#cardGroup').value = card ? card.group || '' : '';
  $('#cardLabel').value = card ? card.label || '' : '';
  $('#cardEnabled').checked = card ? !!card.enabled : true;
  $('#cardIncludeResources').checked = card ? !!card.include_resources : false;
  $('#cardIncludeEmby').checked = card ? !!card.include_emby : true;
  $('#cardAllowUnbind').checked = card ? !!card.allow_unbind : true;
  $('#cardMaxDevices').value = card ? card.max_devices || 1 : 1;
  $('#cardMaxCalls').value = card ? card.max_calls ?? 20 : 20;
  $('#cardMaxDeviceCalls').value = card ? card.max_device_calls ?? 0 : 0;
  $('#cardMaxActivations').value = card ? card.max_activations ?? 5 : 5;
  $('#cardActUsed').textContent = (card ? card.activations_used || 0 : 0) + ' 次';
  $('#resetActBtn').hidden = !card;
  $('#resetActBtn').dataset.id = card ? card.id : '';
  pickChips('#pickMainLines', state.lines.map((line) => ({ value: line.id, label: line.name })), card ? (card.main_lines || ['1']) : [String(state.lines[0] ? state.lines[0].id : 1)], () => renderLineConfigs());
  renderCommonChips(card);
  renderResourceChips(card);
  const preset = card ? 'custom' : 'year';
  $('#cardExpiryPreset').value = preset;
  const expires = card && card.expires_at ? toLocalInput(card.expires_at) : toLocalInput(Math.floor(Date.now() / 1000) + 365 * 86400);
  $('#cardExpiry').value = expires;
  $('#cardExpiry').disabled = false;
  renderLineConfigs();
  openDialog('cardDialog');
}
function toLocalInput(ts) {
  const date = new Date(Number(ts) * 1000);
  const p = (n) => String(n).padStart(2, '0');
  return `${date.getFullYear()}-${p(date.getMonth() + 1)}-${p(date.getDate())}T${p(date.getHours())}:${p(date.getMinutes())}`;
}
function expiryFromPreset(preset) {
  if (preset === 'permanent') return 0;
  const map = { '3d': 3, '7d': 7, month: 30, year: 365 };
  return Math.floor(Date.now() / 1000) + (map[preset] || 365) * 86400;
}
$('#cardExpiryPreset').addEventListener('change', () => {
  const preset = $('#cardExpiryPreset').value;
  if (preset === 'custom') { $('#cardExpiry').disabled = false; return; }
  $('#cardExpiry').disabled = preset === 'permanent';
  $('#cardExpiry').value = preset === 'permanent' ? '' : toLocalInput(expiryFromPreset(preset));
});

function renderCommonChips(card) {
  const sites = state.common.sites;
  const selected = card && Array.isArray(card.common_sites) ? card.common_sites.map(String) : sites.map((record) => record.id);
  pickChips('#pickCommonSites', sites.map((record) => ({ value: record.id, label: record.site.name + (record.group ? '（' + record.group + '）' : '') })), selected);
}
function renderResourceChips(card) {
  const groups = Array.from(new Set(state.resources.map((record) => record.group).filter(Boolean)));
  pickChips('#pickResourceGroups', groups.map((group) => ({ value: group, label: group })), card ? card.resource_groups || [] : groups);
}
function renderLineConfigs() {
  const card = state.cardEditing;
  const lines = chipValues('#pickMainLines');
  const box = $('#lineConfigBox');
  const lineGroups = {};
  // 需要按线路拿分组；先用当前线路分组兜底，其他线路的分组在打开时无从得知，交由保存时保留
  box.innerHTML = lines.map((lineId) => {
    const line = state.lines.find((item) => String(item.id) === String(lineId)) || { name: '线路' + lineId };
    const config = card && card.line_configs && card.line_configs[String(lineId)] ? card.line_configs[String(lineId)] : {};
    const selectedGroups = config.main_groups || (card && String(lineId) === '1' ? card.main_groups : []) || [];
    const selectedLives = config.live_sources || (card && String(lineId) === '1' ? card.live_sources : []) || [];
    const groups = state.mainline.groups || [];
    return `
      <div class="panel" style="padding:12px;margin:10px 0">
        <h3 class="panel-title" style="font-size:14px">${esc(line.name)}</h3>
        <div class="field"><label>可用分组</label><div class="chip-list" id="lineGroups-${lineId}">${groups.map((group) => `<label class="chip ${selectedGroups.includes(group) ? 'on' : ''}"><input type="checkbox" value="${esc(group)}" ${selectedGroups.includes(group) ? 'checked' : ''}>${esc(group)}</label>`).join('') || '<span class="hint">该线路还没有分组</span>'}</div></div>
        <div class="field"><label>可用直播源</label><div class="chip-list" id="lineLives-${lineId}">${(state.lineLive[String(lineId)] || []).map((source) => { const on = selectedLives.map(String).includes(String(source.id)) || (!card && !selectedLives.length); return `<label class="chip ${on ? 'on' : ''}"><input type="checkbox" value="${esc(source.id)}" ${on ? 'checked' : ''}>${esc(source.name)}</label>`; }).join('') || '<span class="hint">该线路还没有直播源</span>'}</div></div>
      </div>`;
  }).join('') || '<span class="hint">先选择可用线路</span>';
}

$('#addCardBtn').addEventListener('click', () => openCardDialog(null));
$('#cardForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  const mainLines = chipValues('#pickMainLines');
  if (!mainLines.length) { toast('至少选择一条可用线路', 'error'); return; }
  const lineConfigs = {};
  mainLines.forEach((lineId) => {
    const groups = chipValues('#lineGroups-' + lineId);
    const lives = chipValues('#lineLives-' + lineId);
    lineConfigs[lineId] = { main_groups: groups, live_sources: lives };
    if (lineId === '1') {
      // 主字段同步线路1
    }
  });
  const payload = {
    card_value: $('#cardValue').value.trim().toUpperCase(),
    group: $('#cardGroup').value.trim(),
    label: $('#cardLabel').value.trim(),
    enabled: $('#cardEnabled').checked,
    include_resources: $('#cardIncludeResources').checked,
    include_emby: $('#cardIncludeEmby').checked,
    allow_unbind: $('#cardAllowUnbind').checked,
    max_devices: Number($('#cardMaxDevices').value) || 1,
    max_calls: Number($('#cardMaxCalls').value) || 0,
    max_device_calls: Number($('#cardMaxDeviceCalls').value) || 0,
    max_activations: Number($('#cardMaxActivations').value) || 0,
    main_lines: mainLines,
    line_configs: lineConfigs,
    common_sites: chipValues('#pickCommonSites'),
    resource_groups: chipValues('#pickResourceGroups'),
    main_groups: lineConfigs['1'] ? lineConfigs['1'].main_groups : [],
    live_sources: lineConfigs['1'] ? lineConfigs['1'].live_sources : [],
    expires_at: $('#cardExpiryPreset').value === 'permanent' ? 0 : (Math.floor(new Date($('#cardExpiry').value).getTime() / 1000) || 0),
    expiry_preset: $('#cardExpiryPreset').value,
  };
  try {
    if (state.cardEditing) payload.id = state.cardEditing.id;
    await api('card-admin-api.php', state.cardEditing ? 'update' : 'create', payload);
    closeDialog('cardDialog'); await loadCards(); toast('卡号已保存');
  } catch (error) { errorToast(error); }
});
$('#resetActBtn').addEventListener('click', async () => {
  try { await api('card-admin-api.php', 'reset_activations', { id: $('#resetActBtn').dataset.id }); $('#cardActUsed').textContent = '0 次'; toast('本月生成次数已清零'); } catch (error) { errorToast(error); }
});

/* 批量卡号 */
$('#batchCardBtn').addEventListener('click', () => {
  $('#batchCardText').value = '';
  $('#batchCardPreview').textContent = '等待输入卡号';
  pickChips('#batchMainLines', state.lines.map((line) => ({ value: line.id, label: line.name })), ['1']);
  $('#batchCardGroup').value = '';
  $('#batchExpiryPreset').value = 'year';
  $('#batchExpiry').value = toLocalInput(expiryFromPreset('year'));
  $('#batchExpiry').disabled = false;
  openDialog('batchCardDialog');
});
$('#batchCardText').addEventListener('input', () => {
  const rows = $('#batchCardText').value.split(/\r?\n/).filter((row) => row.trim());
  $('#batchCardPreview').textContent = `已输入 ${rows.length} 行`;
});
$('#batchExpiryPreset').addEventListener('change', () => {
  const preset = $('#batchExpiryPreset').value;
  if (preset === 'custom') { $('#batchExpiry').disabled = false; return; }
  $('#batchExpiry').disabled = preset === 'permanent';
  $('#batchExpiry').value = preset === 'permanent' ? '' : toLocalInput(expiryFromPreset(preset));
});
$('#batchCardForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  const rows = $('#batchCardText').value.split(/\r?\n/).map((row) => row.trim()).filter(Boolean);
  if (!rows.length) { toast('请输入卡号', 'error'); return; }
  const cards = rows.map((row) => {
    const parts = row.split(/[\s,，]+/);
    return { card_value: parts[0].toUpperCase(), label: parts.slice(1).join(' ') };
  });
  const mainLines = chipValues('#batchMainLines');
  const payload = {
    cards,
    group: $('#batchCardGroup').value.trim(),
    main_lines: mainLines,
    enabled: $('#batchEnabled').checked,
    max_devices: Number($('#batchMaxDevices').value) || 1,
    max_calls: Number($('#batchMaxCalls').value) || 0,
    max_device_calls: Number($('#batchMaxDeviceCalls').value) || 0,
    max_activations: Number($('#batchMaxActivations').value) || 0,
    expiry_preset: $('#batchExpiryPreset').value,
    expires_at: $('#batchExpiryPreset').value === 'permanent' ? 0 : (Math.floor(new Date($('#batchExpiry').value).getTime() / 1000) || 0),
  };
  try {
    const result = await api('card-admin-api.php', 'batch_create', payload);
    closeDialog('batchCardDialog'); await loadCards(); toast(`已导入 ${result.created} 张卡号`);
  } catch (error) {
    if (error.payload && error.payload.error === 'card_exists') toast(`第 ${error.payload.row} 行卡号已存在：${error.payload.card_value}`, 'error');
    else errorToast(error);
  }
});

/* 批量管理 */
$('#bulkCardBtn').addEventListener('click', () => {
  $('#bulkCardSummary').textContent = `已选择 ${state.sel.cards.size} 张卡号`;
  $('#bulkEnabledMode').value = 'keep'; $('#bulkGroupMode').value = 'keep'; $('#bulkGroupName').value = ''; $('#bulkGroupName').disabled = true;
  $('#bulkLinesMode').value = 'keep'; $('#bulkResourceMode').value = 'keep';
  $('#bulkExpiryMode').value = 'keep'; $('#bulkExpiry').value = ''; $('#bulkExpiry').disabled = true;
  $('#bulkDevices').value = ''; $('#bulkCalls').value = '';
  pickChips('#bulkMainLines', state.lines.map((line) => ({ value: line.id, label: line.name })), []);
  openDialog('bulkCardDialog');
});
$('#bulkGroupMode').addEventListener('change', () => { $('#bulkGroupName').disabled = $('#bulkGroupMode').value !== 'set'; });
$('#bulkExpiryMode').addEventListener('change', () => { $('#bulkExpiry').disabled = $('#bulkExpiryMode').value !== 'custom'; });
$('#bulkCardForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  const patch = {};
  if ($('#bulkEnabledMode').value !== 'keep') patch.enabled = $('#bulkEnabledMode').value === '1';
  if ($('#bulkGroupMode').value === 'set') patch.group = $('#bulkGroupName').value.trim();
  if ($('#bulkGroupMode').value === 'clear') patch.group = '';
  if ($('#bulkLinesMode').value === 'set') {
    const lines = chipValues('#bulkMainLines');
    if (!lines.length) { toast('请选择要分配的线路', 'error'); return; }
    patch.main_lines = lines;
  }
  if ($('#bulkResourceMode').value !== 'keep') patch.include_resources = $('#bulkResourceMode').value === '1';
  if ($('#bulkExpiryMode').value !== 'keep') {
    patch.expiry_preset = $('#bulkExpiryMode').value;
    patch.expires_at = $('#bulkExpiryMode').value === 'permanent' ? 0 : (Math.floor(new Date($('#bulkExpiry').value).getTime() / 1000) || 0);
  }
  if ($('#bulkDevices').value) { patch.max_devices = Number($('#bulkDevices').value); patch.max_ips = Number($('#bulkDevices').value); }
  if ($('#bulkCalls').value) patch.max_calls = Number($('#bulkCalls').value);
  if (!Object.keys(patch).length) { toast('没有选择要修改的内容', 'error'); return; }
  try {
    await api('card-admin-api.php', 'bulk_update', { ids: Array.from(state.sel.cards), patch });
    closeDialog('bulkCardDialog'); await loadCards(); toast('批量修改已保存');
  } catch (error) { errorToast(error); }
});
$('#bulkDeleteCards').addEventListener('click', async () => {
  if (!confirm(`删除已选的 ${state.sel.cards.size} 张卡号？`)) return;
  try { await api('card-admin-api.php', 'batch_delete', { ids: Array.from(state.sel.cards) }); closeDialog('bulkCardDialog'); await loadCards(); toast('已删除所选卡号'); } catch (error) { errorToast(error); }
});
$('#bulkClearBind').addEventListener('click', async () => {
  if (!confirm('清除所选卡号的 IP 与设备绑定？')) return;
  try { await api('card-admin-api.php', 'batch_clear_binding', { ids: Array.from(state.sel.cards) }); closeDialog('bulkCardDialog'); await loadCards(); toast('绑定已清除'); } catch (error) { errorToast(error); }
});
$('#bulkClearCalls').addEventListener('click', async () => {
  if (!confirm('清空所选卡号的调用记录？')) return;
  try { await api('card-call-api.php', 'clear_batch', { ids: Array.from(state.sel.cards) }); closeDialog('bulkCardDialog'); toast('调用记录已清空'); } catch (error) { errorToast(error); }
});

/* ------------------------------------------------------------ IP 黑名单 */

$('#ipBtn').addEventListener('click', async () => {
  openDialog('ipDialog');
  await loadIpList();
});
async function loadIpList() {
  try {
    const result = await api('ip-blacklist-api.php', 'list');
    $('#ipBody').innerHTML = (result.items || []).map((item) => `
      <tr><td class="mono">${esc(item.pattern || item.ip)}</td><td>${esc(item.scope)}</td><td>${esc(item.source || '后台添加')}</td><td>${fmtTime(item.created_at)}</td><td><button class="icon-btn danger" data-ip-del="${esc(item.ip)}" data-ip-scope="${esc(item.scope)}">🗑</button></td></tr>`).join('') || '<tr><td colspan="5"><div class="empty-state">黑名单为空</div></td></tr>';
    $$('[data-ip-del]', $('#ipBody')).forEach((button) => button.addEventListener('click', async () => {
      try { await api('ip-blacklist-api.php', 'delete', { ip: button.dataset.ipDel, scope: button.dataset.ipScope }); await loadIpList(); toast('已移除'); } catch (error) { errorToast(error); }
    }));
  } catch (error) { errorToast(error); }
}
$('#ipForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  try {
    await api('ip-blacklist-api.php', 'add', { ip: $('#ipInput').value.trim(), scope: $('#ipScope').value });
    $('#ipInput').value = '';
    await loadIpList(); toast('已加入黑名单');
  } catch (error) { errorToast(error); }
});

/* ------------------------------------------------------------ 密码 */

$('#unbindPwBtn').addEventListener('click', async () => {
  try {
    const result = await api('card-admin-api.php', 'unbind_password_status');
    $('#unbindPwState').textContent = result.is_set ? '已设置解绑密码。重新设置会覆盖旧密码。' : '还没有设置解绑密码。';
    $('#unbindPwInput').value = '';
    openDialog('unbindPwDialog');
  } catch (error) { errorToast(error); }
});
$('#unbindPwForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  const value = $('#unbindPwInput').value;
  if (value.length < 4) { toast('密码至少 4 位', 'error'); return; }
  try { await api('card-admin-api.php', 'set_unbind_password', { password: value }); closeDialog('unbindPwDialog'); toast('解绑密码已保存'); } catch (error) { errorToast(error); }
});
$('#clearUnbindPw').addEventListener('click', async () => {
  if (!confirm('清除解绑密码？')) return;
  try { await api('card-admin-api.php', 'set_unbind_password', { password: '' }); closeDialog('unbindPwDialog'); toast('解绑密码已清除'); } catch (error) { errorToast(error); }
});

$('#ownPwBtn').addEventListener('click', () => { $('#ownCurrent').value = ''; $('#ownNew').value = ''; openDialog('ownPwDialog'); });
$('#ownPwForm').addEventListener('submit', async (event) => {
  event.preventDefault();
  try {
    await api('admin-auth.php', 'change_password', { current_password: $('#ownCurrent').value, new_password: $('#ownNew').value });
    closeDialog('ownPwDialog'); toast('密码已修改，请重新登录'); setTimeout(() => showAuth(), 600);
  } catch (error) {
    toast(error.payload && error.payload.error === 'current_password_wrong' ? '当前密码不正确' : '修改失败', 'error');
  }
});

$('#logoutBtn').addEventListener('click', async () => {
  try { await api('admin-auth.php', 'logout'); } catch (e) { /* ignore */ }
  showAuthCard('loginForm');
  toast('已退出登录');
});

/* ------------------------------------------------------------ 启动 */

async function refreshCounts() {
  try {
    const result = await api('main-line-admin-api.php', 'lines');
    state.lines = result.lines || [];
    const line = state.lines.find((item) => String(item.id) === state.line);
    if (line) {
      $('#navCards').textContent = line.cards;
      $('#navMainLine').textContent = line.counts.common + line.counts.api + line.counts.emby + line.counts.resource;
$('#navCommon').textContent = line.counts.common;
      $('#navResource').textContent = line.counts.resource;
      $('#navApi').textContent = line.counts.api;
      $('#navLines').textContent = line.counts.emby;
      $('#navLive').textContent = line.counts.live;
    }
  } catch (e) { /* ignore */ }
}

/* ------------------------------------------------------------ 激活码 */
$('#genCodesBtn').addEventListener('click', () => {
  $('#codesCount').value = 5;
  $('#codesOutput').value = '';
  openDialog('codesDialog');
});
$('#genCodesDo').addEventListener('click', async () => {
  const count = Math.max(1, Math.min(50, Number($('#codesCount').value) || 5));
  try {
    const result = await api('admin-auth.php', 'gen_codes', { count });
    $('#codesOutput').value = (result.codes || []).join('\n');
    toast('已生成 ' + ($('#codesOutput').value ? $('#codesOutput').value.split('\n').length : 0) + ' 个激活码');
  } catch (error) { errorToast(error); }
});
$('#copyCodesBtn').addEventListener('click', () => {
  if (!$('#codesOutput').value) { toast('还没有生成', 'error'); return; }
  copyText($('#codesOutput').value);
});

bootAuth();



