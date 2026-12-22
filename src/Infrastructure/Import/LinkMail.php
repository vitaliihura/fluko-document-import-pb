<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

use Fluko\DocImport\Admin\Labels;
use Fluko\DocImport\Domain\Link\DocumentLink;
use Fluko\DocImport\Domain\Update\Change;
use Fluko\DocImport\Infrastructure\Storage\DocumentRepository;
use Fluko\DocImport\Kernel\PluginInfo;

defined('ABSPATH') || exit;

/** Letters about checks of links, to the user who turned the checks on. */
final class LinkMail
{
    public function __construct(
        private readonly PluginInfo $info,
        private readonly DocumentRepository $documents,
    ) {}

    /**
     * @param array<string, int> $changes Number of pages by change.
     */
    public function updated(int $documentId, DocumentLink $link, array $changes): void
    {
        $this->send($documentId, $link, function (string $title) use ($documentId, $changes): array {
            $count = static fn(Change ...$kinds): string => number_format_i18n(array_sum(array_map(static fn(Change $kind): int => $changes[$kind->value] ?? 0, $kinds)));
            $lines = [
                /* translators: %s: title of a document. */
                sprintf(__('"%s" has changed at its source, and the pages on the site are updated.', 'fluko-document-import'), $title),
                /* translators: 1 and 2: numbers of pages. */
                sprintf(__('New pages: %1$s, updated: %2$s.', 'fluko-document-import'), $count(Change::Added), $count(Change::Updated, Change::Replaced)),
            ];

            if (($changes[Change::Conflict->value] ?? 0) > 0) {
                /* translators: %s: number of pages. */
                $lines[] = sprintf(__('Changed both on the site and in the document, the text of the site stays: %s. Compare these pages with the document yourself.', 'fluko-document-import'), $count(Change::Conflict));
            }

            return [
                /* translators: %s: title of a document. */
                sprintf(__('Pages of "%s" are updated', 'fluko-document-import'), $title),
                [...$lines, $this->url('document', $documentId)],
            ];
        });
    }

    public function waiting(int $documentId, DocumentLink $link, int $importId): void
    {
        $this->send($documentId, $link, fn(string $title): array => [
            /* translators: %s: title of a document. */
            sprintf(__('"%s" has changed', 'fluko-document-import'), $title),
            [
                /* translators: %s: title of a document. */
                sprintf(__('"%s" has changed at its source. The pages on the site are not updated yet. Look at the changes and update the pages here, the link works for three days:', 'fluko-document-import'), $title),
                $this->url('import', $importId),
            ],
        ]);
    }

    public function failed(int $documentId, DocumentLink $link): void
    {
        $this->send($documentId, $link, fn(string $title): array => [
            /* translators: %s: title of a document. */
            sprintf(__('"%s" cannot be updated', 'fluko-document-import'), $title),
            [
                /* translators: %s: title of a document. */
                sprintf(__('"%s" could not be updated from its link several times in a row.', 'fluko-document-import'), $title),
                Labels::check($link->issue),
                $this->url('document', $documentId),
            ],
        ]);
    }

    /**
     * @param callable(string): array{string, list<string>} $text Subject and paragraphs by the title of the document.
     */
    private function send(int $documentId, DocumentLink $link, callable $text): void
    {
        $user = get_userdata($link->userId);
        $address = $user === false ? get_option('admin_email') : $user->user_email;
        $isSwitched = $user === false ? switch_to_locale(get_locale()) : switch_to_user_locale($user->ID);

        try {
            [$subject, $lines] = $text($this->documents->find($documentId)['title'] ?? '');
            wp_mail(is_string($address) ? $address : '', '[' . wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES) . '] ' . $subject, implode("\n\n", $lines));
        } finally {
            if ($isSwitched) {
                restore_previous_locale();
            }
        }
    }

    private function url(string $name, int $id): string
    {
        return add_query_arg($name, $id, $this->info->settingsUrl());
    }
}
