<?php
/**
 * Bestätigung vor einer geschützten Aktion. Variablen: $error (?string),
 * $label (string), $back (string), $needs_code (bool),
 * $fields (array<string, string>, das angehaltene Formular).
 *
 * Ohne action-Attribut geht das Formular an dieselbe Adresse wie das
 * angehaltene. PHP schickt zu jeder Seite mit Session "no-store", die
 * mitgeführten Eingaben landen also in keinem Cache.
 */
if (!defined('CMS_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}
?>
    <form class="login-form" method="post">
        <h1>Bitte bestätigen</h1>
        <?php if ($error): ?>
            <div class="msg error"><?= e($error) ?></div>
        <?php endif; ?>
        <?= csrf_field() ?>
        <?php foreach ($fields as $name => $value): ?>
            <input type="hidden" name="<?= e((string)$name) ?>" value="<?= e($value) ?>">
        <?php endforeach; ?>
        <p class="login-form-hint"><strong><?= e($label) ?></strong> ist besonders geschützt. Danach fragt das CMS <?= (int)ceil(ADMIN_CONFIRM_TIME / 60) ?> Minuten lang nicht noch einmal.</p>
        <input type="password" name="confirm_password" aria-label="Aktuelles Passwort" placeholder="Aktuelles Passwort" autocomplete="current-password" autofocus required>
        <?php if ($needs_code): ?>
            <input type="text" name="confirm_code" aria-label="Code aus der App oder Notfallcode" placeholder="Code aus der App" maxlength="20" autocomplete="one-time-code" spellcheck="false" required>
            <p class="login-form-hint">Handy nicht zur Hand? Hier geht auch ein Notfallcode.</p>
        <?php endif; ?>
        <button type="submit">Bestätigen</button>
        <p class="login-form-footer"><a href="admin.php?action=<?= e($back) ?>">Abbrechen</a></p>
    </form>
