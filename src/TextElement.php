<?php

declare(strict_types=1);

namespace ProPresenter\Parser;

use Rv\Data\Graphics\Element as GraphicsElement;
use Rv\Data\Graphics\Text;
use Rv\Data\Graphics\Text\VerticalAlignment;

/**
 * Read wrapper around a Graphics\Element that contains text.
 *
 * Provides clean OOP access to element name and RTF text data.
 * Wraps the protobuf Graphics\Element without modifying its structure.
 */
class TextElement
{
    public function __construct(
        private readonly GraphicsElement $element,
    ) {
    }

    /**
     * User-defined element name (e.g. "Orginal", "Deutsch").
     */
    public function getName(): string
    {
        return $this->element->getName();
    }

    /**
     * Bounds of this element as an ['x','y','width','height'] array, or null
     * when the element carries none. Works for every element of a slide, so a
     * translated slide can read back the ORIGINAL and the TRANSLATION box.
     *
     * @return array{x: float, y: float, width: float, height: float}|null
     */
    public function getBounds(): ?array
    {
        $bounds = $this->element->getBounds();

        if ($bounds === null) {
            return null;
        }

        return [
            'x' => $bounds->getOrigin()?->getX() ?? 0.0,
            'y' => $bounds->getOrigin()?->getY() ?? 0.0,
            'width' => $bounds->getSize()?->getWidth() ?? 0.0,
            'height' => $bounds->getSize()?->getHeight() ?? 0.0,
        ];
    }

    /**
     * Horizontal alignment ("left"|"center"|"right") of this element, read back
     * from its RTF paragraph control word, or null without RTF.
     */
    public function getAlign(): ?string
    {
        $rtf = $this->getRtfData();

        if ($rtf === '') {
            return null;
        }

        if (str_contains($rtf, '\ql')) {
            return 'left';
        }

        if (str_contains($rtf, '\qr')) {
            return 'right';
        }

        return 'center';
    }

    /**
     * Vertical alignment ("top"|"middle"|"bottom") of this element, or null when
     * it carries no text message.
     */
    public function getVerticalAlign(): ?string
    {
        if (! $this->element->hasText()) {
            return null;
        }

        return match ($this->element->getText()->getVerticalAlignment()) {
            VerticalAlignment::VERTICAL_ALIGNMENT_TOP => 'top',
            VerticalAlignment::VERTICAL_ALIGNMENT_BOTTOM => 'bottom',
            default => 'middle',
        };
    }

    /**
     * Whether this element contains text data.
     */
    public function hasText(): bool
    {
        return $this->element->hasText();
    }

    /**
     * Raw RTF data from the text field.
     */
    public function getRtfData(): string
    {
        if (! $this->element->hasText()) {
            return '';
        }

        return $this->element->getText()->getRtfData();
    }

    /**
     * Set RTF data on the underlying protobuf text field.
     * Creates the Text object if it doesn't exist.
     */
    public function setRtfData(string $rtfData): void
    {
        $text = $this->element->getText();
        if ($text === null) {
            $text = new Text();
            $this->element->setText($text);
        }

        $text->setRtfData($rtfData);
    }

    /**
     * Extract plain text from RTF using RtfExtractor.
     */
    public function getPlainText(): string
    {
        $rtf = $this->getRtfData();
        if ($rtf === '') {
            return '';
        }

        return RtfExtractor::toPlainText($rtf);
    }

    public function setPlainText(string $text): void
    {
        $rtf = $this->getRtfData();
        if ($rtf === '') {
            return;
        }

        $marker = '\\CocoaLigature0 ';
        $start = strrpos($rtf, $marker);
        if ($start === false) {
            return;
        }

        $textStart = $start + strlen($marker);
        $textEnd = strrpos($rtf, '}');
        if ($textEnd === false || $textEnd < $textStart) {
            return;
        }

        $encodedText = self::encodePlainTextForRtf($text);
        $updatedRtf = substr($rtf, 0, $textStart).$encodedText.substr($rtf, $textEnd);
        $this->setRtfData($updatedRtf);
    }

