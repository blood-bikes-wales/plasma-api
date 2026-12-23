<?php

namespace App\Services\What3words;

use Illuminate\Http\JsonResponse;
use RuntimeException;

class What3wordsException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly int $status,
    ) {
        parent::__construct($message);
    }

    public static function notConfigured(): self
    {
        return new self(
            'what3words is not configured.',
            'what3words_not_configured',
            503,
        );
    }

    public static function planRequired(): self
    {
        return new self(
            'what3words refused this lookup for our account.',
            'what3words_plan_required',
            402,
        );
    }

    public static function invalidInput(): self
    {
        return new self(
            'That what3words address is not valid.',
            'what3words_invalid_input',
            422,
        );
    }

    public static function keyRejected(): self
    {
        return new self(
            'what3words rejected the API key.',
            'what3words_key_rejected',
            502,
        );
    }

    public static function rateLimited(): self
    {
        return new self(
            'Too many what3words lookups. Wait a minute and try again.',
            'what3words_rate_limited',
            429,
        );
    }

    public static function unavailable(): self
    {
        return new self(
            'what3words is unavailable. Try again.',
            'what3words_unavailable',
            503,
        );
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => $this->errorCode,
        ], $this->status);
    }

    public function report(): void
    {
        // Expected lookup failures are returned to the caller; do not log them as errors.
    }
}
