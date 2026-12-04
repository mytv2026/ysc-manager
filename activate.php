<?php
require __DIR__ . '/_boot.php';
require_once __DIR__ . '/_subscription.php';

$message = '';
$messageType = '';
$result = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['do'] ?? 'issue');
    $cardValue = strtoupper(trim((string)($_POST['card'] ?? '')));
    $lineId = (int)($_POST['line'] ?? 0);

    if ($cardValue === '') {
        $message = '请输入卡号';
        $messageType = 'error';
    } elseif ($action === 'unbind') {
        $password = (string)($_POST['password'] ?? '');
        $card = card_find($cardValue);
        $settings = store_read('settings', []);
        $hash = (string)($settings['unbind_password'] ?? '');
        if (!$card) {
            $message = '卡号不存在';
            $messageType = 'error';
        } elseif (empty($card['allow_unbind'])) {
            $message = '这张卡号不支持自助解绑';
            $messageType = 'error';
        } elseif ($hash === '' || !password_verify($password, $hash)) {
            $message = '解绑密码不正确';
            $messageType = 'error';
        } else {
            $cards = cards_read();
            foreach ($cards['items'] as $index => $item) {
                if ((string)$item['id'] === (string)$card['id']) {
                    $cards['items'][$index]['binding'] = ['ips' => [], 'devices' => []];
                    break;
                }
            }
            store_write('cards', $cards);
            $message = '解绑成功，可以重新在新设备上激活';
            $messageType = 'ok';
        }
    } else {
        $card = card_find($cardValue);
        if (!$card) {
            $message = '卡号不存在';
        } elseif (empty($card['enabled'])) {
            $message = '卡号已被停用';
        } elseif (!empty($card['expires_at']) && (int)$card['expires_at'] > 0 && (int)$card['expires_at'] <= time()) {
            $message = '卡号已到期';
        } else {
            $max = (int)($card['max_activations'] ?? 0);
            $used = (int)($card['activations_used'] ?? 0);
            $month = (string)($card['activation_month'] ?? '');
            if ($month !== date('Ym')) {
                $used = 0;
            }
            if ($max > 0 && $used >= $max) {
                $message = '本月生成次数已用完，请联系站长';
            } else {
                $cards = cards_read();
                foreach ($cards['items'] as $index => $item) {
                    if ((string)$item['id'] === (string)$card['id']) {
                        $cards['items'][$index]['activations_used'] = $used + 1;
                        $cards['items'][$index]['activation_month'] = date('Ym');
                        break;
                    }
                }
                store_write('cards', $cards);
                $sub = build_subscription($cardValue, $lineId, false, false);
                $result = $sub;
                $message = '生成成功，把下面的订阅地址填进影视仓即可';
                $messageType = 'ok';
            }
        }
    }
}

$lines = [];
foreach (lines_read()['items'] as $line) {
    if (!empty($line['enabled'])) {
        $lines[] = $line;
    }
}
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

<title>订阅激活 · 影视仓</title>
<link rel="stylesheet" href="assets/app.css">
<style>
  .activate-wrap { max-width: 620px; margin: 0 auto; padding: 30px 18px 50px; }
  .activate-card { background:#fff; border:1px solid var(--line); border-radius:12px; padding:26px; }
  .activate-card h1 { margin:0 0 6px; font-size:22px; }
  .activate-card p.sub { margin:0 0 18px; color:var(--muted); }
  .result { margin-top:16px; }
  .result .sub-list { margin-top:8px; }
  .msg { padding:9px 12px; border-radius:6px; margin-bottom:14px; font-size:13px; }
  .msg.ok { background:var(--ok-soft); color:var(--ok); }
  .msg.error { background:var(--danger-soft); color:var(--danger); }
  .foot-note { margin-top:18px; color:var(--muted); font-size:12px; text-align:center; }
</style>
</head>
<body style="background:#eef1f6">
<div class="activate-wrap">
  <div class="activate-card">
    <h1>订阅激活</h1>
    <p class="sub">输入站长给你的卡号，生成影视仓订阅地址。每台设备首次拉取会自动绑定。</p>
    <?php if ($message): ?><div class="msg <?= $messageType === 'ok' ? 'ok' : 'error' ?>"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <form method="post" action="activate.php">
      <input type="hidden" name="do" value="issue">
      <div class="field"><label for="card">卡号</label><input id="card" name="card" maxlength="64" required value="<?= htmlspecialchars((string)($_POST['card'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="XXXX-XXXX-XXXX"></div>
      <div class="field"><label for="line">线路</label><select id="line" name="line"><option value="0">自动选择</option><?php foreach ($lines as $line): ?><option value="<?= (int)$line['id'] ?>"><?= htmlspecialchars((string)$line['name'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?></select></div>
      <button class="login-submit btn primary" type="submit">生成订阅地址</button>
    </form>

    <?php if ($result): ?>
      <div class="result">
        <div class="sub-list">
          <?php foreach ($result['subscriptions'] as $item): ?>
            <div class="sub-item"><strong><?= htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8') ?></strong><input readonly value="<?= htmlspecialchars($item['url'], ENT_QUOTES, 'UTF-8') ?>" onclick="this.select()"></div>
          <?php endforeach; ?>
        </div>
        <p class="help">复制地址后填入影视仓「设置 → 订阅」即可。地址含专属 Token，请勿外传。</p>
      </div>
    <?php endif; ?>

    <h3 class="section-title">需要解绑？</h3>
    <form method="post" action="activate.php">
      <input type="hidden" name="do" value="unbind">
      <div class="form-grid">
        <div class="field"><label for="ucard">卡号</label><input id="ucard" name="card" maxlength="64" required></div>
        <div class="field"><label for="upass">解绑密码</label><input id="upass" name="password" type="password" maxlength="64" required></div>
      </div>
      <button class="btn" type="submit">解绑本卡设备</button>
    </form>
    <p class="foot-note">解绑后，之前的设备将不再占用设备名额。</p>
  </div>
</div>
</body>
</html>
