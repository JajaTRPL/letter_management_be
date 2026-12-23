<?php

namespace App\Support;

/**
 * Builds the "No | Nama Mahasiswa | NIM | Judul Penelitian" table of a group
 * Surat Izin Penelitian as WordprocessingML. Generated in code for the same
 * reason as MagangGroupTableBuilder. Rows never split over two pages and the
 * header row repeats when the table continues on the next page.
 */
class PenelitianGroupTableBuilder
{
    /** Twips. Text area of the template is 9795 wide, body text is indented 144. */
    private const COLUMN_WIDTHS = [640, 2760, 2420, 3820];

    private const HEADERS = ['No', 'Nama Mahasiswa', 'NIM', 'Judul Penelitian'];

    private const ALIGNMENTS = ['center', 'left', 'center', 'left'];

    private const FONT_SIZE = 24; // half-points, same as the letter body

    /**
     * @param list<array{nama: string, nim: string, judul: string}> $rows applicant first
     */
    public static function tableXml(array $rows): string
    {
        $borders = '';
        foreach (['top', 'left', 'bottom', 'right', 'insideH', 'insideV'] as $side) {
            $borders .= '<w:' . $side . ' w:val="single" w:sz="6" w:space="0" w:color="000000"/>';
        }
        $grid = '';
        foreach (self::COLUMN_WIDTHS as $width) {
            $grid .= '<w:gridCol w:w="' . $width . '"/>';
        }

        $xml = '<w:tbl><w:tblPr>'
            . '<w:tblW w:w="' . array_sum(self::COLUMN_WIDTHS) . '" w:type="dxa"/>'
            . '<w:tblInd w:w="144" w:type="dxa"/>'
            . '<w:tblBorders>' . $borders . '</w:tblBorders>'
            . '<w:tblLayout w:type="fixed"/>'
            . '<w:tblCellMar>'
            . '<w:top w:w="60" w:type="dxa"/><w:left w:w="100" w:type="dxa"/>'
            . '<w:bottom w:w="60" w:type="dxa"/><w:right w:w="100" w:type="dxa"/>'
            . '</w:tblCellMar>'
            . '</w:tblPr><w:tblGrid>' . $grid . '</w:tblGrid>';

        $xml .= self::rowXml(self::HEADERS, true);
        foreach ($rows as $i => $row) {
            $xml .= self::rowXml([($i + 1) . '.', $row['nama'], $row['nim'], $row['judul']], false);
        }

        return $xml . '</w:tbl>';
    }

    /**
     * @param list<string> $cells
     */
    private static function rowXml(array $cells, bool $header): string
    {
        $size = '<w:sz w:val="' . self::FONT_SIZE . '"/><w:szCs w:val="' . self::FONT_SIZE . '"/>';
        $xml = '<w:tr><w:trPr><w:cantSplit/>' . ($header ? '<w:tblHeader/>' : '') . '</w:trPr>';

        foreach ($cells as $index => $text) {
            $xml .= '<w:tc><w:tcPr><w:tcW w:w="' . self::COLUMN_WIDTHS[$index] . '" w:type="dxa"/>'
                . '<w:vAlign w:val="' . ($header ? 'center' : 'top') . '"/></w:tcPr>'
                . '<w:p><w:pPr>' . ($header ? '<w:keepNext/>' : '') . '<w:widowControl w:val="0"/>'
                . '<w:spacing w:before="0" w:after="0" w:line="240" w:lineRule="auto"/>'
                . '<w:ind w:left="0" w:right="0" w:firstLine="0"/>'
                . '<w:jc w:val="' . ($header ? 'center' : self::ALIGNMENTS[$index]) . '"/></w:pPr>'
                . '<w:r><w:rPr><w:color w:val="000000"/>' . $size . '</w:rPr>'
                . '<w:t xml:space="preserve">' . htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</w:t></w:r></w:p></w:tc>';
        }

        return $xml . '</w:tr>';
    }
}
