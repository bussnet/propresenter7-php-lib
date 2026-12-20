<?php

declare(strict_types=1);

namespace ProPresenter\Parser;

use Rv\Data\Action;
use Rv\Data\Action\ActionType;
use Rv\Data\Action\LayerType;
use Rv\Data\Action\MacroType;
use Rv\Data\Action\MediaType;
use Rv\Data\Action\MediaType\Audio;
use Rv\Data\Action\SlideType;
use Rv\Data\AlphaType;
use Rv\Data\ApplicationInfo;
use Rv\Data\ApplicationInfo\Application;
use Rv\Data\ApplicationInfo\Platform;
use Rv\Data\Background;
use Rv\Data\Clock\Format as ClockFormat;
use Rv\Data\CollectionElementType;
use Rv\Data\Color;
use Rv\Data\Cue;
use Rv\Data\Cue\CompletionActionType;
use Rv\Data\Cue\CompletionTargetType;
use Rv\Data\Effect;
use Rv\Data\FileProperties;
use Rv\Data\Graphics\EdgeInsets;
use Rv\Data\Graphics\Element as GraphicsElement;
use Rv\Data\Graphics\Feather;
use Rv\Data\Graphics\Feather\Style as FeatherStyle;
use Rv\Data\Graphics\Fill;
use Rv\Data\Graphics\Path;
use Rv\Data\Graphics\Path\BezierPoint;
use Rv\Data\Graphics\Path\Shape;
use Rv\Data\Graphics\Path\Shape\Type as ShapeType;
use Rv\Data\Graphics\Point;
use Rv\Data\Graphics\Rect;
use Rv\Data\Graphics\Shadow;
use Rv\Data\Graphics\Shadow\Style as ShadowStyle;
use Rv\Data\Graphics\Size;
use Rv\Data\Graphics\Stroke;
use Rv\Data\Graphics\Stroke\Style as StrokeStyle;
use Rv\Data\Graphics\Text;
use Rv\Data\Graphics\Text\Attributes as TextAttributes;
use Rv\Data\Graphics\Text\VerticalAlignment;
use Rv\Data\Group;
use Rv\Data\HotKey;
use Rv\Data\Media;
use Rv\Data\Media\DrawingProperties;
use Rv\Data\Media\ImageTypeProperties;
use Rv\Data\Media\Metadata;
use Rv\Data\Media\ScaleBehavior;
use Rv\Data\Presentation;
use Rv\Data\Presentation\Arrangement;
use Rv\Data\Presentation\CCLI;
use Rv\Data\Presentation\CueGroup;
use Rv\Data\Presentation\Timeline;
use Rv\Data\PresentationSlide;
use Rv\Data\Slide;
use Rv\Data\Slide\Element as SlideElement;
use Rv\Data\Slide\Element\DataLink;
use Rv\Data\Slide\Element\DataLink\ClockText;
use Rv\Data\Slide\Element\DataLink\TimerText;
use Rv\Data\Slide\Element\DataLink\VisibilityLink;
use Rv\Data\Slide\Element\DataLink\VisibilityLink\Condition as VisibilityCondition;
use Rv\Data\Slide\Element\DataLink\VisibilityLink\Condition\TimerVisibility;
use Rv\Data\Slide\Element\DataLink\VisibilityLink\Condition\TimerVisibility\TimerVisibilityCriterion;
use Rv\Data\Slide\Element\DataLink\VisibilityLink\VisibilityCriterion;
use Rv\Data\Slide\Element\TextScroller;
use Rv\Data\Timer\Format as TimerFormat;
use Rv\Data\Timer\Format\Style as TimerFormatStyle;
use Rv\Data\Transition;
use Rv\Data\URL;
use Rv\Data\URL\LocalRelativePath;
use Rv\Data\URL\Platform as UrlPlatform;
use Rv\Data\UUID;
use Rv\Data\Version;

final class ProFileGenerator
{
    /**
     * RTF body template token every real ProPresenter file carries in
     * TimerText::timer_format_string. It is NOT a time format pattern.
     */
    public const TIMER_FORMAT_STRING = '${timer}';

    /**
     * RTF body template token every real ProPresenter file carries in
     * ClockText::clock_format_string. It is NOT a time format pattern.
     */
    public const CLOCK_FORMAT_STRING = '${clock}';

    /**
     * Historic RTF defaults. Changing them changes the bytes of every file that
     * is generated without an explicit style.
     */
    private const DEFAULT_FONT_NAME = 'HelveticaNeue';

    /** Main text run of a plain slide: `\fs84` = 42pt. */
    private const DEFAULT_TEXT_FONT_SIZE = 84;

    /** Subtitle run of a plain slide: `\fs50` = 25pt. */
    private const DEFAULT_SUBTITLE_FONT_SIZE = 50;

    /** Data-linked (clock/timer) elements historically default to 42pt. */
    private const DEFAULT_STYLED_FONT_SIZE = 84;

    /**
     * Default text outline (Kontur) width in points. Matches the
     * `\strokewidth-40` real ProPresenter files carry for a 2pt outline.
     */
    private const DEFAULT_OUTLINE_WIDTH = 2.0;

    public static function generate(
        string $name,
        array $groups,
        array $arrangements,
        array $ccli = [],
        array $options = [],
    ): Song {
        $presentation = new Presentation();
        $presentation->setApplicationInfo(self::buildApplicationInfo());
        $presentation->setUuid(self::newUuid());
        $presentation->setName($name);

        $cueGroups = [];
        $cues = [];
        $groupUuidsByName = [];

        foreach ($groups as $groupData) {
            $groupUuid = self::newUuidString();
            $groupUuidsByName[$groupData['name']] = $groupUuid;

            $group = new Group();
            $group->setUuid(self::uuidFromString($groupUuid));
            $group->setName($groupData['name']);
            $group->setColor(self::colorFromArray($groupData['color']));
            $group->setHotKey(new HotKey());

            $cueIdentifiers = [];
            foreach ($groupData['slides'] as $slideData) {
                $cueUuid = self::newUuidString();
                $cueIdentifiers[] = self::uuidFromString($cueUuid);
                $cues[] = self::buildCue($cueUuid, $slideData);
            }

            $cueGroup = new CueGroup();
            $cueGroup->setGroup($group);
            $cueGroup->setCueIdentifiers($cueIdentifiers);
            $cueGroups[] = $cueGroup;
        }

        $presentation->setCues($cues);
        $presentation->setCueGroups($cueGroups);

        $arrangementProtos = [];
        foreach ($arrangements as $arrangementData) {
            $arrangement = new Arrangement();
            $arrangement->setUuid(self::newUuid());
            $arrangement->setName($arrangementData['name']);

            $groupIdentifiers = [];
            foreach ($arrangementData['groupNames'] as $groupName) {
                if (! isset($groupUuidsByName[$groupName])) {
                    continue;
                }

                $groupIdentifiers[] = self::uuidFromString($groupUuidsByName[$groupName]);
            }

            $arrangement->setGroupIdentifiers($groupIdentifiers);
            $arrangementProtos[] = $arrangement;
        }

        $presentation->setArrangements($arrangementProtos);

        $selectedArrangement = null;
        foreach ($arrangementProtos as $arr) {
            if (strtolower($arr->getName()) === 'normal') {
                $selectedArrangement = $arr;
                break;
            }
        }
        $selectedArrangement = $selectedArrangement ?? ($arrangementProtos[0] ?? null);
        if ($selectedArrangement) {
            $presentation->setSelectedArrangement($selectedArrangement->getUuid());
        }

        $presentation->setBackground(self::buildPresentationBackground());
        $presentation->setChordChart(self::buildChordChartUrl());
        $presentation->setTimeline(self::buildTimeline());

        self::applyCcliMetadata($presentation, $ccli);

        if (($options['transition'] ?? null) === 'dissolve') {
            $presentation->setTransition(self::buildDissolveTransition((float) ($options['transitionDuration'] ?? 1.0)));
        }

        return new Song($presentation);
    }

