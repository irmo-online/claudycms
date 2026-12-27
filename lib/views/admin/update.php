<?php
// Tab "Update" unter "Einstellungen". Eingebunden von
// lib/views/admin/layout.php im Scope von admin.php.
if (!defined('CMS_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}
$update_root    = dirname(__DIR__, 3);
$update_enabled = cms_update_enabled(load_config());
$update_backup  = cms_update_backup_info($update_root);
$update_check   = cms_update_check_enabled(load_config());
$update_latest  = $update_check ? cms_update_check_cached_latest($update_root) : null;
$update_checked = $update_check ? cms_update_check_last_checked($update_root) : 0;
$update_limit   = min(array_filter([CMS_UPDATE_ZIP_MAX_SIZE, admin_ini_bytes('upload_max_filesize'), admin_ini_bytes('post_max_size')]));
?>
    <div class="settings-section">
        <h2>Version</h2>
        <p>Installierte Version: <strong><?= e(cms_update_installed_version($update_root) ?: 'unbekannt') ?></strong></p>
        <?php if ($update_latest !== null): ?>
            <p>Neueste Version: <strong><?= e($update_latest['version']) ?></strong>
                (<a href="<?= e($update_latest['url']) ?>" target="_blank" rel="noopener noreferrer">Änderungen ansehen</a>)</p>
        <?php endif; ?>
        <?php if ($update_check): ?>
            <form method="post">
                <?= csrf_field() ?>
                <?php if ($update_checked > 0): ?>
                    <p class="settings-hint">Zuletzt geprüft: <?= e(date('d.m.Y, H:i', $update_checked)) ?> Uhr</p>
                <?php endif; ?>
                <button type="submit" name="update_check_now" class="btn btn-outline btn-sm mt-small">Jetzt prüfen</button>
            </form>
        <?php endif; ?>
    </div>

    <div class="settings-section mt-section">
        <h2>Update per ZIP</h2>

        <?php if (!$update_enabled): ?>
            <p class="settings-hint">
                Diese Funktion ist aus. Mit ihr ließe sich PHP-Code auf den Server bringen, deshalb schaltet
                sie nur frei, wer per FTP Zugriff hat. Dazu in <code>config/config.php</code> die Zeile
                <code>'update_upload_enabled' =&gt; true,</code> ergänzen. Ohne Freischaltung läuft das Update
                wie bisher per FTP, siehe README.
            </p>
        <?php elseif (!class_exists('ZipArchive')): ?>
            <p class="settings-hint">Auf diesem Server fehlt die PHP-Erweiterung zip. Das Update muss per FTP laufen.</p>
        <?php else: ?>
            <p class="settings-hint">
                Lade die Release-ZIP von claudyCMS hoch (<code>claudycms.zip</code>). Vorher sichert das CMS alle
                Dateien, die es ersetzt. Inhalte, Einstellungen, Bilder, eigene Schriften, Design und Erweiterungen
                bleiben unverändert. Höchstens <?= (int)round($update_limit / 1024 / 1024) ?> MB.
            </p>
            <form method="post" enctype="multipart/form-data" data-confirm="Update jetzt einspielen?">
                <?= csrf_field() ?>
                <div class="form-group">
                    <label for="update_zip">Release-ZIP</label>
                    <input type="file" id="update_zip" name="update_zip" accept=".zip" required>
                </div>
                <div class="form-group">
                    <label>
                        <input type="checkbox" name="allow_same_version" value="1">
                        Gleiche Version erneut einspielen (z. B. zur Reparatur)
                    </label>
                </div>
                <div class="form-group">
                    <label for="update_password">Aktuelles Passwort</label>
                    <input type="password" id="update_password" name="current_password" autocomplete="current-password" required>
                </div>
                <?php if (two_factor_required($me)): ?>
                    <div class="form-group">
                        <label for="update_code">Code aus der App</label>
                        <input type="text" id="update_code" name="confirm_code" maxlength="20" autocomplete="one-time-code" spellcheck="false" required>
                    </div>
                <?php endif; ?>
                <button type="submit" name="update_upload" class="btn btn-primary btn-sm">Update einspielen</button>
            </form>
        <?php endif; ?>
    </div>

    <?php if ($update_enabled && $update_backup !== null): ?>
        <div class="settings-section mt-section">
            <h2>Sicherung vor dem letzten Update</h2>
            <p class="settings-hint">
                Version <?= e($update_backup['version'] ?: 'unbekannt') ?>, angelegt <?= e($update_backup['created_at']) ?>,
                <?= (int)$update_backup['count'] ?> Dateien. Wiederherstellen spielt diese Dateien zurück.
                Dateien, die das Update neu angelegt hat, bleiben liegen.
            </p>
            <form method="post" data-confirm="Sicherung wirklich wiederherstellen?">
                <?= csrf_field() ?>
                <div class="form-group">
                    <label for="restore_password">Aktuelles Passwort</label>
                    <input type="password" id="restore_password" name="current_password" autocomplete="current-password" required>
                </div>
                <?php if (two_factor_required($me)): ?>
                    <div class="form-group">
                        <label for="restore_code">Code aus der App</label>
                        <input type="text" id="restore_code" name="confirm_code" maxlength="20" autocomplete="one-time-code" spellcheck="false" required>
                    </div>
                <?php endif; ?>
                <button type="submit" name="update_restore" class="btn btn-outline btn-sm">Sicherung wiederherstellen</button>
            </form>
        </div>
    <?php endif; ?>
