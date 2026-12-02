'use strict';

const assert = require('node:assert/strict');
const {
  haversineDistance,
  selectCategoryRepresentatives,
  sortBranchesByDistance,
} = require('../assets/js/storefront-utils.js');

const categories = [
  { id: 'drinks', name: 'Bebidas' },
  { id: 'snacks', name: 'Botanas' },
  { id: 'empty', name: 'Vacía' },
];
const products = [
  { id: 'd1', category_id: 'drinks', category: 'Bebidas', stock: 0 },
  { id: 'd2', category_id: 'drinks', category: 'Bebidas', stock: 3 },
  { id: 's1', category_id: 'snacks', category: 'Botanas', stock: 0 },
  { id: 's2', category_id: 'snacks', category: 'Botanas', stock: 0 },
];

const representatives = selectCategoryRepresentatives(
  products,
  categories,
  (product) => product.stock > 0
);
assert.deepEqual(
  representatives.map(({ category, product }) => [category.name, product.id]),
  [['Bebidas', 'd2'], ['Botanas', 's1']]
);
assert.equal(new Set(representatives.map(({ product }) => product.id)).size, representatives.length);
assert.equal(selectCategoryRepresentatives([], categories, () => true).length, 0);

assert.ok(Math.abs(haversineDistance(0, 0, 0, 1) - 111.195) < 0.1);
assert.equal(haversineDistance(91, 0, 0, 0), Number.POSITIVE_INFINITY);
const branches = [
  { id: 1, latitude: 0, longitude: 2 },
  { id: 2, latitude: 0, longitude: 1 },
];
const ordered = sortBranchesByDistance(branches, { latitude: 0, longitude: 0 });
assert.deepEqual(ordered.map((branch) => branch.id), [2, 1]);
assert.equal(Object.hasOwn(branches[0], 'distance'), false);

console.log('PASS category representatives prefer available products and omit empty categories');
console.log('PASS Haversine distance sorts branches without mutating the source list');
