<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class McpUsageDailyRollup extends Model
{
    protected $fillable = [
        'usage_date',
        'client_id',
        'user_id',
        'tool_name',
        'traffic_category',
        'invocation_count',
        'success_count',
        'error_count',
        'throttled_count',
        'total_duration_ms',
        'total_request_bytes',
        'total_response_bytes',
        'outbound_api_calls',
        'cache_hits',
        'cache_misses',
        'last_invoked_at',
    ];

    protected $casts = [
        'usage_date' => 'date',
        'invocation_count' => 'integer',
        'success_count' => 'integer',
        'error_count' => 'integer',
        'throttled_count' => 'integer',
        'total_duration_ms' => 'integer',
        'total_request_bytes' => 'integer',
        'total_response_bytes' => 'integer',
        'outbound_api_calls' => 'integer',
        'cache_hits' => 'integer',
        'cache_misses' => 'integer',
        'last_invoked_at' => 'datetime',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
