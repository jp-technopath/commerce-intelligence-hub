<?php

declare(strict_types=1);

namespace App\Filament\Resources\McpContentProposalResource\Pages;

use App\Filament\Resources\McpContentProposalResource;
use App\Models\Client;
use App\Models\McpContentProposal;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\Mcp\Commerce\McpContentProposalService;
use App\Services\Mcp\McpAuthorizationService;
use Filament\Actions;
use Filament\Forms;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

class ViewMcpContentProposal extends ViewRecord
{
    protected static string $resource = McpContentProposalResource::class;

    public function infolist(Infolist $infolist): Infolist
    {
        $this->getRecord()->loadMissing(['client', 'proposer', 'reviewer', 'approver', 'executor', 'rollbackSource']);

        return McpContentProposalResource::infolist($infolist);
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('check_live_state')
                ->label('Check Live Storefront Status')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->action(function (): void {
                    $user = auth()->user();
                    /** @var McpContentProposal $proposal */
                    $proposal = $this->getRecord();
                    if (! $user instanceof User) {
                        return;
                    }

                    try {
                        $status = app(McpContentProposalService::class)->checkLiveStatus($proposal, $user);
                        if ($status['matches_baseline'] && $status['matches_config'] && ! $status['expired']) {
                            Notification::make()
                                ->title('Live Storefront Matches Proposal Baseline')
                                ->body('No external Magento edits or customer rule changes were detected.')
                                ->success()
                                ->send();
                        } else {
                            Notification::make()
                                ->title('Live State Changed Since Proposal')
                                ->body('Baseline matches: ' . ($status['matches_baseline'] ? 'Yes' : 'No (Magento changed)') . ' | Config matches: ' . ($status['matches_config'] ? 'Yes' : 'No') . ' | Expired: ' . ($status['expired'] ? 'Yes' : 'No'))
                                ->warning()
                                ->persistent()
                                ->send();
                        }
                    } catch (\Throwable $e) {
                        Notification::make()->title('Live Check Failed')->body($e->getMessage())->danger()->persistent()->send();
                    }
                }),

            Actions\Action::make('approve_proposal')
                ->label('Approve Proposal')
                ->icon('heroicon-o-check-badge')
                ->color('success')
                ->requiresConfirmation()
                ->modalHeading('Approve Product Content Proposal')
                ->modalDescription('Approving locks in the reviewed before/after diff so it can be published to Magento.')
                ->form([
                    Forms\Components\Textarea::make('review_notes')
                        ->label('Reviewer Notes (Optional)')
                        ->rows(3),
                ])
                ->visible(function (): bool {
                    $user = auth()->user();
                    /** @var McpContentProposal $proposal */
                    $proposal = $this->getRecord();
                    if (! $user instanceof User || $proposal->status !== McpContentProposal::STATUS_PENDING_APPROVAL) {
                        return false;
                    }

                    $approvalType = $proposal->proposal_type === McpContentProposal::TYPE_ROLLBACK
                        ? 'mcp_content_rollback'
                        : 'mcp_content_proposal';

                    return ApprovalService::canApprove($user, $proposal, $approvalType);
                })
                ->action(function (array $data): void {
                    $user = auth()->user();
                    /** @var McpContentProposal $proposal */
                    $proposal = $this->getRecord();
                    if (! $user instanceof User) {
                        return;
                    }

                    try {
                        app(McpContentProposalService::class)->approve($proposal, $user, $data['review_notes'] ?? null);
                        $this->refreshFormData(['status', 'approved_by_user_id', 'approved_at', 'review_notes']);
                        Notification::make()->title('Proposal Approved')->success()->send();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Approval Failed')->body($e->getMessage())->danger()->persistent()->send();
                    }
                }),

            Actions\Action::make('reject_proposal')
                ->label('Reject')
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->requiresConfirmation()
                ->form([
                    Forms\Components\Textarea::make('review_notes')
                        ->label('Reason for Rejection')
                        ->required()
                        ->rows(3),
                ])
                ->visible(function (): bool {
                    $user = auth()->user();
                    /** @var McpContentProposal $proposal */
                    $proposal = $this->getRecord();
                    if (! $user instanceof User || ! in_array($proposal->status, [McpContentProposal::STATUS_PENDING_APPROVAL, McpContentProposal::STATUS_APPROVED], true)) {
                        return false;
                    }

                    $client = $proposal->client ?? Client::query()->find($proposal->client_id);

                    return $client instanceof Client
                        && app(McpAuthorizationService::class)->userHasMcpPermission($user, $client, 'mcp.content_approve');
                })
                ->action(function (array $data): void {
                    $user = auth()->user();
                    /** @var McpContentProposal $proposal */
                    $proposal = $this->getRecord();
                    if (! $user instanceof User) {
                        return;
                    }

                    try {
                        app(McpContentProposalService::class)->reject($proposal, $user, (string) $data['review_notes']);
                        Notification::make()->title('Proposal Rejected')->warning()->send();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Rejection Failed')->body($e->getMessage())->danger()->persistent()->send();
                    }
                }),

            Actions\Action::make('publish_proposal')
                ->label('Publish to Magento')
                ->icon('heroicon-o-cloud-arrow-up')
                ->color('primary')
                ->requiresConfirmation()
                ->modalHeading('Publish Approved Product Content to Magento')
                ->modalDescription('Executes the pre-validated minimal PUT update against the target storefront view and immediately reads the product back to verify.')
                ->visible(function (): bool {
                    $user = auth()->user();
                    /** @var McpContentProposal $proposal */
                    $proposal = $this->getRecord();
                    if (! $user instanceof User || $proposal->status !== McpContentProposal::STATUS_APPROVED) {
                        return false;
                    }

                    $client = $proposal->client ?? Client::query()->find($proposal->client_id);

                    return $client instanceof Client
                        && $client->isMcpWritesEnabled()
                        && app(McpAuthorizationService::class)->userHasMcpPermission($user, $client, 'mcp.content_publish');
                })
                ->action(function (): void {
                    $user = auth()->user();
                    /** @var McpContentProposal $proposal */
                    $proposal = $this->getRecord();
                    if (! $user instanceof User) {
                        return;
                    }

                    try {
                        $updated = app(McpContentProposalService::class)->publish($proposal, $user);
                        if ($updated->status === McpContentProposal::STATUS_PUBLISHED) {
                            Notification::make()->title('Published & Verified in Magento')->success()->send();
                        } else {
                            Notification::make()
                                ->title('Publication Status: ' . $updated->status)
                                ->body($updated->failure_reason ?: 'See validation and audit log for details.')
                                ->danger()
                                ->persistent()
                                ->send();
                        }
                    } catch (\Throwable $e) {
                        Notification::make()->title('Publication Blocked')->body($e->getMessage())->danger()->persistent()->send();
                    }
                }),

            Actions\Action::make('reconcile_uncertain')
                ->label('Reconcile Storefront State')
                ->icon('heroicon-o-wrench-screwdriver')
                ->color('warning')
                ->requiresConfirmation()
                ->visible(function (): bool {
                    $user = auth()->user();
                    /** @var McpContentProposal $proposal */
                    $proposal = $this->getRecord();
                    if (! $user instanceof User || $proposal->status !== McpContentProposal::STATUS_UNCERTAIN_RECONCILIATION) {
                        return false;
                    }

                    $client = $proposal->client ?? Client::query()->find($proposal->client_id);

                    return $client instanceof Client
                        && app(McpAuthorizationService::class)->userHasMcpPermission($user, $client, 'mcp.content_publish');
                })
                ->action(function (): void {
                    $user = auth()->user();
                    /** @var McpContentProposal $proposal */
                    $proposal = $this->getRecord();
                    if (! $user instanceof User) {
                        return;
                    }

                    try {
                        $updated = app(McpContentProposalService::class)->reconcileUncertain($proposal, $user);
                        Notification::make()->title("Reconciled Status: {$updated->status}")->info()->send();
                    } catch (\Throwable $e) {
                        Notification::make()->title('Reconciliation Failed')->body($e->getMessage())->danger()->persistent()->send();
                    }
                }),

            Actions\Action::make('request_rollback')
                ->label('Request Rollback')
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('warning')
                ->requiresConfirmation()
                ->modalHeading('Create Rollback Proposal')
                ->modalDescription('Creates a separately approved rollback proposal restoring the captured original storefront values, provided no external changes occurred after publication.')
                ->form([
                    Forms\Components\Textarea::make('rationale')
                        ->label('Rollback Reason')
                        ->default('Restore original storefront product content captured before publication.')
                        ->rows(2),
                ])
                ->visible(function (): bool {
                    $user = auth()->user();
                    /** @var McpContentProposal $proposal */
                    $proposal = $this->getRecord();
                    if (! $user instanceof User || $proposal->status !== McpContentProposal::STATUS_PUBLISHED) {
                        return false;
                    }

                    $client = $proposal->client ?? Client::query()->find($proposal->client_id);

                    return $client instanceof Client
                        && $client->isMcpProposalsEnabled()
                        && app(McpAuthorizationService::class)->userHasMcpPermission($user, $client, 'mcp.content_propose');
                })
                ->action(function (array $data): mixed {
                    $user = auth()->user();
                    /** @var McpContentProposal $proposal */
                    $proposal = $this->getRecord();
                    if (! $user instanceof User) {
                        return null;
                    }

                    try {
                        $rollback = app(McpContentProposalService::class)->createRollbackProposal(
                            $proposal,
                            $user,
                            $data['rationale'] ?? null,
                        );
                        Notification::make()->title('Rollback Proposal Created')->success()->send();

                        return redirect()->to(McpContentProposalResource::getUrl('view', ['record' => $rollback]));
                    } catch (\Throwable $e) {
                        Notification::make()->title('Rollback Blocked')->body($e->getMessage())->danger()->persistent()->send();

                        return null;
                    }
                }),
        ];
    }
}