    /**
     * The text colour of this element as an [r, g, b] triple with 0..255
     * components, read from the second RTF colour table entry (the one the
     * body references via \cf2). Returns null when the element carries no RTF
     * or the colour table cannot be parsed.
     *
     * @return array{int, int, int}|null
     */
    public function getTextColor(): ?array
    {
        $rtf = $this->getRtfData();
        if ($rtf === '') {
            return null;
        }

        if (preg_match('/\{\\\\colortbl;(.*?)\}/s', $rtf, $tableMatch) !== 1) {
            return null;
        }

        $entries = array_values(array_filter(explode(';', $tableMatch[1]), static fn (string $entry): bool => trim($entry) !== ''));

        // Entry 0 is \cf1, entry 1 is \cf2 — the one the body uses.
        $entry = $entries[1] ?? null;
        if ($entry === null) {
            return null;
        }

        if (preg_match('/\\\\red(\d+)\\\\green(\d+)\\\\blue(\d+)/', $entry, $colorMatch) !== 1) {
            return null;
        }

        return [(int) $colorMatch[1], (int) $colorMatch[2], (int) $colorMatch[3]];
    }

    /**
     * The text outline (Kontur) of this element, or null when the element
     * carries none.
     *
     * Read from the proto text attributes when present (colour as 0..255
     * components, width in points), otherwise parsed back from the RTF stroke
     * traits `\strokewidthN \strokecN` and the referenced colour table entry.
     *
     * @return array{color: array{int, int, int}, width: float}|null
     */
    public function getOutline(): ?array
    {
        $attributes = $this->element->hasText() ? $this->element->getText()->getAttributes() : null;

        if ($attributes !== null && $attributes->getStrokeWidth() != 0.0) {
            $color = $attributes->getStrokeColor();

            return [
                'color' => $color === null
                    ? [0, 0, 0]
                    : [
                        (int) round($color->getRed() * 255),
                        (int) round($color->getGreen() * 255),
                        (int) round($color->getBlue() * 255),
                    ],
                'width' => abs((float) $attributes->getStrokeWidth()),
            ];
        }

        return $this->outlineFromRtf();
    }

    /**
     * Parse the outline back out of the RTF stroke traits.
     *
     * `\strokewidth` is stored in RTF stroke units (20 per point) and is
     * negative for "outline AND fill"; `\strokecN` is a 1-based colour table
     * index.
     *
     * @return array{color: array{int, int, int}, width: float}|null
     */
    private function outlineFromRtf(): ?array
    {
        $rtf = $this->getRtfData();
        if ($rtf === '') {
            return null;
        }

        if (preg_match('/\\\\strokewidth(-?\d+)/', $rtf, $widthMatch) !== 1) {
            return null;
        }

        $width = abs((int) $widthMatch[1]) / 20.0;
        if ($width === 0.0) {
            return null;
        }

        $colorIndex = preg_match('/\\\\strokec(\d+)/', $rtf, $indexMatch) === 1
            ? (int) $indexMatch[1]
            : 0;

        return [
            'color' => $this->colorTableEntry($colorIndex) ?? [0, 0, 0],
            'width' => $width,
        ];
    }

    /**
     * Read a 1-based `\colortbl` entry as an [r, g, b] triple with 0..255
     * components. Index 1 is the first entry, i.e. the one `\cf1` references.
     *
     * @return array{int, int, int}|null
     */
    private function colorTableEntry(int $index): ?array
    {
        if ($index < 1) {
            return null;
        }

        $rtf = $this->getRtfData();

        if (preg_match('/\{\\\\colortbl;(.*?)\}/s', $rtf, $tableMatch) !== 1) {
            return null;
        }

        $entries = array_values(array_filter(
            explode(';', $tableMatch[1]),
            static fn (string $entry): bool => trim($entry) !== '',
        ));

        $entry = $entries[$index - 1] ?? null;
        if ($entry === null) {
            return null;
        }

        if (preg_match('/\\\\red(\d+)\\\\green(\d+)\\\\blue(\d+)/', $entry, $colorMatch) !== 1) {
            return null;
        }

        return [(int) $colorMatch[1], (int) $colorMatch[2], (int) $colorMatch[3]];
    }

    /**
     * Access the underlying protobuf Graphics\Element.
     */
    public function getGraphicsElement(): GraphicsElement
    {
        return $this->element;
    }

    /**
     * Escape plain UTF-8 text for an `\ansicpg1252` RTF body.
     *
     * Delegates to {@see RtfEncoder}: raw UTF-8 bytes in an `\ansicpg1252`
     * document are decoded as Windows-1252 by ProPresenter, which turns `’`
     * into `â€™`. Every non-ASCII character must be escaped instead.
     */
    private static function encodePlainTextForRtf(string $text): string
    {
        return RtfEncoder::encode($text);
    }
}