    public static function generateAndWrite(
        string $filePath,
        string $name,
        array $groups,
        array $arrangements,
        array $ccli = [],
        array $options = [],
    ): Song {
        $song = self::generate($name, $groups, $arrangements, $ccli, $options);
        ProFileWriter::write($song, $filePath);

        return $song;
    }

    private static function buildApplicationInfo(): ApplicationInfo
    {
        $platformVersion = new Version();
        $platformVersion->setMajorVersion(14);
        $platformVersion->setMinorVersion(8);
        $platformVersion->setPatchVersion(3);

        $applicationVersion = new Version();
        $applicationVersion->setMajorVersion(20);
        $applicationVersion->setBuild('335544354');

        $applicationInfo = new ApplicationInfo();
        $applicationInfo->setPlatform(Platform::PLATFORM_MACOS);
        $applicationInfo->setApplication(Application::APPLICATION_PROPRESENTER);
        $applicationInfo->setPlatformVersion($platformVersion);
        $applicationInfo->setApplicationVersion($applicationVersion);

        return $applicationInfo;
    }

    /**
     * Build one cue (slide) from a slideData array. All keys are optional.
     *
     * Recognised keys: 'text', 'translation', 'subtitle', 'textBounds',
     * 'textStyle', 'translationBounds', 'translationTextStyle', 'imageOnly',
     * 'image', 'background', 'media', 'format', 'mediaWidth', 'mediaHeight',
     * 'bundleRelative', 'clock', 'timer', 'macro', 'label', 'completion'.
     *
     * On a slide WITHOUT 'translation', 'textBounds' places the single text
     * element. On a slide WITH 'translation' two elements are emitted and
     * 'textBounds' places the ORIGINAL one, 'translationBounds' the TRANSLATION
     * one, and 'translationTextStyle' replaces 'textStyle' for the TRANSLATION
     * run only. Every one of the three is optional: a missing key keeps the
     * historic fixed value, so existing output stays byte-identical.
     *
     * @param  array<string, mixed>  $slideData
     */
    private static function buildCue(string $cueUuid, array $slideData): Cue
    {
        $elements = [];
        $imageOnly = ($slideData['imageOnly'] ?? false) === true;

        // ProPresenter paints the element stack front-to-back: the LOWEST index
        // is the FRONTMOST layer, the HIGHEST index is the BACKMOST layer. The
        // image element is therefore appended LAST so text/clock/timer elements
        // (emitted before it) render on top of it.
        $imageElement = isset($slideData['image']) && is_array($slideData['image'])
            ? self::buildImageElement($slideData['image'])
            : null;

        if (! $imageOnly && isset($slideData['text'])) {
            $hasTranslation = isset($slideData['translation']) && $slideData['translation'] !== null;
            $textStyle = is_array($slideData['textStyle'] ?? null) ? $slideData['textStyle'] : [];

            if ($hasTranslation) {
                // Optional per-slide placement and styling. Without the keys the
                // ORIGINAL run keeps 150/99.543 1620x182.946, the TRANSLATION run
                // keeps 150/303.166 1620x113.889 and both share $textStyle, so
                // existing output stays byte-identical.
                $originalBounds = self::rectFromBounds(
                    is_array($slideData['textBounds'] ?? null) ? $slideData['textBounds'] : [],
                    150,
                    99.543,
                    1620,
                    182.946,
                );
                $translationBounds = self::rectFromBounds(
                    is_array($slideData['translationBounds'] ?? null) ? $slideData['translationBounds'] : [],
                    150,
                    303.166,
                    1620,
                    113.889,
                );
                $translationTextStyle = is_array($slideData['translationTextStyle'] ?? null)
                    ? $slideData['translationTextStyle']
                    : $textStyle;

                $elements[] = self::buildSlideElement(
                    'Orginal',
                    (string) $slideData['text'],
                    $originalBounds,
                    null,
                    $textStyle,
                );
                $elements[] = self::buildSlideElement(
                    'Deutsch',
                    (string) $slideData['translation'],
                    $translationBounds,
                    null,
                    $translationTextStyle,
                );
            } else {
                $subtitle = isset($slideData['subtitle']) && $slideData['subtitle'] !== null
                    ? (string) $slideData['subtitle']
                    : null;

                // Optional explicit placement/alignment for the text element.
                // Without them the element keeps the historic full-canvas bounds
                // and centred alignment, so existing output stays byte-identical.
                $textBounds = is_array($slideData['textBounds'] ?? null)
                    ? self::rectFromBounds($slideData['textBounds'], 150, 100, 1620, 880)
                    : null;

                $elements[] = self::buildSlideElement(
                    'Orginal',
                    (string) $slideData['text'],
                    $textBounds,
                    $subtitle,
                    $textStyle,
                );
            }
        }

        if (isset($slideData['clock']) && is_array($slideData['clock'])) {
            $elements[] = self::buildClockElement($slideData['clock']);
        }

        if (isset($slideData['timer']) && is_array($slideData['timer'])) {
            $elements[] = self::buildTimerElement($slideData['timer']);
        }

        // Appended last => highest index => backmost layer.
        if ($imageElement !== null) {
            $elements[] = $imageElement;
        }

        $slide = new Slide();
        $slide->setUuid(self::newUuid());
        $slide->setElements($elements);

        // Set slide size to 1920x1080
        $slideSize = new Size();
        $slideSize->setWidth(1920);
        $slideSize->setHeight(1080);
        $slide->setSize($slideSize);

        $presentationSlide = new PresentationSlide();
        $presentationSlide->setBaseSlide($slide);
        $presentationSlide->setChordChart(self::buildChordChartUrl());

        $slideType = new SlideType();
        $slideType->setPresentation($presentationSlide);

        $actions = [self::buildSlideAction($slideType)];

        if (isset($slideData['background']) && is_array($slideData['background'])) {
            $actions[] = self::buildBackgroundMediaAction($slideData['background']);
        }

        if (isset($slideData['media'])) {
            // Derive name from label OR filename without extension
            $mediaName = $slideData['label'] ?? null;
            if ($mediaName === null) {
                $basename = basename((string) $slideData['media']);
                // Strip query string and fragment
                $basename = strtok($basename, '?#') ?: $basename;
                // Remove extension
                $dotPos = strrpos($basename, '.');
                $mediaName = $dotPos !== false ? substr($basename, 0, $dotPos) : $basename;
            }

            $actions[] = self::buildMediaAction(
                (string) $slideData['media'],
                (string) ($slideData['format'] ?? 'JPG'),
                $mediaName,
                (int) ($slideData['mediaWidth'] ?? 0),
                (int) ($slideData['mediaHeight'] ?? 0),
                (bool) ($slideData['bundleRelative'] ?? false),
            );
        }

        if (isset($slideData['macro']) && is_array($slideData['macro'])) {
            $actions[] = self::buildMacroAction($slideData['macro']);
        }

        $cue = new Cue();
        $cue->setUuid(self::uuidFromString($cueUuid));
        $cue->setActions($actions);
        $cue->setIsEnabled(true);
        $cue->setHotKey(new HotKey());
        if (isset($slideData['label'])) {
            $cue->setName((string) $slideData['label']);
        }

        if (isset($slideData['completion']) && is_array($slideData['completion'])) {
            $c = $slideData['completion'];
            $cue->setCompletionActionType(CompletionActionType::COMPLETION_ACTION_TYPE_AFTER_TIME);
            $cue->setCompletionTime((float) ($c['time'] ?? 0.0));
            $target = (($c['target'] ?? 'next') === 'first')
                ? CompletionTargetType::COMPLETION_TARGET_TYPE_FIRST
                : CompletionTargetType::COMPLETION_TARGET_TYPE_NEXT;
            $cue->setCompletionTargetType($target);
        }

        return $cue;
    }

