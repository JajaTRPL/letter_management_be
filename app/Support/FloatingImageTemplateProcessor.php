<?php

namespace App\Support;

use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\TemplateProcessor;

/**
 * TemplateProcessor that can insert an image as a floating (no-wrap) picture
 * instead of an inline one.
 *
 * Used for the paraf next to the Kadep NIP line: an inline 24px-tall paraf
 * grows the NIP line and leaves a visible gap between the name/gelar and the
 * NIP. Floating it keeps the line height untouched and lets the paraf
 * straddle the last gelar line and the NIP line.
 *
 * The positioning lives here rather than in the .docx template on purpose:
 * templates are fetched through Google Docs' docx export, which relocates
 * floating objects, but keeps a plain ${placeholder} intact.
 */
class FloatingImageTemplateProcessor extends TemplateProcessor
{
    private const PICT_START = '<w:pict><v:shape type="#_x0000_t75" style="';

    private const EMU_PER_PX = 9525;

    private const EMU_PER_PT = 12700;

    private int $floatingDrawingId = 9000;

    /**
     * Fills a placeholder with plain text. PhpWord writes the value into the
     * document XML as is, so a "&", "<" or ">" typed by a student ("Talent
     * Acquisition & Learning") produced a broken .docx that Gotenberg rejects.
     * Every letter type fills its template through this class, so escaping
     * here covers all of them. Callers must pass unescaped text.
     *
     * @param mixed $search see TemplateProcessor::setValue()
     * @param mixed $replace see TemplateProcessor::setValue()
     * @param int $limit see TemplateProcessor::setValue()
     */
    public function setValue($search, $replace, $limit = self::MAXIMUM_REPLACEMENTS_DEFAULT): void
    {
        // PhpWord escapes by itself when this global setting is on.
        if (!Settings::isOutputEscapingEnabled()) {
            $replace = is_array($replace)
                ? array_map(self::escapeText(...), $replace)
                : self::escapeText($replace);
        }

        parent::setValue($search, $replace, $limit);
    }

    private static function escapeText(mixed $value): string
    {
        return htmlspecialchars(static::ensureUtf8Encoded($value), ENT_NOQUOTES | ENT_XML1, 'UTF-8');
    }

    /**
     * Same arguments as setImageValue() for a single placeholder, plus the
     * offset of the picture relative to where the placeholder was:
     * horizontally from that character, vertically from the top of its line
     * (negative = up). The default left offset pulls the paraf back over
     * the transparent left margin of its canvas, so it sits right after the NIP.
     *
     * @param mixed $replace see TemplateProcessor::setImageValue()
     */
    public function setFloatingImageValue(
        string $search,
        mixed $replace,
        float $offsetTopPt = -9.0,
        float $offsetLeftPt = -6.0,
    ): void {
        $macro = static::ensureMacroCompleted($search);

        // One occurrence at a time, so each inserted picture can be located
        // right where its placeholder used to be.
        for ($guard = 0; $guard < 50; $guard++) {
            $macroPos = strpos($this->tempDocumentMainPart, $macro);
            if ($macroPos === false) {
                return;
            }

            $macroPos = $this->moveMacroToEndOfNipLine($macro, $macroPos);

            // setImageValue() leaves everything before the element holding the
            // macro untouched, so the new picture is the first one from there.
            $searchFrom = strrpos(substr($this->tempDocumentMainPart, 0, $macroPos), '<') ?: 0;

            parent::setImageValue($search, $replace, 1);

            if (strpos($this->tempDocumentMainPart, $macro) === $macroPos) {
                return; // not replaced (unusual markup): keep the document as is
            }

            $pictStart = strpos($this->tempDocumentMainPart, self::PICT_START, $searchFrom);
            $pictEnd = $pictStart === false ? false : strpos($this->tempDocumentMainPart, '</w:pict>', $pictStart);
            if ($pictStart === false || $pictEnd === false) {
                return; // keep the inline picture setImageValue() produced
            }
            $pictEnd += strlen('</w:pict>');

            $drawing = $this->floatingDrawing(
                substr($this->tempDocumentMainPart, $pictStart, $pictEnd - $pictStart),
                $offsetTopPt,
                $offsetLeftPt,
            );
            if ($drawing === null) {
                return;
            }

            $this->tempDocumentMainPart = substr_replace(
                $this->tempDocumentMainPart,
                $drawing,
                $pictStart,
                $pictEnd - $pictStart,
            );
        }
    }

