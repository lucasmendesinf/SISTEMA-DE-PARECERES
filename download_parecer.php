<?php
declare(strict_types=1);
require_once __DIR__ . '/final_text_helper.php';
require_once __DIR__ . '/photo_layout.php';
require_once __DIR__ . '/word_photo_fit.php';
require_once __DIR__ . '/download_photo_refs.php';

// -----------------------------------------------------------------------------
// Geracao do Word (.docx) do parecer/portfolio.
// Se algo der errado, em vez de uma pagina em branco "HTTP ERROR 500" a pessoa
// ve o motivo (e ele fica registrado no error_log do servidor), para facilitar
// o suporte. Tambem pede mais memoria/tempo, pois documentos com muitas fotos
// precisam montar todas as imagens dentro do arquivo.
// -----------------------------------------------------------------------------
// function_exists: algumas hospedagens desativam ini_set/set_time_limit.
if (function_exists('ini_set')) {
    @ini_set('memory_limit', '256M');
    @ini_set('display_errors', '0');
}
if (function_exists('set_time_limit')) @set_time_limit(120);

function docxFailure(string $message, string $file = '', int $line = 0): void
{
    error_log('download_parecer.php: ' . $message . ($file !== '' ? " em {$file}:{$line}" : ''));
    if (!headers_sent()) {
        http_response_code(500);
        header_remove('Content-Disposition');
        header_remove('Content-Length');
        header('Content-Type: text/plain; charset=utf-8');
    }
    echo "Nao foi possivel gerar o documento Word.\n\nMotivo: {$message}" . ($line ? " (linha {$line})" : '')
        . "\nPHP " . PHP_VERSION . ' - limite de memoria ' . (function_exists('ini_get') ? ini_get('memory_limit') : '?')
        . "\n\nEnvie esta mensagem ao suporte.";
}
set_exception_handler(static function (Throwable $error): void {
    docxFailure($error->getMessage(), $error->getFile(), $error->getLine());
});
register_shutdown_function(static function (): void {
    $error = error_get_last();
    if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        docxFailure((string) $error['message'], (string) $error['file'], (int) $error['line']);
    }
});

// Arquivos temporarios das imagens (apagados depois que o .docx e fechado).
$GLOBALS['docxTempFiles'] = [];

// -----------------------------------------------------------------------------
// Leitura/escrita das partes XML do .docx.
// Algumas versoes da biblioteca zip do servidor devolvem VAZIO ao ler de novo
// (getFromName) uma parte ja alterada com addFromString na mesma sessao. Em
// producao isso quebrava o Word: "DOMDocument::loadXML(): Argument #1 ($source)
// must not be empty" ao registrar os tipos de imagem em [Content_Types].xml.
// Por isso cada parte alterada fica guardada em memoria (docxParts): as leituras
// seguintes usam essa copia e tudo e gravado no zip uma unica vez, antes de
// fechar (docxFlushParts).
// -----------------------------------------------------------------------------
$GLOBALS['docxParts'] = [];

function docxRead(ZipArchive $zip, string $name)
{
    if (array_key_exists($name, $GLOBALS['docxParts'])) return $GLOBALS['docxParts'][$name];
    $content = $zip->getFromName($name);
    return ($content === false || $content === '') ? false : $content;
}

function docxWrite(ZipArchive $zip, string $name, string $content): void
{
    $GLOBALS['docxParts'][$name] = $content;
}

function docxFlushParts(ZipArchive $zip): void
{
    foreach ($GLOBALS['docxParts'] as $name => $content) $zip->addFromString($name, $content);
    $GLOBALS['docxParts'] = [];
}

function xmlText(DOMDocument $document, string $value): DOMElement
{
    $text = $document->createElementNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'w:t');
    $text->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
    $text->appendChild($document->createTextNode($value));
    return $text;
}

function sanitizeDocumentFont(string $font): string
{
    $allowed = ['Arial', 'Times New Roman', 'Calibri', 'Georgia', 'Verdana', 'Courier New'];
    return in_array($font, $allowed, true) ? $font : 'Arial';
}

function sanitizeHexColor(string $color, string $fallback = '253C31'): string
{
    $color = strtoupper(ltrim(trim($color), '#'));
    return preg_match('/^[0-9A-F]{6}$/', $color) ? $color : $fallback;
}

function ensureRunFonts(DOMDocument $document, DOMElement $properties, string $fontName): void
{
    $wordNs = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    $xpath = new DOMXPath($document);
    $xpath->registerNamespace('w', $wordNs);
    $fonts = $xpath->query('./w:rFonts', $properties)->item(0);
    if (!$fonts) {
        $fonts = $document->createElementNS($wordNs, 'w:rFonts');
        $properties->insertBefore($fonts, $properties->firstChild);
    }
    foreach (['ascii', 'hAnsi', 'eastAsia', 'cs'] as $type) {
        $fonts->setAttributeNS($wordNs, 'w:' . $type, $fontName);
    }
    $fonts->setAttributeNS($wordNs, 'w:hint', 'default');
    foreach (['asciiTheme', 'hAnsiTheme', 'eastAsiaTheme', 'csTheme'] as $themeAttribute) {
        $fonts->removeAttributeNS($wordNs, $themeAttribute);
    }
}

