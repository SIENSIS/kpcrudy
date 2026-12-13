<?php
/**
 * @var \Kpcrudy\Renderer                     $this
 * @var array{type: string, text: string, details?: list<string>}|null $flash
 */
$colors = [
    'success' => 'w3-pale-green w3-border-green',
    'danger'  => 'w3-pale-red w3-border-red',
    'warning' => 'w3-pale-yellow w3-border-amber',
    'info'    => 'w3-pale-blue w3-border-blue',
];
?>
<?php if (! empty($flash['text']) || ! empty($flash['details'])): ?>
    <div data-kp-alert class="w3-panel w3-leftbar <?= $colors[$flash['type'] ?? 'info'] ?? $colors['info'] ?> w3-display-container">
        <span data-kp-dismiss class="w3-button w3-display-topright" title="<?= esc(lang('Kpcrudy.close'), 'attr') ?>">&times;</span>
        <p><?= esc($flash['text'] ?? '') ?></p>
        <?php if (! empty($flash['details'])): ?>
            <ul>
                <?php foreach ($flash['details'] as $line): ?>
                    <li><?= esc($line) ?></li>
                <?php endforeach ?>
            </ul>
        <?php endif ?>
    </div>
<?php endif ?>
