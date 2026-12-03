<details class="pos-satisfaction receipt-satisfaction store-satisfaction" id="store-satisfaction" hidden open>
  <summary>
    <span><strong>¿Cómo fue tu experiencia?</strong><small>Encuesta breve después de recoger tu pedido</small></span>
    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
  </summary>
  <form id="store-satisfaction-form" class="pos-satisfaction-form" data-sale-id="">
    <fieldset class="satisfaction-question">
      <legend>¿Encontraste todo lo que buscabas?</legend>
      <div class="satisfaction-choices">
        <label><input type="radio" name="satisfaction_found" value="si" required><span>Sí</span></label>
        <label><input type="radio" name="satisfaction_found" value="parcial" required><span>Parcial</span></label>
        <label><input type="radio" name="satisfaction_found" value="no" required><span>No</span></label>
      </div>
    </fieldset>
    <fieldset class="satisfaction-question">
      <legend>¿Qué te parecieron los precios?</legend>
      <div class="satisfaction-choices">
        <label><input type="radio" name="satisfaction_prices" value="excelentes" required><span>Excelentes</span></label>
        <label><input type="radio" name="satisfaction_prices" value="buenos" required><span>Buenos</span></label>
        <label><input type="radio" name="satisfaction_prices" value="altos" required><span>Altos</span></label>
      </div>
    </fieldset>
    <fieldset class="satisfaction-question">
      <legend>¿Cómo calificas la atención y rapidez?</legend>
      <div class="pos-satisfaction-stars" role="radiogroup" aria-label="Calificación de atención y rapidez">
        <?php for ($star = 5; $star >= 1; $star--): ?>
          <input id="store-satisfaction-star-<?= $star ?>" type="radio" name="satisfaction_rating" value="<?= $star ?>" required>
          <label for="store-satisfaction-star-<?= $star ?>" aria-label="<?= $star ?> <?= $star === 1 ? 'estrella' : 'estrellas' ?>">★</label>
        <?php endfor; ?>
      </div>
    </fieldset>
    <fieldset class="satisfaction-question">
      <legend>¿Qué tan rápida fue la recogida?</legend>
      <div class="satisfaction-choices">
        <label><input type="radio" name="satisfaction_wait_time" value="rapido" required><span>Rápida</span></label>
        <label><input type="radio" name="satisfaction_wait_time" value="adecuado" required><span>Adecuada</span></label>
        <label><input type="radio" name="satisfaction_wait_time" value="lento" required><span>Lenta</span></label>
      </div>
    </fieldset>
    <fieldset class="satisfaction-question">
      <legend>¿En qué condición recibiste los productos?</legend>
      <div class="satisfaction-choices">
        <label><input type="radio" name="satisfaction_product_condition" value="excelente" required><span>Excelente</span></label>
        <label><input type="radio" name="satisfaction_product_condition" value="aceptable" required><span>Aceptable</span></label>
        <label><input type="radio" name="satisfaction_product_condition" value="danada" required><span>Con daño</span></label>
      </div>
    </fieldset>
    <fieldset class="satisfaction-question">
      <legend>¿Qué influyó en tu experiencia? (opcional)</legend>
      <div class="satisfaction-choices">
        <label><input type="checkbox" name="satisfaction_tags" value="rapidez"><span>Rapidez</span></label>
        <label><input type="checkbox" name="satisfaction_tags" value="atencion"><span>Atención</span></label>
        <label><input type="checkbox" name="satisfaction_tags" value="disponibilidad"><span>Disponibilidad</span></label>
        <label><input type="checkbox" name="satisfaction_tags" value="precio"><span>Precios</span></label>
        <label><input type="checkbox" name="satisfaction_tags" value="calidad"><span>Calidad</span></label>
      </div>
    </fieldset>
    <fieldset class="satisfaction-question">
      <legend>¿Qué tan probable es que nos recomiendes? (0 a 10)</legend>
      <div class="satisfaction-choices satisfaction-nps">
        <?php for ($score = 0; $score <= 10; $score++): ?>
          <label><input type="radio" name="satisfaction_recommendation" value="<?= $score ?>" required><span><?= $score ?></span></label>
        <?php endfor; ?>
      </div>
    </fieldset>
    <label class="satisfaction-comment" for="store-satisfaction-comment">Comentario (opcional; se enviará a revisión antes de publicarse)
      <textarea id="store-satisfaction-comment" name="satisfaction_comment" rows="2" maxlength="300" placeholder="Cuéntanos qué podemos mejorar"></textarea>
    </label>
    <button class="satisfaction-submit" type="submit">Enviar opinión</button>
  </form>
  <p class="satisfaction-feedback" id="store-satisfaction-feedback" role="status" aria-live="polite"></p>
</details>