function removeNodesByXPath(DOMDocument $document, DOMXPath $xpath, array $queries): void
{
    foreach ($queries as $query) {
        foreach (iterator_to_array($xpath->query($query)) as $node) {
            $node->parentNode?->removeChild($node);
        }
    }
}

function unwrapContentControls(DOMDocument $document, DOMXPath $xpath): void
{
    do {
        $controls = iterator_to_array($xpath->query('//w:sdt'));
        foreach ($controls as $control) {
            $content = $xpath->query('./w:sdtContent', $control)->item(0);
            $parent = $control->parentNode;
            if (!$content || !$parent) {
                $parent?->removeChild($control);
                continue;
            }
            foreach (iterator_to_array($content->childNodes) as $child) {
                $parent->insertBefore($child->cloneNode(true), $control);
            }
            $parent->removeChild($control);
        }
    } while (!empty($controls));
}

function paragraph(DOMDocument $document, string $value, array $options = []): DOMElement
{
    $w = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    $p = $document->createElementNS($w, 'w:p');
    $pPr = $document->createElementNS($w, 'w:pPr');
    $spacing = $document->createElementNS($w, 'w:spacing');
    $spacing->setAttributeNS($w, 'w:after', (string) ($options['after'] ?? 120));
    $spacing->setAttributeNS($w, 'w:line', (string) ($options['line'] ?? 360));
    $spacing->setAttributeNS($w, 'w:lineRule', 'auto');
    $pPr->appendChild($spacing);
    if (($options['align'] ?? '') !== '') {
        $align = $document->createElementNS($w, 'w:jc');
        $align->setAttributeNS($w, 'w:val', $options['align']);
        $pPr->appendChild($align);
    }
    if (!empty($options['indent'])) {
        $indent = $document->createElementNS($w, 'w:ind');
        $indent->setAttributeNS($w, 'w:firstLine', '709');
        $pPr->appendChild($indent);
    }
    $p->appendChild($pPr);
    $run = $document->createElementNS($w, 'w:r');
    $rPr = $document->createElementNS($w, 'w:rPr');
    $fontFamily = $options['font'] ?? ($GLOBALS['documentFont'] ?? 'Arial');
    ensureRunFonts($document, $rPr, $fontFamily);
    $size = $document->createElementNS($w, 'w:sz');
    $size->setAttributeNS($w, 'w:val', (string) ($options['size'] ?? 24));
    $rPr->appendChild($size);
    $complexSize = $document->createElementNS($w, 'w:szCs');
    $complexSize->setAttributeNS($w, 'w:val', (string) ($options['size'] ?? 24));
    $rPr->appendChild($complexSize);
    if (!empty($options['color'])) {
        $color = $document->createElementNS($w, 'w:color');
        $color->setAttributeNS($w, 'w:val', $options['color']);
        $rPr->appendChild($color);
    }
    if (!empty($options['bold'])) {
        $rPr->appendChild($document->createElementNS($w, 'w:b'));
    }
    $run->appendChild($rPr);
    $run->appendChild(xmlText($document, $value));
    $p->appendChild($run);
    return $p;
}

/** Liga "tudo em maiusculas" em todos os trechos de texto do documento. */
function applyAllCaps(DOMDocument $document): void
{
    $w = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    $runs = [];
    foreach ($document->getElementsByTagNameNS($w, 'r') as $run) $runs[] = $run;
    foreach ($runs as $run) {
        $properties = null;
        foreach ($run->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === 'rPr') { $properties = $child; break; }
        }
        if (!$properties) {
            $properties = $document->createElementNS($w, 'w:rPr');
            $run->insertBefore($properties, $run->firstChild);
        }
        // A ordem dos elementos importa para o Word: caps vem depois de fontes/negrito/italico.
        $before = null;
        foreach ($properties->childNodes as $child) {
            if ($child instanceof DOMElement && !in_array($child->localName, ['rStyle', 'rFonts', 'b', 'bCs', 'i', 'iCs'], true)) { $before = $child; break; }
        }
        $properties->insertBefore($document->createElementNS($w, 'w:caps'), $before);
    }
}

/** Faz o paragrafo comecar em uma nova pagina. */
function startOnNewPage(DOMDocument $document, DOMNode $node): void
{
    $w = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    if (!$node instanceof DOMElement || $node->localName !== 'p') return;
    $properties = null;
    foreach ($node->childNodes as $child) {
        if ($child instanceof DOMElement && $child->localName === 'pPr') { $properties = $child; break; }
    }
    if (!$properties) {
        $properties = $document->createElementNS($w, 'w:pPr');
        $node->insertBefore($properties, $node->firstChild);
    }
    $properties->insertBefore($document->createElementNS($w, 'w:pageBreakBefore'), $properties->firstChild);
}

