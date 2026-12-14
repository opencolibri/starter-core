<?php

declare(strict_types=1);

namespace OpenColibri\Starter\Core\Tests\Unit\Util;

use OpenColibri\Starter\Core\App;
use OpenColibri\Starter\Core\Util\AdminMenu;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(AdminMenu::class)]
final class AdminMenuTest extends TestCase
{
    private string $root;

    private Filesystem $filesystem;

    private App $app;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/castor-admin-menu-' . uniqid('', true);
        $this->filesystem = new Filesystem();
        $this->filesystem->mkdir($this->root);
        $this->app = new App('app', $this->root);
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->root);
    }

    public function testItPlacesAListenerInTheSyliusStandardLayout(): void
    {
        $this->filesystem->dumpFile($this->root . '/src/Kernel.php', '<?php');

        static::assertSame('src/Menu/Admin/RemoveMenuItemsListener.php', AdminMenu::listenerPath($this->app, 'RemoveMenuItemsListener'));
    }

    public function testItKeepsAListenerWhereTheDeveloperMovedIt(): void
    {
        $this->filesystem->dumpFile($this->root . '/src/Admin/Menu/AdminMenuListener.php', "<?php #[AsEventListener(event: 'sylius.menu.admin.main')]");
        $this->filesystem->dumpFile($this->root . '/src/Shared/Ui/RemoveMenuItemsListener.php', '<?php');

        static::assertSame('src/Shared/Ui/RemoveMenuItemsListener.php', AdminMenu::listenerPath($this->app, 'RemoveMenuItemsListener'));
    }

    public function testItPlacesAListenerNextToTheAdminMenuListenersOfTheApplication(): void
    {
        $this->filesystem->dumpFile($this->root . '/src/Shared/Infrastructure/Sylius/Admin/Menu/AdminMenuListener.php', "<?php #[AsEventListener(event: 'sylius.menu.admin.main')]");

        static::assertSame('src/Shared/Infrastructure/Sylius/Admin/Menu/MediaLibraryMenuListener.php', AdminMenu::listenerPath($this->app, 'MediaLibraryMenuListener'));
    }

    public function testItRecognizesTheEventConstant(): void
    {
        $this->filesystem->dumpFile($this->root . '/src/Ui/Admin/MenuListener.php', '<?php #[AsEventListener(event: MainMenuBuilder::EVENT_NAME)]');

        static::assertSame('src/Ui/Admin', AdminMenu::directory($this->app));
    }

    public function testItPrefersAMenuDirectory(): void
    {
        $this->filesystem->dumpFile($this->root . '/src/EventListener/ChannelAdminMenuListener.php', "<?php #[AsEventListener(event: 'sylius.menu.admin.main')]");
        $this->filesystem->dumpFile($this->root . '/src/Shop/Menu/AdminMenuListener.php', "<?php #[AsEventListener(event: 'sylius.menu.admin.main')]");

        static::assertSame('src/Shop/Menu', AdminMenu::directory($this->app));
    }

    public function testItIgnoresListenersOfOtherMenus(): void
    {
        $this->filesystem->dumpFile($this->root . '/src/Shop/Menu/AccountMenuListener.php', "<?php #[AsEventListener(event: 'sylius.menu.shop.account')]");

        static::assertSame(AdminMenu::DEFAULT_DIRECTORY, AdminMenu::directory($this->app));
    }
}
