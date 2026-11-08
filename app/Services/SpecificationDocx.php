<?php

namespace App\Services;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

class SpecificationDocx
{
    private const WORD = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private const RELS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const PACKAGE_RELS = 'http://schemas.openxmlformats.org/package/2006/relationships';

    public function write(string $path, iterable $rows): void
    {
        $body = '';
        foreach ($rows as $row) {
            $body .= $this->row($row);
        }
        $body .= '<w:sectPr><w:pgSz w:w="12240" w:h="15840"/><w:pgMar w:top="1080" w:right="1080" w:bottom="1080" w:left="1080" w:header="540" w:footer="540" w:gutter="0"/></w:sectPr>';
        $parts = [
            '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/><Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/></Types>',
            '_rels/.rels' => '<Relationships xmlns="'.self::PACKAGE_RELS.'"><Relationship Id="rId1" Type="'.self::RELS.'/officeDocument" Target="word/document.xml"/></Relationships>',
            'word/_rels/document.xml.rels' => '<Relationships xmlns="'.self::PACKAGE_RELS.'"><Relationship Id="rId1" Type="'.self::RELS.'/styles" Target="styles.xml"/></Relationships>',
            'word/document.xml' => '<w:document xmlns:w="'.self::WORD.'"><w:body>'.$body.'</w:body></w:document>',
            'word/styles.xml' => $this->styles(),
        ];
        $archive = new ZipArchive;
        if ($archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot create specification export.');
        }
        try {
            foreach ($parts as $name => $xml) {
                if (! $archive->addFromString($name, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'.$xml)) {
                    throw new RuntimeException('Cannot write specification export.');
                }
            }
        } finally {
            if (! $archive->close()) {
                throw new RuntimeException('Cannot finalize specification export.');
            }
        }
    }

    private function row(array $row): string
    {
        $text = $row['text'] ?? '';
        $title = empty($row['title']) ? '' : $this->paragraph($this->run($row['title']), 'Label');

        return match ($row['type']) {
            'title' => $this->paragraph($this->run($text), 'Title'),
            'meta' => $this->paragraph($this->run($text), 'Metadata'),
            'label' => $this->paragraph($this->run($text), 'Label'),
            'bullet' => $this->paragraph($this->run('• '.$text), 'Normal', '<w:ind w:left="240"/>'),
            'heading' => $this->paragraph($this->run($text), 'Heading'.min($row['depth'], 9)),
            'markdown', 'callout' => $title.$this->markdown($text),
            'code' => $title.$this->paragraph($this->run($text), 'Code'),
            'divider' => $title.$this->divider(),
            'link', 'image' => $this->paragraph($this->run(implode(' — ', array_filter([$row['title'] ?? '', $this->webUrl($row['url'] ?? '')])))),
            'svg' => $this->paragraph($this->run(($row['title'] ?? '') ?: 'SVG · см. в Specifier'), 'Metadata'),
            default => '',
        };
    }

    private function markdown(string $value): string
    {
        if (trim($value) === '') {
            return '';
        }
        $html = Str::markdown($value, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 32,
            'table' => ['max_autocompleted_cells' => 1000],
        ]);
        $document = new DOMDocument;
        $document->loadHTML('<!doctype html><html><head><meta charset="UTF-8"></head><body>'.$html.'</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $body = $document->getElementsByTagName('body')->item(0);

        return $body ? $this->blocks($body) : '';
    }

    private function blocks(DOMNode $parent): string
    {
        $result = '';
        foreach ($parent->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                if ($child instanceof DOMText && trim($child->nodeValue) !== '') {
                    $result .= $this->paragraph($this->run($child->nodeValue));
                }

                continue;
            }
            $result .= match ($child->tagName) {
                'ul', 'ol' => $this->list($child),
                'pre' => $this->paragraph($this->run(rtrim($child->textContent, "\r\n")), 'Code'),
                'table' => $this->table($child),
                'hr' => $this->divider(),
                'blockquote' => $this->blocks($child),
                'h1', 'h2', 'h3', 'h4', 'h5', 'h6' => $this->paragraph($this->inline($child), 'Label'),
                default => $this->paragraph($this->inline($child)),
            };
        }

        return $result;
    }