function appendTextParagraphs(DOMElement $body, DOMDocument $document, string $text, array $options = []): void
{
    foreach (preg_split('/\R+/u', trim($text)) ?: [] as $block) {
        $block = trim(preg_replace('/[ \t]+/u', ' ', $block));
        if ($block !== '') {
            $body->appendChild(paragraph($document, $block, $options));
        }
    }
}

function imageParagraph(DOMDocument $document, string $relationshipId, int $imageId, string $name, int $cx, int $cy): DOMNode
{
    $fragment = $document->createDocumentFragment();
    $xml = '<w:p xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"><w:pPr><w:jc w:val="center"/></w:pPr><w:r><w:drawing><wp:inline distT="0" distB="0" distL="0" distR="0"><wp:extent cx="'.$cx.'" cy="'.$cy.'"/><wp:docPr id="'.$imageId.'" name="'.htmlspecialchars($name, ENT_XML1).'"/><a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:pic><pic:nvPicPr><pic:cNvPr id="0" name="'.htmlspecialchars($name, ENT_XML1).'"/><pic:cNvPicPr/></pic:nvPicPr><pic:blipFill><a:blip r:embed="'.$relationshipId.'"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill><pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="'.$cx.'" cy="'.$cy.'"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr></pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r></w:p>';
    $fragment->appendXML($xml);
    return $fragment;
}

function imageRowParagraph(DOMDocument $document, array $images): DOMElement
{
    $w = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    $paragraph = $document->createElementNS($w, 'w:p');
    $properties = $document->createElementNS($w, 'w:pPr');
    $spacing = $document->createElementNS($w, 'w:spacing');
    $spacing->setAttributeNS($w, 'w:after', '160'); $spacing->setAttributeNS($w, 'w:line', '240'); $spacing->setAttributeNS($w, 'w:lineRule', 'auto');
    $properties->appendChild($spacing);
    $indent = $document->createElementNS($w, 'w:ind');
    $indent->setAttributeNS($w, 'w:left', '-998'); $indent->setAttributeNS($w, 'w:right', '-431'); $indent->setAttributeNS($w, 'w:firstLine', '0');
    $properties->appendChild($indent);
    $alignment = $document->createElementNS($w, 'w:jc'); $alignment->setAttributeNS($w, 'w:val', 'center');
    $properties->appendChild($alignment); $paragraph->appendChild($properties);
    $position = 0;
    foreach ($images as $image) {
        if ($position++ > 0) {
            // Espaco entre as fotos da mesma linha.
            $gap = $document->createElementNS($w, 'w:r'); $gapProperties = $document->createElementNS($w, 'w:rPr');
            $gapSize = $document->createElementNS($w, 'w:sz'); $gapSize->setAttributeNS($w, 'w:val', '22'); $gapProperties->appendChild($gapSize); $gap->appendChild($gapProperties);
            $gapText = $document->createElementNS($w, 'w:t', '  '); $gapText->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve'); $gap->appendChild($gapText);
            $paragraph->appendChild($gap);
        }
        $fragment = imageParagraph($document, $image['rid'], $image['id'], 'Foto da vivência', $image['cx'], $image['cy']);
        $sourceParagraph = $fragment->firstChild;
        $run = $sourceParagraph?->getElementsByTagNameNS($w, 'r')->item(0);
        if ($run) $paragraph->appendChild($document->importNode($run, true));
    }
    return $paragraph;
}

function ensureImageContentType(ZipArchive $zip, string $extension, string $contentType): void
{
    $xml = docxRead($zip, '[Content_Types].xml');
    if ($xml === false) return;
    $document = new DOMDocument('1.0', 'UTF-8');
    $document->preserveWhiteSpace = false;
    if (!$document->loadXML($xml)) return;
    $namespace = 'http://schemas.openxmlformats.org/package/2006/content-types';
    $xpath = new DOMXPath($document);
    $xpath->registerNamespace('ct', $namespace);
    if ($xpath->query('/ct:Types/ct:Default[@Extension="' . $extension . '"]')->length > 0) return;
    $default = $document->createElementNS($namespace, 'Default');
    $default->setAttribute('Extension', $extension);
    $default->setAttribute('ContentType', $contentType);
    $document->documentElement?->appendChild($default);
    docxWrite($zip, '[Content_Types].xml', $document->saveXML());
}

