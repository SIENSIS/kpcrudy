<?php
/**
 * Llistat i paperera.
 *
 * @var \Kpcrudy\Renderer                    $this
 * @var string                               $title
 * @var bool                                 $trash
 * @var list<array<string, mixed>>           $columns
 * @var list<array<string, mixed>>           $rows
 * @var array<string, mixed>                 $state
 * @var string                               $listUrl
 * @var string                               $bulkUrl
 * @var array<string, mixed>                 $searchHidden
 * @var list<array<string, mixed>>           $filters
 * @var array<string, mixed>                 $filterHidden
 * @var string                               $filtersReset
 * @var int                                  $filtersActive
 * @var bool                                 $filtersOpen
 * @var string|null                          $filtersUrl    Amb opcions diferides: URL amb el panell sencer
 * @var array<string, mixed>|null            $ajax          Dades d'ajaxList(), o null si no està actiu
 * @var bool                                 $canSearch
 * @var list<int>                            $perPageOptions
 * @var list<array<string, mixed>>           $headerActions
 * @var array<string, array<string, mixed>>  $bulkActions
 * @var array<string, mixed>                 $pagination
 * @var array<string, string>|null           $flash
 */
$ajax ??= null;
?>
<div class="kpcrudy"<?= $this->attrs(['data-kp-ajax' => $ajax === null ? null : json_encode($ajax, JSON_INVALID_UTF8_SUBSTITUTE)]) ?>>
    <?= $this->render('partials/assets') ?>

    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <?php if ($showTitle ?? true): ?><h1 class="h3 mb-0"><?= esc($title) ?></h1><?php endif ?>
        <div class="d-flex flex-wrap gap-2">
            <?php foreach ($headerActions as $action): ?>
                <?= $this->render('partials/button', ['action' => $action]) ?>
            <?php endforeach ?>
        </div>
    </div>

    <?= $this->render('partials/flash', ['flash' => $flash]) ?>

    <form method="get" action="<?= esc($listUrl, 'attr') ?>" class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <?= $this->hidden($searchHidden) ?>
        <?php if ($canSearch): ?>
            <div class="input-group kp-search">
                <input type="search" name="q" class="form-control" value="<?= esc($state['q'], 'attr') ?>"
                       placeholder="<?= esc(lang('Kpcrudy.searchPlaceholder'), 'attr') ?>" aria-label="<?= esc(lang('Kpcrudy.search'), 'attr') ?>">
                <button class="btn btn-outline-secondary" type="submit" title="<?= esc(lang('Kpcrudy.search'), 'attr') ?>"><i class="bi bi-search"></i></button>
            </div>
        <?php endif ?>

        <?php if ($filters !== []): ?>
            <button class="btn btn-outline-secondary" type="button" data-bs-toggle="collapse" data-bs-target="#kp-filters" aria-expanded="<?= $filtersActive > 0 || ($filtersOpen ?? false) ? 'true' : 'false' ?>">
                <i class="bi bi-funnel"></i> <?= esc(lang('Kpcrudy.filters')) ?>
                <span class="badge text-bg-primary" data-kp-filter-count<?= $filtersActive > 0 ? '' : ' hidden' ?>><?= $filtersActive ?></span>
            </button>
        <?php endif ?>

        <div class="ms-auto d-flex align-items-center gap-2">
            <label class="text-body-secondary small text-nowrap" for="kp-per-page"><?= esc(lang('Kpcrudy.perPage')) ?></label>
            <select id="kp-per-page" name="per_page" class="form-select form-select-sm w-auto" data-kp-autosubmit>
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

    <form id="kp-post-form" method="post" class="d-none"><?= csrf_field() ?></form>
</div>
