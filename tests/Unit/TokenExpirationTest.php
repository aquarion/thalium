<?php

namespace Tests\Unit;

use App\Support\TokenExpiration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TokenExpirationTest extends TestCase
{
    /**
     * @return array<string, array{0: mixed, 1: int|null}>
     */
    public static function envValues(): array
    {
        return [
            'unset' => [null, 129600],
            'empty string' => ['', 129600],
            'whitespace' => ['   ', 129600],
            'letters' => ['abc', 129600],
            'unit suffix' => ['90d', 129600],
            'negative' => ['-5', 129600],
            'decimal' => ['1.5', 129600],
            'zero disables' => ['0', null],
            'never' => ['never', null],
            'NEVER' => ['NEVER', null],
            'padded never' => [' never ', null],
            'sixty' => ['60', 60],
            'padded sixty' => [' 60 ', 60],
            'default value' => ['129600', 129600],
            'max' => ['5256000', 5256000],
            'above max' => ['5256001', 129600],
            'overflow' => ['99999999999999999999', 129600],
            'int sixty' => [60, 60],
        ];

    }// end envValues()

    #[DataProvider('envValues')]
    public function test_from_env(mixed $value, ?int $expected): void
    {
        $this->assertSame($expected, TokenExpiration::fromEnv($value));

    }// end test_from_env()

    public function test_constants(): void
    {
        $this->assertSame(129600, TokenExpiration::DEFAULT_MINUTES);
        $this->assertSame(5256000, TokenExpiration::MAX_MINUTES);

    }// end test_constants()

}// end class