function identificationTable(DOMDocument $document, array $lines, ?DOMNode $photo, int $fontSize = 20, ?string $color = null): DOMElement
{
    $w='http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    $el=fn(string $name)=>$document->createElementNS($w,$name);
    $attr=function(DOMElement $node,string $name,string $value) use($w){$node->setAttributeNS($w,'w:'.$name,$value);};
    $table=$el('w:tbl'); $pr=$el('w:tblPr'); $width=$el('w:tblW');$attr($width,'w','9360');$attr($width,'type','dxa');$pr->appendChild($width);
    $borders=$el('w:tblBorders');foreach(['top','left','bottom','right','insideH','insideV'] as $side){$border=$el('w:'.$side);$attr($border,'val','nil');$borders->appendChild($border);}$pr->appendChild($borders);$table->appendChild($pr);
    $grid=$el('w:tblGrid');foreach([7300,2060] as $value){$col=$el('w:gridCol');$attr($col,'w',(string)$value);$grid->appendChild($col);}$table->appendChild($grid);
    $row=$el('w:tr');
    foreach([[7300,$lines],[2060,$photo]] as [$cellWidth,$content]){$cell=$el('w:tc');$cellPr=$el('w:tcPr');$cellW=$el('w:tcW');$attr($cellW,'w',(string)$cellWidth);$attr($cellW,'type','dxa');$cellPr->appendChild($cellW);$cell->appendChild($cellPr);if(is_array($content)){foreach($content as $line){$fragment=paragraph($document,$line,['bold'=>true,'size'=>$fontSize,'color'=>$color,'after'=>20]);$cell->appendChild($fragment);}}elseif($content){$cell->appendChild($content);}else{$cell->appendChild($el('w:p'));}$row->appendChild($cell);}
    $table->appendChild($row);return $table;
}

/** Tabela do texto final: largura do texto, colunas iguais e bordas simples. */
function finalTextTable(DOMDocument $document, array $rows, int $fontSize): DOMElement
{
    $w = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    $element = static function (string $name, array $attributes = []) use ($document, $w): DOMElement {
        $node = $document->createElementNS($w, 'w:' . $name);
        foreach ($attributes as $key => $value) $node->setAttributeNS($w, 'w:' . $key, (string) $value);
        return $node;
    };
    $columns = count($rows[0]);
    $columnWidth = intdiv(9400, $columns);
    $table = $element('tbl');
    $properties = $element('tblPr');
    $properties->appendChild($element('tblW', ['w' => $columnWidth * $columns, 'type' => 'dxa']));
    $borders = $element('tblBorders');
    foreach (['top', 'left', 'bottom', 'right', 'insideH', 'insideV'] as $side) $borders->appendChild($element($side, ['val' => 'single', 'sz' => 4, 'space' => 0, 'color' => '444444']));
    $properties->appendChild($borders);
    $properties->appendChild($element('tblLayout', ['type' => 'fixed']));
    $table->appendChild($properties);
    $grid = $element('tblGrid');
    for ($i = 0; $i < $columns; $i++) $grid->appendChild($element('gridCol', ['w' => $columnWidth]));
    $table->appendChild($grid);
    foreach ($rows as $cells) {
        $row = $element('tr');
        foreach ($cells as $text) {
            $cell = $element('tc');
            $cellProperties = $element('tcPr');
            $cellProperties->appendChild($element('tcW', ['w' => $columnWidth, 'type' => 'dxa']));
            $cell->appendChild($cellProperties);
            foreach (explode("\n", $text) as $line) $cell->appendChild(paragraph($document, $line, ['size' => $fontSize, 'after' => 0, 'line' => 276]));
            $row->appendChild($cell);
        }
        $table->appendChild($row);
    }
    return $table;
}

function addImageToDocx(ZipArchive $zip, string $dataUrl, int $imageId): ?array
{
    static $rels = null;
    if (!preg_match('#^data:([\w/+.-]+);base64,(.+)$#', $dataUrl, $matches)) return null;
    $binary = base64_decode($matches[2], true); if ($binary === false) return null;
    $size = @getimagesizefromstring($binary); if (!$size) return null;
    // O tipo real vem do conteudo (a foto pode chegar como webp, gif ou sem tipo definido).
    $realType = (int) ($size[2] ?? 0);
    if ($realType === IMAGETYPE_PNG) { $matches[1] = 'image/png'; }
    elseif ($realType === IMAGETYPE_JPEG) { $matches[1] = 'image/jpeg'; }
    else {
        // Formato que o Word nao aceita direto: converte para JPEG quando o PHP tiver GD.
        if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) return null;
        $source = @imagecreatefromstring($binary); if (!$source) return null;
        $canvas = imagecreatetruecolor(imagesx($source), imagesy($source));
        imagefilledrectangle($canvas, 0, 0, imagesx($source), imagesy($source), imagecolorallocate($canvas, 255, 255, 255));
        imagecopy($canvas, $source, 0, 0, 0, 0, imagesx($source), imagesy($source));
        ob_start(); imagejpeg($canvas, null, 88); $converted = ob_get_clean();
        imagedestroy($source); imagedestroy($canvas);
        if (!is_string($converted) || $converted === '') return null;
        $binary = $converted; $matches[1] = 'image/jpeg'; $size = @getimagesizefromstring($binary); if (!$size) return null;
    }
    [$width, $height] = $size; $scale = min(2397252 / $width, 3775200 / $height); $cx = (int)($width * $scale); $cy = (int)($height * $scale);
    $ext = str_contains($matches[1], 'png') ? 'png' : 'jpg';
    ensureImageContentType($zip, 'png', 'image/png');
    ensureImageContentType($zip, 'jpg', 'image/jpeg');
    ensureImageContentType($zip, 'jpeg', 'image/jpeg');
    // A imagem vai para um arquivo temporario e o ZipArchive le dele so ao fechar
    // o .docx: assim as fotos nao ficam todas acumuladas na memoria ao mesmo tempo.
    $tempImage = tempnam(sys_get_temp_dir(), 'parecer_img_');
    if ($tempImage !== false && file_put_contents($tempImage, $binary) !== false) {
        $GLOBALS['docxTempFiles'][] = $tempImage;
        $zip->addFile($tempImage, 'word/media/parecer-'.$imageId.'.'.$ext);
    } else {
        $zip->addFromString('word/media/parecer-'.$imageId.'.'.$ext, $binary);
    }
    unset($binary);
    if ($rels === null) {
        $rels = new DOMDocument();
        $relsXml = docxRead($zip, 'word/_rels/document.xml.rels');
        if ($relsXml === false) {
            $rels->loadXML('<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>');
        } else {
            $rels->loadXML($relsXml);
        }
    }
    $rel = $rels->createElementNS('http://schemas.openxmlformats.org/package/2006/relationships', 'Relationship');
    $rid = 'rIdParecer'.$imageId; $rel->setAttribute('Id', $rid); $rel->setAttribute('Type', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/image'); $rel->setAttribute('Target', 'media/parecer-'.$imageId.'.'.$ext);
    $rels->documentElement->appendChild($rel); docxWrite($zip, 'word/_rels/document.xml.rels', $rels->saveXML());
    return ['rid' => $rid, 'cx' => $cx, 'cy' => $cy];
}

