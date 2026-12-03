<?php
declare(strict_types=1);
require_once __DIR__ . '/final_text_helper.php';
require_once __DIR__ . '/photo_layout.php';
require_once __DIR__ . '/word_photo_fit.php';
require_once __DIR__ . '/download_photo_refs.php';

function iniBytes(string $value): int {
    $value = trim($value);
    if ($value === '') return 0;
    $unit = strtolower($value[strlen($value) - 1]);
    $number = (float) $value;
    if ($unit === 'g') return (int) ($number * 1024 * 1024 * 1024);
    if ($unit === 'm') return (int) ($number * 1024 * 1024);
    if ($unit === 'k') return (int) ($number * 1024);
    return (int) $number;
}

function rejectIncompletePdfPost(): void {
    $maxPost = iniBytes((string) ini_get('post_max_size'));
    $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $maxPost > 0 && $contentLength > $maxPost) {
        http_response_code(413);
        header('Content-Type: text/plain; charset=utf-8');
        exit('O PDF ficou muito grande para gerar. Reduza a quantidade de imagens ou tente novamente.');
    }
}

function pdfEscape(string $value): string {
    $value = iconv('UTF-8', 'Windows-1252//TRANSLIT', $value) ?: $value;
    return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', '', ''], $value);
}

function sanitizePdfFont(string $font): array {
    return match ($font) {
        'Times New Roman' => ['Times-Roman', 'Times-Bold'],
        'Courier New' => ['Courier', 'Courier-Bold'],
        default => ['Helvetica', 'Helvetica-Bold'],
    };
}

function sanitizeHexColorPdf(string $color, string $fallback = '253C31'): array {
    $hex = strtoupper(ltrim(trim($color), '#'));
    if (!preg_match('/^[0-9A-F]{6}$/', $hex)) $hex = $fallback;
    return [hexdec(substr($hex, 0, 2)) / 255, hexdec(substr($hex, 2, 2)) / 255, hexdec(substr($hex, 4, 2)) / 255];
}

final class PdfLayout {
    public array $pages = [];
    private int $page = -1;
    private float $bodySize;
    private float $bodyLeading;

