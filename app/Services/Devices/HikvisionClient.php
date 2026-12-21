<?php

namespace App\Services\Devices;

use App\Models\CompanySetting;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class HikvisionClient
{
    public function __construct(private mixed $request = null) {}

    /**
     * @param  array<string, mixed>|string|null  $body
     * @return array{status: int, body: string}
     */
    public function call(string $method, string $url, string $username, string $password, array|string|null $body = null, int $timeout = 12, ?string $contentType = null): array
    {
        $candidates = $this->candidateUrls($url);
        $connectTimeout = count($candidates) > 1 ? min(5, max(3, $timeout)) : 10;
        $last = null;

        foreach ($candidates as $candidate) {
            try {
                $response = $this->send($method, $candidate['url'], $username, $password, $body, $timeout, $contentType, $connectTimeout);
                if (count($candidates) > 1 && $candidate['host'] !== '') {
                    Cache::put('hikvision.active_public_ip', $candidate['host'], now()->addMinutes(15));
                }

                return $response;
            } catch (RuntimeException $exception) {
                $last = $exception;
            }
        }

        throw $last ?? new RuntimeException('Hikvision connection failed.');
    }

    /**
     * @param  array<string, mixed>|string|null  $body
     * @return array{status: int, body: string}
     */
    private function send(string $method, string $url, string $username, string $password, array|string|null $body, int $timeout, ?string $contentType, int $connectTimeout): array
    {
        if (is_callable($this->request)) {
            $response = ($this->request)($method, $url, $body);

            return [
                'status' => (int) ($response['status'] ?? 0),
                'body' => (string) ($response['body'] ?? ''),
            ];
        }

        if (! function_exists('curl_init')) {
            throw new RuntimeException('PHP curl is required to reach the Hikvision device.');
        }

        $headers = [is_string($body) ? 'Accept: */*' : 'Accept: application/json'];
        $ch = curl_init($url);
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPAUTH => CURLAUTH_DIGEST,
            CURLOPT_USERPWD => $username.':'.$password,
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
            CURLOPT_TIMEOUT => max(3, $timeout),
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
        ];
        if (is_string($body)) {
            $headers[] = 'Content-Type: '.($contentType ?: 'application/xml');
            $options[CURLOPT_POSTFIELDS] = $body;
        } elseif ($body !== null) {
            $json = json_encode($body, JSON_UNESCAPED_UNICODE);
            if ($json === false) {
                throw new RuntimeException('Could not encode the Hikvision request.');
            }
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_POSTFIELDS] = $json;
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $options);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new RuntimeException('Hikvision connection failed: '.$error);
        }

        return ['status' => $status, 'body' => (string) $raw];
    }

    /**
     * When the URL targets a configured public WAN IP and more public IPs are saved in Settings,
     * expand into an ordered list of candidate URLs so dead/switched ISPs fail over cleanly.
     *
     * @return list<array{host: string, url: string}>
     */
    private function candidateUrls(string $url): array
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $publicIps = CompanySetting::configuredPublicIps();
        if ($host === '' || count($publicIps) <= 1 || ! in_array($host, $publicIps, true)) {
            return [['host' => $host, 'url' => $url]];
        }

        $active = (string) Cache::get('hikvision.active_public_ip', '');
        $ordered = [];
        if ($active !== '' && in_array($active, $publicIps, true)) {
            $ordered[] = $active;
        }
        if (! in_array($host, $ordered, true)) {
            $ordered[] = $host;
        }
        foreach ($publicIps as $ip) {
            if (! in_array($ip, $ordered, true)) {
                $ordered[] = $ip;
            }
        }

        return array_map(function (string $candidateHost) use ($url, $host): array {
            $replaced = $candidateHost === $host
                ? $url
                : (string) preg_replace_callback(
                    '#^(https?://)'.preg_quote($host, '#').'(:|/|$)#i',
                    fn (array $match): string => $match[1].$candidateHost.$match[2],
                    $url,
                    1
                );

            return ['host' => $candidateHost, 'url' => $replaced];
        }, $ordered);
    }
}
