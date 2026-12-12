<?php

declare(strict_types=1);

namespace RunResq\Sensor\Contracts;

use RunResq\Sensor\Transport\Result;

/** `POST /ingest/v{n}/handshake`: tells the hub this installation's sensor is alive (onboarding Verify), and, when the app has a public address, what it is (`app_url`, an origin only: the hub offers it to the operator as a suggestion, never probes it). It never throws: a failure to reach the hub is a Result with status 0. */
interface HandshakeTransport
{
    public function handshake(string $sensorVersion, ?string $appUrl = null): Result;
}
