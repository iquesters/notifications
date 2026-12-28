<?php

namespace Iquesters\Notifications\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\System\Http\ApiResponse;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\Notifications\Jobs\SendNotification;
use Iquesters\Notifications\Models\NotificationTemplate;
use Iquesters\Notifications\Support\Channels;
use Iquesters\Notifications\Support\NotificationAccess;
use Iquesters\Notifications\Support\NotificationTypes;
use Iquesters\Notifications\Support\OrganisationMailer;
use Iquesters\Notifications\Support\Renderer;
use Iquesters\Notifications\Support\SendingRules;
use Iquesters\Notifications\Support\Templates;
use Iquesters\Organisation\Models\Organisation;

/**
 * Templates (generic table notification-template-table): the messages of the
 * installed modules for the organisation chosen in the header (none chosen: every one
 * managed; a super-admin: the platform's defaults). Edit the wording, preview it, send a test, reset.
 */
class TemplateController extends Controller
{
    use Loggable;

    public function data(Request $request): JsonResponse
    {
        // null: the platform's own wording.
        $organisationIds = NotificationAccess::onPlatform($request->user()) ? [null] : NotificationAccess::shownOrganisationIds($request->user());
        foreach ($organisationIds as $organisationId) {
            Templates::ensureFor($organisationId);
        }
        $platform = $organisationIds === [null];
        // More than one organisation: each line says whose it is.
        $names = count($organisationIds) > 1 ? Organisation::query()->whereIn('id', $organisationIds)->pluck('name', 'id')->all() : [];
        $types = app(NotificationTypes::class);
        $rows = NotificationTemplate::query()
            ->when($platform, fn ($q) => $q->whereNull('organisation_id'), fn ($q) => $q->whereIn('organisation_id', $organisationIds))
            // The others' rows are only switches (Notification settings).
            ->whereIn('channel', Channels::withTemplates())
            ->orderBy('type')->orderBy('channel')
            ->get()
            // An organisation's list: its own messages; the platform's (super-admins): all, app messages too.
            ->filter(fn (NotificationTemplate $t) => $types->has($t->type) && ($platform || ! $types->get($t->type)['platform']))
            ->when(self::text($request, 'search') !== '', function ($rows) use ($request, $types) {
                $q = mb_strtolower(self::text($request, 'search'));

                return $rows->filter(fn ($t) => str_contains(mb_strtolower($types->get($t->type)['label'].' '.$t->type.' '.$t->subject), $q));
            })
            ->map(function (NotificationTemplate $t) use ($names) {
                $row = $this->row($t);
                if (isset($names[$t->organisation_id])) {
                    $row['label'] .= ' ('.$names[$t->organisation_id].')';
                }

                return $row;
            })
            ->values();
        // A column header sorts by what the column shows; ?sort=module,-label sorts by several (Shift-click).
        $sorts = [];
        foreach (array_filter(explode(',', self::text($request, 'sort'))) as $sort) {
            $key = ltrim($sort, '-');
            if (in_array($key, ['label', 'module', 'channel', 'subject', 'wording', 'status_label'], true)) {
                $sorts[] = [fn (array $row) => mb_strtolower((string) ($row[$key] ?? '')), str_starts_with($sort, '-') ? 'desc' : 'asc'];
            }
        }
        if ($sorts) {
            $rows = $rows->sortBy($sorts)->values();
        }
        $offset = max(0, (int) $request->query('offset', 0));
        $length = min(100, max(1, (int) $request->query('length', 25)));

        return ApiResponse::success($rows->slice($offset, $length)->values()->all(), 'OK', 200, ['pagination' => ['total' => $rows->count(), 'offset' => $offset, 'length' => $length]]);
    }

    public function record(Request $request, string $uid): JsonResponse
    {
        return ApiResponse::success($this->row($this->find($request, $uid)));
    }

    public function update(Request $request, string $uid): JsonResponse
    {
        $template = $this->find($request, $uid);
        $data = $request->validate([
            'active' => ['nullable', 'boolean'],
            'subject' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:20000'],
        ]);
        $type = app(NotificationTypes::class)->get($template->type);
        $template->update([
            // A required message (e.g. the sign-in code) stays on; one that waits for the queue as it is.
            'active' => SendingRules::waitsForQueue($type) ? $template->active : $request->boolean('active') || ($type['required'] ?? false),
            'subject' => trim($data['subject']),
            'body' => trim($data['body']),
            // Their own wording from now on (the default no longer replaces it).
            'customised' => true,
            'updated_by' => $request->user()->id,
        ]);
        $wording = array_values(array_filter(['subject', 'body'], fn (string $field) => $template->wasChanged($field)));
        $switched = $template->wasChanged('active') ? ['old.active' => ! $template->active, 'new.active' => $template->active] : [];
        if ($wording || $switched) {
            $this->changed($wording ? 'template_changed' : 'template_switched', $template, ($wording ? ['changed' => $wording] : []) + $switched);
        }

        return response()->json(['success' => true, 'message' => 'Wording saved.', 'data' => $this->row($template->fresh())]);
    }

