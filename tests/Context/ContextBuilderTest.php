<?php declare(strict_types=1);

namespace Bref\Test\Context;

use Bref\Context\ContextBuilder;
use PHPUnit\Framework\TestCase;

class ContextBuilderTest extends TestCase
{
    public function test basic build(): void
    {
        $expectedAwsRequestId = 'test-request-id';
        $expectedInvokedFunctionArn = 'test-invocation-arn';
        $expectedTraceId = 'test-trace-id';

        $contextBuilder = new ContextBuilder;
        $contextBuilder->setAwsRequestId($expectedAwsRequestId);
        $contextBuilder->setInvokedFunctionArn($expectedInvokedFunctionArn);
        $contextBuilder->setTraceId($expectedTraceId);

        $context = $contextBuilder->buildContext();

        $this->assertSame($expectedAwsRequestId, $context->getAwsRequestId());
        $this->assertSame($expectedInvokedFunctionArn, $context->getInvokedFunctionArn());
        $this->assertSame($expectedTraceId, $context->getTraceId());
    }

    public function test can build empty context(): void
    {
        $contextBuilder = new ContextBuilder;

        $context = $contextBuilder->buildContext();

        $this->assertSame('', $context->getAwsRequestId());
        $this->assertLessThan(0, $context->getRemainingTimeInMillis());
        $this->assertSame('', $context->getInvokedFunctionArn());
        $this->assertSame('', $context->getTraceId());
    }
}
