'use strict';

const catalog = document.querySelector('[data-catalog-url]');
const search = document.querySelector('#client-search');
const status = document.querySelector('#client-catalog-status');
const grid = document.querySelector('#client-products');
const currency = new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' });
let products = [];

function renderClientCatalog() {
  const query = search.value.trim().toLocaleLowerCase('es');
  const matches = products.filter((product) =>
    [product.name, product.category, product.code].some((value) =>
      String(value ?? '').toLocaleLowerCase('es').includes(query)
    )
  );
  grid.replaceChildren();
  for (const product of matches) {
    const card = document.createElement('article');
    card.className = 'product-card';
    const info = document.createElement('div');
    info.className = 'product-info';
    const category = document.createElement('span');
    category.className = 'product-category';
    category.textContent = product.category;
    const name = document.createElement('h3');
    name.textContent = product.name;
    name.title = product.name;
    const price = document.createElement('div');
    price.className = 'product-bottom';
    const amount = document.createElement('strong');
    amount.textContent = currency.format(product.price);
    price.append(amount);
    const stock = document.createElement('p');
    stock.className = 'product-description';
    stock.textContent = product.stock === null ? 'Disponible' : `Existencias: ${product.stock}`;
    info.append(category, name, price, stock);
    card.append(info);
    grid.append(card);
  }
  status.hidden = matches.length > 0;
  status.textContent = products.length === 0 ? 'No hay productos disponibles.' : 'No se encontraron productos.';
}

search.addEventListener('input', renderClientCatalog);
fetch(catalog.dataset.catalogUrl, { headers: { Accept: 'application/json' } })
  .then(async (response) => {
    if (!response.ok) throw new Error('No fue posible consultar el catálogo.');
    const data = await response.json();
    if (!Array.isArray(data.products)) throw new Error('La respuesta del catálogo no es válida.');
    products = data.products;
    renderClientCatalog();
  })
  .catch((error) => {
    console.error('OmniStock catálogo cliente:', error);
    status.classList.add('error');
    status.textContent = 'No fue posible cargar el catálogo. Inténtalo nuevamente.';
    status.hidden = false;
  });
