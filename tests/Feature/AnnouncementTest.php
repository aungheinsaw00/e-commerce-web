<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AnnouncementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 12, 21)->setTime(10, 0));
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Holiday shipment update',
            'description' => "Please review the updated delivery schedule.\nContact the shop for assistance.",
            'audience' => 'all',
            'starts_at' => now()->toDateTimeString(),
            'expires_at' => now()->addDays(5)->toDateTimeString(),
            'is_active' => 1,
        ], $overrides);
    }

    private function trialMember(): User
    {
        $member = User::factory()->create();
        $member->forceFill([
            'trial_eligible' => true,
            'trial_started_at' => now(),
            'trial_expires_at' => now()->addDays(30),
        ])->save();

        return $member;
    }

    private function allAudiences(): void
    {
        foreach (array_keys(Announcement::AUDIENCES) as $audience) {
            Announcement::factory()->create(['title' => 'Audience message '.$audience, 'audience' => $audience]);
        }
    }

    public function test_guests_and_customers_cannot_manage_announcements(): void
    {
        $announcement = Announcement::factory()->create();
        $this->get(route('admin.announcements.index'))->assertRedirect(route('login'));
        $this->post(route('admin.announcements.store'), $this->payload())->assertRedirect(route('login'));
        $this->actingAs(User::factory()->activeMember()->create());
        $this->get(route('admin.announcements.index'))->assertForbidden();
        $this->get(route('admin.announcements.create'))->assertForbidden();
        $this->get(route('admin.announcements.edit', $announcement))->assertForbidden();
        $this->post(route('admin.announcements.store'), $this->payload())->assertForbidden();
        $this->put(route('admin.announcements.update', $announcement), $this->payload())->assertForbidden();
        $this->delete(route('admin.announcements.destroy', $announcement))->assertForbidden();
        $this->assertDatabaseCount('announcements', 1);
    }

    public function test_disabled_admin_cannot_manage_announcements(): void
    {
        $this->actingAs(User::factory()->admin()->create(['is_active' => false]));
        $this->get(route('admin.announcements.index'))->assertForbidden();
        $this->post(route('admin.announcements.store'), $this->payload())->assertForbidden();
        $this->assertDatabaseCount('announcements', 0);
    }

    public function test_admin_can_create_edit_schedule_and_delete_announcements(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->get(route('admin.announcements.create'))->assertOk();
        $this->post(route('admin.announcements.store'), $this->payload(['created_by' => 9999, 'updated_by' => 9999]))
            ->assertRedirect(route('admin.announcements.index'));
        $announcement = Announcement::sole();
        $this->assertSame($admin->id, $announcement->created_by);
        $this->assertSame($admin->id, $announcement->updated_by);
        $this->assertTrue($announcement->is_active);
        $this->get(route('admin.announcements.index'))->assertOk()->assertSee('Holiday shipment update');
        $this->get(route('admin.announcements.edit', $announcement))->assertOk();
        $this->put(route('admin.announcements.update', $announcement), $this->payload([
            'title' => 'Trial member update', 'audience' => 'trial_members', 'starts_at' => now()->addDay()->toDateTimeString(), 'is_active' => 0,
        ]))->assertRedirect(route('admin.announcements.index'));
        $announcement->refresh();
        $this->assertSame('trial_members', $announcement->audience);
        $this->assertFalse($announcement->is_active);
        $this->assertTrue($announcement->starts_at->isFuture());
        $this->delete(route('admin.announcements.destroy', $announcement))->assertRedirect(route('admin.announcements.index'));
        $this->assertDatabaseMissing('announcements', ['id' => $announcement->id]);
    }

    public function test_schedule_and_audience_inputs_are_validated_without_writes(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        foreach ([
            ['title' => ''], ['description' => ''], ['audience' => 'admins'], ['is_active' => 'yes'],
            ['starts_at' => 'not a date'], ['expires_at' => now()->toDateTimeString()],
            ['expires_at' => now()->subDay()->toDateTimeString()], ['title' => str_repeat('x', 181)],
        ] as $invalid) {
            $this->post(route('admin.announcements.store'), $this->payload($invalid))->assertSessionHasErrors(array_keys($invalid));
        }
        $this->assertDatabaseCount('announcements', 0);
    }

    public function test_open_ended_announcement_and_exact_schedule_boundaries(): void
    {
        $current = Announcement::factory()->create(['starts_at' => now(), 'expires_at' => now()->addSecond()]);
        $openEnded = Announcement::factory()->create(['starts_at' => now(), 'expires_at' => null]);
        Announcement::factory()->create(['starts_at' => now()->addSecond()]);
        Announcement::factory()->create(['starts_at' => now()->subMinute(), 'expires_at' => now()]);
        Announcement::factory()->create(['is_active' => false]);
        $this->assertEqualsCanonicalizing([$current->id, $openEnded->id], Announcement::visibleTo(null)->pluck('id')->all());
        $this->travel(1)->seconds();
        $this->assertFalse(Announcement::visibleTo(null)->whereKey($current)->exists());
        $this->assertTrue(Announcement::visibleTo(null)->whereKey($openEnded)->exists());
    }

    public function test_guest_and_unpaid_customer_audiences_remain_separate(): void
    {
        $this->allAudiences();
        $this->assertEqualsCanonicalizing(['all', 'guests'], Announcement::visibleTo(null)->pluck('audience')->all());
        $this->assertEqualsCanonicalizing(['all', 'customers'], Announcement::visibleTo(User::factory()->create())->pluck('audience')->all());
    }

    public function test_trial_and_paid_members_receive_correct_audiences(): void
    {
        $this->allAudiences();
        $trial = $this->trialMember();
        $paid = User::factory()->activeMember()->create();
        $this->assertEqualsCanonicalizing(['all', 'customers', 'active_members', 'trial_members'], Announcement::visibleTo($trial)->pluck('audience')->all());
        $this->assertEqualsCanonicalizing(['all', 'customers', 'active_members', 'paid_members'], Announcement::visibleTo($paid)->pluck('audience')->all());
        $trial->forceFill(['membership_expires_at' => now()->addMonths(6)])->save();
        $this->assertEqualsCanonicalizing(['all', 'customers', 'active_members', 'paid_members'], Announcement::visibleTo($trial->fresh())->pluck('audience')->all());
    }

    public function test_expired_or_disabled_accounts_do_not_receive_active_member_announcements(): void
    {
        $this->allAudiences();
        $expired = $this->trialMember();
        $expired->forceFill(['trial_expires_at' => now()])->save();
        $this->assertEqualsCanonicalizing(['all', 'customers'], Announcement::visibleTo($expired)->pluck('audience')->all());
        $disabled = User::factory()->activeMember()->create(['is_active' => false]);
        $this->assertSame(['all'], Announcement::visibleTo($disabled)->pluck('audience')->all());
        $this->assertSame(['all'], Announcement::visibleTo(User::factory()->admin()->create())->pluck('audience')->all());
    }

    public function test_homepage_uses_targeted_messages_and_escapes_markup(): void
    {
        Announcement::factory()->create(['title' => 'Public service message', 'description' => '<script>alert("unsafe")</script>']);
        Announcement::factory()->create(['title' => 'Guest exclusive message', 'audience' => 'guests']);
        Announcement::factory()->create(['title' => 'Trial exclusive message', 'audience' => 'trial_members']);
        Announcement::factory()->create(['title' => 'Inactive message', 'is_active' => false]);
        $this->get(route('home'))->assertOk()->assertSee('Public service message')->assertSee('Guest exclusive message')
            ->assertDontSee('Trial exclusive message')->assertDontSee('Inactive message')
            ->assertSee('&lt;script&gt;alert(', false)->assertDontSee('<script>alert("unsafe")</script>', false);
        $this->actingAs($this->trialMember())->get(route('home'))->assertOk()->assertSee('Trial exclusive message')->assertDontSee('Guest exclusive message');
    }
}
