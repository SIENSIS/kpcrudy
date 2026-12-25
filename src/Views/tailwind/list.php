<?php
/**
 * Tema Tailwind: llistat i paperera. Rep les mateixes variables que
 * bootstrap5/list.php (vegeu-ne la capçalera).
 *
 * @var \Kpcrudy\Renderer $this
 */
$input   = 'rounded-md border border-slate-300 bg-white px-3 py-1.5 text-sm focus:border-blue-500 focus:outline-none focus:ring-1 focus:ring-blue-500';
$ajax ??= null;
?>
<div class="kpcrudy"<?= $this->attrs(['data-kp-ajax' => $ajax === null ? null : json_encode($ajax, JSON_INVALID_UTF8_SUBSTITUTE)]) ?>>
    <?= $this->render('partials/assets') ?>

    <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
        <?php if ($showTitle ?? true): ?><h1 class="text-2xl font-semibold"><?= esc($title) ?></h1><?php endif ?>
        <div class="flex flex-wrap gap-2">
            <?php foreach ($headerActions as $action): ?>
                <?= $this->render('partials/button', ['action' => $action]) ?>
            <?php endforeach ?>
        </div>
    </div>

    <?= $this->render('partials/flash', ['flash' => $flash]) ?>

    <form method="get" action="<?= esc($listUrl, 'attr') ?>" class="mb-4 flex flex-wrap items-center gap-2">
        <?= $this->hidden($searchHidden) ?>
        <?php if ($canSearch): ?>
            <div class="flex w-full max-w-md">
                <input type="search" name="q" class="<?= $input ?> w-full rounded-r-none" value="<?= esc($state['q'], 'attr') ?>"
                       placeholder="<?= esc(lang('Kpcrudy.searchPlaceholder'), 'attr') ?>" aria-label="<?= esc(lang('Kpcrudy.search'), 'attr') ?>">
                <button class="rounded-r-md border border-l-0 border-slate-300 bg-white px-3 text-slate-600 hover:bg-slate-50" type="submit" title="<?= esc(lang('Kpcrudy.search'), 'attr') ?>"><i class="bi bi-search"></i></button>
            </div>
        <?php endif ?>
        <div class="ml-auto flex items-center gap-2">
            <label class="text-sm text-slate-500" for="kp-per-page"><?= esc(lang('Kpcrudy.perPage')) ?></label>
            <select id="kp-per-page" name="per_page" class="<?= $input ?>" data-kp-autosubmit>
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