    /**
     * Inserts the Kadep signature inline, after dropping the empty paragraph
     * directly above and up to two directly below its placeholder.
     *
     * The templates surround the signature placeholder with blank lines that
     * were sized for a smaller picture; with the larger signature they only
     * add a gap between the jabatan and the name. Removing them here (only
     * when a signature is actually printed) keeps the templates untouched,
     * so drafts without a signature still reserve the same space.
     *
     * @param mixed $replace see TemplateProcessor::setImageValue()
     */
    public function setSignatureImageValue(string $search, mixed $replace): void
    {
        $macro = static::ensureMacroCompleted($search);
        $offset = 0;

        for ($guard = 0; $guard < 50; $guard++) {
            $macroPos = strpos($this->tempDocumentMainPart, $macro, $offset);
            if ($macroPos === false) {
                break;
            }

            // Below: up to two spacer lines (the name should sit right under
            // the signature). Above: one, so it does not touch the jabatan.
            $macroPos = $this->removeBlankParagraphAfter($macroPos);
            $macroPos = $this->removeBlankParagraphAfter($macroPos);
            $macroPos = $this->removeBlankParagraphBefore($macroPos);
            $offset = $macroPos + strlen($macro);
        }

        parent::setImageValue($search, $replace);
    }

    /**
     * Makes the letter body more compact so it needs less height: body text
     * of $fromHalfPoints becomes $toHalfPoints, and empty spacer lines lose
     * the extra space above them (the empty line itself stays). Only the
     * document body changes, not the letterhead or the page footer.
     */
    public function compactBody(int $fromHalfPoints, int $toHalfPoints): void
    {
        $this->tempDocumentMainPart = (string) preg_replace(
            '/(<w:sz(?:Cs)? w:val=")' . $fromHalfPoints . '("\s*\/>)/',
            '${1}' . $toHalfPoints . '${2}',
            $this->tempDocumentMainPart,
        );

        $this->tempDocumentMainPart = (string) preg_replace_callback(
            '/<w:p[ >].*?<\/w:p>/s',
            fn (array $match): string => $this->isBlankParagraph($match[0])
                ? (string) preg_replace('/(<w:spacing\b[^>]*\bw:before=")\d+(")/', '${1}0${2}', $match[0])
                : $match[0],
            $this->tempDocumentMainPart,
        );
    }

    /**
     * Replaces the run of body paragraphs from the one holding $startSearch
     * through the first following one holding $endSearch with $xml (for
     * example a generated table). Used to swap the single-student
     * "Nama / NIM / Program Studi / Departemen" lines of the Magang template
     * for the group member table, so group letters need no second template.
     *
     * Returns false and leaves the document untouched when the markup is not
     * what is expected (missing macros, or more than $maxParagraphs lines).
     */
    public function replaceParagraphsBetween(string $startSearch, string $endSearch, string $xml, int $maxParagraphs = 6): bool
    {
        $startMacro = static::ensureMacroCompleted($startSearch);
        $endMacro = static::ensureMacroCompleted($endSearch);

        $startPos = strpos($this->tempDocumentMainPart, $startMacro);
        if ($startPos === false) {
            return false;
        }
        $endPos = strpos($this->tempDocumentMainPart, $endMacro, $startPos);
        if ($endPos === false) {
            return false;
        }

        $blockStart = $this->paragraphStartBefore($startPos);
        $blockEnd = strpos($this->tempDocumentMainPart, '</w:p>', $endPos);
        if ($blockStart === null || $blockEnd === false) {
            return false;
        }
        $blockEnd += strlen('</w:p>');

        $block = substr($this->tempDocumentMainPart, $blockStart, $blockEnd - $blockStart);
        $paragraphs = substr_count($block, '<w:p>') + substr_count($block, '<w:p ');
        if ($paragraphs < 1 || $paragraphs > $maxParagraphs || str_contains($block, '<w:tbl')) {
            return false;
        }

        $this->tempDocumentMainPart = substr_replace($this->tempDocumentMainPart, $xml, $blockStart, $blockEnd - $blockStart);

        return true;
    }

