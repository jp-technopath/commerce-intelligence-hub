<?php

declare(strict_types=1);

namespace Tests\Feature\Authorization;

use App\Enums\ActionItemSource;
use App\Enums\ActionItemStatus;
use App\Enums\ClientStatus;
use App\Enums\MeetingSource;
use App\Enums\MeetingStatus;
use App\Filament\Resources\ClientMeetingResource;
use App\Filament\Resources\ClientMeetingResource\Pages\ViewClientMeeting;
use App\Filament\Resources\ClientMeetingResource\Widgets\GoogleWorkspaceStatusWidget;
use App\Filament\Widgets\Customer\CustomerKpiWidget;
use App\Filament\Widgets\Customer\MeetingsCommitmentsWidget;
use App\Filament\Widgets\Customer\NeedsAttentionWidget;
use App\Models\AuthorizationAuditLog;
use App\Models\Client;
use App\Models\ClientMeeting;
use App\Models\CustomerAttentionItem;
use App\Models\MeetingActionItem;
use App\Models\MeetingFollowUp;
use App\Models\MeetingPrep;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRoleAssignment;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\TestCase;

class CustomerMeetingRemediationTest extends TestCase
{
    use RefreshDatabase;

    protected Client $clientA;

    protected Client $clientB;

    protected User $superAdmin;

    protected User $staffOwner;

    protected User $externalProductOwner;

    protected User $externalCustomerAdmin;

    protected User $externalClientUser;

    protected User $externalMixedProposer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->clientA = Client::create([
            'name' => 'Cambro',
            'slug' => 'cambro',
            'platform_type' => 'Shopify',
            'status' => ClientStatus::Active->value,
        ]);

        $this->clientB = Client::create([
            'name' => 'Transpart',
            'slug' => 'transpart',
            'platform_type' => 'Adobe Commerce',
            'status' => ClientStatus::Active->value,
        ]);

        $saRole = Role::where('name', Role::ROLE_SUPER_ADMIN)->firstOrFail();
        $analystRole = Role::where('name', Role::ROLE_ANALYST)->firstOrFail();
        $poRole = Role::where('name', Role::ROLE_PRODUCT_OWNER)->firstOrFail();
        $custAdminRole = Role::where('name', Role::ROLE_CUSTOMER_ADMIN)->firstOrFail();
        $clientUserRole = Role::where('name', Role::ROLE_CLIENT_USER)->firstOrFail();
        $mcpProposerRole = Role::where('name', Role::ROLE_MCP_CONTENT_PROPOSER)->firstOrFail();

        $this->superAdmin = User::factory()->create(['id' => 2, 'email' => 'jp@technopath.co', 'name' => 'JP', 'is_admin' => true]);
        $this->staffOwner = User::factory()->create(['id' => 4, 'email' => 'nour@technopath.co', 'name' => 'Nour', 'is_admin' => false]);
        $this->externalProductOwner = User::factory()->create(['id' => 6, 'email' => 'jeanpaulhanna@gmail.com', 'name' => 'Test PO', 'is_admin' => false]);
        $this->externalCustomerAdmin = User::factory()->create(['email' => 'cadmin@cambro.example', 'is_admin' => false]);
        $this->externalClientUser = User::factory()->create(['email' => 'user@cambro.example', 'is_admin' => false]);
        $this->externalMixedProposer = User::factory()->create(['email' => 'mixed@cambro.example', 'is_admin' => false]);

        UserRoleAssignment::create(['user_id' => $this->superAdmin->id, 'role_id' => $saRole->id, 'client_id' => null, 'is_active' => true]);
        UserRoleAssignment::create(['user_id' => $this->staffOwner->id, 'role_id' => $analystRole->id, 'client_id' => $this->clientA->id, 'is_active' => true]);

