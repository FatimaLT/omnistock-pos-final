<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/app_paths.php';

start_user_session();
require_admin_user();

$pdo = database_connection();
$appBasePath = app_base_path();

// Obtener datos para gráficos
$periodo = $_GET['periodo'] ?? '7days';
$fechaInicio = match($periodo) {
  '7days' => date('Y-m-d', strtotime('-7 days')),
  '30days' => date('Y-m-d', strtotime('-30 days')),
  '90days' => date('Y-m-d', strtotime('-90 days')),
  default => date('Y-m-d', strtotime('-7 days')),
};
$fechaFin = date('Y-m-d');

// Obtener datos de ventas por día
$ventasStmt = $pdo->prepare('
  SELECT 
    DATE(fecha_venta) as fecha,
    COUNT(*) as cantidad_ventas,
    SUM(total) as total_ventas
  FROM ventas
  WHERE DATE(fecha_venta) BETWEEN :fecha_inicio AND :fecha_fin
  GROUP BY DATE(fecha_venta)
  ORDER BY DATE(fecha_venta) ASC
');
$ventasStmt->execute([
  ':fecha_inicio' => $fechaInicio,
  ':fecha_fin' => $fechaFin,
]);
$ventasPorDia = $ventasStmt->fetchAll(PDO::FETCH_ASSOC);

// Obtener productos más vendidos
$topProductosStmt = $pdo->prepare('
  SELECT 
    p.nombre,
    SUM(dv.cantidad) as cantidad_vendida,
    SUM(dv.cantidad * dv.precio_unitario) as ingresos
  FROM detalle_ventas dv
  JOIN ventas v ON dv.venta_id = v.id
  JOIN productos p ON dv.producto_id = p.id
  WHERE DATE(v.fecha_venta) BETWEEN :fecha_inicio AND :fecha_fin
  GROUP BY p.id
  ORDER BY cantidad_vendida DESC
  LIMIT 5
');
$topProductosStmt->execute([
  ':fecha_inicio' => $fechaInicio,
  ':fecha_fin' => $fechaFin,
]);
$topProductos = $topProductosStmt->fetchAll(PDO::FETCH_ASSOC);

// Obtener datos de métodos de pago
$pagosStmt = $pdo->prepare('
  SELECT 
    metodo_pago as tipo_pago,
    COUNT(*) as cantidad,
    SUM(total) as monto
  FROM ventas
  WHERE DATE(fecha_venta) BETWEEN :fecha_inicio AND :fecha_fin
  GROUP BY metodo_pago
');
$pagosStmt->execute([
  ':fecha_inicio' => $fechaInicio,
  ':fecha_fin' => $fechaFin,
]);
$datosPagos = $pagosStmt->fetchAll(PDO::FETCH_ASSOC);

// Obtener totales resumen
$resumenStmt = $pdo->prepare('
  SELECT 
    COUNT(DISTINCT id) as total_ventas,
    SUM(total) as total_ingresos,
    AVG(total) as ticket_promedio,
    COUNT(DISTINCT id) as ventas_completadas
  FROM ventas
  WHERE DATE(fecha_venta) BETWEEN :fecha_inicio AND :fecha_fin
');
$resumenStmt->execute([
  ':fecha_inicio' => $fechaInicio,
  ':fecha_fin' => $fechaFin,
]);
$resumen = $resumenStmt->fetch(PDO::FETCH_ASSOC);
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#080D19">
  <title>Dashboard · OmniStock POS</title>
  <script src="<?= htmlspecialchars($appBasePath, ENT_QUOTES, 'UTF-8') ?>/assets/js/theme-toggle.js"></script>
  <link rel="stylesheet" href="<?= htmlspecialchars($appBasePath, ENT_QUOTES, 'UTF-8') ?>/assets/css/theme-modern.css">
  <link rel="stylesheet" href="<?= htmlspecialchars($appBasePath, ENT_QUOTES, 'UTF-8') ?>/assets/css/theme-toggle.css">
  <link rel="stylesheet" href="<?= htmlspecialchars($appBasePath, ENT_QUOTES, 'UTF-8') ?>/assets/css/premium-admin.css">
</head>
<body class="theme-modern-page omni-premium-dashboard">
  <header class="navbar">
    <div class="container">
      <div class="navbar-brand">
        <svg viewBox="0 0 100 100" xmlns="http://www.w3.org/2000/svg">
          <circle cx="50" cy="50" r="48" fill="url(#logoGradient)" opacity="0.1" stroke="#06b6d4" stroke-width="2"/>
          <defs>
            <linearGradient id="logoGradient" x1="0%" y1="0%" x2="100%" y2="100%">
              <stop offset="0%" style="stop-color:#06b6d4;stop-opacity:1" />
              <stop offset="100%" style="stop-color:#0891b2;stop-opacity:1" />
            </linearGradient>
          </defs>
          <g transform="translate(50, 50)">
            <circle cx="-15" cy="20" r="4" fill="#06b6d4"/>
            <circle cx="15" cy="20" r="4" fill="#06b6d4"/>
            <path d="M -20 15 L -18 -8 L 18 -8 L 20 15 Z" fill="none" stroke="#06b6d4" stroke-width="2.5" stroke-linejoin="round"/>
          </g>
        </svg>
        OmniStock
      </div>
      <div class="theme-header-actions">
        <?php require __DIR__ . '/../components/atoms/theme-toggle.php'; ?>
      </div>
    </div>
  </header>

  <main class="container dashboard-content">
    <div class="dashboard-header">
      <h1>Dashboard de Ventas</h1>
      <p>Período: <?= htmlspecialchars($fechaInicio, ENT_QUOTES, 'UTF-8') ?> a <?= htmlspecialchars($fechaFin, ENT_QUOTES, 'UTF-8') ?></p>
    </div>

    <div class="dashboard-controls">
      <a href="?periodo=7days" class="btn btn-secondary" style="<?= $periodo === '7days' ? 'background: var(--accent-cyan); color: var(--primary-dark);' : '' ?>">
        Últimos 7 días
      </a>
      <a href="?periodo=30days" class="btn btn-secondary" style="<?= $periodo === '30days' ? 'background: var(--accent-cyan); color: var(--primary-dark);' : '' ?>">
        Últimos 30 días
      </a>
      <a href="?periodo=90days" class="btn btn-secondary" style="<?= $periodo === '90days' ? 'background: var(--accent-cyan); color: var(--primary-dark);' : '' ?>">
        Últimos 90 días
      </a>
      <a href="<?= htmlspecialchars($appBasePath, ENT_QUOTES, 'UTF-8') ?>/admin/" class="btn btn-info" style="margin-left: auto;">
        ← Volver
      </a>
    </div>

    <!-- Tarjetas de estadísticas -->
    <div class="stat-cards">
      <div class="stat-card">
        <div class="stat-label">💰 Total de Ingresos</div>
        <div class="stat-value">$<?= number_format((float)($resumen['total_ingresos'] ?? 0), 2) ?></div>
      </div>
      <div class="stat-card">
        <div class="stat-label">📦 Total de Ventas</div>
        <div class="stat-value"><?= htmlspecialchars((string)($resumen['total_ventas'] ?? 0), ENT_QUOTES, 'UTF-8') ?></div>
      </div>
      <div class="stat-card">
        <div class="stat-label">📋 Ticket Promedio</div>
        <div class="stat-value">$<?= number_format((float)($resumen['ticket_promedio'] ?? 0), 2) ?></div>
      </div>
      <div class="stat-card">
        <div class="stat-label">✅ Ventas Completadas</div>
        <div class="stat-value"><?= htmlspecialchars((string)($resumen['ventas_completadas'] ?? 0), ENT_QUOTES, 'UTF-8') ?></div>
      </div>
    </div>

    <!-- Gráficos -->
    <div class="charts-grid">
      <!-- Gráfico de Ventas por Día -->
      <div class="chart-container">
        <div class="chart-title">Ventas por Día</div>
        <canvas id="ventasChart" role="img" aria-label="Ventas por día"></canvas>
      </div>

      <!-- Gráfico de Métodos de Pago -->
      <div class="chart-container">
        <div class="chart-title">Métodos de Pago</div>
        <canvas id="pagosChart" role="img" aria-label="Distribución de métodos de pago"></canvas>
        <div class="canvas-legend" id="pagosLegend" aria-label="Detalle de métodos de pago"></div>
      </div>

      <!-- Gráfico de Productos Top -->
      <div class="chart-container">
        <div class="chart-title">Productos Más Vendidos</div>
        <canvas id="productosChart" role="img" aria-label="Productos más vendidos"></canvas>
      </div>
    </div>

    <section class="dashboard-stock-panel" aria-labelledby="dashboard-stock-title">
      <header>
        <div>
          <p class="dashboard-stock-kicker">CONTROL DE INVENTARIO</p>
          <h2 id="dashboard-stock-title">Stock bajo</h2>
          <p>Productos que requieren atención y estado de reabastecimiento.</p>
        </div>
        <a class="dashboard-stock-link" href="<?= htmlspecialchars($appBasePath, ENT_QUOTES, 'UTF-8') ?>/admin/index.php">Abrir catálogo <span aria-hidden="true">↗</span></a>
      </header>
      <p class="dashboard-stock-status" id="dashboard-stock-status" role="status" aria-live="polite">Consultando productos con stock crítico…</p>
      <ul class="dashboard-stock-list" id="dashboard-stock-list" hidden></ul>
    </section>
    <?php require __DIR__ . '/_ai-assistant.php'; ?>
  </main>

  <script>
    const salesByDay = <?= json_encode($ventasPorDia, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
    const paymentMethods = <?= json_encode($datosPagos, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
    const topProducts = <?= json_encode($topProductos, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
    const chartColors = ['#22d3ee', '#34d399', '#fbbf24', '#818cf8', '#fb7185'];
    const chartText = '#8291a6';
    const chartGrid = 'rgba(148, 163, 184, .14)';

    function prepareCanvas(canvas) {
      const bounds = canvas.getBoundingClientRect();
      const ratio = window.devicePixelRatio || 1;
      canvas.width = Math.max(1, Math.round(bounds.width * ratio));
      canvas.height = Math.max(1, Math.round(bounds.height * ratio));
      const context = canvas.getContext('2d');
      context.setTransform(ratio, 0, 0, ratio, 0, 0);
      context.clearRect(0, 0, bounds.width, bounds.height);
      return { context, width: bounds.width, height: bounds.height };
    }

    function drawSalesChart() {
      const canvas = document.querySelector('#ventasChart');
      const { context: ctx, width, height } = prepareCanvas(canvas);
      const values = salesByDay.map((sale) => Number(sale.total_ventas) || 0);
      const max = Math.max(1, ...values);
      const left = 50;
      const right = 12;
      const top = 14;
      const bottom = 28;
      const chartWidth = Math.max(1, width - left - right);
      const chartHeight = Math.max(1, height - top - bottom);

      ctx.font = '10px system-ui, sans-serif';
      ctx.textBaseline = 'middle';
      for (let line = 0; line <= 3; line++) {
        const y = top + chartHeight * line / 3;
        ctx.strokeStyle = chartGrid;
        ctx.beginPath();
        ctx.moveTo(left, y);
        ctx.lineTo(width - right, y);
        ctx.stroke();
        ctx.fillStyle = chartText;
        ctx.textAlign = 'right';
        ctx.fillText(`$${Math.round(max * (1 - line / 3)).toLocaleString('es-MX')}`, left - 8, y);
      }

      if (!values.length || values.every((value) => value === 0)) {
        ctx.fillStyle = chartText;
        ctx.textAlign = 'center';
        ctx.fillText('Sin ventas en este período', width / 2, height / 2);
        return;
      }

      const points = values.map((value, index) => ({
        x: left + (values.length < 2 ? chartWidth / 2 : chartWidth * index / (values.length - 1)),
        y: top + chartHeight * (1 - value / max),
      }));
      const gradient = ctx.createLinearGradient(0, top, 0, height - bottom);
      gradient.addColorStop(0, 'rgba(34, 211, 238, .24)');
      gradient.addColorStop(1, 'rgba(34, 211, 238, 0)');
      ctx.beginPath();
      ctx.moveTo(points[0].x, height - bottom);
      points.forEach((point) => ctx.lineTo(point.x, point.y));
      ctx.lineTo(points[points.length - 1].x, height - bottom);
      ctx.closePath();
      ctx.fillStyle = gradient;
      ctx.fill();

      ctx.beginPath();
      points.forEach((point, index) => {
        if (index === 0) ctx.moveTo(point.x, point.y);
        else ctx.lineTo(point.x, point.y);
      });
      ctx.strokeStyle = '#22d3ee';
      ctx.lineWidth = 2;
      ctx.stroke();
      points.forEach((point) => {
        ctx.beginPath();
        ctx.arc(point.x, point.y, 3, 0, Math.PI * 2);
        ctx.fillStyle = '#22d3ee';
        ctx.fill();
      });

      ctx.fillStyle = chartText;
      ctx.textAlign = 'center';
      const step = Math.max(1, Math.ceil(salesByDay.length / 7));
      salesByDay.forEach((sale, index) => {
        if (index % step !== 0 && index !== salesByDay.length - 1) return;
        const label = String(sale.fecha || '').slice(5).replace('-', '/');
        ctx.fillText(label, points[index].x, height - 11);
      });
    }

    function drawPaymentChart() {
      const canvas = document.querySelector('#pagosChart');
      const { context: ctx, width, height } = prepareCanvas(canvas);
      const values = paymentMethods.map((payment) => Math.max(0, Number(payment.cantidad) || 0));
      const total = values.reduce((sum, value) => sum + value, 0);
      const radius = Math.max(25, Math.min(width * .29, height * .37));
      const centerX = width / 2;
      const centerY = height / 2;

      let start = -Math.PI / 2;
      values.forEach((value, index) => {
        if (!total) return;
        const end = start + Math.PI * 2 * value / total;
        ctx.beginPath();
        ctx.arc(centerX, centerY, radius, start, end);
        ctx.arc(centerX, centerY, radius * .62, end, start, true);
        ctx.closePath();
        ctx.fillStyle = chartColors[index % chartColors.length];
        ctx.fill();
        start = end;
      });

      ctx.textAlign = 'center';
      ctx.textBaseline = 'middle';
      ctx.fillStyle = '#e8eef6';
      ctx.font = '700 20px system-ui, sans-serif';
      ctx.fillText(String(total), centerX, centerY - 5);
      ctx.fillStyle = chartText;
      ctx.font = '10px system-ui, sans-serif';
      ctx.fillText('ventas', centerX, centerY + 13);

      const legend = document.querySelector('#pagosLegend');
      legend.replaceChildren();
      paymentMethods.forEach((payment, index) => {
        const item = document.createElement('span');
        item.className = 'canvas-legend-item';
        const swatch = document.createElement('i');
        swatch.style.backgroundColor = chartColors[index % chartColors.length];
        const label = document.createElement('span');
        label.textContent = `${payment.tipo_pago || 'Otro'} · ${Number(payment.cantidad) || 0}`;
        item.append(swatch, label);
        legend.append(item);
      });
      if (!paymentMethods.length) {
        const empty = document.createElement('span');
        empty.className = 'canvas-legend-empty';
        empty.textContent = 'Sin métodos de pago registrados.';
        legend.append(empty);
      }
    }

    function drawProductsChart() {
      const canvas = document.querySelector('#productosChart');
      const { context: ctx, width, height } = prepareCanvas(canvas);
      if (!topProducts.length) {
        ctx.fillStyle = chartText;
        ctx.font = '11px system-ui, sans-serif';
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillText('Aún no hay productos vendidos', width / 2, height / 2);
        return;
      }

      const rows = topProducts.slice(0, 5);
      const max = Math.max(1, ...rows.map((product) => Number(product.cantidad_vendida) || 0));
      const labelWidth = Math.min(115, width * .34);
      const valueWidth = 38;
      const barStart = labelWidth + 8;
      const barWidth = Math.max(1, width - barStart - valueWidth);
      const rowHeight = height / rows.length;
      ctx.font = '10px system-ui, sans-serif';
      ctx.textBaseline = 'middle';
      rows.forEach((product, index) => {
        const y = rowHeight * index + rowHeight / 2;
        const label = String(product.nombre || 'Producto');
        ctx.fillStyle = '#b7c5d5';
        ctx.textAlign = 'left';
        ctx.fillText(label.length > 18 ? `${label.slice(0, 17)}…` : label, 0, y);
        ctx.fillStyle = 'rgba(148, 163, 184, .12)';
        ctx.fillRect(barStart, y - 5, barWidth, 10);
        const value = Number(product.cantidad_vendida) || 0;
        const gradient = ctx.createLinearGradient(barStart, 0, barStart + barWidth, 0);
        gradient.addColorStop(0, '#0891b2');
        gradient.addColorStop(1, '#22d3ee');
        ctx.fillStyle = gradient;
        ctx.fillRect(barStart, y - 5, barWidth * value / max, 10);
        ctx.fillStyle = chartText;
        ctx.textAlign = 'right';
        ctx.fillText(String(value), width, y);
      });
    }

    function drawCharts() {
      drawSalesChart();
      drawPaymentChart();
      drawProductsChart();
    }

    let chartResizeTimer;
    window.addEventListener('resize', () => {
      window.clearTimeout(chartResizeTimer);
      chartResizeTimer = window.setTimeout(drawCharts, 100);
    });
    drawCharts();

    (() => {
      const status = document.querySelector('#dashboard-stock-status');
      const list = document.querySelector('#dashboard-stock-list');
      const renderProducts = (products) => {
        list.replaceChildren();
        products.slice(0, 5).forEach((product) => {
          const item = document.createElement('li');
          const details = document.createElement('span');
          details.className = 'dashboard-stock-product';
          const name = document.createElement('strong');
          name.textContent = product.name || 'Producto';
          const stock = document.createElement('small');
          stock.textContent = `Existencia ${product.stock} · Mínimo ${product.minimum}`;
          details.append(name, stock);
          const state = document.createElement('span');
          state.className = product.pending_order ? 'dashboard-stock-order pending' : 'dashboard-stock-order';
          state.textContent = product.pending_order ? `En camino · #${product.pending_order}` : 'Requiere reabastecimiento';
          item.append(details, state);
          list.append(item);
        });
        list.hidden = products.length === 0;
        status.textContent = products.length
          ? `${products.length} producto${products.length === 1 ? '' : 's'} con stock crítico${products.length > 5 ? '; se muestran los primeros cinco' : ''}.`
          : 'No hay productos con stock crítico.';
      };

      fetch('../api/stock-alerts.php', { headers: { Accept: 'application/json' } })
        .then(async (response) => {
          const payload = await response.json();
          if (!response.ok) throw new Error(payload.error || 'No se pudieron cargar las alertas de stock.');
          if (!Array.isArray(payload.products)) throw new Error('La respuesta de alertas no tiene el formato esperado.');
          return payload.products;
        })
        .then(renderProducts)
        .catch((error) => {
          status.classList.add('error');
          status.textContent = error.message || 'No se pudieron cargar las alertas de stock.';
          console.error('OmniStock dashboard stock alerts:', error);
        });
    })();
  </script>
</body>
</html>