    private static function buildSlideAction(SlideType $slideType): Action
    {
        $action = new Action();
        $action->setUuid(self::newUuid());
        $action->setType(ActionType::ACTION_TYPE_PRESENTATION_SLIDE);
        $action->setSlide($slideType);
        $action->setIsEnabled(true);

        return $action;
    }

    private static function buildMacroAction(array $macroData): Action
    {
        $parentCollection = new CollectionElementType();
        $parentCollection->setParameterName((string) ($macroData['collectionName'] ?? '--MAIN--'));
        $parentCollection->setParameterUuid(self::uuidFromString((string) ($macroData['collectionUuid'] ?? '')));

        $identification = new CollectionElementType();
        $identification->setParameterName((string) ($macroData['name'] ?? ''));
        $identification->setParameterUuid(self::uuidFromString((string) ($macroData['uuid'] ?? '')));
        $identification->setParentCollection($parentCollection);

        $macroType = new MacroType();
        $macroType->setIdentification($identification);

        $action = new Action();
        $action->setUuid(self::newUuid());
        $action->setType(ActionType::ACTION_TYPE_MACRO);
        $action->setMacro($macroType);
        $action->setIsEnabled(true);

        return $action;
    }

    private static function buildBackgroundMediaAction(array $backgroundData): Action
    {
        return self::buildMediaAction(
            (string) ($backgroundData['path'] ?? ''),
            (string) ($backgroundData['format'] ?? 'JPG'),
            null,
            (int) ($backgroundData['width'] ?? 1920),
            (int) ($backgroundData['height'] ?? 1080),
            (bool) ($backgroundData['bundleRelative'] ?? false),
            LayerType::LAYER_TYPE_BACKGROUND,
        );
    }

    private static function buildMediaAction(
        string $absoluteUrl,
        string $format,
        ?string $name = null,
        int $imageWidth = 0,
        int $imageHeight = 0,
        bool $bundleRelative = false,
        int $layerType = LayerType::LAYER_TYPE_FOREGROUND,
    ): Action {
        if ($bundleRelative) {
            $filename = basename($absoluteUrl);
            $url = self::buildBundleRelativeUrl($filename);
            $fileLocalUrl = self::buildBundleRelativeUrl($filename);
        } else {
            $url = new URL();
            $url->setAbsoluteString($absoluteUrl);
            $url->setLocal(self::buildLocalRelativePath($absoluteUrl));
            $url->setPlatform(UrlPlatform::PLATFORM_MACOS);

            $fileLocalUrl = new URL();
            $fileLocalUrl->setAbsoluteString($absoluteUrl);
            $fileLocalUrl->setLocal(self::buildLocalRelativePath($absoluteUrl));
            $fileLocalUrl->setPlatform(UrlPlatform::PLATFORM_MACOS);
        }

        $metadata = new Metadata();
        $metadata->setFormat($format);

        $naturalSize = new Size();
        $naturalSize->setWidth($imageWidth);
        $naturalSize->setHeight($imageHeight);

        $customBoundsOrigin = new Point();
        $customBoundsSize = new Size();
        $customImageBounds = new Rect();
        $customImageBounds->setOrigin($customBoundsOrigin);
        $customImageBounds->setSize($customBoundsSize);

        $cropInsets = new EdgeInsets();

        $drawing = new DrawingProperties();
        $drawing->setNaturalSize($naturalSize);
        $drawing->setCustomImageBounds($customImageBounds);
        $drawing->setCropInsets($cropInsets);
        $drawing->setAlphaType(AlphaType::ALPHA_TYPE_STRAIGHT);

        $fileProperties = new FileProperties();
        $fileProperties->setLocalUrl($fileLocalUrl);

        $imageTypeProperties = new ImageTypeProperties();
        $imageTypeProperties->setDrawing($drawing);
        $imageTypeProperties->setFile($fileProperties);

        $mediaElement = new Media();
        $mediaElement->setUuid(self::newUuid());
        $mediaElement->setUrl($url);
        $mediaElement->setMetadata($metadata);
        $mediaElement->setImage($imageTypeProperties);

        $mediaType = new MediaType();
        $mediaType->setLayerType($layerType);
        $mediaType->setElement($mediaElement);
        $mediaType->setAudio(new Audio());

        $action = new Action();
        $action->setUuid(self::newUuid());
        $action->setType(ActionType::ACTION_TYPE_MEDIA);
        $action->setMedia($mediaType);
        $action->setIsEnabled(true);

        if ($name !== null) {
            $action->setName($name);
        }

        return $action;
    }

    private static function buildBundleRelativeUrl(string $filename): URL
    {
        $local = new LocalRelativePath();
        $local->setRoot(LocalRelativePath\Root::ROOT_CURRENT_RESOURCE);
        $local->setPath($filename);

        $url = new URL();
        $url->setAbsoluteString($filename);
        $url->setLocal($local);
        $url->setPlatform(UrlPlatform::PLATFORM_MACOS);

        return $url;
    }

    /**
     * @param  array<string, mixed>  $style  Optional ['align' => left|center|right,
     *                                       'verticalAlign' => top|middle|bottom,
     *                                       'color' => …, 'fontName' => string,
     *                                       'fontSize' => pt, 'subtitleFontSize' => pt,
     *                                       'bold'|'italic'|'underline' => bool].
     *                                       An empty array keeps the historic centred
     *                                       treatment and produces byte-identical RTF.
     */
    private static function buildSlideElement(
        string $name,
        string $text,
        ?Rect $bounds = null,
        ?string $subtitle = null,
        array $style = [],
    ): SlideElement {
        $graphicsElement = new GraphicsElement();
        $graphicsElement->setUuid(self::newUuid());
        $graphicsElement->setName($name);
        $graphicsElement->setBounds($bounds ?? self::buildBounds());
        $graphicsElement->setOpacity(1.0);
        $graphicsElement->setPath(self::buildPath());
        $graphicsElement->setFill(self::buildFill());
        $graphicsElement->setStroke(self::buildStroke());
        $graphicsElement->setShadow(self::buildShadow());
        $graphicsElement->setFeather(self::buildFeather());

        $graphicsText = new Text();
        $graphicsText->setRtfData(self::buildRtf(
            $text,
            $subtitle,
            self::rtfAlignToken($style['align'] ?? null),
            $style['color'] ?? null,
            $style,
        ));
        $graphicsText->setVerticalAlignment(self::verticalAlignmentFromStyle($style));
        self::applyTextAttributes($graphicsText, $style);
        $graphicsElement->setText($graphicsText);

        $slideElement = new SlideElement();
        $slideElement->setElement($graphicsElement);
        $slideElement->setInfo(3);
        $slideElement->setTextScroller(self::buildTextScroller());

        return $slideElement;
    }