    /**
     * The templates put the paraf placeholder on its own line under
     * "NIP. ${nip_kadep}", pushed right with spaces, so the gap to the NIP
     * depends on how long the NIP is. When the placeholder line holds only
     * spaces and the line above is the NIP line, move the placeholder to the
     * end of the NIP text (trailing spaces dropped) so the paraf sits right
     * against the NIP. The placeholder line stays as an empty line, so the
     * layout matches drafts printed without a paraf.
     *
     * Returns the new position of the macro.
     */
    private function moveMacroToEndOfNipLine(string $macro, int $macroPos): int
    {
        $ownStart = $this->paragraphStartBefore($macroPos);
        $ownEnd = strpos($this->tempDocumentMainPart, '</w:p>', $macroPos);
        if ($ownStart === null || $ownEnd === false) {
            return $macroPos;
        }
        $ownEnd += strlen('</w:p>');
        $own = substr($this->tempDocumentMainPart, $ownStart, $ownEnd - $ownStart);

        if (substr_count($own, $macro) !== 1 || !$this->isBlankParagraph(str_replace($macro, '', $own))) {
            return $macroPos;
        }

        $before = rtrim(substr($this->tempDocumentMainPart, 0, $ownStart));
        if (!str_ends_with($before, '</w:p>')) {
            return $macroPos;
        }
        $prevStart = $this->paragraphStartBefore(strlen($before));
        if ($prevStart === null) {
            return $macroPos;
        }
        $prev = substr($before, $prevStart);

        preg_match_all('/<w:t(?:\s[^>]*)?>([^<]*)<\/w:t>/', $prev, $texts, PREG_OFFSET_CAPTURE);
        $prevText = implode('', array_column($texts[1], 0));
        if (!preg_match('/\bNIP\b/i', $prevText)) {
            return $macroPos;
        }

        // Last non-empty text run of the NIP line: trim it and append the macro.
        $last = null;
        foreach ($texts[0] as $i => $run) {
            if (trim($texts[1][$i][0]) !== '') {
                $last = $i;
            }
        }
        if ($last === null) {
            return $macroPos;
        }
        [$runText, $runOffset] = $texts[1][$last];
        $newRunText = rtrim($runText) . $macro;
        $newPrev = substr_replace($prev, $newRunText, $runOffset, strlen($runText));

        // Empty the placeholder line (spaces and macro), keep the paragraph.
        $newOwn = preg_replace('/(<w:t(?:\s[^>]*)?>)[^<]*(<\/w:t>)/', '$1$2', $own);

        $this->tempDocumentMainPart = substr($before, 0, $prevStart)
            . $newPrev
            . substr($this->tempDocumentMainPart, strlen($before), $ownStart - strlen($before))
            . $newOwn
            . substr($this->tempDocumentMainPart, $ownEnd);

        return strpos($this->tempDocumentMainPart, $macro, $prevStart);
    }

    /** Returns the (unchanged) position of the macro. */
    private function removeBlankParagraphAfter(int $macroPos): int
    {
        $ownEnd = strpos($this->tempDocumentMainPart, '</w:p>', $macroPos);
        if ($ownEnd === false) {
            return $macroPos;
        }
        $ownEnd += strlen('</w:p>');

        if (!preg_match('/\G\s*(<w:p[ >].*?<\/w:p>)/s', $this->tempDocumentMainPart, $match, PREG_OFFSET_CAPTURE, $ownEnd)) {
            return $macroPos;
        }

        [$paragraph, $start] = $match[1];
        if ($this->isBlankParagraph($paragraph)) {
            $this->tempDocumentMainPart = substr_replace($this->tempDocumentMainPart, '', $start, strlen($paragraph));
        }

        return $macroPos;
    }

