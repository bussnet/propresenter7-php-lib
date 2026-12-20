<?php

declare(strict_types=1);

namespace ProPresenter\Parser\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ProPresenter\Parser\ProFileGenerator;
use ProPresenter\Parser\Slide;
use ProPresenter\Parser\TextElement;
use Rv\Data\UUID;

/**
 * The translation branch of ProFileGenerator honours three optional slideData
 * keys: `textBounds` (ORIGINAL box), `translationBounds` (TRANSLATION box) and
 * `translationTextStyle` (style for the TRANSLATION run only). Omitting a key
 * reproduces the historic fixed value byte-for-byte.
 */
final class ProFileGeneratorTranslationBoundsTest extends TestCase
{
    /**
     * Base64 of the two serialised Slide\Elements a translated slide produced
     * BEFORE the three keys existed, with the element UUIDs cleared (they are
     * random per generation). Generated from commit 22ea585 with the slideData
     * used by {@see translated_slide_without_new_keys_is_byte_identical}.
     */
    private const LEGACY_ORIGINAL_ELEMENT = 'CpkFCgASB09yZ2luYWwaKAoSCQAAAAAAwGJAEZhuEoPA4lhAEhIJAAAAAABQmUARg8DKoUXeZkApAAAAAAAA8D9CkgEIARIGCgASABoAEiEKCQkAAAAAAADwPxIJCQAAAAAAAPA/GgkJAAAAAAAA8D8SPAoSCQAAAAAAAPA/EQAAAAAAAPA/EhIJAAAAAAAA8D8RAAAAAAAA8D8aEgkAAAAAAADwPxEAAAAAAADwPxIhCgkRAAAAAAAA8D8SCREAAAAAAADwPxoJEQAAAAAAAPA/GgIIAUoWChQNuB4FPhU9Chc/HTMzcz8lAACAP1IfEQAAAAAAAAhAGhQNAACAPxUAAIA/HQAAgD8lAACAP1orEQAAAAAAsHNAGQAAAAAAABRAIQAAAAAAABRAKgUlAACAPzEAAAAAAADoP2IJEZqZmZmZmak/atICKs0Ce1xydGYxXGFuc2lcYW5zaWNwZzEyNTJcY29jb2FydGYyNzYxClxjb2NvYXRleHRzY2FsaW5nMFxjb2NvYXBsYXRmb3JtMHtcZm9udHRibFxmMFxmbmlsXGZjaGFyc2V0MCBIZWx2ZXRpY2FOZXVlO30Ke1xjb2xvcnRibDtccmVkMjU1XGdyZWVuMjU1XGJsdWUyNTU7XHJlZDI1NVxncmVlbjBcYmx1ZTA7fQp7XCpcZXhwYW5kZWRjb2xvcnRibDs7XGNzZ2VuZXJpY3JnYlxjMTAwMDAwXGMwXGMwO30KXGRlZnRhYjE2ODAKXHBhcmRccGFyZGVmdGFiMTY4MFxwYXJkaXJuYXR1cmFsXHFjXHBhcnRpZ2h0ZW5mYWN0b3IwCgpcZjBcZnMxMjAgXGNmMiBcQ29jb2FMaWdhdHVyZTAgT3JpZ2luYWx9MAEgA0oUEQAAAAAAAOA/GAEh845TdCSXrz8=';

