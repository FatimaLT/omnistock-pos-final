(() => {
  const state = document.querySelector('#store-ops-state');
  const error = document.querySelector('#store-ops-error');
  const metrics = document.querySelector('#store-ops-metrics');
  const orderRows = document.querySelector('#store-ops-order-rows');
  const reviewList = document.querySelector('#store-ops-review-list');
  const briefing = document.querySelector('#store-ops-briefing');
  const refresh = document.querySelector('#store-ops-refresh');
  const aiButton = document.querySelector('#store-ops-ai');
  if (!state || !error || !metrics || !orderRows || !reviewList || !briefing || !refresh || !aiButton) return;

  const basePath = document.querySelector('meta[name="app-base-path"]')?.content.replace(/\/+$/, '') || '';
  const csrf = window.omniStockStoreOperations?.csrf || '';
  const aiCsrf = window.omniStockStoreOperations?.aiCsrf || '';
  const money = (value) => new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' }).format(Number(value) || 0);
  let latestMetrics = null;

  const node = (tag, text, className = '') => {
    const element = document.createElement(tag);
    if (text != null) element.textContent = String(text);
    if (className) element.className = className;
    return element;
  };
  const date = (value) => {
    const parsed = new Date(value);
    return Number.isNaN(parsed.getTime())
      ? 'Fecha no disponible'
      : new Intl.DateTimeFormat('es-MX', { dateStyle: 'medium', timeStyle: 'short' }).format(parsed);
  };
  const statusLabel = (value) => ({
    pendiente: 'Pendiente',
    listo: 'Listo',
    publicada: 'Publicada',
    rechazada: 'Rechazada',
    en_verificacion: 'En verificación',
    pagado: 'Pagado',
    efectivo: 'Efectivo',
    tarjeta: 'Tarjeta demo',
    transferencia: 'Transferencia',
  })[value] || value;

  function renderMetrics(data) {
    const experienceRating = data.survey_count > 0
      ? `${Number(data.average_rating || 0).toFixed(1)} / 5`
      : 'Sin respuestas';
    const recommendation = data.survey_count > 0
      ? `${Number(data.average_recommendation || 0).toFixed(1)} / 10`
      : 'sin datos';
    const cards = [
      ['PEDIDOS ONLINE · 30 DÍAS', data.order_count, money(data.revenue)],
      ['ESPERAN PREPARACIÓN', data.pickup_pending, 'Pedidos de recogida pendientes'],
      ['LISTOS PARA RECOGER', data.pickup_ready, 'Pedidos con aviso enviado'],
      ['TRANSFERENCIAS', data.payment_verification, 'Requieren revisión manual'],
      ['EXPERIENCIA', experienceRating, `${data.survey_count} encuestas · recomendación ${recommendation}`],
      ['RESEÑAS POR MODERAR', data.pending_reviews, `${data.slow_pickups} recogidas lentas · ${data.damaged_products} reportes de daño`],
    ];
    metrics.replaceChildren(...cards.map(([label, value, note]) => {
      const card = node('article', null, 'store-ops-metric');
      card.append(node('small', label), node('strong', value), node('span', note));
      return card;
    }));
    metrics.hidden = false;
  }

  function renderOrders(orders) {
    orderRows.replaceChildren();
    if (orders.length === 0) {
      const row = node('tr');
      const cell = node('td', 'No hay pedidos pendientes.', '');
      cell.colSpan = 7;
      row.append(cell);
      orderRows.append(row);
      return;
    }
    orders.forEach((order) => {
      const row = node('tr');
      [
        order.folio,
        order.customer,
        order.branch_id === null ? 'Domicilio' : `Sucursal #${order.branch_id}`,
        money(order.total),
        `${statusLabel(order.payment_method)} · ${statusLabel(order.payment_status)}`,
      ].forEach((value) => row.append(node('td', value)));
      const currentStatus = order.branch_id === null ? order.status : order.pickup_status;
      const status = node('span', statusLabel(currentStatus), `store-ops-status${currentStatus === 'listo' ? ' is-ready' : ''}`);
      const statusCell = node('td');
      statusCell.append(status);
      row.append(statusCell);
      const actionCell = node('td', null, 'store-ops-row-action');
      const addAction = (action, label) => {
        const button = node('button', label, 'secondary-button');
        button.type = 'button';
        button.dataset.orderId = String(order.id);
        button.dataset.storeAction = action;
        button.dataset.summary = `${order.folio} · ${money(order.total)} · ${statusLabel(order.payment_method)}`;
        actionCell.append(button);
      };
      if (order.branch_id !== null && order.pickup_status === 'pendiente') addAction('mark_ready', 'Marcar listo');
      if (order.payment_method === 'efectivo' && order.payment_status === 'pendiente') {
        addAction(order.branch_id === null ? 'collect_delivery' : 'collect_pickup',
          order.branch_id === null ? 'Confirmar entrega y cobro' : 'Confirmar recogida y cobro');
      }
      if (order.branch_id === null && order.payment_status === 'pagado' && order.status === 'pendiente') {
        addAction('deliver_paid', 'Confirmar entrega');
      }
      if (order.payment_method === 'transferencia' && order.payment_status === 'en_verificacion') {
        addAction('verify_transfer', 'Verificar pago');
        addAction('reject_transfer', 'Rechazar pago');
      }
      if (order.payment_status !== 'pagado' && order.status === 'pendiente' &&
          (order.branch_id === null || order.pickup_status !== 'recogido')) addAction('cancel_order', 'Cancelar pedido');
      if (!actionCell.childElementCount) actionCell.textContent = 'Sin acciones pendientes';
      row.append(actionCell);
      orderRows.append(row);
    });
  }

  function renderReviews(reviews) {
    reviewList.replaceChildren();
    if (reviews.length === 0) {
      reviewList.append(node('p', 'Todavía no hay reseñas de tienda.'));
      return;
    }
    reviews.forEach((review) => {
      const card = node('article', null, 'store-ops-review');
      const header = node('div', null, 'store-ops-review-header');
      const title = node('strong', `${review.author} · ${review.rating}/5 · Pedido ${review.folio}`);
      const statusClass = review.status === 'publicada' ? ' is-published' : review.status === 'rechazada' ? ' is-rejected' : '';
      header.append(title, node('span', statusLabel(review.status), `store-ops-status${statusClass}`));
      card.append(header, node('p', review.comment), node('small', date(review.created_at)));
      if (review.status === 'pendiente') {
        const actions = node('div', null, 'store-ops-review-actions');
        [['publicada', 'Publicar'], ['rechazada', 'Rechazar']].forEach(([status, label]) => {
          const button = node('button', label, 'secondary-button');
          button.type = 'button';
          button.dataset.reviewId = String(review.id);
          button.dataset.reviewStatus = status;
          button.dataset.storeAction = 'moderate-review';
          actions.append(button);
        });
        card.append(actions);
      }
      reviewList.append(card);
    });
  }

  async function load() {
    state.hidden = false;
    state.textContent = 'Consultando datos reales…';
    error.hidden = true;
    refresh.disabled = true;
    aiButton.disabled = true;
    try {
      const response = await fetch(`${basePath}/api/admin-store-operations.php`, {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
      });
      const payload = await response.json();
      if (!response.ok) throw new Error(payload.error || 'No se pudieron cargar las métricas.');
      latestMetrics = payload.metrics;
      renderMetrics(payload.metrics);
      renderOrders(payload.orders || []);
      renderReviews(payload.reviews || []);
      state.textContent = `Datos reales cargados ${date(payload.generated_at)}.`;
      aiButton.disabled = false;
    } catch (exception) {
      state.hidden = true;
      error.textContent = exception.message || 'No fue posible consultar la operación de tienda.';
      error.hidden = false;
    } finally {
      refresh.disabled = false;
    }
  }

  async function postAction(body) {
    const response = await fetch(`${basePath}/api/admin-store-operations.php`, {
      method: 'POST',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-CSRF-Token': csrf,
      },
      credentials: 'same-origin',
      body: JSON.stringify(body),
    });
    const payload = await response.json();
    if (!response.ok) throw new Error(payload.error || 'No se pudo completar la acción.');
    return payload;
  }

  async function generateBriefing() {
    if (!latestMetrics) return;
    aiButton.disabled = true;
    briefing.textContent = 'Consultando IA con métricas agregadas y sin datos personales…';
    try {
      const response = await fetch(`${basePath}/api/ai.php`, {
        method: 'POST',
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
          'X-CSRF-Token': aiCsrf,
        },
        credentials: 'same-origin',
        body: JSON.stringify({ action: 'store_ops_briefing' }),
      });
      const payload = await response.json();
      if (!response.ok) {
        const local = `Pedidos pendientes: ${latestMetrics.pickup_pending}. Transferencias por verificar: ${latestMetrics.payment_verification}. Reseñas pendientes: ${latestMetrics.pending_reviews}.`;
        briefing.textContent = `IA no disponible (HTTP ${response.status}): ${payload.error || 'error del servicio'}. Resumen determinístico: ${local}`;
        return;
      }
      briefing.textContent = payload.response || 'La IA no devolvió un resumen. Revisa las métricas de arriba.';
    } catch (exception) {
      briefing.textContent = `IA no disponible: ${exception.message || 'error de conexión'}. Revisa las métricas reales de arriba.`;
    } finally {
      aiButton.disabled = false;
    }
  }

  orderRows.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-store-action]');
    if (!button) return;
    const action = button.dataset.storeAction;
    const reason = action === 'reject_transfer' ? window.prompt(`Motivo del rechazo: ${button.dataset.summary}`) : '';
    if (reason === null) return;
    if (action === 'reject_transfer' && !reason.trim()) {
      error.textContent = 'Indica el motivo del rechazo.';
      error.hidden = false;
      return;
    }
    if (!window.confirm(`¿Confirmar ${button.textContent.toLowerCase()}?\n${button.dataset.summary}`)) return;
    button.disabled = true;
    try {
      await postAction({ action, order_id: Number(button.dataset.orderId), reason });
      await load();
    } catch (exception) {
      error.textContent = exception.message || 'No se pudo completar la acción.';
      error.hidden = false;
      button.disabled = false;
    }
  });
  reviewList.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-store-action="moderate-review"]');
    if (!button) return;
    button.disabled = true;
    try {
      await postAction({
        action: 'moderate_review',
        review_id: Number(button.dataset.reviewId),
        status: button.dataset.reviewStatus,
      });
      await load();
    } catch (exception) {
      error.textContent = exception.message || 'No se pudo moderar la reseña.';
      error.hidden = false;
      button.disabled = false;
    }
  });
  refresh.addEventListener('click', load);
  aiButton.addEventListener('click', generateBriefing);
  load();
})();
