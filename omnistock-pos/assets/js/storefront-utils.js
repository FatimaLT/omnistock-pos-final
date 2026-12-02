'use strict';

(function (root, factory) {
  const utilities = factory();
  if (typeof module === 'object' && module.exports) {
    module.exports = utilities;
  }
  root.OmniStockStorefrontUtils = utilities;
}(typeof window !== 'undefined' ? window : globalThis, function () {
  function selectCategoryRepresentatives(products, categories, isAvailable) {
    if (!Array.isArray(products) || !Array.isArray(categories)) return [];
    const available = typeof isAvailable === 'function' ? isAvailable : () => false;
    const usedProductIds = new Set();
    const usedCategoryIds = new Set();
    const representatives = [];

    for (const category of categories) {
      const categoryId = String(category.id ?? category.name ?? '');
      const categoryName = String(category.name ?? '');
      const uniqueCategoryId = categoryId || categoryName;
      if (uniqueCategoryId === '' || usedCategoryIds.has(uniqueCategoryId)) continue;
      const candidates = products.filter((product) => {
        const productCategoryId = String(product.category_id ?? product.category ?? '');
        return productCategoryId === categoryId ||
          (categoryName !== '' && String(product.category ?? '') === categoryName);
      });
      const product = candidates.find(available) || candidates[0];
      if (!product) continue;

      const productId = String(product.id ?? '');
      if (productId === '' || usedProductIds.has(productId)) continue;
      usedCategoryIds.add(uniqueCategoryId);
      usedProductIds.add(productId);
      representatives.push({ category, product });
    }

    return representatives;
  }

  function haversineDistance(latitude1, longitude1, latitude2, longitude2) {
    const coordinates = [latitude1, longitude1, latitude2, longitude2].map(Number);
    if (!coordinates.every(Number.isFinite)) return Number.POSITIVE_INFINITY;
    const [lat1, lon1, lat2, lon2] = coordinates;
    if (Math.abs(lat1) > 90 || Math.abs(lat2) > 90 || Math.abs(lon1) > 180 || Math.abs(lon2) > 180) {
      return Number.POSITIVE_INFINITY;
    }

    const radians = (degrees) => degrees * Math.PI / 180;
    const earthRadiusKm = 6371;
    const deltaLatitude = radians(lat2 - lat1);
    const deltaLongitude = radians(lon2 - lon1);
    const a = Math.sin(deltaLatitude / 2) ** 2 +
      Math.cos(radians(lat1)) * Math.cos(radians(lat2)) *
      Math.sin(deltaLongitude / 2) ** 2;
    return earthRadiusKm * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
  }

  function sortBranchesByDistance(branches, location) {
    if (!Array.isArray(branches)) return [];
    if (!location) return [...branches];
    return branches
      .map((branch, index) => ({
        branch,
        index,
        distance: haversineDistance(
          location.latitude,
          location.longitude,
          branch.latitude,
          branch.longitude
        ),
      }))
      .sort((left, right) => left.distance - right.distance || left.index - right.index)
      .map(({ branch, distance }) => ({ ...branch, distance }));
  }

  return { haversineDistance, selectCategoryRepresentatives, sortBranchesByDistance };
}));
