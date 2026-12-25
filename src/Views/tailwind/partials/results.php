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
$input   = 'rounded-md border border-slate-300 bg-white px-3 py-1.5 text-sm focus:border-blue-500 focus:outline-none focus:ring-1 focus:ring-blue-500';
?>
<div class="overflow-hidden rounded-lg border border-slate-200 bg-white shadow-sm">
    <div class="overflow-x-auto">
        <table class="min-w-full divide-y divide-slate-200 text-sm<?= ($mobileCards ?? false) ? ' kp-cards' : '' ?>">
            <thead class="bg-slate-50 text-left text-slate-600">
                <tr>
                    <?php if ($hasBulk): ?>
                        <th class="w-px px-3 py-2"><input type="checkbox" class="accent-blue-600" data-kp-check-all aria-label="<?= esc(lang('Kpcrudy.selectAll'), 'attr') ?>"></th>
                    <?php endif ?>
                    <?php foreach ($columns as $column): ?>
                        <th class="whitespace-nowrap px-3 py-2 font-semibold <?= esc($column['class'] ?? '', 'attr') ?>">
                            <?php if ($column['sortable']): ?>
                                <a href="<?= esc($column['url'], 'attr') ?>" class="hover:underline">
                                    <?= esc($column['label']) ?>
                                    <?php if ($column['sorted'] === 'asc'): ?><i class="bi bi-sort-up"></i><?php endif ?>
                                    <?php if ($column['sorted'] === 'desc'): ?><i class="bi bi-sort-down"></i><?php endif ?>
                                </a>
                            <?php else: ?>
                                <?= esc($column['label']) ?>
                            <?php endif ?>
                        </th>
                    <?php endforeach ?>
                    <th class="px-3 py-2 text-right font-semibold"><?= esc(lang('Kpcrudy.actions')) ?></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                <?php foreach ($rows as $row): ?>
                    <tr class="hover:bg-slate-50">
                        <?php if ($hasBulk): ?>
                            <td class="px-3 py-2"><input type="checkbox" class="accent-blue-600" name="ids[]" value="<?= esc($row['id'], 'attr') ?>" aria-label="<?= esc(lang('Kpcrudy.select'), 'attr') ?>"></td>
                        <?php endif ?>
                        <?php foreach ($columns as $column): ?>
                            <td class="px-3 py-2 <?= esc($column['class'] ?? '', 'attr') ?>" data-label="<?= esc($column['label'], 'attr') ?>"><?= $row['cells'][$column['name']] ?></td>
                        <?php endforeach ?>
                        <td class="whitespace-nowrap px-3 py-2 text-right kp-actions">
                            <?php if ($row['menu'] ?? false): ?>
                                <?= $this->render('partials/actions_menu', ['actions' => $row['actions']]) ?>
                            <?php else: ?>
                                <div class="inline-flex gap-1">
                                    <?php foreach ($row['actions'] as $action): ?>
                                        <?= $this->render('partials/button', ['action' => $action, 'compact' => true]) ?>
                                    <?php endforeach ?>
                                </div>
                            <?php endif ?>
                        </td>
                    </tr>
                <?php endforeach ?>
                <?php if ($rows === []): ?>
                    <tr><td colspan="<?= $colspan ?>" class="px-3 py-8 text-center text-slate-500"><?= esc(lang('Kpcrudy.noRecords')) ?></td></tr>
                <?php endif ?>
            </tbody>
        </table>
    </div>

    <div class="flex flex-wrap items-center gap-3 border-t border-slate-200 bg-slate-50 px-3 py-2">
        <?php if ($hasBulk && $rows !== []): ?>
            <div class="flex">
                <select name="action" class="<?= $input ?> rounded-r-none" aria-label="<?= esc(lang('Kpcrudy.bulkActions'), 'attr') ?>">
                    <option value=""><?= esc(lang('Kpcrudy.bulkActions')) ?></option>
                    <?php foreach ($bulkActions as $key => $bulk): ?>
                        <option<?= $this->attrs(['value' => $key, 'data-confirm' => $bulk['confirm'], 'data-url' => $bulk['url']]) ?>><?= esc($bulk['label']) ?></option>
                    <?php endforeach ?>
                </select>
                <button type="submit" class="rounded-r-md border border-l-0 border-blue-600 bg-white px-3 text-sm text-blue-600 hover:bg-blue-50"><?= esc(lang('Kpcrudy.apply')) ?></button>
            </div>
        <?php endif ?>
        <div class="flex-1">
            <?= $this->render('partials/pagination', ['pagination' => $pagination]) ?>
        </div>
    </div>
</div>
