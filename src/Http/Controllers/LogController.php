<?php

namespace Iquesters\Notifications\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\System\Http\ApiResponse;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Notifications\Models\NotificationLog;
use Iquesters\Notifications\Support\NotificationAccess;
use Iquesters\Notifications\Support\NotificationTypes;
use Iquesters\Notifications\Support\Resender;

/** Sent messages (generic table notification-log-table): what went out, to whom, and what happened. */
class LogController extends Controller
{
    use Loggable;

    private const TONES = [
        NotificationLog::STATUS_SENT => 'success',
        NotificationLog::STATUS_QUEUED => 'info',
        NotificationLog::STATUS_FAILED => 'danger',
        NotificationLog::STATUS_SKIPPED => 'secondary',
    ];

    public function data(Request $request): JsonResponse
    {
        $query = $this->scoped($request);
        if (in_array($status = self::text($request, 'status'), array_keys(NotificationLog::LABELS), true)) {
            $query->where('status', $status);
        }
        if ($search = self::text($request, 'search')) {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(fn (Builder $q) => $q->where('recipient', 'like', $like)->orWhere('recipient_name', 'like', $like)->orWhere('subject', 'like', $like)->orWhere('type', 'like', $like));
        }
        $offset = max(0, (int) $request->query('offset', 0));
        $length = min(100, max(1, (int) $request->query('length', 25)));
        $total = (clone $query)->count();
        // The table's column → what it sorts by; ?sort=status_label,-when sorts by several (Shift-click).
        $sorts = [
            'name' => DB::raw("coalesce(nullif(recipient_name, ''), recipient)"),
            'recipient' => 'recipient',
            'message' => 'type',
            'channel' => 'channel',
            'subject' => 'subject',
            'status_label' => 'status',
            'error' => 'error',
            'when' => DB::raw('coalesce(sent_at, created_at)'),
        ];
        foreach (array_filter(explode(',', self::text($request, 'sort'))) as $sort) {
            if ($column = $sorts[ltrim($sort, '-')] ?? null) {
                $query->orderBy($column, str_starts_with($sort, '-') ? 'desc' : 'asc');
            }
        }
        // The switches are asked once for each kind of message, not for every row.
        $off = [];
        $rows = $query->latest('id')->skip($offset)->take($length)->get()->map(function (NotificationLog $log) use (&$off) {
            return $this->row($log, $off);
        })->all();

        return ApiResponse::success($rows, 'OK', 200, ['pagination' => ['total' => $total, 'offset' => $offset, 'length' => $length]]);
    }

    public function record(Request $request, string $uid): JsonResponse
    {
        return ApiResponse::success($this->row($this->scoped($request)->where('uid', $uid)->firstOrFail()));
    }

    /** What happened to this message (the record's Details section). */
    public function summary(Request $request, string $uid): View
    {
        $log = $this->scoped($request)->where('uid', $uid)->firstOrFail();

        return view('notifications::admin.log-summary', ['row' => $this->row($log)]);
    }

    /** Send a failed message again (one try, now). */
    public function resend(Request $request, string $uid): JsonResponse
    {
        $log = $this->scoped($request)->where('uid', $uid)->firstOrFail();
        if ($refusal = Resender::refusal($log)) {
            return response()->json(['success' => false, 'message' => $refusal], 422);
        }
        if (Resender::resend($log)) {
            ActivityLog::record('notifications.message_resent', $log, ['message' => $log->type, 'channel' => $log->channel]);
            static::logInfo('Message sent again', ['log' => $log->uid, 'message' => $log->type, 'channel' => $log->channel, 'by' => $request->user()->id]);

            return response()->json(['success' => true, 'message' => 'Sent to '.$log->recipient.'.', 'data' => $this->row($log->fresh())]);
        }

        return response()->json(['success' => false, 'message' => 'Still not sent: '.$log->fresh()->error], 422);
    }

    /** A value of the address; a list (?search[]=x) is not one. */
    private static function text(Request $request, string $key): string
    {
        return is_string($value = $request->query($key)) ? trim($value) : '';
    }

    /** The organisations managed (the one worked in, when chosen); super-admins also the platform's own messages. */
    private function scoped(Request $request): Builder
    {
        $user = $request->user();
        $working = NotificationAccess::workingOrganisationId($user);
        $ids = $working ? [$working] : NotificationAccess::organisationIds($user);

        return NotificationLog::query()->where(fn (Builder $q) => $q->whereIn('organisation_id', $ids)
            ->when(NotificationAccess::isPlatformAdmin($user) && ! $working, fn ($q) => $q->orWhereNull('organisation_id')));
    }

    /** @param array<string, string|null> $off see Resender::refusal() */
    private function row(NotificationLog $log, array &$off = []): array
    {
        $type = app(NotificationTypes::class)->get($log->type);
        $refusal = Resender::refusal($log, $off);

        return [
            'uid' => $log->uid,
            'name' => $log->recipient_name ?: $log->recipient,
            'recipient' => $log->recipient,
            'recipient_name' => $log->recipient_name,
            'message' => $type['label'] ?? $log->type,
            'channel' => ucfirst($log->channel),
            'subject' => $log->subject,
            'status' => $log->status,
            'status_label' => $log->statusLabel(),
            'status_tone' => self::TONES[$log->status] ?? 'secondary',
            'error' => $log->error,
            'attempts' => $log->attempts,
            'can_resend' => $refusal === null ? '1' : '0',
            // Shown instead of the button.
            'resend_note' => $log->status === NotificationLog::STATUS_FAILED ? $refusal : null,
            'when' => (\Iquesters\Foundation\Support\LocalTime::show($log->sent_at ?? $log->created_at, 'datetime') ?: null),
        ];
    }
}
