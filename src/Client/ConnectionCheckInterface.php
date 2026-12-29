<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Client;

interface ConnectionCheckInterface
{
    /**
     * Send a request to the Zebra API with the given settings.
     *
     * @throws \RuntimeException If the settings do not work, with a reason for the user
     */
    public function check(string $baseUri, string $token): void;
}
