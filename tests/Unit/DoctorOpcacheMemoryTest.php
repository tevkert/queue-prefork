<?php

namespace Tevkert\QueuePrefork\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tevkert\QueuePrefork\Console\DoctorCommand;
use Tevkert\QueuePrefork\Support\TemplateKey;

class DoctorOpcacheMemoryTest extends TestCase
{
    public static function sizes(): array
    {
        return [
            'the defaults' => ['192', '32', false],
            'opcache one MB larger' => ['33', '32', false],
            'as large as the buffer' => ['32', '32', true],
            'smaller than the buffer' => ['64', '128', true],
        ];
    }

    #[DataProvider('sizes')]
    public function test_the_doctor_reports_an_opcache_no_larger_than_its_interned_strings_buffer(string $opcache, string $interned, bool $runsStock): void
    {
        $reasons = DoctorCommand::opcacheMemory(['QUEUE_PREFORK_OPCACHE_MB' => $opcache, 'QUEUE_PREFORK_INTERNED_MB' => $interned] + TemplateKey::SETTINGS);

        $this->assertSame($runsStock, $reasons !== [], implode('; ', $reasons));
    }
}
