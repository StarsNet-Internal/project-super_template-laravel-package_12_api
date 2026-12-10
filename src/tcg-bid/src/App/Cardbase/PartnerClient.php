<?php

namespace StarsNet\Project\TcgBid\App\Cardbase;

use Illuminate\Support\Facades\Http;

class PartnerException extends \RuntimeException
{
}

/** Server-side Cardbase Paraqon client. The API key never leaves this process. */
class PartnerClient
{
    public function configured(): bool
    {
        return is_string(config('cardbase.api_key')) && config('cardbase.api_key') !== '';
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function get(string $path, array $query = []): array
    {
        return $this->send('GET', $path, $query, null);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function put(string $path, array $body): array
    {
        return $this->send('PUT', $path, [], $body);
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $body
     * @return array<string, mixed>
     */
    private function send(string $method, string $path, array $query, ?array $body): array
    {
        if (!$this->configured()) {
            throw new PartnerException('Cardbase API key is not configured');
        }

        $base = (string) config('cardbase.paraqon_url');
        $request = Http::withHeaders([
            'X-Cardbase-Api-Key' => (string) config('cardbase.api_key'),
            'Accept' => 'application/json',
        ])->timeout(20);

        $url = $base . '/' . ltrim($path, '/');
        $response = $method === 'GET'
            ? $request->get($url, $query)
            : $request->withBody(json_encode($body, JSON_THROW_ON_ERROR), 'application/json')->put($url);

        if (!$response->successful()) {
            throw new PartnerException('Cardbase responded ' . $response->status());
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }
}
