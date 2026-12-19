<?php
declare(strict_types=1);
/**
 * Markdown-Fassung von HTML-Landingpages.
 *
 *   - cms_html_to_markdown()  wandelt das HTML einer Landingpage in Markdown
 *
 * Normale Seiten liefern unter /content/<datei>.md ihr Markdown so, wie es in
 * der Datei steht. Eine Landingpage enthält dort rohes HTML mit Layout-Divs,
 * Inline-CSS und dekorativen SVG-Grafiken. Für KI-Systeme, die die
 * Markdown-Fassung lesen, ist das Ballast. Diese Datei zieht den Inhalt
 * heraus: Überschriften, Absätze, Listen, Tabellen, Links und Bilder.
 * Gestaltung fällt weg.
 *
 * Die Umwandlung läuft bei jedem Abruf neu (wenige Millisekunden), damit die
 * Markdown-Fassung nie hinter dem HTML zurückbleibt.
 *
 * DOMDocument statt eines HTML5-Parsers: Dom\HTMLDocument gibt es erst ab
 * PHP 8.4. libxmls HTML4-Parser kennt section, details oder svg nicht als
 * Tag, baut sie aber trotzdem als Elemente in den Baum ein. Mehr braucht es
 * hier nicht.
 *
 * HTTP-Zugriff auf diesen Ordner ist per lib/.htaccess gesperrt.
 */
