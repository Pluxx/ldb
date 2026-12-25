<?php

declare(strict_types=1);

namespace Ldb\Tests\Unit\Setup;

use PHPUnit\Framework\TestCase;

/** Builds the single-file installer from a tiny release and runs it on the command line and over HTTP. */
final class InstallerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('ext-zip missing');
        }
        $this->dir = sys_get_temp_dir() . '/ldb_installer_' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        $this->build('9.1.0', ['src/Old.php' => '<?php // old', '.htaccess' => 'v1', 'public/.htaccess' => 'v1']);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    public function testInstallsAndUpgradesInPlace(): void
    {
        [$status, $output] = $this->cli();
        $this->assertSame(0, $status, $output);
        $this->assertFileExists($this->dir . '/ldb/src/Old.php');
        $this->assertFileDoesNotExist($this->dir . '/ldb/docs/screenshots/a.png');

        mkdir($this->dir . '/ldb/config');
        mkdir($this->dir . '/ldb/data');
        file_put_contents($this->dir . '/ldb/config/config.php', 'my config');
        file_put_contents($this->dir . '/ldb/data/record.json', 'my 2FA record');
        file_put_contents($this->dir . '/ldb/.htaccess', 'Require ip 10.0.0.0/8');
        $this->build('9.2.0', ['src/New.php' => '<?php // new', '.htaccess' => 'v2', 'public/.htaccess' => 'v1']);

        [$status, $output] = $this->cli();
        $this->assertSame(0, $status, $output);
        $this->assertStringContainsString('from 9.1.0 to 9.2.0', $output);
        $this->assertFileExists($this->dir . '/ldb/src/New.php');
        $this->assertFileDoesNotExist($this->dir . '/ldb/src/Old.php');
        $this->assertStringEqualsFile($this->dir . '/ldb/config/config.php', 'my config');
        $this->assertStringEqualsFile($this->dir . '/ldb/data/record.json', 'my 2FA record');
        $this->assertStringEqualsFile($this->dir . '/ldb/.htaccess', 'Require ip 10.0.0.0/8');
        $this->assertStringEqualsFile($this->dir . '/ldb/.htaccess.new', 'v2');
        $this->assertFileDoesNotExist($this->dir . '/ldb/public/.htaccess.new');
    }

    public function testRefusesUnsafeTargetsAndDamagedFiles(): void
    {
        mkdir($this->dir . '/ldb');
        $this->assertStringContainsString('already exists', $this->failingCli());
        mkdir($this->dir . '/ldb/src');
        file_put_contents($this->dir . '/ldb/src/Version.php', self::version('10.0.0'));
        $this->assertStringContainsString('newer than this installer', $this->failingCli());
        file_put_contents($this->dir . '/ldb/src/Version.php', self::version('9.0.0'));
        mkdir($this->dir . '/ldb/.git');
        $this->assertStringContainsString('git pull', $this->failingCli());

        $installer = (string) file_get_contents($this->dir . '/ldb-installer.php');
        file_put_contents($this->dir . '/ldb-installer.php', substr($installer, 0, -20));
        $this->assertStringContainsString('damaged', $this->failingCli(' --dir=other'));
        $this->assertFileDoesNotExist($this->dir . '/other');
    }

    public function testTheBrowserNeedsTheCodeFromTheServer(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $server = proc_open([PHP_BINARY, '-S', $address, '-t', $this->dir], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        try {
            for ($i = 0; $i < 100 && ($connection = @fsockopen('tcp://' . $address)) === false; $i++) {
                usleep(20000);
            }
            is_resource($connection) && fclose($connection);
            $this->assertStringContainsString('Installer code', $this->http($address, []));
            $form = ['step' => 'install', 'folder' => 'ldb', 'target' => 'new'];
            $this->assertStringContainsString('not correct', $this->http($address, ['code' => 'AAAAA'] + $form));
            $this->assertFileDoesNotExist($this->dir . '/ldb');

            $this->assertSame('', $this->http($address, [], 'ldb-installer-code.php'));
            preg_match('/installer: (\S+)/', (string) file_get_contents($this->dir . '/ldb-installer-code.php'), $code);
            $this->assertStringContainsString('Use only letters', $this->http($address, ['code' => $code[1], 'folder' => '../ldb'] + $form));
            $this->assertStringContainsString('LDB is installed', $this->http($address, ['code' => $code[1]] + $form));
            $this->assertFileExists($this->dir . '/ldb/src/Version.php');
            $this->assertFileDoesNotExist($this->dir . '/ldb-installer.php');
            $this->assertFileDoesNotExist($this->dir . '/ldb-installer-code.php');
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    /** @param array<string,string> $files */
    private function build(string $version, array $files): void
    {
        $zip = new \ZipArchive();
        $zip->open($this->dir . '/release.zip', \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addEmptyDir("ldb-$version");
        foreach ($files + ['src/Version.php' => self::version($version), 'docs/screenshots/a.png' => 'png'] as $path => $contents) {
            $zip->addFromString("ldb-$version/$path", $contents);
        }
        $zip->close();
        [$status, $output] = $this->runPhp('bin/build-installer', ' ' . escapeshellarg($this->dir . '/release.zip') . ' ' . escapeshellarg($this->dir . '/ldb-installer.php'), dirname(__DIR__, 3));
        $this->assertSame(0, $status, $output);
    }

    private static function version(string $version): string
    {
        return "<?php\nnamespace Ldb;\nclass Version { const VERSION = '$version'; }\n";
    }

    private function failingCli(string $arguments = ''): string
    {
        [$status, $output] = $this->cli($arguments);
        $this->assertSame(1, $status, $output);
        return $output;
    }

    /** @return array{0:int,1:string} */
    private function cli(string $arguments = ''): array
    {
        return $this->runPhp('ldb-installer.php', $arguments, $this->dir);
    }

    /** @return array{0:int,1:string} exit code and output */
    private function runPhp(string $script, string $arguments, string $dir): array
    {
        exec('cd ' . escapeshellarg($dir) . ' && ' . escapeshellarg(PHP_BINARY) . ' ' . $script . $arguments . ' 2>&1', $lines, $status);
        return [$status, implode("\n", $lines)];
    }

    /** @param array<string,string> $form */
    private function http(string $address, array $form, string $file = 'ldb-installer.php'): string
    {
        $options = ['ignore_errors' => true, 'timeout' => 10];
        if ($form !== []) {
            $options += ['method' => 'POST', 'header' => 'Content-Type: application/x-www-form-urlencoded', 'content' => http_build_query($form)];
        }
        return (string) file_get_contents("http://$address/$file", false, stream_context_create(['http' => $options]));
    }
}
