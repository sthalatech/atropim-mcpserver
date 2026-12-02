<?php

declare(strict_types=1);

namespace Mcp;

use Atro\Core\ModuleManager\AfterInstallAfterDelete;

/**
 * Core runs module migrations only on updates, never on the first install, so run them here once.
 * Every migration is idempotent.
 */
class Event extends AfterInstallAfterDelete
{
    public function afterInstall(): void
    {
        $container = $this->getContainer();
        $files = glob(__DIR__ . '/Migrations/V*Dot*Dot*.php') ?: [];
        $classes = array_map(fn (string $f): string => basename($f, '.php'), $files);
        natsort($classes);
        foreach ($classes as $class) {
            $fqcn = '\\Mcp\\Migrations\\' . $class;
            $migration = new $fqcn($container->get('pdo'), $container->get('config'), $container->get('schema'));
            $migration->up();
        }
    }
}
