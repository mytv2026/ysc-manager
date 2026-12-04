<?php
require __DIR__ . '/_boot.php';
$admins = store_read('admins', ['items' => []]);
$installed = !empty($admins['items']);
$base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
?><!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#2563eb">
<link rel="manifest" href="manifest.json">
<link rel="apple-touch-icon" href="assets/icon-180.png">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<meta name="apple-mobile-web-app-title" content="影视仓">

<meta name="color-scheme" content="light">
<title>影视仓管理台</title>
<link rel="stylesheet" href="assets/app.css">
</head>
<body>

<!-- ================= 登录 / 初始化 ================= -->
<section class="auth-screen" id="authScreen">
  <form class="login-card" id="setupForm" <?= $installed ? 'hidden' : '' ?>>
    <div class="login-mark">⚙</div>
    <h1>初始化管理台</h1>
    <p class="sub">第一次使用，请设置站长账号</p>
    <div class="field"><label for="setupName">昵称</label><input id="setupName" maxlength="40" value="站长"></div>
    <div class="field"><label for="setupUser">管理用户名</label><input id="setupUser" maxlength="32" placeholder="3-32 位字母、数字" autocomplete="username"></div>
    <div class="field"><label for="setupPass">管理密码</label><input id="setupPass" type="password" minlength="6" maxlength="128" placeholder="至少 6 位" autocomplete="new-password"></div>
    <button class="login-submit btn primary" type="submit">创建并进入</button>
    <p class="login-status" id="setupStatus"></p>
    <p class="login-note">数据保存在本站 data 目录，请定期备份</p>
  </form>

  <form class="login-card" id="loginForm" <?= $installed ? '' : 'hidden' ?>>
    <div class="login-mark">🛡</div>
    <h1>管理登录</h1>
    <p class="sub">输入管理账号和密码后进入后台</p>
    <div class="field"><label for="loginUser">用户名</label><input id="loginUser" maxlength="64" autocomplete="username" placeholder="管理用户名"></div>
    <div class="field"><label for="loginPass">管理密码</label><input id="loginPass" type="password" autocomplete="current-password" placeholder="输入管理密码"></div>
    <button class="login-submit btn primary" type="submit">登录系统</button>
    <p class="login-status" id="loginStatus"></p>
    <p class="login-note">连续 3 次验证失败将锁定当前 IP 24 小时</p>
    <p class="login-switch">还没有账号？<a href="#" id="toRegister">注册</a></p>
  </form>

  <form class="login-card" id="registerForm" hidden>
    <div class="login-mark">👤</div>
    <h1>注册账号</h1>
    <p class="sub">注册后需要输入激活码才能使用后台</p>
    <div class="field"><label for="regName">昵称</label><input id="regName" maxlength="40"></div>
    <div class="field"><label for="regUser">用户名</label><input id="regUser" maxlength="32" pattern="[A-Za-z0-9_.-]{3,32}" autocomplete="username"></div>
    <div class="field"><label for="regPass">密码</label><input id="regPass" type="password" minlength="6" maxlength="128"></div>
    <div class="field"><label for="regPass2">确认密码</label><input id="regPass2" type="password" minlength="6" maxlength="128"></div>
    <button class="login-submit btn primary" type="submit">注册</button>
    <p class="login-status" id="regStatus"></p>
    <p class="login-switch">已有账号？<a href="#" id="toLogin">登录</a></p>
  </form>

  <form class="login-card" id="activateForm" hidden>
    <div class="login-mark">🔑</div>
    <h1 id="activateTitle">激活账号</h1>
    <p class="sub" id="activateText">输入激活码后即可使用后台</p>
    <div class="field"><label for="activateCode">激活码</label><input id="activateCode" maxlength="64" autocomplete="off" placeholder="XXXX-XXXX-XXXX"></div>
    <button class="login-submit btn primary" type="submit">激活</button>
    <p class="login-status" id="activateStatus"></p>
    <p class="login-switch"><a href="#" id="activateLogout">退出登录</a></p>
  </form>
</section>

