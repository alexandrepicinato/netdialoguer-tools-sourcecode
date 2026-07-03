const els = {
  mode: document.querySelector('#modeSelect'),
  profile: document.querySelector('#profileSelect'),
  unitType: document.querySelector('#unitTypeSelect'),
  target: document.querySelector('#targetInput'),
  cidr: document.querySelector('#cidrInput'),
  resolver: document.querySelector('#resolverInput'),
  ports: document.querySelector('#portsInput'),
  udpPorts: document.querySelector('#udpPortsInput'),
  prompt: document.querySelector('#promptInput'),
  useAi: document.querySelector('#useAiInput'),
  create: document.querySelector('#createJobBtn'),
  sendAi: document.querySelector('#sendAiBtn'),
  downloadJson: document.querySelector('#downloadJsonBtn'),
  copyJson: document.querySelector('#copyJsonBtn'),
  history: document.querySelector('#historyList'),
  refresh: document.querySelector('#refreshHistory'),
  health: document.querySelector('#healthBtn'),
  meta: document.querySelector('#jobMeta'),
  badge: document.querySelector('#statusBadge'),
  progress: document.querySelector('#progressBar'),
  metrics: document.querySelector('#metricsBox'),
  testResult: document.querySelector('#testResultBox'),
  ai: document.querySelector('#aiResponse'),
  events: document.querySelector('#eventsBox'),
  cidrCount: document.querySelector('#cidrCount'),
  phoneMode: document.querySelector('#phoneMode'),
  phoneStatus: document.querySelector('#phoneStatus'),
  mobileSummary: document.querySelector('#mobileSummary'),
  newPanel: document.querySelector('#newPanel'),
  historyPanel: document.querySelector('#historyPanel'),
  resultPanel: document.querySelector('#resultPanel'),
};

let currentJobId = null;
let currentJob = null;
let pollTimer = null;
let historyCache = [];

async function api(url, options = {}) {
  const response = await fetch(url, options);
  const data = await response.json().catch(() => null);
  if (!response.ok || !data) throw new Error(data?.error || `Erro HTTP ${response.status}`);
  if (data.ok === false) throw new Error(data.error || 'Erro desconhecido');
  return data;
}

function parseList(value) {
  return value.split(/[\s,]+/).map(x => x.trim()).filter(Boolean);
}

function esc(value) {
  return String(value ?? '')
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;')
    .replaceAll("'", '&#039;');
}

function metric(label, value) {
  return `<div class="metric"><span>${esc(label)}</span><b>${esc(value ?? 'N/D')}</b></div>`;
}

function safeJson(text) {
  try { return JSON.parse(text); } catch { return null; }
}

function setStatus(job) {
  const status = job?.status || 'queued';
  els.badge.textContent = status.toUpperCase();
  els.badge.className = `badge ${status}`;
  els.progress.style.width = `${job?.progress || 0}%`;
  els.phoneStatus.textContent = `${status} ${job?.progress || 0}%`;
}

function renderJob(job) {
  currentJob = job;
  currentJobId = job.id;
  setStatus(job);

  const title = job.target || job.cidr || 'diagnóstico geral';
  els.meta.textContent = `${job.mode} · ${title} · IA automática: ${Number(job.use_ai) ? 'sim' : 'não'} · ${job.current_step || job.status}`;
  els.phoneMode.textContent = job.mode;

  const result = job.result_json ? safeJson(job.result_json) : null;
  const summary = result?.summary_flags || {};
  const openPorts = result?.tcp_scan?.open_ports?.join(', ') || result?.unit_result?.open_ports?.join?.(', ') || collectRangeOpenPorts(result) || 'N/D';

  els.metrics.innerHTML = [
    metric('Modo', job.mode),
    metric('Unitário', result?.unit_type || 'N/D'),
    metric('Destino', title),
    metric('IA automática', Number(job.use_ai) ? 'Ativada' : 'Desativada'),
    metric('Severidade', summary.severity || 'N/D'),
    metric('Progresso', `${job.progress}%`),
    metric('Portas abertas', openPorts),
    metric('Duração', result?.duration_ms ? `${result.duration_ms} ms` : 'N/D'),
    metric('Status', job.status),
  ].join('');

  els.testResult.innerHTML = result ? renderTechnicalResult(result) : renderWaitingResult(job);
  els.ai.textContent = job.ai_response || job.error_text || 'Aguardando processamento. Depois de concluído, você pode enviar o JSON técnico para IA pelo botão acima.';
  els.events.innerHTML = (job.events || [])
    .map(ev => `<div><b>${esc(ev.created_at)}</b> [${esc(ev.level)}] ${esc(ev.message)}</div>`)
    .join('') || 'Sem eventos.';
  els.mobileSummary.textContent = (job.ai_response || job.current_step || 'Aguardando').slice(0, 500);

  const doneWithJson = job.status === 'done' && !!job.result_json;
  els.sendAi.disabled = !doneWithJson;
  els.downloadJson.disabled = !doneWithJson;
  els.copyJson.disabled = !doneWithJson;

  if (['queued', 'running'].includes(job.status) || job.ai_pending || ['IA aguardando worker', 'IA em processamento pelo worker'].includes(job.current_step)) startPolling(job.id);
  else stopPolling();
}

