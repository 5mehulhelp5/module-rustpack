<?php
declare(strict_types=1);

namespace Storeframe\Rustpack\Test\Unit\Model;

use Magento\Framework\Component\ComponentRegistrar;
use PHPUnit\Framework\TestCase;
use Storeframe\Rustpack\Model\Binary;

/**
 * The architecture choice, the pin and version checks and the build arguments of Model/Binary.php,
 * with stand-in binaries (shell scripts) in a temporary module folder.
 */
class BinaryArchTest extends TestCase
{
    /** @var string */
    private string $moduleDir;

    protected function setUp(): void
    {
        $this->moduleDir = sys_get_temp_dir() . '/rustpack-binary-test-' . bin2hex(random_bytes(4));
        mkdir($this->moduleDir . '/bin', 0700, true);
    }

    protected function tearDown(): void
    {
        putenv('RUSTPACK_SWITCHES');
        putenv('RUSTPACK_TEST_PARENT');
        foreach (glob($this->moduleDir . '/bin/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->moduleDir . '/bin');
        rmdir($this->moduleDir);
    }

    /**
     * A Binary over a component registrar that places the module in the temporary folder.
     *
     * @param string|null $machine
     * @return Binary
     */
    private function make(?string $machine): Binary
    {
        $registrar = $this->createStub(ComponentRegistrar::class);
        $registrar->method('getPath')->willReturn($this->moduleDir);
        return $machine === null ? new Binary($registrar) : new Binary($registrar, $machine);
    }

    /**
     * A stand-in binary that prints `$version`, with a matching pin.
     *
     * @param string $arch
     * @param string $version
     * @return void
     */
    private function stand(string $arch, string $version): void
    {
        $file = $this->moduleDir . '/bin/rustpack-' . $arch;
        file_put_contents($file, "#!/bin/sh\necho '$version'\n");
        chmod($file, 0755);
        file_put_contents($file . '.sha256', hash_file('sha256', $file) . "  rustpack-$arch\n");
    }

    public function testEachArchitectureNamePicksItsOwnFile(): void
    {
        $map = ['x86_64' => 'x86_64', 'amd64' => 'x86_64', 'aarch64' => 'aarch64', 'arm64' => 'aarch64'];
        foreach ($map as $uname => $arch) {
            self::assertSame(
                $this->moduleDir . '/bin/rustpack-' . $arch,
                $this->make($uname)->path(),
                "path for $uname"
            );
        }
        // case does not matter (Windows-style names)
        self::assertSame($this->moduleDir . '/bin/rustpack-x86_64', $this->make('AMD64')->path(), 'path for AMD64');
        self::assertSame($this->moduleDir . '/bin/rustpack-aarch64', $this->make('ARM64')->path(), 'path for ARM64');
    }

    public function testUnknownArchitectureHasNoBuildAndRunsNothing(): void
    {
        foreach (['riscv64', 'i686', 'armv7l', 'ppc64le', 's390x', ''] as $uname) {
            self::assertSame(
                sprintf('no rustpack build for architecture "%s" (supported: x86_64, aarch64)', $uname),
                $this->make($uname)->problem(),
                "problem for unknown '$uname'"
            );
            self::assertNull($this->make($uname)->version(), "version for unknown '$uname' does not run anything");
        }
    }

    public function testDefaultMachineIsPhpUname(): void
    {
        self::assertSame($this->make(php_uname('m'))->path(), $this->make(null)->path(), 'default machine');
    }

    public function testPinsAndVersionsPerFile(): void
    {
        self::assertSame(
            'binary missing: ' . $this->moduleDir . '/bin/rustpack-x86_64',
            $this->make('x86_64')->problem(),
            'x86_64 file missing'
        );

        // each stand-in has its own pin, and only its own file counts
        $this->stand('x86_64', Binary::ACCEPTED_VERSION);
        $this->stand('aarch64', Binary::ACCEPTED_VERSION);
        self::assertNull($this->make('amd64')->problem(), 'x86_64 usable');
        self::assertNull($this->make('arm64')->problem(), 'aarch64 usable');
        self::assertSame(Binary::ACCEPTED_VERSION, $this->make('aarch64')->version(), 'version via aarch64 file');

        file_put_contents($this->moduleDir . '/bin/rustpack-aarch64', "#!/bin/sh\necho tampered\n");
        self::assertSame(
            'binary sha256 differs from bin/rustpack-aarch64.sha256',
            $this->make('aarch64')->problem(),
            'aarch64 sha differs'
        );
        self::assertNull($this->make('x86_64')->problem(), 'x86_64 unaffected by aarch64 file');

        $this->stand('aarch64', 'rustpack 0.0.1 (manifest format 1)');
        self::assertSame(
            sprintf(
                'binary version "rustpack 0.0.1 (manifest format 1)" is not the accepted "%s"',
                Binary::ACCEPTED_VERSION
            ),
            $this->make('aarch64')->problem(),
            'wrong version refused'
        );

        unlink($this->moduleDir . '/bin/rustpack-x86_64.sha256');
        self::assertSame(
            'bin/rustpack-x86_64.sha256 missing or invalid',
            $this->make('x86_64')->problem(),
            'missing pin'
        );
    }

    public function testBuildArguments(): void
    {
        // a stand-in binary that prints what it was handed, one per line
        $file = $this->moduleDir . '/bin/rustpack-x86_64';
        file_put_contents($file, "#!/bin/sh\nprintf '%s\\n' \"\$@\"\n");
        chmod($file, 0755);
        $args = static fn(array $r): array => explode("\n", trim($r['stdout']));
        $deploy = ['build', '--root', '/r', '--area', 'adminhtml', '--theme', 'Acme/backend', '--threads', '2'];
        $binary = $this->make('x86_64');

        self::assertSame(
            [...$deploy, '--locale', 'en_US', '--locale', 'nl_NL'],
            $args($binary->build('/r', 'adminhtml', 'Acme/backend', ['en_US', 'nl_NL'], 2)),
            'build, the deploy call'
        );
        self::assertSame(
            [...$deploy, '--previous', '/p', '--locale', 'en_US'],
            $args($binary->build('/r', 'adminhtml', 'Acme/backend', ['en_US'], 2, '/p')),
            'build, the deploy call with the previous release'
        );
        self::assertSame(
            '1',
            $args($binary->build('/r', 'adminhtml', 'Acme/backend', [], 0))[8],
            'build, threads below 1 become 1'
        );
    }

    public function testSwitchesReachTheBinaryAsItsOwnEnvironment(): void
    {
        // a stand-in that prints the switches and one other variable of its environment
        $file = $this->moduleDir . '/bin/rustpack-x86_64';
        file_put_contents($file, "#!/bin/sh\nprintf '%s|%s' \"\$RUSTPACK_SWITCHES\" \"\$RUSTPACK_TEST_PARENT\"\n");
        chmod($file, 0755);
        // the parent process already holds another value of the switches
        putenv('RUSTPACK_SWITCHES=parent');
        putenv('RUSTPACK_TEST_PARENT=kept');
        $binary = $this->make('x86_64');

        $switches = 'template_guard=1,grid_data_once=0';
        $handed = $binary->build('/r', 'adminhtml', 'Acme/backend', ['en_US'], 2, null, $switches);
        $without = $binary->build('/r', 'adminhtml', 'Acme/backend', ['en_US'], 2);
        self::assertSame(
            [
                'template_guard=1,grid_data_once=0|kept',
                'parent|kept',
                'parent|kept',
                'parent',
            ],
            [$handed['stdout'], $without['stdout'], $binary->version(), getenv('RUSTPACK_SWITCHES')],
            'new: the switches replace an inherited value in the binary\'s environment only, the rest is inherited'
        );
    }
}
