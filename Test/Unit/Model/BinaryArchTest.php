<?php
declare(strict_types=1);

/**
 * Standalone check of the architecture choice in Model/Binary.php (no PHPUnit, no Magento needed):
 *   php app/code/Storeframe/Rustpack/Test/Unit/Model/BinaryArchTest.php
 * Exit code 0 when every case passes, 1 otherwise.
 */

namespace Magento\Framework\Component {
    if (!class_exists(ComponentRegistrar::class, false)) {
        class ComponentRegistrar
        {
            public const MODULE = 'module';

            public function __construct(private readonly string $dir = '')
            {
            }

            public function getPath(string $type, string $name): string
            {
                return $this->dir;
            }
        }
    }
}

namespace {
    use Magento\Framework\Component\ComponentRegistrar;
    use Storeframe\Rustpack\Model\Binary;

    require_once __DIR__ . '/../../../Model/Binary.php';

    $failures = 0;
    $checks = 0;
    $check = static function (string $name, mixed $expected, mixed $actual) use (&$failures, &$checks): void {
        $checks++;
        if ($expected !== $actual) {
            $failures++;
            fwrite(STDERR, sprintf("FAIL %s\n  expected %s\n  actual   %s\n", $name, var_export($expected, true), var_export($actual, true)));
        }
    };

    $moduleDir = sys_get_temp_dir() . '/rustpack-binary-test-' . bin2hex(random_bytes(4));
    mkdir($moduleDir . '/bin', 0700, true);
    register_shutdown_function(static function () use ($moduleDir): void {
        foreach (glob($moduleDir . '/bin/*') ?: [] as $f) {
            unlink($f);
        }
        rmdir($moduleDir . '/bin');
        rmdir($moduleDir);
    });
    $make = static fn(string $machine): Binary => new Binary(new ComponentRegistrar($moduleDir), $machine);

    // The mapping: each architecture name picks its own file.
    foreach (['x86_64' => 'x86_64', 'amd64' => 'x86_64', 'aarch64' => 'aarch64', 'arm64' => 'aarch64'] as $uname => $arch) {
        $check("path for $uname", $moduleDir . '/bin/rustpack-' . $arch, $make($uname)->path());
    }
    // Case does not matter (Windows-style names), anything else is unknown.
    $check('path for AMD64', $moduleDir . '/bin/rustpack-x86_64', $make('AMD64')->path());
    $check('path for ARM64', $moduleDir . '/bin/rustpack-aarch64', $make('ARM64')->path());

    // An unknown architecture: no build, and the reason names the architecture.
    foreach (['riscv64', 'i686', 'armv7l', 'ppc64le', 's390x', ''] as $uname) {
        $problem = $make($uname)->problem();
        $check("problem for unknown '$uname'", sprintf('no rustpack build for architecture "%s" (supported: x86_64, aarch64)', $uname), $problem);
        $check("version for unknown '$uname' does not run anything", null, $make($uname)->version());
    }

    // Default machine = php_uname('m'): the same answer as passing it explicitly.
    $default = new Binary(new ComponentRegistrar($moduleDir));
    $check('default machine', $make(php_uname('m'))->path(), $default->path());

    // A known architecture whose file is absent says which file.
    $check('x86_64 file missing', 'binary missing: ' . $moduleDir . '/bin/rustpack-x86_64', $make('x86_64')->problem());

    // End to end with stand-in binaries: each one has its own pin, and only its own file counts.
    $stand = static function (string $arch, string $version) use ($moduleDir): void {
        $file = $moduleDir . '/bin/rustpack-' . $arch;
        file_put_contents($file, "#!/bin/sh\necho '$version'\n");
        chmod($file, 0755);
        file_put_contents($file . '.sha256', hash_file('sha256', $file) . "  rustpack-$arch\n");
    };
    $stand('x86_64', Binary::ACCEPTED_VERSION);
    $stand('aarch64', Binary::ACCEPTED_VERSION);
    $check('x86_64 usable', null, $make('amd64')->problem());
    $check('aarch64 usable', null, $make('arm64')->problem());
    $check('version via aarch64 file', Binary::ACCEPTED_VERSION, $make('aarch64')->version());

    file_put_contents($moduleDir . '/bin/rustpack-aarch64', "#!/bin/sh\necho tampered\n");
    $check('aarch64 sha differs', 'binary sha256 differs from bin/rustpack-aarch64.sha256', $make('aarch64')->problem());
    $check('x86_64 unaffected by aarch64 file', null, $make('x86_64')->problem());

    $stand('aarch64', 'rustpack 0.0.1 (manifest format 1)');
    $check(
        'wrong version refused',
        sprintf('binary version "rustpack 0.0.1 (manifest format 1)" is not the accepted "%s"', Binary::ACCEPTED_VERSION),
        $make('aarch64')->problem()
    );

    unlink($moduleDir . '/bin/rustpack-x86_64.sha256');
    $check('missing pin', 'bin/rustpack-x86_64.sha256 missing or invalid', $make('x86_64')->problem());

    // --- the arguments of a build: a stand-in binary that prints what it was handed, one per line
    $file = $moduleDir . '/bin/rustpack-x86_64';
    file_put_contents($file, "#!/bin/sh\nprintf '%s\\n' \"\$@\"\n");
    chmod($file, 0755);
    $args = static fn(array $r): array => explode("\n", trim($r['stdout']));
    $deploy = ['build', '--root', '/r', '--area', 'adminhtml', '--theme', 'Acme/backend', '--threads', '2'];
    $check('build, the deploy call', [...$deploy, '--locale', 'en_US', '--locale', 'nl_NL'],
        $args($make('x86_64')->build('/r', 'adminhtml', 'Acme/backend', ['en_US', 'nl_NL'], 2)));
    $check('build, the deploy call with the previous release', [...$deploy, '--previous', '/p', '--locale', 'en_US'],
        $args($make('x86_64')->build('/r', 'adminhtml', 'Acme/backend', ['en_US'], 2, '/p')));
    $check('build, threads below 1 become 1', '1', $args($make('x86_64')->build('/r', 'adminhtml', 'Acme/backend', [], 0))[8]);

    echo $checks - $failures . " of $checks checks passed\n";
    exit($failures === 0 ? 0 : 1);
}