<!-- ================= 主界面 ================= -->
<div class="app-shell" id="appShell" hidden>
  <header class="topbar">
    <div class="brand">
      <div class="brand-icon">📺</div>
      <div>
        <h1>影视仓管理台</h1>
        <p id="appStatus">已登录</p>
      </div>
    </div>
    <div class="top-actions">
      <a class="btn" href="activate.php" target="_blank" rel="noopener">订阅激活页</a>
      <span class="badge" id="identityBadge" hidden></span>
      <button class="btn" id="genCodesBtn" type="button">生成激活码</button>
      <button class="btn" id="ownPwBtn" type="button">修改密码</button>
      <button class="btn" id="logoutBtn" type="button">退出</button>
    </div>
  </header>

  <div class="page-layout">
    <aside class="sidebar">
      <nav class="nav-groups">
        <button class="nav-group" data-group="user" type="button">用户</button>
        <button class="nav-group on" data-group="warehouse" type="button">影视仓订阅</button>
      </nav>
      <nav class="nav-stack" id="navStack">
        <button class="nav-link" data-view="cards" data-group="user" type="button">用户管理<span class="nav-count" id="navCards">0</span></button>
        <button class="nav-link" data-view="line-select" data-group="warehouse" type="button">选择线路</button>
        <button class="nav-link" data-view="main-line" data-group="warehouse" type="button">站源列表<span class="nav-count" id="navMainLine">0</span></button>
        <button class="nav-link" data-view="common-sites" data-group="warehouse" type="button">普通接口<span class="nav-count" id="navCommon">0</span></button>
        <button class="nav-link" data-view="resource-sites" data-group="warehouse" type="button">资源站配置<span class="nav-count" id="navResource">0</span></button>
        <button class="nav-link" data-view="api-sites" data-group="warehouse" type="button">线路导入<span class="nav-count" id="navApi">0</span></button>
        <button class="nav-link" data-view="lines" data-group="warehouse" type="button">EMBY管理<span class="nav-count" id="navLines">0</span></button>
        <button class="nav-link" data-view="live-sources" data-group="warehouse" type="button">直播管理<span class="nav-count" id="navLive">0</span></button>
        <button class="nav-link" data-view="jars" data-group="warehouse" type="button">JAR 管理<span class="nav-count" id="navJars">0</span></button>
        <button class="nav-link" data-view="py" data-group="warehouse" type="button">PY 管理<span class="nav-count" id="navPy">0</span></button>
        <button class="nav-link" data-view="wallpaper" data-group="warehouse" type="button">订阅壁纸</button>
      </nav>
    </aside>

    <main class="content">
      <div class="banner" id="lineBanner" hidden>
        <span>当前线路</span><strong id="lineBannerName">线路1</strong>
        <span class="hint">这里的修改只影响这条线路</span>
        <button class="btn sm" id="switchLineBtn" type="button">切换线路</button>
      </div>

      <!-- 选择线路 -->
      <section class="view" id="view-line-select" hidden>
        <div class="view-head">
          <div class="view-title">
            <h2>选择线路</h2>
            <p>每条线路都是独立的：普通接口、资源站、线路导入、EMBY、直播源、JAR、解析、订阅外观、分组、顺序、启用停用都单独保存，互不影响。各菜单里勾选后可“复制到线路”。</p>
          </div>
        </div>
        <form class="add-line-form" id="addLineForm">
          <input id="addLineName" maxlength="30" placeholder="新线路名称" required>
          <button class="btn primary" type="submit">新建线路</button>
        </form>
        <div class="line-grid" id="lineGrid"></div>
      </section>

      <!-- 站源列表 -->
      <section class="view" id="view-main-line" hidden>
        <div class="view-head">
          <div class="view-title">
            <h2>站源列表</h2>
            <p>当前线路最终下发给用户的站源列表。拖动或用箭头调整顺序后点“保存排序”，用这条线路的订阅都按这个顺序输出。</p>
          </div>
          <div class="row-actions">
            <button class="btn" id="openLineJsonBtn" type="button">查看 JSON 订阅</button>
            <button class="btn" id="openGroupsBtn" type="button">分组管理</button>
            <button class="btn" id="openSubOrderBtn" type="button">输出顺序</button>
            <button class="btn" id="openLinesBtn" type="button">线路管理</button>
            <button class="btn primary" id="saveMainOrderBtn" type="button" disabled>保存排序</button>
          </div>
        </div>
        <div class="filter-bar">
          <span class="badge" id="mainLineCount">共 0 个站源</span>
          <span class="badge" id="mainLineOrderState">默认顺序</span>
          <select id="filterSection"><option value="">全部来源</option><option value="common">普通接口</option><option value="apis">线路导入</option><option value="lines">EMBY</option><option value="resources">资源站</option></select>
          <select id="filterGroup"><option value="">全部分组</option><option value="__none__">未分组</option></select>
          <select id="filterStatus"><option value="">全部状态</option><option value="on">启用</option><option value="off">停用</option></select>
          <span class="badge" id="selCount" hidden>已选 0 个</span>
        </div>
        <div class="table-wrap">
          <table>
            <thead><tr><th class="select-cell"><input type="checkbox" id="selectAllSites"></th><th>序号</th><th>状态</th><th>名称</th><th>Key</th><th>分组</th><th>来源</th><th>类型</th><th>接口</th><th>操作</th></tr></thead>
            <tbody id="mainLineBody"></tbody>
          </table>
        </div>
      </section>

      <!-- EMBY 管理 -->
      <section class="view" id="view-lines" hidden>
        <div class="view-head">
          <div class="view-title">
            <h2>EMBY管理</h2>
            <p>真实 Emby 凭据只保存在服务器私有配置中。访问方式选“服务器转发”时，订阅里不会出现上游地址和密码。</p>
          </div>
          <div class="row-actions">
            <button class="btn" id="pasteLineBtn" type="button">一键粘贴</button>
            <button class="btn" id="batchLineBtn" type="button">JSON 批量导入</button>
            <button class="btn primary" id="addLineEmbyBtn" type="button">新增线路</button>
          </div>
        </div>
        <div class="filter-bar">
          <label class="hint" for="lineGroupFilter">分组筛选</label>
          <select id="lineGroupFilter"><option value="">全部分组</option></select>
          <span class="badge" id="lineGroupSummary">全部 0 条</span>
          <span class="badge" id="lineSelCount" hidden>已选 0 条</span>
          <select id="lineSortMode">
            <option value="custom">自定义顺序</option>
            <option value="date_desc">日期从新到旧</option>
            <option value="date_asc">日期从旧到新</option>
            <option value="name_asc">名称 A-Z</option>
            <option value="name_desc">名称 Z-A</option>
            <option value="address_asc">地址 A-Z</option>
            <option value="address_desc">地址 Z-A</option>
          </select>
          <button class="btn" id="dupNumberBtn" type="button" disabled>重复名称编号</button>
          <button class="btn" id="bulkEditEmbyBtn" type="button" disabled>批量修改</button>
          <button class="btn" id="copyEmbyBtn" type="button" disabled>复制到线路</button>
          <button class="btn primary" id="saveEmbyTableBtn" type="button" disabled>保存表格</button>
        </div>
        <div class="table-wrap">
          <table>
            <thead><tr><th class="select-cell"><input type="checkbox" id="selectAllEmby"></th><th>序号</th><th>添加日期</th><th>线路分组</th><th>名称</th><th>访问方式</th><th>协议</th><th>地址</th><th>端口</th><th>用户名</th><th>密码</th><th>操作</th></tr></thead>
            <tbody id="embyBody"></tbody>
          </table>
        </div>
        <p class="help">小提示：表格里可以直接改，改完点“保存表格”一次性提交；密码允许为空。</p>
      </section>

      <!-- 普通接口 -->
      <section class="view" id="view-common-sites" hidden>
        <div class="view-head">
          <div class="view-title">
            <h2>普通接口</h2>
            <p>启用后会加入每张卡号生成的专属订阅 JSON；这里不保存 Emby 凭据。</p>
          </div>
          <div class="row-actions">
            <button class="btn" id="saveCommonOrderBtn" type="button">保存排序</button>
            <button class="btn" id="enableCommonBtn" type="button" disabled>批量启用</button>
            <button class="btn" id="disableCommonBtn" type="button" disabled>批量停用</button>
            <button class="btn danger" id="deleteCommonBtn" type="button" disabled>批量删除</button>
            <button class="btn" id="copyCommonBtn" type="button" disabled>复制到线路</button>
            <button class="btn" id="batchCommonBtn" type="button">JSON 批量导入</button>
            <button class="btn primary" id="addCommonBtn" type="button">新增普通接口</button>
          </div>
        </div>
        <div class="panel">
          <h3 class="panel-title">统一解析地址（按顺序依次尝试）</h3>
          <div class="parse-list" id="parseList"></div>
          <div class="row-actions" style="margin-top:10px">
            <button class="btn" id="addParseBtn" type="button">新增解析</button>
            <button class="btn primary" id="saveParseBtn" type="button">保存解析配置</button>
          </div>
          <p class="help">站源开启解析后，专属订阅只下发受卡号 Token 保护的解析路由；播放失败会按启用解析的排序依次切换。</p>
        </div>
        <div class="filter-bar"><span class="badge" id="commonSelCount" hidden>已选 0 个</span><span class="badge" id="commonOrderState" hidden>顺序已修改</span></div>
        <div class="table-wrap">
          <table>
            <thead><tr><th class="select-cell"><input type="checkbox" id="selectAllCommon"></th><th>序号</th><th>名称</th><th>分组</th><th>Key</th><th>API</th><th>JAR</th><th>解析</th><th>状态</th><th>更新时间</th><th>操作</th></tr></thead>
            <tbody id="commonBody"></tbody>
          </table>
        </div>
      </section>

      <!-- 资源站 -->
      <section class="view" id="view-resource-sites" hidden>
        <div class="view-head">
          <div class="view-title">
            <h2>资源站配置</h2>
            <p>仅向已开启资源站权限的卡号下发；资源站 API 使用 type 1 格式。</p>
          </div>
          <div class="row-actions">
            <button class="btn" id="saveResourceOrderBtn" type="button">保存排序</button>
            <button class="btn" id="enableResourceBtn" type="button" disabled>批量启用</button>
            <button class="btn" id="disableResourceBtn" type="button" disabled>批量停用</button>
            <button class="btn danger" id="deleteResourceBtn" type="button" disabled>批量删除</button>
            <button class="btn" id="copyResourceBtn" type="button" disabled>复制到线路</button>
            <button class="btn" id="batchResourceBtn" type="button">JSON 批量导入</button>
            <button class="btn primary" id="addResourceBtn" type="button">新增资源站</button>
          </div>
        </div>
        <div class="filter-bar"><span class="badge" id="resourceSelCount" hidden>已选 0 个</span></div>
        <div class="table-wrap">
          <table>
            <thead><tr><th class="select-cell"><input type="checkbox" id="selectAllResource"></th><th>序号</th><th>名称</th><th>分组</th><th>Key</th><th>API</th><th>状态</th><th>更新时间</th><th>操作</th></tr></thead>
            <tbody id="resourceBody"></tbody>
          </table>
        </div>
      </section>

      <!-- 线路导入 -->
      <section class="view" id="view-api-sites" hidden>
        <div class="view-head">
          <div class="view-title">
            <h2>线路导入</h2>
            <p>填写上游 TVBox / 影视仓配置地址，选择其中的站源加入当前线路；随时可手动同步上游。</p>
          </div>
          <div class="row-actions">
            <button class="btn" id="enableApiBtn" type="button" disabled>批量启用</button>
            <button class="btn" id="disableApiBtn" type="button" disabled>批量停用</button>
            <button class="btn danger" id="deleteApiBtn" type="button" disabled>批量删除</button>
            <button class="btn" id="copyApiBtn" type="button" disabled>复制到线路</button>
            <button class="btn primary" id="addApiBtn" type="button">导入线路</button>
          </div>
        </div>
        <div class="filter-bar"><span class="badge" id="apiSelCount" hidden>已选 0 个</span></div>
        <div class="table-wrap">
          <table>
            <thead><tr><th class="select-cell"><input type="checkbox" id="selectAllApi"></th><th>序号</th><th>名称</th><th>已选站源</th><th>上游配置地址</th><th>状态</th><th>上次同步</th><th>操作</th></tr></thead>
            <tbody id="apiBody"></tbody>
          </table>
        </div>
      </section>

      <!-- 直播 -->
      <section class="view" id="view-live-sources" hidden>
        <div class="view-head">
          <div class="view-title">
            <h2>直播管理</h2>
            <p>添加 M3U 地址后，可按频道勾选与分组排序，生成带密码的整理版地址；也支持手工编辑最终 M3U。</p>
          </div>
          <div class="row-actions">
            <button class="btn" id="enableLiveBtn" type="button" disabled>批量启用</button>
            <button class="btn" id="disableLiveBtn" type="button" disabled>批量停用</button>
            <button class="btn danger" id="deleteLiveBtn" type="button" disabled>批量删除</button>
            <button class="btn" id="copyLiveBtn" type="button" disabled>复制到线路</button>
            <button class="btn" id="saveLiveOrderBtn" type="button" disabled>保存排序</button>
            <button class="btn primary" id="addLiveBtn" type="button">新增直播源</button>
          </div>
        </div>
        <div class="filter-bar"><span class="badge" id="liveSelCount" hidden>已选 0 个</span></div>
        <div class="table-wrap">
          <table>
            <thead><tr><th class="select-cell"><input type="checkbox" id="selectAllLive"></th><th>序号</th><th>名称</th><th>M3U 地址</th><th>状态</th><th>设备数</th><th>更新时间</th><th>操作</th></tr></thead>
            <tbody id="liveBody"></tbody>
          </table>
        </div>
      </section>

      <!-- JAR -->
      <section class="view" id="view-jars" hidden>
        <div class="view-head">
          <div class="view-title">
            <h2>JAR 管理</h2>
            <p>上传 JAR 文件或填写 JAR 地址，再分别选择“线路 JAR”和“全局 JAR”。切换后新拉取的订阅立即生效。</p>
          </div>
        </div>
        <div class="panel">
          <div class="row-actions" style="gap:22px">
            <div class="stat" style="flex:1"><span>线路 JAR</span><strong id="jarActiveLine">未启用</strong></div>
            <div class="stat" style="flex:1"><span>全局 JAR</span><strong id="jarActiveGlobal">未启用</strong></div>
          </div>
        </div>
        <div class="panel">
          <h3 class="panel-title">上传 JAR 文件</h3>
          <form id="jarUploadForm">
            <div class="form-grid">
              <div class="field"><label for="jarFile">JAR 文件</label><input id="jarFile" type="file" accept=".jar"></div>
              <div class="field"><label for="jarName">名称（可选）</label><input id="jarName" maxlength="60" placeholder="默认用文件名"></div>
            </div>
            <button class="btn primary" type="submit">上传</button>
            <p class="help">仅限 .jar，最大 64MB；相同文件不会重复保存。</p>
          </form>
          <h3 class="section-title">填写 JAR 地址</h3>
          <form id="jarUrlForm">
            <div class="form-grid">
              <div class="field"><label for="jarUrl">JAR 地址</label><input id="jarUrl" maxlength="540" placeholder="https://…/spider.jar 或 …/spider.jar;md5;32位MD5"></div>
              <div class="field"><label for="jarUrlName">名称（可选）</label><input id="jarUrlName" maxlength="60"></div>
            </div>
            <button class="btn primary" type="submit">添加地址</button>
          </form>
        </div>
        <div class="filter-bar"><span class="badge" id="jarSelCount" hidden>已选 0 个</span><button class="btn" id="copyJarBtn" type="button" disabled>复制到线路</button></div>
        <div class="table-wrap">
          <table>
            <thead><tr><th class="select-cell"><input type="checkbox" id="selectAllJars"></th><th>名称</th><th>来源</th><th>文件 / 地址</th><th>大小</th><th>MD5</th><th>添加时间</th><th>使用中</th><th>操作</th></tr></thead>
            <tbody id="jarBody"></tbody>
          </table>
        </div>
      </section>

      <!-- PY -->
      <section class="view" id="view-py" hidden>
        <div class="view-head">
          <div class="view-title">
            <h2>PY 管理</h2>
            <p>上传影视仓 Python 爬虫（.py）。上传后可加入当前线路的站源；删除站源时 PY 文件不会删除，在这里自行删除。</p>
          </div>
        </div>
        <div class="panel">
          <h3 class="panel-title">上传 PY 文件</h3>
          <form id="pyUploadForm">
            <div class="form-grid">
              <div class="field"><label for="pyFile">PY 文件</label><input id="pyFile" type="file" accept=".py"></div>
              <div class="field"><label for="pyName">名称</label><input id="pyName" maxlength="160" placeholder="留空使用文件名"></div>
              <div class="field"><label class="check-row"><input id="pyAddSite" type="checkbox" checked>上传后加入当前线路的站源</label></div>
              <div class="field"><label class="check-row"><input id="pySearchable" type="checkbox" checked>参与影视仓搜索</label></div>
            </div>
            <button class="btn primary" type="submit">上传</button>
            <p class="help">必须是包含 Spider 类的 UTF-8 文件，最大 16MB。</p>
          </form>
        </div>
        <div class="table-wrap">
          <table>
            <thead><tr><th>名称</th><th>文件</th><th>大小</th><th>上传时间</th><th>使用中的站点</th><th>操作</th></tr></thead>
            <tbody id="pyBody"></tbody>
          </table>
        </div>
      </section>

      <!-- 外观 -->
      <section class="view" id="view-wallpaper" hidden>
        <div class="view-head">
          <div class="view-title">
            <h2>订阅外观</h2>
            <p>管理订阅 Logo 与轮换壁纸；只有启用 Logo 后，订阅接口才会写入 logo 字段。</p>
          </div>
        </div>
        <div class="panel">
          <h3 class="panel-title">订阅 Logo</h3>
          <form id="logoForm">
            <div class="form-grid">
              <div class="field"><label for="logoFile">Logo 文件</label><input id="logoFile" type="file" accept="image/gif,image/jpeg,image/png,image/webp"></div>
              <div class="field"><label class="check-row"><input id="logoEnabled" type="checkbox">启用订阅 Logo</label></div>
            </div>
            <button class="btn primary" type="submit">上传 Logo</button>
            <p class="help">支持 GIF / JPG / PNG / WebP，最大 10MB。</p>
          </form>
          <div class="wallpaper-grid" id="logoBox" style="margin-top:12px"></div>
        </div>
        <div class="panel">
          <h3 class="panel-title">轮换壁纸</h3>
          <form id="wallpaperForm">
            <div class="form-grid">
              <div class="field wide"><label for="wallpaperFile">壁纸图片（可多选）</label><input id="wallpaperFile" type="file" accept="image/jpeg,image/png,image/webp" multiple></div>
            </div>
            <button class="btn primary" type="submit">上传壁纸</button>
            <p class="help">每张最大 10MB，最多 20 张；第一张为默认壁纸。</p>
          </form>
          <div class="wallpaper-grid" id="wallpaperBox" style="margin-top:12px"></div>
        </div>
      </section>

      <!-- 用户管理 -->
      <section class="view" id="view-cards" hidden>
        <div class="view-head">
          <div class="view-title">
            <h2>用户管理</h2>
            <p>每个用户对应一个卡号，用于激活影视仓订阅。卡号、状态、到期时间与使用限制均在此维护。</p>
          </div>
          <div class="row-actions">
            <button class="btn" id="unbindPwBtn" type="button">解绑密码</button>
            <button class="btn" id="ipBtn" type="button">IP 黑名单</button>
            <button class="btn" id="bulkCardBtn" type="button" disabled>批量管理</button>
            <button class="btn" id="batchCardBtn" type="button">批量导入</button>
            <button class="btn primary" id="addCardBtn" type="button">新增卡号</button>
          </div>
        </div>
        <div class="filter-bar">
          <select id="cardGroupFilter"><option value="">全部分组</option></select>
          <span class="badge" id="cardSummary">全部 0 张</span>
          <input id="cardSearch" type="search" placeholder="查询卡号、分组、备注或状态" style="min-width:240px">
          <span class="badge" id="cardSelCount" hidden>已选 0 张</span>
        </div>
        <div class="table-wrap">
          <table>
            <thead><tr><th class="select-cell"><input type="checkbox" id="selectAllCards"></th><th>卡号</th><th>分组</th><th>配置详情</th><th>备注</th><th>状态</th><th>到期时间</th><th>使用情况</th><th>绑定信息</th><th>操作</th></tr></thead>
            <tbody id="cardBody"></tbody>
          </table>
        </div>
      </section>
    </main>
  </div>
