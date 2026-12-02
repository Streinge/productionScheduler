<?php

namespace Tests\Unit;

use App\Support\Users\LoginFromName;
use PHPUnit\Framework\TestCase;

class LoginFromNameTest extends TestCase
{
    public function testSurnameInLatinByPassportRules(): void
    {
        $free = fn () => false;
        $logins = new LoginFromName();

        $this->assertSame('lazurina', $logins->pick('Лазурина Т.В.', $free));
        $this->assertSame('shmidt', $logins->pick('Шмидт М.В.', $free));
        $this->assertSame('timoshkova', $logins->pick('Тимошкова Е. А.', $free));
        $this->assertSame('shchukina', $logins->pick('Щукина Ю.Я.', $free));
        $this->assertSame('iudina', $logins->pick('Юдина', $free));
        $this->assertSame('kholodtsova', $logins->pick('Холодцова', $free));
        $this->assertSame('petrova-vodkina', $logins->pick('Петрова-Водкина А.К.', $free));
    }

    public function testTakenSurnameGetsInitialsThenNumber(): void
    {
        $logins = new LoginFromName();

        $this->assertSame('ivanova.ta', $logins->pick('Иванова Т.А.', fn ($login) => $login === 'ivanova'));
        $this->assertSame('ivanova.ta', $logins->pick('Иванова Т. А.', fn ($login) => $login === 'ivanova'));

        $taken = ['ivanova', 'ivanova.ta', 'ivanova.ta2'];
        $this->assertSame('ivanova.ta3', $logins->pick('Иванова Т.А.', fn ($login) => in_array($login, $taken, true)));
    }

    public function testSurnameWithoutInitialsGetsNumber(): void
    {
        $this->assertSame('ivanova2', (new LoginFromName())->pick('Иванова', fn ($login) => $login === 'ivanova'));
    }
}