function renderWaitingResult(job) {
  return `<div class="json-hint">Status atual: ${esc(job.current_step || job.status || 'aguardando')}. O resultado técnico aparecerá aqui assim que o worker salvar o JSON no banco.</div>`;
}

function renderTechnicalResult(result) {
  if (result.mode === 'unit_test') return renderUnitResult(result);
  if (result.mode === 'range_scan') return renderRangeResult(result);
  if (result.mode === 'host_full' || result.mode === 'port_scan') return renderHostResult(result);
  if (result.mode === 'general_full') return renderGeneralResult(result);
  return section('Resultado técnico', result, true) + rawJsonSection(result);
}

function renderUnitResult(result) {
  const type = result.unit_type || 'unit_test';
  let html = `<div class="json-hint">Teste unitário executado: <b>${esc(type)}</b></div>`;
  html += renderBestSummary(result.unit_result);
  html += section(`Resultado unitário: ${type}`, result.unit_result, true);
  html += rawJsonSection(result);
  return html;
}

function renderHostResult(result) {
  let html = '';
  html += renderBestSummary(result);
  if (result.dns) html += section('DNS', result.dns);
  if (result.route) html += section('Rota local até o destino', result.route);
  if (result.ping) html += section('Ping / ICMP', result.ping);
  if (result.traceroute) html += section('TraceRoute', result.traceroute);
  if (result.tcp_scan) html += renderTcpTable(result.tcp_scan);
  if (result.udp_probe) html += section('UDP probe', result.udp_probe);
  if (result.http_https) html += section('HTTP/HTTPS', result.http_https);
  if (result.hosting) html += section('Hosting fingerprint', result.hosting);
  if (result.mtr) html += section('MTR', result.mtr);
  if (result.mtu_probe) html += section('MTU probe', result.mtu_probe);
  html += rawJsonSection(result);
  return html;
}

function renderGeneralResult(result) {
  let html = '';
  html += renderBestSummary(result);
  if (result.system) html += section('Sistema', result.system);
  if (result.local_network) html += section('Rede local / Interfaces / Rotas', result.local_network);
  if (result.dns_checks) html += section('DNS geral', result.dns_checks);
  if (result.latency_checks) html += section('Latências gerais', result.latency_checks);
  if (result.tcp_services) html += section('Serviços TCP conhecidos', result.tcp_services);
  if (result.http_services) html += section('HTTP/HTTPS conhecidos', result.http_services);
  if (result.mtr) html += section('MTR', result.mtr);
  if (result.mtu_probe) html += section('MTU probe', result.mtu_probe);
  html += rawJsonSection(result);
  return html;
}

function renderRangeResult(result) {
  const rows = (result.results || []).map(row => `
    <tr>
      <td>${esc(row.host)}</td>
      <td>${row.is_up ? '<span class="status-open">UP</span>' : '<span class="status-bad">DOWN/FILTRADO</span>'}</td>
      <td>${esc(row.ping?.parsed?.avg_ms ?? 'N/D')}</td>
      <td>${esc((row.open_ports || []).join(', ') || 'nenhuma')}</td>
    </tr>
  `).join('');
  let html = renderBestSummary(result);
  html += `<details class="test-section" open><summary>Hosts do range</summary><table class="result-table"><thead><tr><th>IP</th><th>Status</th><th>Ping médio ms</th><th>Portas abertas</th></tr></thead><tbody>${rows}</tbody></table></details>`;
  html += rawJsonSection(result);
  return html;
}

function renderBestSummary(data) {
  if (!data || typeof data !== 'object') return '';
  const ping = data.ping?.parsed || data.parsed || {};
  const tcp = data.tcp_scan || data;
  const summary = data.summary || data.summary_flags || {};
  const items = [];
  if (summary.severity) items.push(metric('Severidade', summary.severity));
  if (ping.packet_loss_percent !== undefined && ping.packet_loss_percent !== null) items.push(metric('Perda ICMP', `${ping.packet_loss_percent}%`));
  if (ping.avg_ms !== undefined && ping.avg_ms !== null) items.push(metric('Latência média', `${ping.avg_ms} ms`));
  if (ping.jitter_mdev_ms !== undefined && ping.jitter_mdev_ms !== null) items.push(metric('Jitter', `${ping.jitter_mdev_ms} ms`));
  if (tcp.open_count !== undefined) items.push(metric('TCP abertas', tcp.open_count));
  if (Array.isArray(tcp.open_ports)) items.push(metric('Portas abertas', tcp.open_ports.join(', ') || 'nenhuma'));
  if (data.duration_ms) items.push(metric('Duração', `${data.duration_ms} ms`));
  if (!items.length) return '';
  return `<div class="metrics">${items.join('')}</div>`;
}