    public function __construct(float $bodySize = 12) { $this->bodySize = $bodySize; $this->bodyLeading = max(15, $bodySize * 1.5); $this->newPage(); }
    public function newPage(): void { $this->pages[] = ['content' => '', 'y' => 800.0, 'images' => []]; $this->page = count($this->pages) - 1; }
    public function setY(float $y): void { $this->pages[$this->page]['y'] = $y; }
    public function y(): float { return $this->pages[$this->page]['y']; }
    public function ensure(float $height): void { if ($this->y() - $height < 40) $this->newPage(); }
    public function line(string $text, float $x = 36, float $size = 12, string $font = 'F1', float $leading = 18, ?array $color = null): void {
        $this->ensure($leading);
        $y = $this->y();
        $colorCmd = $color ? sprintf('%.3F %.3F %.3F rg ', $color[0], $color[1], $color[2]) : '0 0 0 rg ';
        $this->pages[$this->page]['content'] .= sprintf("BT /%s %.2F Tf %s%.2F %.2F Td (%s) Tj ET\n", $font, $size, $colorCmd, $x, $y, pdfEscape($text));
        $this->setY($y - $leading);
    }
    private function textWidth(string $text, float $size): float {
        $text = iconv('UTF-8', 'Windows-1252//TRANSLIT', $text) ?: $text;
        $width = 0.0;
        foreach (str_split($text) as $char) {
            if ($char === ' ') { $width += 0.28; continue; }
            if (str_contains('.,;:!|ijlI', $char)) { $width += 0.24; continue; }
            if (str_contains('mwMW@', $char)) { $width += 0.78; continue; }
            if (!empty($GLOBALS['pdfAllCaps']) && (ctype_upper($char) || ord($char) >= 0xC0)) { $width += 0.69; continue; }
            if (ctype_upper($char)) { $width += 0.62; continue; }
            $width += 0.50;
        }
        return $width * $size;
    }
    private function wrapTextToWidth(string $text, float $width, float $size): array {
        $text = preg_replace('/\s+/u', ' ', trim($text)) ?: '';
        if ($text === '') return [];
        $words = preg_split('/\s+/u', $text) ?: [];
        $lines = [];
        $line = '';
        foreach ($words as $word) {
            $candidate = $line === '' ? $word : $line . ' ' . $word;
            if ($line !== '' && $this->textWidth($candidate, $size) > $width) {
                $lines[] = $line;
                $line = $word;
                continue;
            }
            $line = $candidate;
        }
        if ($line !== '') $lines[] = $line;
        return $lines;
    }
    public function justifiedLine(string $text, float $x, float $width, float $size, string $font, float $leading): void {
        $this->ensure($leading);
        $y = $this->y();
        $words = preg_split('/\s+/u', trim($text)) ?: [];
        if (count($words) < 2) {
            $this->line($text, $x, $size, $font, $leading);
            return;
        }
        $wordWidths = array_map(fn(string $word): float => $this->textWidth($word, $size), $words);
        $normalSpace = $this->textWidth(' ', $size);
        $spaceCount = count($words) - 1;
        $extraSpace = max(0, ($width - array_sum($wordWidths) - ($normalSpace * $spaceCount)) / $spaceCount);
        $cursor = $x;
        foreach ($words as $index => $word) {
            $this->pages[$this->page]['content'] .= sprintf(
                "BT /%s %.2F Tf 0 0 0 rg %.2F %.2F Td (%s) Tj ET\n",
                $font,
                $size,
                $cursor,
                $y,
                pdfEscape($word)
            );
            $cursor += $wordWidths[$index] + $normalSpace + $extraSpace;
        }
        $this->setY($y - $leading);
    }
    public function centered(string $text, float $size = 12, string $font = 'F2', float $leading = 22, ?array $color = null): void {
        $width = strlen(pdfEscape($text)) * $size * 0.52;
        $this->line($text, max(36, (595 - $width) / 2), $size, $font, $leading, $color);
    }
    /** Texto de bloco "Titulo": centralizado na area do texto. */
    public function titleParagraph(string $text): void {
        foreach ($this->wrapTextToWidth($text, 440.0, $this->bodySize) as $line) {
            $width = estimatedTextWidth($line, $this->bodySize, (string) ($GLOBALS['documentFont'] ?? 'Arial')) * 1.03;
            $this->line($line, 85.0 + max(0.0, (453.0 - $width) / 2), $this->bodySize, 'F2', $this->bodyLeading);
        }
        $this->setY($this->y() - 7);
    }
    public function paragraph(string $text, string $font = 'F1'): void {
        $left = 85.0;
        $right = 57.0;
        $indent = 35.0;
        $bodyWidth = 595.0 - $left - $right;
        foreach (preg_split('/\R{2,}/u', trim($text)) ?: [] as $block) {
            $lines = $this->wrapTextToWidth($block, $bodyWidth - $indent, $this->bodySize);
            if (count($lines) > 1) {
                $rest = $this->wrapTextToWidth(implode(' ', array_slice($lines, 1)), $bodyWidth, $this->bodySize);
                $lines = [$lines[0], ...$rest];
            }
            $lastIndex = count($lines) - 1;
            foreach ($lines as $index => $line) {
                $x = $index === 0 ? $left + $indent : $left;
                $width = $index === 0 ? $bodyWidth - $indent : $bodyWidth;
                if ($index < $lastIndex && $font === 'F1') $this->justifiedLine($line, $x, $width, $this->bodySize, $font, $this->bodyLeading);
                else $this->line($line, $x, $this->bodySize, $font, $this->bodyLeading);
            }
            $this->setY($this->y() - 7);
        }
    }
    /** Tabela do texto final: largura do texto, colunas iguais e bordas simples. */
    public function table(array $rows): void {
        $left = 85.0; $width = 453.0; $size = $this->bodySize; $leading = $size * 1.35;
        $columnWidth = $width / count($rows[0]);
        $top = $this->y() + $size * 0.8;
        foreach ($rows as $cells) {
            $wrapped = [];
            foreach ($cells as $text) {
                $lines = [];
                foreach (explode("\n", $text) as $part) array_push($lines, ...$this->wrapTextToWidth($part, $columnWidth - 12, $size));
                $wrapped[] = $lines;
            }
            $height = max(1, ...array_map('count', $wrapped)) * $leading + 8;
            if ($top - $height < 40) { $this->newPage(); $top = $this->y() + $size * 0.8; }
            foreach ($wrapped as $column => $lines) {
                $x = $left + $column * $columnWidth;
                $this->pages[$this->page]['content'] .= sprintf("q 0.5 w 0.27 0.27 0.27 RG %.2F %.2F %.2F %.2F re S Q\n", $x, $top - $height, $columnWidth, $height);
                foreach ($lines as $index => $line) {
                    $this->pages[$this->page]['content'] .= sprintf("BT /F1 %.2F Tf 0 0 0 rg %.2F %.2F Td (%s) Tj ET\n", $size, $x + 6, $top - 4 - $size - $index * $leading + 1, pdfEscape($line));
                }
            }
            $top -= $height;
            $this->setY($top);
        }
        $this->setY($top - $leading - 6);
    }
    public function image(array $image, float $x, float $maxWidth, float $maxHeight, bool $center = false): void {
        $scale = min($maxWidth / $image['width'], $maxHeight / $image['height']);
        $width = $image['width'] * $scale; $height = $image['height'] * $scale;
        $this->ensure($height + 16);
        if ($center) $x = (595 - $width) / 2;
        $y = $this->y() - $height;
        $this->pages[$this->page]['content'] .= sprintf("q %.2F 0 0 %.2F %.2F %.2F cm /%s Do Q\n", $width, $height, $x, $y, $image['name']);
        $this->pages[$this->page]['images'][$image['name']] = true;
        $this->setY($y - 16);
    }
    public function fixedImage(array $image, float $x, float $topY, float $maxWidth, float $maxHeight): array {
        $scale = min($maxWidth / $image['width'], $maxHeight / $image['height']);
        $width = $image['width'] * $scale; $height = $image['height'] * $scale;
        $y = $topY - $height;
        $this->pages[$this->page]['content'] .= sprintf("q %.2F 0 0 %.2F %.2F %.2F cm /%s Do Q\n", $width, $height, $x, $y, $image['name']);
        $this->pages[$this->page]['images'][$image['name']] = true;
        return ['width' => $width, 'height' => $height, 'bottom' => $y];
    }
    /** Desenha uma linha de fotos ja dimensionadas por packPhotoRows, centrada na folha. */
    public function imageRow(array $row, float $reserve = 0): void {
        if (!$row) return;
        $rowHeight = max(array_column($row, 'displayHeight'));
        // Nao cabe no fim da pagina: reduz um pouco a linha em vez de deixar o espaco em branco.
        $free = $this->y() - PHOTO_PAGE_BOTTOM - 12.5;
        // $reserve: espaco para a data final nao ficar sozinha na pagina seguinte.
        if (($free - $reserve) / $rowHeight >= PHOTO_MIN_SCALE) $free -= $reserve;
        $scale = $free / $rowHeight;
        if ($scale < 1 && $scale >= PHOTO_MIN_SCALE) {
            foreach ($row as &$item) { $item['displayWidth'] *= $scale; $item['displayHeight'] *= $scale; }
            unset($item);
            $rowHeight *= $scale;
        }
        $this->ensure($rowHeight + 12);
        $total = array_sum(array_column($row, 'displayWidth')) + (count($row) - 1) * PHOTO_GAP;
        $x = (PHOTO_PAGE_WIDTH - $total) / 2; $y = $this->y() - $rowHeight;
        foreach ($row as $item) {
            $imageY = $y + ($rowHeight - $item['displayHeight']);
            $this->pages[$this->page]['content'] .= sprintf("q %.2F 0 0 %.2F %.2F %.2F cm /%s Do Q\n", $item['displayWidth'], $item['displayHeight'], $x, $imageY, $item['name']);
            $this->pages[$this->page]['images'][$item['name']] = true;
            $x += $item['displayWidth'] + PHOTO_GAP;
        }
        $this->setY($y - 14);
    }
}