    /**
     * Attach the proto-level text attributes (currently the outline stroke) when
     * the style requests them. A style without an outline leaves the Text
     * message untouched, so existing output stays byte-identical.
     *
     * @param  array<string, mixed>  $style
     */
    private static function applyTextAttributes(Text $graphicsText, array $style): void
    {
        $attributes = self::buildTextAttributes($style);

        if ($attributes !== null) {
            $graphicsText->setAttributes($attributes);
        }
    }

    /**
     * Build a live wall-clock element. The Graphics\Element carries the bounds
     * and RTF styling (font/size/color); the DataLink overrides the rendered
     * content with a live clock value at presentation time.
     */
    private static function buildClockElement(array $clockData): SlideElement
    {
        $bounds = is_array($clockData['bounds'] ?? null) ? $clockData['bounds'] : [];

        $origin = new Point();
        $origin->setX((float) ($bounds['x'] ?? 60));
        $origin->setY((float) ($bounds['y'] ?? 40));

        $size = new Size();
        $size->setWidth((float) ($bounds['width'] ?? 600));
        $size->setHeight((float) ($bounds['height'] ?? 200));

        $rect = new Rect();
        $rect->setOrigin($origin);
        $rect->setSize($size);

        $graphicsElement = new GraphicsElement();
        $graphicsElement->setUuid(self::newUuid());
        $graphicsElement->setName('Clock');
        $graphicsElement->setBounds($rect);
        $graphicsElement->setOpacity(1.0);
        $graphicsElement->setPath(self::buildPath());
        $graphicsElement->setFill(self::buildFill());
        $graphicsElement->setStroke(self::buildStroke());
        $graphicsElement->setShadow(self::buildShadow());
        $graphicsElement->setFeather(self::buildFeather());

        $style = is_array($clockData['style'] ?? null) ? $clockData['style'] : [];

        $clockFormatString = (string) ($clockData['format'] ?? 'HH:mm');

        // Static editor placeholder only — never the format pattern.
        $placeholder = (string) ($clockData['text'] ?? self::timerPlaceholderText($clockFormatString));
        if ($placeholder === $clockFormatString) {
            $placeholder = self::timerPlaceholderText($clockFormatString);
        }

        $graphicsText = new Text();
        $graphicsText->setRtfData(self::buildStyledRtf($placeholder, $style));
        $graphicsText->setVerticalAlignment(self::verticalAlignmentFromStyle($style));
        self::applyTextAttributes($graphicsText, $style);
        $graphicsElement->setText($graphicsText);

        $clockFormat = new ClockFormat();
        $clockFormat->setMilitaryTimeEnabled((bool) ($clockData['military24'] ?? true));

        $clockText = new ClockText();
        // Real ProPresenter files carry the verbatim token `${clock}` here: this
        // field is the RTF body template, NOT a time format pattern.
        $clockText->setClockFormatString(self::CLOCK_FORMAT_STRING);
        $clockText->setFormat($clockFormat);

        $dataLink = new DataLink();
        $dataLink->setClockText($clockText);

        $slideElement = new SlideElement();
        $slideElement->setElement($graphicsElement);
        $slideElement->setInfo(3);
        $slideElement->setTextScroller(self::buildTextScroller());
        $slideElement->setDataLinks([$dataLink]);

        return $slideElement;
    }

    /**
     * Build a live timer/countdown element. The Graphics\Element carries the
     * bounds and RTF styling (font/size/color/alignment); the DataLink binds the
     * element to a ProPresenter timer so the rendered content is driven live.
     *
     * Supported keys:
     *  - timerUuid   string  UUID of the timer in the ProPresenter Timers library
     *  - timerName   string  Timer name (fallback lookup when the UUID is unknown)
     *  - format      string  Format string, e.g. "mm:ss" (alias: formatString)
     *  - text        string  Placeholder text rendered in the editor
     *  - bounds      array   ['x','y','width','height']
     *  - style       array   ['fontName','fontSize','bold','color'=>[r,g,b],'align','verticalAlign']
     *  - visibleWhen string  Optional visibility condition bound to the same
     *                        timer: 'hasTimeRemaining' | 'hasExpired' |
     *                        'isRunning' | 'notRunning'. Emitted as an
     *                        additional VisibilityLink DataLink so ProPresenter
     *                        hides the element once the condition no longer holds.
     */
    private static function buildTimerElement(array $timerData): SlideElement
    {
        $bounds = is_array($timerData['bounds'] ?? null) ? $timerData['bounds'] : [];

        $origin = new Point();
        $origin->setX((float) ($bounds['x'] ?? 60));
        $origin->setY((float) ($bounds['y'] ?? 40));

        $size = new Size();
        $size->setWidth((float) ($bounds['width'] ?? 1800));
        $size->setHeight((float) ($bounds['height'] ?? 1000));

        $rect = new Rect();
        $rect->setOrigin($origin);
        $rect->setSize($size);

        $graphicsElement = new GraphicsElement();
        $graphicsElement->setUuid(self::newUuid());
        $graphicsElement->setName((string) ($timerData['name'] ?? 'Timer'));
        $graphicsElement->setBounds($rect);
        $graphicsElement->setOpacity(1.0);
        $graphicsElement->setPath(self::buildPath());
        $graphicsElement->setFill(self::buildFill());
        $graphicsElement->setStroke(self::buildStroke());
        $graphicsElement->setShadow(self::buildShadow());
        $graphicsElement->setFeather(self::buildFeather());

        $style = is_array($timerData['style'] ?? null) ? $timerData['style'] : [];

        $formatString = (string) ($timerData['format'] ?? $timerData['formatString'] ?? 'mm:ss');

        // The RTF body is a STATIC placeholder shown in the editor only; the live
        // value is driven by the DataLink. It must never carry the format pattern
        // itself, otherwise ProPresenter renders that pattern verbatim.
        $placeholder = (string) ($timerData['text'] ?? self::timerPlaceholderText($formatString));
        if ($placeholder === $formatString) {
            $placeholder = self::timerPlaceholderText($formatString);
        }

        $graphicsText = new Text();
        $graphicsText->setRtfData(self::buildStyledRtf($placeholder, $style));
        $graphicsText->setVerticalAlignment(self::verticalAlignmentFromStyle($style));
        self::applyTextAttributes($graphicsText, $style);
        $graphicsElement->setText($graphicsText);

        $timerText = new TimerText();
        // Real ProPresenter files carry the verbatim token `${timer}` here: this
        // field is the RTF body template, NOT a time format pattern.
        $timerText->setTimerFormatString(self::TIMER_FORMAT_STRING);
        $timerText->setTimerName((string) ($timerData['timerName'] ?? ''));
        $timerText->setTimerFormat(self::buildTimerFormat($formatString, $timerData));

        $timerUuid = isset($timerData['timerUuid']) ? (string) $timerData['timerUuid'] : '';
        if ($timerUuid !== '') {
            $timerText->setTimerUuid(self::uuidFromString($timerUuid));
        }

        $dataLink = new DataLink();
        $dataLink->setTimerText($timerText);

        $dataLinks = [$dataLink];

        $visibilityLink = self::buildTimerVisibilityLink($timerData);
        if ($visibilityLink !== null) {
            $visibilityDataLink = new DataLink();
            $visibilityDataLink->setVisibilityLink($visibilityLink);
            $dataLinks[] = $visibilityDataLink;
        }

        $slideElement = new SlideElement();
        $slideElement->setElement($graphicsElement);
        $slideElement->setInfo(3);
        $slideElement->setTextScroller(self::buildTextScroller());
        $slideElement->setDataLinks($dataLinks);

        return $slideElement;
    }