if (!defined('CMS_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}

// ─── Elementlisten ────────────────────────────────────────────────────────────

// Fällt samt Inhalt weg: Gestaltung, Skripte, Grafiken und Bedienelemente.
// Ein Formular ohne seine Felder wäre als Text nur verwirrend.
const CMS_HTML_MD_SKIP = [
    'head', 'style', 'script', 'noscript', 'template', 'svg', 'math', 'canvas',
    'iframe', 'object', 'embed', 'audio', 'video', 'form', 'button', 'input',
    'select', 'textarea', 'dialog',
];

// Beginnt einen neuen Absatz. Alles andere (span, small, mark …) gilt als
// Inline-Element und wird mit dem umgebenden Text zusammengeführt.
const CMS_HTML_MD_BLOCK = [
    'address', 'article', 'aside', 'blockquote', 'details', 'div', 'dl', 'dd',
    'dt', 'figcaption', 'figure', 'footer', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
    'header', 'hr', 'li', 'main', 'nav', 'ol', 'p', 'pre', 'section',
    'summary', 'table', 'ul',
];

// Steht für einen Zeilenumbruch, solange noch Leerraum zusammengefasst wird.
// Ein Steuerzeichen, das in echtem Text nicht vorkommt.
const CMS_HTML_MD_BREAK = "\x01";

// ─── Einstieg ─────────────────────────────────────────────────────────────────

/**
 * Wandelt HTML in Markdown. Leeres oder unlesbares HTML ergibt einen leeren
 * String, nie einen Fehler: die Funktion läuft beim Seitenabruf, und eine
 * kaputte Landingpage soll dort kein 500 auslösen.
 */
function cms_html_to_markdown(string $html): string {
    if (trim($html) === '') {
        return '';
    }

    // Nicht-ASCII als numerische Entities: libxml liest HTML ohne Angabe als
    // ISO-8859-1 und würde Umlaute zerlegen. Der übliche Trick mit
    // <?xml encoding="UTF-8"> hängt an der libxml-Version, Entities nicht.
    $encoded = mb_encode_numericentity($html, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8');

    $prev_setting = libxml_use_internal_errors(true);
    $doc = new DOMDocument();
    $loaded = $doc->loadHTML('<!DOCTYPE html><html><body>' . $encoded . '</body></html>', LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($prev_setting);

    $body = $loaded ? $doc->getElementsByTagName('body')->item(0) : null;
    if (!$body instanceof DOMElement) {
        return '';
    }

    $markdown = implode("\n\n", cms_html_md_blocks($body, false));
    $markdown = (string)preg_replace("/\n{3,}/", "\n\n", $markdown);
    return trim($markdown) === '' ? '' : trim($markdown) . "\n";
}

// ─── Blöcke ───────────────────────────────────────────────────────────────────

/**
 * Rendert die Kinder eines Containers als Liste von Markdown-Blöcken.
 * Inline-Inhalt zwischen zwei Blöcken wird zu einem eigenen Absatz.
 *
 * $in_list: innerhalb eines Listenpunkts werden Überschriften fett statt
 * "###", sonst stünde "1. ### Titel" im Ergebnis.
 *
 * @return list<string>
 */
function cms_html_md_blocks(DOMNode $parent, bool $in_list): array {
    $blocks = [];
    $inline = '';

    foreach ($parent->childNodes as $child) {
        if ($child instanceof DOMText) {
            // Ein Zeilenumbruch im Quelltext zwischen zwei Inline-Elementen
            // eines Containers (z. B. vier <span> untereinander) trennt dort
            // sichtbar getrennte Dinge. Als Leerzeichen liefen sie zu einem
            // Satz zusammen.
            if (trim($child->wholeText) === '' && str_contains($child->wholeText, "\n")) {
                $inline .= CMS_HTML_MD_BREAK;
            } else {
                $inline .= $child->wholeText;
            }
            continue;
        }
        if (!$child instanceof DOMElement || cms_html_md_skipped($child)) {
            continue;
        }

        $tag = strtolower($child->tagName);
        if (!in_array($tag, CMS_HTML_MD_BLOCK, true)) {
            $inline .= cms_html_md_inline_element($child);
            continue;
        }

        cms_html_md_flush($inline, $blocks);
        foreach (cms_html_md_block($child, $tag, $in_list) as $block) {
            $blocks[] = $block;
        }
    }
    cms_html_md_flush($inline, $blocks);

    return $blocks;
}

/**
 * Ein einzelnes Block-Element.
 *
 * @return list<string>
 */
function cms_html_md_block(DOMElement $el, string $tag, bool $in_list): array {
    if (preg_match('/^h([1-6])$/', $tag, $m)) {
        $text = cms_html_md_clean_line(cms_html_md_inline($el));
        if ($text === '') {
            return [];
        }
        return [$in_list ? '**' . $text . '**' : str_repeat('#', (int)$m[1]) . ' ' . $text];
    }

    switch ($tag) {
        case 'p':
        case 'dd':
        case 'figcaption':
            return cms_html_md_has_block_child($el) ? cms_html_md_blocks($el, $in_list) : cms_html_md_paragraph($el);

        case 'summary':
        case 'dt':
            // Frage einer FAQ oder Begriff einer Definitionsliste: fett, damit
            // die Antwort darunter erkennbar zu ihr gehört. Eine feste
            // Überschriftenebene könnte die Gliederung der Seite verbiegen.
            if (cms_html_md_has_block_child($el)) {
                return cms_html_md_blocks($el, $in_list);
            }
            $text = cms_html_md_clean_line(cms_html_md_inline($el));
            return $text === '' ? [] : ['**' . $text . '**'];

        case 'hr':
            return ['---'];

        case 'ul':
        case 'ol':
            return cms_html_md_list($el, $tag === 'ol');

        case 'table':
            return cms_html_md_table($el);

        case 'blockquote':
            $inner = implode("\n\n", cms_html_md_blocks($el, $in_list));
            return $inner === '' ? [] : [(string)preg_replace('/^/m', '> ', $inner)];

        case 'pre':
            $code = rtrim($el->textContent);
            return $code === '' ? [] : ["```\n" . $code . "\n```"];

        default:
            // Reine Container (div, section, details, li außerhalb einer
            // Liste …) tragen selbst nichts bei, nur ihr Inhalt zählt.
            return cms_html_md_blocks($el, $in_list);
    }
}

/**
 * Liste mit "-" oder "1.". Weitere Blöcke eines Punkts (zweiter Absatz,
 * Unterliste) werden eingerückt, damit sie zum Punkt gehören.
 *
 * @return list<string>
 */
function cms_html_md_list(DOMElement $list, bool $ordered): array {
    $items = [];
    $loose = false;
    $number = 1;
    foreach ($list->childNodes as $li) {
        if (!$li instanceof DOMElement || strtolower($li->tagName) !== 'li' || cms_html_md_skipped($li)) {
            continue;
        }
        $parts = cms_html_md_blocks($li, true);
        if ($parts === []) {
            continue;
        }
        $loose = $loose || count($parts) > 1;
        $marker = $ordered ? ($number++) . '.' : '-';
        $indent = str_repeat(' ', strlen($marker) + 1);
        $text = implode("\n\n", $parts);
        $items[] = $marker . ' ' . str_replace("\n", "\n" . $indent, $text);
    }
    // Hat ein Punkt mehrere Absätze, brauchen alle Punkte eine Leerzeile
    // dazwischen, sonst hängt der nächste Punkt am vorigen Absatz.
    // Einrückung leerer Zeilen wieder entfernen, sie wäre nur Leerraum.
    return $items === [] ? [] : [(string)preg_replace('/^[ ]+$/m', '', implode($loose ? "\n\n" : "\n", $items))];
}

/**
 * Tabelle im GFM-Format. Die erste Zeile wird zum Kopf, auch wenn sie aus
 * <td> besteht, weil eine Markdown-Tabelle ohne Kopfzeile nicht gültig ist.
 *
 * @return list<string>
 */
function cms_html_md_table(DOMElement $table): array {
    $rows = [];
    foreach ($table->getElementsByTagName('tr') as $tr) {
        $cells = [];
        foreach ($tr->childNodes as $cell) {
            if ($cell instanceof DOMElement && in_array(strtolower($cell->tagName), ['td', 'th'], true)) {
                $text = cms_html_md_clean_line(cms_html_md_inline($cell));
                $cells[] = str_replace('|', '\|', $text);
            }
        }
        if ($cells !== []) {
            $rows[] = $cells;
        }
    }
    if ($rows === []) {
        return [];
    }

    $width = max(array_map('count', $rows));
    $lines = [];
    foreach ($rows as $i => $cells) {
        $cells = array_pad($cells, $width, '');
        $lines[] = '| ' . implode(' | ', $cells) . ' |';
        if ($i === 0) {
            $lines[] = '|' . str_repeat(' --- |', $width);
        }
    }
    return [implode("\n", $lines)];
}

/** @return list<string> */
function cms_html_md_paragraph(DOMElement $el): array {
    $text = cms_html_md_clean_block(cms_html_md_inline($el));
    return $text === '' ? [] : [$text];
}

// ─── Inline ───────────────────────────────────────────────────────────────────

/** Inline-Inhalt eines Elements, Leerraum noch nicht zusammengefasst. */
function cms_html_md_inline(DOMNode $parent): string {
    $out = '';
    foreach ($parent->childNodes as $child) {
        if ($child instanceof DOMText) {
            $out .= $child->wholeText;
        } elseif ($child instanceof DOMElement && !cms_html_md_skipped($child)) {
            $out .= cms_html_md_inline_element($child);
        }
    }
    return $out;
}

function cms_html_md_inline_element(DOMElement $el): string {
    $tag = strtolower($el->tagName);

    if ($tag === 'br') {
        return CMS_HTML_MD_BREAK;
    }
    if ($tag === 'img') {
        $src = trim($el->getAttribute('src'));
        return $src === '' ? '' : '![' . cms_html_md_clean_line($el->getAttribute('alt')) . '](' . $src . ')';
    }

    // Block-Elemente innerhalb von Inline-Inhalt (ein <p> in einem <a>)
    // werden hier flach als Text gelesen.
    $inner = cms_html_md_inline($el);

    switch ($tag) {
        case 'strong':
        case 'b':
            return cms_html_md_wrap($inner, '**');
        case 'em':
        case 'i':
            return cms_html_md_wrap($inner, '*');
        case 's':
        case 'del':
            return cms_html_md_wrap($inner, '~~');
        case 'code':
            return cms_html_md_wrap($inner, '`');
        case 'a':
            $href = trim($el->getAttribute('href'));
            $text = cms_html_md_clean_line($inner);
            // Sprungmarken auf der eigenen Seite und javascript: führen in
            // der Markdown-Fassung nirgendwohin, nur der Text bleibt.
            if ($text === '' || $href === '' || $href[0] === '#' || preg_match('/^\s*javascript:/i', $href)) {
                return $inner;
            }
            return cms_html_md_edge_space($inner, '[' . $text . '](' . $href . ')');
        default:
            return $inner;
    }
}

/** Setzt Markierungen um den Text, Leerraum am Rand bleibt außen. */
function cms_html_md_wrap(string $inner, string $mark): string {
    $text = cms_html_md_clean_line($inner);
    return $text === '' ? $inner : cms_html_md_edge_space($inner, $mark . $text . $mark);
}

/** Übernimmt Leerraum am Anfang und Ende von $original auf $replacement. */
function cms_html_md_edge_space(string $original, string $replacement): string {
    $lead  = preg_match('/^\s/u', $original) ? ' ' : '';
    $trail = preg_match('/\s$/u', $original) ? ' ' : '';
    return $lead . $replacement . $trail;
}

// ─── Hilfen ───────────────────────────────────────────────────────────────────

/** Ausgeblendetes und Gestaltung fallen weg, siehe CMS_HTML_MD_SKIP. */
function cms_html_md_skipped(DOMElement $el): bool {
    return in_array(strtolower($el->tagName), CMS_HTML_MD_SKIP, true)
        || $el->hasAttribute('hidden')
        || strtolower(trim($el->getAttribute('aria-hidden'))) === 'true';
}

function cms_html_md_has_block_child(DOMElement $el): bool {
    foreach ($el->childNodes as $child) {
        if ($child instanceof DOMElement && !cms_html_md_skipped($child)
            && in_array(strtolower($child->tagName), CMS_HTML_MD_BLOCK, true)) {
            return true;
        }
    }
    return false;
}

/** Hängt gesammelten Inline-Text als Absatz an und leert den Puffer. */
function cms_html_md_flush(string &$inline, array &$blocks): void {
    $text = cms_html_md_clean_block($inline);
    if ($text !== '') {
        $blocks[] = $text;
    }
    $inline = '';
}

/** Absatz: Leerraum zusammenfassen, Umbrüche als eigene Zeilen behalten. */
function cms_html_md_clean_block(string $text): string {
    $lines = array_map('cms_html_md_clean_line', explode(CMS_HTML_MD_BREAK, $text));
    return implode("\n", array_values(array_filter($lines, static fn(string $l): bool => $l !== '')));
}

/** Eine Zeile: jeder Leerraum (auch Umbrüche) wird ein Leerzeichen. */
function cms_html_md_clean_line(string $text): string {
    $text = str_replace(CMS_HTML_MD_BREAK, ' ', $text);
    return trim((string)preg_replace('/[\s\x{00A0}]+/u', ' ', $text));
}
