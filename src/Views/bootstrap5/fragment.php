<?php
/**
 * Resposta a una petició AJAX del llistat (ajaxList()): les parts demanades i l'estat que el
 * JavaScript de kpcrudy posa als formularis i enllaços de la pàgina. Comuna a tots els temes.
 *
 * @var \Kpcrudy\Renderer          $this
 * @var array<string, mixed>       $ajax
 * @var array<string, mixed>|null  $results Variables de partials/results
 * @var array<string, mixed>|null  $panel   Variables de partials/filters
 * @var bool                       $deferred Si el panell no porta totes les opcions
 */
?>
<div class="kpcrudy"<?= $this->attrs(['data-kp-fragment' => json_encode($ajax, JSON_INVALID_UTF8_SUBSTITUTE)]) ?>>
    <?php if ($results !== null): ?>
        <div data-kp-results><?= $this->render('partials/results', $results) ?></div>
    <?php endif ?>
    <?php if ($panel !== null && $panel['filters'] !== []): ?>
        <div<?= $this->attrs(['data-kp-filters' => true, 'data-kp-deferred' => $deferred]) ?>><?= $this->render('partials/filters', $panel) ?></div>
    <?php endif ?>
</div>