function registerJpegImage(string $dataUrl, array &$images): ?array {
    if (!preg_match('#^data:image/(?:jpeg|jpg|png|webp);base64,(.+)$#', $dataUrl, $matches)) return null;
    $binary = base64_decode($matches[1], true);
    if ($binary === false || strlen($binary) > 6 * 1024 * 1024) return null;
    $size = @getimagesizefromstring($binary);
    if (!$size) return null;
    if (($size['mime'] ?? '') !== 'image/jpeg') {
        if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) return null;
        $source = @imagecreatefromstring($binary);
        if (!$source) return null;
        $width = imagesx($source);
        $height = imagesy($source);
        $canvas = imagecreatetruecolor($width, $height);
        if (!$canvas) {
            imagedestroy($source);
            return null;
        }
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefilledrectangle($canvas, 0, 0, $width, $height, $white);
        imagecopy($canvas, $source, 0, 0, 0, 0, $width, $height);
        ob_start();
        imagejpeg($canvas, null, 82);
        $converted = ob_get_clean();
        imagedestroy($source);
        imagedestroy($canvas);
        if (!is_string($converted) || $converted === '') return null;
        $binary = $converted;
        $size = @getimagesizefromstring($binary);
        if (!$size || ($size['mime'] ?? '') !== 'image/jpeg') return null;
    }
    $name = 'Im' . (count($images) + 1);
    $images[$name] = ['name' => $name, 'binary' => $binary, 'width' => (int) $size[0], 'height' => (int) $size[1]];
    return $images[$name];
}

