<?php

declare(strict_types=1);

namespace Fluko\DocImport\Domain\Docx;

defined('ABSPATH') || exit;

/** Links of one part to other parts, pictures and web addresses. */
final class Relationships
{
    /**
     * @param array<string, array{type: string, target: string, external: bool}> $items
     */
    private function __construct(private readonly array $items) {}

    public static function fromXml(?\DOMElement $xml, string $folder): self
    {
        $items = [];

        foreach ($xml === null ? [] : Xml::children($xml) as $item) {
            $external = $item->getAttribute('TargetMode') === 'External';
            $target = $item->getAttribute('Target');
            // The last word is the same in the usual and in the strict format.
            $items[$item->getAttribute('Id')] = [
                'type' => basename($item->getAttribute('Type')),
                'target' => $external || str_starts_with($target, '#') ? $target : self::path($folder, $target),
                'external' => $external,
            ];
        }

        return new self($items);
    }

    public function part(string $id): ?string
    {
        $item = $this->items[$id] ?? null;

        return $item === null || $item['external'] ? null : $item['target'];
    }

    public function address(string $id): ?string
    {
        return $this->items[$id]['target'] ?? null;
    }

    public function ofType(string $type): ?string
    {
        foreach ($this->items as $item) {
            if ($item['type'] === $type && ! $item['external']) {
                return $item['target'];
            }
        }

        return null;
    }

    private static function path(string $folder, string $target): string
    {
        $path = [];

        foreach (explode('/', str_starts_with($target, '/') ? $target : $folder . $target) as $step) {
            if ($step === '..') {
                array_pop($path);
            } elseif ($step !== '' && $step !== '.') {
                $path[] = $step;
            }
        }

        return implode('/', $path);
    }
}