</div>

<!-- ================= 弹窗 ================= -->

<dialog id="lineDialog">
  <form id="lineForm">
    <div class="dialog-head"><h2 class="dialog-title" id="lineDialogTitle">新增线路</h2><button class="icon-btn" type="button" data-close="lineDialog">✕</button></div>
    <div class="dialog-body">
      <p class="notice">密码允许为空；保存空值会清空原密码。</p>
      <div class="field"><label for="pasteText">粘贴线路信息（可选）</label><textarea id="pasteText" style="min-height:70px" placeholder="协议: HTTPS&#10;地址: emby.example.com&#10;端口: 8096&#10;用户名: user&#10;密码: pass"></textarea><button class="btn" id="parsePasteBtn" type="button">解析并填入</button></div>
      <div class="form-grid">
        <div class="field"><label for="lineName">线路名称</label><input id="lineName" required maxlength="80"></div>
        <div class="field"><label for="lineKey">线路 Key（自动生成）</label><input id="lineKey" required readonly></div>
        <div class="field"><label for="lineGroup">线路分组</label><input id="lineGroup" maxlength="60" placeholder="未分组"></div>
        <div class="field"><label for="lineRoute">访问方式</label><select id="lineRoute"><option value="direct">直连上游</option><option value="proxy">服务器转发</option></select></div>
        <div class="field wide"><label for="lineServer">真实 Emby 服务器</label><input id="lineServer" required placeholder="https://emby.example.com"></div>
        <div class="field"><label for="lineUser">真实用户名</label><input id="lineUser" required maxlength="200"></div>
        <div class="field"><label for="linePass">真实密码</label><input id="linePass" type="password" maxlength="500"></div>
      </div>
    </div>
    <div class="dialog-foot"><button class="btn" type="button" data-close="lineDialog">取消</button><button class="btn primary" type="submit">保存线路</button></div>
  </form>
