<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Model;

class InquiryNote extends Model
{
    use HasUuids;

    protected $keyType = 'string';
    public $incrementing = false;
    protected $fillable = ['inquiry_id', 'user_id', 'body'];

    public function inquiry(): BelongsTo { return $this->belongsTo(Inquiry::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
}
