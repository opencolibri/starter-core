<?php

declare(strict_types=1);

namespace OpenColibri\Starter\Core\Util;

use OpenColibri\Starter\Core\App;
use Symfony\Component\Finder\Finder;

/**
 * Finds a class of the application wherever it lives under src/, for the classes a task generates once and changes
 * afterwards: the developer may move them to another directory (and namespace) of src/.
 */
final readonly class AppClass
{
    /**
     * The path, relative to the application, of the class of src/ with this short name (PSR-4: its file name), or
     * null when there is none.
     *
     * @throws \RuntimeException when several classes of src/ have this name
     */
    public static function find(App $app, string $name): ?string
    {
        $directory = $app->directory() . '/src';

        if (!is_dir($directory)) {
            return null;
        }

        $paths = [];

        foreach ((new Finder())->files()->in($directory)->name($name . '.php')->sortByName() as $file) {
            $paths[] = 'src/' . $file->getRelativePathname();
        }

        if (\count($paths) > 1) {
            throw new \RuntimeException(\sprintf('Several classes of src/ are named "%s": %s.', $name, implode(', ', $paths)));
        }

        return $paths[0] ?? null;
    }

    /**
     * The paths, relative to the application, of the PHP files of src/ that contain this text.
     *
     * @return list<string>
     */
    public static function containing(App $app, string $text): array
    {
        $directory = $app->directory() . '/src';

        if (!is_dir($directory)) {
            return [];
        }

        $paths = [];

        foreach ((new Finder())->files()->in($directory)->name('*.php')->contains($text)->sortByName() as $file) {
            $paths[] = 'src/' . $file->getRelativePathname();
        }

        return $paths;
    }

    /**
     * The namespace of a file of src/, by the PSR-4 autoload of the application (App\ on src/ in sylius-standard, and
     * when the application has no composer.json).
     *
     * @throws \InvalidArgumentException when the file is not in src/, or in no PSR-4 directory of the application
     */
    public static function namespaceOf(App $app, string $path): string
    {
        $directory = \dirname($path);

        if ('src' !== $directory && !str_starts_with($directory, 'src/')) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a file of src/.', $path));
        }

        $found = null;

        foreach (self::psr4($app) as $prefix => $directories) {
            foreach ((array) $directories as $base) {
                $base = trim(preg_replace('#^\./#', '', $base) ?? $base, '/');

                if ($base !== $directory && !str_starts_with($directory, $base . '/') && '' !== $base) {
                    continue;
                }

                // The most specific directory wins: App\Tests\ on src/Tests over App\ on src.
                if (null === $found || \strlen($base) > \strlen($found[1])) {
                    $found = [$prefix, $base];
                }
            }
        }

        if (null === $found) {
            throw new \InvalidArgumentException(\sprintf('"%s" is in no PSR-4 directory of composer.json.', $path));
        }

        [$prefix, $base] = $found;
        $relative = '' === $base ? $directory : ltrim(substr($directory, \strlen($base)), '/');

        return trim(trim($prefix, '\\') . '\\' . str_replace('/', '\\', $relative), '\\');
    }

    /**
     * @return array<string, string|list<string>>
     */
    private static function psr4(App $app): array
    {
        $file = $app->directory() . '/composer.json';

        if (!is_file($file)) {
            return ['App\\' => 'src/'];
        }

        $composer = json_decode((string) file_get_contents($file), true, flags: \JSON_THROW_ON_ERROR);
        $psr4 = \is_array($composer) ? ($composer['autoload']['psr-4'] ?? []) : [];

        return \is_array($psr4) ? $psr4 : [];
    }
}