    private function inline(DOMNode $parent, string $format = ''): string
    {
        $result = '';
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMText) {
                $result .= $this->run(preg_replace('/\s+/u', ' ', $child->nodeValue) ?? '', $format);
            } elseif ($child instanceof DOMElement) {
                $result .= match ($child->tagName) {
                    'strong', 'b' => $this->inline($child, $format.'<w:b/>'),
                    'em', 'i' => $this->inline($child, $format.'<w:i/>'),
                    's', 'del' => $this->inline($child, $format.'<w:strike/>'),
                    'code' => $this->inline($child, '<w:rFonts w:ascii="Liberation Mono" w:hAnsi="Liberation Mono"/>'.$format),
                    'br' => '<w:r><w:br/></w:r>',
                    'img' => $this->run('['.($child->getAttribute('alt') ?: 'Изображение').']', $format),
                    'a' => $this->inline($child, $format).($this->webUrl($child->getAttribute('href')) && $child->textContent !== $child->getAttribute('href')
                        ? $this->run(' ('.$child->getAttribute('href').')', $format) : ''),
                    'input' => $this->run($child->hasAttribute('checked') ? '☑ ' : '☐ ', $format),
                    default => $this->inline($child, $format),
                };
            }
        }

        return $result;
    }

    private function list(DOMElement $list, int $depth = 0): string
    {
        $result = '';
        $number = (int) ($list->getAttribute('start') ?: 1);
        foreach ($list->childNodes as $item) {
            if (! $item instanceof DOMElement || $item->tagName !== 'li') {
                continue;
            }
            $runs = $this->run($list->tagName === 'ol' ? ($number++).'. ' : '• ');
            $nested = [];
            foreach ($item->childNodes as $child) {
                if ($child instanceof DOMElement && in_array($child->tagName, ['ol', 'ul'], true)) {
                    $nested[] = $child;
                } elseif ($child instanceof DOMText) {
                    $runs .= $this->run(preg_replace('/\s+/u', ' ', $child->nodeValue) ?? '');
                } elseif ($child instanceof DOMElement && $child->tagName === 'p') {
                    $runs .= $this->inline($child);
                } else {
                    $runs .= $this->inlineNode($child);
                }
            }
            $result .= $this->paragraph($runs, 'Normal', '<w:ind w:left="'.(240 + min($depth, 8) * 200).'"/>');
            foreach ($nested as $child) {
                $result .= $this->list($child, $depth + 1);
            }
        }

        return $result;
    }

    private function inlineNode(DOMNode $node): string
    {
        $wrapper = $node->ownerDocument->createElement('span');
        $wrapper->appendChild($node->cloneNode(true));

        return $this->inline($wrapper);
    }

    private function table(DOMElement $table): string
    {
        $rows = iterator_to_array($table->getElementsByTagName('tr'));
        if ($rows === []) {
            return '';
        }
        $columns = max(array_map(fn (DOMElement $row): int => $row->childElementCount, $rows));
        $width = intdiv(10080, max(1, $columns));
        $borders = '';
        foreach (['top', 'left', 'bottom', 'right', 'insideH', 'insideV'] as $edge) {
            $borders .= '<w:'.$edge.' w:val="single" w:sz="4" w:color="D9D9D9"/>';
        }
        $result = '<w:tbl><w:tblPr><w:tblW w:w="10080" w:type="dxa"/><w:tblBorders>'.$borders.'</w:tblBorders><w:tblLayout w:type="fixed"/><w:tblCellMar><w:top w:w="65" w:type="dxa"/><w:left w:w="100" w:type="dxa"/><w:bottom w:w="65" w:type="dxa"/><w:right w:w="100" w:type="dxa"/></w:tblCellMar></w:tblPr><w:tblGrid>'.str_repeat('<w:gridCol w:w="'.$width.'"/>', $columns).'</w:tblGrid>';
        foreach ($rows as $row) {
            $header = $row->parentNode->nodeName === 'thead';
            $result .= '<w:tr>'.($header ? '<w:trPr><w:tblHeader/></w:trPr>' : '');
            foreach ($row->childNodes as $cell) {
                if ($cell instanceof DOMElement) {
                    $result .= '<w:tc><w:tcPr><w:tcW w:w="'.$width.'" w:type="dxa"/>'.($header ? '<w:shd w:val="clear" w:fill="F0F1F2"/>' : '')
                        .'<w:vAlign w:val="center"/></w:tcPr>'.$this->paragraph($this->inline($cell, $header ? '<w:b/>' : ''), 'TableText').'</w:tc>';
                }
            }
            $result .= '</w:tr>';
        }

        return $result.'</w:tbl>'.$this->paragraph('', 'TableSpace');
    }

    private function divider(): string
    {
        return $this->paragraph('', 'Normal', '<w:pBdr><w:bottom w:val="single" w:sz="4" w:space="1" w:color="D9D9D9"/></w:pBdr>');
    }

    private function paragraph(string $runs, string $style = 'Normal', string $properties = ''): string
    {
        return '<w:p><w:pPr><w:pStyle w:val="'.$style.'"/>'.$properties.'</w:pPr>'.$runs.'</w:p>';
    }

    private function run(string $text, string $format = ''): string
    {
        $text = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text) ?? '';
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $xml = htmlspecialchars($text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $xml = str_replace(["\n", "\t"], ['</w:t><w:br/><w:t xml:space="preserve">', '</w:t><w:tab/><w:t xml:space="preserve">'], $xml);

        return '<w:r>'.($format !== '' ? '<w:rPr>'.$format.'</w:rPr>' : '').'<w:t xml:space="preserve">'.$xml.'</w:t></w:r>';
    }

    private function webUrl(string $url): string
    {
        $parts = parse_url($url);

        return isset($parts['host'], $parts['scheme']) && in_array(strtolower($parts['scheme']), ['http', 'https'], true) && ! isset($parts['user']) ? $url : '';
    }

    private function styles(): string
    {
        $result = '<w:styles xmlns:w="'.self::WORD.'"><w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="Liberation Sans" w:hAnsi="Liberation Sans" w:eastAsia="Microsoft YaHei" w:cs="Liberation Sans"/><w:color w:val="000000"/><w:sz w:val="22"/><w:szCs w:val="22"/></w:rPr></w:rPrDefault><w:pPrDefault><w:pPr><w:spacing w:after="120" w:line="276" w:lineRule="auto"/></w:pPr></w:pPrDefault></w:docDefaults>';
        $result .= '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/></w:style>';
        $result .= $this->style('Title', 'Title', '<w:keepNext/><w:spacing w:after="160"/>', '<w:b/><w:sz w:val="44"/>');
        $result .= $this->style('Metadata', 'Document metadata', '<w:spacing w:after="160"/>', '<w:color w:val="515861"/><w:sz w:val="20"/>');
        $result .= $this->style('Label', 'Section label', '<w:keepNext/><w:spacing w:before="120" w:after="50"/>', '<w:b/>');
        $result .= $this->style('Code', 'Code block', '<w:spacing w:before="60" w:after="120" w:line="240" w:lineRule="auto"/><w:ind w:left="200"/>', '<w:rFonts w:ascii="Liberation Mono" w:hAnsi="Liberation Mono"/><w:sz w:val="20"/>');
        $result .= $this->style('TableText', 'Table text', '<w:spacing w:after="45" w:line="240" w:lineRule="auto"/>', '<w:sz w:val="20"/>');
        $result .= $this->style('TableSpace', 'Table spacing', '<w:spacing w:after="40" w:line="70" w:lineRule="exact"/>', '<w:sz w:val="12"/>');
        for ($level = 1; $level <= 9; $level++) {
            $result .= $this->style('Heading'.$level, 'heading '.$level, '<w:keepNext/><w:keepLines/><w:spacing w:before="250" w:after="90"/><w:outlineLvl w:val="'.($level - 1).'"/>', '<w:b/><w:sz w:val="'.max(22, 30 - ($level - 1) * 2).'"/>');
        }

        return $result.'</w:styles>';
    }

    private function style(string $id, string $name, string $paragraph, string $run): string
    {
        return '<w:style w:type="paragraph" w:styleId="'.$id.'"><w:name w:val="'.$name.'"/><w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:pPr>'.$paragraph.'</w:pPr><w:rPr>'.$run.'</w:rPr></w:style>';
    }
}