    private const LEGACY_TRANSLATION_ELEMENT = 'CpgFCgASB0RldXRzY2gaKAoSCQAAAAAAwGJAES2yne+n8nJAEhIJAAAAAABQmUARN4lBYOV4XEApAAAAAAAA8D9CkgEIARIGCgASABoAEiEKCQkAAAAAAADwPxIJCQAAAAAAAPA/GgkJAAAAAAAA8D8SPAoSCQAAAAAAAPA/EQAAAAAAAPA/EhIJAAAAAAAA8D8RAAAAAAAA8D8aEgkAAAAAAADwPxEAAAAAAADwPxIhCgkRAAAAAAAA8D8SCREAAAAAAADwPxoJEQAAAAAAAPA/GgIIAUoWChQNuB4FPhU9Chc/HTMzcz8lAACAP1IfEQAAAAAAAAhAGhQNAACAPxUAAIA/HQAAgD8lAACAP1orEQAAAAAAsHNAGQAAAAAAABRAIQAAAAAAABRAKgUlAACAPzEAAAAAAADoP2IJEZqZmZmZmak/atECKswCe1xydGYxXGFuc2lcYW5zaWNwZzEyNTJcY29jb2FydGYyNzYxClxjb2NvYXRleHRzY2FsaW5nMFxjb2NvYXBsYXRmb3JtMHtcZm9udHRibFxmMFxmbmlsXGZjaGFyc2V0MCBIZWx2ZXRpY2FOZXVlO30Ke1xjb2xvcnRibDtccmVkMjU1XGdyZWVuMjU1XGJsdWUyNTU7XHJlZDI1NVxncmVlbjBcYmx1ZTA7fQp7XCpcZXhwYW5kZWRjb2xvcnRibDs7XGNzZ2VuZXJpY3JnYlxjMTAwMDAwXGMwXGMwO30KXGRlZnRhYjE2ODAKXHBhcmRccGFyZGVmdGFiMTY4MFxwYXJkaXJuYXR1cmFsXHFjXHBhcnRpZ2h0ZW5mYWN0b3IwCgpcZjBcZnMxMjAgXGNmMiBcQ29jb2FMaWdhdHVyZTAgRGV1dHNjaH0wASADShQRAAAAAAAA4D8YASHzjlN0JJevPw==';

    private function firstSlide(array $slideData): Slide
    {
        $song = ProFileGenerator::generate(
            'Translation Bounds Test',
            [
                [
                    'name' => 'V1',
                    'color' => [0, 0, 0, 1],
                    'slides' => [$slideData],
                ],
            ],
            [
                ['name' => 'normal', 'groupNames' => ['V1']],
            ],
        );

        return new Slide($song->getPresentation()->getCues()[0]);
    }

    private function originalElement(Slide $slide): TextElement
    {
        return $slide->getTextElements()[0];
    }

    private function translationElement(Slide $slide): TextElement
    {
        $translation = $slide->getTranslation();
        $this->assertNotNull($translation, 'Slide has no translation element.');

        return $translation;
    }

    #[Test]
    public function translated_slide_without_new_keys_keeps_the_fixed_two_line_layout(): void
    {
        $slide = $this->firstSlide(['text' => 'Original', 'translation' => 'Deutsch']);

        $this->assertSame(
            ['x' => 150.0, 'y' => 99.543, 'width' => 1620.0, 'height' => 182.946],
            $this->originalElement($slide)->getBounds(),
        );
        $this->assertSame(
            ['x' => 150.0, 'y' => 303.166, 'width' => 1620.0, 'height' => 113.889],
            $this->translationElement($slide)->getBounds(),
        );
    }

    #[Test]
    public function translated_slide_without_new_keys_is_byte_identical(): void
    {
        $song = ProFileGenerator::generate(
            'T',
            [
                [
                    'name' => 'V1',
                    'color' => [0, 0, 0, 1],
                    'slides' => [[
                        'text' => 'Original',
                        'translation' => 'Deutsch',
                        'textStyle' => ['color' => [255, 0, 0], 'fontSize' => 60],
                    ]],
                ],
            ],
            [
                ['name' => 'normal', 'groupNames' => ['V1']],
            ],
        );

        $elements = $song->getPresentation()->getCues()[0]
            ->getActions()[0]->getSlide()->getPresentation()->getBaseSlide()->getElements();

        $this->assertCount(2, $elements);

        // The element UUIDs are random per generation and are not part of what
        // this test pins down.
        foreach ($elements as $slideElement) {
            $slideElement->getElement()->setUuid(new UUID());
        }

        $this->assertSame(
            self::LEGACY_ORIGINAL_ELEMENT,
            base64_encode($elements[0]->serializeToString()),
        );
        $this->assertSame(
            self::LEGACY_TRANSLATION_ELEMENT,
            base64_encode($elements[1]->serializeToString()),
        );
    }

