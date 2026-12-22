<?php

declare(strict_types=1);

namespace Fluko\DocImport\Admin;

use Fluko\DocImport\Domain\Document\LossKind;

defined('ABSPATH') || exit;

/** What a page cannot hold, grouped by kind, with the places to look at. */
final class LossList
{
    private const SAMPLE = 80;

    /**
     * @param array<mixed>            $losses As stored with the import.
     * @param callable(int): string|null $url Address of a page by position of its section.
     */
    public static function render(array $losses, ?callable $url = null): void
    {
        $groups = [];

        foreach ($losses as $loss) {
            $kind = is_array($loss) ? LossKind::tryFrom((string) ($loss['kind'] ?? '')) : null;

            if ($kind !== null) {
                $groups[$kind->value][] = $loss;
            }
        }

        if ($groups === []) {
            return;
        }
        ?>
        <section class="fluko-admin__card">
            <h2 class="fluko-admin__card-title"><?php esc_html_e('Differences from the file', 'fluko-document-import'); ?></h2>
            <p class="fluko-admin__hint"><?php esc_html_e('A page cannot hold everything a document can. Look at the places with a yellow dot after the import.', 'fluko-document-import'); ?></p>
            <ul class="fluko-checks">
                <?php foreach ($groups as $value => $places) : ?>
                    <?php $kind = LossKind::from($value); ?>
                    <li data-state="<?php echo $kind->needsCheck() ? 'warning' : 'off'; ?>">
                        <strong><?php echo esc_html(Labels::loss($kind) . ': ' . number_format_i18n(count($places))); ?></strong>
                        <div class="fluko-checks__detail">
                            <?php echo esc_html(Labels::lossResult($kind)); ?>
                            <details class="fluko-docimport__places">
                                <summary><?php esc_html_e('Show the places', 'fluko-document-import'); ?></summary>
                                <ul>
                                    <?php foreach ($places as $place) : ?>
                                        <li><?php self::renderPlace($place, $url); ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            </details>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>
        <?php
    }

    /**
     * @param array<mixed> $place
     */
    private static function renderPlace(array $place, ?callable $url): void
    {
        $section = (string) ($place['section'] ?? '');
        $section = $section === '' ? __('Start of the document', 'fluko-document-import') : $section;
        $address = $url === null ? '' : $url((int) ($place['position'] ?? -1));

        if ($address === '') {
            echo esc_html($section);
        } else {
            printf('<a href="%s">%s</a>', esc_url($address), esc_html($section));
        }

        $sample = trim((string) ($place['sample'] ?? ''));

        if ($sample !== '') {
            printf(' <q>%s</q>', esc_html(mb_strimwidth($sample, 0, self::SAMPLE, '...')));
        }
    }
}
