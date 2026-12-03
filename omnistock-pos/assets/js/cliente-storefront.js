'use strict';

const storeRoot = document.querySelector('#store-app');
if (storeRoot) {
  const catalogUrl = storeRoot.dataset.catalogUrl;
  const promotionsUrl = storeRoot.dataset.promotionsUrl;
  const ordersUrl = storeRoot.dataset.ordersUrl;
  const orderTicketUrl = storeRoot.dataset.orderTicketUrl;
  const pickupUrl = storeRoot.dataset.pickupUrl;
  const notificationsUrl = storeRoot.dataset.notificationsUrl;
  const reviewsUrl = storeRoot.dataset.reviewsUrl;
  const aiUrl = storeRoot.dataset.aiUrl;
  const loginUrl = storeRoot.dataset.loginUrl;
  const canOrder = storeRoot.dataset.canOrder === 'true';
  let purchaseMode = storeRoot.dataset.purchaseMode === 'presencial' ? 'presencial' : 'enlinea';
  const cartOwner = storeRoot.dataset.cartOwner || 'guest';
  const appBasePath = String(storeRoot.dataset.basePath || '').replace(/\/+$/, '');
  const storefrontUtils = window.OmniStockStorefrontUtils;
  const cartStorageKey = `omnistock-store-cart:${cartOwner}`;
  const guestCartStorageKey = 'omnistock-store-cart:guest';
  const currency = new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' });
  const collator = new Intl.Collator('es-MX', { sensitivity: 'base', numeric: true });
  const searchInput = document.querySelector('#store-search');
  const searchForm = document.querySelector('#store-search-form');
  const sortSelect = document.querySelector('#store-sort');
  const availableOnlyInput = document.querySelector('#store-available-only');
  const categoriesContainer = document.querySelector('#store-category-chips');
  const grid = document.querySelector('#store-product-grid');
  const catalogStatus = document.querySelector('#store-status');
  const toast = document.querySelector('#store-toast');
  const retryButton = document.querySelector('#store-retry');
  const categoryCarousel = document.querySelector('#store-category-carousel');
  const categoryCarouselTrack = document.querySelector('#store-category-carousel-track');
  const categoryCarouselIndicators = document.querySelector('#store-category-carousel-indicators');
  const reducedMotionQuery = window.matchMedia?.('(prefers-reduced-motion: reduce)') || null;
  const productsById = new Map();
  let products = [];
  let categories = [];
  let selectedCategory = '';
  let toastTimer = 0;
  let submittingOrder = false;
  let activeTrackingOrder = null;
  let transferDetails = null;
  let transferCountdownTimer = null;
  let transferSecondsRemaining = 300;
  let categoryCarouselItems = [];
  let categoryCarouselCloneCount = 0;
  let categoryCarouselIndex = 0;
  let categoryCarouselTimer = null;
  let categoryCarouselSettleTimer = null;
  const categoryCarouselPauseReasons = new Set();
  const cart = new Map();
  const offers = new Map();
  let offersAvailable = false;

  const byId = (id) => document.getElementById(id);
  const carouselElement = (id) => byId(`store-category-carousel-${id}`);

  function stockFor(product) {
    if (product.stock === null) return 1000000000;
    const stock = Number(product.stock);
    return Number.isFinite(stock) ? Math.max(0, Math.floor(stock)) : 0;
  }

  function priceCents(product) {
    const offer = offers.get(String(product.id));
    if (offer) return offer.price_cents;
    const price = Number(product.price);
    return Number.isFinite(price) && price >= 0 ? Math.round(price * 100) : 0;
  }

  async function loadPromotions() {
    offersAvailable = false;
    const response = await fetch(promotionsUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    const data = await readJsonResponse(response);
    if (!response.ok || !Array.isArray(data.promotions)) {
      offersAvailable = false;
      throw new Error(data.error || 'No se pudieron cargar las ofertas.');
    }
    offers.clear();
    for (const offer of data.promotions) {
      if (productsById.has(String(offer.product_id))) offers.set(String(offer.product_id), offer);
    }
    offersAvailable = true;
    const container = byId('store-offers-grid');
    const status = byId('store-offers-status');
    container?.replaceChildren();
    for (const [productId, offer] of offers) {
      const product = productsById.get(productId);
      const card = createProductCard(product);
      const content = card.querySelector('.store-product-content');
      const badge = document.createElement('span');
      badge.className = 'store-offer-badge';
      badge.textContent = 'Oferta';
      const oldPrice = document.createElement('del');
      oldPrice.textContent = formatCents(offer.original_price_cents);
      const details = document.createElement('p');
      details.textContent = `${offer.title} · Vigente hasta ${formatDate(offer.ends_at)}`;
      content?.insertBefore(badge, content.querySelector('.store-product-price'));
      content?.insertBefore(oldPrice, content.querySelector('.store-product-price'));
      content?.append(details);
      container?.append(card);
    }
    if (status) status.textContent = offers.size ? `${offers.size} ofertas vigentes` : 'Sin ofertas activas.';
    renderCart();
  }

  function formatCents(cents) {
    return currency.format(cents / 100);
  }

  function orderTicketHref(order) {
    const id = Number(order?.id);
    if (!orderTicketUrl || !Number.isSafeInteger(id) || id < 1) return '';
    return `${orderTicketUrl}?id=${encodeURIComponent(String(id))}`;
  }

  async function readJsonResponse(response) {
    try {
      return await response.json();
    } catch {
      throw new Error('El servicio respondió de forma inesperada. Inténtalo nuevamente.');
    }
  }

  function orderTotals() {
    let subtotal = 0;
    for (const [productId, quantity] of cart) {
      const product = productsById.get(productId);
      if (product) subtotal += priceCents(product) * quantity;
    }
    const tax = Math.round(subtotal * 16 / 100);
    return { subtotal, tax, total: subtotal + tax };
  }

  function persistCart() {
    try {
      window.localStorage.setItem(
        cartStorageKey,
        JSON.stringify([...cart].map(([id, quantity]) => ({ id, quantity })))
      );
    } catch {
      showToast('No se pudo guardar el carrito en este dispositivo.', true);
    }
  }

  function restoreCart() {
    try {
      const readCart = (key) => {
        const saved = window.localStorage.getItem(key);
        if (saved === null) return [];
        const parsed = JSON.parse(saved);
        if (!Array.isArray(parsed)) throw new Error('Invalid cart data');
        return parsed;
      };
      const savedItems = readCart(cartStorageKey);
      if (canOrder) savedItems.push(...readCart(guestCartStorageKey));
      for (const item of savedItems) {
        const product = productsById.get(String(item.id));
        const quantity = Number(item.quantity);
        if (!product || !Number.isInteger(quantity) || quantity < 1) continue;
        const existingQuantity = cart.get(String(product.id)) || 0;
        const allowed = Math.min(100, stockFor(product));
        if (allowed > existingQuantity) {
          cart.set(String(product.id), Math.min(allowed, existingQuantity + quantity));
        }
      }
      if (canOrder) window.localStorage.removeItem(guestCartStorageKey);
      persistCart();
    } catch {
      window.localStorage.removeItem(cartStorageKey);
      if (canOrder) window.localStorage.removeItem(guestCartStorageKey);
    }
  }

  function showToast(message, isError = false) {
    if (!toast) return;
    window.clearTimeout(toastTimer);
    toast.textContent = message;
    toast.classList.toggle('is-error', isError);
    toast.hidden = false;
    toastTimer = window.setTimeout(() => {
      toast.hidden = true;
    }, 4200);
  }

  function safeImageUrl(value) {
    if (typeof value !== 'string' || value.trim() === '') return '';
    try {
      const baseUrl = new URL(`${appBasePath}/`, window.location.origin);
      const url = new URL(value, baseUrl);
      return ['http:', 'https:'].includes(url.protocol) ? url.href : '';
    } catch {
      return '';
    }
  }

  function categoryClass(product) {
    const category = String(product.category || 'general')
      .normalize('NFD')
      .replace(/[\u0300-\u036f]/g, '')
      .toLowerCase()
      .replace(/[^a-z0-9]+/g, '-')
      .replace(/^-|-$/g, '')
      .slice(0, 32);
    const slug = category || 'general';
    const tone = [...slug].reduce((hash, character) => (hash * 31 + character.charCodeAt(0)) >>> 0, 7) % 5;
    return `store-placeholder-${slug} store-placeholder-tone-${tone}`;
  }

  function productPlaceholder(product, className = 'store-product-placeholder') {
    const fallback = document.createElement('span');
    fallback.className = `${className} ${categoryClass(product)}`;
    fallback.setAttribute('aria-hidden', 'true');
    fallback.textContent = String(product.name || '?').trim().charAt(0).toLocaleUpperCase('es') || '?';
    return fallback;
  }

  function createProductMedia(product, className = 'store-product-media') {
    const media = document.createElement('div');
    media.className = className;
    const imageUrl = safeImageUrl(product.image);
    if (imageUrl) {
      const image = document.createElement('img');
      image.src = imageUrl;
      image.alt = product.name ? `Imagen de ${product.name}` : 'Imagen del producto';
      image.loading = 'lazy';
      image.decoding = 'async';
      image.addEventListener('error', () => {
        media.replaceChildren(productPlaceholder(product));
      }, { once: true });
      media.append(image);
    } else {
      media.append(productPlaceholder(product));
    }

    const category = document.createElement('span');
    category.className = 'store-category-badge';
    category.textContent = product.category || 'General';
    media.append(category);

    const stock = stockFor(product);
    const badge = document.createElement('span');
    badge.className = 'store-stock-badge';
    if (stock <= 0) {
      badge.classList.add('is-empty');
      badge.textContent = 'Agotado';
    } else if (stock <= Math.max(1, Number(product.stock_minimum) || 5)) {
      badge.classList.add('is-low');
      badge.textContent = `Últimas ${stock}`;
    } else {
      badge.textContent = 'Disponible';
    }
    media.append(badge);
    return media;
  }

  function renderCatalogStats() {
    const availableCount = products.filter((product) => stockFor(product) > 0).length;
    const totalCount = byId('store-live-product-count');
    const stockCount = byId('store-live-stock-count');
    if (totalCount) totalCount.textContent = String(products.length);
    if (stockCount) stockCount.textContent = String(availableCount);
  }

  function renderHeroProducts() {
    const container = byId('store-hero-products');
    if (!container) return;
    const highlights = [];
    for (const product of products.filter((item) => stockFor(item) > 0)) {
      if (highlights.length === 3) break;
      highlights.push(product);
    }
    for (const product of products) {
      if (highlights.length === 3) break;
      if (!highlights.includes(product)) highlights.push(product);
    }

    container.replaceChildren();
    highlights.forEach((product, index) => {
      const card = document.createElement('div');
      card.className = 'store-hero-product';
      const media = document.createElement('span');
      media.className = 'store-hero-product-media';
      const imageUrl = safeImageUrl(product.image);
      if (imageUrl) {
        const image = document.createElement('img');
        image.src = imageUrl;
        image.alt = '';
        image.loading = index === 0 ? 'eager' : 'lazy';
        image.decoding = 'async';
        image.addEventListener('error', () => {
          media.replaceChildren(productPlaceholder(product, 'store-hero-product-placeholder'));
        }, { once: true });
        media.append(image);
      } else {
        media.append(productPlaceholder(product, 'store-hero-product-placeholder'));
      }

      const name = document.createElement('span');
      name.className = 'store-hero-product-name';
      name.textContent = product.name || 'Producto';
      const price = document.createElement('strong');
      price.className = 'store-hero-product-price';
      price.textContent = formatCents(priceCents(product));
      card.append(media, name, price);
      container.append(card);
    });
  }

  function updateCategoryCarouselControls() {
    const pauseButton = carouselElement('toggle');
    const reducedMotion = Boolean(reducedMotionQuery?.matches);
    const userPaused = categoryCarouselPauseReasons.has('user');
    const pauseIcon = pauseButton?.querySelector('.store-carousel-pause-icon');
    const playIcon = pauseButton?.querySelector('.store-carousel-play-icon');
    if (pauseButton) {
      pauseButton.disabled = reducedMotion;
      pauseButton.setAttribute(
        'aria-label',
        reducedMotion ? 'Movimiento automático desactivado por preferencia del sistema' :
          userPaused ? 'Reanudar carrusel' : 'Pausar carrusel'
      );
      pauseIcon?.toggleAttribute('hidden', userPaused);
      playIcon?.toggleAttribute('hidden', !userPaused);
    }

    categoryCarouselIndicators?.querySelectorAll('button[data-carousel-index]').forEach((button) => {
      const current = Number(button.dataset.carouselIndex) === categoryCarouselIndex;
      if (current) button.setAttribute('aria-current', 'true');
      else button.removeAttribute('aria-current');
    });

    const status = byId('store-category-carousel-status');
    const item = categoryCarouselItems[categoryCarouselIndex];
    if (status && item) {
      status.textContent = `${item.category.name || 'Categoría'}: ${item.product.name || 'Producto'}.`;
    }
  }

  function syncCategoryCarouselAutoplay() {
    if (categoryCarouselTimer !== null) window.clearInterval(categoryCarouselTimer);
    categoryCarouselTimer = null;
    if (
      categoryCarouselItems.length < 2 ||
      categoryCarouselPauseReasons.size > 0 ||
      document.hidden ||
      reducedMotionQuery?.matches
    ) {
      return;
    }
    categoryCarouselTimer = window.setInterval(() => moveCategoryCarousel(1), 6000);
  }

  function createCategoryCarouselItem(item, index, clone = false) {
    const slide = document.createElement('div');
    slide.className = 'store-category-carousel-item';
    slide.setAttribute('role', 'listitem');
    slide.setAttribute('aria-label', `${item.category.name}: ${item.product.name}`);
    slide.dataset.carouselIndex = String(index);
    slide.dataset.carouselClone = String(clone);
    if (clone) slide.setAttribute('aria-hidden', 'true');
    const card = createProductCard(item.product);
    card.classList.add('store-carousel-card');
    card.dataset.carouselCategory = String(item.category.name || '');
    if (clone) {
      card.querySelectorAll('button').forEach((button) => {
        button.tabIndex = -1;
      });
    }
    slide.append(card);
    return slide;
  }

  function renderCategoryCarousel() {
    if (!categoryCarousel || !categoryCarouselTrack || !categoryCarouselIndicators) return;
    const availableCategories = categories.length > 0
      ? categories
      : [...new Map(products.map((product) => {
          const name = String(product.category || 'General');
          return [String(product.category_id ?? name), { id: String(product.category_id ?? name), name }];
        })).values()];
    categoryCarouselItems = storefrontUtils.selectCategoryRepresentatives(
      products,
      availableCategories,
      (product) => stockFor(product) > 0
    );
    categoryCarouselTrack.replaceChildren();
    categoryCarouselIndicators.replaceChildren();
    categoryCarouselIndex = 0;
    categoryCarouselCloneCount = categoryCarouselItems.length > 1
      ? Math.min(categoryCarouselItems.length, 5)
      : 0;

    if (categoryCarouselItems.length === 0) {
      categoryCarousel.hidden = true;
      syncCategoryCarouselAutoplay();
      return;
    }

    for (let offset = categoryCarouselCloneCount; offset > 0; offset -= 1) {
      const index = categoryCarouselItems.length - offset;
      categoryCarouselTrack.append(createCategoryCarouselItem(categoryCarouselItems[index], index, true));
    }
    categoryCarouselItems.forEach((item, index) => {
      categoryCarouselTrack.append(createCategoryCarouselItem(item, index));
      const indicator = document.createElement('button');
      indicator.type = 'button';
      indicator.dataset.carouselIndex = String(index);
      indicator.setAttribute('aria-label', `Mostrar ${item.category.name}`);
      indicator.addEventListener('click', () => goToCategoryCarouselIndex(index));
      categoryCarouselIndicators.append(indicator);
    });
    for (let index = 0; index < categoryCarouselCloneCount; index += 1) {
      categoryCarouselTrack.append(createCategoryCarouselItem(categoryCarouselItems[index], index, true));
    }

    categoryCarousel.hidden = false;
    const controlsHidden = categoryCarouselItems.length < 2;
    categoryCarousel.querySelector('.store-category-carousel-controls').hidden = controlsHidden;
    categoryCarouselIndicators.hidden = controlsHidden;
    const initialSlide = categoryCarouselTrack.children[categoryCarouselCloneCount];
    if (initialSlide) categoryCarouselTrack.scrollLeft = initialSlide.offsetLeft;
    updateCategoryCarouselControls();
    syncCategoryCarouselAutoplay();
  }

  function scrollCategoryCarouselTo(trackIndex) {
    const slide = categoryCarouselTrack?.children[trackIndex];
    if (!slide) return;
    categoryCarouselTrack.scrollTo({
      left: slide.offsetLeft,
      behavior: reducedMotionQuery?.matches ? 'auto' : 'smooth',
    });
  }

  function moveCategoryCarousel(direction) {
    if (categoryCarouselItems.length < 2) return;
    const targetIndex = categoryCarouselCloneCount + categoryCarouselIndex + direction;
    scrollCategoryCarouselTo(targetIndex);
  }

  function goToCategoryCarouselIndex(index) {
    if (!Number.isInteger(index) || index < 0 || index >= categoryCarouselItems.length) return;
    scrollCategoryCarouselTo(categoryCarouselCloneCount + index);
  }

  function settleCategoryCarouselScroll() {
    if (!categoryCarouselTrack || categoryCarouselItems.length === 0) return;
    const slides = [...categoryCarouselTrack.children];
    const nearest = slides.reduce((best, slide) =>
      Math.abs(slide.offsetLeft - categoryCarouselTrack.scrollLeft) <
        Math.abs(best.offsetLeft - categoryCarouselTrack.scrollLeft) ? slide : best
    );
    const index = Number(nearest.dataset.carouselIndex);
    if (!Number.isInteger(index)) return;
    categoryCarouselIndex = index;
    if (nearest.dataset.carouselClone === 'true') {
      const original = slides.find((slide) =>
        slide.dataset.carouselClone === 'false' && Number(slide.dataset.carouselIndex) === index
      );
      if (original) categoryCarouselTrack.scrollLeft = original.offsetLeft;
    }
    updateCategoryCarouselControls();
    syncCategoryCarouselAutoplay();
  }

  function handleCategoryCarouselProductAction(event) {
    const action = event.target.closest('button[data-action]');
    if (!action) return;
    const product = productsById.get(String(action.dataset.productId));
    if (!product) return;
    if (action.dataset.action === 'quick-view') openQuickView(product.id);
    if (action.dataset.action === 'add') addToCart(product);
  }

  function renderSkeletons() {
    if (!grid) return;
    grid.replaceChildren();
    for (let index = 0; index < 8; index += 1) {
      const skeleton = document.createElement('div');
      skeleton.className = 'store-skeleton';
      skeleton.setAttribute('aria-hidden', 'true');
      skeleton.innerHTML = '<div class="store-skeleton-media"></div><div class="store-skeleton-body"><span class="store-skeleton-line short"></span><span class="store-skeleton-line"></span><span class="store-skeleton-line"></span><span class="store-skeleton-line price"></span></div>';
      grid.append(skeleton);
    }
    grid.setAttribute('aria-busy', 'true');
  }

  function renderCategories() {
    if (!categoriesContainer) return;
    categoriesContainer.replaceChildren();
    const allCount = products.length;
    const entries = [{ id: '', name: 'Todas', count: allCount }, ...categories];
    for (const category of entries) {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'store-category-chip';
      button.dataset.category = String(category.id ?? '');
      button.setAttribute('aria-pressed', String(selectedCategory === String(category.id ?? '')));
      button.textContent = category.name || 'General';
      const count = document.createElement('span');
      count.textContent = String(Number(category.count) || 0);
      button.append(count);
      categoriesContainer.append(button);
    }
  }

  function filteredProducts() {
    const query = String(searchInput?.value || '').trim().toLocaleLowerCase('es-MX');
    const visible = products.filter((product) => {
      const categoryId = String(product.category_id ?? product.category ?? '');
      const matchesCategory = selectedCategory === '' || categoryId === selectedCategory;
      const matchesAvailability = !availableOnlyInput?.checked || stockFor(product) > 0;
      const searchValues = [product.name, product.category, product.code, product.description];
      const matchesSearch = query === '' || searchValues.some((value) =>
        String(value ?? '').toLocaleLowerCase('es-MX').includes(query)
      );
      return matchesCategory && matchesAvailability && matchesSearch;
    });

    if (sortSelect?.value === 'price-low') visible.sort((a, b) => priceCents(a) - priceCents(b));
    if (sortSelect?.value === 'price-high') visible.sort((a, b) => priceCents(b) - priceCents(a));
    if (sortSelect?.value === 'name') visible.sort((a, b) => collator.compare(a.name || '', b.name || ''));
    return visible;
  }

  function createProductCard(product) {
    const card = document.createElement('article');
    const stock = stockFor(product);
    card.className = `store-product-card${stock <= 0 ? ' is-sold-out' : ''}`;
    card.dataset.productId = String(product.id);
    card.append(createProductMedia(product));

    const content = document.createElement('div');
    content.className = 'store-product-content';
    const name = document.createElement('button');
    name.type = 'button';
    name.className = 'store-product-name';
    name.dataset.action = 'quick-view';
    name.dataset.productId = String(product.id);
    name.setAttribute('aria-haspopup', 'dialog');
    name.textContent = product.name || 'Producto';
    content.append(name);

    const description = document.createElement('p');
    description.className = 'store-product-description';
    description.textContent = product.description || product.code || '';
    content.append(description);

    const price = document.createElement('strong');
    price.className = 'store-product-price';
    price.textContent = formatCents(priceCents(product));
    content.append(price);

    const actions = document.createElement('div');
    actions.className = 'store-card-actions';
    const add = document.createElement('button');
    add.type = 'button';
    add.className = 'store-add-button';
    add.dataset.action = 'add';
    add.dataset.productId = String(product.id);
    add.disabled = stock <= 0;
    add.textContent = stock <= 0 ? 'Agotado' : '+ Agregar';
    actions.append(add);

    const quick = document.createElement('button');
    quick.type = 'button';
    quick.className = 'store-quick-button';
    quick.dataset.action = 'quick-view';
    quick.dataset.productId = String(product.id);
    quick.setAttribute('aria-label', `Vista rápida: ${product.name || 'producto'}`);
    quick.textContent = '↗';
    actions.append(quick);

    content.append(actions);
    card.append(content);
    return card;
  }

  function renderCatalog() {
    if (!grid) return;
    grid.replaceChildren();
    const visibleProducts = filteredProducts();
    if (visibleProducts.length === 0) {
      const empty = document.createElement('div');
      empty.className = 'store-empty-results';
      const title = document.createElement('strong');
      title.textContent = products.length === 0 ? 'Todavía no hay productos' : 'No encontramos productos';
      const message = document.createElement('span');
      message.textContent = products.length === 0
        ? 'Vuelve a intentarlo más tarde.'
        : 'Prueba con otra búsqueda o cambia los filtros.';
      empty.append(title, message);
      grid.append(empty);
    } else {
      for (const product of visibleProducts) grid.append(createProductCard(product));
    }
    grid.setAttribute('aria-busy', 'false');
    if (catalogStatus) {
      catalogStatus.textContent = visibleProducts.length === products.length
        ? `${products.length} ${products.length === 1 ? 'producto' : 'productos'} en el catálogo`
        : `Mostrando ${visibleProducts.length} de ${products.length} productos`;
      catalogStatus.classList.remove('is-error');
    }
  }

  function renderClientRecommendations(data) {
    const section = byId('store-recommendations');
    const list = byId('store-recommendations-grid');
    const message = byId('store-recommendations-message');
    if (!section || !list || !message) return;
    section.hidden = false;
    message.textContent = data.message || 'Productos relacionados con tu historial de compras.';
    list.replaceChildren();

    const recommendations = Array.isArray(data.recommendations) ? data.recommendations : [];
    let rendered = 0;
    for (const recommendation of recommendations) {
      const product = productsById.get(String(recommendation.id));
      if (!product || stockFor(product) < 1) continue;
      const card = createProductCard(product);
      card.classList.add('store-recommendation-card');
      const content = card.querySelector('.store-product-content');
      const reason = document.createElement('p');
      reason.className = 'store-recommendation-reason';
      reason.textContent = String(recommendation.reason || 'Sugerencia basada en tus compras.');
      content?.insertBefore(reason, content.querySelector('.store-product-price'));
      list.append(card);
      rendered += 1;
    }

    if (rendered === 0) {
      const empty = document.createElement('div');
      empty.className = 'store-recommendations-empty';
      const icon = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
      icon.setAttribute('viewBox', '0 0 24 24');
      icon.setAttribute('aria-hidden', 'true');
      const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
      path.setAttribute('d', 'M12 3v18M3 12h18M5.6 5.6l12.8 12.8m0-12.8L5.6 18.4');
      icon.append(path);
      const copy = document.createElement('span');
      copy.textContent = data.message || 'Cuando compres, buscaremos productos relacionados que sigan disponibles.';
      empty.append(icon, copy);
      list.append(empty);
    }
  }

  async function loadClientRecommendations() {
    const section = byId('store-recommendations');
    const message = byId('store-recommendations-message');
    if (!canOrder || !aiUrl || !section || !message) return;
    section.hidden = false;
    message.textContent = 'Buscando productos disponibles para ti…';
    try {
      const response = await fetch(aiUrl, {
        method: 'POST',
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
          'X-CSRF-Token': storeRoot.dataset.aiCsrfToken,
        },
        credentials: 'same-origin',
        body: JSON.stringify({ action: 'client_offers' }),
      });
      const data = await readJsonResponse(response);
      if (!response.ok) throw new Error(data.error || 'No se pudieron cargar las sugerencias.');
      renderClientRecommendations(data);
    } catch (error) {
      const list = byId('store-recommendations-grid');
      if (!list) return;
      list.replaceChildren();
      const retry = document.createElement('button');
      retry.type = 'button';
      retry.className = 'store-secondary-button';
      retry.textContent = 'Intentar nuevamente';
      retry.addEventListener('click', loadClientRecommendations, { once: true });
      list.append(retry);
      message.textContent = error instanceof Error ? error.message : 'No se pudieron cargar las sugerencias.';
    }
  }

  async function loadStoreReviews() {
    const summary = byId('store-customer-review-summary');
    const list = byId('store-customer-review-list');
    if (!reviewsUrl || !summary || !list) return;
    try {
      const response = await fetch(reviewsUrl, {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
      });
      const data = await readJsonResponse(response);
      if (!response.ok) throw new Error(data.error || 'No se pudieron cargar las opiniones.');
      const reviews = Array.isArray(data.reviews) ? data.reviews : [];
      const average = Number(data.summary?.average_rating) || 0;
      const count = Number(data.summary?.review_count) || 0;
      summary.textContent = count > 0
        ? `${average.toFixed(1)} de 5 · ${count} opinión(es) aprobada(s) de compras verificadas.`
        : 'Aún no hay opiniones aprobadas de compras verificadas.';
      list.replaceChildren();
      if (reviews.length === 0) {
        const empty = document.createElement('p');
        empty.textContent = 'Cuando clientes completen una compra y su reseña sea aprobada, aparecerá aquí.';
        list.append(empty);
        return;
      }
      reviews.forEach((review) => {
        const card = document.createElement('article');
        card.className = 'store-customer-review';
        const author = document.createElement('strong');
        author.textContent = String(review.author || 'Cliente verificado');
        const stars = document.createElement('div');
        stars.className = 'store-review-stars';
        const rating = Math.max(0, Math.min(5, Number(review.rating) || 0));
        stars.setAttribute('aria-label', `Calificación: ${rating} de 5`);
        stars.textContent = `${'★'.repeat(rating)}${'☆'.repeat(5 - rating)}`;
        const comment = document.createElement('p');
        comment.textContent = String(review.comment || '');
        const created = document.createElement('small');
        created.textContent = formatDate(review.created_at);
        card.append(author, stars, comment, created);
        list.append(card);
      });
    } catch (error) {
      summary.textContent = error instanceof Error ? error.message : 'No se pudieron cargar las opiniones.';
    }
  }

  async function loadCatalog() {
    if (catalogStatus) {
      catalogStatus.textContent = 'Cargando productos…';
      catalogStatus.classList.remove('is-error');
    }
    if (retryButton) retryButton.hidden = true;
    renderSkeletons();
    try {
      const response = await fetch(catalogUrl, {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
      });
      const data = await readJsonResponse(response);
      if (!response.ok) throw new Error(data.error || 'No se pudo cargar el catálogo.');
      if (!Array.isArray(data.products)) throw new Error('La respuesta del catálogo no es válida.');
      products = data.products.filter((product) =>
        product && (typeof product.id === 'string' || typeof product.id === 'number')
      );
      categories = Array.isArray(data.categories) ? data.categories : [];
      productsById.clear();
      for (const product of products) productsById.set(String(product.id), product);
      try {
        await loadPromotions();
      } catch (error) {
        offersAvailable = false;
        const status = byId('store-offers-status');
        if (status) status.textContent = error instanceof Error ? error.message : 'No se pudieron cargar las ofertas.';
      }
      restoreCart();
      renderCart();
      renderCatalogStats();
      renderHeroProducts();
      renderCategoryCarousel();
      renderCategories();
      renderCatalog();
      if (canOrder) loadClientRecommendations();
    } catch (error) {
      console.error('OmniStock tienda: no se pudo cargar el catálogo.');
      for (const id of ['store-live-product-count', 'store-live-stock-count']) {
        const count = byId(id);
        if (count) count.textContent = '—';
      }
      grid?.replaceChildren();
      grid?.setAttribute('aria-busy', 'false');
      if (catalogStatus) {
        catalogStatus.textContent = error instanceof Error ? error.message : 'No se pudo cargar el catálogo.';
        catalogStatus.classList.add('is-error');
      }
      if (retryButton) retryButton.hidden = false;
    }
  }

  function openDialog(dialog) {
    if (!dialog || dialog.open) return;
    dialog.dataset.returnFocusId = document.activeElement?.id || '';
    dialog.showModal();
  }

  function closeDialog(dialog) {
    if (dialog?.open) dialog.close();
  }

  function trapDialogFocus(event) {
    if (event.key !== 'Tab') return;
    const dialog = document.querySelector('dialog[open]');
    if (!dialog) return;
    const focusable = [...dialog.querySelectorAll(
      'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
    )].filter((element) => !element.hidden && element.getAttribute('aria-hidden') !== 'true');
    if (focusable.length === 0) {
      event.preventDefault();
      dialog.focus();
      return;
    }
    const first = focusable[0];
    const last = focusable[focusable.length - 1];
    if (event.shiftKey && (document.activeElement === first || !dialog.contains(document.activeElement))) {
      event.preventDefault();
      last.focus();
    } else if (!event.shiftKey && (document.activeElement === last || !dialog.contains(document.activeElement))) {
      event.preventDefault();
      first.focus();
    }
  }

  document.addEventListener('keydown', trapDialogFocus);
  document.querySelectorAll('[data-dialog-close]').forEach((button) => {
    button.addEventListener('click', () => closeDialog(button.closest('dialog')));
  });
  document.querySelectorAll('dialog').forEach((dialog) => {
    dialog.addEventListener('click', (event) => {
      if (event.target === dialog) closeDialog(dialog);
    });
    dialog.addEventListener('close', () => {
      const returnFocusId = dialog.dataset.returnFocusId;
      if (returnFocusId) byId(returnFocusId)?.focus();
    });
  });

  function openQuickView(productId) {
    const product = productsById.get(String(productId));
    const dialog = byId('store-quick-dialog');
    const content = byId('store-quick-content');
    if (!product || !dialog || !content) return;

    content.replaceChildren();
    const layout = document.createElement('div');
    layout.className = 'store-quick-product';
    layout.append(createProductMedia(product));

    const details = document.createElement('div');
    details.className = 'store-quick-details';
    const category = document.createElement('span');
    category.className = 'store-category-badge';
    category.textContent = product.category || 'General';
    details.append(category);
    const name = document.createElement('h3');
    name.textContent = product.name || 'Producto';
    details.append(name);
    const description = document.createElement('p');
    description.textContent = product.description || 'Consulta este producto en nuestro catálogo.';
    details.append(description);
    const price = document.createElement('strong');
    price.className = 'store-product-price';
    price.textContent = formatCents(priceCents(product));
    details.append(price);

    const stock = stockFor(product);
    const stockCopy = document.createElement('p');
    stockCopy.textContent = stock <= 0 ? 'Agotado' : stock <= 5 ? `Últimas ${stock} unidades` : `${stock} unidades disponibles`;
    details.append(stockCopy);

    if (canOrder) {
      const quantityLabel = document.createElement('label');
      quantityLabel.className = 'store-quick-quantity';
      quantityLabel.append(document.createTextNode('Cantidad'));
      const quantity = document.createElement('input');
      quantity.type = 'number';
      quantity.min = '1';
      quantity.max = String(Math.min(100, stock));
      quantity.value = '1';
      quantity.disabled = stock <= 0;
      quantity.setAttribute('aria-label', 'Cantidad del producto');
      quantityLabel.append(quantity);
      details.append(quantityLabel);

      const add = document.createElement('button');
      add.type = 'button';
      add.className = 'store-add-button';
      add.disabled = stock <= 0;
      add.textContent = stock > 0 ? 'Agregar al carrito' : 'Agotado';
      add.addEventListener('click', () => {
        const amount = Number(quantity.value);
        if (!Number.isInteger(amount) || amount < 1 || amount > Math.min(100, stock)) {
          showToast('Elige una cantidad válida disponible.', true);
          quantity.focus();
          return;
        }
        addToCart(product, amount);
        closeDialog(dialog);
      });
      details.append(add);
    }
    layout.append(details);
    content.append(layout);
    openDialog(dialog);
  }

  async function addToCart(product, quantity = 1) {
    try {
      await loadPromotions();
      renderCatalog();
    } catch (error) {
      showToast(error instanceof Error ? error.message : 'No se pudo validar el precio.', true);
      return;
    }
    const productId = String(product.id);
    const available = Math.min(100, stockFor(product));
    const currentQuantity = cart.get(productId) || 0;
    if (available <= 0) {
      showToast(`${product.name} está agotado.`, true);
      return;
    }
    if (currentQuantity + quantity > available) {
      showToast(`Solo hay ${available} unidades disponibles de ${product.name}.`, true);
      return;
    }
    cart.set(productId, currentQuantity + quantity);
    persistCart();
    if (!canOrder) {
      if (loginUrl) window.location.href = `${loginUrl}&mode=${purchaseMode}`;
      return;
    }
    renderCart();
    showToast(`${product.name} se agregó al carrito.`);
  }

  function renderCart() {
    const lines = byId('store-cart-lines');
    const empty = byId('store-cart-empty');
    const summary = byId('store-cart-summary');
    if (!lines || !empty || !summary) return;
    lines.replaceChildren();
    let itemCount = 0;

    for (const [productId, quantity] of cart) {
      const product = productsById.get(productId);
      if (!product) continue;
      itemCount += quantity;
      const line = document.createElement('article');
      line.className = 'store-cart-line';
      const thumb = document.createElement('div');
      thumb.className = 'store-cart-thumb';
      const imageUrl = safeImageUrl(product.image);
      if (imageUrl) {
        const image = document.createElement('img');
        image.src = imageUrl;
        image.alt = '';
        image.loading = 'lazy';
        image.addEventListener('error', () => {
          thumb.replaceChildren(productPlaceholder(product, 'store-cart-placeholder'));
        }, { once: true });
        thumb.append(image);
      } else {
        thumb.append(productPlaceholder(product, 'store-cart-placeholder'));
      }

      const main = document.createElement('div');
      main.className = 'store-cart-line-main';
      const name = document.createElement('strong');
      name.textContent = product.name || 'Producto';
      const unitPrice = document.createElement('small');
      unitPrice.textContent = `${formatCents(priceCents(product))} c/u`;
      main.append(name, unitPrice);

      const controls = document.createElement('div');
      controls.className = 'store-cart-controls';
      const decrease = document.createElement('button');
      decrease.type = 'button';
      decrease.className = 'store-quantity-button';
      decrease.dataset.cartAction = 'decrease';
      decrease.dataset.productId = productId;
      decrease.disabled = quantity <= 1;
      decrease.setAttribute('aria-label', `Disminuir cantidad de ${product.name}`);
      decrease.textContent = '−';
      const quantityText = document.createElement('span');
      quantityText.className = 'store-cart-quantity';
      quantityText.textContent = String(quantity);
      const increase = document.createElement('button');
      increase.type = 'button';
      increase.className = 'store-quantity-button';
      increase.dataset.cartAction = 'increase';
      increase.dataset.productId = productId;
      increase.disabled = quantity >= Math.min(100, stockFor(product));
      increase.setAttribute('aria-label', `Aumentar cantidad de ${product.name}`);
      increase.textContent = '+';
      const remove = document.createElement('button');
      remove.type = 'button';
      remove.className = 'store-cart-remove';
      remove.dataset.cartAction = 'remove';
      remove.dataset.productId = productId;
      remove.textContent = 'Quitar';
      controls.append(decrease, quantityText, increase, remove);
      main.append(controls);

      const lineTotal = document.createElement('strong');
      lineTotal.className = 'store-cart-line-total';
      lineTotal.textContent = formatCents(priceCents(product) * quantity);
      line.append(thumb, main, lineTotal);
      lines.append(line);
    }

    const hasItems = itemCount > 0;
    empty.hidden = hasItems;
    summary.hidden = !hasItems;
    lines.hidden = !hasItems;
    const count = byId('store-cart-count');
    const headingCount = byId('store-cart-heading-count');
    if (count) {
      count.textContent = String(itemCount);
      count.setAttribute('aria-label', `${itemCount} ${itemCount === 1 ? 'producto' : 'productos'}`);
    }
    if (headingCount) headingCount.textContent = itemCount ? `(${itemCount})` : '';
    const totals = orderTotals();
    byId('store-cart-subtotal').textContent = formatCents(totals.subtotal);
    byId('store-cart-tax').textContent = formatCents(totals.tax);
    byId('store-cart-total').textContent = formatCents(totals.total);
    byId('store-checkout-total').textContent = formatCents(totals.total);
    const checkoutSubtotal = byId('store-checkout-subtotal');
    const checkoutTax = byId('store-checkout-tax');
    if (checkoutSubtotal) checkoutSubtotal.textContent = formatCents(totals.subtotal);
    if (checkoutTax) checkoutTax.textContent = formatCents(totals.tax);
  }

  function setCheckoutProgress(step) {
    document.querySelectorAll('[data-checkout-progress]').forEach((item) => {
      const current = item.dataset.checkoutProgress === step;
      item.classList.toggle('is-current', current);
      if (current) item.setAttribute('aria-current', 'step');
      else item.removeAttribute('aria-current');
    });
  }

  function showCheckoutStage(payment) {
    const deliveryStage = byId('store-delivery-stage');
    const paymentStage = byId('store-payment-stage');
    if (!deliveryStage || !paymentStage) return;
    deliveryStage.hidden = payment;
    paymentStage.hidden = !payment;
    setCheckoutProgress(payment ? 'payment' : 'delivery');
    if (payment) {
      updateCheckoutTotals();
      byId('store-payment-options')?.focus();
    } else {
      byId('store-payment-next')?.focus();
    }
  }

  function updateCheckoutTotals() {
    const totals = orderTotals();
    const subtotal = byId('store-checkout-subtotal');
    const tax = byId('store-checkout-tax');
    const total = byId('store-checkout-total');
    if (subtotal) subtotal.textContent = formatCents(totals.subtotal);
    if (tax) tax.textContent = formatCents(totals.tax);
    if (total) total.textContent = formatCents(totals.total);
  }

  function updatePaymentButton() {
    const submit = byId('store-order-submit');
    if (!submit) return;
    const method = document.querySelector('input[name="payment_method"]:checked')?.value || 'efectivo';
    const labels = {
      efectivo: 'Crear pedido y pagar al recoger',
      tarjeta: 'Pagar y confirmar pedido',
      transferencia: 'Ya realicé la transferencia',
    };
    submit.textContent = labels[method] || labels.efectivo;
    submit.disabled = submittingOrder || (method === 'transferencia' && !transferDetails);
  }

  function startTransferCountdown() {
    if (transferCountdownTimer !== null) window.clearInterval(transferCountdownTimer);
    transferSecondsRemaining = 300;
    const countdown = byId('store-transfer-countdown');
    const renderCountdown = () => {
      if (!countdown) return;
      const minutes = Math.floor(transferSecondsRemaining / 60).toString().padStart(2, '0');
      const seconds = (transferSecondsRemaining % 60).toString().padStart(2, '0');
      countdown.textContent = transferSecondsRemaining > 0
        ? `Tiempo sugerido para completar: ${minutes}:${seconds}`
        : 'El tiempo sugerido terminó; la transferencia aún requiere verificación.';
      if (transferSecondsRemaining <= 0 && transferCountdownTimer !== null) {
        window.clearInterval(transferCountdownTimer);
        transferCountdownTimer = null;
      }
      transferSecondsRemaining = Math.max(0, transferSecondsRemaining - 1);
    };
    renderCountdown();
    transferCountdownTimer = window.setInterval(renderCountdown, 1000);
  }

  async function loadTransferDetails() {
    const status = byId('store-transfer-status');
    transferDetails = null;
    if (status) status.textContent = 'Cargando datos bancarios…';
    updatePaymentButton();
    try {
      const response = await fetch(`${ordersUrl}?action=transfer_details`, {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
      });
      const data = await readJsonResponse(response);
      if (!response.ok || !data.transfer) {
        throw new Error(data.error || 'No se pudieron cargar los datos de transferencia.');
      }
      transferDetails = data.transfer;
      for (const [field, value] of [
        ['bank', data.transfer.bank],
        ['clabe', data.transfer.clabe],
        ['holder', data.transfer.holder],
        ['concept', data.transfer.concept],
        ['reference', data.transfer.reference],
      ]) {
        const element = byId(`store-transfer-${field}`);
        if (element) element.textContent = String(value || '');
      }
      if (status) status.textContent = 'Transfiere el total indicado y conserva esta referencia.';
      startTransferCountdown();
    } catch (error) {
      if (status) status.textContent = error instanceof Error ? error.message : 'No se pudieron cargar los datos de transferencia.';
    } finally {
      updatePaymentButton();
    }
  }

  function updatePaymentMethodPanel() {
    const method = document.querySelector('input[name="payment_method"]:checked')?.value || 'efectivo';
    byId('store-cash-panel').hidden = method !== 'efectivo';
    byId('store-card-panel').hidden = method !== 'tarjeta';
    byId('store-transfer-panel').hidden = method !== 'transferencia';
    const pin = byId('store-demo-card-pin');
    if (pin) {
      pin.required = method === 'tarjeta';
      if (method !== 'tarjeta') pin.value = '';
    }
    if (method === 'transferencia') {
      if (!transferDetails) loadTransferDetails();
      else if (transferCountdownTimer === null) startTransferCountdown();
    } else {
      if (transferCountdownTimer !== null) window.clearInterval(transferCountdownTimer);
      transferCountdownTimer = null;
      updatePaymentButton();
    }
  }

  function showCartStep(checkout = false) {
    const cartStep = byId('store-cart-step');
    const checkoutStep = byId('store-checkout-step');
    if (!cartStep || !checkoutStep) return;
    cartStep.hidden = checkout;
    checkoutStep.hidden = !checkout;
    if (checkout) {
      showCheckoutStage(false);
      const paymentMethod = document.querySelector('input[name="payment_method"][value="efectivo"]');
      if (paymentMethod) paymentMethod.checked = true;
      updatePaymentMethodPanel();
      const firstField = byId('store-checkout-form')?.querySelector('input');
      window.setTimeout(() => firstField?.focus(), 0);
    } else {
      byId('store-cart-open')?.focus();
    }
  }

  function renderOrderHistory(orders) {
    const list = byId('store-orders-list');
    if (!list) return;
    list.replaceChildren();
    if (!Array.isArray(orders) || orders.length === 0) {
      const empty = document.createElement('p');
      empty.className = 'store-orders-empty';
      empty.textContent = 'Todavía no tienes pedidos. Tus compras aparecerán aquí.';
      list.append(empty);
      return;
    }

    for (const order of orders) {
      const card = document.createElement('article');
      card.className = 'store-order-card';
      const head = document.createElement('div');
      head.className = 'store-order-card-head';
      const identification = document.createElement('div');
      const folio = document.createElement('strong');
      folio.textContent = order.folio || 'Pedido';
      const date = document.createElement('small');
      date.textContent = formatDate(order.created_at);
      identification.append(folio, date);
      const status = document.createElement('span');
      status.className = 'store-order-status';
      status.textContent = order.status || 'Estado no disponible';
      head.append(identification, status);

      const items = document.createElement('div');
      items.className = 'store-order-items';
      for (const item of Array.isArray(order.items) ? order.items : []) {
        const line = document.createElement('span');
        line.textContent = `${item.quantity} × ${item.name} · ${formatCents(Math.round(Number(item.subtotal) * 100))}`;
        items.append(line);
      }
      const total = document.createElement('div');
      total.className = 'store-order-total';
      const label = document.createElement('span');
      label.textContent = 'Total';
      const amount = document.createElement('strong');
      amount.textContent = formatCents(Math.round(Number(order.total) * 100));
      total.append(label, amount);
      const payment = document.createElement('small');
      const methodLabels = { efectivo: order.pickup ? 'Efectivo al recoger' : 'Efectivo contra entrega', tarjeta: 'Tarjeta demo', transferencia: 'Transferencia' };
      const statusLabels = { pendiente: order.pickup ? 'Pendiente al recoger' : 'Pendiente al entregar', pagado: 'Pagado', en_verificacion: 'En verificación', fallido: 'Fallido' };
      payment.textContent = `${methodLabels[order.payment?.method] || 'Método no disponible'} · ${statusLabels[order.payment?.status] || 'Estado no disponible'}`;
      const track = document.createElement('button');
      track.type = 'button';
      track.className = 'store-secondary-button';
      track.textContent = 'Ver seguimiento';
      track.addEventListener('click', () => openTracking(order));
      const actions = document.createElement('div');
      actions.className = 'store-order-actions';
      actions.append(track);
      const ticketHref = orderTicketHref(order);
      if (ticketHref) {
        const ticket = document.createElement('a');
        ticket.className = 'store-secondary-button store-order-ticket-link';
        ticket.href = ticketHref;
        ticket.target = '_blank';
        ticket.rel = 'noopener';
        ticket.textContent = 'Ver / imprimir ticket';
        actions.append(ticket);
      }
      card.append(head, items, total, payment, actions);
      list.append(card);
    }
  }

  function formatDate(value) {
    const parsed = new Date(String(value || '').replace(' ', 'T'));
    if (Number.isNaN(parsed.getTime())) return String(value || '');
    return new Intl.DateTimeFormat('es-MX', { dateStyle: 'medium', timeStyle: 'short' }).format(parsed);
  }

  async function openOrderHistory() {
    const dialog = byId('store-orders-dialog');
    const list = byId('store-orders-list');
    if (!dialog || !list) return;
    list.textContent = 'Cargando tus pedidos…';
    openDialog(dialog);
    try {
      const response = await fetch(ordersUrl, {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
      });
      const data = await readJsonResponse(response);
      if (!response.ok) throw new Error(data.error || 'No se pudo cargar el historial.');
      renderOrderHistory(data.orders);
    } catch (error) {
      const message = document.createElement('p');
      message.className = 'store-orders-error';
      message.textContent = error instanceof Error ? error.message : 'No se pudo cargar el historial.';
      const retry = document.createElement('button');
      retry.type = 'button';
      retry.className = 'store-secondary-button';
      retry.textContent = 'Intentar nuevamente';
      retry.addEventListener('click', openOrderHistory, { once: true });
      list.replaceChildren(message, retry);
    }
  }

  function openTracking(order) {
    const dialog = byId('store-tracking-dialog');
    const content = byId('store-tracking-content');
    if (!dialog || !content) return;
    activeTrackingOrder = order;
    content.replaceChildren();
    const pickup = order.pickup;
    const folio = document.createElement('strong');
    folio.textContent = `Folio ${order.folio || ''}`;
    const date = document.createElement('small');
    date.textContent = formatDate(order.created_at);
    content.append(folio, date);

    const status = pickup ? pickup.status : order.status;
    const payment = document.createElement('p');
    const paymentLabels = { efectivo: pickup ? 'Efectivo al recoger' : 'Efectivo contra entrega', tarjeta: 'Tarjeta demo', transferencia: 'Transferencia' };
    const paymentStatusLabels = { pendiente: 'Pendiente de pago', pagado: 'Pagado', en_verificacion: 'En verificación', fallido: 'Fallido' };
    payment.textContent = `Pago: ${paymentLabels[order.payment?.method || order.payment_method] || 'No disponible'} · ${paymentStatusLabels[order.payment?.status || order.payment_status] || 'No disponible'}`;
    content.append(payment);
    const timeline = document.createElement('div');
    timeline.className = 'store-tracking-timeline';
    const steps = pickup
      ? [
          ['confirmado', 'Confirmado'],
          ['listo', 'Listo para recoger'],
          ['recogido', 'Recogido'],
        ]
      : [
          ['confirmado', 'Confirmado'],
          ['entregado', 'Entregado'],
        ];
    const activeIndex = pickup
      ? (status === 'pendiente' ? 0 : status === 'listo' ? 1 : 2)
      : (status === 'entregado' ? 1 : 0);
    steps.forEach(([key, label], index) => {
      const step = document.createElement('span');
      step.className = `store-tracking-step${index <= activeIndex ? ' is-active' : ''}`;
      step.textContent = label;
      timeline.append(step);
    });
    content.append(timeline);

    if (pickup) {
      const branch = document.createElement('p');
      branch.textContent = `${pickup.branch_name} · ${pickup.branch_address}`;
      content.append(branch);
      const code = document.createElement('div');
      code.className = 'store-tracking-code';
      code.innerHTML = '<span>Código de recogida</span>';
      const codeValue = document.createElement('strong');
      codeValue.textContent = pickup.code || '';
      code.append(codeValue);
      content.append(code);
      const map = document.createElement('div');
      map.className = 'store-tracking-map';
      content.append(map);
      window.setTimeout(() => {
        if (typeof window.L !== 'undefined') {
          const trackingMap = window.L.map(map, { scrollWheelZoom: false })
            .setView([Number(pickup.latitude), Number(pickup.longitude)], 15);
          window.L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; OpenStreetMap',
          }).addTo(trackingMap);
          window.L.marker([Number(pickup.latitude), Number(pickup.longitude)]).addTo(trackingMap);
        } else {
          map.textContent = 'Mapa no disponible. Usa la dirección indicada.';
        }
      }, 0);

      if (status !== 'recogido') {
        const codeInput = document.createElement('input');
        codeInput.className = 'store-field';
        codeInput.type = 'text';
        codeInput.placeholder = 'Ingresa el código de recogida';
        codeInput.setAttribute('aria-label', 'Código de recogida');
        const confirm = document.createElement('button');
        confirm.type = 'button';
        confirm.className = 'store-primary-button';
        confirm.textContent = 'Confirmar recogida';
        confirm.addEventListener('click', () => confirmPickup(order, codeInput.value));
        content.append(codeInput, confirm);
      }
    } else {
      const address = document.createElement('p');
      address.textContent = `Entrega a domicilio: ${order.customer?.address || ''}`;
      content.append(address);
    }

    const satisfaction = byId('store-satisfaction');
    if (pickup && status === 'recogido' && !pickup.survey_completed) {
      if (satisfaction) {
        satisfaction.hidden = false;
        const form = byId('store-satisfaction-form');
        if (form) form.dataset.saleId = String(order.id);
      }
    } else if (satisfaction) {
      satisfaction.hidden = true;
    }
    openDialog(dialog);
  }

  async function confirmPickup(order, pickupCode) {
    try {
      const response = await fetch(ordersUrl, {
        method: 'POST',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
        credentials: 'same-origin',
        body: JSON.stringify({
          action: 'confirm_pickup',
          order_id: order.id,
          pickup_code: pickupCode,
          csrf_token: storeRoot.dataset.csrfToken,
          order_token: storeRoot.dataset.orderToken,
        }),
      });
      const data = await readJsonResponse(response);
      if (!response.ok) throw new Error(data.error || 'No se pudo confirmar la recogida.');
      if ('Notification' in window && Notification.permission === 'granted') {
        new Notification('Recogida confirmada', {
          body: `El pedido ${order.folio} fue recogido correctamente.`,
        });
      }
      showToast('Recogida confirmada. Gracias por tu compra.');
      order.pickup.status = 'recogido';
      openTracking(order);
      loadNotifications();
    } catch (error) {
      showToast(error instanceof Error ? error.message : 'No se pudo confirmar la recogida.', true);
    }
  }

  const knownNotificationIds = new Set();
  let notificationsPrimed = false;

  async function loadNotifications(markRead = false, silent = false) {
    if (!notificationsUrl) return;
    try {
      if (markRead) {
        const markResponse = await fetch(notificationsUrl, {
          method: 'POST',
          headers: {
            Accept: 'application/json',
            'X-CSRF-Token': storeRoot.dataset.csrfToken,
          },
          credentials: 'same-origin',
        });
        const markData = await readJsonResponse(markResponse);
        if (!markResponse.ok) throw new Error(markData.error || 'No se pudieron marcar las notificaciones como leídas.');
      }
      const response = await fetch(notificationsUrl, {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
      });
      const data = await readJsonResponse(response);
      if (!response.ok) throw new Error(data.error || 'No se pudieron cargar las notificaciones.');
      const notifications = Array.isArray(data.notifications) ? data.notifications : [];
      notifications.forEach((notification) => {
        const id = String(notification.id);
        if (
          notificationsPrimed &&
          !knownNotificationIds.has(id) &&
          !notification.leida &&
          'Notification' in window &&
          Notification.permission === 'granted'
        ) {
          const browserNotification = new Notification(String(notification.titulo || 'OmniStock'), {
            body: String(notification.mensaje || 'Hay una actualización de tu pedido.'),
          });
          browserNotification.onclick = () => {
            window.focus();
            openDialog(byId('store-notifications-dialog'));
          };
        }
        knownNotificationIds.add(id);
      });
      notificationsPrimed = true;
      const badge = byId('store-notification-count');
      if (badge) {
        const unread = Number(data.unread_count) || 0;
        badge.textContent = String(unread);
        badge.hidden = unread === 0;
      }
      const list = byId('store-notifications-list');
      const loadStatus = byId('store-notifications-load-status');
      if (loadStatus) loadStatus.textContent = '';
      if (list) {
        list.replaceChildren();
        if (notifications.length === 0) {
          const empty = document.createElement('p');
          empty.textContent = 'No tienes notificaciones nuevas.';
          list.append(empty);
        }
        notifications.forEach((notification) => {
          const card = document.createElement('article');
          card.className = 'store-notification-card';
          const title = document.createElement('strong');
          title.textContent = notification.titulo;
          const message = document.createElement('p');
          message.textContent = notification.mensaje;
          const date = document.createElement('small');
          date.textContent = formatDate(notification.creado_en);
          card.append(title, message, date);
          list.append(card);
        });
      }
    } catch (error) {
      const loadStatus = byId('store-notifications-load-status');
      if (loadStatus) loadStatus.textContent = error instanceof Error ? error.message : 'No se pudieron cargar las notificaciones.';
      if (!silent) showToast(error instanceof Error ? error.message : 'No se pudieron cargar las notificaciones.', true);
    }
  }

  function showOrderConfirmation(order) {
    const dialog = byId('store-confirmation-dialog');
    if (!dialog) return;
    dialog.dataset.orderJson = JSON.stringify(order);
    const paymentLabels = {
      efectivo: order.pickup ? 'Efectivo al recoger' : 'Efectivo contra entrega',
      tarjeta: 'Tarjeta demo',
      transferencia: 'Transferencia',
    };
    const paymentStatuses = { pendiente: 'Pendiente de pago', pagado: 'Pagado', en_verificacion: 'En verificación', fallido: 'Fallido' };
    const paymentMethod = Number(order.total) === 0 ? 'Sin cargo' : paymentLabels[order.payment_method] || 'Método no disponible';
    const paymentStatus = paymentStatuses[order.payment_status] || 'Estado no disponible';
    const summary = byId('store-confirmation-payment');
    if (summary) {
      summary.replaceChildren();
      const paymentLine = document.createElement('span');
      const paymentName = document.createElement('strong');
      paymentName.textContent = `${paymentMethod}: `;
      paymentLine.append(paymentName, document.createTextNode(paymentStatus));
      summary.append(paymentLine);
    }
    if (order.payment_reference) {
      const reference = document.createElement('span');
      reference.textContent = `Referencia: ${order.payment_reference}`;
      summary?.append(reference);
    }
    if (order.pickup?.branch_name) {
      const pickup = document.createElement('span');
      pickup.textContent = `Recogida en: ${order.pickup.branch_name}`;
      summary?.append(pickup);
    }
    const delivery = byId('store-confirmation-delivery');
    delivery.replaceChildren();
    const deliveryDetails = [
      `Fecha: ${formatDate(order.created_at)}`,
      `Modo: ${order.pickup ? 'Presencial' : 'En línea'}`,
      ...(order.pickup
        ? [`Sucursal: ${order.pickup.branch_name}`, `Código de recogida: ${order.pickup.code}`]
        : [`Dirección: ${order.delivery_address || 'No disponible'}`]),
    ];
    for (const detail of deliveryDetails) {
      const line = document.createElement('span');
      line.textContent = detail;
      delivery.append(line);
    }
    const paymentCopy = Number(order.total) === 0
      ? 'El pedido no tiene cargo.'
      : order.payment_method === 'tarjeta'
      ? 'La autorización de tarjeta demo se completó sin realizar un cargo real.'
      : order.payment_method === 'transferencia'
        ? 'Tu pedido quedó en verificación. El depósito no se confirma automáticamente.'
        : order.pickup
          ? 'Tu pedido quedó confirmado. Paga en la sucursal al recogerlo.'
          : 'Tu pedido quedó confirmado. El pago está pendiente contra entrega.';
    byId('store-confirmation-copy').textContent =
      `Pedido por ${formatCents(Math.round(Number(order.total) * 100))}. ${paymentCopy}`;
    byId('store-confirmation-folio').textContent = order.folio || '';
    byId('store-confirmation-subtotal').textContent = formatCents(Math.round(Number(order.subtotal) * 100));
    byId('store-confirmation-tax').textContent = formatCents(Math.round(Number(order.tax) * 100));
    byId('store-confirmation-total').textContent = formatCents(Math.round(Number(order.total) * 100));
    const ticketLink = byId('store-confirmation-ticket');
    const ticketHref = orderTicketHref(order);
    if (ticketLink) {
      ticketLink.hidden = !ticketHref;
      if (ticketHref) ticketLink.href = ticketHref;
      else ticketLink.removeAttribute('href');
    }
    const lines = byId('store-confirmation-lines');
    lines.replaceChildren();
    for (const item of Array.isArray(order.items) ? order.items : []) {
      const line = document.createElement('div');
      line.className = 'store-confirmation-line';
      const name = document.createElement('span');
      name.textContent = `${item.quantity} × ${item.name} · ${formatCents(Math.round(Number(item.unit_price) * 100))} c/u`;
      const amount = document.createElement('strong');
      amount.textContent = formatCents(Math.round(Number(item.subtotal) * 100));
      line.append(name, amount);
      lines.append(line);
    }
    openDialog(dialog);
  }

  let pickupBranches = [];
  let pickupMap = null;
  let pickupMarkers = [];
  let pickupTilesFailed = false;

  function selectPickupBranch(branch) {
    byId('store-pickup-branch-id').value = String(branch.id);
    document.querySelectorAll('[data-pickup-id]').forEach((card) => {
      const selected = String(card.dataset.pickupId) === String(branch.id);
      card.classList.toggle('is-selected', selected);
      const radio = card.querySelector('input[type="radio"]');
      if (radio) radio.checked = selected;
    });
    const selectedMarker = pickupMarkers.find(({ branchId }) => branchId === String(branch.id))?.marker;
    selectedMarker?.openPopup();
  }

  function renderPickupMap(userLocation = null) {
    const list = byId('store-pickup-list');
    const mapStatus = byId('store-map-status');
    if (!list) return;
    const branches = storefrontUtils.sortBranchesByDistance(pickupBranches, userLocation);
    list.replaceChildren();
    for (const branch of branches) {
      const card = document.createElement('label');
      card.className = 'store-pickup-card';
      card.dataset.pickupId = String(branch.id);
      const radio = document.createElement('input');
      radio.type = 'radio';
      radio.name = 'pickup_branch_choice';
      radio.value = String(branch.id);
      radio.addEventListener('change', () => selectPickupBranch(branch));
      const copy = document.createElement('span');
      const name = document.createElement('strong');
      name.textContent = branch.name;
      const address = document.createElement('small');
      address.textContent = branch.address;
      copy.append(name, address);
      if (Number.isFinite(branch.distance)) {
        const distance = document.createElement('b');
        distance.textContent = `${branch.distance < 1 ? '<1' : branch.distance.toFixed(1)} km`;
        copy.append(distance);
      }
      card.append(radio, copy);
      list.append(card);
    }
    if (branches.length > 0) selectPickupBranch(branches[0]);

    const mapContainer = byId('store-pickup-map');
    if (!mapContainer || typeof window.L === 'undefined') {
      if (mapStatus) mapStatus.textContent = 'Mapa no disponible; puedes elegir una sucursal de la lista.';
      return;
    }
    if (!pickupMap) {
      pickupMap = window.L.map(mapContainer, { scrollWheelZoom: false });
      const tileLayer = window.L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; OpenStreetMap',
      }).addTo(pickupMap);
      tileLayer.on('tileerror', () => {
        pickupTilesFailed = true;
        if (mapStatus) mapStatus.textContent = 'El mapa no pudo cargar todos los mosaicos; puedes elegir una sucursal de la lista.';
      });
    }
    pickupMarkers.forEach(({ marker }) => marker.remove());
    pickupMarkers = [];
    const points = [];
    for (const branch of branches) {
      const latitude = Number(branch.latitude);
      const longitude = Number(branch.longitude);
      if (!Number.isFinite(latitude) || !Number.isFinite(longitude) ||
          Math.abs(latitude) > 90 || Math.abs(longitude) > 180) continue;
      const marker = window.L.marker([latitude, longitude]).addTo(pickupMap);
      const popup = document.createElement('div');
      const popupName = document.createElement('strong');
      popupName.textContent = branch.name;
      const popupAddress = document.createElement('p');
      popupAddress.textContent = branch.address;
      popup.append(popupName, popupAddress);
      marker.bindPopup(popup);
      marker.on('click', () => selectPickupBranch(branch));
      pickupMarkers.push({ branchId: String(branch.id), marker });
      points.push([latitude, longitude]);
    }
    if (points.length === 1) pickupMap.setView(points[0], 15);
    if (points.length > 1) pickupMap.fitBounds(points, { padding: [30, 30] });
    if (branches.length > 0) selectPickupBranch(branches[0]);
    if (mapStatus && !pickupTilesFailed) {
      mapStatus.textContent = `${branches.length} sucursal(es) disponible(s).`;
    }
  }

  async function loadPickupBranches() {
    const mapStatus = byId('store-map-status');
    if (!pickupUrl) return;
    if (mapStatus) mapStatus.textContent = 'Cargando sucursales…';
    try {
      const response = await fetch(pickupUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
      const data = await readJsonResponse(response);
      if (!response.ok) throw new Error(data.error || 'No se pudieron cargar las sucursales.');
      pickupBranches = Array.isArray(data.branches) ? data.branches : [];
      renderPickupMap();
    } catch (error) {
      if (mapStatus) mapStatus.textContent = error instanceof Error ? error.message : 'No se pudieron cargar las sucursales.';
    }
  }

  async function submitOrder(event) {
    event.preventDefault();
    const form = byId('store-checkout-form');
    const submit = byId('store-order-submit');
    const errorBox = byId('store-form-error');
    if (!form || submittingOrder) return;
    errorBox.hidden = true;
    const selectedMethod = document.querySelector('input[name="payment_method"]:checked')?.value || 'efectivo';
    if (selectedMethod === 'tarjeta' && !/^[0-9]{4}$/.test(byId('store-demo-card-pin')?.value || '')) {
      errorBox.textContent = 'Ingresa un PIN demo de exactamente 4 dígitos.';
      errorBox.hidden = false;
      byId('store-demo-card-pin')?.focus();
      return;
    }
    if (!form.reportValidity()) return;
    if (cart.size === 0) {
      showCartStep(false);
      showToast('Agrega productos antes de confirmar el pedido.', true);
      return;
    }

    const formData = new FormData(form);
    const paymentMethod = String(formData.get('payment_method') || 'efectivo');
    const deliveryType = String(formData.get('delivery_type') || 'pickup');
    if (deliveryType === 'pickup' && !formData.get('pickup_branch_id')) {
      errorBox.textContent = 'Selecciona una sucursal activa para recoger tu pedido.';
      errorBox.hidden = false;
      return;
    }

    if (paymentMethod === 'transferencia' && !transferDetails?.reference) {
      errorBox.textContent = 'Carga los datos de transferencia antes de confirmar el pago.';
      errorBox.hidden = false;
      return;
    }

    const body = {
      csrf_token: storeRoot.dataset.csrfToken,
      order_token: storeRoot.dataset.orderToken,
      items: [...cart].map(([id, quantity]) => ({ id, quantity, expected_price_cents: priceCents(productsById.get(id)) })),
      name: String(formData.get('name') || '').trim(),
      email: String(formData.get('email') || '').trim(),
      phone: String(formData.get('phone') || '').trim(),
      address: String(formData.get('address') || '').trim(),
      delivery_type: deliveryType,
      pickup_branch_id: Number(formData.get('pickup_branch_id') || 0) || null,
      payment_method: paymentMethod,
      ...(paymentMethod === 'tarjeta' ? { demo_card_authorized: true } : {}),
      ...(paymentMethod === 'transferencia' ? { transfer_reference: transferDetails.reference } : {}),
    };

    submittingOrder = true;
    const processingOverlay = byId('store-processing-overlay');
    if (processingOverlay) processingOverlay.hidden = false;
    storeRoot.setAttribute('aria-busy', 'true');
    updatePaymentButton();
    try {
      if (paymentMethod === 'tarjeta') {
        await new Promise((resolve) => window.setTimeout(resolve, 750));
      }
      const response = await fetch(ordersUrl, {
        method: 'POST',
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
        },
        credentials: 'same-origin',
        body: JSON.stringify(body),
      });
      const data = await readJsonResponse(response);
      if (!response.ok) {
        if (response.status === 409) {
          await loadPromotions();
          renderCatalog();
          renderCart();
        }
        throw new Error(data.error || 'No se pudo completar el pedido.');
      }
      if (!data.order || !data.order.folio || !Array.isArray(data.order.updated_stock)) {
        throw new Error('El pedido se procesó, pero no se pudo mostrar la confirmación. Consulta Mis pedidos.');
      }

      if (typeof data.order_token === 'string') storeRoot.dataset.orderToken = data.order_token;
      for (const updated of data.order.updated_stock) {
        const product = productsById.get(String(updated.id));
        if (product) product.stock = updated.stock === null ? null : Number(updated.stock);
      }
      cart.clear();
      persistCart();
      renderCart();
      renderCatalogStats();
      renderHeroProducts();
      renderCategoryCarousel();
      renderCatalog();
      if (transferCountdownTimer !== null) window.clearInterval(transferCountdownTimer);
      transferCountdownTimer = null;
      transferDetails = null;
      form.reset();
      closeDialog(byId('store-cart-dialog'));
      showOrderConfirmation(data.order);
      loadClientRecommendations();
    } catch (error) {
      errorBox.textContent = error instanceof Error
        ? error.message
        : 'No se pudo completar el pedido. Revisa tu conexión e inténtalo nuevamente.';
      errorBox.hidden = false;
    } finally {
      submittingOrder = false;
      if (processingOverlay) processingOverlay.hidden = true;
      storeRoot.removeAttribute('aria-busy');
      updatePaymentButton();
    }
  }

  searchInput?.addEventListener('input', renderCatalog);
  document.querySelector('.store-logout')?.addEventListener('click', () => {
    try {
      window.localStorage.removeItem(cartStorageKey);
    } catch {
      showToast('No se pudo limpiar el carrito de esta sesión.', true);
    }
  });
  searchForm?.addEventListener('submit', (event) => {
    event.preventDefault();
    renderCatalog();
    document.querySelector('#store-catalog')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
  });
  sortSelect?.addEventListener('change', renderCatalog);
  availableOnlyInput?.addEventListener('change', renderCatalog);
  categoriesContainer?.addEventListener('click', (event) => {
    const button = event.target.closest('button[data-category]');
    if (!button) return;
    selectedCategory = button.dataset.category || '';
    renderCategories();
    renderCatalog();
  });
  grid?.addEventListener('click', handleCategoryCarouselProductAction);
  byId('store-offers-grid')?.addEventListener('click', handleCategoryCarouselProductAction);
  categoryCarouselTrack?.addEventListener('click', handleCategoryCarouselProductAction);
  categoryCarouselTrack?.addEventListener('scroll', () => {
    if (categoryCarouselSettleTimer !== null) window.clearTimeout(categoryCarouselSettleTimer);
    categoryCarouselSettleTimer = window.setTimeout(settleCategoryCarouselScroll, 220);
  }, { passive: true });
  carouselElement('prev')?.addEventListener('click', () => moveCategoryCarousel(-1));
  carouselElement('next')?.addEventListener('click', () => moveCategoryCarousel(1));
  carouselElement('toggle')?.addEventListener('click', () => {
    if (reducedMotionQuery?.matches) return;
    if (categoryCarouselPauseReasons.has('user')) {
      categoryCarouselPauseReasons.delete('user');
    } else {
      categoryCarouselPauseReasons.add('user');
    }
    updateCategoryCarouselControls();
    syncCategoryCarouselAutoplay();
  });
  categoryCarousel?.addEventListener('mouseenter', () => {
    categoryCarouselPauseReasons.add('hover');
    updateCategoryCarouselControls();
    syncCategoryCarouselAutoplay();
  });
  categoryCarousel?.addEventListener('mouseleave', () => {
    categoryCarouselPauseReasons.delete('hover');
    updateCategoryCarouselControls();
    syncCategoryCarouselAutoplay();
  });
  categoryCarousel?.addEventListener('focusin', () => {
    categoryCarouselPauseReasons.add('focus');
    updateCategoryCarouselControls();
    syncCategoryCarouselAutoplay();
  });
  categoryCarousel?.addEventListener('focusout', (event) => {
    if (!categoryCarousel.contains(event.relatedTarget)) {
      categoryCarouselPauseReasons.delete('focus');
      updateCategoryCarouselControls();
      syncCategoryCarouselAutoplay();
    }
  });
  categoryCarousel?.addEventListener('keydown', (event) => {
    if (event.key === 'ArrowRight' || event.key === 'ArrowLeft') {
      event.preventDefault();
      moveCategoryCarousel(event.key === 'ArrowRight' ? 1 : -1);
    } else if (event.key === 'Home') {
      event.preventDefault();
      goToCategoryCarouselIndex(0);
    } else if (event.key === 'End') {
      event.preventDefault();
      goToCategoryCarouselIndex(categoryCarouselItems.length - 1);
    }
  });
  document.addEventListener('visibilitychange', syncCategoryCarouselAutoplay);
  reducedMotionQuery?.addEventListener?.('change', syncCategoryCarouselAutoplay);
  retryButton?.addEventListener('click', loadCatalog);
  document.querySelectorAll('input[name="purchase_mode"]').forEach((radio) => {
    radio.addEventListener('change', () => {
      if (!radio.checked) return;
      purchaseMode = radio.value;
      if (!canOrder && loginUrl) window.location.href = `${loginUrl}&mode=${purchaseMode}`;
    });
    byId('store-mode-login')?.addEventListener('click', () => {
      if (loginUrl) window.location.href = `${loginUrl}&mode=${purchaseMode}`;
    });
  });

  if (canOrder) {
    byId('store-cart-open')?.addEventListener('click', () => {
      renderCart();
      showCartStep(false);
      openDialog(byId('store-cart-dialog'));
    });
    byId('store-orders-open')?.addEventListener('click', openOrderHistory);
    byId('store-checkout-open')?.addEventListener('click', () => {
      if (cart.size === 0) return;
      if (!offersAvailable) {
        showToast('No se pudieron validar los precios. Inténtalo nuevamente.', true);
        return;
      }
      const delivery = document.querySelector(`input[name="delivery_type"][value="${purchaseMode === 'presencial' ? 'pickup' : 'domicilio'}"]`);
      if (delivery) {
        delivery.checked = true;
        delivery.dispatchEvent(new Event('change'));
      }
      showCartStep(true);
      loadPickupBranches();
    });
    byId('store-checkout-back')?.addEventListener('click', () => showCartStep(false));
    byId('store-payment-next')?.addEventListener('click', () => {
      const form = byId('store-checkout-form');
      const errorBox = byId('store-form-error');
      if (!form || !errorBox) return;
      errorBox.hidden = true;
      if (!form.reportValidity()) return;
      const data = new FormData(form);
      if (data.get('delivery_type') === 'pickup' && !data.get('pickup_branch_id')) {
        errorBox.textContent = 'Selecciona una sucursal activa para recoger tu pedido.';
        errorBox.hidden = false;
        byId('store-pickup-list')?.focus();
        return;
      }
      showCheckoutStage(true);
    });
    byId('store-payment-back')?.addEventListener('click', () => showCheckoutStage(false));
    document.querySelectorAll('input[name="payment_method"]').forEach((radio) => {
      radio.addEventListener('change', updatePaymentMethodPanel);
    });
    byId('store-cart-lines')?.addEventListener('click', (event) => {
      const button = event.target.closest('button[data-cart-action]');
      if (!button) return;
      const productId = String(button.dataset.productId);
      const quantity = cart.get(productId) || 0;
      if (button.dataset.cartAction === 'remove') cart.delete(productId);
      if (button.dataset.cartAction === 'decrease' && quantity > 1) cart.set(productId, quantity - 1);
      if (button.dataset.cartAction === 'increase') {
        const product = productsById.get(productId);
        if (product && quantity < Math.min(100, stockFor(product))) cart.set(productId, quantity + 1);
      }
      persistCart();
      renderCart();
    });
    byId('store-checkout-form')?.addEventListener('submit', submitOrder);
    byId('store-notifications-open')?.addEventListener('click', () => {
      openDialog(byId('store-notifications-dialog'));
      loadNotifications(true);
    });
    byId('store-enable-browser-notifications')?.addEventListener('click', async () => {
      const status = byId('store-browser-notifications-status');
      if (!('Notification' in window)) {
        if (status) status.textContent = 'Este navegador no admite notificaciones del sistema.';
        return;
      }
      try {
        const permission = await Notification.requestPermission();
        if (status) {
          status.textContent = permission === 'granted'
            ? 'Avisos activados mientras esta página permanezca abierta; el navegador puede limitar la actividad en segundo plano.'
            : 'No se activaron avisos. Puedes revisar las actualizaciones dentro de la tienda.';
        }
      } catch {
        if (status) status.textContent = 'No se pudo solicitar permiso. Revisa la configuración del navegador.';
      }
    });
    const satisfactionForm = byId('store-satisfaction-form');
    satisfactionForm?.addEventListener('submit', async (event) => {
      event.preventDefault();
      if (!satisfactionForm.reportValidity()) return;
      const data = new FormData(satisfactionForm);
      const orderId = Number(satisfactionForm.dataset.saleId);
      const rating = Number(data.get('satisfaction_rating'));
      try {
        const response = await fetch(ordersUrl, {
          method: 'POST',
          headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
          credentials: 'same-origin',
          body: JSON.stringify({
            action: 'submit_survey',
            order_id: orderId,
            found: data.get('satisfaction_found'),
            prices: data.get('satisfaction_prices'),
            rating,
            comment: String(data.get('satisfaction_comment') || '').trim(),
            wait_time: data.get('satisfaction_wait_time'),
            product_condition: data.get('satisfaction_product_condition'),
            recommendation: data.get('satisfaction_recommendation'),
            tags: data.getAll('satisfaction_tags'),
            csrf_token: storeRoot.dataset.csrfToken,
            order_token: storeRoot.dataset.orderToken,
          }),
        });
        const result = await readJsonResponse(response);
        if (!response.ok) throw new Error(result.error || 'No se pudo guardar la opinión.');
        satisfactionForm.hidden = true;
        if (activeTrackingOrder?.pickup) activeTrackingOrder.pickup.survey_completed = true;
        const confirmation = byId('store-confirmation-dialog');
        if (activeTrackingOrder && confirmation) confirmation.dataset.orderJson = JSON.stringify(activeTrackingOrder);
        const feedback = byId('store-satisfaction-feedback');
        if (feedback) feedback.textContent = 'Gracias por tu opinión.';
        showToast('Gracias por tu opinión.');
      } catch (error) {
        showToast(error instanceof Error ? error.message : 'No se pudo guardar la opinión.', true);
      }
    });
    byId('store-confirmation-track')?.addEventListener('click', () => {
      const confirmation = byId('store-confirmation-dialog');
      if (!confirmation?.dataset.orderJson) return;
      const order = JSON.parse(confirmation.dataset.orderJson);
      closeDialog(confirmation);
      openTracking(order);
    });
    document.querySelectorAll('input[name="delivery_type"]').forEach((radio) => {
      radio.addEventListener('change', () => {
        const pickupSection = byId('store-pickup-section');
        if (pickupSection) pickupSection.hidden = radio.value !== 'pickup' || !radio.checked;
        const isPickup = radio.value === 'pickup';
        purchaseMode = isPickup ? 'presencial' : 'enlinea';
        const mode = document.querySelector(`input[name="purchase_mode"][value="${purchaseMode}"]`);
        if (mode) mode.checked = true;
        for (const payment of document.querySelectorAll('input[name="payment_method"]')) {
          if (payment.value !== 'efectivo') {
            payment.disabled = isPickup;
            payment.closest('label').hidden = isPickup;
          } else if (isPickup) {
            payment.checked = true;
          }
        }
        const cashPanel = byId('store-cash-panel');
        if (cashPanel) {
          cashPanel.querySelector('strong').textContent = isPickup ? 'Paga al recoger' : 'Paga contra entrega';
          cashPanel.querySelector('p').textContent = isPickup
            ? 'Tu pedido quedará pendiente de pago. Paga en la sucursal seleccionada.'
            : 'Tu pedido quedará pendiente de pago hasta su entrega.';
        }
        const cashLabel = document.querySelector('input[name="payment_method"][value="efectivo"]')?.closest('label');
        if (cashLabel) {
          cashLabel.querySelector('strong').textContent = isPickup ? 'Efectivo al recoger' : 'Efectivo contra entrega';
          cashLabel.querySelector('small').textContent = isPickup ? 'Paga en la sucursal.' : 'Paga al recibir tu pedido.';
        }
        updatePaymentMethodPanel();
        const note = document.querySelector('.store-delivery-note');
        if (note) {
          note.querySelector('strong').textContent = radio.value === 'pickup' ? 'Recoge en tienda' : 'Entrega a domicilio';
          note.querySelector('small').textContent = radio.value === 'pickup'
            ? 'Elige una sucursal activa y revisa su ubicación.'
            : 'Modalidad de entrega demo, sin costo.';
        }
      });
    });
    byId('store-use-location')?.addEventListener('click', () => {
      if (!navigator.geolocation) {
        showToast('Tu navegador no permite obtener la ubicación.', true);
        return;
      }
      byId('store-map-status').textContent = 'Buscando tu ubicación…';
      navigator.geolocation.getCurrentPosition(
        (position) => renderPickupMap({
          latitude: position.coords.latitude,
          longitude: position.coords.longitude,
        }),
        () => {
          byId('store-map-status').textContent = 'No se obtuvo la ubicación; puedes elegir una sucursal de la lista.';
        },
        { enableHighAccuracy: false, timeout: 8000, maximumAge: 300000 }
      );
    });
    byId('store-continue-shopping')?.addEventListener('click', () => closeDialog(byId('store-confirmation-dialog')));
    byId('store-confirmation-print')?.addEventListener('click', () => window.print());
  }

  renderSkeletons();
  if (canOrder) {
    loadNotifications();
    window.setInterval(() => {
      if (document.visibilityState === 'visible') loadNotifications(false, true);
    }, 60000);
    document.addEventListener('visibilitychange', () => {
      if (document.visibilityState === 'visible') loadNotifications(false, true);
    });
  }
  loadCatalog();
  loadStoreReviews();
}
