<?php

declare(strict_types=1);

namespace Fluko\DocImport\Admin;

use Fluko\DocImport\Api\StatusController;
use Fluko\DocImport\Domain\Import\ImportState;
use Fluko\DocImport\Infrastructure\Storage\ImportRepository;
use Fluko\DocImport\Kernel\Admin\AdminUi;
use Fluko\DocImport\Kernel\Admin\Diagnostics;
use Fluko\DocImport\Kernel\PluginInfo;
use Fluko\DocImport\Kernel\RunsInSafeMode;
use Fluko\DocImport\Kernel\SafeMode;

defined('ABSPATH') || exit;

/**
 * The plugin screen with its own menu item: documents, settings and
 * diagnostics.
 *
 * Every translated string is produced on or after init: calling translation
 * functions earlier triggers the _load_textdomain_just_in_time notice.
 */
final class SettingsPage implements RunsInSafeMode
{
    public const SLUG = 'fluko-docimport-settings';

    private const OPTION_GROUP = 'fluko_docimport_settings';

    /** After Comments, next to the content the pages belong to. */
    private const MENU_POSITION = 26;

    /** WordPress repaints the fill in the colours of the admin, strokes would stay as they are. */
    private const MENU_ICON = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path fill="#a7aaad" fill-rule="evenodd" d="M6 2h8.4L20 7.6V20a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2zm0 1.8a.2.2 0 0 0-.2.2v16c0 .1.1.2.2.2h12a.2.2 0 0 0 .2-.2V8.4l-4.6-4.6zM8 12.6h5l-1.7-1.7 1.3-1.3 3.9 3.9-3.9 3.9-1.3-1.3 1.7-1.7H8z"/></svg>';

    private string $hook = '';

    public function __construct(
        private readonly PluginInfo $info,
        private readonly AdminUi $adminUi,
        private readonly DocumentsTab $documents,
        private readonly PreviewScreen $preview,
        private readonly DocumentScreen $document,
        private readonly ImportRepository $imports,
        private readonly SafeMode $safeMode,
        private readonly Diagnostics $diagnostics,
    ) {}

