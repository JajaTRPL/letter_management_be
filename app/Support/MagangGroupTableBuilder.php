<?php

namespace App\Support;

/**
 * Builds the "No | Nama | NIM | Prodi" table of a group Surat Pengantar Magang
 * as WordprocessingML, matching the layout of the hand-made group letters:
 * consecutive rows with the same prodi share one vertically merged Prodi cell.
 *
 * The table is built here instead of in the Google Docs template on purpose:
 * Google Docs' docx export is unreliable for layout, while a plain table
 * generated in code renders the same in Word and in Gotenberg.
 */
class MagangGroupTableBuilder
{
    /** Twips. Text area of the Magang template is 9795 wide, body text is indented 144. */
    private const COLUMN_WIDTHS = [560, 3480, 2420, 3180];

    private const INDENT = 144;

    private const FONT_SIZE = 24; // half-points, same as the letter body

    /**
     * Larger groups use 11pt in the table. Checked with Gotenberg: up to 9
     * people the whole letter fits on one A4 page; with 10-11 people only the
     * Tembusan lines move to page 2 (the signature stays on page 1).
     */
    private const COMPACT_FONT_SIZE = 22;

    private const COMPACT_FROM_ROWS = 9;

    /**
     * Orders members as the letter prints them: the applicant first, then
     * everyone from the applicant's prodi, then the other prodi grouped
     * together in the order they first appear. The order inside a prodi
     * follows the order the members were added.
     *
     * @param array{nama: string, nim: string, prodi: string} $applicant
     * @param list<array{nama: string, nim: string, prodi: string}> $members
     * @return list<array{nama: string, nim: string, prodi: string}>
     */
    public static function orderRows(array $applicant, array $members): array
    {
        $applicantProdi = self::prodiKey($applicant['prodi']);
        $groups = [];
        foreach ($members as $member) {
            $groups[self::prodiKey($member['prodi'])][] = $member;
        }

        $rows = [$applicant];
        foreach ($groups[$applicantProdi] ?? [] as $member) {
            $rows[] = $member;
        }
        unset($groups[$applicantProdi]);

        foreach ($groups as $group) {
            foreach ($group as $member) {
                $rows[] = $member;
            }
        }

        return $rows;
    }

    /**
     * @param list<array{nama: string, nim: string, prodi: string}> $rows already ordered
     */
    public static function tableXml(array $rows): string
    {
        $grid = '';
        foreach (self::COLUMN_WIDTHS as $width) {
            $grid .= '<w:gridCol w:w="' . $width . '"/>';
        }

        $xml = '<w:tbl>'
            . '<w:tblPr>'
            . '<w:tblW w:w="' . array_sum(self::COLUMN_WIDTHS) . '" w:type="dxa"/>'
            . '<w:tblInd w:w="' . self::INDENT . '" w:type="dxa"/>'
            . '<w:tblBorders>'
            . '<w:top w:val="single" w:sz="4" w:space="0" w:color="000000"/>'
            . '<w:left w:val="single" w:sz="4" w:space="0" w:color="000000"/>'
            . '<w:bottom w:val="single" w:sz="4" w:space="0" w:color="000000"/>'
            . '<w:right w:val="single" w:sz="4" w:space="0" w:color="000000"/>'
            . '<w:insideH w:val="single" w:sz="4" w:space="0" w:color="000000"/>'
            . '<w:insideV w:val="single" w:sz="4" w:space="0" w:color="000000"/>'
            . '</w:tblBorders>'
            . '<w:tblLayout w:type="fixed"/>'
            . '<w:tblCellMar>'
            . '<w:top w:w="0" w:type="dxa"/><w:left w:w="80" w:type="dxa"/>'
            . '<w:bottom w:w="0" w:type="dxa"/><w:right w:w="80" w:type="dxa"/>'
            . '</w:tblCellMar>'
            . '<w:tblLook w:val="0000" w:firstRow="0" w:lastRow="0" w:firstColumn="0" w:lastColumn="0" w:noHBand="0" w:noVBand="0"/>'
            . '</w:tblPr>'
            . '<w:tblGrid>' . $grid . '</w:tblGrid>';

        $count = count($rows);
        $fontSize = $count >= self::COMPACT_FROM_ROWS ? self::COMPACT_FONT_SIZE : self::FONT_SIZE;

        $xml .= self::rowXml(
            [['No', 'center'], ['Nama', 'center'], ['NIM', 'center'], ['Prodi', 'center']],
            null,
            true,
            $fontSize,
        );

        foreach ($rows as $i => $row) {
            $prodi = self::prodiKey($row['prodi']);
            $sameAsPrevious = $i > 0 && self::prodiKey($rows[$i - 1]['prodi']) === $prodi;
            $sameAsNext = $i + 1 < $count && self::prodiKey($rows[$i + 1]['prodi']) === $prodi;

            $merge = null;
            if ($sameAsPrevious) {
                $merge = 'continue';
            } elseif ($sameAsNext) {
                $merge = 'restart';
            }

            $xml .= self::rowXml(
                [
                    [(string) ($i + 1), 'center'],
                    [$row['nama'], 'left'],
                    [$row['nim'], 'center'],
                    [$merge === 'continue' ? '' : $row['prodi'], 'center'],
                ],
                $merge,
                false,
                $fontSize,
            );
        }

        // The template's next paragraph ("Untuk pelaksanaan ...") already has
        // space before it, so nothing is added after the table.
        return $xml . '</w:tbl>';
    }

    /**
     * @param list<array{0: string, 1: string}> $cells text and alignment
     */
    private static function rowXml(array $cells, ?string $prodiMerge, bool $header, int $fontSize): string
    {
        $xml = '<w:tr>'
            . '<w:trPr><w:cantSplit/>' . ($header ? '<w:tblHeader/>' : '') . '</w:trPr>';

        foreach ($cells as $index => [$text, $align]) {
            $tcPr = '<w:tcW w:w="' . self::COLUMN_WIDTHS[$index] . '" w:type="dxa"/>';
            if ($index === 3 && $prodiMerge !== null) {
                $tcPr .= $prodiMerge === 'restart' ? '<w:vMerge w:val="restart"/>' : '<w:vMerge/>';
            }
            $tcPr .= '<w:vAlign w:val="center"/>';

            $xml .= '<w:tc><w:tcPr>' . $tcPr . '</w:tcPr>' . self::paragraphXml($text, $align, $fontSize) . '</w:tc>';
        }

        return $xml . '</w:tr>';
    }

    private static function paragraphXml(string $text, string $align, int $fontSize): string
    {
        $run = $text === ''
            ? ''
            : '<w:r><w:rPr><w:color w:val="000000"/><w:sz w:val="' . $fontSize . '"/><w:szCs w:val="' . $fontSize . '"/></w:rPr>'
                . '<w:t xml:space="preserve">' . htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</w:t></w:r>';

        return '<w:p><w:pPr><w:widowControl w:val="0"/>'
            . '<w:spacing w:after="0" w:before="0" w:line="240" w:lineRule="auto"/>'
            . '<w:ind w:left="0" w:right="0" w:firstLine="0"/>'
            . '<w:jc w:val="' . $align . '"/>'
            . '<w:rPr><w:sz w:val="' . $fontSize . '"/><w:szCs w:val="' . $fontSize . '"/></w:rPr>'
            . '</w:pPr>' . $run . '</w:p>';
    }

    private static function prodiKey(string $prodi): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/', ' ', $prodi)));
    }
}
