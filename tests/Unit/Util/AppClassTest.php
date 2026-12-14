<?php

declare(strict_types=1);

namespace OpenColibri\Starter\Core\Tests\Unit\Util;

use OpenColibri\Starter\Core\App;
use OpenColibri\Starter\Core\Util\AppClass;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(AppClass::class)]
final class AppClassTest extends TestCase
{
    private string $root;

    private Filesystem $filesystem;

    private App $app;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/castor-app-class-' . uniqid('', true);
        $this->filesystem = new Filesystem();
        $this->filesystem->mkdir($this->root);
        $this->app = new App('app', $this->root);
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->root);
    }

    public function testItFindsTheClassWhereverItLives(): void
    {
        $this->filesystem->dumpFile($this->root . '/src/Shared/Infrastructure/Sylius/Admin/Menu/RemoveMenuItemsListener.php', '<?php');

        static::assertSame('src/Shared/Infrastructure/Sylius/Admin/Menu/RemoveMenuItemsListener.php', AppClass::find($this->app, 'RemoveMenuItemsListener'));
    }

    public function testItFindsNoClassInAnApplicationWithoutIt(): void
    {
        static::assertNull(AppClass::find($this->app, 'RemoveMenuItemsListener'));

        $this->filesystem->dumpFile($this->root . '/src/Menu/Admin/AdminMenuListener.php', '<?php');

        static::assertNull(AppClass::find($this->app, 'RemoveMenuItemsListener'));
    }

    public function testItFailsWhenSeveralClassesHaveTheName(): void
    {
        $this->filesystem->dumpFile($this->root . '/src/Menu/Admin/RemoveMenuItemsListener.php', '<?php');
        $this->filesystem->dumpFile($this->root . '/src/Admin/Menu/RemoveMenuItemsListener.php', '<?php');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Several classes of src/ are named "RemoveMenuItemsListener"');

        AppClass::find($this->app, 'RemoveMenuItemsListener');
    }

    public function testItFindsTheFilesContainingAText(): void
    {
        $this->filesystem->dumpFile($this->root . '/src/Admin/Menu/ContentMenuListener.php', "<?php ['route' => 'joli_media_sylius_admin_explore'];");
        $this->filesystem->dumpFile($this->root . '/src/Menu/Admin/RemoveMenuItemsListener.php', '<?php');

        static::assertSame(['src/Admin/Menu/ContentMenuListener.php'], AppClass::containing($this->app, "'joli_media_sylius_admin_explore'"));
        static::assertSame([], AppClass::containing($this->app, 'sylius_admin_dashboard'));
    }

    public function testItGivesTheNamespaceOfAFileOfSrc(): void
    {
        $this->filesystem->dumpFile($this->root . '/composer.json', '{"autoload": {"psr-4": {"App\\\\": "src/"}}}');

        static::assertSame('App\\Menu\\Admin', AppClass::namespaceOf($this->app, 'src/Menu/Admin/RemoveMenuItemsListener.php'));
        static::assertSame('App', AppClass::namespaceOf($this->app, 'src/Kernel.php'));
    }

    public function testItAssumesTheSyliusStandardNamespaceWithoutComposerJson(): void
    {
        static::assertSame('App\\Menu\\Admin', AppClass::namespaceOf($this->app, 'src/Menu/Admin/RemoveMenuItemsListener.php'));
    }

    public function testItGivesTheNamespaceOfTheMostSpecificPsr4Directory(): void
    {
        $this->filesystem->dumpFile($this->root . '/composer.json', (string) json_encode(['autoload' => ['psr-4' => [
            'Acme\\Shop\\' => './src',
            'Acme\\Catalog\\' => ['lib/', 'src/Domain/Catalog/'],
        ]]]));

        static::assertSame('Acme\\Shop\\Admin\\Menu', AppClass::namespaceOf($this->app, 'src/Admin/Menu/RemoveMenuItemsListener.php'));
        static::assertSame('Acme\\Catalog\\Infrastructure\\Menu', AppClass::namespaceOf($this->app, 'src/Domain/Catalog/Infrastructure/Menu/RemoveMenuItemsListener.php'));
        static::assertSame('Acme\\Catalog', AppClass::namespaceOf($this->app, 'src/Domain/Catalog/CatalogMenuListener.php'));
    }

    public function testItRejectsAFileOutsideThePsr4Directories(): void
    {
        $this->filesystem->dumpFile($this->root . '/composer.json', '{"autoload": {"psr-4": {"App\\\\": "src/App/"}}}');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('in no PSR-4 directory');

        AppClass::namespaceOf($this->app, 'src/Menu/Admin/RemoveMenuItemsListener.php');
    }

    public function testItRejectsAFileOutsideSrc(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        AppClass::namespaceOf($this->app, 'config/bundles.php');
    }
}