    /**
     * Build the optional VisibilityLink that binds an element's visibility to the
     * state of the SAME timer, e.g. "only show while time is remaining". Returns
     * null when no `visibleWhen` condition is requested.
     */
    private static function buildTimerVisibilityLink(array $timerData): ?VisibilityLink
    {
        $criterion = self::timerVisibilityCriterion($timerData['visibleWhen'] ?? null);

        if ($criterion === null) {
            return null;
        }

        $timerVisibility = new TimerVisibility();
        $timerVisibility->setTimerName((string) ($timerData['timerName'] ?? ''));
        $timerVisibility->setVisibilityCriterion($criterion);

        $timerUuid = isset($timerData['timerUuid']) ? (string) $timerData['timerUuid'] : '';
        if ($timerUuid !== '') {
            $timerVisibility->setTimerUuid(self::uuidFromString($timerUuid));
        }

        $condition = new VisibilityCondition();
        $condition->setTimerVisibility($timerVisibility);

        $visibilityLink = new VisibilityLink();
        $visibilityLink->setVisibilityCriterion(VisibilityCriterion::VISIBILITY_CRITERION_ALL);
        $visibilityLink->setConditions([$condition]);

        return $visibilityLink;
    }

    private static function timerVisibilityCriterion(mixed $visibleWhen): ?int
    {
        if (! is_string($visibleWhen) || $visibleWhen === '') {
            return null;
        }

        return match (strtolower($visibleWhen)) {
            'hastimeremaining' => TimerVisibilityCriterion::TIMER_VISIBILITY_CRITERION_HAS_TIME_REMAINING,
            'hasexpired' => TimerVisibilityCriterion::TIMER_VISIBILITY_CRITERION_HAS_EXPIRED,
            'isrunning' => TimerVisibilityCriterion::TIMER_VISIBILITY_CRITERION_IS_RUNNING,
            'notrunning' => TimerVisibilityCriterion::TIMER_VISIBILITY_CRITERION_NOT_RUNNING,
            default => null,
        };
    }

    /**
     * Build an IMAGE CONTENT ELEMENT: a graphics element whose fill is the given
     * bundle-relative image. Unlike the `background` media ACTION this is part of
     * the slide's element stack, so it is appended LAST (highest index = backmost
     * layer) and every text/clock/timer element renders on top of it.
     *
     * Supported keys:
     *  - path          string  Bare filename, resolved bundle-relative
     *  - format        string  Media format, e.g. "JPG" (default "JPG")
     *  - width         int     Natural image width (default 1920)
     *  - height        int     Natural image height (default 1080)
     *  - bounds        array   ['x','y','width','height'] (default 0,0,1920,1080)
     *  - scaleBehavior string  'fill' | 'fit' | 'stretch' (default 'fill')
     *  - opacity       float   Element opacity (default 1.0)
     *  - name          string  Element name (default '')
     */
    private static function buildImageElement(array $imageData): SlideElement
    {
        $filename = basename((string) ($imageData['path'] ?? ''));

        $naturalSize = new Size();
        $naturalSize->setWidth((int) ($imageData['width'] ?? 1920));
        $naturalSize->setHeight((int) ($imageData['height'] ?? 1080));

        $drawing = new DrawingProperties();
        $drawing->setScaleBehavior(self::scaleBehaviorFromString((string) ($imageData['scaleBehavior'] ?? 'fill')));
        $drawing->setNaturalSize($naturalSize);
        $drawing->setAlphaType(AlphaType::ALPHA_TYPE_STRAIGHT);

        $fileProperties = new FileProperties();
        $fileProperties->setLocalUrl(self::buildBundleRelativeUrl($filename));

        $imageTypeProperties = new ImageTypeProperties();
        $imageTypeProperties->setDrawing($drawing);
        $imageTypeProperties->setFile($fileProperties);

        $metadata = new Metadata();
        $metadata->setFormat((string) ($imageData['format'] ?? 'JPG'));

        $media = new Media();
        $media->setUuid(self::newUuid());
        $media->setUrl(self::buildBundleRelativeUrl($filename));
        $media->setMetadata($metadata);
        $media->setImage($imageTypeProperties);

        $fill = new Fill();
        $fill->setEnable(true);
        $fill->setMedia($media);

        $bounds = is_array($imageData['bounds'] ?? null) ? $imageData['bounds'] : [];

        $origin = new Point();
        $origin->setX((float) ($bounds['x'] ?? 0));
        $origin->setY((float) ($bounds['y'] ?? 0));

        $size = new Size();
        $size->setWidth((float) ($bounds['width'] ?? 1920));
        $size->setHeight((float) ($bounds['height'] ?? 1080));

        $rect = new Rect();
        $rect->setOrigin($origin);
        $rect->setSize($size);

        $graphicsElement = new GraphicsElement();
        $graphicsElement->setUuid(self::newUuid());
        $graphicsElement->setName((string) ($imageData['name'] ?? ''));
        $graphicsElement->setBounds($rect);
        $graphicsElement->setOpacity((float) ($imageData['opacity'] ?? 1.0));
        $graphicsElement->setPath(self::buildPath());
        $graphicsElement->setFill($fill);

        $slideElement = new SlideElement();
        $slideElement->setElement($graphicsElement);
        $slideElement->setInfo(0);

        return $slideElement;
    }

    private static function scaleBehaviorFromString(string $scaleBehavior): int
    {
        return match (strtolower($scaleBehavior)) {
            'fit' => ScaleBehavior::SCALE_BEHAVIOR_FIT,
            'stretch' => ScaleBehavior::SCALE_BEHAVIOR_STRETCH,
            default => ScaleBehavior::SCALE_BEHAVIOR_FILL,
        };
    }

    /**
     * Derive the structured Timer\Format from the format string. This message is
     * the REAL format ProPresenter renders. Components present in the format
     * string are shown (Style LONG), absent components are hidden (Style NONE).
     * Real ProPresenter files only ever use these two values.
     */
    private static function buildTimerFormat(string $formatString, array $timerData): TimerFormat
    {
        $format = new TimerFormat();
        $format->setHour(self::timerStyleFor($formatString, 'H'));
        $format->setMinute(self::timerStyleFor($formatString, 'm'));
        $format->setSecond(self::timerStyleFor($formatString, 's'));
        $format->setMillisecond(self::timerStyleFor($formatString, 'S'));
        $format->setIsWallClockTime((bool) ($timerData['wallClock'] ?? false));
        $format->setIs24HourTime((bool) ($timerData['military24'] ?? false));
        $format->setShowMillisecondsUnderMinuteOnly((bool) ($timerData['millisecondsUnderMinuteOnly'] ?? false));

        return $format;
    }

    private static function timerStyleFor(string $formatString, string $token): int
    {
        // 's' (second) and 'S' (millisecond) are case sensitive; 'H'/'h' (hour)
        // and 'm' (minute) are matched case insensitively.
        $present = match ($token) {
            'H' => str_contains($formatString, 'H') || str_contains($formatString, 'h'),
            'm' => str_contains($formatString, 'm') || str_contains($formatString, 'M'),
            default => str_contains($formatString, $token),
        };

        return $present
            ? TimerFormatStyle::STYLE_LONG
            : TimerFormatStyle::STYE_NONE;
    }

