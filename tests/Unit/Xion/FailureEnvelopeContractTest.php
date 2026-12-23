<?php

declare(strict_types=1);

namespace Nene\Tests\Unit\Xion;

use Nene\Func\WorkflowDefinition;
use Nene\Kit\OptimisticLock;
use Nene\Xion\HttpTermination;
use PHPUnit\Framework\TestCase;

/**
 * ADR-0003: a failure keeps `Result: true` and reports the failure in
 * `Data.status`. Helpers that build the envelope by hand must follow it.
 */
final class FailureEnvelopeContractTest extends TestCase
{
    public function testNoHelperBuildsAnEnvelopeWithResultFalse(): void
    {
        $root     = dirname(__DIR__, 3) . '/class';
        $offenders = [];
        $files    = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));
        foreach ($files as $file) {
            \assert($file instanceof \SplFileInfo);
            // JsonResponder::errorEnvelope() is the legacy `Error` shape, not this envelope.
            if ($file->getExtension() !== 'php' || $file->getFilename() === 'JsonResponder.php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (preg_match('/[\'"]Result[\'"]\s*=>\s*false/', $source) === 1) {
                $offenders[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }
        self::assertSame([], $offenders);
    }

    public function testOptimisticLockConflictKeepsResultTrue(): void
    {
        try {
            OptimisticLock::conflict();
        } catch (HttpTermination $e) {
            self::assertSame(412, $e->response()->statusCode());
            $body = json_decode($e->response()->body(), true);
            self::assertIsArray($body);
            self::assertTrue($body['Result']);
            self::assertSame('failure', $body['Data']['status']);
            self::assertSame('PRECONDITION-FAILED', $body['Data']['errorCode']);
        }
    }

    public function testInvalidTransitionKeepsResultTrue(): void
    {
        try {
            WorkflowDefinition::assertTransition('no-such-workflow', 'a', 'b');
            self::fail('Expected HttpTermination');
        } catch (HttpTermination $e) {
            self::assertSame(409, $e->response()->statusCode());
            $body = json_decode($e->response()->body(), true);
            self::assertIsArray($body);
            self::assertTrue($body['Result']);
            self::assertSame('INVALID-TRANSITION', $body['Data']['errorCode']);
        }
    }
}