function renderTcpTable(scan) {
  const rows = (scan.checks || []).map(check => {
    const statusClass = check.status === 'open' ? 'status-open' : 'status-bad';
    return `<tr><td>${esc(check.host || '')}</td><td>${esc(check.port)}</td><td><span class="${statusClass}">${esc(check.status)}</span></td><td>${esc(check.latency_ms ?? 'N/D')}</td><td>${esc(check.error || '')}</td></tr>`;
  }).join('');
  return `<details class="test-section" open><summary>TCP scan (${esc(scan.open_count ?? 0)} abertas de ${esc(scan.count ?? 0)})</summary><table class="result-table"><thead><tr><th>Host</th><th>Porta</th><th>Status</th><th>Latência ms</th><th>Erro</th></tr></thead><tbody>${rows}</tbody></table></details>`;
}

function section(title, value, open = false) {
  return `<details class="test-section" ${open ? 'open' : ''}><summary>${esc(title)}</summary><pre>${esc(JSON.stringify(value, null, 2))}</pre></details>`;
}

function rawJsonSection(result) {
  return `<div class="raw-json-title"><b>JSON bruto salvo no banco</b><span class="json-hint">Use Exportar JSON para baixar arquivo.</span></div>${section('Ver JSON bruto completo', result, false)}`;
}

function collectRangeOpenPorts(result) {
  if (!result || result.mode !== 'range_scan') return '';
  const items = [];
  for (const row of result.results || []) if (row.open_ports?.length) items.push(`${row.host}: ${row.open_ports.join('/')}`);
  return items.slice(0, 5).join(' · ');
}

