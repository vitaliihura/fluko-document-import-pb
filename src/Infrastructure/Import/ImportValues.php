<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

use Fluko\DocImport\Domain\Content\SiteValues;
use Fluko\DocImport\Domain\Document\LossKind;

defined('ABSPATH') || exit;

/** Addresses and pictures of one import. */
final class ImportValues implements SiteValues
{
    /** @var array<int, string> */
    private array $addresses = [];

    /**
     * @param array<int, int>    $pages  Page by position.
     * @param array<string, int> $images Attachment by key.
     */
    public function __construct(
        private readonly array $pages,
        private readonly array $images,
        private readonly PageStore $store,
        private readonly ImageLibrary $library,
    ) {}

    public function address(int $position): ?string
    {
        return isset($this->pages[$position])
            ? $this->addresses[$position] ??= esc_url($this->store->address($this->pages[$position]))
            : null;
    }

    public function image(string $key): ?array
    {
        $image = isset($this->images[$key]) ? $this->library->image($this->images[$key]) : null;

        return $image === null ? null : ['id' => $image['id'], 'url' => esc_url($image['url'])];
    }

    public function gap(string $kind): string
    {
        return match (LossKind::tryFrom($kind)) {
            LossKind::Formula => __('Formula from the document', 'fluko-document-import'),
            LossKind::Chart => __('Chart from the document', 'fluko-document-import'),
            LossKind::Diagram => __('Diagram from the document', 'fluko-document-import'),
            LossKind::EmbeddedObject => __('Object from the document', 'fluko-document-import'),
            default => __('Picture from the document', 'fluko-document-import'),
        };
    }
}