</dialog>

<dialog id="batchLineDialog">
  <form id="batchLineForm">
    <div class="dialog-head"><h2 class="dialog-title">JSON 批量导入线路</h2><button class="icon-btn" type="button" data-close="batchLineDialog">✕</button></div>
    <div class="dialog-body">
      <p class="notice">支持单个 JSON 对象或对象数组，单次最多 200 条。</p>
      <div class="form-grid">
        <div class="field"><label for="batchLineGroup">默认线路分组</label><input id="batchLineGroup" maxlength="60"></div>
        <div class="field"><label for="batchLineRoute">默认访问方式</label><select id="batchLineRoute"><option value="direct">直连上游</option><option value="proxy">服务器转发</option></select></div>
      </div>
      <div class="field"><label for="batchLineJson">线路 JSON</label><textarea class="json-editor" id="batchLineJson" required spellcheck="false" placeholder='[{"name":"线路A","address":"1.2.3.4","port":"8096","username":"u","password":"p"}]'></textarea></div>
      <label class="check-row"><input id="batchLineOverwrite" type="checkbox">覆盖相同 Key 的已有线路</label>
    </div>
    <div class="dialog-foot"><button class="btn" type="button" data-close="batchLineDialog">取消</button><button class="btn primary" type="submit">开始导入</button></div>
  </form>