    #[Test]
    public function text_bounds_place_the_original_block_only(): void
    {
        $slide = $this->firstSlide([
            'text' => 'Original',
            'translation' => 'Deutsch',
            'textBounds' => ['x' => 60, 'y' => 40, 'width' => 900, 'height' => 200],
        ]);

        $this->assertSame(
            ['x' => 60.0, 'y' => 40.0, 'width' => 900.0, 'height' => 200.0],
            $this->originalElement($slide)->getBounds(),
        );
        $this->assertSame(
            ['x' => 150.0, 'y' => 303.166, 'width' => 1620.0, 'height' => 113.889],
            $this->translationElement($slide)->getBounds(),
        );
    }

    #[Test]
    public function translation_bounds_place_the_translation_block_only(): void
    {
        $slide = $this->firstSlide([
            'text' => 'Original',
            'translation' => 'Deutsch',
            'translationBounds' => ['x' => 200, 'y' => 700, 'width' => 1200, 'height' => 300],
        ]);

        $this->assertSame(
            ['x' => 150.0, 'y' => 99.543, 'width' => 1620.0, 'height' => 182.946],
            $this->originalElement($slide)->getBounds(),
        );
        $this->assertSame(
            ['x' => 200.0, 'y' => 700.0, 'width' => 1200.0, 'height' => 300.0],
            $this->translationElement($slide)->getBounds(),
        );
    }

    #[Test]
    public function partial_translation_bounds_fall_back_to_the_historic_values_per_key(): void
    {
        $slide = $this->firstSlide([
            'text' => 'Original',
            'translation' => 'Deutsch',
            'translationBounds' => ['y' => 900],
        ]);

        $this->assertSame(
            ['x' => 150.0, 'y' => 900.0, 'width' => 1620.0, 'height' => 113.889],
            $this->translationElement($slide)->getBounds(),
        );
    }

    #[Test]
    public function translation_text_style_applies_to_the_translation_run_only(): void
    {
        $slide = $this->firstSlide([
            'text' => 'Original',
            'translation' => 'Deutsch',
            'textStyle' => ['color' => [255, 0, 0], 'fontSize' => 60, 'align' => 'left'],
            'translationTextStyle' => ['color' => [0, 0, 255], 'fontSize' => 30, 'align' => 'right'],
        ]);

        $original = $this->originalElement($slide);
        $translation = $this->translationElement($slide);

        $this->assertSame([255, 0, 0], $original->getTextColor());
        $this->assertSame([0, 0, 255], $translation->getTextColor());

        $this->assertSame('left', $original->getAlign());
        $this->assertSame('right', $translation->getAlign());

        $this->assertStringContainsString('\fs120', $original->getRtfData());
        $this->assertStringContainsString('\fs60', $translation->getRtfData());
    }

    #[Test]
    public function translation_text_style_without_text_style_leaves_the_original_run_at_its_defaults(): void
    {
        $slide = $this->firstSlide([
            'text' => 'Original',
            'translation' => 'Deutsch',
            'translationTextStyle' => ['color' => [0, 255, 0], 'verticalAlign' => 'bottom'],
        ]);

        $original = $this->originalElement($slide);
        $translation = $this->translationElement($slide);

        $this->assertSame([255, 255, 255], $original->getTextColor());
        $this->assertSame([0, 255, 0], $translation->getTextColor());

        $this->assertSame('middle', $original->getVerticalAlign());
        $this->assertSame('bottom', $translation->getVerticalAlign());
    }

    #[Test]
    public function translation_inherits_the_shared_text_style_without_its_own(): void
    {
        $slide = $this->firstSlide([
            'text' => 'Original',
            'translation' => 'Deutsch',
            'textStyle' => ['color' => [255, 255, 0], 'align' => 'right'],
        ]);

        $translation = $this->translationElement($slide);

        $this->assertSame([255, 255, 0], $translation->getTextColor());
        $this->assertSame('right', $translation->getAlign());
    }
}