    /** Returns the new position of the macro. */
    private function removeBlankParagraphBefore(int $macroPos): int
    {
        $ownStart = $this->paragraphStartBefore($macroPos);
        if ($ownStart === null) {
            return $macroPos;
        }

        $before = rtrim(substr($this->tempDocumentMainPart, 0, $ownStart));
        if (!str_ends_with($before, '</w:p>')) {
            return $macroPos; // first paragraph of its cell/body
        }

        $start = $this->paragraphStartBefore(strlen($before));
        if ($start === null) {
            return $macroPos;
        }

        $paragraph = substr($before, $start);
        if (!$this->isBlankParagraph($paragraph)) {
            return $macroPos;
        }

        $this->tempDocumentMainPart = substr_replace($this->tempDocumentMainPart, '', $start, strlen($paragraph));

        return $macroPos - strlen($paragraph);
    }

    private function paragraphStartBefore(int $position): ?int
    {
        $head = substr($this->tempDocumentMainPart, 0, $position);
        $start = max((int) strrpos($head, '<w:p>'), (int) strrpos($head, '<w:p '));

        return str_starts_with(substr($head, $start, 5), '<w:p') ? $start : null;
    }

    /**
     * An empty spacer line: no text and nothing else that takes space or
     * carries layout (pictures, breaks, fields, section properties).
     */
    private function isBlankParagraph(string $paragraph): bool
    {
        if (substr_count($paragraph, '<w:p>') + substr_count($paragraph, '<w:p ') !== 1) {
            return false;
        }

        foreach (['<w:drawing', '<w:pict', '<w:object', '<w:sectPr', '<w:br', '<w:fldChar', '<w:fldSimple', '<mc:AlternateContent', '<w:txbxContent', '${'] as $marker) {
            if (str_contains($paragraph, $marker)) {
                return false;
            }
        }

        preg_match_all('/<w:t(?:\s[^>]*)?>([^<]*)<\/w:t>/', $paragraph, $texts);

        return trim(html_entity_decode(implode('', $texts[1]), ENT_QUOTES | ENT_XML1)) === '';
    }

    /**
     * Rebuilds PhpWord's inline VML picture as an anchored DrawingML picture
     * positioned relative to its character and line, without text wrapping.
     */
    private function floatingDrawing(string $pict, float $offsetTopPt, float $offsetLeftPt): ?string
    {
        if (
            !preg_match('/style="width:([\d.]+)px;height:([\d.]+)px"/', $pict, $size)
            || !preg_match('/<v:imagedata r:id="([^"]+)"/', $pict, $rel)
        ) {
            return null;
        }

        $cx = (int) round((float) $size[1] * self::EMU_PER_PX);
        $cy = (int) round((float) $size[2] * self::EMU_PER_PX);
        $x = (int) round($offsetLeftPt * self::EMU_PER_PT);
        $y = (int) round($offsetTopPt * self::EMU_PER_PT);
        $id = ++$this->floatingDrawingId;
        $rid = htmlspecialchars($rel[1], ENT_XML1);

        return '<w:drawing>'
            . '<wp:anchor xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"'
            . ' distT="0" distB="0" distL="0" distR="0" simplePos="0" relativeHeight="251659264"'
            . ' behindDoc="0" locked="0" layoutInCell="1" allowOverlap="1">'
            . '<wp:simplePos x="0" y="0"/>'
            . '<wp:positionH relativeFrom="character"><wp:posOffset>' . $x . '</wp:posOffset></wp:positionH>'
            . '<wp:positionV relativeFrom="line"><wp:posOffset>' . $y . '</wp:posOffset></wp:positionV>'
            . '<wp:extent cx="' . $cx . '" cy="' . $cy . '"/>'
            . '<wp:effectExtent l="0" t="0" r="0" b="0"/>'
            . '<wp:wrapNone/>'
            . '<wp:docPr id="' . $id . '" name="Paraf ' . $id . '"/>'
            . '<wp:cNvGraphicFramePr/>'
            . '<a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'
            . '<a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            . '<pic:pic xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            . '<pic:nvPicPr><pic:cNvPr id="' . $id . '" name="paraf"/><pic:cNvPicPr/></pic:nvPicPr>'
            . '<pic:blipFill><a:blip xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" r:embed="' . $rid . '"/>'
            . '<a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
            . '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm>'
            . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>'
            . '</pic:pic></a:graphicData></a:graphic>'
            . '</wp:anchor>'
            . '</w:drawing>';
    }
}
