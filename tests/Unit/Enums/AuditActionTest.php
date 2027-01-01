<?php

namespace Tests\Unit\Enums;

use App\Enums\AuditAction;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuditActionTest extends TestCase
{
    #[DataProvider('actions')]
    public function test_every_action_has_an_entity_keys_and_a_description(AuditAction $action): void
    {
        $this->assertContains($action->entityType(), ['job', 'shift', 'bike']);
        $this->assertNotSame([], $action->allowedDetailKeys());
        $this->assertNotSame('', $action->describe([]));
        $this->assertNotSame('', $action->describe([
            'reference' => 'JB-0042',
            'registration' => 'CF12 ABC',
            'legCount' => 2,
            'reason' => 'Duplicate',
            'bikeKeptAt' => 'lockup',
            'kind' => 'start',
            'mileage' => 1200,
        ]));
    }

    /**
     * @return array<string, array{AuditAction}>
     */
    public static function actions(): array
    {
        $cases = [];
        foreach (AuditAction::cases() as $action) {
            $cases[$action->value] = [$action];
        }

        return $cases;
    }
}
