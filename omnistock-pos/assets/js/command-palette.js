(() => {
  const searchInput = document.querySelector('#search-input');
  const productGrid = document.querySelector('#product-grid');
  const cartItems = document.querySelector('#cart-items');
  const toast = document.querySelector('#toast');
  const catalogStatus = document.querySelector('#catalog-status');
  const dialog = document.querySelector('.omni-premium-command-dialog');

  if (!searchInput || !productGrid || !dialog) return;

  const commandSearch = dialog.querySelector('.omni-premium-command-search');
  const results = dialog.querySelector('.omni-premium-command-results');
  const status = dialog.querySelector('.omni-premium-command-status');
  if (!commandSearch || !results || !status) return;

  let toastTimer;

  function announce(message, tone = 'error') {
    if (!toast) return;
    toast.textContent = message;
    toast.classList.add('visible');
    toast.classList.toggle('omni-premium-toast-error', tone === 'error');
    toast.classList.toggle('omni-premium-toast-success', tone === 'success');
    window.clearTimeout(toastTimer);
    toastTimer = window.setTimeout(() => {
      toast.classList.remove('visible');
    }, 2600);
  }

  function getAvailableProducts() {
    return [...productGrid.querySelectorAll('.product-card')]
      .filter((card) => !card.hidden)
      .map((card) => ({
        card,
        name: card.querySelector('.product-info h3')?.textContent.trim() || 'Producto',
        category: card.querySelector('.product-category')?.textContent.trim() || '',
        code: card.querySelector('.product-code')?.textContent.trim() || '',
        stock: card.querySelector('.stock-badge')?.textContent.trim() || '',
        price: card.querySelector('.product-bottom > strong')?.textContent.trim() || '',
        addButton: card.querySelector('.add-button[data-add]'),
      }));
  }

  function setStatus(message) {
    status.textContent = message;
    status.hidden = false;
  }

  function renderResults() {
    const query = commandSearch.value.trim();
    if (searchInput.value !== query) {
      searchInput.value = query;
      searchInput.dispatchEvent(new Event('input', { bubbles: true }));
    }

    results.replaceChildren();
    const products = getAvailableProducts();
    if (!products.length) {
      const currentStatus = catalogStatus?.textContent.trim();
      setStatus(currentStatus || 'No hay productos que coincidan con la búsqueda.');
      return;
    }

    status.hidden = true;
    products.slice(0, 8).forEach((product) => {
      const option = document.createElement('button');
      option.type = 'button';
      option.className = 'omni-premium-command-result';
      option.disabled = !product.addButton || product.addButton.disabled;
      option.setAttribute('aria-label', [
        product.name,
        product.category,
        product.stock,
        product.price,
      ].filter(Boolean).join(', '));

      const name = document.createElement('span');
      name.className = 'omni-premium-command-result-name';
      name.textContent = product.name;

      const meta = document.createElement('span');
      meta.className = 'omni-premium-command-result-meta';
      meta.textContent = [product.category, product.code, product.stock].filter(Boolean).join(' · ');

      const price = document.createElement('span');
      price.className = 'omni-premium-command-result-price';
      price.textContent = product.price;

      option.append(name, meta, price);
      option.addEventListener('click', () => {
        if (option.disabled) return;
        dialog.close();
        product.addButton.click();
        searchInput.focus({ preventScroll: true });
      });
      results.append(option);
    });
  }

  function openPalette() {
    if ([...document.querySelectorAll('dialog[open]')].some((openDialog) => openDialog !== dialog)) return;
    if (!dialog.open) dialog.showModal();
    commandSearch.value = searchInput.value;
    renderResults();
    commandSearch.focus();
    commandSearch.select();
  }

  function visibleAddButton() {
    return getAvailableProducts()
      .find((product) => product.addButton && !product.addButton.disabled)?.addButton;
  }

  function focusFirstProduct() {
    const button = visibleAddButton();
    if (button) {
      button.click();
      return;
    }

    if (getAvailableProducts().length) {
      announce('Los productos encontrados no tienen existencias disponibles.');
    }
  }

  document.addEventListener('keydown', (event) => {
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
      event.preventDefault();
      openPalette();
      return;
    }

    const editing = event.target instanceof Element &&
      event.target.closest('input, textarea, select, [contenteditable="true"]');
    if (
      event.key === '/' &&
      !editing &&
      !document.querySelector('dialog[open]')
    ) {
      event.preventDefault();
      searchInput.focus();
      return;
    }

    if (event.key === 'Enter' && event.target === searchInput) {
      event.preventDefault();
      focusFirstProduct();
    }
  });

  commandSearch.addEventListener('input', renderResults);
  commandSearch.addEventListener('keydown', (event) => {
    if (event.key === 'ArrowDown') {
      const firstOption = results.querySelector('.omni-premium-command-result:not(:disabled)');
      if (firstOption) {
        event.preventDefault();
        firstOption.focus();
      }
    } else if (event.key === 'Enter') {
      const firstOption = results.querySelector('.omni-premium-command-result:not(:disabled)');
      if (firstOption) {
        event.preventDefault();
        firstOption.click();
      }
    }
  });

  results.addEventListener('keydown', (event) => {
    if (!['ArrowDown', 'ArrowUp'].includes(event.key)) return;
    const options = [...results.querySelectorAll('.omni-premium-command-result:not(:disabled)')];
    const currentIndex = options.indexOf(document.activeElement);
    const nextIndex = event.key === 'ArrowDown'
      ? Math.min(currentIndex + 1, options.length - 1)
      : Math.max(currentIndex - 1, 0);
    if (options[nextIndex]) {
      event.preventDefault();
      options[nextIndex].focus();
    }
  });

  productGrid.addEventListener('click', (event) => {
    const addButton = event.target instanceof Element
      ? event.target.closest('.add-button[data-add]')
      : null;
    if (!addButton || addButton.disabled || !cartItems) return;

    const card = addButton.closest('.product-card');
    const cartBefore = cartItems.innerHTML;
    window.queueMicrotask(() => {
      if (cartItems.innerHTML === cartBefore) return;
      card?.classList.remove('omni-premium-added');
      cartItems.classList.remove('omni-premium-updated');
      void card?.offsetWidth;
      card?.classList.add('omni-premium-added');
      cartItems.classList.add('omni-premium-updated');
      window.setTimeout(() => {
        card?.classList.remove('omni-premium-added');
        cartItems.classList.remove('omni-premium-updated');
      }, 520);
    });
  }, true);

  if (toast) {
    new MutationObserver(() => {
      const message = toast.textContent.trim().toLocaleLowerCase('es')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '');
      const isError = /(no hay mas unidades|supera las existencias|no se pudo|no fue posible|error|revisa los productos)/.test(message);
      const isSuccess = /(completada correctamente|solicitud enviada|ticket vaciado)/.test(message);
      toast.classList.toggle('omni-premium-toast-error', isError);
      toast.classList.toggle('omni-premium-toast-success', !isError && isSuccess);
    }).observe(toast, { childList: true, characterData: true, subtree: true });
  }

  dialog.addEventListener('click', (event) => {
    if (event.target === dialog) dialog.close();
  });
  dialog.addEventListener('close', () => {
    searchInput.focus({ preventScroll: true });
  });
})();