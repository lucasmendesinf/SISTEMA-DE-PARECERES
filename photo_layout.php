<?php
// Layout das fotos das vivencias (Word e PDF), em pontos. As linhas de fotos usam 523 pt,
// avancando sobre as margens do texto, centradas na folha A4 (595 pt).
// Retrato (ou quadrada): ate 170 x 270 pt, cabem 3 por linha.
// Paisagem: ate 258 x 195 pt, cabem 2 por linha. Fotos misturadas dividem a linha
// enquanto couberem, na ordem em que foram colocadas.
const PHOTO_ROW_WIDTH = 523.0;
const PHOTO_PAGE_WIDTH = 595.0;
const PHOTO_GAP = 6.1;
// Para aproveitar o fim da pagina, uma linha de fotos pode ser reduzida ate esta fracao.
const PHOTO_MIN_SCALE = 0.6;
const PHOTO_FIT_MARGIN = 8.0;
const PHOTO_PAGE_BOTTOM = 40.0; // rodape do PDF

function photoDisplaySize(float $width, float $height): array
{
    $landscape = $width > $height * 1.05;
    [$maxWidth, $maxHeight] = $landscape ? [258.0, 195.0] : [170.0, 270.0];
    $scale = min($maxWidth / max(1.0, $width), $maxHeight / max(1.0, $height));
    return [$width * $scale, $height * $scale];
}

/**
 * Remove as faixas cinza (#f6f8f6) que o editor de imagem antigo gravava em volta da foto.
 * So recorta quando as duas faixas opostas existem e tem a mesma largura. Precisa da GD.
 */
function trimEditorPadding(string $dataUrl): string
{
    if (!function_exists('imagecreatefromstring') || !preg_match('#^data:[\w/+.-]+;base64,(.+)$#', $dataUrl, $matches)) return $dataUrl;
    $binary = base64_decode($matches[1], true);
    $image = $binary === false ? false : @imagecreatefromstring($binary);
    if (!$image) return $dataUrl;
    $width = imagesx($image); $height = imagesy($image);
    $isPadding = static function (bool $column, int $position) use ($image, $width, $height): bool {
        $length = $column ? $height : $width;
        for ($i = 0; $i < 48; $i++) {
            $other = (int) ($i * ($length - 1) / 47);
            $color = imagecolorsforindex($image, imagecolorat($image, $column ? $position : $other, $column ? $other : $position));
            if (abs($color['red'] - 246) > 7 || abs($color['green'] - 248) > 7 || abs($color['blue'] - 246) > 7) return false;
        }
        return true;
    };
    $result = $dataUrl;
    foreach ([true, false] as $column) {
        $size = $column ? $width : $height;
        $before = 0; while ($before < $size / 2 && $isPadding($column, $before)) $before++;
        $after = 0; while ($after < $size / 2 && $isPadding($column, $size - 1 - $after)) $after++;
        if ($before < 8 || $after < 8 || abs($before - $after) > 4 || $size - $before - $after < 20) continue;
        $newWidth = $column ? $width - $before - $after - 2 : $width;
        $newHeight = $column ? $height : $height - $before - $after - 2;
        $cropped = imagecreatetruecolor($newWidth, $newHeight);
        imagecopy($cropped, $image, 0, 0, $column ? $before + 1 : 0, $column ? 0 : $before + 1, $newWidth, $newHeight);
        ob_start(); imagejpeg($cropped, null, 90); $jpeg = ob_get_clean();
        imagedestroy($cropped);
        if (is_string($jpeg) && $jpeg !== '') $result = 'data:image/jpeg;base64,' . base64_encode($jpeg);
        break;
    }
    imagedestroy($image);
    return $result;
}

function trimEntryPhotos(array $entries): array
{
    foreach ($entries as &$entry) {
        if (is_array($entry) && !empty($entry['photos']) && is_array($entry['photos'])) {
            $entry['photos'] = array_map(static fn ($photo) => is_string($photo) ? trimEditorPadding($photo) : $photo, $entry['photos']);
        }
    }
    unset($entry);
    return $entries;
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
