<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Docx;

use Fluko\DocImport\Domain\Document\Findings;
use Fluko\DocImport\Domain\Document\Image;
use Fluko\DocImport\Domain\Document\LossKind;

defined('ABSPATH') || exit;

/** Pictures, text boxes and everything else Word draws over the text. */
final class DrawingReader
{
    private const OFFICE = 'urn:schemas-microsoft-com:office:office';

    public function __construct(
        private readonly Package $package,
        private readonly Relationships $relationships,
        private readonly Findings $findings,
    ) {}

    /**
     * @return array{string, list<Image|\DOMElement>} Marker for the text, then pictures and w:txbxContent elements.
     */
    public function read(\DOMElement $drawing): array
    {
        $marker = '';
        $found = [];

        foreach (Xml::descendants($drawing, Xml::W, 'txbxContent') as $box) {
            if (! self::isInsideBox($box, $drawing)) {
                $found[] = $box;
            }
        }

        foreach ($this->pictures($drawing) as [$id, $isLinked]) {
            $image = $this->picture($drawing, $id, $isLinked);

            if ($image instanceof Image) {
                $found[] = $image;
            } else {
                $marker .= $image;
            }
        }

        if ($found === [] && $marker === '' && ! self::isRule($drawing)) {
            $marker = $this->findings->lose(self::kind($drawing), $this->description($drawing));
        }

        return [$marker, $found];
    }

    /** An OLE object: a spreadsheet, a file, or a formula made by an old editor. */
    public function object(\DOMElement $object): string
    {
        $ole = Xml::descendants($object, self::OFFICE, 'OLEObject')[0] ?? null;
        $program = $ole === null ? '' : $ole->getAttribute('ProgID');

        return $this->findings->lose(
            str_starts_with($program, 'Equation') ? LossKind::Formula : LossKind::EmbeddedObject,
            $program,
        );
    }

    /**
     * @return list<array{string, bool}> Relationship of each picture and whether it lies outside the file.
     */
    private function pictures(\DOMElement $drawing): array
    {
        $pictures = [];

        foreach (Xml::descendants($drawing, Xml::A, 'blip') as $blip) {
            if (self::isInsideBox($blip, $drawing)) {
                continue;
            }

            $embedded = $blip->getAttributeNS(Xml::R, 'embed');
            $linked = $blip->getAttributeNS(Xml::R, 'link');

            if ($embedded !== '' || $linked !== '') {
                $pictures[] = [$embedded !== '' ? $embedded : $linked, $embedded === ''];
                $this->checkCrop($blip->parentNode);
            }
        }

        foreach (Xml::descendants($drawing, Xml::V, 'imagedata') as $data) {
            if (! self::isInsideBox($data, $drawing) && $data->getAttributeNS(Xml::R, 'id') !== '') {
                $pictures[] = [$data->getAttributeNS(Xml::R, 'id'), false];
            }
        }

        return $pictures;
    }

    private function picture(\DOMElement $drawing, string $id, bool $isLinked): Image|string
    {
        $part = $isLinked ? null : $this->relationships->part($id);

        if ($part === null || ! $this->package->has($part)) {
            return $this->findings->lose(LossKind::ExternalImage, (string) $this->relationships->address($id));
        }

        $type = $this->package->pictureType($part);

        if ($type === null) {
            return $this->findings->lose(LossKind::ImageFormat, strtoupper(pathinfo($part, PATHINFO_EXTENSION)));
        }

        return new Image($part, $type, $this->description($drawing));
    }

    /** Word keeps the cut off part of a picture in the file. */
    private function checkCrop(?\DOMNode $fill): void
    {
        $crop = Xml::child($fill, 'srcRect');

        foreach (['l', 't', 'r', 'b'] as $side) {
            if ($crop !== null && (int) $crop->getAttribute($side) > 0) {
                $this->findings->lose(LossKind::CroppedImage);

                return;
            }
        }
    }

    private function description(\DOMElement $drawing): string
    {
        $properties = Xml::descendants($drawing, Xml::WP, 'docPr')[0] ?? null;

        if ($properties !== null) {
            return trim($properties->getAttribute('descr') ?: $properties->getAttribute('title'));
        }

        $shape = Xml::descendants($drawing, Xml::V, 'shape')[0] ?? null;

        return $shape === null ? '' : trim($shape->getAttribute('alt'));
    }

    private static function kind(\DOMElement $drawing): LossKind
    {
        $data = Xml::descendants($drawing, Xml::A, 'graphicData')[0] ?? null;

        return match (basename($data === null ? '' : $data->getAttribute('uri'))) {
            'chart', 'chartex' => LossKind::Chart,
            'diagram' => LossKind::Diagram,
            default => LossKind::Shape,
        };
    }

    private static function isInsideBox(\DOMElement $element, \DOMElement $drawing): bool
    {
        for ($parent = $element->parentNode; $parent !== null && $parent !== $drawing; $parent = $parent->parentNode) {
            if ($parent->localName === 'txbxContent') {
                return true;
            }
        }

        return false;
    }

    /** A horizontal line made by typing three dashes. */
    private static function isRule(\DOMElement $drawing): bool
    {
        $shape = Xml::descendants($drawing, Xml::V, 'rect')[0] ?? null;

        return $shape !== null && $shape->getAttributeNS(self::OFFICE, 'hr') !== '';
    }
}
