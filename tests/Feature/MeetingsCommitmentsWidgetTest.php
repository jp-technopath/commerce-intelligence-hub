<?php

namespace Tests\Feature;

use App\Enums\MeetingStatus;
use App\Filament\Widgets\Customer\MeetingsCommitmentsWidget;
use App\Models\Client;
use App\Models\ClientMeeting;
use App\Models\MeetingActionItem;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRoleAssignment;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class MeetingsCommitmentsWidgetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_client_user_cannot_view_internal_unshared_meetings_in_widget(): void
    {
        $client = Client::create([
            'name'          => 'Cambro',
            'industry'      => 'Manufacturing',
            'platform_type' => 'Shopify',
            'status'        => 'active',
        ]);

        $clientUser = User::factory()->create([
            'email'    => 'client@cambro.com',
            'is_admin' => false,
        ]);

        $clientRole = Role::where('name', Role::ROLE_CLIENT_USER)->first();

        UserRoleAssignment::create([
            'user_id'   => $clientUser->id,
            'role_id'   => $clientRole->id,
            'client_id' => $client->id,
            'is_active' => true,
        ]);

        $host = User::factory()->create(['name' => 'Nour Ayman']);

        $internalMeeting = ClientMeeting::create([
            'client_id'                 => $client->id,
            'title'                     => 'Internal Only Unshared Meeting',
            'meeting_start_at'          => now()->addDays(2),
            'internal_owner_id'         => $host->id,
            'visibility_classification' => 'internal',
            'is_customer_visible'       => false,
            'status'                    => MeetingStatus::Detected,
            'metadata'                  => [
                'meet_link'       => 'https://meet.google.com/abc-defg-hij',
                'html_link'       => 'https://www.google.com/calendar/event?eid=123456',
                'organizer_email' => 'nour@technopath.co',
            ],
        ]);

        $this->actingAs($clientUser);
        $this->assertFalse(MeetingsCommitmentsWidget::canView());

        Livewire::actingAs($clientUser)
            ->test(MeetingsCommitmentsWidget::class)
            ->assertSuccessful()
            ->assertDontSee('Internal Only Unshared Meeting')
            ->assertCanNotSeeTableRecords([$internalMeeting])
            ->assertTableActionHidden('view_meeting_details', $internalMeeting);
    }

    public function test_external_customer_admin_can_view_only_shared_meeting_and_redacted_modal_content(): void
    {
        $client = Client::create([
            'name'          => 'Cambro Test',
            'industry'      => 'Manufacturing',
            'platform_type' => 'Shopify',
            'status'        => 'active',
        ]);

        $customerUser = User::factory()->create([
            'email'    => 'client_prep@cambro.com',
            'is_admin' => false,
        ]);

        $customerAdminRole = Role::where('name', Role::ROLE_CUSTOMER_ADMIN)->firstOrFail();

        UserRoleAssignment::create([
            'user_id'   => $customerUser->id,
            'role_id'   => $customerAdminRole->id,
            'client_id' => $client->id,
            'is_active' => true,
        ]);

        $meeting = ClientMeeting::create([
            'client_id'                 => $client->id,
            'title'                     => 'Cambro Shared Sync',
            'meeting_start_at'          => now()->addDays(1),
            'visibility_classification' => 'customer_visible',
            'is_customer_visible'       => true,
            'status'                    => MeetingStatus::Detected,
            'metadata'                  => [
                'meet_link'       => 'https://meet.google.com/shared-meet-link',
                'html_link'       => 'https://www.google.com/calendar/event?eid=internal-only-eid',
                'organizer_email' => 'internal-organizer@technopath.co',
            ],
        ]);

        \App\Models\MeetingPrep::create([
            'client_meeting_id'              => $meeting->id,
            'recommended_agenda'             => "1. Internal unapproved topic (5 min)",
            'internal_summary'               => "PROJECT HEALTH: Overall GREEN/AMBER. Secret CMBR2-2224 internal note.",
            'edited_status_email_subject'    => 'Status Update Before Our Meeting – Cambro',
            'edited_status_email_body'       => '<p>Hi Cambro team,</p><p>Ahead of our meeting, here is our reviewed status update.</p>',
            'email_sent_at'                  => now()->subHour(),
            'email_to'                       => 'client_prep@cambro.com',
            'email_cc'                       => ['internal-cc@technopath.co'],
            'ai_provider'                    => 'openai',
            'ai_model'                       => 'gpt-4o',
        ]);

        \App\Models\MeetingFollowUp::create([
            'client_meeting_id'                => $meeting->id,
            'summary'                          => 'Internal AI Executive Summary Secret',
            'raw_notes'                        => 'Raw Confidential Notes',
            'transcript_text'                  => 'Raw Confidential Transcript',
            'edited_followup_email_subject'    => 'Meeting Summary and Next Steps – Cambro',
            'edited_followup_email_body'       => '<p>Thank you for meeting today. Here are the agreed next steps from our sync.</p>',
            'decisions'                        => ['Internal AI decision secret'],
            'email_sent_at'                    => now()->subMinutes(30),
            'email_to'                         => 'client_prep@cambro.com',
            'email_cc'                         => ['internal-cc@technopath.co'],
        ]);

        MeetingActionItem::create([
            'client_meeting_id'  => $meeting->id,
            'title'              => 'Customer Visible Action Item',
            'owner_name'         => 'Nour Ayman',
            'status'             => 'open',
            'is_customer_facing' => true,
        ]);

        MeetingActionItem::create([
            'client_meeting_id'  => $meeting->id,
            'title'              => 'Secret Internal Only Action Item',
            'owner_name'         => 'Nour Ayman',
            'status'             => 'open',
            'is_customer_facing' => false,
        ]);

        $this->actingAs($customerUser);
        $this->assertTrue(MeetingsCommitmentsWidget::canView());

        Livewire::actingAs($customerUser)
            ->test(MeetingsCommitmentsWidget::class)
            ->assertSuccessful()
            ->assertTableActionVisible('join_meeting', $meeting->id)
            ->assertTableActionVisible('view_meeting_details', $meeting->id)
            ->mountTableAction('view_meeting_details', $meeting->id)
            ->assertSee('https://meet.google.com/shared-meet-link')
            ->assertSee('Status Update Before Our Meeting – Cambro')
            ->assertSee('Ahead of our meeting, here is our reviewed status update.')
            ->assertSee('Meeting Summary and Next Steps – Cambro')
            ->assertSee('Here are the agreed next steps from our sync.')
            ->assertSee('Customer Visible Action Item')
            ->assertDontSee('Secret Internal Only Action Item')
            ->assertDontSee('Internal unapproved topic')
            ->assertDontSee('Internal AI decision secret')
            ->assertDontSee('CMBR2-2224')
            ->assertDontSee('Raw Confidential')
            ->assertDontSee('internal-only-eid')
            ->assertDontSee('internal-cc@technopath.co')
            ->assertDontSee('internal-organizer@technopath.co');
    }

    public function test_client_user_sees_in_preparation_placeholder_when_email_not_sent(): void
    {
        $client = Client::create([
            'name'          => 'Cambro Pending',
            'industry'      => 'Manufacturing',
            'platform_type' => 'Shopify',
            'status'        => 'active',
        ]);

        $clientUser = User::factory()->create([
            'email'    => 'client_pending@cambro.com',
            'is_admin' => false,
        ]);

        $customerAdminRole = Role::where('name', Role::ROLE_CUSTOMER_ADMIN)->firstOrFail();

        UserRoleAssignment::create([
            'user_id'   => $clientUser->id,
            'role_id'   => $customerAdminRole->id,
            'client_id' => $client->id,
            'is_active' => true,
        ]);

        $meeting = ClientMeeting::create([
            'client_id'                 => $client->id,
            'title'                     => 'Cambro Pending Sync',
            'meeting_start_at'          => now()->addDays(1),
            'visibility_classification' => 'customer_visible',
            'is_customer_visible'       => true,
            'status'                    => MeetingStatus::Detected,
        ]);

        \App\Models\MeetingPrep::create([
            'client_meeting_id'           => $meeting->id,
            'generated_status_email_body' => '<p>Internal unreviewed draft body</p>',
            'email_sent_at'               => null,
        ]);

        Livewire::actingAs($clientUser)
            ->test(MeetingsCommitmentsWidget::class)
            ->assertSuccessful()
            ->mountTableAction('view_meeting_details', $meeting->id)
            ->assertSee('Pre-Meeting Status Update In Preparation')
            ->assertDontSee('Internal unreviewed draft body');
    }

    public function test_admin_user_can_preview_draft_prep_before_sending(): void
    {
        $client = Client::create([
            'name'          => 'Cambro Admin Test',
            'industry'      => 'Manufacturing',
            'platform_type' => 'Shopify',
            'status'        => 'active',
        ]);

        $adminUser = User::factory()->create([
            'email'    => 'admin@technopath.co',
            'is_admin' => true,
        ]);

        $meeting = ClientMeeting::create([
            'client_id'         => $client->id,
            'title'             => 'Admin Draft Test Meeting',
            'meeting_start_at'  => now()->addDays(1),
            'status'            => MeetingStatus::Detected,
        ]);

        \App\Models\MeetingPrep::create([
            'client_meeting_id'           => $meeting->id,
            'generated_status_email_body' => '<p>AI drafted email for internal review</p>',
            'email_sent_at'               => null,
        ]);

        session(['current_client_id' => $client->id]);

        Livewire::actingAs($adminUser)
            ->test(MeetingsCommitmentsWidget::class)
            ->assertSuccessful()
            ->mountTableAction('view_meeting_details', $meeting->id)
            ->assertSee('In Draft / Not Sent to Client Yet')
            ->assertSee('AI drafted email for internal review');
    }
}

