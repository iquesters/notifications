<?php

namespace Iquesters\Notifications\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Iquesters\Foundation\Support\Author;
use Iquesters\Foundation\Support\Uid;

/** One message to one person on one channel: queued, then sent, failed or skipped. */
class NotificationLog extends Model
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SKIPPED = 'skipped';

    /** In place of the address: there was none, or its account was deleted. */
    public const NO_ADDRESS = '—';

    public const LABELS = [
        self::STATUS_QUEUED => 'Sending',
        self::STATUS_SENT => 'Sent',
        self::STATUS_FAILED => 'Failed',
        self::STATUS_SKIPPED => 'Skipped',
    ];

    protected $table = 'notification_logs';

    protected $fillable = ['uid', 'organisation_id', 'type', 'channel', 'recipient', 'recipient_name', 'user_id', 'ref_type', 'ref_id', 'variables', 'subject', 'status', 'error', 'attempts', 'sent_at', 'once_key'];

    protected $casts = ['sent_at' => 'datetime', 'attempts' => 'integer'];

    /** @var array<string, string>|null set with variables, saved with the message */
    private ?array $pendingVariables = null;

    protected static function booted(): void
    {
        static::creating(fn (self $log) => $log->uid ??= Uid::make());
        static::saved(fn (self $log) => $log->saveVariables());
    }

    /** Its variables, one row each (notification_log_metas; no JSON column). */
    public function metas(): HasMany
    {
        return $this->hasMany(NotificationLogMeta::class, 'ref_parent');
    }

    /** name => value as the template filled them in; null without any. */
    public function getVariablesAttribute(): ?array
    {
        if ($this->pendingVariables !== null) {
            return $this->pendingVariables ? Arr::undot($this->pendingVariables) : null;
        }
        $variables = $this->exists ? $this->metas->where('status', 'active')->pluck('meta_value', 'meta_key')->all() : [];

        return $variables ? Arr::undot($variables) : null;
    }

    /** Replaces its variables (null: none, e.g. a deleted account's). */
    public function setVariablesAttribute(?array $variables): void
    {
        $rows = [];
        foreach (Arr::dot($variables ?? []) as $key => $value) {
            if ($value !== null && $value !== [] && ! is_object($value)) {
                $rows[(string) $key] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
            }
        }
        $this->pendingVariables = $rows;
    }

    private function saveVariables(): void
    {
        if ($this->pendingVariables === null) {
            return;
        }
        $rows = $this->pendingVariables;
        $this->pendingVariables = null;
        $this->metas()->delete();
        $now = now();
        if ($rows) {
            NotificationLogMeta::query()->insert(array_map(fn ($key, $value) => [
                'ref_parent' => $this->id, 'meta_key' => $key, 'meta_value' => $value, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now, 'created_by' => Author::current(), 'updated_by' => Author::current(),
            ], array_keys($rows), $rows));
        }
        $this->unsetRelation('metas');
    }

    public function statusLabel(): string
    {
        return self::LABELS[$this->status] ?? $this->status;
    }
}