    /**
     * Static placeholder text for a timer element's RTF body, derived from the
     * format string (e.g. "mm:ss" => "00:00"). The format pattern itself must
     * never end up in the RTF body.
     */
    private static function timerPlaceholderText(string $formatString): string
    {
        $placeholder = preg_replace_callback(
            '/[HhmMsS]+/',
            static fn (array $m): string => str_repeat('0', strlen($m[0])),
            $formatString,
        );

        if (! is_string($placeholder) || $placeholder === '' || $placeholder === $formatString) {
            return '00:00';
        }

        return $placeholder;
    }

    private static function verticalAlignmentFromStyle(array $style): int
    {
        return match (strtolower((string) ($style['verticalAlign'] ?? 'middle'))) {
            'top' => VerticalAlignment::VERTICAL_ALIGNMENT_TOP,
            'bottom' => VerticalAlignment::VERTICAL_ALIGNMENT_BOTTOM,
            default => VerticalAlignment::VERTICAL_ALIGNMENT_MIDDLE,
        };
    }

    private static function buildBounds(): Rect
    {
        $origin = new Point();
        $origin->setX(150);
        $origin->setY(100);

        $size = new Size();
        $size->setWidth(1620);
        $size->setHeight(880);

        $rect = new Rect();
        $rect->setOrigin($origin);
        $rect->setSize($size);

        return $rect;
    }

    private static function buildPath(): Path
    {
        $path = new Path();
        $path->setClosed(true);
        $path->setPoints([
            self::buildBezierPoint(0.0, 0.0),
            self::buildBezierPoint(1.0, 0.0),
            self::buildBezierPoint(1.0, 1.0),
            self::buildBezierPoint(0.0, 1.0),
        ]);

        $shape = new Shape();
        $shape->setType(ShapeType::TYPE_RECTANGLE);
        $path->setShape($shape);

        return $path;
    }

    private static function buildBezierPoint(float $x, float $y): BezierPoint
    {
        $point = new Point();
        $point->setX($x);
        $point->setY($y);

        $bezierPoint = new BezierPoint();
        $bezierPoint->setPoint($point);
        $bezierPoint->setQ0($point);
        $bezierPoint->setQ1($point);
        $bezierPoint->setCurved(false);

        return $bezierPoint;
    }

    private static function buildFill(): Fill
    {
        $fill = new Fill();
        $fill->setEnable(false);
        $fill->setColor(self::buildColor(0.13, 0.59, 0.95, 1.0));

        return $fill;
    }

    private static function buildStroke(): Stroke
    {
        $stroke = new Stroke();
        $stroke->setStyle(StrokeStyle::STYLE_SOLID_LINE);
        $stroke->setEnable(false);
        $stroke->setWidth(3.0);
        $stroke->setColor(self::buildColor(1.0, 1.0, 1.0, 1.0));

        return $stroke;
    }

    private static function buildShadow(): Shadow
    {
        $shadow = new Shadow();
        $shadow->setStyle(ShadowStyle::STYLE_DROP);
        $shadow->setEnable(false);
        $shadow->setAngle(315.0);
        $shadow->setOffset(5.0);
        $shadow->setRadius(5.0);
        $shadow->setColor(self::buildColor(0.0, 0.0, 0.0, 1.0));
        $shadow->setOpacity(0.75);

        return $shadow;
    }

    private static function buildFeather(): Feather
    {
        $feather = new Feather();
        $feather->setStyle(FeatherStyle::STYLE_INSIDE);
        $feather->setEnable(false);
        $feather->setRadius(0.05);

        return $feather;
    }

    private static function buildTextScroller(): TextScroller
    {
        $textScroller = new TextScroller();
        $textScroller->setShouldScroll(false);
        $textScroller->setScrollRate(0.5);
        $textScroller->setShouldRepeat(true);
        $textScroller->setRepeatDistance(0.0617);

        return $textScroller;
    }

    private static function colorFromArray(array $rgba): Color
    {
        return self::buildColor(
            (float) ($rgba[0] ?? 0.0),
            (float) ($rgba[1] ?? 0.0),
            (float) ($rgba[2] ?? 0.0),
            (float) ($rgba[3] ?? 1.0),
        );
    }

    private static function buildColor(float $r, float $g, float $b, float $a): Color
    {
        $color = new Color();
        $color->setRed($r);
        $color->setGreen($g);
        $color->setBlue($b);
        $color->setAlpha($a);

        return $color;
    }

    private static function buildPresentationBackground(): Background
    {
        $color = new Color();
        $color->setAlpha(1.0);
        $background = new Background();
        $background->setColor($color);

        return $background;
    }

    private static function buildChordChartUrl(): URL
    {
        $url = new URL();
        $url->setPlatform(UrlPlatform::PLATFORM_MACOS);

        return $url;
    }

    private static function buildTimeline(): Timeline
    {
        $timeline = new Timeline();
        $timeline->setDuration(300.0);

        return $timeline;
    }

    private static function buildDissolveTransition(float $duration = 1.0): Transition
    {
        $effect = new Effect();
        $effect->setUuid(self::newUuid());
        $effect->setEnabled(true);
        $effect->setName('Dissolve');
        $effect->setRenderId('EC52A828-AD85-4602-B70C-1DEE7C904DB6');
        $effect->setCategory('Dissolves');

        $transition = new Transition();
        $transition->setDuration($duration);
        $transition->setEffect($effect);

        return $transition;
    }

    private static function applyCcliMetadata(Presentation $presentation, array $ccli): void
    {
        $metadata = new CCLI();
        if (isset($ccli['author'])) {
            $metadata->setAuthor((string) $ccli['author']);
        }
        if (isset($ccli['song_title'])) {
            $metadata->setSongTitle((string) $ccli['song_title']);
        }
        if (isset($ccli['publisher'])) {
            $metadata->setPublisher((string) $ccli['publisher']);
        }
        if (isset($ccli['copyright_year'])) {
            $metadata->setCopyrightYear((int) $ccli['copyright_year']);
        }
        if (isset($ccli['song_number'])) {
            $metadata->setSongNumber((int) $ccli['song_number']);
        }
        if (isset($ccli['display'])) {
            $metadata->setDisplay((bool) $ccli['display']);
        }
        if (isset($ccli['artist_credits'])) {
            $metadata->setArtistCredits((string) $ccli['artist_credits']);
        }
        if (isset($ccli['album'])) {
            $metadata->setAlbum((string) $ccli['album']);
        }

        $presentation->setCcli($metadata);
    }

