<?php
/**
 * Tema W3.CSS: llistat i paperera. Rep les mateixes variables que
 * bootstrap5/list.php (vegeu-ne la capçalera).
 *
 * @var \Kpcrudy\Renderer $this
 */
$ajax ??= null;
?>
<div class="kpcrudy"<?= $this->attrs(['data-kp-ajax' => $ajax === null ? null : json_encode($ajax, JSON_INVALID_UTF8_SUBSTITUTE)]) ?>>
    <?= $this->render('partials/assets') ?>

    <div class="w3-cell-row w3-margin-bottom">
        <?php if ($showTitle ?? true): ?><h2 class="w3-cell w3-cell-middle kp-m0"><?= esc($title) ?></h2><?php endif ?>
        <div class="w3-cell w3-cell-middle w3-right-align">
            <?php foreach ($headerActions as $action): ?>
                <?= $this->render('partials/button', ['action' => $action]) ?>
            <?php endforeach ?>
        </div>
    </div>

    <?= $this->render('partials/flash', ['flash' => $flash]) ?>

    <form method="get" action="<?= esc($listUrl, 'attr') ?>" class="w3-cell-row w3-margin-bottom">
        <?= $this->hidden($searchHidden) ?>
        <?php if ($canSearch): ?>
            <div class="w3-cell w3-cell-middle">
                <div class="kp-search">
                    <input type="search" name="q" class="w3-input w3-border w3-round kp-grow" value="<?= esc($state['q'], 'attr') ?>"
                           placeholder="<?= esc(lang('Kpcrudy.searchPlaceholder'), 'attr') ?>" aria-label="<?= esc(lang('Kpcrudy.search'), 'attr') ?>">
                    <button class="w3-button w3-white w3-border w3-round" type="submit" title="<?= esc(lang('Kpcrudy.search'), 'attr') ?>"><i class="bi bi-search"></i></button>
                </div>
            </div>
        <?php endif ?>
        <div class="w3-cell w3-cell-middle w3-right-align">
            <label class="w3-small w3-text-grey" for="kp-per-page"><?= esc(lang('Kpcrudy.perPage')) ?></label>
            <select id="kp-per-page" name="per_page" class="w3-select w3-border w3-round kp-wauto" data-kp-autosubmit>
                <?php foreach ($perPageOptions as $option): ?>
                    <option value="<?= (int) $option ?>"<?= (int) $option === $state['per_page'] ? ' selected' : '' ?>><?= (int) $option ?></option>
                <?php endforeach ?>
            </select>
        </div>
    </form>

    <?php if ($filters !== []): ?>
        <div<?= $this->attrs(['data-kp-filters' => true, 'data-kp-deferred' => ($filtersUrl ?? null) !== null]) ?>>
            <?php if (($filtersUrl ?? null) !== null): ?>
                <noscript><a href="<?= esc($filtersUrl, 'attr') ?>"><?= esc(lang('Kpcrudy.loadFilters')) ?></a></noscript>
            <?php endif ?>
            <?= $this->render('partials/filters', compact('filters', 'filterHidden', 'listUrl', 'filtersReset', 'filtersActive') + ['filtersOpen' => $filtersOpen ?? false]) ?>
        </div>
    <?php endif ?>

    <form method="post" action="<?= esc($bulkUrl, 'attr') ?>" data-kp-bulk="<?= esc(lang('Kpcrudy.noSelection'), 'attr') ?>">
        <?= csrf_field() ?>
        <?php if ($trash): ?><input type="hidden" name="trash" value="1"><?php endif ?>

        <div data-kp-results>
            <?= $this->render('partials/results', compact('columns', 'rows', 'bulkActions', 'pagination', 'mobileCards')) ?>
        </div>
    </form>

    <?php if ($ajax !== null): ?><div class="kp-sr-only" role="status" data-kp-status></div><?php endif ?>

    <form id="kp-post-form" method="post" hidden><?= csrf_field() ?></form>
</div>
