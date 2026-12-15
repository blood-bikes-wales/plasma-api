<?php

namespace Tests\Feature;

use App\Enums\FontScale;
use App\Enums\JobListLayout;
use App\Enums\JobListSort;
use App\Enums\JobListSortDirection;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\Users\UserSettingsService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SignsInVolunteers;
use Tests\TestCase;

class UserSettingsTest extends TestCase
{
    use RefreshDatabase, SignsInVolunteers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useThreeRingsConfig();
    }

    public function test_unauthenticated_requests_are_denied(): void
    {
        $this->patchJson('/api/me', ['showCompletedJobs' => true])->assertUnauthorized();
    }

    public function test_a_new_user_defaults_without_a_settings_row(): void
    {
        $this->fakeDirectory([$this->volunteer('Controller')]);
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('settings.showCompletedJobs', false)
            ->assertJsonPath('settings.jobListSort', JobListSort::CreatedAt->value)
            ->assertJsonPath('settings.jobListSortDirection', JobListSortDirection::Newest->value)
            ->assertJsonPath('settings.jobListLayout', JobListLayout::List->value)
            ->assertJsonPath('settings.fontScale', FontScale::Default->value);

        $this->assertSame(0, UserSetting::query()->count());
    }

    public function test_patching_me_saves_show_completed_jobs_and_returns_the_updated_profile(): void
    {
        $this->fakeDirectory([$this->volunteer('Controller')]);
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->patchJson('/api/me', ['showCompletedJobs' => true])
            ->assertOk()
            ->assertJsonPath('email', 'rider@bloodbikes.wales')
            ->assertJsonPath('roles', ['controller'])
            ->assertJsonPath('settings.showCompletedJobs', true)
            ->assertJsonPath('settings.jobListSort', JobListSort::CreatedAt->value)
            ->assertJsonPath('settings.jobListSortDirection', JobListSortDirection::Newest->value)
            ->assertJsonPath('settings.jobListLayout', JobListLayout::List->value)
            ->assertJsonPath('settings.fontScale', FontScale::Default->value);

        $this->withToken('valid-token')
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('settings.showCompletedJobs', true);

        $this->withToken('valid-token')
            ->patchJson('/api/me', ['showCompletedJobs' => false])
            ->assertOk()
            ->assertJsonPath('settings.showCompletedJobs', false);

        $this->withToken('valid-token')
            ->getJson('/api/me')
            ->assertJsonPath('settings.showCompletedJobs', false);

        $this->assertSame(1, UserSetting::query()->count(), 'One row per user, updated in place.');
    }

    public function test_patching_me_saves_job_list_sort_independently(): void
    {
        $this->fakeDirectory([$this->volunteer('Controller')]);
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->patchJson('/api/me', ['jobListSort' => JobListSort::UpdatedAt->value])
            ->assertOk()
            ->assertJsonPath('settings.jobListSort', JobListSort::UpdatedAt->value)
            ->assertJsonPath('settings.jobListSortDirection', JobListSortDirection::Newest->value)
            ->assertJsonPath('settings.showCompletedJobs', false)
            ->assertJsonPath('settings.jobListLayout', JobListLayout::List->value)
            ->assertJsonPath('settings.fontScale', FontScale::Default->value);

        $this->withToken('valid-token')
            ->patchJson('/api/me', ['showCompletedJobs' => true])
            ->assertOk()
            ->assertJsonPath('settings.showCompletedJobs', true)
            ->assertJsonPath('settings.jobListSort', JobListSort::UpdatedAt->value);

        $this->withToken('valid-token')
            ->patchJson('/api/me', ['jobListSort' => JobListSort::CreatedAt->value])
            ->assertOk()
            ->assertJsonPath('settings.jobListSort', JobListSort::CreatedAt->value)
            ->assertJsonPath('settings.showCompletedJobs', true);

        $this->assertSame(1, UserSetting::query()->count());
    }

    public function test_patching_me_saves_job_list_sort_direction_independently(): void
    {
        $this->fakeDirectory([$this->volunteer('Controller')]);
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->patchJson('/api/me', ['jobListSortDirection' => JobListSortDirection::Oldest->value])
            ->assertOk()
            ->assertJsonPath('settings.jobListSortDirection', JobListSortDirection::Oldest->value)
            ->assertJsonPath('settings.jobListSort', JobListSort::CreatedAt->value)
            ->assertJsonPath('settings.showCompletedJobs', false)
            ->assertJsonPath('settings.jobListLayout', JobListLayout::List->value)
            ->assertJsonPath('settings.fontScale', FontScale::Default->value);

        $this->withToken('valid-token')
            ->patchJson('/api/me', ['jobListSort' => JobListSort::UpdatedAt->value])
            ->assertOk()
            ->assertJsonPath('settings.jobListSort', JobListSort::UpdatedAt->value)
            ->assertJsonPath('settings.jobListSortDirection', JobListSortDirection::Oldest->value);

        $this->withToken('valid-token')
            ->patchJson('/api/me', ['jobListSortDirection' => JobListSortDirection::Newest->value])
            ->assertOk()
            ->assertJsonPath('settings.jobListSortDirection', JobListSortDirection::Newest->value)
            ->assertJsonPath('settings.jobListSort', JobListSort::UpdatedAt->value);

        $this->assertSame(1, UserSetting::query()->count());
    }

    public function test_patching_me_saves_job_list_layout_independently(): void
    {
        $this->fakeDirectory([$this->volunteer('Controller')]);
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->patchJson('/api/me', ['jobListLayout' => JobListLayout::Cards->value])
            ->assertOk()
            ->assertJsonPath('settings.jobListLayout', JobListLayout::Cards->value)
            ->assertJsonPath('settings.showCompletedJobs', false)
            ->assertJsonPath('settings.jobListSort', JobListSort::CreatedAt->value)
            ->assertJsonPath('settings.jobListSortDirection', JobListSortDirection::Newest->value)
            ->assertJsonPath('settings.fontScale', FontScale::Default->value);

        $this->withToken('valid-token')
            ->patchJson('/api/me', ['jobListSort' => JobListSort::UpdatedAt->value])
            ->assertOk()
            ->assertJsonPath('settings.jobListSort', JobListSort::UpdatedAt->value)
            ->assertJsonPath('settings.jobListLayout', JobListLayout::Cards->value);

        $this->withToken('valid-token')
            ->patchJson('/api/me', ['jobListLayout' => JobListLayout::List->value])
            ->assertOk()
            ->assertJsonPath('settings.jobListLayout', JobListLayout::List->value)
            ->assertJsonPath('settings.jobListSort', JobListSort::UpdatedAt->value);

        $this->assertSame(1, UserSetting::query()->count());
    }

    public function test_patching_me_saves_font_scale_independently(): void
    {
        $this->fakeDirectory([$this->volunteer('Controller')]);
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->patchJson('/api/me', ['fontScale' => FontScale::Large->value])
            ->assertOk()
            ->assertJsonPath('settings.fontScale', FontScale::Large->value)
            ->assertJsonPath('settings.showCompletedJobs', false)
            ->assertJsonPath('settings.jobListSort', JobListSort::CreatedAt->value)
            ->assertJsonPath('settings.jobListSortDirection', JobListSortDirection::Newest->value)
            ->assertJsonPath('settings.jobListLayout', JobListLayout::List->value);

        $this->withToken('valid-token')
            ->patchJson('/api/me', ['jobListLayout' => JobListLayout::Cards->value])
            ->assertOk()
            ->assertJsonPath('settings.jobListLayout', JobListLayout::Cards->value)
            ->assertJsonPath('settings.fontScale', FontScale::Large->value);

        $this->withToken('valid-token')
            ->patchJson('/api/me', ['fontScale' => FontScale::ExtraLarge->value])
            ->assertOk()
            ->assertJsonPath('settings.fontScale', FontScale::ExtraLarge->value)
            ->assertJsonPath('settings.jobListLayout', JobListLayout::Cards->value);

        $this->assertSame(1, UserSetting::query()->count());
    }

    public function test_patching_me_can_send_all_settings_at_once(): void
    {
        $this->fakeDirectory([$this->volunteer('Controller')]);
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->patchJson('/api/me', [
                'showCompletedJobs' => true,
                'jobListSort' => JobListSort::UpdatedAt->value,
                'jobListSortDirection' => JobListSortDirection::Oldest->value,
                'jobListLayout' => JobListLayout::Cards->value,
                'fontScale' => FontScale::Small->value,
            ])
            ->assertOk()
            ->assertJsonPath('settings.showCompletedJobs', true)
            ->assertJsonPath('settings.jobListSort', JobListSort::UpdatedAt->value)
            ->assertJsonPath('settings.jobListSortDirection', JobListSortDirection::Oldest->value)
            ->assertJsonPath('settings.jobListLayout', JobListLayout::Cards->value)
            ->assertJsonPath('settings.fontScale', FontScale::Small->value);
    }

    public function test_patching_me_only_changes_the_signed_in_user(): void
    {
        $other = User::factory()->create(['email' => 'other@bloodbikes.wales']);
        $otherSetting = UserSetting::query()->create(['user_id' => $other->id, 'show_completed_jobs' => false]);
        $bystander = User::factory()->create(['email' => 'bystander@bloodbikes.wales']);

        $this->fakeDirectory([
            $this->volunteer('Controller'),
            $this->volunteer('Controller', 'other@bloodbikes.wales', 100002),
        ]);
        $this->mockVerifiedClaims();

        // An id in the body must not redirect the write to another user.
        $this->withToken('valid-token')
            ->patchJson('/api/me', [
                'showCompletedJobs' => true,
                'user_id' => $other->id,
                'id' => $other->id,
            ])
            ->assertOk()
            ->assertJsonPath('email', 'rider@bloodbikes.wales')
            ->assertJsonPath('settings.showCompletedJobs', true);

        $this->assertFalse($otherSetting->refresh()->show_completed_jobs);
        $this->assertNull($bystander->settings);
        $this->assertSame(2, UserSetting::query()->count());
        $this->assertTrue(
            UserSetting::query()->where('user_id', User::query()->where('email', 'rider@bloodbikes.wales')->value('id'))->value('show_completed_jobs'),
        );
    }

    public function test_a_second_controllers_setting_is_independent(): void
    {
        $this->fakeDirectory([
            $this->volunteer('Controller'),
            $this->volunteer('Controller', 'other@bloodbikes.wales', 100002),
        ]);
        $this->mockVerifiedClaims();
        $this->withToken('valid-token')->patchJson('/api/me', [
            'showCompletedJobs' => true,
            'jobListSort' => JobListSort::UpdatedAt->value,
            'jobListLayout' => JobListLayout::Cards->value,
        ])->assertOk();

        $this->mockVerifiedClaims('other@bloodbikes.wales', 'google-sub-456');
        $this->withToken('valid-token')
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('email', 'other@bloodbikes.wales')
            ->assertJsonPath('settings.showCompletedJobs', false)
            ->assertJsonPath('settings.jobListSort', JobListSort::CreatedAt->value)
            ->assertJsonPath('settings.jobListSortDirection', JobListSortDirection::Newest->value)
            ->assertJsonPath('settings.jobListLayout', JobListLayout::List->value)
            ->assertJsonPath('settings.fontScale', FontScale::Default->value);
    }

    #[DataProvider('everyRole')]
    public function test_any_signed_in_user_can_change_their_own_setting(string $role): void
    {
        $this->fakeDirectory([$this->volunteer($role)]);
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->patchJson('/api/me', ['fontScale' => FontScale::Large->value])
            ->assertOk()
            ->assertJsonPath('settings.fontScale', FontScale::Large->value);
    }

    public function test_a_signed_in_user_with_no_roles_can_read_and_change_their_own_setting(): void
    {
        $this->fakeDirectory([]);
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->patchJson('/api/me', ['showCompletedJobs' => true])
            ->assertOk()
            ->assertJsonPath('roles', [])
            ->assertJsonPath('settings.showCompletedJobs', true);
    }

    #[DataProvider('invalidPayloads')]
    public function test_the_payload_is_validated(array $payload, string $errorKey): void
    {
        $this->fakeDirectory([$this->volunteer('Controller')]);
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->patchJson('/api/me', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors($errorKey);

        $this->assertSame(0, UserSetting::query()->count());
    }

    public function test_the_first_write_is_an_upsert_that_cannot_lose_a_race(): void
    {
        $user = User::factory()->create();
        $service = app(UserSettingsService::class);

        // Another request wins the race and inserts the row after we decided there was none.
        UserSetting::query()->create(['user_id' => $user->id, 'show_completed_jobs' => false]);
        $stale = User::query()->findOrFail($user->id);

        try {
            $service->updateShowCompletedJobs($stale, true);
        } catch (UniqueConstraintViolationException) {
            $this->fail('A concurrent first write must update, not violate the unique index.');
        }

        $this->assertSame(1, UserSetting::query()->where('user_id', $user->id)->count());
        $this->assertTrue($service->showCompletedJobs(User::query()->findOrFail($user->id)));
    }

    public function test_a_first_write_of_layout_does_not_clobber_other_defaults(): void
    {
        $user = User::factory()->create();
        $service = app(UserSettingsService::class);

        $service->update($user, ['job_list_layout' => JobListLayout::Cards->value]);

        $fresh = User::query()->findOrFail($user->id);
        $this->assertSame(JobListLayout::Cards, $service->jobListLayout($fresh));
        $this->assertSame(JobListSort::CreatedAt, $service->jobListSort($fresh));
        $this->assertSame(JobListSortDirection::Newest, $service->jobListSortDirection($fresh));
        $this->assertFalse($service->showCompletedJobs($fresh));
        $this->assertSame(FontScale::Default, $service->fontScale($fresh));
    }

    public function test_a_first_write_of_font_scale_does_not_clobber_other_defaults(): void
    {
        $user = User::factory()->create();
        $service = app(UserSettingsService::class);

        $service->update($user, ['font_scale' => FontScale::ExtraLarge->value]);

        $fresh = User::query()->findOrFail($user->id);
        $this->assertSame(FontScale::ExtraLarge, $service->fontScale($fresh));
        $this->assertSame(JobListLayout::List, $service->jobListLayout($fresh));
        $this->assertSame(JobListSort::CreatedAt, $service->jobListSort($fresh));
        $this->assertSame(JobListSortDirection::Newest, $service->jobListSortDirection($fresh));
        $this->assertFalse($service->showCompletedJobs($fresh));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function everyRole(): array
    {
        return [
            'controller' => ['Controller'],
            'rider' => ['Rider'],
            'driver' => ['Driver'],
            'trustee' => ['Trustee'],
        ];
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidPayloads(): array
    {
        return [
            'missing' => [[], 'showCompletedJobs'],
            'null show' => [['showCompletedJobs' => null], 'showCompletedJobs'],
            'a word for show' => [['showCompletedJobs' => 'maybe'], 'showCompletedJobs'],
            'an array for show' => [['showCompletedJobs' => []], 'showCompletedJobs'],
            'unknown sort' => [['jobListSort' => 'priority'], 'jobListSort'],
            'null sort' => [['jobListSort' => null], 'jobListSort'],
            'unknown direction' => [['jobListSortDirection' => 'asc'], 'jobListSortDirection'],
            'null direction' => [['jobListSortDirection' => null], 'jobListSortDirection'],
            'unknown layout' => [['jobListLayout' => 'table'], 'jobListLayout'],
            'null layout' => [['jobListLayout' => null], 'jobListLayout'],
            'unknown font scale' => [['fontScale' => 'huge'], 'fontScale'],
            'null font scale' => [['fontScale' => null], 'fontScale'],
        ];
    }
}
