<?php

declare(strict_types=1);

namespace Fluko\DocImport;

use Fluko\DocImport\Infrastructure\Builder;
use Fluko\DocImport\Infrastructure\Import;
use Fluko\DocImport\Infrastructure\Storage;
use Fluko\DocImport\Kernel\Admin\AdminUi;
use Fluko\DocImport\Kernel\Admin\Diagnostics;
use Fluko\DocImport\Kernel\Container;
use Fluko\DocImport\Kernel\Hooks;
use Fluko\DocImport\Kernel\Kernel;
use Fluko\DocImport\Kernel\Log\DebugMode;
use Fluko\DocImport\Kernel\Log\Logger;
use Fluko\DocImport\Kernel\Module;
use Fluko\DocImport\Kernel\PluginInfo;
use Fluko\DocImport\Kernel\SafeMode;

defined('ABSPATH') || exit;

/**
 * Every service of the plugin and the order modules start in. Adding a
 * feature means one factory here and one line in modules().
 */
final class Services
{
    public static function container(string $file): Container
    {
        $info = new PluginInfo(
            file: $file,
            version: VERSION,
            slug: 'fluko-document-import',
            name: 'Fluko Document Import',
            capability: 'manage_options',
            woo: false,
            settingsPage: Admin\SettingsPage::SLUG,
        );

        $c = new Container();

        Kernel::register($c, $info, logKeys: ['import', 'document', 'status', 'error', 'page', 'pages', 'images', 'position']);

        $c->set(Infrastructure\Schema\Migrator::class, static fn(Container $c) => new Infrastructure\Schema\Migrator(
            $c->get(Logger::class),
        ));
        $c->set(Storage\DocumentRepository::class, static fn() => new Storage\DocumentRepository());
        $c->set(Storage\ImportRepository::class, static fn() => new Storage\ImportRepository());
        $c->set(Storage\ItemRepository::class, static fn() => new Storage\ItemRepository());
        $c->set(Import\PageStore::class, static fn(Container $c) => new Import\PageStore($c->get(Builder\Builders::class)));
        $c->set(Builder\Builders::class, static fn() => new Builder\Builders());
        $c->set(Import\ImageLibrary::class, static fn() => new Import\ImageLibrary());
        $c->set(Import\WorkFolder::class, static fn(Container $c) => new Import\WorkFolder($c->get(PluginInfo::class)));
        $c->set(Import\ImportLock::class, static fn(Container $c) => new Import\ImportLock($c->get(Import\WorkFolder::class)));
        $c->set(Import\SourceReader::class, static fn(Container $c) => new Import\SourceReader(
            $c->get(Import\WorkFolder::class),
            $c->get(Import\DocumentStore::class),
        ));
        $c->set(Import\DocumentStore::class, static fn(Container $c) => new Import\DocumentStore($c->get(Import\WorkFolder::class)));
        $c->set(Import\FileReading::class, static fn(Container $c) => new Import\FileReading(
            $c->get(Storage\ImportRepository::class),
            $c->get(Import\WorkFolder::class),
            $c->get(Import\DocumentStore::class),
            $c->get(Import\ImportLock::class),
            $c->get(Logger::class),
        ));
        $c->set(Import\UpdatePlanner::class, static fn(Container $c) => new Import\UpdatePlanner(
            $c->get(Storage\DocumentRepository::class),
            $c->get(Import\PageStore::class),
        ));
        $c->set(Import\PageComparison::class, static fn(Container $c) => new Import\PageComparison(
            $c->get(Storage\ImportRepository::class),
            $c->get(Storage\DocumentRepository::class),
            $c->get(Import\SourceReader::class),
            $c->get(Import\UpdatePlanner::class),
            $c->get(Import\PageStore::class),
            $c->get(Import\ImageLibrary::class),
        ));
        $c->set(Import\Publisher::class, static fn(Container $c) => new Import\Publisher($c->get(Storage\DocumentRepository::class)));
        $c->set(Import\ImportStarter::class, static fn(Container $c) => new Import\ImportStarter(
            $c->get(Storage\DocumentRepository::class),
            $c->get(Storage\ImportRepository::class),
            $c->get(Storage\ItemRepository::class),
            $c->get(Import\WorkFolder::class),
            $c->get(Import\SourceReader::class),
            $c->get(Import\UpdatePlanner::class),
            $c->get(Builder\Builders::class),
            $c->get(Logger::class),
        ));
        $c->set(Import\ImportRunner::class, static fn(Container $c) => new Import\ImportRunner(
            $c->get(Storage\DocumentRepository::class),
            $c->get(Storage\ImportRepository::class),
            $c->get(Storage\ItemRepository::class),
            $c->get(Import\PageStore::class),
            $c->get(Builder\Builders::class),
            $c->get(Import\ImageLibrary::class),
            $c->get(Import\WorkFolder::class),
            $c->get(Import\ImportLock::class),
            $c->get(Logger::class),
        ));
        $c->set(Import\ImportUndo::class, static fn(Container $c) => new Import\ImportUndo(
            $c->get(Storage\DocumentRepository::class),
            $c->get(Storage\ImportRepository::class),
            $c->get(Storage\ItemRepository::class),
            $c->get(Import\PageStore::class),
            $c->get(Import\WorkFolder::class),
            $c->get(Import\ImportRunner::class),
            $c->get(Import\ImportLock::class),
            $c->get(Logger::class),
        ));
        $c->set(Import\LinkDownloader::class, static fn(Container $c) => new Import\LinkDownloader(
            $c->get(Import\WorkFolder::class),
            $c->get(Logger::class),
        ));
        $c->set(Import\LinkImport::class, static fn(Container $c) => new Import\LinkImport(
            $c->get(Import\LinkDownloader::class),
            $c->get(Import\ImportStarter::class),
            $c->get(Storage\DocumentRepository::class),
        ));
        $c->set(Import\LinkMail::class, static fn(Container $c) => new Import\LinkMail(
            $c->get(PluginInfo::class),
            $c->get(Storage\DocumentRepository::class),
        ));
        $c->set(Import\LinkWatch::class, static fn(Container $c) => new Import\LinkWatch(
            $c->get(Hooks::class),
            $c->get(PluginInfo::class),
            $c->get(Storage\DocumentRepository::class),
            $c->get(Storage\ImportRepository::class),
            $c->get(Import\LinkDownloader::class),
            $c->get(Import\ImportStarter::class),
            $c->get(Import\FileReading::class),
            $c->get(Import\SourceReader::class),
            $c->get(Import\UpdatePlanner::class),
            $c->get(Import\ImportRunner::class),
            $c->get(Import\LinkMail::class),
            $c->get(Logger::class),
        ));
        $c->set(Import\ImportCleanup::class, static fn(Container $c) => new Import\ImportCleanup(
            $c->get(Hooks::class),
            $c->get(Storage\ImportRepository::class),
            $c->get(Import\WorkFolder::class),
        ));
        $c->set(Import\DeletedPages::class, static fn(Container $c) => new Import\DeletedPages(
            $c->get(Hooks::class),
            $c->get(Storage\DocumentRepository::class),
        ));
        $c->set(Api\ImportController::class, static fn(Container $c) => new Api\ImportController(
            $c->get(PluginInfo::class),
            $c->get(Import\WorkFolder::class),
            $c->get(Import\ImportStarter::class),
            $c->get(Import\FileReading::class),
            $c->get(Import\ImportRunner::class),
            $c->get(Import\ImportUndo::class),
            $c->get(Import\Publisher::class),
            $c->get(Import\PageComparison::class),
            $c->get(Import\LinkImport::class),
            $c->get(Import\LinkWatch::class),
            $c->get(Storage\DocumentRepository::class),
            $c->get(Logger::class),
        ));
        $c->set(Admin\DocumentsTab::class, static fn(Container $c) => new Admin\DocumentsTab(
            $c->get(PluginInfo::class),
            $c->get(Storage\DocumentRepository::class),
            $c->get(Storage\ImportRepository::class),
        ));
        $c->set(Admin\PreviewScreen::class, static fn(Container $c) => new Admin\PreviewScreen(
            $c->get(PluginInfo::class),
            $c->get(Import\FileReading::class),
            $c->get(Import\SourceReader::class),
            $c->get(Import\UpdatePlanner::class),
            $c->get(Storage\DocumentRepository::class),
            $c->get(Builder\Builders::class),
            $c->get(Logger::class),
        ));
        $c->set(Admin\DocumentScreen::class, static fn(Container $c) => new Admin\DocumentScreen(
            $c->get(PluginInfo::class),
            $c->get(Storage\DocumentRepository::class),
            $c->get(Storage\ImportRepository::class),
            $c->get(Import\ImportRunner::class),
        ));
        $c->set(Admin\SettingsPage::class, static fn(Container $c) => new Admin\SettingsPage(
            $c->get(PluginInfo::class),
            $c->get(AdminUi::class),
            $c->get(Admin\DocumentsTab::class),
            $c->get(Admin\PreviewScreen::class),
            $c->get(Admin\DocumentScreen::class),
            $c->get(Storage\ImportRepository::class),
            $c->get(SafeMode::class),
            $c->get(Diagnostics::class),
        ));
        $c->set(Api\StatusController::class, static fn(Container $c) => new Api\StatusController(
            $c->get(PluginInfo::class),
            $c->get(SafeMode::class),
            $c->get(DebugMode::class),
            $c->get(Logger::class),
        ));

        return $c;
    }

    /**
     * @return list<class-string<Module>>
     */
    public static function modules(PluginInfo $info): array
    {
        return [
            ...Kernel::modules($info),
            Infrastructure\Schema\Migrator::class,
            Admin\SettingsPage::class,
            Import\ImportCleanup::class,
            Import\DeletedPages::class,
            Import\LinkWatch::class,
            Api\StatusController::class,
            Api\ImportController::class,
        ];
    }
}
