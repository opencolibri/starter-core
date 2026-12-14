<?php

declare(strict_types=1);

namespace OpenColibri\Starter\Core\Util;

use OpenColibri\Starter\Core\App;

/**
 * Places the admin menu listeners a task generates in the layout of the application.
 */
final readonly class AdminMenu
{
    /** Where a listener goes when the application has none of its own: the Sylius-Standard layout. */
    public const string DEFAULT_DIRECTORY = 'src/Menu/Admin';

    /** What a class listening to the main admin menu contains. */
    private const array EVENTS = ["'sylius.menu.admin.main'", '"sylius.menu.admin.main"', 'MainMenuBuilder::EVENT_NAME'];

    /**
     * The path, relative to the application, of the listener of src/ with this short name: where it is when it exists
     * (the developer may have moved it), else next to a class of src/ listening to the main admin menu (one of a Menu
     * directory first), else in src/Menu/Admin/.
     *
     * @throws \RuntimeException when several classes of src/ have this name
     */
    public static function listenerPath(App $app, string $name): string
    {
        return AppClass::find($app, $name) ?? self::directory($app) . '/' . $name . '.php';
    }

    /**
     * The directory of src/ where the application keeps its admin menu listeners.
     */
    public static function directory(App $app): string
    {
        $listeners = [];

        foreach (self::EVENTS as $event) {
            $listeners = [...$listeners, ...AppClass::containing($app, $event)];
        }

        $listeners = array_values(array_unique($listeners));
        sort($listeners);

        // A listener of a Menu directory (src/Menu/Admin, src/Admin/Menu…) over one of a generic EventListener directory.
        usort($listeners, static fn(string $a, string $b): int => self::inMenuDirectory($b) <=> self::inMenuDirectory($a));

        return isset($listeners[0]) ? \dirname($listeners[0]) : self::DEFAULT_DIRECTORY;
    }

    private static function inMenuDirectory(string $path): bool
    {
        return 1 === preg_match('#/Menu(/|$)#i', \dirname($path));
    }
}