/** Fixa a fonte escolhida em estilos, tema e tabela de fontes do pacote DOCX. */
function forceFontInDocxPackage(ZipArchive $zip, string $fontName): void
{
    $wordNs = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    foreach (['word/styles.xml', 'word/stylesWithEffects.xml'] as $stylesPartName) {
        $stylesXml = docxRead($zip, $stylesPartName);
        if ($stylesXml === false) continue;
        $styles = new DOMDocument('1.0', 'UTF-8');
        $styles->preserveWhiteSpace = false;
        if ($styles->loadXML($stylesXml)) {
            $xpath = new DOMXPath($styles);
            $xpath->registerNamespace('w', $wordNs);
            $docDefaults = $xpath->query('/w:styles/w:docDefaults')->item(0);
            if (!$docDefaults) {
                $docDefaults = $styles->createElementNS($wordNs, 'w:docDefaults');
                $styles->documentElement->insertBefore($docDefaults, $styles->documentElement->firstChild);
            }
            $rPrDefault = $xpath->query('./w:rPrDefault', $docDefaults)->item(0);
            if (!$rPrDefault) {
                $rPrDefault = $styles->createElementNS($wordNs, 'w:rPrDefault');
                $docDefaults->appendChild($rPrDefault);
            }
            $defaultRunProperties = $xpath->query('./w:rPr', $rPrDefault)->item(0);
            if (!$defaultRunProperties) {
                $defaultRunProperties = $styles->createElementNS($wordNs, 'w:rPr');
                $rPrDefault->appendChild($defaultRunProperties);
            }
            ensureRunFonts($styles, $defaultRunProperties, $fontName);
            foreach ($xpath->query('//w:style') as $style) {
                $properties = $xpath->query('./w:rPr', $style)->item(0);
                if (!$properties) {
                    $properties = $styles->createElementNS($wordNs, 'w:rPr');
                    $style->appendChild($properties);
                }
                ensureRunFonts($styles, $properties, $fontName);
            }
            foreach ($xpath->query('//w:rPr') as $properties) {
                ensureRunFonts($styles, $properties, $fontName);
            }
            removeNodesByXPath($styles, $xpath, [
                '//w:locked',
                '//w:semiHidden',
                '//w:styleLockQFSet',
                '//w:styleLockTheme',
            ]);
            docxWrite($zip, $stylesPartName, $styles->saveXML());
        }
    }

    // Evita que fontes major/minor do tema substituam a fonte dos estilos.
    $themeXml = docxRead($zip, 'word/theme/theme1.xml');
    if ($themeXml !== false) {
        $theme = new DOMDocument('1.0', 'UTF-8');
        $theme->preserveWhiteSpace = false;
        if ($theme->loadXML($themeXml)) {
            $xpath = new DOMXPath($theme);
            $xpath->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
            foreach ($xpath->query('//a:majorFont/a:latin | //a:minorFont/a:latin') as $latinFont) {
                $latinFont->setAttribute('typeface', $fontName);
            }
            docxWrite($zip, 'word/theme/theme1.xml', $theme->saveXML());
        }
    }

    // Alguns editores usam a tabela de fontes como fallback do modelo.
    $fontTableXml = docxRead($zip, 'word/fontTable.xml');
    if ($fontTableXml !== false) {
        $fontTable = new DOMDocument('1.0', 'UTF-8');
        $fontTable->preserveWhiteSpace = false;
        if ($fontTable->loadXML($fontTableXml)) {
            $xpath = new DOMXPath($fontTable);
            $xpath->registerNamespace('w', $wordNs);
            if ($xpath->query('//w:font[@w:name="' . $fontName . '"]')->length === 0) {
                $font = $fontTable->createElementNS($wordNs, 'w:font');
                $font->setAttributeNS($wordNs, 'w:name', $fontName);
                $fontTable->documentElement?->appendChild($font);
            }
            docxWrite($zip, 'word/fontTable.xml', $fontTable->saveXML());
        }
    }

    $partNames = [];
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $name = $zip->statIndex($index)['name'] ?? '';
        if (preg_match('#^word/(header|footer|footnotes|endnotes|comments)\d*\.xml$#', $name) || $name === 'word/numbering.xml') {
            $partNames[] = $name;
        }
    }
    foreach ($partNames as $partName) {
        $partXml = docxRead($zip, $partName);
        if ($partXml === false) continue;
        $part = new DOMDocument('1.0', 'UTF-8');
        $part->preserveWhiteSpace = false;
        if (!$part->loadXML($partXml)) continue;
        removeWordProtectionFromDocumentPart($part);
        forceFontInDocumentPart($part, $fontName);
        docxWrite($zip, $partName, $part->saveXML());
    }
}