        UserRoleAssignment::create(['user_id' => $this->externalProductOwner->id, 'role_id' => $poRole->id, 'client_id' => $this->clientA->id, 'is_active' => true]);
        UserRoleAssignment::create(['user_id' => $this->externalCustomerAdmin->id, 'role_id' => $custAdminRole->id, 'client_id' => $this->clientA->id, 'is_active' => true]);
        UserRoleAssignment::create(['user_id' => $this->externalClientUser->id, 'role_id' => $clientUserRole->id, 'client_id' => $this->clientA->id, 'is_active' => true]);

        UserRoleAssignment::create(['user_id' => $this->externalMixedProposer->id, 'role_id' => $clientUserRole->id, 'client_id' => $this->clientA->id, 'is_active' => true]);
        UserRoleAssignment::create(['user_id' => $this->externalMixedProposer->id, 'role_id' => $mcpProposerRole->id, 'client_id' => $this->clientA->id, 'is_active' => true]);
    }

    public function test_external_roles_cannot_view_internal_or_inconsistent_meetings_and_cross_tenant_is_blocked(): void
    {
        $base = [
            'client_id' => $this->clientA->id,
            'internal_owner_id' => $this->staffOwner->id,
            'meeting_start_at' => now()->addDay(),
            'status' => MeetingStatus::Detected,
            'source' => MeetingSource::GoogleCalendar,
        ];

        $defaultInternal = ClientMeeting::create(array_merge($base, [
            'title' => 'Internal Default Meeting',
            'visibility_classification' => 'internal',
            'is_customer_visible' => false,
        ]));

        $flagOnlyMismatch = ClientMeeting::create(array_merge($base, [
            'title' => 'Flag True But Internal Classification',
            'visibility_classification' => 'internal',
            'is_customer_visible' => true,
        ]));

        $classOnlyMismatch = ClientMeeting::create(array_merge($base, [
            'title' => 'Classification Customer Visible But Flag False',
            'visibility_classification' => 'customer_visible',
            'is_customer_visible' => false,
        ]));

        $nullClassification = ClientMeeting::create(array_merge($base, [
            'title' => 'Null Classification Mismatch',
            'visibility_classification' => null,
            'is_customer_visible' => true,
        ]));

        $privateFlagTrue = ClientMeeting::create(array_merge($base, [
            'title' => 'Private Classification Mismatch',
            'visibility_classification' => 'private',
            'is_customer_visible' => true,
        ]));

        $otherClientShared = ClientMeeting::create(array_merge($base, [
            'client_id' => $this->clientB->id,
            'title' => 'Transparts Shared Meeting',
            'visibility_classification' => 'customer_visible',
            'is_customer_visible' => true,
        ]));

        foreach ([
            $this->externalProductOwner,
            $this->externalCustomerAdmin,
            $this->externalClientUser,
            $this->externalMixedProposer,
        ] as $extUser) {
            $this->actingAs($extUser);
            $this->assertCount(0, ClientMeeting::query()->visibleTo($extUser)->get());
            $this->assertCount(0, ClientMeetingResource::getEloquentQuery()->get());

            foreach ([$defaultInternal, $flagOnlyMismatch, $classOnlyMismatch, $nullClassification, $privateFlagTrue, $otherClientShared] as $denied) {
                $this->assertFalse(Gate::forUser($extUser)->allows('view', $denied));
                $this->assertFalse($denied->isVisibleTo($extUser));
            }
        }

        // Mixed client_user + mcp_content_proposer (no meetings.view) still has zero viewAny / visible meetings even when shared
        $sharedClientA = ClientMeeting::create(array_merge($base, [
            'title' => 'Intentionally Shared Client A Meeting',
            'visibility_classification' => 'customer_visible',
            'is_customer_visible' => true,
        ]));

        $this->assertFalse(Gate::forUser($this->externalClientUser)->allows('view', $sharedClientA));
        $this->assertFalse(Gate::forUser($this->externalMixedProposer)->allows('view', $sharedClientA));
        $this->assertTrue(Gate::forUser($this->externalProductOwner)->allows('view', $sharedClientA));
        $this->assertTrue(Gate::forUser($this->externalCustomerAdmin)->allows('view', $sharedClientA));

        // Internal staff owner retains access to their own meetings, while non-owner staff in the same client
        // retains non-private internal meetings and NEVER sees private meetings owned by someone else
        $this->actingAs($this->staffOwner);
        $staffVisible = ClientMeeting::query()->visibleTo($this->staffOwner)->pluck('id')->all();
        $this->assertContains($defaultInternal->id, $staffVisible);
        $this->assertContains($sharedClientA->id, $staffVisible);

        $otherAnalyst = User::factory()->create(['email' => 'other-staff@technopath.co', 'is_admin' => false]);
        $analystRole = Role::where('name', Role::ROLE_ANALYST)->firstOrFail();
        UserRoleAssignment::create(['user_id' => $otherAnalyst->id, 'role_id' => $analystRole->id, 'client_id' => $this->clientA->id, 'is_active' => true]);

        $this->actingAs($otherAnalyst);
        $otherStaffVisible = ClientMeeting::query()->visibleTo($otherAnalyst)->pluck('id')->all();
        $this->assertContains($defaultInternal->id, $otherStaffVisible);
        $this->assertContains($sharedClientA->id, $otherStaffVisible);
        $this->assertNotContains($privateFlagTrue->id, $otherStaffVisible);
    }

    public function test_view_client_meeting_redacts_internal_summary_unsent_content_jira_links_and_non_customer_items(): void
    {
        $shared = ClientMeeting::create([
            'client_id' => $this->clientA->id,
            'internal_owner_id' => $this->staffOwner->id,
            'title' => 'Approved Shared Cambro Review',
            'meeting_start_at' => now()->addDay(),
            'visibility_classification' => 'customer_visible',
            'is_customer_visible' => true,
            'status' => MeetingStatus::Detected,
            'source' => MeetingSource::GoogleCalendar,
        ]);

        MeetingPrep::create([
            'client_meeting_id' => $shared->id,
            'internal_summary' => 'CONFIDENTIAL INTERNAL PREP SUMMARY',
            'recommended_agenda' => ['Internal secret agenda topic'],
            'edited_status_email_subject' => 'Approved Customer Status Update',
            'edited_status_email_body' => '<p>Publicly sent customer update body.</p>',
            'email_sent_at' => now()->subHour(),
            'email_to' => 'cadmin@cambro.example',
        ]);

        MeetingFollowUp::create([
            'client_meeting_id' => $shared->id,
            'summary' => 'CONFIDENTIAL AI FOLLOWUP SUMMARY',
            'raw_notes' => 'CONFIDENTIAL RAW NOTES',
            'transcript_text' => 'CONFIDENTIAL RAW TRANSCRIPT',
            'decisions' => ['Confidential AI Decision'],
            'open_questions' => ['Confidential AI Open Question'],
            'generated_followup_email_subject' => 'Unsent FollowUp Draft Subject',
            'generated_followup_email_body' => '<p>UNSENT FOLLOWUP DRAFT BODY</p>',
            'email_sent_at' => null,
        ]);

        MeetingActionItem::create([
            'client_meeting_id' => $shared->id,
            'title' => 'Visible Customer Action Item',
            'owner_name' => 'Nour',
            'status' => ActionItemStatus::Open,
            'source' => ActionItemSource::Manual,
            'jira_issue_key' => 'CMBR2-9999',
            'is_customer_facing' => true,
        ]);

        MeetingActionItem::create([
            'client_meeting_id' => $shared->id,
            'title' => 'Hidden Internal Engineering Action Item',
            'owner_name' => 'JP',
            'status' => ActionItemStatus::Open,
            'source' => ActionItemSource::Ai,
            'jira_issue_key' => 'CMBR2-8888',
            'is_customer_facing' => false,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->externalCustomerAdmin);

        $this->assertFalse(GoogleWorkspaceStatusWidget::canView());

        $this->get('/google/workspace/connect')->assertStatus(403);
        $this->get('/google/workspace/revoke')->assertStatus(403);

        Livewire::test(ViewClientMeeting::class, ['record' => $shared->getRouteKey()])
            ->assertOk()
            ->assertSee('Approved Customer Status Update')
            ->assertSee('Publicly sent customer update body.')
            ->assertSee('No customer-approved post-meeting follow-up has been sent yet.')
            ->assertSee('Visible Customer Action Item')
            ->assertDontSee('CONFIDENTIAL INTERNAL PREP SUMMARY')
            ->assertDontSee('Internal secret agenda topic')
            ->assertDontSee('CONFIDENTIAL AI FOLLOWUP SUMMARY')
            ->assertDontSee('CONFIDENTIAL RAW NOTES')
            ->assertDontSee('CONFIDENTIAL RAW TRANSCRIPT')
            ->assertDontSee('Confidential AI Decision')
            ->assertDontSee('Confidential AI Open Question')
            ->assertDontSee('UNSENT FOLLOWUP DRAFT BODY')
            ->assertDontSee('Hidden Internal Engineering Action Item')
            ->assertDontSee('CMBR2-9999')
            ->assertDontSee('CMBR2-8888');
    }

    public function test_needs_attention_and_remediation_command_quarantine_reversibly_and_preserve_user_2(): void
    {
        $internalMeeting = ClientMeeting::create([
            'client_id' => $this->clientA->id,
            'internal_owner_id' => $this->staffOwner->id,
            'title' => 'Confidential Internal Roadmap Meeting',
            'meeting_start_at' => now()->subDay(),
            'visibility_classification' => 'internal',
            'is_customer_visible' => false,
            'status' => MeetingStatus::Detected,
            'source' => MeetingSource::GoogleCalendar,
        ]);

        $internalActionItem = MeetingActionItem::create([
            'client_meeting_id' => $internalMeeting->id,
            'title' => 'Internal Meeting Derived Task',
            'owner_name' => 'Nour',
            'status' => ActionItemStatus::Open,
            'source' => ActionItemSource::Ai,
            'is_customer_facing' => true,
        ]);

        $unauthorizedAtt = CustomerAttentionItem::create([
            'client_id' => $this->clientA->id,
            'category' => 'customer_action_item',
            'title' => 'Internal Meeting Derived Task',
            'description' => 'Assigned to Nour from Confidential Internal Roadmap Meeting',
            'severity' => 'high',
            'source_type' => 'meeting_action_item',
            'source_id' => (string) $internalActionItem->id,
            'is_resolved' => false,
        ]);

        $legitimateWorkAtt = CustomerAttentionItem::create([
            'client_id' => $this->clientA->id,
            'category' => 'waiting_on_customer',
            'title' => 'CMBR2-100: Review Staging',
            'description' => 'Waiting on customer review',
            'severity' => 'info',
            'source_type' => 'manual',
            'source_id' => '999999',
            'is_resolved' => false,
        ]);

        // Even BEFORE running sync or command, scopeUnresolved() denies unauthorized meeting attention rows
        $unresolvedIds = CustomerAttentionItem::where('client_id', $this->clientA->id)->unresolved()->pluck('id')->all();
        $this->assertNotContains($unauthorizedAtt->id, $unresolvedIds);
        $this->assertContains($legitimateWorkAtt->id, $unresolvedIds);

        // External user gets 0 attention count for internal meeting item
        session(['current_client_id' => $this->clientA->id]);
        Livewire::actingAs($this->externalClientUser)
            ->test(CustomerKpiWidget::class)
            ->assertSee('1'); // Only the non-meeting attention row

        // Dry-run command leaves DB unchanged
        $recordPath = storage_path('app/backups/test_remediation_' . uniqid() . '.json');
        $exitDry = Artisan::call('forge:remediate-meeting-authorization', [
            '--actor-id' => $this->superAdmin->id,
            '--json' => true,
        ]);
        $this->assertSame(0, $exitDry);
        $this->assertFalse((bool) $unauthorizedAtt->fresh()->is_resolved);
        $this->assertSame('customer_action_item', $unauthorizedAtt->fresh()->category);
        $this->assertTrue(UserRoleAssignment::where('user_id', $this->externalProductOwner->id)->currentlyActive()->exists());

        // Apply command reversibly
        $exitApply = Artisan::call('forge:remediate-meeting-authorization', [
            '--apply' => true,
            '--actor-id' => $this->superAdmin->id,
            '--record-out' => $recordPath,
            '--json' => true,
        ]);
        $this->assertSame(0, $exitApply);
        $applyOutput = json_decode(Artisan::output(), true);

        $this->assertSame(1, $applyOutput['personal_test_account']['assignments_deactivated_count']);
        $this->assertSame(1, $applyOutput['attention_items']['quarantined_count']);
        $this->assertArrayNotHasKey('title', $applyOutput['attention_items']['rows_before'][0]);

        // Quarantined row still exists in DB (never deleted!), source records intact, user_id=2 untouched!
        $freshAtt = $unauthorizedAtt->fresh();
        $this->assertNotNull($freshAtt);
        $this->assertSame(CustomerAttentionItem::QUARANTINED_MEETING_CATEGORY, $freshAtt->category);
        $this->assertTrue((bool) $freshAtt->is_resolved);
        $this->assertNotNull($internalMeeting->fresh());
        $this->assertNotNull($internalActionItem->fresh());
        $this->assertTrue($this->superAdmin->fresh()->isSuperAdmin());
        $this->assertCount(0, $this->externalProductOwner->fresh()->activeRoleAssignments()->get());
        $this->assertFalse($this->externalProductOwner->fresh()->canAccessPanel(Filament::getPanel('admin')));

        $this->assertTrue(AuthorizationAuditLog::where('action', 'personal_test_account_deactivated')->exists());
        $this->assertTrue(AuthorizationAuditLog::where('action', 'unauthorized_meeting_attention_items_quarantined')->exists());

        // NeedsAttentionWidget renders only the legitimate item and rejects completing the unauthorized meeting item
        Livewire::actingAs($this->externalClientUser)
            ->test(NeedsAttentionWidget::class)
            ->assertSee('CMBR2-100: Review Staging')
            ->assertDontSee('Internal Meeting Derived Task')
            ->callTableAction('complete_action_item', $unauthorizedAtt);

        $this->assertSame(ActionItemStatus::Open, $internalActionItem->fresh()->status);

        // Subsequent NeedsAttentionWidget sync does NOT recreate unauthorized item
        NeedsAttentionWidget::syncCustomerActionItems($this->clientA->id);
        $this->assertSame(1, CustomerAttentionItem::where('source_type', 'meeting_action_item')->where('source_id', (string) $internalActionItem->id)->count());
        $this->assertSame(0, CustomerAttentionItem::where('client_id', $this->clientA->id)->where('source_type', 'meeting_action_item')->unresolved()->count());

        // Rollback cleanly restores original states
        $exitRollback = Artisan::call('forge:remediate-meeting-authorization', [
            '--apply' => true,
            '--actor-id' => $this->superAdmin->id,
            '--rollback-file' => $recordPath,
            '--json' => true,
        ]);
        $this->assertSame(0, $exitRollback);
        $this->assertSame('customer_action_item', $unauthorizedAtt->fresh()->category);
        $this->assertFalse((bool) $unauthorizedAtt->fresh()->is_resolved);
        $this->assertCount(1, $this->externalProductOwner->fresh()->activeRoleAssignments()->get());

        @unlink($recordPath);
    }
}
