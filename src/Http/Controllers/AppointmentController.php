<?php

namespace Stoffelio\BambooConnector\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Stoffelio\BambooConnector\Crm;

/**
 * One page per appointment, for whoever holds the link.
 *
 * The CRM mints two tokens for every appointment — one for the patient, one for the
 * hospital — and the page never asks who is reading: whichever token opened it is the
 * answer, and the CRM says so in its reply. That is also why nothing here takes a party
 * from the request.
 *
 * The link is durable. It works from the moment the appointment is booked until it has
 * happened, it survives being rescheduled, and after the day itself it still shows what
 * was agreed rather than turning into a dead end. What it stops doing is taking answers:
 * the CRM closes those 24 hours out, because a change later than that has to be a
 * conversation with a person.
 */
class AppointmentController extends Controller
{
    public function __construct(private readonly Crm $crm) {}

    public function show(string $appointment, string $token): Response
    {
        $answer = $this->crm->call('get', "appointments/{$appointment}/{$token}", context: 'appointment '.$appointment);

        if ($answer === null || ($answer['state'] ?? 'unknown') === 'unknown') {
            return $this->render('unavailable', ['title' => 'Appointment not found'], 404);
        }

        return $this->render('page', $this->present($answer, $appointment, $token));
    }

    /**
     * An answer, passed on to the CRM and checked there.
     *
     * What is checked here is only what makes the page usable: a cancellation needs a
     * reason, and the person typing one should be told so before the round trip rather
     * than after it. The CRM checks the same thing again, because a page is not a control.
     */
    public function respond(Request $request, string $appointment, string $token): Response
    {
        $action = (string) $request->input('action');
        $note = trim((string) $request->input('note', ''));

        if (! in_array($action, ['confirm', 'move', 'cancel'], true)) {
            return $this->show($appointment, $token);
        }

        if ($action === 'cancel' && $note === '') {
            return $this->reload($appointment, $token, [
                'error' => 'Please tell us why you are cancelling, so we can help with what comes next.',
                'error_code' => 'no_reason',
                'open_form' => 'cancel',
            ]);
        }

        $answer = $this->crm->call('post', "appointments/{$appointment}/{$token}", array_filter([
            'action' => $action,
            'note' => $note ?: null,
            'preferred_date' => $request->input('preferred_date') ?: null,
            'preferred_time' => $request->input('preferred_time') ?: null,
        ]), context: 'appointment '.$appointment);

        if ($answer === null) {
            return $this->reload($appointment, $token, [
                'error' => 'We could not send that just now. Please try again in a moment.',
                'error_code' => 'unreachable',
                'open_form' => $action,
            ]);
        }

        // The CRM refused it: the window closed while the page was open, or what was typed
        // did not pass. Either way the page it hands back is the current truth.
        if (isset($answer['errors']) || ($answer['state'] ?? null) === 'closed') {
            // What the CRM says about its own refusal is its to word; the code is only set
            // where the message below is ours, so a site can say it differently.
            $refusal = $this->firstError($answer);

            return $this->reload($appointment, $token, [
                'error' => $refusal ?? 'This appointment is too close now to change here. Please reply to our email and we will sort it out.',
                'error_code' => $refusal === null ? 'too_late' : null,
                'open_form' => $action,
            ]);
        }

        return $this->render('page', $this->present($answer, $appointment, $token, [
            'confirmation' => match ($action) {
                'confirm' => 'Thank you — that is confirmed.',
                'move' => 'Thank you — we have your preferred date and will be in touch.',
                default => 'Thank you — we have cancelled this and will be in touch.',
            },
        ]));
    }

    /**
     * Ask the CRM again rather than reuse what was posted, so a page that reports a
     * problem still shows the appointment as it stands right now.
     *
     * @param  array<string, mixed>  $extra
     */
    private function reload(string $appointment, string $token, array $extra): Response
    {
        $answer = $this->crm->call('get', "appointments/{$appointment}/{$token}", context: 'appointment '.$appointment);

        if ($answer === null || ($answer['state'] ?? 'unknown') === 'unknown') {
            return $this->render('unavailable', ['title' => 'Appointment not found'], 404);
        }

        return $this->render('page', $this->present($answer, $appointment, $token, $extra), 422);
    }

