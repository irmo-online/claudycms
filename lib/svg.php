<?php
declare(strict_types=1);
/**
 * Prüfung und Bereinigung von SVG-Dateien.
 *
 *   - cms_sanitize_svg()  prüft den Code und gibt eine bereinigte Fassung zurück
 *
 * SVG ist XML und kann Skripte, fremdes HTML und Verweise auf fremde Server
 * enthalten. Deshalb gilt eine Positivliste: Was hier nicht steht, kommt nicht
 * in die Datei. Gespeichert wird immer die neu geschriebene Fassung aus dem
 * geprüften Dokumentbaum, nie der Originaltext. So kann ein Browser nichts
 * anderes lesen, als hier geprüft wurde.
 *
 * Zwei Arten, mit Unerlaubtem umzugehen:
 *   - Gefährliches oder Sichtbares wird mit einer Meldung abgelehnt. Stilles
 *     Entfernen würde die Grafik verändern, ohne dass es jemand merkt.
 *   - Zusatzdaten der Grafikprogramme (fremde Namensräume, metadata,
 *     Kommentare, unbekannte Attribute) fallen ohne Meldung weg.
 *
 * Zweite Schutzebene ist die Content-Security-Policy für .svg in der
 * .htaccess im Hauptordner.
 *
 * HTTP-Zugriff auf diesen Ordner ist per lib/.htaccess gesperrt.
 */
