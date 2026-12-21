<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class McpAuditLog extends Model
{
    protected $fillable = [
        'correlation_id',
        'client_id',
        'user_id',
        'oauth_client_id',
        'token_id',
        'event_type',
        'traffic_category',
        'jsonrpc_method',
        'tool_name',
        'status',
        'http_status',
        'duration_ms',
        'request_bytes',
        'response_bytes',
        'outbound_api_calls',
        'cache_hits',
        'cache_misses',
        'redacted_params_json',
        'error_code',
        'ip_address',
    ];

    protected $casts = [
        'redacted_params_json' => 'array',
        'http_status' => 'integer',
        'duration_ms' => 'integer',
        'request_bytes' => 'integer',
        'response_bytes' => 'integer',
        'outbound_api_calls' => 'integer',
        'cache_hits' => 'integer',
        'cache_misses' => 'integer',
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
