<?php

declare(strict_types=1);

namespace Ldb\Tests\Unit\Setup;

use Ldb\Config;
use Ldb\Setup\ConfigFile;
use PHPUnit\Framework\TestCase;

final class ConfigFileTest extends TestCase
{
    public function testWrittenFileLoadsAsTheSameConfiguration(): void
    {
        $file = sys_get_temp_dir() . '/ldb_config_' . bin2hex(random_bytes(6)) . '.php';
        $values = [
            'servers' => [['id' => 'a', 'label' => "O'Neil \\ <?php", 'driver' => 'mysql', 'host' => 'db', 'port' => 3307]],
            'read_only' => true,
        ] + ConfigFile::sqliteOptions('/srv/data', 'secret password');
        try {
            $this->assertTrue(ConfigFile::write($file, ConfigFile::render($values, 'a test')));
            $this->assertSame(0640, fileperms($file) & 0777);
            $config = Config::load($file, []);
            $this->assertSame([], $config->warnings());
            foreach ($values as $key => $value) {
                $this->assertSame($value, $config->get($key));
            }
            $this->assertTrue(password_verify('secret password', $config->get('sqlite_password_hash')));
        } finally {
            @unlink($file);
        }
    }
}
