<?php

namespace ZidDevKit\Laravel;

use Illuminate\Http\Client\Response;
use RuntimeException;

class ZidApiException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly ?string $zidCode = null,      // message.code from Zid's envelope — branch on this, not on text
        public readonly array $body = [],
        public readonly ?string $requestId = null,    // X-Request-Id — include in support tickets
    ) {
        parent::__construct($message, $status);
    }

    public static function fromResponse(Response $response, string $method, string $path): self
    {
        $body = $response->json() ?? [];
        $code = data_get($body, 'message.code');
        $desc = data_get($body, 'message.description')
            ?? data_get($body, 'error_description')
            ?? data_get($body, 'detail')
            ?? (is_array(data_get($body, 'non_field_errors')) ? implode('; ', $body['non_field_errors']) : null)
            ?? $response->reason();

        return new self(
            sprintf('Zid %s %s failed (%d%s): %s', $method, $path, $response->status(), $code ? " $code" : '', $desc),
            $response->status(),
            is_string($code) ? $code : null,
            is_array($body) ? $body : [],
            $response->header('X-Request-Id') ?: null,
        );
    }

    /** Store uninstalled the app / tokens revoked. */
    public function isSessionInvalid(): bool
    {
        return $this->status === 401 && $this->zidCode === 'ERROR_SESSION_INVALID';
    }

    /** New scopes not yet approved by the merchant — show an in-app notice, don't retry. */
    public function isPermissionsPending(): bool
    {
        return $this->status === 403 && in_array($this->zidCode, ['APP_PERMISSIONS_PENDING_APPROVAL', 'APP_PERMISSION_REMOVED'], true);
    }

    public function isRateLimited(): bool
    {
        return $this->status === 429;
    }

    /** Validation errors as field => [messages] (422 envelope). */
    public function validationErrors(): array
    {
        $out = [];
        foreach ((array) data_get($this->body, 'message.validations', []) as $v) {
            $out[$v['field'] ?? '_'] = $v['errors'] ?? [];
        }

        return $out;
    }
}
