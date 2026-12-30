<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerAttentionItem extends Model
{
    use HasFactory;

    public const QUARANTINED_MEETING_CATEGORY = 'quarantined_meeting_action_item';

    protected $fillable = [
        'client_id',
        'category',
        'title',
        'description',
        'action_url',
        'severity',
        'source_type',
        'source_id',
        'is_resolved',
        'resolved_at',
    ];

    protected $casts = [
        'is_resolved' => 'boolean',
        'resolved_at' => 'datetime',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function workItem(): BelongsTo
    {
        return $this->belongsTo(PmWorkItem::class, 'source_id');
    }

    public function scopeUnresolved($query)
    {
        $driver = $query->getConnection()->getDriverName();
        $castType = $driver === 'sqlite' ? 'TEXT' : 'CHAR';

        return $query->where('is_resolved', false)
            ->where('category', '!=', self::QUARANTINED_MEETING_CATEGORY)
            ->where(function ($q) {
                $q->where('source_type', '!=', 'pm_work_item')
                  ->orWhereDoesntHave('workItem', function ($wq) {
                      $wq->whereIn('normalized_delivery_status', ['completed', 'cancelled', 'canceled'])
                         ->orWhere(function ($statClause) {
                             $statClause->whereRaw('LOWER(external_status) LIKE ?', ['%resolve%'])
                                 ->orWhereRaw('LOWER(external_status) LIKE ?', ['%closed%'])
                                 ->orWhereRaw('LOWER(external_status) LIKE ?', ['%cancel%']);
                         });
                  });
            })
            ->where(function ($q) use ($castType) {
                $q->where('source_type', '!=', 'meeting_action_item')
                  ->orWhereExists(function ($sub) use ($castType) {
                      $sub->selectRaw('1')
                          ->from('meeting_action_items')
                          ->join('client_meetings', 'client_meetings.id', '=', 'meeting_action_items.client_meeting_id')
                          ->whereRaw("CAST(meeting_action_items.id AS {$castType}) = customer_attention_items.source_id")
                          ->whereColumn('client_meetings.client_id', 'customer_attention_items.client_id')
                          ->where('meeting_action_items.is_customer_facing', true)
                          ->whereNotIn('meeting_action_items.status', ['completed', 'cancelled', 'resolved'])
                          ->where('client_meetings.is_customer_visible', true)
                          ->whereRaw("LOWER(TRIM(COALESCE(client_meetings.visibility_classification, ''))) = ?", [
                              \App\Services\VisibilityService::CLASSIFICATION_CUSTOMER_VISIBLE,
                          ]);
                  });
            });
    }
}
