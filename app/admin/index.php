<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

$libDir = getenv('OQLOS_LIB_DIR') ?: (is_dir(dirname(__DIR__) . '/oqlos-dsl-app/lib')
    ? dirname(__DIR__) . '/oqlos-dsl-app/lib'
    : dirname(__DIR__) . '/lib');

require_once $libDir . '/OqlosAuth.php';

use Oqlos\Site\OqlosAuth;

$actor = OqlosAuth::actor();
$csrf = OqlosAuth::csrfToken();
$email = $actor !== null ? htmlspecialchars((string)$actor['email'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '';
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; connect-src 'self'; form-action 'self' https://personauth.com; frame-ancestors 'none'; base-uri 'self'; object-src 'none'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('X-Robots-Tag: noindex, nofollow');
?>
<!doctype html>
<html lang="pl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>OqlOS Admin Studio — NL &rarr; DSL</title>
  <style>
    :root { --bg:#090d16; --card:#111827; --border:rgba(148,163,184,0.22); --text:#f8fafc; --muted:#94a3b8; --accent:#38bdf8; --ok:#34d399; --err:#f87171; }
    * { box-sizing:border-box; margin:0; padding:0; }
    body { font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif; background:var(--bg); color:var(--text); min-height:100vh; }
    header { display:flex; align-items:center; justify-content:space-between; padding:12px 20px; background:var(--card); border-bottom:1px solid var(--border); gap:12px; flex-wrap:wrap; }
    .brand { font-weight:800; font-size:1.05rem; display:flex; align-items:center; gap:10px; }
    .pill { background:#1e293b; border:1px solid var(--border); padding:4px 10px; border-radius:999px; font-size:0.8rem; color:var(--accent); }
    .btn { padding:8px 14px; border-radius:8px; border:1px solid var(--border); background:#1e293b; color:var(--text); font-weight:600; cursor:pointer; text-decoration:none; font-size:0.85rem; display:inline-flex; align-items:center; gap:6px; }
    .btn-primary { background:var(--accent); border-color:transparent; color:#06121e; }
    .btn-ok { background:#059669; border-color:transparent; color:#fff; }
    .login-box { max-width:520px; margin:80px auto; background:var(--card); border:1px solid var(--border); border-radius:16px; padding:34px; text-align:center; }
    .login-box h1 { font-size:1.5rem; margin-bottom:12px; }
    .login-box p { color:var(--muted); margin-bottom:24px; line-height:1.6; }
    .studio { display:grid; grid-template-columns:minmax(360px, 34%) 1fr; height:calc(100vh - 57px); }
    .left { padding:14px 16px; overflow-y:auto; border-right:1px solid var(--border); display:flex; flex-direction:column; gap:11px; }
    .right { display:flex; flex-direction:column; background:#050814; }
    .preview-bar { padding:8px 14px; background:#0f172a; border-bottom:1px solid var(--border); display:flex; justify-content:space-between; align-items:center; font-size:0.82rem; color:var(--muted); }
    iframe { width:100%; height:100%; border:none; background:#090d16; }
    label { font-size:0.76rem; font-weight:700; text-transform:uppercase; letter-spacing:0.06em; color:var(--accent); display:block; margin-bottom:5px; }
    textarea { width:100%; background:#090d16; color:var(--text); border:1px solid var(--border); border-radius:8px; padding:8px 10px; font-family:inherit; font-size:0.88rem; }
    textarea.mono-ed { font-family:ui-monospace,Menlo,Consolas,monospace; font-size:0.78rem; min-height:260px; resize:vertical; white-space:pre; overflow-x:auto; }
    .chips { display:flex; flex-wrap:wrap; gap:6px; }
    .chip { background:#1e293b; border:1px solid var(--border); color:#cbd5e1; border-radius:999px; padding:4px 9px; font-size:0.75rem; cursor:pointer; }
    .row { display:flex; gap:8px; flex-wrap:wrap; }
    .actions-grid { display:grid; grid-template-columns:1fr 1fr; gap:8px; }
    .actions-grid .btn { width:100%; justify-content:center; }
    .status { font-size:0.83rem; padding:8px 10px; border-radius:8px; border:1px solid var(--border); background:#090d16; }
    .status.ok { border-color:var(--ok); color:var(--ok); }
    .status.err { border-color:var(--err); color:var(--err); }
    .hist-item { display:flex; justify-content:space-between; align-items:center; padding:8px 10px; border:1px solid var(--border); border-radius:8px; margin-bottom:6px; font-size:0.79rem; gap:8px; }
    .btn-danger { background:#7f1d1d; border-color:#ef4444; color:#fee2e2; padding:5px 10px; font-size:0.78rem; }
    .devices-panel { display:none; flex:1; overflow:auto; padding:18px; gap:18px; flex-direction:column; }
    .devices-panel.open { display:flex; }
    .panel-card { background:var(--card); border:1px solid var(--border); border-radius:12px; padding:14px; overflow-x:auto; }
    .panel-card h2 { font-size:0.95rem; margin-bottom:10px; display:flex; align-items:center; justify-content:space-between; gap:8px; }
    table.perms { width:100%; border-collapse:collapse; font-size:0.8rem; }
    table.perms th, table.perms td { text-align:left; padding:7px 9px; border-bottom:1px solid var(--border); vertical-align:top; }
    table.perms th { color:var(--accent); font-size:0.73rem; text-transform:uppercase; letter-spacing:0.05em; }
    .badge-active { color:var(--ok); font-weight:700; }
    .badge-revoked { color:var(--err); font-weight:700; }
    .badge-expired { color:#fbbf24; font-weight:700; }
    .empty-msg { color:var(--muted); font-size:0.82rem; padding:8px 0; }
    .share-form { display:flex; flex-wrap:wrap; gap:8px; align-items:center; margin-bottom:12px; }
    .share-form input[type="text"], .share-form input[type="number"] { background:#090d16; color:var(--text); border:1px solid var(--border); border-radius:8px; padding:6px 9px; font-size:0.8rem; }
    .share-form label.chk { display:inline-flex; align-items:center; gap:4px; margin:0; text-transform:none; letter-spacing:0; color:var(--text); font-weight:500; font-size:0.8rem; }
    .eff-line { font-size:0.75rem; line-height:1.45; }
    @media (max-width: 980px) { .studio { grid-template-columns:1fr; height:auto; } iframe { height:70vh; } }
  </style>
</head>
<body>
  <header>
    <div class="brand">
      <span>OqlOS Admin Studio (NL &rarr; DSL)</span>
      <?php if ($actor !== null): ?>
        <span id="revBadge" class="pill">rev #...</span>
      <?php endif; ?>
    </div>
    <div class="row">
      <a class="btn" href="https://oqlos.com/" target="_blank" rel="noopener">Otwórz oqlos.com &nearr;</a>
      <?php if ($actor !== null): ?>
        <span class="pill"><?= $email ?></span>
        <button id="logoutBtn" class="btn" type="button">Wyloguj</button>
      <?php endif; ?>
    </div>
  </header>

<?php if ($actor === null): ?>
  <main class="login-box">
    <h1>Dynamiczna edycja oferty i układu <code>oqlos.com</code></h1>
    <p>Zaloguj się przez <strong>PersonAuth</strong> (OIDC + PKCE S256), aby zmieniać ofertę B2B, motyw i sekcje strony w języku naturalnym oraz publikować wersje z audytem SHA-256.</p>
    <a class="btn btn-primary" href="/api.php?op=auth/login">Zaloguj przez PersonAuth</a>
  </main>
<?php else: ?>
  <main class="studio">
    <section class="left">
      <div>
        <label for="nlInput">Polecenie NL &rarr; DSL</label>
        <textarea id="nlInput" rows="3" placeholder="Np. zmień cenę oqlos-hardware-rig na 8 400 PLN; wyróżnij oqlos-dsllm-studio"></textarea>
      </div>
      <div class="chips">
        <button class="chip" type="button" data-nl="zmień cenę oqlos-hardware-rig na 8 400 PLN; wyróżnij oqlos-dsllm-studio">Zmień cenę + wyróżnij DSLLM</button>
        <button class="chip" type="button" data-nl="motyw jasny; pokaż offer">Motyw jasny</button>
        <button class="chip" type="button" data-nl="motyw ciemny; wyróżnij oqlos-hardware-rig">Motyw ciemny + Hardware Rig</button>
      </div>
      <div class="actions-grid">
        <button id="proposeBtn" class="btn btn-primary" type="button">1. Proponuj (Podgląd)</button>
        <button id="applyBtn" class="btn btn-ok" type="button">2. Opublikuj na oqlos.com</button>
      </div>
      <div id="statusBox" class="status">Gotowy.</div>
      <div>
        <label for="dslJson">Aktywny / Proponowany DSL JSON (<code>dsllm.oqlos-page/2</code>)</label>
        <textarea id="dslJson" class="mono-ed"></textarea>
      </div>
      <div>
        <label>Historia wersji</label>
        <div id="historyList"></div>
      </div>
    </section>
    <section class="right">
      <div class="preview-bar">
        <div class="row">
          <button id="tabPreviewBtn" class="btn btn-primary" type="button">Podgląd strony</button>
          <button id="tabDevicesBtn" class="btn" type="button">Urządzenia i uprawnienia</button>
        </div>
        <div class="row">
          <button id="refreshPreviewBtn" class="btn" type="button">Odśwież podgląd z JSON</button>
          <button id="refreshDevicesBtn" class="btn" type="button" hidden>Odśwież tabelę</button>
        </div>
      </div>
      <iframe id="previewFrame" title="Podgląd oqlos.com"></iframe>
      <div id="devicesPanel" class="devices-panel">
        <div class="panel-card">
          <h2><span>Urządzenia i jawne uprawnienia (<code>1 device = 1 account</code>)</span></h2>
          <div id="devicesBox" class="empty-msg">Kliknij „Odśwież tabelę”, aby pobrać stan uprawnień.</div>
        </div>
        <div class="panel-card">
          <h2><span>Jawne współdzielenia między urządzeniami (odczyt)</span></h2>
          <form id="shareForm" class="share-form">
            <input id="shareSource" type="text" placeholder="źródłowe device_id" required>
            <input id="shareTarget" type="text" placeholder="docelowe device_id" required>
            <label class="chk"><input type="checkbox" value="uribus.logs.read" checked> uribus.logs.read</label>
            <label class="chk"><input type="checkbox" value="configs.read"> configs.read</label>
            <input id="shareDays" type="number" min="1" max="90" value="30" style="width:68px" title="Dni ważności">
            <input id="shareReason" type="text" placeholder="powód (3–240 znaków)" required style="min-width:190px">
            <button class="btn btn-ok" type="submit">Udostępnij</button>
          </form>
          <div id="sharesBox" class="empty-msg">Brak aktywnych współdzieleń.</div>
        </div>
        <div class="panel-card">
          <h2><span>Historia zmian uprawnień (audyt)</span></h2>
          <div id="auditBox" class="empty-msg">Brak wpisów audytu.</div>
        </div>
      </div>
    </section>
  </main>
  <script>
    const CSRF = <?= json_encode($csrf, JSON_UNESCAPED_SLASHES) ?>;
    let activeRevision = 1;
    let activeProfile = null;
    const statusBox = document.getElementById('statusBox');
    const dslJson = document.getElementById('dslJson');
    const frame = document.getElementById('previewFrame');
    const revBadge = document.getElementById('revBadge');

    function setStatus(msg, cls = '') {
      statusBox.textContent = msg;
      statusBox.className = 'status' + (cls ? ' ' + cls : '');
    }

    async function api(op, method = 'GET', body = null) {
      const headers = { 'X-DSLLM': '1', 'X-CSRF': CSRF };
      if (body !== null) headers['Content-Type'] = 'application/json';
      const res = await fetch('/api.php?op=' + encodeURIComponent(op), {
        method, headers, body: body !== null ? JSON.stringify(body) : null
      });
      const data = await res.json();
      if (!res.ok) throw new Error(data.error || ('HTTP ' + res.status));
      return data;
    }

    async function renderPreview(profile) {
      const p = await api('preview', 'POST', { draft: profile });
      frame.srcdoc = p.html;
    }

    async function loadAll() {
      const cfg = await api('config');
      activeProfile = cfg;
      activeRevision = cfg.revision;
      revBadge.textContent = 'rev #' + activeRevision;
      dslJson.value = JSON.stringify(cfg, null, 2);
      await renderPreview(cfg);
      const hist = await api('history');
      const box = document.getElementById('historyList');
      box.innerHTML = '';
      for (const item of hist.items || []) {
        const row = document.createElement('div');
        row.className = 'hist-item';
        const info = document.createElement('div');
        info.textContent = '#' + item.revision + ' · ' + item.note + ' (' + item.by + ')';
        row.appendChild(info);
        if (item.revision < activeRevision) {
          const b = document.createElement('button');
          b.className = 'btn';
          b.textContent = 'Przywróć';
          b.onclick = async () => {
            const res = await api('rollback', 'POST', { revision: activeRevision, target: item.revision });
            setStatus('Przywrócono rewizję #' + item.revision + ' jako #' + res.profile.revision, 'ok');
            await loadAll();
          };
          row.appendChild(b);
        }
        box.appendChild(row);
      }
    }

    document.querySelectorAll('.chip').forEach(btn => {
      btn.addEventListener('click', () => {
        document.getElementById('nlInput').value = btn.dataset.nl || '';
      });
    });

    document.getElementById('proposeBtn').addEventListener('click', async () => {
      try {
        const text = document.getElementById('nlInput').value.trim();
        const res = await api('propose', 'POST', { text });
        dslJson.value = JSON.stringify(res.profile, null, 2);
        await renderPreview(res.profile);
        setStatus('Zastosowano w podglądzie: ' + (res.changes || []).join(', '), 'ok');
      } catch (e) { setStatus(e.message, 'err'); }
    });

    document.getElementById('refreshPreviewBtn').addEventListener('click', async () => {
      try {
        await renderPreview(JSON.parse(dslJson.value));
        setStatus('Odświeżono podgląd z edytora JSON.', 'ok');
      } catch (e) { setStatus(e.message, 'err'); }
    });

    document.getElementById('applyBtn').addEventListener('click', async () => {
      try {
        const draft = JSON.parse(dslJson.value);
        const note = document.getElementById('nlInput').value.trim() || 'Publikacja z Admin Studio';
        const res = await api('apply', 'POST', { revision: activeRevision, draft, note });
        setStatus('Opublikowano rewizję #' + res.profile.revision + ' na oqlos.com', 'ok');
        await loadAll();
      } catch (e) { setStatus(e.message, 'err'); }
    });

    document.getElementById('logoutBtn').addEventListener('click', async () => {
      await api('auth/logout', 'POST', {});
      location.reload();
    });

    const tabPreviewBtn = document.getElementById('tabPreviewBtn');
    const tabDevicesBtn = document.getElementById('tabDevicesBtn');
    const refreshPreviewBtn = document.getElementById('refreshPreviewBtn');
    const refreshDevicesBtn = document.getElementById('refreshDevicesBtn');
    const devicesPanel = document.getElementById('devicesPanel');

    function cell(tag, text, cls = '') {
      const el = document.createElement(tag);
      el.textContent = text;
      if (cls) el.className = cls;
      return el;
    }

    async function loadDevices() {
      const devicesBox = document.getElementById('devicesBox');
      const sharesBox = document.getElementById('sharesBox');
      const auditBox = document.getElementById('auditBox');
      const data = await api('devices');
      const rows = data.devices || [];
      if (rows.length === 0) {
        devicesBox.replaceChildren(cell('div', 'Brak zarejestrowanych urządzeń.', 'empty-msg'));
      } else {
        const tbl = document.createElement('table');
        tbl.className = 'perms';
        const thead = document.createElement('thead');
        const htr = document.createElement('tr');
        for (const h of ['Urządzenie', 'Konto (1:1)', 'Klient', 'Własne scopes', 'Efektywny dostęp (co widzi)', 'Status', 'Prefiks', 'Powód / wygasanie', 'Akcja']) {
          htr.appendChild(cell('th', h));
        }
        thead.appendChild(htr);
        tbl.appendChild(thead);
        const tbody = document.createElement('tbody');
        for (const row of rows) {
          const tr = document.createElement('tr');
          tr.appendChild(cell('td', row.device_id || ''));
          tr.appendChild(cell('td', row.owner_email || ''));
          tr.appendChild(cell('td', row.client_id || ''));
          tr.appendChild(cell('td', (row.scopes || []).join(', ')));
          const effTd = document.createElement('td');
          const effList = row.effective_access || [];
          if (effList.length === 0) {
            effTd.textContent = 'brak';
          } else {
            for (const eff of effList) {
              const label = eff.source === 'self'
                ? 'własne: ' + (eff.scopes || []).join(', ')
                : 'od ' + eff.device_id + ' (' + eff.owner_email + (eff.cross_account ? ', inne konto' : '') + '): ' + (eff.scopes || []).join(', ');
              effTd.appendChild(cell('div', label, 'eff-line'));
            }
          }
          const spaces = row.config_namespaces || [];
          const readsConfigs = row.status === 'active' && (row.scopes || []).includes('configs.read');
          if (readsConfigs) {
            effTd.appendChild(cell('div', 'konfiguracje: ' + (spaces.join(', ') || 'brak przypisanych'), 'eff-line'));
          }
          tr.appendChild(effTd);
          const st = String(row.status || '');
          const cls = st === 'active' ? 'badge-active' : (st === 'revoked' ? 'badge-revoked' : 'badge-expired');
          tr.appendChild(cell('td', st, cls));
          tr.appendChild(cell('td', row.prefix || ''));
          const meta = (row.reason || '') + (row.expires_at_iso ? ' · do ' + row.expires_at_iso : '');
          tr.appendChild(cell('td', meta));
          const actTd = document.createElement('td');
          if (st === 'active') {
            const btn = cell('button', 'Cofnij', 'btn btn-danger');
            btn.type = 'button';
            btn.onclick = async () => {
              const reason = window.prompt('Podaj jawny powód cofnięcia (3–240 znaków):', '');
              if (reason === null) return;
              try {
                await api('devices/revoke', 'POST', { device_id: row.device_id, reason: reason.trim() });
                setStatus('Cofnięto dostęp urządzenia ' + row.device_id, 'ok');
                await loadDevices();
              } catch (e) { setStatus(e.message, 'err'); }
            };
            actTd.appendChild(btn);
            if (readsConfigs) {
              const cfg = cell('button', 'Konfiguracje', 'btn');
              cfg.type = 'button';
              cfg.onclick = async () => {
                const list = window.prompt('Przestrzenie konfiguracji dla ' + row.device_id + ' (' + row.owner_email + '), po przecinku. Puste pole odbiera dostęp:', spaces.join(', '));
                if (list === null) return;
                const reason = window.prompt('Podaj jawny powód zmiany (3–240 znaków):', '');
                if (reason === null) return;
                try {
                  await api('devices/config-access', 'POST', { device_id: row.device_id, namespaces: list.split(',').map(s => s.trim()).filter(Boolean), reason: reason.trim() });
                  setStatus('Zmieniono dostęp do konfiguracji urządzenia ' + row.device_id, 'ok');
                  await loadDevices();
                } catch (e) { setStatus(e.message, 'err'); }
              };
              actTd.appendChild(cfg);
            }
          } else {
            actTd.textContent = row.revoke_reason || '—';
          }
          tr.appendChild(actTd);
          tbody.appendChild(tr);
        }
        tbl.appendChild(tbody);
        devicesBox.replaceChildren(tbl);
      }
      const shareRows = data.shares || [];
      if (shareRows.length === 0) {
        sharesBox.replaceChildren(cell('div', 'Brak współdzieleń między urządzeniami.', 'empty-msg'));
      } else {
        const tbl = document.createElement('table');
        tbl.className = 'perms';
        const thead = document.createElement('thead');
        const htr = document.createElement('tr');
        for (const h of ['ID', 'Źródło', 'Odbiorca', 'Zakres', 'Scopes', 'Status', 'Powód / wygasanie', 'Akcja']) {
          htr.appendChild(cell('th', h));
        }
        thead.appendChild(htr);
        tbl.appendChild(thead);
        const tbody = document.createElement('tbody');
        for (const sh of shareRows) {
          const tr = document.createElement('tr');
          tr.appendChild(cell('td', sh.share_id || ''));
          tr.appendChild(cell('td', (sh.source_device_id || '') + ' (' + (sh.source_owner_email || '') + ')'));
          tr.appendChild(cell('td', (sh.target_device_id || '') + ' (' + (sh.target_owner_email || '') + ')'));
          tr.appendChild(cell('td', sh.cross_account ? 'inne konto' : 'to samo konto'));
          tr.appendChild(cell('td', (sh.scopes || []).join(', ')));
          const st = String(sh.status || '');
          const cls = st === 'active' ? 'badge-active' : (st === 'revoked' ? 'badge-revoked' : 'badge-expired');
          tr.appendChild(cell('td', st, cls));
          tr.appendChild(cell('td', (sh.reason || '') + (sh.expires_at_iso ? ' · do ' + sh.expires_at_iso : '')));
          const actTd = document.createElement('td');
          if (st === 'active') {
            const btn = cell('button', 'Cofnij', 'btn btn-danger');
            btn.type = 'button';
            btn.onclick = async () => {
              const reason = window.prompt('Podaj jawny powód cofnięcia współdzielenia (3–240 znaków):', '');
              if (reason === null) return;
              try {
                await api('devices/share/revoke', 'POST', { share_id: sh.share_id, reason: reason.trim() });
                setStatus('Cofnięto współdzielenie ' + sh.share_id, 'ok');
                await loadDevices();
              } catch (e) { setStatus(e.message, 'err'); }
            };
            actTd.appendChild(btn);
          } else {
            actTd.textContent = sh.revoke_reason || '—';
          }
          tr.appendChild(actTd);
          tbody.appendChild(tr);
        }
        tbl.appendChild(tbody);
        sharesBox.replaceChildren(tbl);
      }
      const audit = data.audit || [];
      if (audit.length === 0) {
        auditBox.replaceChildren(cell('div', 'Brak wpisów audytu.', 'empty-msg'));
      } else {
        const tbl = document.createElement('table');
        tbl.className = 'perms';
        const thead = document.createElement('thead');
        const htr = document.createElement('tr');
        for (const h of ['Czas (UTC)', 'Akcja', 'Aktor', 'Urządzenie', 'Źródło', 'Konto', 'Scopes', 'Powód']) {
          htr.appendChild(cell('th', h));
        }
        thead.appendChild(htr);
        tbl.appendChild(thead);
        const tbody = document.createElement('tbody');
        for (const ev of audit) {
          const tr = document.createElement('tr');
          tr.appendChild(cell('td', ev.at_iso || ''));
          tr.appendChild(cell('td', ev.action || ''));
          tr.appendChild(cell('td', ev.actor || ''));
          tr.appendChild(cell('td', ev.device_id || ''));
          tr.appendChild(cell('td', ev.source_device_id || '—'));
          tr.appendChild(cell('td', ev.owner_email || ''));
          tr.appendChild(cell('td', (ev.scopes || []).join(', ')));
          tr.appendChild(cell('td', ev.reason || ''));
          tbody.appendChild(tr);
        }
        tbl.appendChild(tbody);
        auditBox.replaceChildren(tbl);
      }
    }

    document.getElementById('shareForm').addEventListener('submit', async e => {
      e.preventDefault();
      const scopes = [...e.target.querySelectorAll('input[type="checkbox"]:checked')].map(c => c.value);
      try {
        const res = await api('devices/share', 'POST', {
          source_device_id: document.getElementById('shareSource').value.trim(),
          target_device_id: document.getElementById('shareTarget').value.trim(),
          scopes,
          days: Number(document.getElementById('shareDays').value || 30),
          reason: document.getElementById('shareReason').value.trim(),
        });
        setStatus('Utworzono współdzielenie ' + res.share_id, 'ok');
        document.getElementById('shareReason').value = '';
        await loadDevices();
      } catch (err) { setStatus(err.message, 'err'); }
    });

    function showTab(mode) {
      const dev = mode === 'devices';
      frame.hidden = dev;
      devicesPanel.classList.toggle('open', dev);
      refreshPreviewBtn.hidden = dev;
      refreshDevicesBtn.hidden = !dev;
      tabPreviewBtn.className = dev ? 'btn' : 'btn btn-primary';
      tabDevicesBtn.className = dev ? 'btn btn-primary' : 'btn';
      if (dev) loadDevices().catch(e => setStatus(e.message, 'err'));
    }

    tabPreviewBtn.addEventListener('click', () => showTab('preview'));
    tabDevicesBtn.addEventListener('click', () => showTab('devices'));
    refreshDevicesBtn.addEventListener('click', () => loadDevices().catch(e => setStatus(e.message, 'err')));

    loadAll().catch(e => setStatus(e.message, 'err'));
  </script>
<?php endif; ?>
</body>
</html>
