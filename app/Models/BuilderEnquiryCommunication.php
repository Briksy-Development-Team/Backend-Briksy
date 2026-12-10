<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BuilderEnquiryCommunication extends Model
{
    use HasUuids;

    protected $keyType = 'string';
    public $incrementing = false;
    protected $fillable = ['builder_enquiry_id', 'user_id', 'channel', 'direction', 'subject', 'body', 'occurred_at', 'metadata'];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'metadata' => 'array'];
    }

    public function enquiry(): BelongsTo { return $this->belongsTo(BuilderEnquiry::class, 'builder_enquiry_id'); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
}