if (!defined('CMS_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}

// ─── Positivlisten ────────────────────────────────────────────────────────────

const CMS_SVG_NS   = 'http://www.w3.org/2000/svg';
const CMS_XLINK_NS = 'http://www.w3.org/1999/xlink';
const CMS_XML_NS   = 'http://www.w3.org/XML/1998/namespace';

// Bewusst nicht dabei: script, foreignObject, a, iframe, feImage und die
// Animationselemente (set, animate …), die Attribute nachträglich umschreiben.
const CMS_SVG_ELEMENTS = [
    'svg', 'g', 'defs', 'symbol', 'use', 'title', 'desc', 'style',
    'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'image',
    'text', 'tspan', 'textPath',
    'linearGradient', 'radialGradient', 'stop', 'pattern', 'clipPath', 'mask', 'marker',
    'filter', 'feBlend', 'feColorMatrix', 'feComponentTransfer', 'feComposite',
    'feConvolveMatrix', 'feDiffuseLighting', 'feDisplacementMap', 'feDistantLight',
    'feDropShadow', 'feFlood', 'feFuncA', 'feFuncB', 'feFuncG', 'feFuncR',
    'feGaussianBlur', 'feMerge', 'feMergeNode', 'feMorphology', 'feOffset',
    'fePointLight', 'feSpecularLighting', 'feSpotLight', 'feTile', 'feTurbulence',
];

const CMS_SVG_ATTRIBUTES = [
    // Allgemein
    'id', 'class', 'style', 'lang', 'role', 'version', 'transform', 'viewBox',
    'preserveAspectRatio', 'width', 'height', 'x', 'y', 'x1', 'y1', 'x2', 'y2',
    'cx', 'cy', 'r', 'rx', 'ry', 'fx', 'fy', 'fr', 'd', 'points', 'pathLength',
    'aria-label', 'aria-labelledby', 'aria-describedby', 'aria-hidden',
    // Darstellung
    'fill', 'fill-opacity', 'fill-rule', 'stroke', 'stroke-dasharray',
    'stroke-dashoffset', 'stroke-linecap', 'stroke-linejoin', 'stroke-miterlimit',
    'stroke-opacity', 'stroke-width', 'opacity', 'color', 'display', 'visibility',
    'overflow', 'clip-path', 'clip-rule', 'mask', 'filter', 'marker-start',
    'marker-mid', 'marker-end', 'paint-order', 'vector-effect', 'shape-rendering',
    'text-rendering', 'image-rendering', 'color-interpolation',
    'color-interpolation-filters', 'transform-origin', 'mix-blend-mode',
    // Text
    'font-family', 'font-size', 'font-style', 'font-weight', 'font-variant',
    'font-stretch', 'text-anchor', 'text-decoration', 'dominant-baseline',
    'alignment-baseline', 'baseline-shift', 'letter-spacing', 'word-spacing',
    'writing-mode', 'dx', 'dy', 'rotate', 'textLength', 'lengthAdjust',
    'startOffset', 'method', 'spacing',
    // Verläufe, Muster, Masken, Marker
    'offset', 'stop-color', 'stop-opacity', 'gradientUnits', 'gradientTransform',
    'spreadMethod', 'patternUnits', 'patternContentUnits', 'patternTransform',
    'clipPathUnits', 'maskUnits', 'maskContentUnits', 'markerUnits',
    'markerWidth', 'markerHeight', 'refX', 'refY', 'orient',
    // Filter
    'filterUnits', 'primitiveUnits', 'in', 'in2', 'result', 'mode', 'type',
    'values', 'tableValues', 'slope', 'intercept', 'amplitude', 'exponent',
    'operator', 'k1', 'k2', 'k3', 'k4', 'order', 'kernelMatrix', 'divisor',
    'bias', 'targetX', 'targetY', 'edgeMode', 'preserveAlpha', 'surfaceScale',
    'diffuseConstant', 'specularConstant', 'specularExponent', 'azimuth',
    'elevation', 'z', 'pointsAtX', 'pointsAtY', 'pointsAtZ', 'limitingConeAngle',
    'scale', 'xChannelSelector', 'yChannelSelector', 'stdDeviation', 'radius',
    'baseFrequency', 'numOctaves', 'seed', 'stitchTiles', 'flood-color',
    'flood-opacity', 'lighting-color',
];

// ─── Prüfung ──────────────────────────────────────────────────────────────────

/**
 * Prüft SVG-Code und gibt ihn bereinigt zurück.
 *
 * Fehlende Angaben, ohne die eine eigenständige Datei nicht oder falsch
 * angezeigt wird, werden ergänzt: der SVG-Namensraum (im Chat und in HTML
 * darf er fehlen), viewBox sowie Breite und Höhe.
 *
 * @return array{ok: true, svg: string}|array{ok: false, code: string, error: string}
 */
function cms_sanitize_svg(string $svg): array {
    if (!class_exists('DOMDocument')) {
        return cms_svg_error('Der Server kann SVG nicht prüfen, die PHP-Erweiterung "dom" fehlt.');
    }

    $svg = trim(preg_replace('/^\xEF\xBB\xBF/', '', $svg) ?? '');

    // Nur UTF-8: In einer anderen Kodierung liefen die Textprüfungen unten ins
    // Leere, während der XML-Parser den Inhalt trotzdem verstünde.
    if (!preg_match('//u', $svg)
        || (preg_match('/^<\?xml[^>]*\bencoding\s*=\s*["\']([^"\']*)/i', $svg, $m) && strcasecmp($m[1], 'utf-8') !== 0)) {
        return cms_svg_error('Die SVG-Datei muss in UTF-8 gespeichert sein.');
    }

    // Illustrator und Inkscape schreiben einen DOCTYPE ohne eigene
    // Definitionen, der kann weg. Alles darüber hinaus (Entities) kann Dateien
    // nachladen oder sich beim Auflösen vervielfachen.
    $svg = preg_replace('/<!DOCTYPE\s[^\[>]*>/i', '', $svg, 1) ?? '';
    if (preg_match('/<!(DOCTYPE|ENTITY)/i', $svg)) {
        return cms_svg_error('Die SVG-Datei enthält eigene Entity-Definitionen, das ist nicht erlaubt.');
    }

    if (!preg_match('/<svg\b[^>]*\sxmlns\s*=/i', $svg)) {
        $svg = preg_replace('/<svg\b/', '<svg xmlns="' . CMS_SVG_NS . '"', $svg, 1) ?? '';
    }
    if (str_contains($svg, 'xlink:') && !str_contains($svg, 'xmlns:xlink')) {
        $svg = preg_replace('/<svg\b/', '<svg xmlns:xlink="' . CMS_XLINK_NS . '"', $svg, 1) ?? '';
    }

    $previous = libxml_use_internal_errors(true);
    libxml_clear_errors();
    $doc    = new DOMDocument();
    $loaded = $svg !== '' && $doc->loadXML($svg, LIBXML_NONET);
    $detail = libxml_get_last_error();
    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    if (!$loaded) {
        return cms_svg_error(
            'Der SVG-Code ist kein gültiges XML'
            . ($detail !== false ? ' (Zeile ' . $detail->line . ': ' . trim($detail->message) . ')' : '')
            . '. Häufige Ursachen: nicht geschlossene Tags, ein einzelnes & statt &amp; '
            . 'oder HTML-Kürzel wie &nbsp;.'
        );
    }

    $root = $doc->documentElement;
    if ($root === null || $root->localName !== 'svg' || $root->namespaceURI !== CMS_SVG_NS) {
        return cms_svg_error('Die Datei ist keine SVG-Grafik, das äußerste Element muss <svg> sein.');
    }

    $error = cms_svg_clean_element($root) ?? cms_svg_check_variables($root) ?? cms_svg_normalize_size($root);
    if ($error !== null) {
        return cms_svg_error($error);
    }

    $clean = $doc->saveXML($root);
    if ($clean === false) {
        return cms_svg_error('Der SVG-Code liess sich nicht verarbeiten.');
    }
    return ['ok' => true, 'svg' => $clean . "\n"];
}

/** Gleiches Fehlerformat wie cms_media_error() in lib/media.php. */
function cms_svg_error(string $message): array {
    return ['ok' => false, 'code' => 'invalid_svg', 'error' => $message];
}

/** Bereinigt ein Element samt Inhalt. Gibt bei einem Verstoß die Meldung zurück, sonst null. */
function cms_svg_clean_element(DOMElement $element): ?string {
    $error = cms_svg_clean_attributes($element);
    if ($error !== null) {
        return $error;
    }

    // Kopie der Liste, weil unterwegs Knoten entfernt werden.
    foreach (iterator_to_array($element->childNodes) as $child) {
        if ($child instanceof DOMText) { // schliesst CDATA ein
            continue;
        }
        if (!$child instanceof DOMElement
            || $child->namespaceURI !== CMS_SVG_NS
            || $child->localName === 'metadata') {
            $element->removeChild($child);
            continue;
        }
        if (!in_array($child->localName, CMS_SVG_ELEMENTS, true)) {
            return 'Das Element <' . $child->localName . '> ist in SVG-Grafiken nicht erlaubt.';
        }
        $error = cms_svg_clean_element($child);
        if ($error !== null) {
            return $error;
        }
    }

    if ($element->localName === 'style' && !cms_svg_css_safe($element->textContent)) {
        return 'Das CSS im <style>-Block lädt etwas nach oder enthält Escape-Zeichen (\\). '
            . 'Erlaubt sind nur Verweise innerhalb der Grafik wie url(#verlauf).';
    }
    return null;
}

function cms_svg_clean_attributes(DOMElement $element): ?string {
    foreach (iterator_to_array($element->attributes) as $attribute) {
        $name  = $attribute->localName;
        $value = $attribute->value;

        if (preg_match('/^on/i', $name)) {
            return 'Das Attribut "' . $name . '" ist nicht erlaubt, SVG-Grafiken dürfen keine Skripte enthalten.';
        }

        if ($name === 'href' && in_array($attribute->namespaceURI, [null, '', CMS_XLINK_NS], true)) {
            if (!cms_svg_href_safe($element->localName, $value)) {
                return 'Der Verweis in <' . $element->localName . '> ist nicht erlaubt. Möglich sind nur '
                    . 'Verweise innerhalb der Grafik (#id) und eingebettete Bilder (PNG, JPG, GIF, WebP).';
            }
            continue;
        }

        $allowed = match ($attribute->namespaceURI) {
            null, ''   => in_array($name, CMS_SVG_ATTRIBUTES, true),
            CMS_XML_NS => in_array($name, ['space', 'lang'], true),
            default    => false,
        };
        if (!$allowed) {
            $element->removeAttributeNode($attribute);
            continue;
        }

        if (!str_starts_with($name, 'aria-') && !cms_svg_css_safe($value)) {
            return 'Das Attribut "' . $name . '" lädt etwas nach oder enthält Escape-Zeichen (\\). '
                . 'Erlaubt sind nur Verweise innerhalb der Grafik wie url(#verlauf).';
        }
    }
    return null;
}

/** Verweise nur innerhalb der Grafik, bei <image> zusätzlich eingebettete Rasterbilder. */
function cms_svg_href_safe(string $element, string $href): bool {
    $href = trim($href);
    if (preg_match('/^#[^\s]+$/', $href)) {
        return true;
    }
    return $element === 'image'
        && str_starts_with($href, 'data:image/')
        && preg_match('~^data:image/(png|jpe?g|gif|webp);base64,~', $href) === 1
        && strspn($href, "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/= \t\r\n", strpos($href, ',') + 1)
            === strlen($href) - strpos($href, ',') - 1;
}

/**
 * Lädt dieses CSS nichts nach? Backslashes sind ganz gesperrt, weil sich mit
 * ihnen jedes Schlüsselwort verschleiern lässt ("\75rl(" ist "url(").
 */
function cms_svg_css_safe(string $css): bool {
    if (str_contains($css, '\\') || preg_match('/@import|image-set\s*\(|\bsrc\s*\(|javascript:/i', $css)) {
        return false;
    }
    $rest = preg_replace('/url\(\s*(["\']?)#[^"\'()\s]+\1\s*\)/i', '', $css);
    return $rest !== null && !preg_match('/url\s*\(/i', $rest);
}

/**
 * Als Bilddatei eingebunden sieht eine Grafik das CSS der Seite nicht. Eine
 * Variable ohne eigene Definition und ohne Ersatzwert bliebe wirkungslos, die
 * Flächen wären schwarz.
 */
function cms_svg_check_variables(DOMElement $root): ?string {
    $css = '';
    foreach ((new DOMXPath($root->ownerDocument))->query('//@* | //*[local-name()="style"]') ?: [] as $node) {
        $css .= $node->nodeName . ':' . $node->textContent . "\n";
    }
    preg_match_all('/var\(\s*(--[\w-]+)\s*\)/', $css, $used);
    foreach (array_unique($used[1]) as $variable) {
        if (!preg_match('/(?<![\w-])' . preg_quote($variable, '/') . '\s*:/', $css)) {
            return 'Die Grafik nutzt die CSS-Variable "' . $variable . '", die sie selbst nicht definiert. '
                . 'Bitte feste Farbwerte eintragen, das CSS der Website wirkt in der Grafik nicht.';
        }
    }
    return null;
}

/**
 * Sorgt für viewBox, width und height. Ohne sie skaliert die Grafik nicht,
 * oder der Browser zeigt sie in seiner Ersatzgröße von 300 × 150 Pixeln.
 */
function cms_svg_normalize_size(DOMElement $root): ?string {
    $pixels = static function (string $value): ?float {
        return preg_match('/^\s*(\d+(?:\.\d+)?|\.\d+)(px)?\s*$/', $value, $m) && (float) $m[1] > 0
            ? (float) $m[1]
            : null;
    };
    $width  = $pixels($root->getAttribute('width'));
    $height = $pixels($root->getAttribute('height'));

    if (!$root->hasAttribute('viewBox')) {
        if ($width === null || $height === null) {
            return 'Der Grafik fehlt die viewBox, zum Beispiel viewBox="0 0 800 450".';
        }
        $root->setAttribute('viewBox', "0 0 {$width} {$height}");
        return null;
    }

    $box = preg_split('/[\s,]+/', trim($root->getAttribute('viewBox'))) ?: [];
    if (count($box) !== 4 || array_filter($box, 'is_numeric') !== $box || $box[2] <= 0 || $box[3] <= 0) {
        return 'Die viewBox ist ungültig. Erwartet werden vier Zahlen, zum Beispiel viewBox="0 0 800 450".';
    }

    // Angaben wie 100% oder 20mm bleiben nur stehen, wenn beide fest sind.
    // Prozentwerte und halbe Angaben haben in einem <img> keinen Bezug.
    $fixed = static fn(string $v): bool => preg_match('/^\s*[\d.]+\s*(px|mm|cm|in|pt|pc|em|rem|ex|ch)?\s*$/', $v) === 1;
    if (!$fixed($root->getAttribute('width')) || !$fixed($root->getAttribute('height'))) {
        $root->setAttribute('width', $box[2]);
        $root->setAttribute('height', $box[3]);
    }
    return null;
}
