<?php

namespace Stoffelio\BambooConnector;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The one way this site talks to the CRM.
 *
 * Every patient-facing page here is a thin renderer of something the CRM owns, so they all
 * make the same shape of call: a bearer token that stays on the server, a short budget
 * before giving up, and a null when there was no answer at all.
 *
 * A refusal is not a null. The CRM says which kind of dead link it is looking at — expired,
 * submitted, unknown, closed — and a page that is handed that can say something true.
 * Null is reserved for the case where nobody answered, which is the only one the visitor
 * cannot be told anything useful about.
 */
class Crm
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  array<int, array{key: string, file: mixed}>  $files
     * @return array<string, mixed>|null
     */
    public function call(string $method, string $path, array $payload = [], array $files = [], string $context = ''): ?array
    {
        $url = rtrim((string) config('bamboo.url'), '/').'/api/'.ltrim($path, '/');

        try {
            $request = Http::acceptJson()
                ->withToken(config('bamboo.token'))
                ->connectTimeout(5)
                ->timeout((int) config('bamboo.timeout', 20));

            foreach ($files as $file) {
                $request = $request->attach(
                    "files[{$file['key']}][]",
                    fopen($file['file']->getRealPath(), 'r'),
                    $file['file']->getClientOriginalName(),
                    ['Content-Type' => $file['file']->getMimeType()],
                );
            }

            $response = $files
                ? $request->$method($url, $this->multipart($payload))
                : $request->asJson()->$method($url, $payload);
        } catch (Throwable $exception) {
            Log::error('Bamboo: the CRM could not be reached'.($context ? ' for '.$context : '').'.', [
                'exception' => $exception->getMessage(),
            ]);

            return null;
        }

        if ($response->serverError()) {
            Log::error('Bamboo: the CRM answered '.$response->status().($context ? ' for '.$context : '').'.');

            return null;
        }

        return is_array($body = $response->json()) ? $body : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, string>
     */
    private function multipart(array $payload): array
    {
        $flat = [];

        $walk = function (mixed $value, string $key) use (&$walk, &$flat): void {
            if (is_array($value)) {
                foreach ($value as $childKey => $childValue) {
                    $walk($childValue, "{$key}[{$childKey}]");
                }

                return;
            }

            if ($value !== null) {
                $flat[$key] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
            }
        };

        foreach ($payload as $key => $value) {
            $walk($value, $key);
        }

        return $flat;
    }
}
