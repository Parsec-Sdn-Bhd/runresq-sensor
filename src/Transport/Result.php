<?php

declare(strict_types=1);

namespace RunResq\Sensor\Transport;

/** What one batch send came to: the HTTP status (0 when no response arrived), `Retry-After` in seconds, and a JSON body if there was one. */
final class Result
{
    /** @param  array<string, mixed>|null  $body */
    public function __construct(
        public readonly int $status,
        public readonly ?int $retryAfter = null,
        public readonly ?array $body = null,
    ) {}

    /** The hub's own "taken": a 2xx with `data.<field>` in it. A proxy or a sign-in page also says 200, and nothing may be given up on its word. */
    public function taken(string $field): bool
    {
        return $this->status >= 200 && $this->status < 300 && isset($this->body['data'][$field]);
    }

    /** A 4xx in the hub's own words: its problem document, naming the status it came with. A proxy, a firewall or a wrong address answers 4xx too, without it. */
    public function fromHub(): bool
    {
        $type = $this->body['type'] ?? null;

        return $this->status >= 400 && $this->status < 500 && is_string($type) && str_starts_with($type, 'urn:runresq:ingest:') && ($this->body['status'] ?? null) === $this->status;
    }

    /** A 4xx that is not in the hub's words and may be about what was sent: a web firewall refuses a request whose text reads like SQL or a script. A key, a wait and a size have their own rules. */
    public function refusedByStranger(): bool
    {
        return $this->status >= 400 && $this->status < 500 && ! $this->fromHub() && ! in_array($this->status, [401, 408, 413, 426, 429], true);
    }

    /** The hub's own refusal of what was sent, the only 4xx that gives it up. A refused key, a busy hub and an old version are not about what was sent; a 413 has its own rule. */
    public function refusedByHub(): bool
    {
        return $this->fromHub() && ! in_array($this->status, [401, 403, 408, 413, 426, 429], true);
    }

    /** The hub's refusal that gives error events up, as in every RunRESQ sensor: what is in them (400, 422; a 413 has its own rule). On every other answer they are kept, at most 48 hours. */
    public function refusedEvents(): bool
    {
        return $this->fromHub() && in_array($this->status, [400, 422], true);
    }

    /** The hub itself, not a firewall or a proxy, did not accept the API key. */
    public function refusedKey(): bool
    {
        return $this->fromHub() && in_array($this->status, [401, 403], true);
    }
}
