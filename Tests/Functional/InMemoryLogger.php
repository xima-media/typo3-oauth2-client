<?php

declare(strict_types=1);

namespace Waldhacker\Oauth2Client\Tests\Functional;

use Psr\Log\AbstractLogger;

final class InMemoryLogger extends AbstractLogger
{
    /**
     * @var list<array{level: mixed, message: string, context: array<mixed>}>
     */
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => $level, 'message' => (string)$message, 'context' => $context];
    }
}
