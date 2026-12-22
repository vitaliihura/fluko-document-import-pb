<?php

declare(strict_types=1);

namespace Fluko\DocImport\Infrastructure\Import;

use Fluko\DocImport\Domain\Import\ImportState;
use Fluko\DocImport\Infrastructure\Storage\ImportRepository;
use Fluko\DocImport\Kernel\DailyCron;
use Fluko\DocImport\Kernel\Hooks;
use Fluko\DocImport\Kernel\Module;

defined('ABSPATH') || exit;

/** Uploaded documents may be confidential, so a forgotten import does not keep one. */
final class ImportCleanup implements Module
{
    private const KEEP = 3 * DAY_IN_SECONDS;

    public function __construct(
        private readonly Hooks $hooks,
        private readonly ImportRepository $imports,
        private readonly WorkFolder $folder,
    ) {}

    public function register(): void
    {
        $this->hooks->action(DailyCron::HOOK, function (): void {
            foreach ($this->imports->abandoned(self::KEEP) as $import) {
                $this->folder->delete($import->workFile);

                if (in_array($import->state, [ImportState::Reading, ImportState::Preview], true)) {
                    $this->imports->delete($import->id);
                } else {
                    $this->imports->forgetFile($import->id);
                }
            }

            $this->folder->deleteOlderThan(self::KEEP);
        });
    }
}
