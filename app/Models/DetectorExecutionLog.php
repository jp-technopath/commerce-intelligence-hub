<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DetectorExecutionLog extends Model
{
    protected $fillable = [
        'client_id',
        'detector_key',
        'detector_group',
        'execution_mode',
        'evaluation_frequency',
        'status',
        'skip_reason',
        'error_message',
        'qualifying_count',
        'suppressed_count',
        'persisted_count',
        'updated_existing_count',
        'dequalified_count',
        'source_sync_log_id',
        'verified_coverage_days',
        'started_at',
        'completed_at',
        'next_due_at',
        'metadata_json',
    ];

    protected $casts = [
        'metadata_json'          => 'array',
        'started_at'             => 'datetime',
        'completed_at'           => 'datetime',
        'next_due_at'            => 'datetime',
        'qualifying_count'       => 'integer',
        'suppressed_count'       => 'integer',
        'persisted_count'        => 'integer',
        'updated_existing_count' => 'integer',
        'dequalified_count'      => 'integer',
        'verified_coverage_days' => 'integer',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }
}