    /** Record section: the placeholders this message has, and the email filled with sample values. */
    public function preview(Request $request, string $uid): View
    {
        $template = $this->find($request, $uid);
        $type = app(NotificationTypes::class)->get($template->type);
        $values = (array) ($type['sample'] ?? []);

        return view('notifications::admin.preview', [
            'template' => $template,
            'type' => $type,
            'subject' => Renderer::text($template->subject, $values),
            'html' => SendNotification::html($template->organisation_id, ['subject' => $template->subject, 'body' => $template->body], $values),
        ]);
    }

    /** Send the message, filled with the sample values, to the admin's own address. */
    public function test(Request $request, string $uid): JsonResponse
    {
        $template = $this->find($request, $uid);
        $type = app(NotificationTypes::class)->get($template->type);
        $values = (array) ($type['sample'] ?? []);
        $content = ['subject' => $template->subject, 'body' => $template->body];
        $subject = '[Test] '.SendNotification::subject($content, $values);
        [, $fromName, $replyTo] = SendNotification::sender($template->organisation_id);
        $to = (string) $request->user()->email;

        try {
            // Through the account the real emails use (the organisation's own, or the app's).
            [$mailer, $fromAddress] = OrganisationMailer::for($template->organisation_id);
            $mailer->html(SendNotification::html($template->organisation_id, $content, $values), function ($message) use ($to, $subject, $fromName, $replyTo, $fromAddress) {
                $message->to($to)->subject($subject)->from($fromAddress, $fromName);
                if ($replyTo) {
                    $message->replyTo($replyTo, $fromName);
                }
            });
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Could not send: '.$e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'message' => "Test sent to {$to}."]);
    }

    /** Use the default wording again (an organisation: the platform's; the platform: the module's). */
    public function reset(Request $request, string $uid): JsonResponse
    {
        $template = $this->find($request, $uid);
        if ($template->organisation_id) {
            $default = NotificationTemplate::query()->whereNull('organisation_id')->where('type', $template->type)->where('channel', $template->channel)->first();
            $values = ['subject' => $default?->subject, 'body' => (string) $default?->body];
        } else {
            $values = app(NotificationTypes::class)->get($template->type)['defaults'][$template->channel] ?? [];
            $values = ['subject' => $values['subject'] ?? null, 'body' => (string) ($values['body'] ?? '')];
        }
        $template->update($values + ['customised' => false, 'updated_by' => $request->user()->id]);
        if ($template->wasChanged(['subject', 'body', 'customised'])) {
            $this->changed('template_reset', $template);
        }

        return response()->json(['success' => true, 'message' => 'The default wording is used again.', 'data' => $this->row($template->fresh())]);
    }

    /** In the activity log and the log: which message, and what of it. Never its text. */
    private function changed(string $action, NotificationTemplate $template, array $details = []): void
    {
        $details = ['message' => $template->type, 'channel' => $template->channel] + $details;
        ActivityLog::record("notifications.{$action}", $template, $details);
        static::logInfo(ActivityLog::text("notifications.{$action}"), ['template' => $template->uid, 'organisation_id' => $template->organisation_id, 'by' => auth()->id()] + $details);
    }

    /** A value of the address; a list (?search[]=x) is not one. */
    private static function text(Request $request, string $key): string
    {
        return is_string($value = $request->query($key)) ? trim($value) : '';
    }

    private function find(Request $request, string $uid): NotificationTemplate
    {
        $template = NotificationTemplate::query()->where('uid', $uid)->whereIn('channel', Channels::withTemplates())->firstOrFail();
        abort_unless(NotificationAccess::canManage($request->user(), $template->organisation_id ? (int) $template->organisation_id : null), 404);

        return $template;
    }

    private function row(NotificationTemplate $template): array
    {
        $type = app(NotificationTypes::class)->get($template->type) ?? ['label' => $template->type, 'description' => '', 'module' => ''];
        $soon = SendingRules::waitsForQueue($type);

        return [
            'uid' => $template->uid,
            'name' => $type['label'],
            'label' => $type['label'],
            'description' => $type['description'],
            'module' => ucfirst((string) $type['module']),
            'type' => $template->type,
            'channel' => Channels::label($template->channel),
            'subject' => $template->subject,
            'body' => $template->body,
            'active' => $template->active,
            'status_label' => $soon ? 'Coming soon' : ($template->active ? 'On' : 'Off'),
            // "Send this message": a tick, or greyed out ("waits") for one that can't be switched yet.
            'switchable' => $soon ? '0' : '1',
            'waits' => $soon ? 'soon' : null,
            'wording' => $template->customised ? ($template->organisation_id ? 'Your own wording' : 'Changed default') : 'Default wording',
            'customised' => $template->customised ? '1' : '0',
        ];
    }
}