</dialog>

<dialog id="bulkEmbyDialog">
  <form id="bulkEmbyForm">
    <div class="dialog-head"><h2 class="dialog-title">批量修改线路</h2><button class="icon-btn" type="button" data-close="bulkEmbyDialog">✕</button></div>
    <div class="dialog-body">
      <p class="notice" id="bulkEmbySummary">将修改已选线路</p>
      <div class="form-grid">
        <div class="field"><label class="check-row"><input id="bulkUseDate" type="checkbox">修改添加日期</label><input id="bulkDate" maxlength="5" placeholder="MM-DD" disabled></div>
        <div class="field"><label class="check-row"><input id="bulkUseGroup" type="checkbox">修改分组</label><input id="bulkGroup" maxlength="60" disabled></div>
        <div class="field"><label class="check-row"><input id="bulkUseName" type="checkbox">修改名称</label><input id="bulkName" maxlength="80" disabled></div>
        <div class="field"><label class="check-row"><input id="bulkUseRoute" type="checkbox">修改访问方式</label><select id="bulkRoute" disabled><option value="direct">直连上游</option><option value="proxy">服务器转发</option></select></div>
      </div>
    </div>
    <div class="dialog-foot"><button class="btn danger" id="bulkDeleteEmby" type="button">删除所选</button><button class="btn" type="button" data-close="bulkEmbyDialog">取消</button><button class="btn primary" type="submit">应用修改</button></div>
  </form>
</dialog>

<dialog id="siteDialog">
  <form id="siteForm">
    <div class="dialog-head"><h2 class="dialog-title" id="siteDialogTitle">新增普通接口</h2><button class="icon-btn" type="button" data-close="siteDialog">✕</button></div>
    <div class="dialog-body">
      <p class="notice" id="siteDialogNotice">粘贴完整站点 JSON。保存后 Key 不可修改。</p>
      <label class="check-row"><input id="siteEnabled" type="checkbox" checked>启用并加入新生成的订阅</label>
      <div class="field"><label for="siteGroup">分组</label><input id="siteGroup" maxlength="60" placeholder="留空为未分组"><small>分了组后，只有在卡号里授权了该分组的卡才能使用。</small></div>
      <div class="field" id="siteParseField"><label class="check-row"><input id="siteParse" type="checkbox">为此站源启用统一解析地址</label></div>
      <div class="field"><label for="siteJson">站点 JSON</label><textarea class="json-editor" id="siteJson" required spellcheck="false" placeholder='{"key":"demo","name":"示例","type":3,"api":"csp_Demo"}'></textarea></div>
    </div>
    <div class="dialog-foot"><button class="btn" type="button" data-close="siteDialog">取消</button><button class="btn primary" type="submit">保存接口</button></div>
  </form>
</dialog>

<dialog id="batchSiteDialog">
  <form id="batchSiteForm">
    <div class="dialog-head"><h2 class="dialog-title" id="batchSiteTitle">JSON 批量导入普通接口</h2><button class="icon-btn" type="button" data-close="batchSiteDialog">✕</button></div>
    <div class="dialog-body">
      <p class="notice">支持单个站点 JSON 或 JSON 数组，最多 200 条；重复 Key 会单独报告，不会覆盖已有数据。</p>
      <label class="check-row"><input id="batchSiteEnabled" type="checkbox" checked>启用并加入新生成的订阅</label>
      <div class="field"><label for="batchSiteGroup">分组</label><input id="batchSiteGroup" maxlength="60"></div>
      <div class="field"><label for="batchSiteJson">站点 JSON</label><textarea class="json-editor" id="batchSiteJson" required spellcheck="false"></textarea></div>
      <div class="hint" id="batchSiteResult"></div>
    </div>
    <div class="dialog-foot"><button class="btn" type="button" data-close="batchSiteDialog">取消</button><button class="btn primary" type="submit">开始导入</button></div>
  </form>
</dialog>

<dialog id="apiDialog">
  <form id="apiForm">
    <div class="dialog-head"><h2 class="dialog-title" id="apiDialogTitle">导入线路</h2><button class="icon-btn" type="button" data-close="apiDialog">✕</button></div>
    <div class="dialog-body">
      <p class="notice">保存后打开站源列表，勾选要导入的站源。</p>
      <label class="check-row"><input id="apiEnabled" type="checkbox" checked>启用，把选中的站源加入当前线路</label>
      <div class="field"><label for="apiName">线路名称</label><input id="apiName" maxlength="160" required></div>
      <div class="field"><label for="apiUrl">上游配置地址</label><input id="apiUrl" maxlength="500" required placeholder="https://…/api.json 或 地址;pk;密钥"><small>支持 JSON、base64 编码配置。</small></div>
    </div>
    <div class="dialog-foot"><button class="btn" type="button" data-close="apiDialog">取消</button><button class="btn primary" type="submit">保存并选择站源</button></div>
  </form>
</dialog>

<dialog id="apiSourcesDialog" class="wide">
  <div class="dialog-head"><div><h2 class="dialog-title" id="apiSourcesTitle">站源管理</h2><div class="hint" id="apiSourcesSummary"></div></div><button class="icon-btn" type="button" data-close="apiSourcesDialog">✕</button></div>
  <div class="dialog-body">
    <div class="filter-bar">
      <input id="apiSourceSearch" type="search" placeholder="搜索站源名称或 Key">
      <button class="btn" id="apiAllOn" type="button">全部勾选</button>
      <button class="btn" id="apiAllOff" type="button">全部取消</button>
      <button class="btn" id="apiRefreshSources" type="button">重新读取</button>
    </div>
    <div class="table-wrap" style="max-height:52vh;overflow:auto">
      <table><thead><tr><th class="select-cell"></th><th>名称</th><th>Key</th><th>类型</th><th>接口</th></tr></thead><tbody id="apiSourceBody"></tbody></table>
    </div>
  </div>
  <div class="dialog-foot"><button class="btn" type="button" data-close="apiSourcesDialog">取消</button><button class="btn primary" id="saveApiSources" type="button">保存站源设置</button></div>
</dialog>

<dialog id="liveDialog">
  <form id="liveForm">
    <div class="dialog-head"><h2 class="dialog-title" id="liveDialogTitle">新增直播源</h2><button class="icon-btn" type="button" data-close="liveDialog">✕</button></div>
    <div class="dialog-body">
      <div class="form-grid">
        <div class="field"><label for="liveName">名称</label><input id="liveName" maxlength="80" required></div>
        <div class="field"><label class="check-row"><input id="liveEnabled" type="checkbox" checked>启用此直播源</label></div>
        <div class="field wide"><label for="liveUrl">M3U 地址</label><input id="liveUrl" maxlength="2048" required placeholder="http://…/live.m3u"></div>
        <div class="field wide"><label for="liveFetch">服务器获取地址（可选）</label><input id="liveFetch" maxlength="2048" placeholder="留空时使用上面的 M3U 地址"></div>
        <div class="field wide"><label for="livePass">整理版地址密码</label><input id="livePass" maxlength="64" placeholder="留空自动生成"></div>
      </div>
    </div>
    <div class="dialog-foot"><button class="btn" type="button" data-close="liveDialog">取消</button><button class="btn primary" type="submit">保存直播源</button></div>
  </form>
