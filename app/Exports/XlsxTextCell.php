<?php

namespace App\Exports;

use PhpOffice\PhpSpreadsheet\Shared\StringHelper;
use XMLWriter;

final class XlsxTextCell
{
    public static function writeInline(XMLWriter $xml, string $value): void
    {
        $text = mb_substr(StringHelper::sanitizeUTF8($value), 0, 32767);
        $text = preg_replace('/_(?=x[\da-fA-F]{4}_)/', '_x005F_', $text);

        $xml->writeAttribute('t', 'inlineStr');
        $xml->startElement('is');
        $xml->startElement('t');
        $xml->writeAttribute('xml:space', 'preserve');
        $xml->text(StringHelper::controlCharacterPHP2OOXML($text));
        $xml->endElement();
        $xml->endElement();
    }
}
