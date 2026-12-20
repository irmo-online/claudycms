<?php
// Abschnitt "Zwei-Faktor-Anmeldung" auf "Mein Profil". Eingebunden von
// lib/views/admin/profile.php im Scope von admin.php.
//
// Vier Zustände: neue Notfallcodes anzeigen, eingeschaltet, Einrichtung läuft,
// ausgeschaltet.
if (!defined('CMS_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}

$tf_enabled = cms_two_factor_enabled($me);
$tf_codes   = two_factor_take_codes($me);
$tf_secret  = $tf_enabled ? '' : two_factor_setup_secret($me);
// Name der Website, wie ihn die App und der Ausdruck der Notfallcodes zeigen.
$tf_site    = trim((string)$admin_cfg['site_title']) !== '' ? (string)$admin_cfg['site_title'] : cms_site_domain($admin_cfg);
?>

<?php if ($tf_codes !== []): ?>
    <div class="settings-section mt-section print-section" id="zwei-faktor">
        <h2>Deine Notfallcodes</h2>
        <p>Die Zwei-Faktor-Anmeldung ist eingeschaltet. Bewahre diese Codes an einem sicheren Ort auf, aber nicht nur auf deinem Handy.
            Mit einem davon kommst du hinein, wenn das Handy weg ist. Jeder Code gilt einmal.</p>
        <ul class="recovery-codes">
            <?php foreach ($tf_codes as $tf_code): ?>
                <li><?= e($tf_code) ?></li>
            <?php endforeach; ?>
        </ul>
        <p class="settings-hint">Für <?= e($me['email']) ?> auf <?= e($tf_site) ?>, erzeugt am <?= e(date('d.m.Y')) ?>. Frühere Notfallcodes gelten nicht mehr.</p>
        <div class="settings-actions no-print">
            <button type="button" class="btn btn-primary btn-sm" id="print-codes">Drucken</button>
            <a href="admin.php?action=profile" class="btn btn-outline btn-sm">Ich habe die Codes gesichert</a>
            <div class="settings-hint">Die Codes werden nur jetzt angezeigt.</div>
        </div>
    </div>
    <script nonce="<?= e(cms_csp_nonce()) ?>">
    document.getElementById('print-codes').addEventListener('click', function() { window.print(); });
    </script>

<?php elseif ($tf_enabled): ?>
    <?php
        $tf_left    = count((array)($me['two_factor']['recovery'] ?? []));
        $tf_devices = count(cms_two_factor_devices($me));
    ?>
    <div class="settings-section mt-section" id="zwei-faktor">
        <h2>Zwei-Faktor-Anmeldung <span class="badge badge-home">An</span></h2>
        <?php if (two_factor_bypassed()): ?>
            <div class="msg error">Die Codeabfrage ist gerade ausgesetzt: In <code>config/config.php</code> steht <code>two_factor_bypass</code> auf <code>true</code>.</div>
        <?php endif; ?>
        <p>Eingerichtet am <?= e(date('d.m.Y', (int)strtotime((string)$me['two_factor']['enabled_at']))) ?>.
            Beim Anmelden fragt das CMS nach einem Code aus deiner App.</p>
        <?php if ($tf_left <= 3): ?>
            <div class="msg error mt-small">Du hast nur noch <?= $tf_left ?> von <?= CMS_RECOVERY_CODE_COUNT ?> Notfallcodes. Erzeuge am besten neue.</div>
        <?php else: ?>
            <p class="settings-hint">Unbenutzte Notfallcodes: <?= $tf_left ?> von <?= CMS_RECOVERY_CODE_COUNT ?></p>
        <?php endif; ?>

        <form method="post" class="settings-hint-row">
            <?= csrf_field() ?>
            <span><?= $tf_devices === 0 ? 'Kein Gerät gemerkt, der Code wird immer abgefragt.' : 'Gemerkte Geräte: ' . $tf_devices . '. Dort entfällt der Code für 30 Tage.' ?></span>
            <?php if ($tf_devices > 0): ?>
                <button type="submit" name="two_factor_devices" class="btn btn-outline btn-sm">Alle Geräte vergessen</button>
            <?php endif; ?>
        </form>

        <hr class="settings-divider">

        <form method="post">
            <?= csrf_field() ?>
            <div class="form-group">
                <label for="two_factor_password">Aktuelles Passwort</label>
                <input type="password" id="two_factor_password" name="current_password" autocomplete="current-password" required>
                <div class="settings-hint">Neues Handy? Schalte die Zwei-Faktor-Anmeldung aus und richte sie danach neu ein.</div>
            </div>
            <button type="submit" name="two_factor_recovery" class="btn btn-primary btn-sm">Neue Notfallcodes erzeugen</button>
            <button type="submit" name="two_factor_disable" class="btn btn-danger btn-sm"
                    data-confirm="Zwei-Faktor-Anmeldung ausschalten? Zur Anmeldung reicht dann dein Passwort.">Ausschalten</button>
        </form>
    </div>

<?php elseif ($tf_secret !== ''): ?>
    <?php
        $tf_qr = cms_qr_svg(cms_totp_uri($tf_site, (string)$me['email'], $tf_secret), 'QR-Code für deine Authenticator-App');
    ?>
    <div class="settings-section mt-section" id="zwei-faktor">
        <h2>Zwei-Faktor-Anmeldung einrichten</h2>
        <div class="two-factor-setup">
            <?= $tf_qr ?>
            <div>
                <ol class="steps-list">
                    <li>Öffne deine Authenticator-App, zum Beispiel Google Authenticator, Microsoft Authenticator oder 1Password.</li>
                    <li>Scanne den QR-Code. Oder gib diesen Schlüssel von Hand ein:<br>
                        <code class="two-factor-secret"><?= e(implode(' ', str_split($tf_secret, 4))) ?></code></li>
                    <li>Gib den 6-stelligen Code aus der App und dein Passwort ein.</li>
                </ol>
                <form method="post" class="mt-section">
                    <?= csrf_field() ?>
                    <div class="form-group">
                        <label for="two_factor_setup_code">Code aus der App</label>
                        <input type="text" id="two_factor_setup_code" name="two_factor_setup_code" inputmode="numeric" maxlength="10" autocomplete="one-time-code" required>
                    </div>
                    <div class="form-group">
                        <label for="two_factor_password">Aktuelles Passwort</label>
                        <input type="password" id="two_factor_password" name="current_password" autocomplete="current-password" required>
                    </div>
                    <button type="submit" name="two_factor_enable" class="btn btn-primary btn-sm">Einschalten</button>
                    <button type="submit" name="two_factor_cancel" class="btn btn-outline btn-sm" formnovalidate>Abbrechen</button>
                </form>
            </div>
        </div>
    </div>

<?php else: ?>
    <div class="settings-section mt-section" id="zwei-faktor">
        <h2>Zwei-Faktor-Anmeldung <span class="section-note">aus</span></h2>
        <p>Schützt dein Konto auch dann, wenn jemand dein Passwort kennt: Beim Anmelden gibst du zusätzlich einen Code aus einer App auf deinem Handy ein.</p>
        <form method="post" class="mt-small">
            <?= csrf_field() ?>
            <button type="submit" name="two_factor_start" class="btn btn-primary btn-sm">Einrichten</button>
        </form>
    </div>
<?php endif; ?>
