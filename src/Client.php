<?php
declare(strict_types=1);

namespace vielhuber\linkedinmcp;

final class Client
{
    /**
     * Bind one application token to its API version without mixing member identities.
     */
    public function __construct(
        #[\SensitiveParameter] private readonly string $accessToken,
        private readonly string $version
    ) {
        if (preg_match('/^20[0-9]{2}(0[1-9]|1[0-2])$/D', $version) !== 1) {
            throw LinkedInException::failed('Use a LinkedIn API version in YYYYMM format.');
        }
    }

    /**
     * Preserve API envelopes and keep requests on the fixed LinkedIn API origin.
     *
     * @param array<string, mixed> $parameters
     * @param array<string, mixed>|null $body
     * @param list<string> $headers
     * @return array<mixed>
     */
    public function request(
        string $method,
        string $path,
        array $parameters = [],
        ?array $body = null,
        array $headers = []
    ): array {
        $query = http_build_query(
            array_filter($parameters, static fn($value) => $value !== null),
            encoding_type: PHP_QUERY_RFC3986
        );
        $headers = array_merge([$this->authorization(), 'Content-Type: application/json'], $headers);
        if (str_starts_with($path, '/rest/')) {
            $headers[] = 'Linkedin-Version: ' . $this->version;
            $headers[] = 'X-Restli-Protocol-Version: 2.0.0';
        }
        $handle = $this->connect('https://api.linkedin.com' . $path . ($query === '' ? '' : '?' . $query), $headers);
        curl_setopt($handle, CURLOPT_CUSTOMREQUEST, $method);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode((object) $body, JSON_THROW_ON_ERROR));
        }
        return $this->send($handle, $method !== 'GET');
    }

    /**
     * Keep credential exchange out of the MCP tool surface.
     *
     * @param array<string, string> $parameters
     * @return array<mixed>
     */
    public function grant(#[\SensitiveParameter] array $parameters): array
    {
        $handle = $this->connect('https://www.linkedin.com/oauth/v2/accessToken', [
            'Content-Type: application/x-www-form-urlencoded'
        ]);
        curl_setopt($handle, CURLOPT_POST, value: true);
        curl_setopt($handle, CURLOPT_POSTFIELDS, http_build_query($parameters, encoding_type: PHP_QUERY_RFC3986));
        return $this->send($handle, write: true);
    }

    /**
     * Validate a local source before an upload session is created.
     */
    public function fileSize(string $filePath): int
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            throw LinkedInException::failed('Use a readable local media file.');
        }
        $size = filesize($filePath);
        if ($size === false || $size < 1) {
            throw LinkedInException::failed('Use a nonempty local media file.');
        }
        return $size;
    }

    /**
     * Stream only the requested range to an official LinkedIn upload endpoint.
     *
     * @return array<mixed>
     */
    public function upload(
        #[\SensitiveParameter] string $url,
        string $filePath,
        int $firstByte = 0,
        ?int $lastByte = null
    ): array {
        $parts = parse_url($url);
        if (
            $parts === false ||
            ($parts['scheme'] ?? '') !== 'https' ||
            !in_array($parts['host'] ?? '', ['www.linkedin.com', 'api.linkedin.com'], strict: true) ||
            ($parts['port'] ?? 443) !== 443 ||
            isset($parts['user']) ||
            isset($parts['pass']) ||
            isset($parts['fragment']) ||
            preg_match('~^/(dms-uploads|mediaUpload)/~', $parts['path'] ?? '') !== 1
        ) {
            throw LinkedInException::failed('LinkedIn returned an unsupported upload endpoint.');
        }
        $size = $this->fileSize($filePath);
        $lastByte ??= $size - 1;
        if ($firstByte < 0 || $lastByte < $firstByte || $lastByte >= $size) {
            throw LinkedInException::failed('LinkedIn returned an invalid media byte range.');
        }
        $stream = fopen($filePath, mode: 'rb');
        if ($stream === false) {
            throw LinkedInException::failed('Cannot open the local media file.');
        }
        try {
            if (fseek($stream, $firstByte) !== 0) {
                throw LinkedInException::failed('Cannot seek to the media byte range.');
            }
            $handle = $this->connect($url, [$this->authorization(), 'Content-Type: application/octet-stream']);
            curl_setopt_array($handle, [
                CURLOPT_UPLOAD => true,
                CURLOPT_INFILE => $stream,
                CURLOPT_INFILESIZE => $lastByte - $firstByte + 1
            ]);
            return $this->send($handle, write: true);
        } finally {
            fclose($stream);
        }
    }

    /**
     * Reject malformed tokens before they can become HTTP headers.
     */
    private function authorization(): string
    {
        if ($this->accessToken === '' || strpbrk($this->accessToken, characters: "\r\n\0") !== false) {
            throw LinkedInException::failed('Configure the appropriate LinkedIn posting or member access token.');
        }
        return 'Authorization: Bearer ' . $this->accessToken;
    }

    /**
     * Apply the same verified transport policy to API, OAuth and upload requests.
     *
     * @param list<string> $headers
     */
    private function connect(#[\SensitiveParameter] string $url, #[\SensitiveParameter] array $headers): \CurlHandle
    {
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 180,
            CURLOPT_ENCODING => '',
            CURLOPT_PROTOCOLS_STR => 'https',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'linkedinmcp/0.1 (+https://github.com/vielhuber/linkedinmcp)',
            CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers)
        ]);
        return $handle;
    }

    /**
     * Preserve response identifiers without disclosing error bodies or retrying writes.
     *
     * @return array<mixed>
     */
    private function send(\CurlHandle $handle, bool $write): array
    {
        $headers = [];
        curl_setopt($handle, CURLOPT_HEADERFUNCTION, static function (\CurlHandle $handle, string $line) use (
            &$headers
        ): int {
            $parts = explode(':', $line, limit: 2);
            if (count($parts) === 2) {
                $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return strlen($line);
        });
        $response = curl_exec($handle);
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $uncertain = $write ? ' Read the current state before retrying an uncertain write.' : '';
        if ($response === false || $status < 200 || $status >= 300) {
            throw LinkedInException::failed('LinkedIn request failed (HTTP ' . $status . ').' . $uncertain, $status);
        }
        if ($response === '') {
            if (isset($headers['x-restli-id'])) {
                return ['id' => $headers['x-restli-id']];
            }
            if (isset($headers['etag'])) {
                return ['etag' => trim($headers['etag'], characters: '"')];
            }
            return [];
        }
        try {
            $decoded = json_decode($response, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw LinkedInException::failed('LinkedIn returned invalid JSON.' . $uncertain);
        }
        if (!is_array($decoded)) {
            throw LinkedInException::failed('LinkedIn returned an unexpected response.' . $uncertain);
        }
        if (isset($headers['x-restli-id']) && !isset($decoded['id'])) {
            $decoded['id'] = $headers['x-restli-id'];
        }
        if (isset($headers['etag'])) {
            $decoded['etag'] = trim($headers['etag'], characters: '"');
        }
        return $decoded;
    }
}
