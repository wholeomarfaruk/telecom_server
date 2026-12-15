<?php

namespace Tests\Unit;

use App\Support\PhoneNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PhoneNumberTest extends TestCase
{
    public static function e164Cases(): array
    {
        return [
            'bd local with trunk 0'      => ['+880', '01711-000000', null, '+8801711000000'],
            'bd without trunk 0'         => ['+880', '1711 000000', null, '+8801711000000'],
            'already international'      => ['+880', '+44 7911 123456', null, '+447911123456'],
            '00 prefix'                  => ['+880', '00447911123456', null, '+447911123456'],
            'code without plus in number'=> ['+880', '8801711000000', null, '+8801711000000'],
            'indian number starting 91'  => ['+91', '9112345678', null, '+919112345678'],
            'code given without plus'    => ['880', '01711000000', null, '+8801711000000'],
            'fallback code used'         => [null, '01711000000', '+880', '+8801711000000'],
            'no code at all'             => [null, '01711-000000', null, '01711000000'],
            'empty phone'                => ['+880', '  ', null, null],
        ];
    }

    #[DataProvider('e164Cases')]
    public function test_e164(?string $code, ?string $phone, ?string $fallback, ?string $expected): void
    {
        $this->assertSame($expected, PhoneNumber::e164($code, $phone, $fallback));
    }

    public function test_display(): void
    {
        $this->assertSame('+880 01711000000', PhoneNumber::display('+880', '01711000000'));
        $this->assertSame('+1 234 567 890', PhoneNumber::display('+880', '+1 234 567 890'));
        $this->assertSame('01711000000', PhoneNumber::display(null, '01711000000'));
        $this->assertNull(PhoneNumber::display('+880', ''));
    }

    public function test_clean_code(): void
    {
        $this->assertSame('+880', PhoneNumber::cleanCode(' 880 '));
        $this->assertSame('+880', PhoneNumber::cleanCode('00880'));
        $this->assertNull(PhoneNumber::cleanCode(''));
    }
}