function addObject(array &$objects, string $value): int { $objects[] = $value; return count($objects); }

rejectIncompletePdfPost();

$name = trim((string) ($_POST['name'] ?? 'Aluno'));
$birthDate = trim((string) ($_POST['birthDate'] ?? ''));
$className = trim((string) ($_POST['className'] ?? 'Turma não informada'));
$period = trim((string) ($_POST['period'] ?? 'Período avaliativo'));
$documentType = ($_POST['documentType'] ?? '') === 'portfolio' ? 'PORTFÓLIO' : 'PARECER PEDAGÓGICO';
$text = trim((string) ($_POST['text'] ?? ''));
$entries = json_decode((string) ($_POST['entries'] ?? '[]'), true) ?: [];
$entries = resolveDownloadPhotoRefs($entries, (int) ($_POST['reportId'] ?? 0));
$entries = trimEntryPhotos($entries);
$headerNetwork = trim((string) ($_POST['headerNetwork'] ?? ''));
$headerSchool = trim((string) ($_POST['headerSchool'] ?? ''));
$headerContact = trim((string) ($_POST['headerContact'] ?? ''));
$finalText = trim((string) ($_POST['finalText'] ?? ''));
$documentFont = (string) ($_POST['documentFont'] ?? 'Arial');
$documentFontSize = min(16, max(10, (float) ($_POST['documentFontSize'] ?? 12)));
$detailColor = sanitizeHexColorPdf((string) ($_POST['detailColor'] ?? '253C31'));
$pdfFonts = sanitizePdfFont($documentFont);
$images = [];
$headerImage = registerJpegImage((string) ($_POST['headerImage'] ?? ''), $images);
$headerLogo = $headerImage ? null : registerJpegImage((string) ($_POST['headerLogo'] ?? ''), $images);
$studentPhoto = registerJpegImage((string) ($_POST['studentPhoto'] ?? ''), $images);

if ($name === 'Aluno' && $text === '' && empty($entries)) {
    http_response_code(422);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Dados insuficientes para gerar o PDF.');
}

