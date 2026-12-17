<?php

// SPDX-FileCopyrightText: 2026 Icinga GmbH <https://icinga.com>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Tests\Icinga\Module\Director\Lib\Web;

use Icinga\Application\Icinga;
use Icinga\Application\Test;
use Icinga\Web\Request;

/**
 * Make up the requests of a test and put back the request globals afterward
 *
 * Call {@see restoreRequest()} in tearDown(), also when the test skips.
 */
trait SimulatesRequests
{
    /** @var ?array<string, ?string> The headers that the first simulated request replaced */
    protected ?array $headersBeforeRequest = null;

    /** @var ?array<string, mixed> The post that the first simulated request replaced */
    protected ?array $postBeforeRequest = null;

    protected ?Request $appRequest = null;

    /**
     * Make the application answer a GET request of a browser
     *
     * @return Request
     */
    protected function simulateGet(): Request
    {
        return $this->simulateRequest('GET', 'text/html');
    }

    /**
     * Make the application answer a POST request
     *
     * @param array<string, mixed> $post
     * @param string $accept The content type that the client accepts, `text/html` for a browser
     *
     * @return Request
     */
    protected function simulatePost(array $post, string $accept = 'application/json'): Request
    {
        return $this->simulateRequest('POST', $accept, $post);
    }

    /**
     * Put back what the simulated requests replaced
     *
     * @return void
     */
    protected function restoreRequest(): void
    {
        foreach ($this->headersBeforeRequest ?? [] as $key => $value) {
            if ($value === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $value;
            }
        }

        $this->headersBeforeRequest = null;
        // A request stores its post in the superglobal.
        $_POST = $this->postBeforeRequest ?? $_POST;
        $this->postBeforeRequest = null;
        if ($this->appRequest !== null) {
            $this->testApp()->setRequest($this->appRequest);
            $this->appRequest = null;
        }
    }

    /**
     * Get the application of the tests
     *
     * @return Test
     */
    protected function testApp(): Test
    {
        /** @var Test $app */
        $app = Icinga::app();

        return $app;
    }

    /**
     * Make the application answer a request
     *
     * @param string $method
     * @param string $accept
     * @param array<string, mixed> $post
     *
     * @return Request
     */
    protected function simulateRequest(string $method, string $accept, array $post = []): Request
    {
        $this->headersBeforeRequest ??= [
            'HTTP_ACCEPT'    => $_SERVER['HTTP_ACCEPT'] ?? null,
            'REQUEST_METHOD' => $_SERVER['REQUEST_METHOD'] ?? null,
        ];
        $this->postBeforeRequest ??= $_POST;
        $_SERVER['HTTP_ACCEPT'] = $accept;
        $_SERVER['REQUEST_METHOD'] = $method;
        $request = new Request();
        $request->setPost($post);

        // The form asks the application for the request until it is told which one to use.
        $this->appRequest ??= $this->testApp()->getRequest();
        $this->testApp()->setRequest($request);

        return $request;
    }
}
