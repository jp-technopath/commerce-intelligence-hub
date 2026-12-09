<?php

use App\Jobs\RunNightlyAnalysis;
use App\Jobs\TriggerIntegrationSync;
use App\Models\Integration;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Technopath Commerce Intelligence — Scheduled Tasks
|--------------------------------------------------------------------------
|
| Compatible with Laravel Cloud scheduling.
| All times are UTC. Configure via INTELLIGENCE_NIGHTLY_RUN_TIME env var.
|
*/

// Daily data sync — pull latest data from all active integrations
// Runs at 01:00 UTC so data is fresh before nightly analysis at 02:00
Schedule::call(function () {
    Integration::where('status', 'active')->each(function (Integration $integration) {
        TriggerIntegrationSync::dispatch($integration);
    });
})
    ->dailyAt('01:00')
    ->name('daily-integration-sync')
    ->withoutOverlapping(60);

// Nightly analysis — runs Change Detection Engine for all active clients
// Phase 4 will fully implement RunNightlyAnalysis
Schedule::job(new RunNightlyAnalysis())
    ->dailyAt(config('intelligence.nightly_run_time', '02:00'))
    ->name('nightly-intelligence-analysis')
    ->withoutOverlapping(60);

Schedule::job(new \App\Jobs\RunBusinessOpportunitiesJob())
    ->dailyAt(config('intelligence.opportunity_execution.run_time', '02:15'))
    ->name('nightly-business-opportunities')
    ->withoutOverlapping(60);

Schedule::job(new \App\Jobs\DispatchDueObjectiveEvaluationsJob())
    ->hourly()
    ->name('hourly-customer-local-objectives-check')
    ->withoutOverlapping(30);

// Stage 2 Shadow Parallel Evaluation — 14-day live observation alongside production
// Scheduled at 06:00 UTC (01:00 AM EST) after America/New_York day close (05:00 UTC) and daily syncs
Schedule::command('forge:shadow-daily --client=5')
    ->dailyAt(config('intelligence.shadow_mode.schedule_time', '06:00'))
    ->name('forge-stage2-shadow-daily-observation')
    ->withoutOverlapping(30);

// Customer meeting calendar scan — checks connected Google Calendars for upcoming meetings
Schedule::command('customer-meetings:scan-upcoming')
    ->hourly()
    ->name('customer-meetings:scan-upcoming')
    ->withoutOverlapping(30);

// Hourly PM work items and worklogs reconciliation across all customer accounts
Schedule::job(new \App\Jobs\ReconcilePmWorkItemsJob())
    ->hourly()
    ->name('reconcile-pm-work-items')
    ->withoutOverlapping(30);

// Project VM lifecycle — starts an idle timer and safely stops unused mapped VMs.
Schedule::command('devforge:shutdown-idle-vms')
    ->everyMinute()
    ->name('devforge:shutdown-idle-vms')
    ->withoutOverlapping(5);

// Worker API replay responses are short lived; completed job details are redacted after retention.
Schedule::command('devforge:prune-worker-api-data')
    ->dailyAt('03:30')
    ->name('devforge:prune-worker-api-data')
    ->withoutOverlapping(60);
