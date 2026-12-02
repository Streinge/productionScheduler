<?php

namespace Tests\Unit;

use App\Support\Exceptions\OneCComException;
use App\Support\OneC\Com\OneCComConnector;
use PHPUnit\Framework\TestCase;

class OneCComConnectorTest extends TestCase
{
    public function testConnectionStringQuotesEveryValue(): void
    {
        $connector = new OneCComConnector([
            'server' => 'localhost',
            'base' => 'UPP',
            'user' => 'Планировщик',
            'password' => 'secret'
        ]);

        $this->assertSame(
            'Srvr="localhost";Ref="UPP";Usr="Планировщик";Pwd="secret"',
            $connector->connectionString()
        );
    }

    public function testQuoteInsideValueIsDoubled(): void
    {
        $connector = new OneCComConnector([
            'server' => 'localhost',
            'base' => 'UPP',
            'user' => 'user',
            'password' => 'a"b;c'
        ]);

        // Кавычка удвоена, точка с запятой внутри кавычек строку не режет.
        $this->assertStringEndsWith('Pwd="a""b;c"', $connector->connectionString());
    }

    public function testEmptyPasswordIsAllowed(): void
    {
        $connector = new OneCComConnector([
            'server' => 'localhost',
            'base' => 'UPP',
            'user' => 'user',
            'password' => null
        ]);

        $this->assertStringEndsWith('Pwd=""', $connector->connectionString());
    }

    public function testMissingUserStopsBeforeConnecting(): void
    {
        $connector = new OneCComConnector([
            'server' => 'localhost',
            'base' => 'UPP',
            'user' => '',
            'password' => 'secret'
        ]);

        $this->expectException(OneCComException::class);
        $this->expectExceptionMessage('ONEC_COM_USER');

        $connector->connect();
    }
}
