<?php
/**
 * Taula, accions en bloc i paginació del llistat: el que canvia amb la cerca, els filtres,
 * l'ordre i la pàgina. És dins del formulari d'accions en bloc de list.php i, amb ajaxList(),
 * és la resposta a les peticions AJAX (fragment.php).
 *
 * @var \Kpcrudy\Renderer                    $this
 * @var list<array<string, mixed>>           $columns
 * @var list<array<string, mixed>>           $rows
 * @var array<string, array<string, mixed>>  $bulkActions
 * @var array<string, mixed>                 $pagination
 * @var bool                                 $mobileCards
 */
$hasBulk = $bulkActions !== [];
$colspan = count($columns) + 1 + ($hasBulk ? 1 : 0);
?>
<div class="card">
    <div class="table-responsive">
        <table class="table table-striped table-hover align-middle mb-0<?= ($mobileCards ?? false) ? ' kp-cards' : '' ?>">
            <thead>
                <tr>
                    <?php if ($hasBulk): ?>
                        <th class="kp-check"><input type="checkbox" class="form-check-input" data-kp-check-all aria-label="<?= esc(lang('Kpcrudy.selectAll'), 'attr') ?>"></th>
                    <?php endif ?>
                    <?php foreach ($columns as $column): ?>
                        <th scope="col"<?= $this->attrs(['class' => ($column['class'] ?? '') ?: null]) ?>>
                            <?php if ($column['sortable']): ?>
                                <a href="<?= esc($column['url'], 'attr') ?>">
                                    <?= esc($column['label']) ?>
                                    <?php if ($column['sorted'] === 'asc'): ?><i class="bi bi-sort-up"></i><?php endif ?>
                                    <?php if ($column['sorted'] === 'desc'): ?><i class="bi bi-sort-down"></i><?php endif ?>
                                </a>
                            <?php else: ?>
                                <?= esc($column['label']) ?>
                            <?php endif ?>
                        </th>
                    <?php endforeach ?>
                    <th scope="col" class="text-end"><?= esc(lang('Kpcrudy.actions')) ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <?php if ($hasBulk): ?>
                            <td><input type="checkbox" class="form-check-input" name="ids[]" value="<?= esc($row['id'], 'attr') ?>" aria-label="<?= esc(lang('Kpcrudy.select'), 'attr') ?>"></td>
                        <?php endif ?>
                        <?php foreach ($columns as $column): ?>
                            <td<?= $this->attrs(['class' => ($column['class'] ?? '') ?: null, 'data-label' => $column['label']]) ?>><?= $row['cells'][$column['name']] ?></td>
                        <?php endforeach ?>
                        <td class="text-end kp-actions">
                            <?php if ($row['menu'] ?? false): ?>
                                <?= $this->render('partials/actions_menu', ['actions' => $row['actions']]) ?>
                            <?php else: ?>
                                <div class="btn-group">
                                    <?php foreach ($row['actions'] as $action): ?>
                                        <?= $this->render('partials/button', ['action' => $action, 'compact' => true]) ?>
                                    <?php endforeach ?>
                                </div>
                            <?php endif ?>
                        </td>
                    </tr>
                <?php endforeach ?>
                <?php if ($rows === []): ?>
                    <tr><td colspan="<?= $colspan ?>" class="text-center text-body-secondary py-4"><?= esc(lang('Kpcrudy.noRecords')) ?></td></tr>
                <?php endif ?>
            </tbody>
        </table>
    </div>

    <div class="card-footer d-flex flex-wrap align-items-center gap-3">
        <?php if ($hasBulk && $rows !== []): ?>
            <div class="input-group input-group-sm w-auto">
                <select name="action" class="form-select" aria-label="<?= esc(lang('Kpcrudy.bulkActions'), 'attr') ?>">
                    <option value=""><?= esc(lang('Kpcrudy.bulkActions')) ?></option>
                    <?php foreach ($bulkActions as $key => $bulk): ?>
                        <option<?= $this->attrs(['value' => $key, 'data-confirm' => $bulk['confirm'], 'data-url' => $bulk['url']]) ?>><?= esc($bulk['label']) ?></option>
                    <?php endforeach ?>
                </select>
                <button type="submit" class="btn btn-outline-primary"><?= esc(lang('Kpcrudy.apply')) ?></button>
            </div>
        <?php endif ?>
        <div class="flex-grow-1">
            <?= $this->render('partials/pagination', ['pagination' => $pagination]) ?>
        </div>
    </div>
</div>
