<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/ai.php';

if (!ai_feature_enabled()) {
    return;
}
if (!isset($_SESSION['ai_csrf'])) {
    $_SESSION['ai_csrf'] = bin2hex(random_bytes(32));
}

$aiConfiguration = ai_configuration();
$aiConfigured = ai_is_configured($aiConfiguration);
$aiEndpoint = rtrim($appBasePath, '/') . '/api/ai.php';
$aiEscape = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
?>
<style>
  .ai-assistant { margin-top: 20px; }
  .ai-assistant-actions { display: flex; flex-wrap: wrap; gap: 9px; }
  .ai-assistant-output { margin: 12px 0 0; color: #b7c5d5; font-size: 13px; line-height: 1.65; white-space: pre-wrap; overflow-wrap: anywhere; }
  .ai-assistant-status { margin: 10px 0 0; color: #8291a6; font-size: 12px; }
  .ai-assistant-status.error { color: #fca5a5; }
  .ai-assistant-unconfigured { color: #fbbf24; }
  .ai-assistant button:disabled { cursor: wait; opacity: .65; }
</style>
<section class="dashboard-stock-panel ai-assistant" id="ai-assistant"
  data-endpoint="<?= $aiEscape($aiEndpoint) ?>"
  data-csrf="<?= $aiEscape($_SESSION['ai_csrf']) ?>"
  aria-labelledby="ai-assistant-title">
  <header>
    <div>
      <p class="dashboard-stock-kicker">ASISTENTE INTERNO</p>
      <h2 id="ai-assistant-title">Asistente OmniStock</h2>
      <p>Consultas acotadas con datos agregados de ventas e inventario.</p>
    </div>
  </header>
  <?php if (!$aiConfigured): ?>
    <p class="ai-assistant-status ai-assistant-unconfigured" role="status">IA no configurada. Revisa las variables del servidor.</p>
  <?php else: ?>
    <div class="ai-assistant-actions" aria-label="Acciones del asistente">
      <button class="btn btn-secondary" type="button" data-ai-action="sales_summary">Resumen de ventas</button>
      <button class="btn btn-secondary" type="button" data-ai-action="low_stock">Stock bajo</button>
      <button class="btn btn-secondary" type="button" data-ai-action="restock_suggestions">Sugerencias de reposición</button>
    </div>
    <p class="ai-assistant-status" id="ai-assistant-status" role="status" aria-live="polite">Elige una acción para generar un análisis.</p>
    <p class="ai-assistant-output" id="ai-assistant-output" aria-live="polite"></p>
    <script>
      (() => {
        const panel = document.querySelector('#ai-assistant');
        const status = document.querySelector('#ai-assistant-status');
        const output = document.querySelector('#ai-assistant-output');
        const buttons = [...panel.querySelectorAll('[data-ai-action]')];
        buttons.forEach((button) => {
          button.addEventListener('click', async () => {
            buttons.forEach((item) => { item.disabled = true; });
            status.classList.remove('error');
            status.textContent = 'Consultando el asistente…';
            output.textContent = '';
            try {
              const response = await fetch(panel.dataset.endpoint, {
                method: 'POST',
                headers: {
                  Accept: 'application/json',
                  'Content-Type': 'application/json',
                  'X-CSRF-Token': panel.dataset.csrf,
                },
                body: JSON.stringify({ action: button.dataset.aiAction }),
              });
              const payload = await response.json();
              if (!response.ok) throw new Error(payload.error || 'No se pudo completar la consulta.');
              output.textContent = payload.response;
              status.textContent = 'Análisis generado.';
            } catch (error) {
              status.classList.add('error');
              status.textContent = error.message || 'No se pudo completar la consulta.';
            } finally {
              buttons.forEach((item) => { item.disabled = false; });
            }
          });
        });
      })();
    </script>
  <?php endif; ?>
</section>