$entryBlocks = [];
foreach ($entries as $entry) {
    $entryImages = [];
    foreach (($entry['photos'] ?? []) as $photo) {
        $image = registerJpegImage((string) $photo, $images);
        if ($image) $entryImages[] = $image;
    }
    $entryBlocks[] = ['note' => trim((string) ($entry['photoNote'] ?? '')), 'images' => $entryImages, 'title' => !empty($entry['isTitle'])];
}

// Portfolio: todo o texto em letras maiusculas.
$allCaps = ($_POST['documentType'] ?? '') === 'portfolio';
$GLOBALS['pdfAllCaps'] = $allCaps;
$upper = static fn(string $value): string => $allCaps ? mb_strtoupper($value, 'UTF-8') : $value;
$name = $upper($name); $className = $upper($className); $period = $upper($period); $text = $upper($text);
$headerNetwork = $upper($headerNetwork); $headerSchool = $upper($headerSchool); $headerContact = $upper($headerContact);
foreach ($entryBlocks as $blockIndex => $block) $entryBlocks[$blockIndex]['note'] = $upper($block['note']);

$layout = new PdfLayout($documentFontSize);
if ($headerImage) {
    // Imagem do cabecalho substitui o cabecalho de texto e o logotipo.
    $layout->image($headerImage, 36, 523, 120, true);
    $layout->setY($layout->y() - 6);
} elseif ($headerNetwork !== '' || $headerSchool !== '' || $headerContact !== '' || $headerLogo) {
    foreach (array_filter(array_merge([$headerNetwork, $headerSchool], preg_split('/\R/u', $headerContact) ?: [])) as $line) $layout->line($line, 36, 7, 'F2', 10, $detailColor);
    if ($headerLogo) {
        $savedY = $layout->y(); $layout->setY(796); $layout->image($headerLogo, 425, 120, 65); $layout->setY(min($savedY - 24, 690));
    } else $layout->setY($layout->y() - 24);
}

$birthObject = DateTime::createFromFormat('Y-m-d', $birthDate);
$birth = $birthObject ? $birthObject->format('d/m/Y') : ($birthDate ?: 'Não informado');
// Identificacao (dados do aluno, foto e titulo do documento) segue a mesma regra do cabecalho.
$showIdentification = (string) ($_POST['showIdentification'] ?? '1') !== '0';
$hasContent = (bool) ($headerImage || $headerLogo || $headerNetwork !== '' || $headerSchool !== '' || $headerContact !== '');
if ($showIdentification) {
$studentBlockTop = $layout->y();
$photoBottom = $studentBlockTop - 92;
if ($studentPhoto) {
    $photo = $layout->fixedImage($studentPhoto, 455, $studentBlockTop + 2, 88, 118);
    $photoBottom = $photo['bottom'];
}
$layout->line('NOME: ' . $name, 36, 10, 'F2', 20, $detailColor);
$layout->line('D.N.: ' . $birth, 36, 10, 'F2', 20, $detailColor);
$layout->line('TURMA: ' . $className, 36, 10, 'F2', 20, $detailColor);
$layout->line('ANO: ' . date('Y'), 36, 10, 'F2', 20, $detailColor);
$layout->setY(min($layout->y(), $photoBottom) - 34);
$layout->centered($documentType . ' - ' . mb_strtoupper($period, 'UTF-8'), $documentFontSize, 'F2', 30, $detailColor);
$hasContent = true;
}
if (trim($text) !== '') { $layout->paragraph($text); $hasContent = true; }
foreach ($entryBlocks as $entry) {
    if ($entry['note'] === '' && !$entry['images']) continue;
    // Bloco "Titulo": negrito e inicio de nova pagina (se ja houver conteudo antes).
    if ($entry['title'] && $hasContent) $layout->newPage();
    if ($entry['note'] !== '') {
        foreach (preg_split('/\R+/u', $entry['note']) ?: [] as $noteBlock) {
            $noteBlock = trim($noteBlock);
            if ($noteBlock === '') continue;
            if ($entry['title']) $layout->titleParagraph($noteBlock);
            else $layout->paragraph($noteBlock, 'F1');
        }
    }
    $photoRows = packPhotoRows($entry['images']);
    $isLastEntry = $entry === end($entryBlocks) && !finalTextBlocks($finalText);
    foreach ($photoRows as $index => $row) $layout->imageRow($row, $isLastEntry && $index === count($photoRows) - 1 ? 28 : 0);
    $hasContent = true;
}
foreach (finalTextBlocks($finalText) as $finalBlock) {
    if ($finalBlock['type'] === 'table') {
        $layout->table(array_map(static fn (array $row): array => array_map($upper, $row), $finalBlock['rows']));
    } elseif ($finalBlock['type'] === 'text') {
        $layout->paragraph($upper($finalBlock['text']));
    } elseif (($finalImage = registerJpegImage($finalBlock['src'], $images))) {
        $layout->image($finalImage, 36, 200, 85, true);
    }
}
$layout->setY($layout->y() - 8);
$months = ['janeiro','fevereiro','março','abril','maio','junho','julho','agosto','setembro','outubro','novembro','dezembro'];
$dateText = 'Curitiba, ' . date('d') . ' de ' . $months[(int) date('n') - 1] . ' de ' . date('Y') . '.';
$layout->line($upper($dateText), $allCaps ? 280 : 315, 11, 'F1', 18);

