<?php

declare(strict_types=1);

namespace OpenColibri\Starter\Core\Tests\Unit\Util;

use OpenColibri\Starter\Core\App;
use OpenColibri\Starter\Core\Util\ConsoleCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(ConsoleCommand::class)]
final class ConsoleCommandTest extends TestCase
{
    private const string SHIPPED = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace App\Command;

        final class AcmeCommand
        {
        }

        PHP;

    private string $root;

    private Filesystem $filesystem;

    private App $app;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/castor-console-command-' . uniqid('', true);
        $this->filesystem = new Filesystem();
        $this->filesystem->mkdir($this->root);
        $this->filesystem->dumpFile($this->root . '/shipped/AcmeCommand.php', self::SHIPPED);
        $this->app = new App('app', $this->root . '/app');
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->root);
    }

    public function testItPlacesACommandInTheSyliusStandardLayout(): void
    {
        $this->filesystem->dumpFile($this->root . '/app/src/Kernel.php', '<?php');

        static::assertSame('src/Command/AcmeCommand.php', ConsoleCommand::path($this->app, 'AcmeCommand'));
    }

    public function testItKeepsACommandWhereTheDeveloperMovedIt(): void
    {
        $this->filesystem->dumpFile($this->root . '/app/src/Shared/Cli/AcmeCommand.php', '<?php');

        static::assertSame('src/Shared/Cli/AcmeCommand.php', ConsoleCommand::path($this->app, 'AcmeCommand'));
    }

    public function testItPlacesACommandNextToTheCommandsOfTheApplication(): void
    {
        $this->filesystem->dumpFile($this->root . '/app/src/Catalog/Infrastructure/ImportListener.php', '<?php #[AsCommand(name: "app:noise")]');
        $this->filesystem->dumpFile($this->root . '/app/src/Shared/Infrastructure/Console/PurgeCommand.php', '<?php #[AsCommand(name: "app:purge")]');

        static::assertSame('src/Shared/Infrastructure/Console/AcmeCommand.php', ConsoleCommand::path($this->app, 'AcmeCommand'));
    }

    public function testItInstallsTheCommandInTheNamespaceOfItsPlace(): void
    {
        $this->filesystem->dumpFile($this->root . '/app/composer.json', '{"autoload": {"psr-4": {"Acme\\\\Shop\\\\": "src/"}}}');
        $this->filesystem->dumpFile($this->root . '/app/src/Shared/Console/PurgeCommand.php', '<?php #[AsCommand(name: "app:purge")]');

        static::assertSame(['src/Shared/Console/AcmeCommand.php', true], ConsoleCommand::install($this->app, $this->root . '/shipped/AcmeCommand.php'));
        static::assertSame(
            str_replace('namespace App\Command;', 'namespace Acme\Shop\Shared\Console;', self::SHIPPED),
            file_get_contents($this->root . '/app/src/Shared/Console/AcmeCommand.php'),
        );

        // Up to date: left as it is.
        static::assertSame(['src/Shared/Console/AcmeCommand.php', false], ConsoleCommand::install($this->app, $this->root . '/shipped/AcmeCommand.php'));
    }

    public function testItInstallsEveryCommandAPackageShips(): void
    {
        $this->filesystem->dumpFile($this->root . '/app/composer.json', '{"autoload": {"psr-4": {"App\\\\": "src/"}}}');
        $this->filesystem->dumpFile($this->root . '/app/src/Shared/Console/PurgeCommand.php', '<?php #[AsCommand(name: "app:purge")]');
        $this->filesystem->dumpFile($this->root . '/resources/src/Command/AcmeCommand.php', self::SHIPPED);
        $this->filesystem->dumpFile($this->root . '/resources/src/Entity/Acme.php', '<?php');

        static::assertTrue(ConsoleCommand::installShipped($this->app, $this->root . '/resources'));
        static::assertSame(
            str_replace('namespace App\Command;', 'namespace App\Shared\Console;', self::SHIPPED),
            file_get_contents($this->root . '/app/src/Shared/Console/AcmeCommand.php'),
        );
        static::assertFileDoesNotExist($this->root . '/app/src/Entity/Acme.php');
        static::assertFalse(ConsoleCommand::installShipped($this->app, $this->root . '/resources'));
    }

    public function testItTellsTheCommandsAPackageShips(): void
    {
        static::assertTrue(ConsoleCommand::isShipped('src/Command/AcmeCommand.php'));
        static::assertFalse(ConsoleCommand::isShipped('src/Fixture/AcmeFixture.php'));
        static::assertFalse(ConsoleCommand::isShipped('config/src/Command/acme.yaml'));
    }

    public function testItKeepsTheShippedNamespaceInTheSyliusStandardLayout(): void
    {
        $this->filesystem->dumpFile($this->root . '/app/composer.json', '{"autoload": {"psr-4": {"App\\\\": "src/"}}}');

        ConsoleCommand::install($this->app, $this->root . '/shipped/AcmeCommand.php');

        static::assertSame(self::SHIPPED, file_get_contents($this->root . '/app/src/Command/AcmeCommand.php'));
    }
}