    /**
     * Everything the template needs, worked out here rather than in Antlers.
     *
     * Dates especially: they are formatted in the appointment's own timezone, which the
     * CRM names in its answer. A Bangkok appointment shown in a European browser's idea of
     * the time would be wrong by seven hours on the one page where that matters most.
     *
     * @param  array<string, mixed>  $answer
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function present(array $answer, string $appointment, string $token, array $extra = []): array
    {
        $timezone = $answer['timezone'] ?? config('app.timezone');
        $when = $this->moment($answer['scheduled_at'] ?? null, $timezone);
        $closes = $this->moment($answer['responses_close_at'] ?? null, $timezone);

        $party = $answer['party'] ?? 'patient';
        $status = $answer['status'][$party === 'provider' ? 'hospital' : 'patient'] ?? 'pending';
        $open = ($answer['state'] ?? null) === 'open';

        return array_merge([
            'title' => trim(($answer['service'] ?? 'Your appointment').' — appointment'),
            'path' => $this->path($appointment, $token),
            'appointment' => $answer,
            'for_hospital' => $party === 'provider',
            'patient_name' => $answer['patient_name'] ?? null,
            'service' => $answer['service'] ?? null,
            'provider' => $answer['provider'] ?? null,
            // The hospital line names the branch when there is one. The CRM composes it,
            // so the page and the emails it arrived in say the place the same way.
            'place' => $answer['place'] ?? $answer['provider'] ?? null,
            'location' => $answer['location'] ?? null,
            'ticket_id' => $answer['ticket_id'] ?? null,
            'team_email' => $answer['team_email'] ?? null,
            'email_subject' => $this->emailSubject($answer),
            'date_long' => $when?->translatedFormat('l, j F Y'),
            'time' => $when?->format('H:i'),
            'timezone_label' => $this->timezoneLabel($timezone),
            'deadline_long' => $closes?->translatedFormat('l, j F Y'),
            'deadline_time' => $closes?->format('H:i'),
            'has_happened' => $when !== null && $when->isPast(),
            'can_respond' => $open,
            'status' => $status,
            'status_label' => $this->statusLabel($status, $party === 'provider'),
            'is_cancelled' => $status === 'declined',
            'your_note' => $answer['your_note'] ?? null,
            'error' => null,
            'error_code' => null,
            'confirmation' => null,
            'open_form' => null,
        ], $extra);
    }

    /**
     * The subject a question about this appointment has to carry.
     *
     * The CRM files an incoming email against a ticket by the [T#id] tag in its subject, so
     * a mail written from this page without one arrives as a new conversation with no
     * history behind it. Without a ticket id there is nothing to tag it with and the
     * subject is left plain.
     *
     * @param  array<string, mixed>  $answer
     */
    private function emailSubject(array $answer): string
    {
        $subject = 'Question about my appointment';

        return isset($answer['ticket_id']) ? $subject.' [T#'.$answer['ticket_id'].']' : $subject;
    }

    private function moment(?string $value, string $timezone): ?Carbon
    {
        return $value === null ? null : Carbon::parse($value)->setTimezone($timezone);
    }

    /** "Asia/Bangkok" is not what anyone calls it; "Bangkok time" is. */
    private function timezoneLabel(string $timezone): string
    {
        return str_replace('_', ' ', Str::afterLast($timezone, '/')).' time';
    }

    private function statusLabel(string $status, bool $forHospital): string
    {
        return match ($status) {
            'accepted' => $forHospital ? 'Confirmed by the hospital' : 'Confirmed by you',
            'move_requested' => 'A new date was asked for',
            'declined' => 'Cancelled',
            default => $forHospital ? "Waiting for the hospital's confirmation" : 'Waiting for your confirmation',
        };
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    private function firstError(array $answer): ?string
    {
        $errors = collect($answer['errors'] ?? [])->flatten();

        return $errors->isEmpty() ? null : (string) $errors->first();
    }

    private function path(string $appointment, string $token): string
    {
        return trim(config('bamboo.appointment_path', 'appointment'), '/')."/{$appointment}/{$token}";
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function render(string $view, array $data, int $status = 200): Response
    {
        return $this->page(
            config('bamboo.appointment_views', 'bamboo-connector::appointment').'.'.$view,
            config('bamboo.appointment_layout', 'layout'),
            $data,
            $status,
        );
    }
}
