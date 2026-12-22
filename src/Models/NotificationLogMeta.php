<?php

namespace Iquesters\Notifications\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One variable of a message, as its template filled it in (secrets hidden). */
class NotificationLogMeta extends Model
{
    protected $table = 'notification_log_metas';

    protected $fillable = ['ref_parent', 'meta_key', 'meta_value', 'status', 'created_by', 'updated_by'];

    public function log(): BelongsTo
    {
        return $this->belongsTo(NotificationLog::class, 'ref_parent');
    }
}