</dialog>

<dialog id="liveChannelsDialog" class="wide">
  <div class="dialog-head"><div><h2 class="dialog-title">频道管理</h2><div class="hint" id="liveChannelsSummary"></div></div><button class="icon-btn" type="button" data-close="liveChannelsDialog">✕</button></div>
  <div class="dialog-body">
    <div class="filter-bar">
      <input id="liveChannelSearch" type="search" placeholder="搜索频道或分组">
      <button class="btn" id="liveAllOn" type="button">全部勾选</button>
      <button class="btn" id="liveAllOff" type="button">全部取消</button>
      <button class="btn" id="liveRefreshChannels" type="button">重新读取</button>
    </div>
    <div id="liveChannelGroups" style="max-height:52vh;overflow:auto"></div>
  </div>
  <div class="dialog-foot"><button class="btn" type="button" data-close="liveChannelsDialog">取消</button><button class="btn primary" id="saveLiveChannels" type="button">保存频道设置</button></div>
</dialog>

<dialog id="liveOutputDialog" class="wide">
  <div class="dialog-head"><div><h2 class="dialog-title" id="liveOutputTitle">编辑最终 M3U</h2><div class="hint" id="liveOutputState"></div></div><button class="icon-btn" type="button" data-close="liveOutputDialog">✕</button></div>
  <div class="dialog-body"><textarea id="liveOutputText" class="json-editor" style="min-height:50vh" spellcheck="false"></textarea></div>
  <div class="dialog-foot"><button class="btn" id="resetLiveOutput" type="button" disabled>恢复自动生成</button><button class="btn" type="button" data-close="liveOutputDialog">取消</button><button class="btn primary" id="saveLiveOutput" type="button" disabled>保存最终 M3U</button></div>
</dialog>

<dialog id="groupsDialog" class="wide">
  <div class="dialog-head"><h2 class="dialog-title">分组管理</h2><button class="icon-btn" type="button" data-close="groupsDialog">✕</button></div>
  <div class="dialog-body">
    <p class="help">分组和顺序会同步到站源表格里的分组下拉、批量设置分组和卡号的“可用分组”。删除分组后，该分组的站源变为未分组（所有卡可用）。</p>
    <form class="add-line-form" id="addGroupForm" style="margin-top:12px"><input id="newGroupName" maxlength="60" placeholder="新分组名称" required><button class="btn primary" type="submit">新建分组</button></form>
    <div id="groupList"></div>
  </div>
  <div class="dialog-foot"><button class="btn" type="button" data-close="groupsDialog">完成</button></div>
</dialog>

<dialog id="linesDialog" class="wide">
  <div class="dialog-head"><h2 class="dialog-title">线路管理</h2><button class="icon-btn" type="button" data-close="linesDialog">✕</button></div>
  <div class="dialog-body">
    <p class="help">每条线路都是独立的：新建的线路是空的，进入这条线路后再添加内容。第一条是默认线路（不能删除），没分配线路的卡号都用它。</p>
    <form class="add-line-form" id="addLineDialogForm" style="margin-top:12px"><input id="newLineName" maxlength="30" placeholder="新线路名称" required><button class="btn primary" type="submit">新建线路</button></form>
    <div id="lineList"></div>
  </div>
  <div class="dialog-foot"><button class="btn" type="button" data-close="linesDialog">完成</button></div>
</dialog>

<dialog id="jsonDialog" class="wide">
  <form id="jsonForm">
    <div class="dialog-head"><h2 class="dialog-title">查看 JSON 订阅</h2><button class="icon-btn" type="button" data-close="jsonDialog">✕</button></div>
    <div class="dialog-body">
      <div class="form-grid">
        <div class="field"><label for="jsonCard">卡号</label><input id="jsonCard" maxlength="64" required></div>
        <div class="field"><label for="jsonLine">线路</label><select id="jsonLine"></select></div>
      </div>
      <div class="row-actions" style="margin-bottom:12px"><button class="btn primary" type="submit">查看</button></div>
      <div id="jsonResult" hidden>
        <div class="field"><label>订阅地址</label><div class="copy-row"><input id="jsonUrl" readonly><button class="btn" id="copyJsonUrl" type="button">复制</button></div></div>
        <div class="field"><label>订阅 JSON</label><textarea id="jsonText" class="json-editor" style="min-height:240px" readonly></textarea></div>
      </div>
    </div>
    <div class="dialog-foot"><button class="btn" id="copyJsonText" type="button" disabled>复制 JSON</button><button class="btn" type="button" data-close="jsonDialog">关闭</button></div>
  </form>
</dialog>

<dialog id="cardDialog" class="wide">
  <form id="cardForm">
    <div class="dialog-head"><h2 class="dialog-title" id="cardDialogTitle">新增卡号</h2><button class="icon-btn" type="button" data-close="cardDialog">✕</button></div>
    <div class="dialog-body">
      <h3 class="section-title">基本信息</h3>
      <div class="form-grid">
        <div class="field"><label for="cardValue" id="cardValueLabel">卡号（留空自动生成）</label><input id="cardValue" maxlength="64"></div>
        <div class="field"><label for="cardGroup">卡号分组</label><input id="cardGroup" maxlength="60" placeholder="未分组"></div>
        <div class="field wide"><label for="cardLabel">备注</label><input id="cardLabel" maxlength="80"></div>
      </div>

      <h3 class="section-title">线路权限</h3>
      <div class="field"><label>可用线路（可多选，默认第一条）</label><div class="chip-list" id="pickMainLines"></div></div>
      <div id="lineConfigBox"></div>
      <div class="field"><label>可用普通接口（可多选）</label><div class="chip-list" id="pickCommonSites"></div><small>未分组的接口默认全部开启；取消勾选后，该卡号的订阅不会下发对应接口。</small></div>
      <div class="field"><label>可用资源站分组（可多选）</label><div class="chip-list" id="pickResourceGroups"></div></div>
      <div class="form-grid">
        <div class="field"><label class="check-row"><input id="cardIncludeResources" type="checkbox">启用全部未分组资源站</label></div>
        <div class="field"><label class="check-row"><input id="cardIncludeEmby" type="checkbox" checked>允许前端显示 EMBY</label></div>
      </div>

      <h3 class="section-title">有效期与状态</h3>
      <div class="form-grid">
        <div class="field"><label for="cardExpiryPreset">快速到期</label><select id="cardExpiryPreset">
          <option value="3d">三天</option><option value="7d">七天</option><option value="month">一个月</option><option value="year" selected>一年</option><option value="permanent">永久</option><option value="custom">自定义</option>
        </select></div>
        <div class="field"><label for="cardExpiry">到期时间</label><input id="cardExpiry" type="datetime-local"></div>
        <div class="field"><label class="check-row"><input id="cardEnabled" type="checkbox" checked>启用此卡号</label></div>
        <div class="field"><label class="check-row"><input id="cardAllowUnbind" type="checkbox" checked>激活页支持解绑</label></div>
      </div>

      <h3 class="section-title">使用限制</h3>
      <div class="form-grid">
        <div class="field"><label for="cardMaxDevices">允许设备数</label><input id="cardMaxDevices" type="number" min="1" max="100" value="1"></div>
        <div class="field"><label for="cardMaxCalls">卡号每日总调用上限</label><input id="cardMaxCalls" type="number" min="0" value="20"></div>
        <div class="field"><label for="cardMaxDeviceCalls">单设备每日调用上限</label><input id="cardMaxDeviceCalls" type="number" min="0" value="0"></div>
        <div class="field"><label for="cardMaxActivations">订阅激活每月生成次数</label><input id="cardMaxActivations" type="number" min="0" value="5"></div>
        <div class="field"><label>本月已生成</label><div class="toggle-row"><span id="cardActUsed">0 次</span> <button class="btn sm" id="resetActBtn" type="button" hidden>清零</button></div></div>
      </div>
      <p class="help">调用上限填 0 表示不限制；设备数与单设备限制同时生效。</p>
    </div>
    <div class="dialog-foot"><button class="btn" type="button" data-close="cardDialog">取消</button><button class="btn primary" type="submit">保存卡号</button></div>
  </form>
