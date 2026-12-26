<?php

use Datahihi1\TinyEnv\TinyEnv;

class TypeDetectionTest extends \PHPUnit\Framework\TestCase
{
    /** @var string */
    private $dir;

    /** @var array<mixed> */
    private $envBackup;

    /** @var array<mixed> */
    private $serverBackup;

    protected function setUp(): void
    {
        $this->envBackup = $_ENV;
        $this->serverBackup = $_SERVER;
        $_ENV = [];
        TinyEnv::clearCache();
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tinyenv_types_' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        $_ENV = $this->envBackup;
        $_SERVER = $this->serverBackup;
        TinyEnv::clearCache();
        @unlink($this->dir . DIRECTORY_SEPARATOR . '.env');
        @rmdir($this->dir);
    }

    private function envWith(string $content): TinyEnv
    {
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . '.env', $content . "\n");
        return new TinyEnv($this->dir);
    }

    /**
     * @dataProvider valueProvider
     * @param mixed $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('valueProvider')]
    public function testValueType(string $raw, $expected): void
    {
        $this->envWith('VALUE=' . $raw)->load();

        $this->assertSame($expected, TinyEnv::env('VALUE', 'default'));
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function valueProvider(): array
    {
        $max = (string) PHP_INT_MAX;
        $min = (string) PHP_INT_MIN;
        // Bump the last digit (7 -> 8, 8 -> 9) to get the first out-of-range integers
        $aboveMax = substr($max, 0, -1) . '8';
        $belowMin = substr($min, 0, -1) . '9';

        return [
            'int' => ['4', 4],
            'zero' => ['0', 0],
            'negative int' => ['-4', -4],
            'int with comment' => ['4 # comment', 4],
            'double quoted int' => ['"4"', '4'],
            'single quoted int' => ["'4'", '4'],
            'float' => ['4.1', '4.1'],
            'leading zero' => ['0123', '0123'],
            'plus sign' => ['+4', '+4'],
            'negative zero' => ['-0', '-0'],
            'exponent' => ['1e3', '1e3'],
            'int prefix' => ['4abc', '4abc'],
            'PHP_INT_MAX' => [$max, PHP_INT_MAX],
            'PHP_INT_MIN' => [$min, PHP_INT_MIN],
            'above PHP_INT_MAX' => [$aboveMax, $aboveMax],
            'below PHP_INT_MIN' => [$belowMin, $belowMin],
            'true' => ['true', true],
            'false' => ['false', false],
            'uppercase bool' => ['FALSE', false],
            'quoted true' => ['"true"', 'true'],
            'quoted false' => ["'false'", 'false'],
            'yes is not bool' => ['yes', 'yes'],
            'empty' => ['', null],
            'only a comment' => ['# comment', null],
            'single quoted empty' => ["''", ''],
            'double quoted empty' => ['""', ''],
            'word null' => ['null', 'null'],
        ];
    }

    public function testTypesAreDetectedAfterInterpolation(): void
    {
        $this->envWith(implode("\n", [
            'NUM=4',
            'YES=true',
            'NO=false',
            'NOTHING=',
            'NUM_REF=${NUM}',
            'NUM_QUOTED_REF="${NUM}"',
            'YES_REF=${YES}',
            'NO_REF=${NO}',
            'NOTHING_REF=${NOTHING}',
            'TEXT="${NUM}-${YES}-${NO}-${NOTHING}"',
            'DEFAULTED=${NOTHING:-8}',
            'FORWARD=${LATER}',
            'LATER=9',
        ]))->load();

        $this->assertSame(4, TinyEnv::env('NUM_REF'));
        $this->assertSame('4', TinyEnv::env('NUM_QUOTED_REF'));
        $this->assertTrue(TinyEnv::env('YES_REF'));
        $this->assertFalse(TinyEnv::env('NO_REF'));
        $this->assertNull(TinyEnv::env('NOTHING_REF', 'default'));
        $this->assertSame('4-true-false-', TinyEnv::env('TEXT'));
        $this->assertSame(8, TinyEnv::env('DEFAULTED'));
        $this->assertSame(9, TinyEnv::env('FORWARD'));
    }

    public function testSuperglobalsAreTypedAndProcessEnvIsText(): void
    {
        $keys = ['TINYENV_T_INT', 'TINYENV_T_BOOL', 'TINYENV_T_NULL'];
        $env = $this->envWith("TINYENV_T_INT=4\nTINYENV_T_BOOL=false\nTINYENV_T_NULL=");
        $env->populateSuperglobals()->populateServerglobals()->populateProcessEnv();

        try {
            $env->load();

            foreach ([$_ENV, $_SERVER] as $target) {
                $this->assertSame(4, $target['TINYENV_T_INT']);
                $this->assertFalse($target['TINYENV_T_BOOL']);
                $this->assertArrayHasKey('TINYENV_T_NULL', $target);
                $this->assertNull($target['TINYENV_T_NULL']);
            }
            $this->assertSame('4', getenv('TINYENV_T_INT'));
            $this->assertSame('false', getenv('TINYENV_T_BOOL'));
        } finally {
            foreach ($keys as $key) {
                putenv($key);
            }
        }
    }
}
