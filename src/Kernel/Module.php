<?php

declare(strict_types=1);

namespace Fluko\DocImport\Kernel;

defined('ABSPATH') || exit;

/**
 * A unit of the plugin that owns a set of hooks.
 */
interface Module
{
    public function register(): void;
}
