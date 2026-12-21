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
        <span>Podgląd na żywo z <code>OqlosRenderer</code></span>
        <button id="refreshPreviewBtn" class="btn" type="button">Odśwież podgląd z JSON</button>
      </div>
      <iframe id="previewFrame" title="Podgląd oqlos.com"></iframe>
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

    loadAll().catch(e => setStatus(e.message, 'err'));
  </script>
<?php endif; ?>
</body>
</html>
