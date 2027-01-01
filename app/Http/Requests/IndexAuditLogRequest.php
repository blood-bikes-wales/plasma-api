<?php

namespace App\Http\Requests;

use App\Enums\AuditAction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class IndexAuditLogRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'cursor' => ['sometimes', 'string'],
            'userId' => ['sometimes', 'uuid'],
            'action' => ['sometimes', 'string', Rule::enum(AuditAction::class)],
            'entityType' => ['sometimes', 'string', Rule::in(['job', 'shift', 'bike'])],
            'entityId' => ['sometimes', 'uuid'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $from = $this->input('from');
            $to = $this->input('to');
            if (is_string($from) && is_string($to) && strtotime($to) <= strtotime($from)) {
                $validator->errors()->add('to', 'The to time must be after the from time.');
            }

            $cursor = $this->input('cursor');
            if (is_string($cursor) && $cursor !== '' && $this->decodedCursor() === null) {
                $validator->errors()->add('cursor', 'The cursor is invalid.');
            }
        });
    }

    public function limit(): int
    {
        return (int) ($this->validated('limit') ?? 50);
    }

    /**
     * @return array{o: string, i: string}|null
     */
    public function decodedCursor(): ?array
    {
        $cursor = $this->input('cursor');
        if (! is_string($cursor) || $cursor === '') {
            return null;
        }

        $json = base64_decode(strtr($cursor, '-_', '+/'), true);
        if ($json === false) {
            return null;
        }

        $decoded = json_decode($json, true);
        if (! is_array($decoded) || ! isset($decoded['o'], $decoded['i'])) {
            return null;
        }

        if (! is_string($decoded['o']) || ! is_string($decoded['i'])) {
            return null;
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/', $decoded['o'])) {
            return null;
        }

        if (! preg_match('/^[0-9a-fA-F-]{36}$/', $decoded['i'])) {
            return null;
        }

        return ['o' => $decoded['o'], 'i' => $decoded['i']];
    }
}