    /**
     * @param  string  $alignToken  RTF paragraph alignment control word. Defaults to
     *                              `\qc` (centred), which is the historic behaviour.
     * @param  mixed  $color  Optional text colour, see {@see rtfColorComponents()}.
     *                        Null keeps the historic white colour table and
     *                        produces byte-identical output.
     * @param  array<string, mixed>  $style  Optional font treatment. All keys are
     *                                       optional: fontName (string),
     *                                       fontSize (pt, main run),
     *                                       subtitleFontSize (pt, subtitle run),
     *                                       bold/italic/underline (bool),
     *                                       color (same contract as $color, used
     *                                       when $color is null),
     *                                       outline (['color' => …, 'width' => float]).
     *                                       An empty array reproduces the historic
     *                                       output byte-for-byte.
     */
    private static function buildRtf(
        string $text,
        ?string $subtitle = null,
        string $alignToken = '\qc',
        mixed $color = null,
        array $style = [],
    ): string {
        $encodedText = self::encodePlainTextForRtf($text);

        $fontName = (string) ($style['fontName'] ?? self::DEFAULT_FONT_NAME);
        $fontSize = self::rtfHalfPoints($style['fontSize'] ?? null, self::DEFAULT_TEXT_FONT_SIZE);
        $subtitleFontSize = self::rtfHalfPoints($style['subtitleFontSize'] ?? null, self::DEFAULT_SUBTITLE_FONT_SIZE);

        // Only emit a control word when the trait is actually requested, so the
        // default run stays the historic `\fs84 \cf2 \CocoaLigature0 `.
        $traits = '';
        $traits .= ((bool) ($style['bold'] ?? false)) ? '\b ' : '';
        $traits .= ((bool) ($style['italic'] ?? false)) ? '\i ' : '';
        $traits .= ((bool) ($style['underline'] ?? false)) ? '\ul ' : '';

        // Optional outline (Kontur). ProPresenter writes the stroke traits right
        // after \cf2 and references a THIRD colour table entry via \strokecN.
        $outline = self::rtfOutline($style['outline'] ?? null, 3);

        // Main text: \fs84 by default. When a subtitle is provided, append it as
        // a second run on a new line that is explicitly non-bold (\b0) and
        // smaller (\fs50, ~60% of 84). Slides without a subtitle stay a single
        // run and the exact byte output is identical to the historic template.
        $body = $traits.'\fs'.$fontSize.' \cf2 '.$outline['traits'].'\CocoaLigature0 '.$encodedText;

        if ($subtitle !== null && trim($subtitle) !== '') {
            $encodedSubtitle = self::encodePlainTextForRtf($subtitle);
            $body .= '\
'.'\b0\fs'.$subtitleFontSize.' '.$encodedSubtitle;
        }

        // The second colour table entry is the one the body references via
        // \cf2. Without an explicit colour it stays white, so existing files
        // keep their exact bytes.
        $resolvedColor = $color ?? ($style['color'] ?? null);

        $colorEntry = '\red255\green255\blue255';
        $expandedEntry = self::rtfExpandedColorEntry(255, 255, 255);

        if ($resolvedColor !== null) {
            [$red, $green, $blue] = self::rtfColorComponents($resolvedColor);
            $colorEntry = '\red'.$red.'\green'.$green.'\blue'.$blue;
            $expandedEntry = self::rtfExpandedColorEntry($red, $green, $blue);
        }

        $colorEntry .= $outline['colorEntry'];
        $expandedEntry .= $outline['expandedEntry'];

        return str_replace(
            ['FONT_HERE', 'COLOR_HERE', 'EXPANDED_HERE', 'ALIGN_HERE', 'BODY_HERE'],
            [$fontName, $colorEntry, $expandedEntry, $alignToken, $body],
            <<<'RTF'
{\rtf1\ansi\ansicpg1252\cocoartf2761
\cocoatextscaling0\cocoaplatform0{\fonttbl\f0\fnil\fcharset0 FONT_HERE;}
{\colortbl;\red255\green255\blue255;COLOR_HERE;}
{\*\expandedcolortbl;;EXPANDED_HERE;}
\deftab1680
\pard\pardeftab1680\pardirnaturalALIGN_HERE\partightenfactor0

\f0BODY_HERE}
RTF
        );
    }

    /**
     * Map an alignment name to its RTF paragraph control word.
     */
    private static function rtfAlignToken(mixed $align): string
    {
        return match (strtolower((string) ($align ?? 'center'))) {
            'left' => '\ql',
            'right' => '\qr',
            default => '\qc',
        };
    }

    /**
     * Build a Rect from an ['x','y','width','height'] array, falling back to the
     * given defaults for missing keys.
     *
     * @param  array<string, mixed>  $bounds
     */
    private static function rectFromBounds(
        array $bounds,
        float $defaultX,
        float $defaultY,
        float $defaultWidth,
        float $defaultHeight,
    ): Rect {
        $origin = new Point();
        $origin->setX((float) ($bounds['x'] ?? $defaultX));
        $origin->setY((float) ($bounds['y'] ?? $defaultY));

        $size = new Size();
        $size->setWidth((float) ($bounds['width'] ?? $defaultWidth));
        $size->setHeight((float) ($bounds['height'] ?? $defaultHeight));

        $rect = new Rect();
        $rect->setOrigin($origin);
        $rect->setSize($size);

        return $rect;
    }

    /**
     * Build RTF for a data-linked element (clock/timer) honouring optional
     * styling. With an empty style array the output is byte-identical to
     * buildRtf(), so existing generated files stay unchanged.
     *
     * Style keys: fontName (string), fontSize (int pt), bold (bool),
     * color ([r, g, b] 0..255 ints or 0..1 floats), align (left|center|right),
     * outline (['color' => …, 'width' => float]).
     */
    private static function buildStyledRtf(string $text, array $style): string
    {
        if ($style === []) {
            return self::buildRtf($text);
        }

        $fontName = (string) ($style['fontName'] ?? self::DEFAULT_FONT_NAME);
        $fontSize = self::rtfHalfPoints($style['fontSize'] ?? null, self::DEFAULT_STYLED_FONT_SIZE);
        $bold = ((bool) ($style['bold'] ?? false)) ? '\b ' : '';

        $align = self::rtfAlignToken($style['align'] ?? null);

        [$red, $green, $blue] = self::rtfColorComponents($style['color'] ?? null);

        $outline = self::rtfOutline($style['outline'] ?? null, 3);

        $body = $bold.'\fs'.$fontSize.' \cf2 '.$outline['traits'].'\CocoaLigature0 '.self::encodePlainTextForRtf($text);

        return str_replace(
            ['FONT_HERE', 'COLOR_HERE', 'EXPANDED_HERE', 'ALIGN_HERE', 'BODY_HERE'],
            [
                $fontName,
                '\red'.$red.'\green'.$green.'\blue'.$blue.$outline['colorEntry'],
                self::rtfExpandedColorEntry($red, $green, $blue).$outline['expandedEntry'],
                $align,
                $body,
            ],
            <<<'RTF'
{\rtf1\ansi\ansicpg1252\cocoartf2761
\cocoatextscaling0\cocoaplatform0{\fonttbl\f0\fnil\fcharset0 FONT_HERE;}
{\colortbl;\red255\green255\blue255;COLOR_HERE;}
{\*\expandedcolortbl;;EXPANDED_HERE;}
\deftab1680
\pard\pardeftab1680\pardirnaturalALIGN_HERE\partightenfactor0

\f0BODY_HERE}
RTF
        );
    }

    /**
     * Convert a point size to the RTF half-point value used by `\fs`.
     */
    private static function rtfHalfPoints(mixed $points, int $default): int
    {
        if ($points === null || $points === '' || ! is_numeric($points)) {
            return $default;
        }

        return max(1, (int) round(((float) $points) * 2));
    }

