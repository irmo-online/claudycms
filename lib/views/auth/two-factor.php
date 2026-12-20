<?php
/**
 * Codeabfrage nach dem richtigen Passwort. Variablen: $error (?string),
 * $notice (string), $recovery (bool).
 *
 * App-Code und Notfallcode haben eigene Ansichten, weil der App-Code auf dem
 * Handy die Zifferntastatur braucht und ein Notfallcode Buchstaben. Geprüft
 * werden beide an derselben Stelle.
 */
if (!defined('CMS_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}
?>
    <form class="login-form" method="post" action="admin.php<?= $recovery ? '?method=recovery' : '' ?>">
        <h1><?= $recovery ? 'Notfallcode eingeben' : 'Code eingeben' ?></h1>
        <?php if ($notice !== ''): ?>
            <div class="msg success"><?= e($notice) ?></div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="msg error"><?= e($error) ?></div>
        <?php endif; ?>
        <?= csrf_field() ?>
        <?php if ($recovery): ?>
            <p class="login-form-hint">Jeder Notfallcode gilt nur einmal.</p>
            <input type="text" name="two_factor_code" aria-label="Notfallcode" placeholder="XXXX-XXXX-XXXX" maxlength="20" autocomplete="off" autocapitalize="characters" spellcheck="false" autofocus required>
        <?php else: ?>
            <p class="login-form-hint">Öffne deine Authenticator-App und gib den 6-stelligen Code ein.</p>
            <input type="text" name="two_factor_code" aria-label="Code aus der App" placeholder="123456" inputmode="numeric" maxlength="10" autocomplete="one-time-code" autofocus required>
        <?php endif; ?>
        <label class="login-form-check"><input type="checkbox" name="remember_device" value="1"> Dieses Gerät 30 Tage merken</label>
        <button type="submit">Anmelden</button>
        <p class="login-form-footer">
            <?php if ($recovery): ?>
                <a href="admin.php">Code aus der App eingeben</a>
            <?php else: ?>
                <a href="admin.php?method=recovery">Handy nicht zur Hand? Notfallcode verwenden</a>
            <?php endif; ?>
        </p>
        <p class="login-form-footer"><a href="admin.php?action=logout">Abbrechen</a></p>
    </form>