$objects = ['<< /Type /Catalog /Pages 2 0 R >>', ''];
$fontRegular = addObject($objects, '<< /Type /Font /Subtype /Type1 /BaseFont /' . $pdfFonts[0] . ' /Encoding /WinAnsiEncoding >>');
$fontBold = addObject($objects, '<< /Type /Font /Subtype /Type1 /BaseFont /' . $pdfFonts[1] . ' /Encoding /WinAnsiEncoding >>');
$imageRefs = [];
foreach ($images as $image) $imageRefs[$image['name']] = addObject($objects, '<< /Type /XObject /Subtype /Image /Width ' . $image['width'] . ' /Height ' . $image['height'] . ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ' . strlen($image['binary']) . " >>\nstream\n" . $image['binary'] . "\nendstream");
$pageRefs = [];
foreach ($layout->pages as $page) {
    $contentRef = addObject($objects, '<< /Length ' . strlen($page['content']) . " >>\nstream\n" . $page['content'] . "endstream");
    $xObjects = '';
    foreach (array_keys($page['images']) as $name) $xObjects .= '/' . $name . ' ' . $imageRefs[$name] . ' 0 R ';
    $resources = '<< /Font << /F1 ' . $fontRegular . ' 0 R /F2 ' . $fontBold . ' 0 R >>' . ($xObjects ? ' /XObject << ' . $xObjects . '>>' : '') . ' >>';
    $pageRefs[] = addObject($objects, '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources ' . $resources . ' /Contents ' . $contentRef . ' 0 R >>');
}
$objects[1] = '<< /Type /Pages /Kids [' . implode(' ', array_map(static fn(int $ref): string => $ref . ' 0 R', $pageRefs)) . '] /Count ' . count($pageRefs) . ' >>';
$pdf = "%PDF-1.4\n"; $offsets = [0];
foreach ($objects as $index => $object) { $offsets[] = strlen($pdf); $pdf .= ($index + 1) . " 0 obj\n" . $object . "\nendobj\n"; }
$xref = strlen($pdf); $pdf .= 'xref' . "\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
for ($index = 1; $index <= count($objects); $index++) $pdf .= sprintf('%010d 00000 n ', $offsets[$index]) . "\n";
$pdf .= 'trailer' . "\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF";

$filename = 'parecer-' . preg_replace('/[^a-z0-9]+/i', '-', iconv('UTF-8', 'ASCII//TRANSLIT', $name) ?: $name) . '.pdf';
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . strlen($pdf));
echo $pdf;
