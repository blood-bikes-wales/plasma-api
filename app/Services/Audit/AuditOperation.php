<?php

namespace App\Services\Audit;

use Illuminate\Support\Str;

/**
 * One id shared by every audit entry from a single request or command run.
 */
final class AuditOperation
{
    private ?string $id = null;

    private ?int $scope = null;

    public function id(): string
    {
        // Laravel does not forget scoped instances when a request ends, and
        // FrankenPHP plus the test kernel reuse the container. Key the id to
        // the current request so two requests never share an operation.
        $scope = app()->bound('request') ? spl_object_id(app('request')) : 0;

        if ($this->id === null || $this->scope !== $scope) {
            $this->scope = $scope;
            $this->id = (string) Str::uuid7();
        }

        return $this->id;
    }
}
