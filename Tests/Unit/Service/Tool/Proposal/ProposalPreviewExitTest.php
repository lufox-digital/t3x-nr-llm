<?php

/*
 * Copyright (c) 2025-2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrLlm\Tests\Unit\Service\Tool\Proposal;

use Composer\Autoload\ClassLoader;
use Netresearch\NrLlm\Service\Tool\Proposal\ProposalPreviewAccess;
use Netresearch\NrLlm\Service\Tool\Proposal\ProposalPreviewHeaders;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * A plugin of the page prints and ends the request, so no middleware sees an
 * answer. Only a real web request shows the headers that were sent before.
 */
#[CoversClass(ProposalPreviewAccess::class)]
#[CoversClass(ProposalPreviewHeaders::class)]
final class ProposalPreviewExitTest extends TestCase
{
    /** @var resource|null */
    private $server;

    /** @var array<int, resource> */
    private array $pipes = [];

    private string $address = '';

    protected function setUp(): void
    {
        parent::setUp();
        $free = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($free);
        $this->address = (string) stream_socket_get_name($free, false);
        fclose($free);

        $server = proc_open(
            [PHP_BINARY, '-S', $this->address, __DIR__ . '/Fixtures/exiting-page.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
            $this->pipes,
            null,
            ['AUTOLOAD' => dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 2) . '/autoload.php'],
        );
        self::assertIsResource($server);
        $this->server = $server;
        // It names the address once it takes requests. Warnings of its start can
        // stand before, and without the address the output ends.
        $output = '';
        do {
            $line = fgets($this->pipes[2]);
            $output .= (string) $line;
        } while ($line !== false && !str_contains($line, $this->address));

        self::assertStringContainsString($this->address, $output);
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            fclose($this->pipes[2]);
            proc_close($this->server);
        }

        parent::tearDown();
    }

    #[Test]
    public function aPluginThatEndsTheRequestDoesNotLoseTheHeaders(): void
    {
        $shown = $this->answer('/1');
        self::assertStringEndsWith("\r\n\r\nprinted", $shown);
        self::assertStringContainsString("\r\nCache-Control: no-store\r\n", $shown);
        self::assertStringContainsString("\r\nContent-Security-Policy: " . ProposalPreviewHeaders::POLICY . "\r\n", $shown);

        // The live page, and a workspace that is not the one for proposals.
        foreach (['/0', '/2'] as $elsewhere) {
            $answer = $this->answer($elsewhere);
            self::assertStringEndsWith("\r\n\r\nprinted", $answer);
            self::assertStringNotContainsString('Cache-Control', $answer);
            self::assertStringNotContainsString('Content-Security-Policy', $answer);
        }
    }

    /**
     * The whole answer as it is on the wire.
     */
    private function answer(string $path): string
    {
        $connection = stream_socket_client('tcp://' . $this->address, timeout: 10);
        self::assertIsResource($connection);
        stream_set_timeout($connection, 10);
        fwrite($connection, 'GET ' . $path . " HTTP/1.0\r\nHost: localhost\r\n\r\n");
        $answer = (string) stream_get_contents($connection);
        fclose($connection);

        return $answer;
    }
}
