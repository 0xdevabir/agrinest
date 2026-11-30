<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One outgoing SMS. Only a masked number is stored; the job reads the live number at send time. */
class SmsLog extends Model
{
    protected $table = 'sms_log';

    protected $fillable = ['user_id', 'phone_masked', 'template', 'body', 'status', 'driver', 'segments', 'unicode', 'provider_response', 'provider_message_id', 'attempts', 'sent_at'];

    protected function casts(): array
    {
        return ['unicode' => 'boolean', 'segments' => 'integer', 'attempts' => 'integer', 'sent_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