async function createJob() {
  const payload = {
    mode: els.mode.value,
    profile: els.profile.value,
    unit_type: els.unitType.value,
    target: els.target.value.trim(),
    cidr: els.cidr.value.trim(),
    resolver: els.resolver.value.trim(),
    ports: parseList(els.ports.value),
    udp_ports: parseList(els.udpPorts.value),
    prompt: els.prompt.value.trim(),
    use_ai: els.useAi.checked,
    options: { scan_ports: true, use_ai: els.useAi.checked, unit_type: els.unitType.value },
  };

  els.create.disabled = true;
  els.create.textContent = 'Criando...';
  try {
    const data = await api('api/jobs.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) });
    renderJob(data.job);
    loadHistory();
    startPolling(data.job.id);
  } catch (e) {
    alert(e.message);
  } finally {
    els.create.disabled = false;
    els.create.textContent = '➤ Criar análise';
  }
}

async function sendCurrentToAi() {
  if (!currentJobId) return;
  els.sendAi.disabled = true;
  els.sendAi.textContent = 'Enviando para IA...';
  try {
    const data = await api('api/analyze-job.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ id: currentJobId }) });
    renderJob(data.job);
    loadHistory();
    startPolling(currentJobId);
  } catch (e) {
    alert(e.message);
  } finally {
    els.sendAi.textContent = 'Enviar resultado para IA';
    els.sendAi.disabled = !(currentJob && currentJob.status === 'done' && currentJob.result_json);
  }
}

function downloadCurrentJson() {
  if (!currentJobId || !currentJob?.result_json) return;
  // Endpoint backend com Content-Disposition. Funciona mesmo quando Clipboard API não funciona em HTTP.
  window.location.href = `api/job-json.php?id=${encodeURIComponent(currentJobId)}`;
}

async function copyCurrentJson() {
  if (!currentJob?.result_json) return;
  try {
    if (navigator.clipboard && window.isSecureContext) {
      await navigator.clipboard.writeText(currentJob.result_json);
    } else {
      fallbackCopy(currentJob.result_json);
    }
    els.copyJson.textContent = 'Copiado';
  } catch (e) {
    fallbackCopy(currentJob.result_json);
    els.copyJson.textContent = 'Copiado';
  }
  setTimeout(() => els.copyJson.textContent = 'Copiar JSON', 1500);
}

function fallbackCopy(text) {
  const area = document.createElement('textarea');
  area.value = text;
  area.style.position = 'fixed';
  area.style.left = '-9999px';
  document.body.appendChild(area);
  area.focus();
  area.select();
  document.execCommand('copy');
  document.body.removeChild(area);
}

async function loadJob(id) {
  const data = await api(`api/jobs.php?id=${encodeURIComponent(id)}`);
  renderJob(data.job);
}

async function loadHistory() {
  try {
    const data = await api('api/jobs.php?limit=40');
    historyCache = data.jobs || [];
    els.history.innerHTML = historyCache.map(j => `
      <div class="history-item" data-id="${esc(j.id)}">
        <div><strong>${esc(j.mode)} · ${esc(j.target || j.cidr || 'geral')}</strong><span>${esc(j.created_at)} · IA automática: ${Number(j.use_ai) ? 'sim' : 'não'} · ${esc(j.current_step || j.status)}</span></div>
        <span>${esc(j.status)} · ${j.progress}%</span>
      </div>
    `).join('') || '<p class="subtitle">Nenhum job criado.</p>';
  } catch (e) {
    els.history.innerHTML = `<p class="subtitle">${esc(e.message)}</p>`;
  }
}

function startPolling(id) {
  stopPolling();
  pollTimer = setInterval(() => loadJob(id).catch(console.error), 2500);
}
function stopPolling() {
  if (pollTimer) clearInterval(pollTimer);
  pollTimer = null;
}

async function loadOptions() {
  const data = await api('api/options.php');
  els.cidrCount.textContent = String((data.allowed_cidrs || []).length);
}

function updateModeFields() {
  const mode = els.mode.value;
  const unit = els.unitType.value;
  const unitTargetless = ['system_snapshot', 'local_network', 'general_dns', 'general_latency'];
  document.querySelector('.unit-field').style.display = mode === 'unit_test' ? 'block' : 'none';
  els.target.closest('.field').style.display = (['host_full', 'port_scan'].includes(mode) || (mode === 'unit_test' && !unitTargetless.includes(unit))) ? 'block' : 'none';
  els.cidr.closest('.field').style.display = mode === 'range_scan' ? 'block' : 'none';
  els.resolver.closest('.field').style.display = (['host_full', 'general_full'].includes(mode) || (mode === 'unit_test' && ['dns', 'route', 'hosting', 'general_dns'].includes(unit))) ? 'block' : 'none';
  els.udpPorts.closest('.field').style.display = (['host_full', 'port_scan'].includes(mode) || (mode === 'unit_test' && unit === 'udp_probe')) ? 'block' : 'none';
  els.ports.closest('.field').style.display = (['host_full', 'port_scan', 'range_scan'].includes(mode) || (mode === 'unit_test' && ['tcp_port', 'tcp_scan'].includes(unit))) ? 'block' : 'none';
  els.profile.closest('select').disabled = mode === 'unit_test' && !['tcp_scan'].includes(unit);
}

els.create.addEventListener('click', createJob);
els.sendAi.addEventListener('click', sendCurrentToAi);
els.downloadJson.addEventListener('click', downloadCurrentJson);
els.copyJson.addEventListener('click', copyCurrentJson);
els.refresh.addEventListener('click', loadHistory);
els.history.addEventListener('click', e => {
  const item = e.target.closest('.history-item');
  if (item) loadJob(item.dataset.id);
});
els.mode.addEventListener('change', updateModeFields);
els.unitType.addEventListener('change', updateModeFields);
els.health.addEventListener('click', async () => {
  try {
    const health = await api('api/health.php');
    alert(`DB: ${health.database.ok ? 'OK' : health.database.error}\nOllama: ${health.ollama.ok ? 'OK' : health.ollama.error}\nOllama é opcional: ${health.ollama.optional ? 'sim' : 'não'}`);
  } catch (e) {
    alert(e.message);
  }
});

document.querySelectorAll('.nav-item').forEach(button => button.addEventListener('click', () => {
  document.querySelectorAll('.nav-item').forEach(x => x.classList.remove('active'));
  button.classList.add('active');
  const panel = button.dataset.panel;
  els.newPanel.classList.toggle('hidden', panel !== 'new');
  els.historyPanel.classList.toggle('hidden', panel !== 'history');
  els.resultPanel.scrollIntoView({ behavior: 'smooth', block: 'start' });
}));

document.querySelector('#prevJob').addEventListener('click', () => {
  if (!historyCache.length || !currentJobId) return;
  const index = historyCache.findIndex(j => j.id === currentJobId);
  const next = historyCache[Math.min(historyCache.length - 1, index + 1)];
  if (next) loadJob(next.id);
});
document.querySelector('#nextJob').addEventListener('click', () => {
  if (!historyCache.length || !currentJobId) return;
  const index = historyCache.findIndex(j => j.id === currentJobId);
  const next = historyCache[Math.max(0, index - 1)];
  if (next) loadJob(next.id);
});

updateModeFields();
loadOptions().catch(console.error);
loadHistory().catch(console.error);