    public function register(): void
    {
        add_action('admin_menu', [$this, 'addPage']);
        add_action('admin_init', [$this, 'registerSettings']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAssets']);
        add_filter('plugin_action_links_' . plugin_basename($this->info->file), [$this, 'addActionLink']);
    }

    public function addPage(): void
    {
        $this->hook = add_menu_page(
            'Fluko Document Import',
            // The brand and the function, short enough for one line of the menu.
            'Fluko Doc Import',
            $this->info->capability,
            self::SLUG,
            [$this, 'render'],
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the only form of an own icon WordPress repaints.
            'data:image/svg+xml;base64,' . base64_encode(self::MENU_ICON),
            self::MENU_POSITION,
        );
    }

    /**
     * @param array<string, string> $links
     *
     * @return array<string, string>
     */
    public function addActionLink(array $links): array
    {
        $import = sprintf('<a href="%s">%s</a>', esc_url($this->info->settingsUrl()), esc_html__('Import', 'fluko-document-import'));

        return ['import' => $import] + $links;
    }

    public function registerSettings(): void
    {
        register_setting(
            self::OPTION_GROUP,
            Settings::OPTION,
            [
                'type' => 'array',
                'sanitize_callback' => [Settings::class, 'sanitize'],
                'default' => Settings::defaults(),
            ],
        );
    }

    /**
     * Assets load on this screen only. A plugin that enqueues globally slows
     * down every other admin page for no reason.
     */
    public function enqueueAssets(string $hook): void
    {
        if ($hook !== $this->hook) {
            return;
        }

        $this->adminUi->enqueue();
        $asset = $this->asset('admin');

        wp_enqueue_style(
            'fluko-docimport-admin',
            $this->info->url() . 'assets/dist/admin.css',
            [AdminUi::HANDLE],
            $asset['version'],
        );
        wp_enqueue_script(
            'fluko-docimport-admin',
            $this->info->url() . 'assets/dist/admin.js',
            $asset['dependencies'],
            $asset['version'],
            ['in_footer' => true, 'strategy' => 'defer'],
        );
    }

    public function render(): void
    {
        if (! current_user_can($this->info->capability)) {
            wp_die(esc_html__('You are not allowed to open this page.', 'fluko-document-import'));
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only, picks the tab.
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'documents';
        $tabs = [
            'documents' => __('Documents', 'fluko-document-import'),
            'general' => __('Settings', 'fluko-document-import'),
            'diagnostics' => __('Diagnostics', 'fluko-document-import'),
        ];
        $tab = isset($tabs[$tab]) ? $tab : 'documents';
        ?>
        <div class="wrap fluko-admin fluko-docimport" data-docimport-api="<?php echo esc_url(rest_url(StatusController::NAMESPACE)); ?>" data-nonce="<?php echo esc_attr(wp_create_nonce('wp_rest')); ?>"
            data-stopped="<?php echo esc_attr(Labels::serverStopped()); ?>" data-failed="<?php esc_attr_e('The site did not answer. Check the connection and try again.', 'fluko-document-import'); ?>">
            <header class="fluko-admin__hero">
                <div class="fluko-admin__hero-text">
                    <span class="fluko-admin__brand">Fluko</span>
                    <h1 class="fluko-admin__title"><?php esc_html_e('Document Import', 'fluko-document-import'); ?></h1>
                    <p class="fluko-admin__lead"><?php esc_html_e('Turns documents into linked pages', 'fluko-document-import'); ?></p>
                </div>
                <div class="fluko-admin__hero-side">
                    <?php if ($this->safeMode->active()) : ?>
                        <span class="fluko-status fluko-status--warning"><?php esc_html_e('Safe mode', 'fluko-document-import'); ?></span>
                    <?php else : ?>
                        <span class="fluko-status fluko-status--ok"><?php esc_html_e('Running', 'fluko-document-import'); ?></span>
                    <?php endif; ?>
                </div>
            </header>
            <hr class="wp-header-end">

            <nav class="fluko-admin__tabs" aria-label="<?php esc_attr_e('Plugin sections', 'fluko-document-import'); ?>">
                <?php foreach ($tabs as $id => $label) : ?>
                    <a href="<?php echo esc_url($this->info->settingsUrl($id === 'documents' ? '' : $id)); ?>"
                        <?php echo $id === $tab ? 'aria-current="page"' : ''; ?>><?php echo esc_html($label); ?></a>
                <?php endforeach; ?>
            </nav>

            <?php if ($tab === 'diagnostics') : ?>
                <?php $this->renderDiagnosticsSaved(); ?>
                <?php $this->diagnostics->render(); ?>
            <?php elseif ($tab === 'general') : ?>
                <?php $this->renderSettings(); ?>
            <?php else : ?>
                <div class="fluko-admin__stack">
                    <?php $this->renderDocuments(); ?>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

    private function renderDocuments(): void
    {
        // The parts that import pages do not run in safe mode.
        if ($this->safeMode->active()) {
            printf(
                '<div class="fluko-admin__message fluko-admin__message--warning" role="status"><p>%s <a href="%s">%s</a></p></div>',
                esc_html__('Import is off, because the plugin is in safe mode after an error.', 'fluko-document-import'),
                esc_url($this->info->settingsUrl('diagnostics')),
                esc_html__('Open diagnostics', 'fluko-document-import'),
            );

            return;
        }

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read only, picks the screen.
        $import = isset($_GET['import']) ? $this->imports->find(absint($_GET['import'])) : null;
        $document = isset($_GET['document']) ? absint($_GET['document']) : 0;
        $isUndone = isset($_GET['undone']);
        // phpcs:enable

        if ($import !== null && in_array($import->state, [ImportState::Reading, ImportState::Preview], true)) {
            $this->preview->render($import);
        } elseif ($document > 0 || $import !== null) {
            $this->document->render($import === null ? $document : $import->documentId);
        } else {
            if ($isUndone) {
                printf(
                    '<div class="fluko-admin__message fluko-admin__message--success" role="status"><p>%s</p></div>',
                    esc_html__('The import is undone.', 'fluko-document-import'),
                );
            }

            $this->documents->render();
        }
    }

    /**
     * The diagnostics forms post to admin-post.php and come back with
     * updated=1: debug logging, the digest, clearing the list or leaving
     * safe mode.
     */
    private function renderDiagnosticsSaved(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only flag set by the diagnostics redirect.
        if (! isset($_GET['updated'])) {
            return;
        }

        printf(
            '<div class="fluko-admin__message fluko-admin__message--success" role="status"><p>%s</p></div>',
            esc_html__('Saved.', 'fluko-document-import'),
        );
    }

    private function renderSettings(): void
    {
        $settings = Settings::all();
        $fields = [
            'delete_data' => __('Delete all plugin data and logs when the plugin is deleted, the imported pages stay', 'fluko-document-import'),
        ];

        // Core prints the result of saving only on screens under Settings.
        settings_errors();
        ?>
        <form action="options.php" method="post" class="fluko-admin__card fluko-docimport__settings">
            <?php settings_fields(self::OPTION_GROUP); ?>
            <h2 class="fluko-admin__card-title"><?php esc_html_e('General', 'fluko-document-import'); ?></h2>
            <p class="fluko-admin__hint"><?php esc_html_e('Changes apply right after saving.', 'fluko-document-import'); ?></p>
            <div class="fluko-admin__fields">
                <?php foreach ($fields as $key => $label) : ?>
                    <label class="fluko-check">
                        <input type="checkbox" class="fluko-check__input" id="<?php echo esc_attr('fluko-docimport-' . str_replace('_', '-', $key)); ?>"
                            name="<?php echo esc_attr(Settings::OPTION . '[' . $key . ']'); ?>" value="1" <?php checked(! empty($settings[$key])); ?>>
                        <span><?php echo esc_html($label); ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
            <div class="fluko-admin__actions">
                <button type="submit" class="fluko-btn fluko-btn--accent"><?php esc_html_e('Save changes', 'fluko-document-import'); ?></button>
            </div>
        </form>
        <?php
    }

    /**
     * Version and dependencies written by the build next to each bundle.
     *
     * @return array{dependencies: list<non-empty-string>, version: string}
     */
    private function asset(string $name): array
    {
        $file = $this->info->dir() . 'assets/dist/' . $name . '.asset.php';
        $asset = is_readable($file) ? require $file : [];

        return [
            'dependencies' => is_array($asset) && isset($asset['dependencies']) ? array_values(array_filter((array) $asset['dependencies'], static fn(mixed $handle): bool => is_string($handle) && $handle !== '')) : [],
            'version' => is_array($asset) && isset($asset['version']) ? (string) $asset['version'] : $this->info->version,
        ];
    }
}
