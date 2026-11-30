<?php
// Reiter "Schriften" unter "Website & SEO". Eingebunden von
// lib/views/admin/layout.php im Scope von admin.php.
if (!defined('CMS_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}
$font_state    = cms_fonts_load();
$font_families = cms_font_families($font_state['files']);
$font_choices  = cms_font_choices($font_state['files']);
$font_slots    = [
    'heading'   => ['Überschriften', 'Standard (laut Design)',
                    'Gilt auch für die Navigation und, ohne eigene Auswahl, für den Seitennamen.'],
    'body'      => ['Fließtext', 'Standard (laut Design)', ''],
    'site_name' => ['Seitenname im Header', 'Standard (wie bisher)',
                    'Der Seitenname wird in Stärke 900 gezeigt. Fehlt der Schrift dieser Schnitt, rechnet der Browser ihn selbst nach oder nimmt den nächsten vorhandenen.'],
];
// Neben einem Logo ohne Titel gibt es keinen Seitennamen, der die Schrift zeigen könnte.
$font_cfg = load_config();
if (trim((string)($font_cfg['site_logo'] ?? '')) !== ''
    && LogoDisplay::tryFrom((string)($font_cfg['site_logo_display'] ?? '')) !== LogoDisplay::LogoUndTitel) {
    $font_slots['site_name'][2] = 'Zurzeit ohne Wirkung: Im Header steht nur das Logo, kein Seitenname.';
}
// Nach einem Fehler bleiben die Textfelder gefüllt. Die Datei muss neu gewählt
// werden, das lässt der Browser nicht anders zu.
$font_form = static fn(string $key, string $default = ''): string => $error !== '' ? post_str($key, $default) : $default;
?>
    <div class="settings-section">
        <h2>Schriftauswahl</h2>
        <p class="settings-hint">
            Die Auswahl wirkt sofort auf der Website. Eigene Regeln in custom.css oder im CSS einer Landingpage
            haben Vorrang.
        </p>
        <form method="post">
            <?= csrf_field() ?>
            <?php foreach ($font_slots as $slot => [$slot_label, $slot_default, $slot_hint]): ?>
                <div class="form-group">
                    <label for="font_slot_<?= e($slot) ?>"><?= e($slot_label) ?></label>
                    <select id="font_slot_<?= e($slot) ?>" name="font_slot_<?= e($slot) ?>">
                        <option value=""><?= e($slot_default) ?></option>
                        <?php foreach ($font_choices as $family): ?>
                            <option value="<?= e($family) ?>"<?= $font_state['assignments'][$slot] === $family ? ' selected' : '' ?>><?= e($family) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($slot_hint !== ''): ?>
                        <div class="settings-hint"><?= e($slot_hint) ?></div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            <button type="submit" name="save_font_assignments" class="btn btn-primary btn-sm">Auswahl speichern</button>
        </form>
    </div>

    <div class="settings-section mt-section">
        <h2>Schriftdatei hochladen</h2>
        <p class="settings-hint">
            Erlaubt sind .woff2 und .ttf bis <?= CMS_FONT_MAX_SIZE / 1048576 ?> MB. TTF-Dateien sind meist deutlich
            größer, .woff2 lädt deshalb schneller. Jede Datei ist ein Schnitt, Dateien mit demselben Namen bilden eine
            Familie. Die Dateien werden von deinem eigenen Server ausgeliefert. Lade nur Schriften hoch, deren Lizenz
            die Nutzung auf deiner Website erlaubt.
        </p>
        <form method="post" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <div class="form-group">
                <label for="font_file">Schriftdatei</label>
                <input type="file" id="font_file" name="font_file" accept=".woff2,.ttf" required>
            </div>
            <div class="form-group">
                <label for="font_family">Name der Schrift</label>
                <input type="text" id="font_family" name="font_family" list="font_family_list"
                       maxlength="<?= CMS_FONT_NAME_MAX ?>" placeholder="z. B. Roboto Mono"
                       value="<?= e($font_form('font_family')) ?>" required>
                <datalist id="font_family_list">
                    <?php foreach (array_keys($font_families) as $family): ?>
                        <option value="<?= e((string)$family) ?>"></option>
                    <?php endforeach; ?>
                </datalist>
            </div>
            <div class="form-group">
                <label for="font_weight">Stärke</label>
                <input type="text" id="font_weight" name="font_weight" value="<?= e($font_form('font_weight', '400')) ?>" required>
                <div class="settings-hint">400 ist normal, 700 fett. Bei variablen Schriften ein Bereich wie 100-700.</div>
            </div>
            <div class="form-group">
                <label for="font_style">Stil</label>
                <select id="font_style" name="font_style">
                    <?= admin_enum_options(FontStyle::cases(), $font_form('font_style', FontStyle::Normal->value)) ?>
                </select>
            </div>
            <button type="submit" name="upload_font" class="btn btn-primary btn-sm">Hochladen</button>
        </form>
    </div>

    <div class="settings-section mt-section">
        <h2>Installierte Schriften <span class="section-note"><?= count($font_families) ?></span></h2>
        <?php if ($font_families === []): ?>
            <p class="settings-hint">Noch keine eigenen Schriften installiert.</p>
        <?php endif; ?>
        <?php foreach ($font_families as $family => $cuts): ?>
            <div class="file-list file-list-flat">
                <?php foreach ($cuts as $cut): ?>
                    <div class="file-item">
                        <div class="file-item-name"><?= e((string)$family) ?></div>
                        <div class="file-item-actions">
                            <div class="file-item-meta">
                                Stärke <?= e(str_replace(' ', '–', $cut['weight'])) ?> ·
                                <?= e(FontStyle::from($cut['style'])->label()) ?> ·
                                <?= e(strtoupper(pathinfo($cut['file'], PATHINFO_EXTENSION))) ?> ·
                                <?= e(number_format($cut['size'] / 1024, 0, ',', '.')) ?> KB
                            </div>
                            <form method="post" class="inline-form" data-confirm="Schriftdatei &quot;<?= e($family . ' ' . $cut['weight'] . ' ' . $cut['style']) ?>&quot; wirklich löschen?">
                                <?= csrf_field() ?>
                                <input type="hidden" name="font_id" value="<?= e($cut['id']) ?>">
                                <button type="submit" name="delete_font" class="btn btn-danger btn-sm">Löschen</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
    </div>