</dialog>

<dialog id="batchCardDialog" class="wide">
  <form id="batchCardForm">
    <div class="dialog-head"><h2 class="dialog-title">批量导入卡号</h2><button class="icon-btn" type="button" data-close="batchCardDialog">✕</button></div>
    <div class="dialog-body">
      <p class="notice">先校验整批数据，再一次性保存；任一行重复或无效时不会写入任何卡号。</p>
      <h3 class="section-title">1. 输入卡号</h3>
      <div class="field"><label for="batchCardText">卡号列表（每行一个，可在后面加备注）</label><textarea id="batchCardText" style="min-height:120px" spellcheck="false" placeholder="ABCD-1234 EFGH&#10;WXYZ-9876 张三"></textarea><div class="hint" id="batchCardPreview">等待输入卡号</div></div>
      <h3 class="section-title">2. 分组与线路权限</h3>
      <div class="field"><label for="batchCardGroup">卡号分组</label><input id="batchCardGroup" maxlength="60"></div>
      <div class="field"><label>可用线路</label><div class="chip-list" id="batchMainLines"></div></div>
      <h3 class="section-title">3. 有效期与状态</h3>
      <div class="form-grid">
        <div class="field"><label for="batchExpiryPreset">快速到期</label><select id="batchExpiryPreset">
          <option value="3d">三天</option><option value="7d">七天</option><option value="month">一个月</option><option value="year" selected>一年</option><option value="permanent">永久</option><option value="custom">自定义</option>
        </select></div>
        <div class="field"><label for="batchExpiry">到期时间</label><input id="batchExpiry" type="datetime-local"></div>
        <div class="field"><label class="check-row"><input id="batchEnabled" type="checkbox" checked>启用导入的卡号</label></div>
      </div>
      <h3 class="section-title">4. 使用限制</h3>
      <div class="form-grid">
        <div class="field"><label for="batchMaxDevices">允许设备数</label><input id="batchMaxDevices" type="number" min="1" value="1"></div>
        <div class="field"><label for="batchMaxCalls">每日总调用上限</label><input id="batchMaxCalls" type="number" min="0" value="20"></div>
        <div class="field"><label for="batchMaxDeviceCalls">单设备每日上限</label><input id="batchMaxDeviceCalls" type="number" min="0" value="0"></div>
        <div class="field"><label for="batchMaxActivations">每月生成次数</label><input id="batchMaxActivations" type="number" min="0" value="5"></div>
      </div>
    </div>
    <div class="dialog-foot"><button class="btn" type="button" data-close="batchCardDialog">取消</button><button class="btn primary" type="submit">开始导入</button></div>
  </form>
</dialog>

<dialog id="bulkCardDialog" class="wide">
  <form id="bulkCardForm">
    <div class="dialog-head"><h2 class="dialog-title">批量管理卡号</h2><button class="icon-btn" type="button" data-close="bulkCardDialog">✕</button></div>
    <div class="dialog-body">
      <p class="notice" id="bulkCardSummary">已选择 0 张卡号</p>
      <h3 class="section-title">状态与分组</h3>
      <div class="form-grid">
        <div class="field"><label for="bulkEnabledMode">状态</label><select id="bulkEnabledMode"><option value="keep">保持不变</option><option value="1">启用</option><option value="0">停用</option></select></div>
        <div class="field"><label for="bulkGroupMode">卡号分组</label><select id="bulkGroupMode"><option value="keep">保持不变</option><option value="set">设置分组</option><option value="clear">移至未分组</option></select></div>
        <div class="field wide"><label for="bulkGroupName">分组名称</label><input id="bulkGroupName" maxlength="60" disabled></div>
      </div>
      <h3 class="section-title">线路与资源权限</h3>
      <div class="form-grid">
        <div class="field"><label for="bulkLinesMode">线路处理方式</label><select id="bulkLinesMode"><option value="keep">保持不变</option><option value="set">重新分配</option></select></div>
        <div class="field"><label for="bulkResourceMode">资源站权限</label><select id="bulkResourceMode"><option value="keep">保持不变</option><option value="1">启用</option><option value="0">关闭</option></select></div>
      </div>
      <div class="field"><label>可用线路</label><div class="chip-list" id="bulkMainLines"></div></div>
      <h3 class="section-title">到期时间与限制</h3>
      <div class="form-grid">
        <div class="field"><label for="bulkExpiryMode">到期处理方式</label><select id="bulkExpiryMode"><option value="keep">保持不变</option><option value="3d">三天</option><option value="7d">七天</option><option value="month">一个月</option><option value="year">一年</option><option value="permanent">永久</option><option value="custom">自定义</option></select></div>
        <div class="field"><label for="bulkExpiry">自定义到期时间</label><input id="bulkExpiry" type="datetime-local"></div>
        <div class="field"><label for="bulkDevices">允许设备数</label><input id="bulkDevices" type="number" min="1" placeholder="保持不变"></div>
        <div class="field"><label for="bulkCalls">每日总调用上限</label><input id="bulkCalls" type="number" min="0" placeholder="保持不变"></div>
      </div>
    </div>
    <div class="dialog-foot">
      <div class="row-actions">
        <button class="btn danger" id="bulkDeleteCards" type="button">删除所选</button>
        <button class="btn" id="bulkClearBind" type="button">清除绑定</button>
        <button class="btn danger" id="bulkClearCalls" type="button">清空调用记录</button>
      </div>
      <div class="row-actions"><button class="btn" type="button" data-close="bulkCardDialog">取消</button><button class="btn primary" type="submit">保存修改</button></div>
    </div>
  </form>
