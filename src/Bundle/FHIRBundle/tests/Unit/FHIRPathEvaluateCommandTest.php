<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Bundle\FHIRBundle\Tests\Unit;

use Ardenexal\FHIRTools\Bundle\FHIRBundle\Command\FHIRPathEvaluateCommand;
use Ardenexal\FHIRTools\Component\FHIRPath\Service\FHIRPathService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class FHIRPathEvaluateCommandTest extends TestCase
{
    public function testADateIsPrintedAsText(): void
    {
        $tester = new CommandTester(new FHIRPathEvaluateCommand(new FHIRPathService()));

        $tester->execute(['expression' => '@2026-01-31 + 1 month', '--format' => 'json']);
        self::assertSame('["2026-02-28"]', trim($tester->getDisplay()));

        $tester->execute(['expression' => '@2026-01-31 + 1 month', '--format' => 'text']);
        self::assertStringContainsString('[0] 2026-02-28', $tester->getDisplay());
    }
}
