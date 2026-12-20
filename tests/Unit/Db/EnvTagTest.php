<?php

declare(strict_types=1);

namespace Ldb\Tests\Unit\Db;

use Ldb\Config;
use Ldb\Db\DriverFactory;
use PHPUnit\Framework\TestCase;

/** Per-preset environment tag (`'env' => 'production'`) shown as a colour cue in the UI. */
final class EnvTagTest extends TestCase
{
    private function factory(): DriverFactory
    {
        return new DriverFactory(new Config(['servers' => [
            ['id' => 'live', 'label' => 'Live', 'driver' => 'mysql', 'host' => 'db', 'env' => 'production'],
            ['id' => 'stg', 'label' => 'Stage', 'driver' => 'mysql', 'host' => 'db', 'env' => ' Stage '],
            ['id' => 'dev', 'label' => 'Dev', 'driver' => 'pgsql', 'host' => 'db', 'env' => 'DEV'],
            ['id' => 'odd', 'label' => 'Odd', 'driver' => 'mysql', 'host' => 'db', 'env' => 'qa-cluster'],
            ['id' => 'arr', 'label' => 'Arr', 'driver' => 'mysql', 'host' => 'db', 'env' => ['production']],
            ['id' => 'none', 'label' => 'None', 'driver' => 'mysql', 'host' => 'db'],
        ]]));
    }

    public function testPresetListCarriesNormalisedEnv(): void
    {
        $envs = array_column($this->factory()->presets(), 'env', 'id');
        self::assertSame([
            'live' => 'production', 'stg' => 'staging', 'dev' => 'development',
            'odd' => null, 'arr' => null, 'none' => null,
        ], $envs);
    }

    public function testConnectionEnvComesFromItsPreset(): void
    {
        $f = $this->factory();
        self::assertSame('production', $f->env(['preset' => 'live']));
        self::assertSame('development', $f->env(['preset' => 'dev']));
        self::assertNull($f->env(['preset' => 'none']));
        self::assertNull($f->env(['preset' => 'missing']));
        self::assertNull($f->env(['preset' => '']));
        // A free (non-preset) connection cannot claim an env through its own params.
        self::assertNull($f->env(['env' => 'production', 'host' => 'db']));
    }
}