function removeWordProtectionFromPackage(ZipArchive $zip): void
{
    $wordNs = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    foreach (['word/settings.xml'] as $partName) {
        $xml = docxRead($zip, $partName);
        if ($xml === false) continue;
        $document = new DOMDocument('1.0', 'UTF-8');
        $document->preserveWhiteSpace = false;
        if (!$document->loadXML($xml)) continue;
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('w', $wordNs);
        removeNodesByXPath($document, $xpath, [
            '//w:documentProtection',
            '//w:writeProtection',
            '//w:permStart',
            '//w:permEnd',
            '//w:lock',
            '//w:styleLockQFSet',
            '//w:styleLockTheme',
            '//w:formsDesign',
            '//w:formProt',
            '//w:readOnlyRecommended',
            '//w:trackRevisions',
            '//w:revisionView',
        ]);
        docxWrite($zip, $partName, $document->saveXML());
    }
}

function forceFontInDocumentPart(DOMDocument $document, string $fontName): void
{
    $wordNs = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    $xpath = new DOMXPath($document);
    $xpath->registerNamespace('w', $wordNs);
    foreach ($xpath->query('//w:r') as $run) {
        $properties = $xpath->query('./w:rPr', $run)->item(0);
        if (!$properties) {
            $properties = $document->createElementNS($wordNs, 'w:rPr');
            $run->insertBefore($properties, $run->firstChild);
        }
        ensureRunFonts($document, $properties, $fontName);
    }
}

function removeWordProtectionFromDocumentPart(DOMDocument $document): void
{
    $wordNs = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    $xpath = new DOMXPath($document);
    $xpath->registerNamespace('w', $wordNs);
    unwrapContentControls($document, $xpath);
    removeNodesByXPath($document, $xpath, [
        '//w:documentProtection',
        '//w:writeProtection',
        '//w:permStart',
        '//w:permEnd',
        '//w:lock',
        '//w:locked',
        '//w:styleLockQFSet',
        '//w:styleLockTheme',
        '//w:formsDesign',
        '//w:formProt',
        '//w:readOnlyRecommended',
        '//w:trackRevisions',
        '//w:revisionView',
    ]);
}

$template = __DIR__ . '/templates/parecer-base-limpa.docx';
if (!extension_loaded('zip') || !is_file($template)) {
    http_response_code(500);
    exit('Modelo de parecer indisponível.');
}

$name = trim((string) ($_POST['name'] ?? ''));
$birthDate = trim((string) ($_POST['birthDate'] ?? ''));
$class = trim((string) ($_POST['className'] ?? ''));
$period = trim((string) ($_POST['period'] ?? ''));
$documentType = ($_POST['documentType'] ?? '') === 'portfolio' ? 'PORTFÓLIO' : 'PARECER PEDAGÓGICO';
$text = trim((string) ($_POST['text'] ?? ''));
$studentPhoto = (string) ($_POST['studentPhoto'] ?? '');
$entries = json_decode((string) ($_POST['entries'] ?? '[]'), true) ?: [];
$entries = resolveDownloadPhotoRefs($entries, (int) ($_POST['reportId'] ?? 0));
$entries = trimEntryPhotos($entries);
// O texto JSON (com todas as fotos em base64) nao e mais necessario: libera memoria.
unset($_POST['entries']);
$headerNetwork = trim((string) ($_POST['headerNetwork'] ?? ''));
$headerSchool = trim((string) ($_POST['headerSchool'] ?? ''));
$headerContact = trim((string) ($_POST['headerContact'] ?? ''));
$headerLogo = (string) ($_POST['headerLogo'] ?? '');
$headerImage = (string) ($_POST['headerImage'] ?? '');
$finalText = trim((string) ($_POST['finalText'] ?? ''));
$documentFont = sanitizeDocumentFont((string) ($_POST['documentFont'] ?? 'Arial'));
$documentFontSizePt = min(16, max(10, (int) ($_POST['documentFontSize'] ?? 12)));
$documentFontSize = $documentFontSizePt * 2;
$detailColor = sanitizeHexColor((string) ($_POST['detailColor'] ?? '253C31'));
$GLOBALS['documentFont'] = $documentFont;
// O texto principal e opcional quando ha blocos de vivencia.
if ($name === '' || $class === '' || ($text === '' && empty($entries))) {
    http_response_code(422);
    exit('Dados insuficientes para gerar o parecer.');
}