    /**
     * Normalise an outline (Kontur) definition into the RTF fragments needed to
     * paint it.
     *
     * ProPresenter writes the stroke traits directly after `\cf2` and references
     * a SEPARATE colour table entry via `\strokecN`, e.g.
     * `\cf2 \outl0\strokewidth-40 \strokec3 `. A NEGATIVE `\strokewidth` means
     * "outline AND fill"; a positive one would drop the fill, so the width is
     * always emitted negative.
     *
     * The width is given in points and stored in RTF quarter-points (×20/… ),
     * matching the `-40` a 2pt outline produces in real ProPresenter files.
     *
     * Returns empty fragments when no outline is requested, so the historic
     * output stays byte-identical.
     *
     * @param  int  $colorIndex  1-based colour table index the stroke references.
     * @return array{traits: string, colorEntry: string, expandedEntry: string}
     */
    private static function rtfOutline(mixed $outline, int $colorIndex): array
    {
        $none = ['traits' => '', 'colorEntry' => '', 'expandedEntry' => ''];

        $normalised = self::normaliseOutline($outline);
        if ($normalised === null) {
            return $none;
        }

        [$red, $green, $blue] = $normalised['color'];

        // Negative width = outline + fill. Points → RTF stroke units (×20).
        $strokeWidth = -1 * (int) round(abs($normalised['width']) * 20);
        if ($strokeWidth === 0) {
            return $none;
        }

        return [
            'traits' => '\outl0\strokewidth'.$strokeWidth.' \strokec'.$colorIndex.' ',
            'colorEntry' => ';\red'.$red.'\green'.$green.'\blue'.$blue,
            'expandedEntry' => ';'.self::rtfExpandedColorEntry($red, $green, $blue),
        ];
    }

    /**
     * Normalise the `outline` style entry to a colour triple plus a width in
     * points, or null when no outline is requested.
     *
     * Accepts `['color' => '#RRGGBB'|[r,g,b], 'width' => float]`. A missing or
     * non-positive width, `false` and `null` all mean "no outline". A bare
     * `true` uses the default width and black.
     *
     * @return array{color: array{int, int, int}, width: float}|null
     */
    private static function normaliseOutline(mixed $outline): ?array
    {
        if ($outline === null || $outline === false) {
            return null;
        }

        if ($outline === true) {
            return ['color' => [0, 0, 0], 'width' => self::DEFAULT_OUTLINE_WIDTH];
        }

        if (! is_array($outline)) {
            return null;
        }

        $width = $outline['width'] ?? self::DEFAULT_OUTLINE_WIDTH;
        if (! is_numeric($width) || (float) $width <= 0.0) {
            return null;
        }

        return [
            'color' => self::rtfColorComponents($outline['color'] ?? [0, 0, 0]),
            'width' => (float) $width,
        ];
    }

    /**
     * Build the Graphics\Text\Attributes message carrying the proto-level text
     * stroke, or null when the style requests no outline.
     *
     * ProPresenter paints the outline from the RTF stroke traits, but the proto
     * attributes carry the same information and are what the editor reads back,
     * so BOTH are written and kept consistent.
     */
    private static function buildTextAttributes(array $style): ?TextAttributes
    {
        $outline = self::normaliseOutline($style['outline'] ?? null);
        if ($outline === null) {
            return null;
        }

        [$red, $green, $blue] = $outline['color'];

        $attributes = new TextAttributes();
        $attributes->setStrokeWidth($outline['width']);
        $attributes->setStrokeColor(self::buildColor($red / 255, $green / 255, $blue / 255, 1.0));

        return $attributes;
    }

    /**
     * Build the `\*\expandedcolortbl` entry matching a 0..255 RGB triple.
     *
     * Cocoa (and therefore ProPresenter) PREFERS the expanded colour table over
     * the plain `\colortbl`: a hardcoded expanded entry silently overrides the
     * real colour, which is why every styled text used to render white. The
     * entry emitted here always mirrors the `\colortbl` entry.
     *
     * Pure white keeps the historic `\csgray\c100000` spelling so previously
     * generated files stay byte-identical.
     */
    private static function rtfExpandedColorEntry(int $red, int $green, int $blue): string
    {
        if ($red === 255 && $green === 255 && $blue === 255) {
            return '\csgray\c100000';
        }

        $scale = static fn (int $value): int => (int) round($value * 100000 / 255);

        return '\csgenericrgb\c'.$scale($red).'\c'.$scale($green).'\c'.$scale($blue);
    }

    /**
     * Normalise a colour input to 0..255 RTF components. Defaults to white.
     *
     * Input contract:
     *  - `#RRGGBB` / `RRGGBB` hex string  → 0..255 components
     *  - [r, g, b] with INT components    → already 0..255, taken verbatim
     *  - [r, g, b] with FLOAT components  → 0..1 scale, multiplied by 255
     *
     * The scale is decided by the PHP type, never by the magnitude of the
     * values: a magnitude heuristic turned dark colours such as `#010101`
     * (r=g=b=1) into white.
     *
     * @return array{int, int, int}
     */
    private static function rtfColorComponents(mixed $color): array
    {
        if (is_string($color)) {
            $hex = ltrim(trim($color), '#');
            if (preg_match('/^[0-9A-Fa-f]{6}$/', $hex) !== 1) {
                return [255, 255, 255];
            }

            return [
                (int) hexdec(substr($hex, 0, 2)),
                (int) hexdec(substr($hex, 2, 2)),
                (int) hexdec(substr($hex, 4, 2)),
            ];
        }

        if (! is_array($color) || count($color) < 3) {
            return [255, 255, 255];
        }

        $components = [];
        foreach ([0, 1, 2] as $index) {
            $raw = $color[$index] ?? 0;
            $value = (float) $raw;

            // Only a genuine float (or a float-ish numeric string) is on the
            // 0..1 scale. Integers are always 0..255.
            if (is_float($raw) || (is_string($raw) && is_numeric($raw) && str_contains($raw, '.'))) {
                $value *= 255.0;
            }

            $components[] = $value;
        }

        return array_map(
            static fn (float $value): int => max(0, min(255, (int) round($value))),
            $components,
        );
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

    private static function newUuid(): UUID
    {
        return self::uuidFromString(self::newUuidString());
    }

    private static function uuidFromString(string $uuid): UUID
    {
        $message = new UUID();
        $message->setString($uuid);

        return $message;
    }

    private static function buildLocalRelativePath(string $absoluteUrl): LocalRelativePath
    {
        $path = $absoluteUrl;
        if (str_starts_with($path, 'file:///')) {
            $path = substr($path, 7);
        }

        $rootMappings = [
            '/Downloads/' => LocalRelativePath\Root::ROOT_USER_DOWNLOADS,
            '/Documents/' => LocalRelativePath\Root::ROOT_USER_DOCUMENTS,
            '/Music/' => LocalRelativePath\Root::ROOT_USER_MUSIC,
            '/Pictures/' => LocalRelativePath\Root::ROOT_USER_PICTURES,
            '/Movies/' => LocalRelativePath\Root::ROOT_USER_VIDEOS,
            '/Desktop/' => LocalRelativePath\Root::ROOT_USER_DESKTOP,
        ];

        $root = LocalRelativePath\Root::ROOT_BOOT_VOLUME;
        $relativePath = ltrim($path, '/');

        if (preg_match('#^/Users/[^/]+(/\w+/)(.+)$#', $path, $matches)) {
            $dirSegment = $matches[1];
            if (isset($rootMappings[$dirSegment])) {
                $root = $rootMappings[$dirSegment];
                $relativePath = $matches[2];
            } else {
                // Unmapped user directory → ROOT_USER_HOME with user-relative path
                $root = LocalRelativePath\Root::ROOT_USER_HOME;
                if (preg_match('#^/Users/[^/]+/(.+)$#', $path, $userMatch)) {
                    $relativePath = $userMatch[1];
                }
            }
        }

        $local = new LocalRelativePath();
        $local->setRoot($root);
        $local->setPath($relativePath);

        return $local;
    }

    private static function newUuidString(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);
        $hex = bin2hex($bytes);

        return strtoupper(sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12),
        ));
    }
}
