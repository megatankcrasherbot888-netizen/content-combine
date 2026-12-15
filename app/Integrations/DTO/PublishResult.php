<?php

namespace App\Integrations\DTO;

readonly class PublishResult
{
    public function __construct(
        public bool $success,
        public ?string $externalPostId = null,
        public ?string $externalUrl = null,
        public ?string $errorMessage = null,
        public array $rawResponse = [],
    ) {}

    public static function ok(?string $externalPostId = null, ?string $externalUrl = null, array $rawResponse = []): self
    {
        return new self(
            success: true,
            externalPostId: $externalPostId,
            externalUrl: $externalUrl,
            rawResponse: $rawResponse,
        );
    }

    public static function fail(string $errorMessage, array $rawResponse = []): self
    {
        return new self(
            success: false,
            errorMessage: $errorMessage,
            rawResponse: $rawResponse,
        );
    }
}