$date = DateTime::createFromFormat('Y-m-d', $birthDate);
$birth = $date ? $date->format('d/m/Y') : 'Não informado';
$year = (new DateTime())->format('Y');
$outPath = tempnam(sys_get_temp_dir(), 'parecer_') . '.docx';
copy($template, $outPath);
$zip = new ZipArchive();
if ($zip->open($outPath) !== true) {
    http_response_code(500);
    exit('Não foi possível preparar o documento.');
}

// Força Arial como padrão do documento, inclusive em estilos herdados do modelo.
removeWordProtectionFromPackage($zip);
forceFontInDocxPackage($zip, $documentFont);

$xml = docxRead($zip, 'word/document.xml');
$document = new DOMDocument('1.0', 'UTF-8');
$document->preserveWhiteSpace = false;
$document->loadXML($xml);
$xpath = new DOMXPath($document);
$xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
$body = $xpath->query('/w:document/w:body')->item(0);
$section = $xpath->query('./w:sectPr', $body)->item(0);
$sectionCopy = $section ? $section->cloneNode(true) : null;
while ($body->firstChild) {
    $body->removeChild($body->firstChild);
}

$imageCounter = 100;
$photoRowNodes = [];
// Imagem do cabecalho: quando existe, substitui o cabecalho de texto e o logotipo.
$headerImageParagraph = null;
if ($headerImage !== '' && ($image = addImageToDocx($zip, $headerImage, $imageCounter))) {
    $ratio = $image['cy'] / max(1, $image['cx']);
    $bannerWidth = 5760000;
    $bannerHeight = (int) ($bannerWidth * $ratio);
    if ($bannerHeight > 1500000) { $bannerHeight = 1500000; $bannerWidth = (int) ($bannerHeight / max($ratio, 0.0001)); }
    $headerImageParagraph = imageParagraph($document, $image['rid'], $imageCounter++, 'Cabeçalho', $bannerWidth, $bannerHeight);
}
$headerLogoParagraph = null;
if (!$headerImageParagraph && $headerLogo !== '' && ($image = addImageToDocx($zip, $headerLogo, $imageCounter))) {
    $scale = min(900000 / $image['cx'], 700000 / $image['cy']);
    $headerLogoParagraph = imageParagraph($document, $image['rid'], $imageCounter++, 'Logo institucional', (int)($image['cx']*$scale), (int)($image['cy']*$scale));
}
$headerLines = array_values(array_filter(array_merge([$headerNetwork, $headerSchool], preg_split('/\R/u', $headerContact))));
if ($headerImageParagraph) {
    $body->appendChild($headerImageParagraph);
    $body->appendChild(paragraph($document, '', ['after'=>180]));
} elseif ($headerLines || $headerLogoParagraph) {
    $body->appendChild(identificationTable($document, $headerLines, $headerLogoParagraph, 14, $detailColor));
    $body->appendChild(paragraph($document, '', ['after'=>180]));
}
// Identificacao (dados do aluno, foto e titulo do documento) segue a mesma regra do cabecalho.
$showIdentification = (string) ($_POST['showIdentification'] ?? '1') !== '0';
$studentPhotoParagraph = null;
if ($showIdentification && $studentPhoto !== '' && ($image = addImageToDocx($zip, $studentPhoto, $imageCounter))) {
    $scale = min(1100000 / $image['cx'], 1450000 / $image['cy']);
    $studentPhotoParagraph = imageParagraph($document, $image['rid'], $imageCounter++, 'Foto do aluno', (int)($image['cx']*$scale), (int)($image['cy']*$scale));
    $alignment = $studentPhotoParagraph->firstChild?->getElementsByTagNameNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'jc')->item(0);
    if ($alignment) $alignment->setAttributeNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'w:val', 'right');
}
if ($showIdentification) {
    $body->appendChild(identificationTable($document,['NOME: '.$name,'D.N.: '.$birth,'TURMA: '.$class,'ANO: '.$year],$studentPhotoParagraph, 20, $detailColor));
    $body->appendChild(paragraph($document, $documentType . ' - ' . mb_strtoupper($period, 'UTF-8'), ['bold' => true, 'size' => $documentFontSize, 'align' => 'center', 'after' => 260, 'color' => $detailColor]));
}
foreach (preg_split('/\R{2,}/u', $text) as $block) {
    $block = trim(preg_replace('/\s+/u', ' ', $block));
    if ($block !== '') {
        $body->appendChild(paragraph($document, $block, ['align' => 'both', 'indent' => true, 'after' => 150, 'size' => $documentFontSize]));
    }
}
foreach ($entries as $entryIndex => $entry) {
    // Libera as fotos deste bloco do array original (a copia $entry ainda as tem).
    $entries[$entryIndex]['photos'] = [];
    $note = trim((string) ($entry['photoNote'] ?? ''));
    // Bloco "Titulo": texto em negrito e inicio de nova pagina (se ja houver conteudo antes).
    $isTitle = !empty($entry['isTitle']);
    $entryStart = $body->childNodes->length;
    if ($note !== '') appendTextParagraphs($body, $document, $note, ['align' => $isTitle ? 'center' : 'both', 'indent' => !$isTitle, 'bold' => $isTitle, 'after' => 120, 'size' => $documentFontSize]);
    $items = [];
    foreach (($entry['photos'] ?? []) as $photo) if (($image = addImageToDocx($zip, (string) $photo, $imageCounter))) {
        $items[] = ['rid'=>$image['rid'], 'id'=>$imageCounter++, 'width'=>$image['cx'], 'height'=>$image['cy']];
    }
    // Retratos: 3 por linha; paisagens maiores, 2 por linha (ver photo_layout.php).
    foreach (packPhotoRows($items) as $photoRow) {
        $row = array_map(static fn (array $item): array => ['rid'=>$item['rid'], 'id'=>$item['id'], 'cx'=>(int) round($item['displayWidth'] * 12700), 'cy'=>(int) round($item['displayHeight'] * 12700)], $photoRow);
        $photoRowNodes[] = $body->appendChild(imageRowParagraph($document, $row));
    }
    if ($isTitle && $entryStart > 0 && $body->childNodes->length > $entryStart) startOnNewPage($document, $body->childNodes->item($entryStart));
}
foreach (finalTextBlocks($finalText) as $finalBlock) {
    if ($finalBlock['type'] === 'table') {
        $body->appendChild(finalTextTable($document, $finalBlock['rows'], (int) $documentFontSize));
        $body->appendChild(paragraph($document, '', ['after' => 0, 'size' => $documentFontSize]));
    } elseif ($finalBlock['type'] === 'text') {
        $body->appendChild(paragraph($document, $finalBlock['text'], ['align' => 'both', 'indent' => true, 'after' => 150, 'size' => $documentFontSize]));
    } elseif (($image = addImageToDocx($zip, $finalBlock['src'], $imageCounter))) {
        $scale = min(2520000 / $image['cx'], 1080000 / $image['cy'], 1);
        $body->appendChild(imageParagraph($document, $image['rid'], $imageCounter++, 'Imagem do texto final', (int)($image['cx']*$scale), (int)($image['cy']*$scale)));
    }
}
$months = ['janeiro','fevereiro','março','abril','maio','junho','julho','agosto','setembro','outubro','novembro','dezembro'];
$today = new DateTime();
$body->appendChild(paragraph($document, 'Curitiba, ' . $today->format('d') . ' de ' . $months[(int) $today->format('n') - 1] . ' de ' . $today->format('Y') . '.', ['align' => 'right', 'after' => 0]));
// Linhas de fotos que nao caberiam no fim da pagina sao reduzidas para caber.
$pageWidth = 612.0; $pageHeight = 792.0;
$pageSize = $sectionCopy ? $xpath->query('./w:pgSz', $sectionCopy)->item(0) : null;
if ($pageSize) { $pageWidth = wordNumber($pageSize, 'w', 12240) / 20; $pageHeight = wordNumber($pageSize, 'h', 15840) / 20; }
fitPhotoRowsToPages($body, $photoRowNodes, $pageWidth - (1701 + 1134) / 20, $pageHeight - (1701 + 1134) / 20, ($_POST['documentType'] ?? '') === 'portfolio', $documentFont);
if ($sectionCopy) {
    $margins = $xpath->query('./w:pgMar', $sectionCopy)->item(0);
    if ($margins) {
        $w = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $margins->setAttributeNS($w, 'w:top', '1701');
        $margins->setAttributeNS($w, 'w:left', '1701');
        $margins->setAttributeNS($w, 'w:right', '1134');
        $margins->setAttributeNS($w, 'w:bottom', '1134');
    }
    $body->appendChild($sectionCopy);
}
removeWordProtectionFromDocumentPart($document);
forceFontInDocumentPart($document, $documentFont);
// Portfolio: todo o texto em letras maiusculas.
if (($_POST['documentType'] ?? '') === 'portfolio') applyAllCaps($document);
docxWrite($zip, 'word/document.xml', $document->saveXML());
docxFlushParts($zip);
if (!$zip->close()) throw new RuntimeException('Falha ao montar o arquivo .docx.');
foreach ($GLOBALS['docxTempFiles'] as $tempImage) @unlink($tempImage);

$filename = 'parecer-' . preg_replace('/[^\pL\pN]+/u', '-', mb_strtolower($name, 'UTF-8')) . '.docx';
header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . filesize($outPath));
readfile($outPath);
unlink($outPath);
