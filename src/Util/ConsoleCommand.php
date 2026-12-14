<?php

declare(strict_types=1);

namespace OpenColibri\Starter\Core\Util;

use OpenColibri\Starter\Core\App;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Places the console commands a package ships into the application in its layout.
 */
final readonly class ConsoleCommand
{
    /** Where a command goes when the application has none of its own: the Sylius-Standard layout. */
    public const string DEFAULT_DIRECTORY = 'src/Command';

    /** What a console command of the application contains. */
    private const array MARKERS = ['#[AsCommand('];

    /**
     * The path, relative to the application, of the command of src/ with this short name: where it is when it exists
     * (the developer may have moved it), else next to a command of src/ (one of a Command or Console directory first),
     * else in src/Command/.
     *
     * @throws \RuntimeException when several classes of src/ have this name
     */
    public static function path(App $app, string $name): string
    {
        return AppClass::find($app, $name) ?? self::directory($app) . '/' . $name . '.php';
    }

    /**
     * The directory of src/ where the application keeps its console commands.
     */
    public static function directory(App $app): string
    {
        $commands = [];

        foreach (self::MARKERS as $marker) {
            $commands = [...$commands, ...AppClass::containing($app, $marker)];
        }

        $commands = array_values(array_unique($commands));
        sort($commands);

        usort($commands, static fn(string $a, string $b): int => self::inCommandDirectory($b) <=> self::inCommandDirectory($a));

        return isset($commands[0]) ? \dirname($commands[0]) : self::DEFAULT_DIRECTORY;
    }

    /**
     * Copies a command the package ships, written in the App\Command namespace, to its place in the application, in
     * the namespace of that place. Returns the path it is at, relative to the application, and whether it changed.
     *
     * @return array{string, bool}
     */
    public static function install(App $app, string $source): array
    {
        $filesystem = new Filesystem();
        $path = self::path($app, basename($source, '.php'));
        $shipped = $filesystem->readFile($source);
        $code = preg_replace('/^namespace App\\\Command;$/m', 'namespace ' . AppClass::namespaceOf($app, $path) . ';', $shipped, 1) ?? $shipped;
        $target = $app->directory() . '/' . $path;

        if (is_file($target) && $filesystem->readFile($target) === $code) {
            return [$path, false];
        }

        $filesystem->dumpFile($target, $code);

        return [$path, true];
    }

    private static function inCommandDirectory(string $path): bool
    {
        return 1 === preg_match('#/(Command|Console)(/|$)#i', \dirname($path));
    }
}
