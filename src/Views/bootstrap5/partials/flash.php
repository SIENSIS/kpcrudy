<?php
/**
 * @var \Kpcrudy\Renderer                     $this
 * @var array{type: string, text: string, details?: list<string>}|null $flash
 */
?>
<?php if (! empty($flash['text']) || ! empty($flash['details'])): ?>
    <div class="alert alert-<?= esc($flash['type'] ?? 'info', 'attr') ?> alert-dismissible fade show" role="alert">
        <?= esc($flash['text'] ?? '') ?>
        <?php if (! empty($flash['details'])): ?>
            <ul class="mb-0 mt-2">
                <?php foreach ($flash['details'] as $line): ?>
                    <li><?= esc($line) ?></li>
                <?php endforeach ?>
            </ul>
        <?php endif ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="<?= esc(lang('Kpcrudy.close'), 'attr') ?>"></button>
    </div>
<?php endif ?>
