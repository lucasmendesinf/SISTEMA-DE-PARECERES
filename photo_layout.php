<?php
// Layout das fotos das vivencias (Word e PDF), em pontos. As linhas de fotos usam 523 pt,
// avancando sobre as margens do texto, centradas na folha A4 (595 pt).
// Retrato (ou quadrada): ate 170 x 227 pt, cabem 3 por linha.
// Paisagem: ate 258 x 195 pt, cabem 2 por linha. Fotos misturadas dividem a linha
// enquanto couberem, na ordem em que foram colocadas.
const PHOTO_ROW_WIDTH = 523.0;
const PHOTO_PAGE_WIDTH = 595.0;
const PHOTO_GAP = 6.1;

function photoDisplaySize(float $width, float $height): array
{
    $landscape = $width > $height * 1.05;
    [$maxWidth, $maxHeight] = $landscape ? [258.0, 195.0] : [170.0, 227.0];
    $scale = min($maxWidth / max(1.0, $width), $maxHeight / max(1.0, $height));
    return [$width * $scale, $height * $scale];
}

/**
 * Recebe itens com 'width' e 'height' (qualquer unidade) e devolve linhas; cada item
 * ganha 'displayWidth' e 'displayHeight' em pontos.
 */
function packPhotoRows(array $items): array
{
    $rows = [];
    $row = [];
    $used = 0.0;
    foreach ($items as $item) {
        [$item['displayWidth'], $item['displayHeight']] = photoDisplaySize((float) $item['width'], (float) $item['height']);
        $needed = $item['displayWidth'] + ($row ? PHOTO_GAP : 0);
        if ($row && (count($row) === 3 || $used + $needed > PHOTO_ROW_WIDTH)) {
            $rows[] = $row;
            $row = [];
            $used = 0.0;
            $needed = $item['displayWidth'];
        }
        $row[] = $item;
        $used += $needed;
    }
    if ($row) $rows[] = $row;
    return $rows;
}
