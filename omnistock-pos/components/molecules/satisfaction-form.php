<form class="feature-card satisfaction-form" id="satisfaction-form" novalidate>
  <div class="feature-card-heading"><div><p class="eyebrow">TU OPINIÓN</p><h2>¿Cómo fue tu experiencia?</h2></div><span aria-hidden="true">✦</span></div>
  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($reviewCsrf, ENT_QUOTES, 'UTF-8') ?>">
  <?php if ($reviewBranchLoadError !== ''): ?>
    <div class="feature-alert error" role="alert"><?= htmlspecialchars($reviewBranchLoadError, ENT_QUOTES, 'UTF-8') ?></div>
  <?php elseif ($reviewBranches === []): ?>
    <div class="feature-alert" role="status">No hay sucursales activas disponibles para publicar reseñas.</div>
  <?php endif; ?>
  <label class="feature-field" for="review-branch">Sucursal
    <select id="review-branch" name="branch_id" required aria-describedby="review-feedback"<?= $reviewBranches === [] || $reviewBranchLoadError !== '' ? ' disabled' : '' ?>>
      <option value="">Reseñas generales anteriores</option>
      <?php foreach ($reviewBranches as $branch): ?>
        <option value="<?= (int) $branch['id'] ?>"<?= $selectedReviewBranchId === $branch['id'] ? ' selected' : '' ?>>
          <?= htmlspecialchars($branch['name'], ENT_QUOTES, 'UTF-8') ?>
        </option>
      <?php endforeach; ?>
    </select>
  </label>
  <?php require __DIR__ . '/../atoms/star-rating.php'; ?>
  <label class="feature-field" for="review-comment">Comentario
    <textarea id="review-comment" name="comment" rows="4" minlength="10" maxlength="1000" required aria-describedby="review-feedback review-counter" placeholder="Cuéntanos qué podemos mejorar (mínimo 10 caracteres)."></textarea>
  </label>
  <div class="form-meta"><span id="review-feedback" role="status" aria-live="polite">Escribe al menos 10 caracteres.</span><span id="review-counter">0/1000</span></div>
  <button class="primary-button" id="review-submit" type="submit"<?= $reviewBranches === [] || $reviewBranchLoadError !== '' ? ' disabled' : '' ?>>Enviar reseña</button>
  <p class="feature-disclaimer">Cada cuenta conserva una reseña por sucursal. Las reseñas antiguas sin sucursal se muestran por separado y no se reasignan.</p>
</form>
