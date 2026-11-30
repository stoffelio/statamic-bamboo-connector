<?php

namespace Stoffelio\BambooConnector\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Stoffelio\BambooConnector\Crm;

/**
 * The page a patient is sent to for the details a booking needs.
 *
 * The CRM composes what to ask and this renders it, so a question added there needs no
 * deploy here. Everything the page knows arrives through the one request it makes, and the
 * bearer token stays on the server: the link in the URL authorises the patient, the token
 * authorises the site.
 *
 * It is deliberately bare of context. The link is the only thing standing between this and
 * the internet, so the page never names a treatment, a package or a hospital — somebody
 * forwarding the email must not be handing over a medical history.
 */
class FollowUpController extends Controller
{
    public function __construct(private readonly Crm $crm) {}

    public function show(string $dataRequest, string $token): Response
    {
        $answer = $this->crm->call('get', "data-requests/{$dataRequest}/{$token}", context: 'data request '.$dataRequest);

        if ($answer === null) {
            return $this->render('unavailable', ['title' => 'No longer available', 'state' => 'unknown'], 404);
        }

        $state = $answer['state'] ?? 'unknown';

        return $state === 'open'
            ? $this->render('form', [
                'title' => 'A few more details',
                'request' => $answer,
                'path' => $this->path($dataRequest, $token),
                'errors' => session('bamboo_follow_up_error') ? ['We could not send that just now. Please try again in a moment.'] : [],
                'error_code' => session('bamboo_follow_up_error') ? 'unreachable' : null,
            ])
            : $this->render('unavailable', [
                'title' => $state === 'submitted' ? 'Already sent' : 'No longer available',
                'state' => $state,
            ], 410);
    }

    public function submit(Request $request, string $dataRequest, string $token): Response|RedirectResponse
    {
        $payload = ['answers' => $request->input('answers', [])];

        $files = collect($request->allFiles()['files'] ?? [])
            ->flatMap(fn ($files, string $key) => collect(is_array($files) ? $files : [$files])
                ->map(fn ($file) => ['key' => $key, 'file' => $file]));

        $answer = $this->crm->call('post', "data-requests/{$dataRequest}/{$token}", $payload, $files->all(), 'data request '.$dataRequest);

        if ($answer === null) {
            return back()->withInput()->with('bamboo_follow_up_error', true);
        }

        return $this->render('done', ['title' => 'Thank you', 'state' => $answer['state'] ?? 'submitted']);
    }

    /**
     * A person is looking at the page, as opposed to the mail client that checked the link
     * was safe. Only the browser can say so, which is why it is a request of its own.
     */
    public function rendered(string $dataRequest, string $token): Response
    {
        $this->crm->call('post', "data-requests/{$dataRequest}/{$token}/rendered", context: 'data request '.$dataRequest);

        return response()->noContent();
    }

    private function path(string $dataRequest, string $token): string
    {
        return trim(config('bamboo.follow_up_path', 'follow-up'), '/')."/{$dataRequest}/{$token}";
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function render(string $view, array $data, int $status = 200): Response
    {
        return $this->page(
            config('bamboo.follow_up_views', 'bamboo-connector::follow-up').'.'.$view,
            config('bamboo.follow_up_layout', 'layout'),
            $data,
            $status,
        );
    }
}
