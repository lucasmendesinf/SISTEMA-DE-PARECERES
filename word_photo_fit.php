<?php
// O Word nao reduz uma foto para caber no fim da pagina: ele joga a linha inteira para a
// proxima. Aqui a altura do conteudo e estimada e, quando uma linha de fotos nao cabe no
// espaco que sobrou, ela e reduzida (ate PHOTO_MIN_SCALE) para ficar na mesma pagina.
require_once __DIR__ . '/photo_layout.php';

const WORD_NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

/** Largura de um texto em pontos, com as metricas da Arial/Helvetica. */
function estimatedTextWidth(string $text, float $size, string $font): float
{
    static $widths = null;
    if ($widths === null) {
        $values = [278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500,334,260,334,584];
        $widths = [];
        foreach ($values as $index => $value) $widths[chr(32 + $index)] = $value;
    }
    $plain = strtr($text, ['á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','é'=>'e','ê'=>'e','è'=>'e','í'=>'i','ó'=>'o','ô'=>'o','õ'=>'o','ö'=>'o','ú'=>'u','ü'=>'u','ç'=>'c','Á'=>'A','À'=>'A','Â'=>'A','Ã'=>'A','É'=>'E','Ê'=>'E','Í'=>'I','Ó'=>'O','Ô'=>'O','Õ'=>'O','Ú'=>'U','Ç'=>'C']);
    $total = 0;
    foreach (preg_split('//u', $plain, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) $total += $widths[$char] ?? 556;
    $factor = ['Times New Roman' => 0.92, 'Calibri' => 0.91, 'Verdana' => 1.14, 'Georgia' => 1.04, 'Tahoma' => 1.0][$font] ?? 1.0;
    return $total * $size / 1000 * $factor;
}

function wordChild(DOMElement $element, string $name): ?DOMElement
{
    foreach ($element->childNodes as $child) if ($child instanceof DOMElement && $child->localName === $name) return $child;
    return null;
}

function wordNumber(?DOMElement $element, string $attribute, float $default): float
{
    $value = $element ? $element->getAttributeNS(WORD_NS, $attribute) : '';
    return $value === '' ? $default : (float) $value;
}

/** Altura estimada de um paragrafo: [linhas, altura da linha, espaco depois]. */
function estimateParagraph(DOMElement $paragraph, float $width, bool $allCaps, string $font): array
{
    $properties = wordChild($paragraph, 'pPr');
    $spacing = $properties ? wordChild($properties, 'spacing') : null;
    $indent = $properties ? wordChild($properties, 'ind') : null;
    $lineFactor = wordNumber($spacing, 'line', 276) / 240;
    $after = wordNumber($spacing, 'after', 200) / 20;
    $text = ''; $size = 0.0; $bold = false;
    foreach ($paragraph->getElementsByTagNameNS(WORD_NS, 't') as $node) $text .= $node->textContent;
    foreach ($paragraph->getElementsByTagNameNS(WORD_NS, 'sz') as $node) $size = max($size, (float) $node->getAttributeNS(WORD_NS, 'val') / 2);
    if ($paragraph->getElementsByTagNameNS(WORD_NS, 'b')->length) $bold = true;
    $size = $size ?: 12.0;
    $imageHeight = 0.0;
    foreach ($paragraph->getElementsByTagName('*') as $node) if ($node->nodeName === 'wp:extent') $imageHeight = max($imageHeight, (float) $node->getAttribute('cy') / 12700);
    if ($imageHeight > 0) return [1, $imageHeight + 3, $after];
    if ($allCaps) $text = mb_strtoupper($text, 'UTF-8');
    $lines = 1; $used = wordNumber($indent, 'firstLine', 0) / 20;
    $space = estimatedTextWidth(' ', $size, $font);
    foreach (preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
        $wordWidth = estimatedTextWidth($word, $size, $font) * ($bold ? 1.07 : 1.0);
        if ($used > 0 && $used + $wordWidth > $width) { $lines++; $used = 0; }
        $used += $wordWidth + $space;
    }
    $natural = ['Calibri' => 1.22, 'Verdana' => 1.215, 'Tahoma' => 1.207, 'Georgia' => 1.136][$font] ?? 1.15;
    return [$lines, $size * $natural * $lineFactor, $after];
}

function scalePhotoRow(DOMElement $paragraph, float $scale): void
{
    foreach ($paragraph->getElementsByTagName('*') as $node) {
        if (($node->nodeName === 'wp:extent' || $node->nodeName === 'a:ext') && $node->hasAttribute('cx')) {
            $node->setAttribute('cx', (string) (int) round((float) $node->getAttribute('cx') * $scale));
            $node->setAttribute('cy', (string) (int) round((float) $node->getAttribute('cy') * $scale));
        }
    }
}

/** Altura estimada dos paragrafos que vem depois deste (o texto do paragrafo ate o fim). */
function followingHeight(DOMNode $node, float $width, bool $allCaps, string $font): float
{
    $total = 0.0;
    for ($next = $node->nextSibling; $next && $total <= 60; $next = $next->nextSibling) {
        if (!$next instanceof DOMElement || $next->localName !== 'p') continue;
        [$lines, $lineHeight] = estimateParagraph($next, $width, $allCaps, $font);
        $total += $lines * $lineHeight;
    }
    return $total;
}

/**
 * Percorre o corpo do documento estimando a posicao na pagina. $photoRows sao os
 * paragrafos de fotos das vivencias; $textWidth e $pageHeight em pontos (area util).
 */
function fitPhotoRowsToPages(DOMElement $body, array $photoRows, float $textWidth, float $pageHeight, bool $allCaps, string $font): void
{
    $y = 0.0;
    foreach ($body->childNodes as $node) {
        if (!$node instanceof DOMElement) continue;
        if ($node->localName === 'tbl') {
            // Tabelas de identificacao/cabecalho: vale a celula mais alta.
            $tallest = 0.0;
            foreach ($node->getElementsByTagNameNS(WORD_NS, 'tc') as $cell) {
                $height = 0.0;
                foreach ($cell->getElementsByTagNameNS(WORD_NS, 'p') as $paragraph) {
                    [$lines, $lineHeight, $after] = estimateParagraph($paragraph, $textWidth * 0.7, $allCaps, $font);
                    $height += $lines * $lineHeight + $after;
                }
                $tallest = max($tallest, $height);
            }
            $y += $tallest + 6;
            continue;
        }
        if ($node->localName !== 'p') continue;
        $properties = wordChild($node, 'pPr');
        if ($properties && wordChild($properties, 'pageBreakBefore')) $y = 0.0;
        [$lines, $lineHeight, $after] = estimateParagraph($node, $textWidth, $allCaps, $font);
        $isRow = false;
        foreach ($photoRows as $row) if ($row->isSameNode($node)) { $isRow = true; break; }
        if ($isRow) {
            $imageHeight = $lineHeight - 3;
            $free = $pageHeight - $y - 3 - PHOTO_FIT_MARGIN;
            // Se depois desta linha so vier a data, deixa espaco para ela nao ficar sozinha.
            $tail = followingHeight($node, $textWidth, $allCaps, $font);
            if ($tail <= 60 && ($free - $tail) / max(1.0, $imageHeight) >= PHOTO_MIN_SCALE) $free -= $tail;
            $scale = $free / max(1.0, $imageHeight);
            if ($scale >= 1 || ($y + $lineHeight <= $pageHeight && $scale < PHOTO_MIN_SCALE)) {
                $y += $lineHeight + $after;
            } elseif ($scale >= PHOTO_MIN_SCALE) {
                scalePhotoRow($node, $scale);
                $y += $imageHeight * $scale + 3 + $after;
            } else {
                $y = $lineHeight + $after;
            }
            continue;
        }
        if ($y + $lines * $lineHeight > $pageHeight) {
            if ($lines > 1) {
                // O texto continua na pagina seguinte (sem deixar linha sozinha).
                $fits = max(0, (int) floor(($pageHeight - $y) / $lineHeight));
                if ($lines - $fits < 2) $fits = $lines - 2;
                if ($fits < 2) $fits = 0;
                $y = ($lines - $fits) * $lineHeight + $after;
            } else {
                $y = $lineHeight + $after;
            }
            continue;
        }
        $y += $lines * $lineHeight + $after;
    }
}
