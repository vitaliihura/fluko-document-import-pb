<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Document;

defined('ABSPATH') || exit;

/** What a document can hold and a page cannot. */
enum LossKind: string
{
    case Formula = 'formula';
    case Chart = 'chart';
    case Diagram = 'diagram';
    case Shape = 'shape';
    case EmbeddedObject = 'embedded_object';
    case ImageFormat = 'image_format';
    case ExternalImage = 'external_image';
    case CroppedImage = 'cropped_image';
    case NestedTable = 'nested_table';
    case Symbol = 'symbol';
    case Index = 'index';
    case Comment = 'comment';
    case DeletedText = 'deleted_text';
    case HiddenText = 'hidden_text';
    case DeadLink = 'dead_link';
    case LocalLink = 'local_link';

    /** The rest is left out on purpose and asks nothing of the user. */
    public function needsCheck(): bool
    {
        return ! in_array($this, [self::Index, self::Comment, self::DeletedText, self::HiddenText], true);
    }

    /** The place stays visible in the text, so an editor can find and fill it. */
    public function leavesGap(): bool
    {
        return match ($this) {
            self::Formula, self::Chart, self::Diagram, self::EmbeddedObject, self::ImageFormat, self::ExternalImage => true,
            default => false,
        };
    }
}
