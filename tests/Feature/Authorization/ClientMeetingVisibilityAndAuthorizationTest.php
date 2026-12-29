<?php

declare(strict_types=1);

namespace Tests\Feature\Authorization;

use App\Enums\ActionItemSource;
use App\Enums\ActionItemStatus;
use App\Enums\ClientStatus;
use App\Enums\MeetingSource;
use App\Enums\MeetingStatus;
use App\Filament\Resources\ClientMeetingResource;
use App\Filament\Resources\ClientMeetingResource\Pages\CreateClientMeeting;
use App\Filament\Resources\ClientMeetingResource\Pages\EditClientMeeting;
use App\Filament\Resources\ClientMeetingResource\Pages\ListClientMeetings;
use App\Filament\Resources\ClientMeetingResource\Pages\ViewClientMeeting;
use App\Filament\Widgets\Manager\ManagerMeetingIntelligenceWidget;
use App\Models\Client;
use App\Models\ClientMeeting;
use App\Models\MeetingActionItem;
use App\Models\MeetingFollowUp;
use App\Models\MeetingPrep;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRoleAssignment;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

class ClientMeetingVisibilityAndAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected Client $assignedClient;

    protected Client $unassignedClient;

    protected User $superAdmin;

    protected User $ownerStaff;

    protected User $scopedAnalyst;

    protected User $opsFinance;

    protected User $scannerStaff;

    protected User $externalUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->assignedClient = Client::create([
            'name' => 'Assigned Customer',
            'slug' => 'assigned-customer',
            'platform_type' => 'Adobe Commerce',
            'status' => ClientStatus::Active->value,
        ]);

        $this->unassignedClient = Client::create([
            'name' => 'Unassigned Customer',
            'slug' => 'unassigned-customer',
            'platform_type' => 'Shopify',
            'status' => ClientStatus::Active->value,
        ]);

        $saRole = Role::where('name', Role::ROLE_SUPER_ADMIN)->firstOrFail();
        $analystRole = Role::where('name', Role::ROLE_ANALYST)->firstOrFail();
        $opsFinRole = Role::where('name', Role::ROLE_OPERATIONS_FINANCE)->firstOrFail();
        $clientUserRole = Role::where('name', Role::ROLE_CLIENT_USER)->firstOrFail();

        $this->superAdmin = User::factory()->create(['email' => 'jp@technopath.co', 'name' => 'Super Admin', 'is_admin' => true]);
        $this->ownerStaff = User::factory()->create(['email' => 'donia@technopath.co', 'name' => 'Owner Staff', 'is_admin' => false]);
        $this->scopedAnalyst = User::factory()->create(['email' => 'nour@technopath.co', 'name' => 'Scoped Analyst', 'is_admin' => false]);
        $this->opsFinance = User::factory()->create(['email' => 'nick@technopath.co', 'name' => 'Ops Finance', 'is_admin' => false]);
        $this->scannerStaff = User::factory()->create(['email' => 'scanner@technopath.co', 'name' => 'Scanner Staff', 'is_admin' => false]);
        $this->externalUser = User::factory()->create(['email' => 'kelly@customer.example.com', 'name' => 'External User', 'is_admin' => false]);

        UserRoleAssignment::create(['user_id' => $this->superAdmin->id, 'role_id' => $saRole->id, 'client_id' => null, 'is_active' => true]);
        UserRoleAssignment::create(['user_id' => $this->ownerStaff->id, 'role_id' => $analystRole->id, 'client_id' => $this->assignedClient->id, 'is_active' => true]);
        UserRoleAssignment::create(['user_id' => $this->scopedAnalyst->id, 'role_id' => $analystRole->id, 'client_id' => $this->assignedClient->id, 'is_active' => true]);
        UserRoleAssignment::create(['user_id' => $this->opsFinance->id, 'role_id' => $opsFinRole->id, 'client_id' => null, 'is_active' => true]);
        UserRoleAssignment::create(['user_id' => $this->scannerStaff->id, 'role_id' => $analystRole->id, 'client_id' => $this->assignedClient->id, 'is_active' => true]);
        UserRoleAssignment::create(['user_id' => $this->externalUser->id, 'role_id' => $clientUserRole->id, 'client_id' => $this->assignedClient->id, 'is_active' => true]);
    }

    public function test_verified_internal_participant_gets_read_only_access_without_leaking_private_unattended_scanned_external_or_unassigned_meetings(): void
    {
        $base = [
            'meeting_start_at' => now()->addDay(),
            'meeting_end_at' => now()->addDay()->addHour(),
            'timezone' => 'UTC',
            'status' => MeetingStatus::Detected,
            'source' => MeetingSource::GoogleCalendar,
        ];

        $attendedInternal = ClientMeeting::create(array_merge($base, [
            'title' => 'Higher Management Internal Sync',
            'client_id' => null,
            'internal_owner_id' => $this->ownerStaff->id,
            'scanned_by_user_id' => $this->scannerStaff->id,
            'visibility_classification' => 'internal',
            'is_customer_visible' => false,
            'internal_attendees' => [
                ['name' => 'Owner', 'email' => 'donia@technopath.co'],
                ['name' => 'Scoped Analyst', 'email' => 'Nour@Technopath.CO'],
                ['name' => 'Ops Finance', 'email' => 'nick@technopath.co'],
                // External user email injected here must still NEVER grant external user internal visibility
                ['name' => 'External User', 'email' => 'kelly@customer.example.com'],
            ],
        ]));

        $unattendedInternal = ClientMeeting::create(array_merge($base, [
            'title' => 'Confidential Compensation Discussion',
            'client_id' => null,
            'internal_owner_id' => $this->ownerStaff->id,
            'scanned_by_user_id' => $this->scannerStaff->id,
            'visibility_classification' => 'internal',
            'is_customer_visible' => false,
            'internal_attendees' => [['name' => 'Owner', 'email' => 'donia@technopath.co']],
        ]));

        $privateAttended = ClientMeeting::create(array_merge($base, [
            'title' => 'Private HR 1-on-1',
            'client_id' => null,
            'internal_owner_id' => $this->ownerStaff->id,
            'visibility_classification' => 'private',
            'is_customer_visible' => false,
            'internal_attendees' => [
                ['name' => 'Owner', 'email' => 'donia@technopath.co'],
                ['name' => 'Scoped Analyst', 'email' => 'nour@technopath.co'],
                ['name' => 'Ops Finance', 'email' => 'nick@technopath.co'],
            ],
        ]));

        $externalAttendeeOnly = ClientMeeting::create(array_merge($base, [
            'title' => 'Misclassified External Email Test',
            'client_id' => null,
            'internal_owner_id' => $this->ownerStaff->id,
            'visibility_classification' => 'internal',
            'is_customer_visible' => false,
            'internal_attendees' => [['name' => 'Owner', 'email' => 'donia@technopath.co']],
            'external_attendees' => [['name' => 'Nour', 'email' => 'nour@technopath.co']],
        ]));

        $assignedClientMeeting = ClientMeeting::create(array_merge($base, [
            'title' => 'Assigned Customer Weekly',
            'client_id' => $this->assignedClient->id,
            'internal_owner_id' => $this->ownerStaff->id,
            'visibility_classification' => 'internal',
            'is_customer_visible' => false,
        ]));

        $unassignedClientAttended = ClientMeeting::create(array_merge($base, [
            'title' => 'Unassigned Customer Sync',
            'client_id' => $this->unassignedClient->id,
            'internal_owner_id' => $this->ownerStaff->id,
            'visibility_classification' => 'internal',
            'is_customer_visible' => false,
            'internal_attendees' => [['name' => 'Nour', 'email' => 'nour@technopath.co']],
        ]));

        // Scoped Analyst: sees attended internal + assigned customer; NEVER sees unattended, private, external-only, or unassigned customer!
        $this->actingAs($this->scopedAnalyst);
        $analystIds = ClientMeetingResource::getEloquentQuery()->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$attendedInternal->id, $assignedClientMeeting->id], $analystIds);
        $this->assertTrue(Gate::forUser($this->scopedAnalyst)->allows('view', $attendedInternal));
        $this->assertFalse(Gate::forUser($this->scopedAnalyst)->allows('update', $attendedInternal));
        $this->assertFalse(Gate::forUser($this->scopedAnalyst)->allows('delete', $attendedInternal));
        $this->assertFalse(Gate::forUser($this->scopedAnalyst)->allows('view', $unattendedInternal));
        $this->assertFalse(Gate::forUser($this->scopedAnalyst)->allows('view', $privateAttended));
        $this->assertFalse(Gate::forUser($this->scopedAnalyst)->allows('view', $externalAttendeeOnly));
        $this->assertFalse(Gate::forUser($this->scopedAnalyst)->allows('view', $unassignedClientAttended));

        // Direct HTTP record checks for Scoped Analyst (EloquentQuery scoping returns 404 for hidden records, 403 for read-only edit)
        $this->get(ClientMeetingResource::getUrl('view', ['record' => $attendedInternal]))->assertStatus(200);
        $this->get(ClientMeetingResource::getUrl('edit', ['record' => $attendedInternal]))->assertStatus(403);
        $this->get(ClientMeetingResource::getUrl('view', ['record' => $privateAttended]))->assertStatus(404);
        $this->get(ClientMeetingResource::getUrl('view', ['record' => $unattendedInternal]))->assertStatus(404);
        $this->get(ClientMeetingResource::getUrl('view', ['record' => $unassignedClientAttended]))->assertStatus(404);

        // Ops Finance (Nick): sees attended internal + portfolio assigned customer (because clients.view_any grants all clients);
        // NEVER sees unattended internal or private internal, and CANNOT edit/delete non-owned attended internal!
        $this->actingAs($this->opsFinance);
        $nickIds = ClientMeetingResource::getEloquentQuery()->pluck('id')->all();
        $this->assertContains($attendedInternal->id, $nickIds);
        $this->assertContains($assignedClientMeeting->id, $nickIds);
        $this->assertNotContains($unattendedInternal->id, $nickIds);
        $this->assertNotContains($privateAttended->id, $nickIds);
        $this->assertFalse(Gate::forUser($this->opsFinance)->allows('update', $attendedInternal));
        $this->assertFalse(Gate::forUser($this->opsFinance)->allows('delete', $attendedInternal));

        // Scanner Staff: scanning alone NEVER grants access to unattended internal meeting!
        $this->actingAs($this->scannerStaff);
        $scannerIds = ClientMeetingResource::getEloquentQuery()->pluck('id')->all();
        $this->assertNotContains($attendedInternal->id, $scannerIds);
        $this->assertNotContains($unattendedInternal->id, $scannerIds);
        $this->assertFalse(Gate::forUser($this->scannerStaff)->allows('view', $unattendedInternal));

        // External User: NEVER sees internal unmapped meeting even if email placed in internal_attendees
        $this->assertFalse(Gate::forUser($this->externalUser)->allows('view', $attendedInternal));
        $this->assertFalse(Gate::forUser($this->externalUser)->allows('update', $assignedClientMeeting));

        // Ownership-based reporting (`scopeOwnedOrCreatedBy`) must STILL exclude attended non-owned meetings
        $ownedCount = ClientMeeting::query()->ownedOrCreatedBy($this->scopedAnalyst)->count();
        $this->assertSame(0, $ownedCount);
    }

    public function test_read_only_attendee_cannot_invoke_any_livewire_or_widget_mutation_and_cannot_create_for_unassigned_client(): void
    {
        $attendedInternal = ClientMeeting::create([
            'title' => 'Owner Only Mutable Meeting',
            'client_id' => null,
            'internal_owner_id' => $this->ownerStaff->id,
            'visibility_classification' => 'internal',
            'is_customer_visible' => false,
            'meeting_start_at' => now()->addDay(),
            'status' => MeetingStatus::Detected,
            'source' => MeetingSource::GoogleCalendar,
            'internal_attendees' => [['name' => 'Scoped Analyst', 'email' => 'nour@technopath.co']],
        ]);

        MeetingPrep::create([
            'client_meeting_id' => $attendedInternal->id,
            'jira_project_key' => 'TPF',
            'internal_summary' => 'Prep summary',
            'recommended_agenda' => ['Item 1'],
            'generated_at' => now(),
        ]);

        $followUp = MeetingFollowUp::create([
            'client_meeting_id' => $attendedInternal->id,
            'summary' => 'Summary',
            'raw_notes' => 'Original Owner Notes',
            'suggested_action_items' => [['title' => 'AI Task', 'description' => 'Desc']],
            'generated_at' => now(),
        ]);

        $ownActionItem = MeetingActionItem::create([
            'client_meeting_id' => $attendedInternal->id,
            'meeting_follow_up_id' => $followUp->id,
            'title' => 'Owner Task',
            'status' => ActionItemStatus::Open,
            'source' => ActionItemSource::Manual,
        ]);

        // Unrelated meeting action item to test IDOR protection on createJiraTaskForActionItem
        $otherMeeting = ClientMeeting::create([
            'title' => 'Other Customer Meeting',
            'client_id' => $this->unassignedClient->id,
            'internal_owner_id' => $this->ownerStaff->id,
            'meeting_start_at' => now()->addDay(),
            'status' => MeetingStatus::Detected,
            'source' => MeetingSource::Manual,
        ]);
        $otherActionItem = MeetingActionItem::create([
            'client_meeting_id' => $otherMeeting->id,
            'title' => 'Unrelated Task',
            'status' => ActionItemStatus::Open,
            'source' => ActionItemSource::Manual,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        // Scoped Analyst can view, but header actions & all Livewire mutations are denied (403)
        $this->actingAs($this->scopedAnalyst);

        $lw = Livewire::test(ViewClientMeeting::class, ['record' => $attendedInternal->getRouteKey()])
            ->assertOk()
            ->assertActionDoesNotExist('generatePrep')
            ->assertActionDoesNotExist('generateFollowUp')
            ->assertActionDoesNotExist('edit')
            ->assertDontSee('Save Notes')
            ->assertDontSee('Pull from Google Meet')
            ->assertDontSee('Save as Draft');

        foreach ([
            ['saveMeetingNotes', ['Tampered Notes', 'Tampered Transcript']],
            ['acceptSuggestedItem', [0]],
            ['dismissSuggestedItem', [0]],
            ['createJiraTaskForActionItem', [$ownActionItem->id]],
            ['pullGoogleMeetTranscript', []],
            ['sendPrepEmailDraft', ['x@example.com', 'Subj', 'Body']],
            ['sendFollowUpEmailDraft', ['x@example.com', 'Subj', 'Body']],
            ['sendPrepEmail', ['x@example.com', 'Subj', 'Body']],
            ['sendFollowUpEmail', ['x@example.com', 'Subj', 'Body']],
        ] as [$method, $args]) {
            Livewire::test(ViewClientMeeting::class, ['record' => $attendedInternal->getRouteKey()])
                ->call($method, ...$args)
                ->assertForbidden();
        }

        // Owner notes & suggestions must remain untouched
        $this->assertSame('Original Owner Notes', $followUp->fresh()->raw_notes);
        $this->assertCount(1, $followUp->fresh()->suggested_action_items);

        // Manager widget assignOwner must reject non-owner attendee (403)
        Livewire::test(ManagerMeetingIntelligenceWidget::class)
            ->call('assignOwner', $attendedInternal->id, $this->scopedAnalyst->id)
            ->assertForbidden();

        $this->assertSame($this->ownerStaff->id, $attendedInternal->fresh()->internal_owner_id);

        // Even Owner cannot execute IDOR Jira task creation against another meeting's action item ID!
        $this->actingAs($this->ownerStaff);
        $ownerLw = Livewire::test(ViewClientMeeting::class, ['record' => $attendedInternal->getRouteKey()])
            ->assertOk()
            ->assertActionVisible('generatePrep');
        try {
            $ownerLw->call('createJiraTaskForActionItem', $otherActionItem->id);
            $this->fail('Expected ModelNotFoundException when referencing another meeting action item ID.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            $this->assertNull($otherActionItem->fresh()->jira_issue_key);
        }

        // Non-super-admin cannot spoof an unassigned client_id during meeting creation
        $this->actingAs($this->scopedAnalyst);
        Livewire::test(CreateClientMeeting::class)
            ->fillForm([
                'title' => 'Spoofed Customer Meeting',
                'client_id' => $this->unassignedClient->id,
                'meeting_start_at' => now()->addDays(2)->format('Y-m-d H:i:s'),
            ])
            ->call('create')
            ->assertForbidden();

        // Owner CAN edit their own unmapped meeting when holding meetings.update
        $this->assertTrue(Gate::forUser($this->ownerStaff)->allows('update', $attendedInternal));
        $this->actingAs($this->ownerStaff);
        Livewire::test(EditClientMeeting::class, ['record' => $attendedInternal->getRouteKey()])->assertOk();
    }

    public function test_nour_provisioning_command_default_clients_include_goldkamp_and_preserves_mcp_proposer_dry_run(): void
    {
        $targetClients = [
            1 => ['name' => 'Cambro', 'slug' => 'cambro', 'is_internal' => false],
            2 => ['name' => 'Transpart', 'slug' => 'transpart', 'is_internal' => false],
            3 => ['name' => 'USG', 'slug' => 'usg', 'is_internal' => false],
            4 => ['name' => 'Create Pharmacy', 'slug' => 'create-pharmacy', 'is_internal' => false],
            5 => ['name' => 'Goldkamp', 'slug' => 'goldkamp', 'is_internal' => false],
            548 => ['name' => 'Technopath Internal', 'slug' => 'technopath-internal', 'is_internal' => true],
        ];
        UserRoleAssignment::query()->whereIn('client_id', [1, 2, 3, 4, 5, 548])->delete();
        Client::query()->whereIn('slug', array_column($targetClients, 'slug'))->delete();
        Client::query()->whereIn('id', array_keys($targetClients))->delete();

        foreach ($targetClients as $cid => $attrs) {
            \Illuminate\Support\Facades\DB::table('clients')->insert([
                'id' => $cid,
                'name' => $attrs['name'],
                'slug' => $attrs['slug'],
                'platform_type' => 'Adobe Commerce',
                'status' => ClientStatus::Active->value,
                'is_internal' => $attrs['is_internal'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        $c2 = Client::query()->findOrFail(2);

        $saRole = Role::where('name', Role::ROLE_SUPER_ADMIN)->firstOrFail();
        $proposerRole = Role::where('name', Role::ROLE_MCP_CONTENT_PROPOSER)->firstOrFail();
        UserRoleAssignment::create(['user_id' => $this->scopedAnalyst->id, 'role_id' => $saRole->id, 'client_id' => null, 'is_active' => true]);
        UserRoleAssignment::create(['user_id' => $this->scopedAnalyst->id, 'role_id' => $proposerRole->id, 'client_id' => $c2->id, 'is_active' => true]);

        $code = Artisan::call('mcp:provision-phase4a1-staff-roles', [
            '--include-nour' => true,
            '--actor-id' => $this->superAdmin->id,
            '--json' => true,
        ]);

        $rawOutput = Artisan::output();
        $this->assertSame(0, $code, $rawOutput);
        $payload = json_decode($rawOutput, true);
        $this->assertSame([1, 2, 3, 4, 5, 548], $payload['nour_transition']['target_analyst_client_ids'] ?? []);
        $this->assertContains(5, $payload['nour_transition']['target_analyst_client_ids'] ?? []);
        $preservedRoles = array_column((array) ($payload['nour_transition']['preserved_non_super_admin_assignments'] ?? []), 'role');
        $this->assertContains(Role::ROLE_MCP_CONTENT_PROPOSER, $preservedRoles);
    }
}
