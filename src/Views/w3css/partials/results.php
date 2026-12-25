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
<div class="w3-card w3-white">
    <div class="w3-responsive">
        <table class="w3-table w3-striped w3-hoverable w3-bordered<?= ($mobileCards ?? false) ? ' kp-cards' : '' ?>">
            <thead>
                <tr class="w3-light-grey">
                    <?php if ($hasBulk): ?>
                        <th class="kp-check"><input type="checkbox" class="w3-check" data-kp-check-all aria-label="<?= esc(lang('Kpcrudy.selectAll'), 'attr') ?>"></th>
                    <?php endif ?>
                    <?php foreach ($columns as $column): ?>
                        <th<?= $this->attrs(['class' => ($column['class'] ?? '') ?: null]) ?>>
                            <?php if ($column['sortable']): ?>
                                <a href="<?= esc($column['url'], 'attr') ?>" class="kp-nodeco">
                                    <?= esc($column['label']) ?>
                                    <?php if ($column['sorted'] === 'asc'): ?><i class="bi bi-sort-up"></i><?php endif ?>
                                    <?php if ($column['sorted'] === 'desc'): ?><i class="bi bi-sort-down"></i><?php endif ?>
                                </a>
                            <?php else: ?>
                                <?= esc($column['label']) ?>
                            <?php endif ?>
                        </th>
                    <?php endforeach ?>
                    <th class="w3-right-align"><?= esc(lang('Kpcrudy.actions')) ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <?php if ($hasBulk): ?>
                            <td><input type="checkbox" class="w3-check" name="ids[]" value="<?= esc($row['id'], 'attr') ?>" aria-label="<?= esc(lang('Kpcrudy.select'), 'attr') ?>"></td>
                        <?php endif ?>
                        <?php foreach ($columns as $column): ?>
                            <td<?= $this->attrs(['class' => ($column['class'] ?? '') ?: null, 'data-label' => $column['label']]) ?>><?= $row['cells'][$column['name']] ?></td>
                        <?php endforeach ?>
                        <td class="w3-right-align kp-actions">
                            <?php if ($row['menu'] ?? false): ?>
                                <?= $this->render('partials/actions_menu', ['actions' => $row['actions']]) ?>
                            <?php else: ?>
                                <?php foreach ($row['actions'] as $action): ?>
                                    <?= $this->render('partials/button', ['action' => $action, 'compact' => true]) ?>
                                <?php endforeach ?>
                            <?php endif ?>
                        </td>
                    </tr>
                <?php endforeach ?>
                <?php if ($rows === []): ?>
                    <tr><td colspan="<?= $colspan ?>" class="w3-center w3-text-grey w3-padding-16"><?= esc(lang('Kpcrudy.noRecords')) ?></td></tr>
                <?php endif ?>
            </tbody>
        </table>
    </div>

    <div class="w3-container w3-padding w3-light-grey">
        <?php if ($hasBulk && $rows !== []): ?>
            <div class="w3-margin-bottom">
                <select name="action" class="w3-select w3-border w3-round kp-wauto" aria-label="<?= esc(lang('Kpcrudy.bulkActions'), 'attr') ?>">
                    <option value=""><?= esc(lang('Kpcrudy.bulkActions')) ?></option>
                    <?php foreach ($bulkActions as $key => $bulk): ?>
                        <option<?= $this->attrs(['value' => $key, 'data-confirm' => $bulk['confirm'], 'data-url' => $bulk['url']]) ?>><?= esc($bulk['label']) ?></option>
                    <?php endforeach ?>
                </select>
                <button type="submit" class="w3-button w3-white w3-border w3-border-blue w3-text-blue w3-round"><?= esc(lang('Kpcrudy.apply')) ?></button>
            </div>
        <?php endif ?>
        <?= $this->render('partials/pagination', ['pagination' => $pagination]) ?>
    </div>
</div>