</dialog>

<dialog id="cardConfigDialog">
  <div class="dialog-head"><h2 class="dialog-title" id="cardConfigTitle">卡号配置详情</h2><button class="icon-btn" type="button" data-close="cardConfigDialog">✕</button></div>
  <div class="dialog-body"><table class="kv"><tbody id="cardConfigBody"></tbody></table></div>
  <div class="dialog-foot"><button class="btn" type="button" data-close="cardConfigDialog">关闭</button></div>
</dialog>

<dialog id="cardCallDialog" class="wide">
  <div class="dialog-head"><h2 class="dialog-title" id="cardCallTitle">卡号调用信息</h2><button class="icon-btn" type="button" data-close="cardCallDialog">✕</button></div>
  <div class="dialog-body" id="cardCallBody"></div>
  <div class="dialog-foot"><button class="btn danger" id="clearCardCalls" type="button" disabled>清空调用信息</button><button class="btn" type="button" data-close="cardCallDialog">关闭</button></div>
</dialog>

<dialog id="ipDialog" class="wide">
  <div class="dialog-head"><h2 class="dialog-title">IP 黑名单</h2><button class="icon-btn" type="button" data-close="ipDialog">✕</button></div>
  <div class="dialog-body">
    <form id="ipForm" class="filter-bar">
      <select id="ipScope"><option value="single">精准单 IP</option><option value="subnet-8">网段：前 1 段</option><option value="subnet-16">网段：前 2 段</option><option value="subnet-24">网段：前 3 段</option></select>
      <input id="ipInput" maxlength="64" placeholder="输入完整 IPv4 或 IPv6" required style="flex:1">
      <button class="btn primary" type="submit">加入黑名单</button>
    </form>
    <div class="table-wrap"><table><thead><tr><th>IP / 网段</th><th>范围</th><th>来源</th><th>加入时间</th><th>操作</th></tr></thead><tbody id="ipBody"></tbody></table></div>
  </div>
  <div class="dialog-foot"><button class="btn" type="button" data-close="ipDialog">关闭</button></div>
</dialog>

<dialog id="unbindPwDialog">
  <form id="unbindPwForm">
    <div class="dialog-head"><h2 class="dialog-title">解绑密码</h2><button class="icon-btn" type="button" data-close="unbindPwDialog">✕</button></div>
    <div class="dialog-body">
      <p class="notice" id="unbindPwState">设置后，订阅激活页输入此密码即可解绑卡号的 IP 和设备。</p>
      <div class="field"><label for="unbindPwInput">新密码</label><input id="unbindPwInput" type="password" minlength="4" maxlength="64" placeholder="4–64 位"><small>只保存加密后的结果，设置后无法查看原密码。</small></div>
    </div>
    <div class="dialog-foot"><button class="btn danger" id="clearUnbindPw" type="button">清除密码</button><button class="btn" type="button" data-close="unbindPwDialog">取消</button><button class="btn primary" type="submit">保存密码</button></div>
  </form>
</dialog>

<dialog id="ownPwDialog">
  <form id="ownPwForm">
    <div class="dialog-head"><h2 class="dialog-title">修改登录密码</h2><button class="icon-btn" type="button" data-close="ownPwDialog">✕</button></div>
    <div class="dialog-body">
      <div class="field"><label for="ownCurrent">当前密码</label><input id="ownCurrent" type="password" required maxlength="128"></div>
      <div class="field"><label for="ownNew">新密码</label><input id="ownNew" type="password" required minlength="6" maxlength="128"></div>
    </div>
    <div class="dialog-foot"><button class="btn" type="button" data-close="ownPwDialog">取消</button><button class="btn primary" type="submit">保存密码</button></div>
  </form>
</dialog>

<dialog id="copyLineDialog">
  <div class="dialog-head"><h2 class="dialog-title" id="copyLineTitle">复制到线路</h2><button class="icon-btn" type="button" data-close="copyLineDialog">✕</button></div>
  <div class="dialog-body">
    <p class="help" id="copyLineHelp"></p>
    <div class="field"><label for="copyTarget">目标线路</label><select id="copyTarget"></select></div>
  </div>
  <div class="dialog-foot"><button class="btn" type="button" data-close="copyLineDialog">取消</button><button class="btn primary" id="confirmCopyLine" type="button">复制</button></div>
</dialog>

<dialog id="subOrderDialog">
  <div class="dialog-head"><h2 class="dialog-title">订阅输出顺序</h2><button class="icon-btn" type="button" data-close="subOrderDialog">✕</button></div>
  <div class="dialog-body">
    <p class="help">决定订阅 JSON 里站源的先后：普通接口（含线路导入）、EMBY、资源站。未分组的资源站跟随“资源站”位置。</p>
    <div id="subOrderList" style="margin-top:12px"></div>
  </div>
  <div class="dialog-foot"><button class="btn" type="button" data-close="subOrderDialog">取消</button><button class="btn primary" id="saveSubOrder" type="button">保存顺序</button></div>
</dialog>

<dialog id="jarPickDialog">
  <div class="dialog-head"><h2 class="dialog-title">为站源指定 JAR</h2><button class="icon-btn" type="button" data-close="jarPickDialog">✕</button></div>
  <div class="dialog-body">
    <p class="notice">仅“线路导入”的站源可以单独指定 JAR；不选则跟随线路 JAR。</p>
    <div class="field"><label for="jarPickSelect">JAR</label><select id="jarPickSelect"></select></div>
  </div>
  <div class="dialog-foot"><button class="btn" type="button" data-close="jarPickDialog">取消</button><button class="btn primary" id="confirmJarPick" type="button">保存</button></div>
</dialog>

<div class="toast" id="toast" hidden></div>
<dialog id="codesDialog">
  <form method="dialog">
    <div class="dialog-head"><h2 class="dialog-title">生成激活码</h2><button class="icon-btn" type="button" data-close="codesDialog">✕</button></div>
    <div class="dialog-body">
      <p class="notice">激活码用于别人注册后台账号，一码一用。普通看片用户不需要注册，发卡号订阅即可。</p>
      <div class="field"><label for="codesCount">生成数量（1-50）</label><input id="codesCount" type="number" min="1" max="50" value="5"></div>
      <div class="field"><label for="codesOutput">生成结果</label><textarea id="codesOutput" readonly style="min-height:120px" placeholder="点“立即生成”后显示"></textarea></div>
    </div>
    <div class="dialog-foot"><button class="btn" type="button" data-close="codesDialog">关闭</button><button class="btn" id="copyCodesBtn" type="button">复制全部</button><button class="btn primary" id="genCodesDo" type="button">立即生成</button></div>
  </form>
</dialog>

<script>window.__BASE__ = <?= json_encode($base, JSON_UNESCAPED_SLASHES) ?>;</script>
<script src="assets/app.js"></script>
</body>
</html>

