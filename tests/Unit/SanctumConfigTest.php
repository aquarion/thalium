<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * config/sanctum.php must run SANCTUM_TOKEN_EXPIRATION through TokenExpiration::fromEnv().
 */
class SanctumConfigTest extends TestCase
{
    private const KEY = 'SANCTUM_TOKEN_EXPIRATION';

    /** @var array<string, mixed> */
    private array $saved = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->saved = [
            'env' => $_ENV[self::KEY] ?? null,
            'server' => $_SERVER[self::KEY] ?? null,
            'getenv' => getenv(self::KEY),
        ];

    }// end setUp()

    protected function tearDown(): void
    {
        foreach (['env' => &$_ENV, 'server' => &$_SERVER] as $name => &$bag) {
            if ($this->saved[$name] === null) {
                unset($bag[self::KEY]);
            } else {
                $bag[self::KEY] = $this->saved[$name];
            }
        }
        $this->saved['getenv'] === false ? putenv(self::KEY) : putenv(self::KEY.'='.$this->saved['getenv']);
        parent::tearDown();

    }// end tearDown()

    private function setEnv(?string $value): void
    {
        if ($value === null) {
            unset($_ENV[self::KEY], $_SERVER[self::KEY]);
            putenv(self::KEY);
        } else {
            $_ENV[self::KEY] = $_SERVER[self::KEY] = $value;
            putenv(self::KEY.'='.$value);
        }

    }// end setEnv()

    private function loadedExpiration(): mixed
    {
        return (require config_path('sanctum.php'))['expiration'];

    }// end loadedExpiration()

    /** @return array<string, array{0: string|null, 1: int|null}> */
    public static function values(): array
    {
        return [
            'unset' => [null, 129600],
            'empty string' => ['', 129600],
            'letters' => ['abc', 129600],
            'explicit minutes' => ['60', 60],
            'zero disables' => ['0', null],
        ];

    }// end values()

    #[DataProvider('values')]
    public function test_the_config_file_applies_the_env_parser(?string $env, ?int $expected): void
    {
        $this->setEnv($env);

        $this->assertSame($expected, $this->loadedExpiration());

    }// end test_the_config_file_applies_the_env_parser()
}
