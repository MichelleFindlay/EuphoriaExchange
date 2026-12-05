<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

/*
 * Accessibility settings as an ordinary page and form, so they can be changed without
 * JavaScript (the pop-up panel needs it). Saves the same "a11y" cookie the panel does; it only
 * affects this browser, so nothing is stored about the visitor.
 */
if (is_post()) {
    verify_csrf();
    $chosen = [];
    $size = input($_POST, 'size', 10);
    if (in_array($size, ['text-lg', 'text-xl'], true)) {
        $chosen[] = $size;
    }
    foreach (array_keys(A11Y_CHECKBOXES) as $option) {
        if (!empty($_POST['options']) && is_array($_POST['options']) && in_array($option, $_POST['options'], true)) {
            $chosen[] = $option;
        }
    }
    if (!empty($_POST['reset'])) {
        $chosen = [];
    }
    setcookie('a11y', implode(',', $chosen), [
        'expires' => time() + 31536000,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Lax',
    ]);
    flash('success', $chosen ? 'Accessibility settings saved for this browser.' : 'Accessibility settings are back to the defaults.');
    redirect('accessibility');
}

$a11y = a11y_choices();
$size = in_array('text-xl', $a11y, true) ? 'text-xl' : (in_array('text-lg', $a11y, true) ? 'text-lg' : '');
render_header('Accessibility');
?>
<section class="form-page prose">
    <h1>Accessibility</h1>
    <p class="lede">Change how <?= e(site_name()) ?> looks and works for you. Your choices are saved in this browser only.</p>

    <form method="post" class="admin-panel" id="a11y-settings">
        <?= csrf_field() ?>
        <fieldset>
            <legend>Text size</legend>
            <?php foreach (['' => 'Default', 'text-lg' => 'Large', 'text-xl' => 'Extra large'] as $value => $label): ?>
                <label class="radio"><input type="radio" name="size" value="<?= e($value) ?>" <?= $size === $value ? 'checked' : '' ?>> <?= e($label) ?></label>
            <?php endforeach; ?>
        </fieldset>
        <fieldset>
            <legend>Options</legend>
            <?php foreach (A11Y_CHECKBOXES as $option => [$label, $hint]): ?>
                <label class="check"><input type="checkbox" name="options[]" value="<?= e($option) ?>" <?= in_array($option, $a11y, true) ? 'checked' : '' ?>>
                    <span><strong><?= e($label) ?></strong><br><span class="hint"><?= e($hint) ?></span></span></label>
            <?php endforeach; ?>
        </fieldset>
        <div class="form-actions">
            <button type="submit" class="button">Save settings</button>
            <button type="submit" class="button ghost" name="reset" value="1">Reset to default</button>
        </div>
    </form>

    <h2>Also on every page</h2>
    <ul>
        <li><strong>Exit site</strong>: the red button (or pressing Esc twice) leaves straight away for a neutral website.</li>
        <li><strong>Skip to main content</strong>: the first thing you reach with the Tab key.</li>
        <li><strong>Keyboard</strong>: everything works without a mouse, and Esc closes menus and pop-ups.</li>
        <li><strong>Help</strong>: the ? next to a heading explains that section, and the <a href="help">Help page</a> has more, with an <a href="easy-read">Easy Read guide</a>.</li>
        <li>Your device's own settings for dark mode and reduced motion are followed, and you can zoom with your browser.</li>
    </ul>

    <h2>Something not working for you?</h2>
    <p>Please tell us what you were trying to do and what you use (such as a screen reader or voice control)<?= contact_email() !== '' ? ': ' : '.' ?>
        <?php if (contact_email() !== ''): ?><a href="mailto:<?= e(contact_email()) ?>"><?= e(contact_email()) ?></a>.<?php endif; ?></p>
</section>
<?php render_footer();
