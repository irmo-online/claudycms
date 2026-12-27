<?php
// Tab "Protokoll" unter "Einstellungen". Eingebunden von
// lib/views/admin/layout.php im Scope von admin.php.
if (!defined('CMS_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}
$audit_entries = audit_read();
?>
    <div class="settings-section">
        <h2>Protokoll</h2>
        <p class="settings-hint">
            Änderungen an Zugängen und wichtigen Einstellungen. Einträge bleiben <?= (int)(AUDIT_MAX_AGE / 86400) ?> Tage,
            höchstens <?= AUDIT_MAX_ENTRIES ?>. Kennst du einen Eintrag nicht, ändere dein Passwort.
        </p>
        <?php if ($audit_entries === []): ?>
            <p>Noch keine Einträge.</p>
        <?php else: ?>
            <div class="file-list mt-small">
                <table class="page-table">
                    <thead><tr><th>Zeit</th><th>Ereignis</th><th>Wer</th><th>IP-Adresse</th></tr></thead>
                    <tbody>
                    <?php foreach ($audit_entries as $entry): ?>
                        <tr>
                            <td class="page-table-date"><?= e(date('d.m.Y H:i T', $entry['at'])) ?></td>
                            <td><?= e($entry['event']) ?><?php if ($entry['detail'] !== ''): ?><br><span class="text-muted-small"><?= e($entry['detail']) ?></span><?php endif; ?></td>
                            <td data-label="Wer"><?= e($entry['who']) ?></td>
                            <td data-label="IP-Adresse"><?= e($entry['ip']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
