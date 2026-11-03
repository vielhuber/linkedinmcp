<?php
declare(strict_types=1);

namespace vielhuber\linkedinmcp;

final class Authorization
{
    /**
     * Create a separate OAuth helper for each app without exposing secrets as tools.
     */
    public function __construct(
        private readonly string $clientId,
        #[\SensitiveParameter] private readonly string $clientSecret,
        private readonly string $redirectUri
    ) {}

    /**
     * Let the caller persist and verify state for the selected application's scopes.
     *
     * @param list<string> $scopes
     */
    public function url(string $state, array $scopes): string
    {
        if ($state === '' || $scopes === []) {
            throw LinkedInException::failed('Provide unpredictable OAuth state and application-specific scopes.');
        }
        return 'https://www.linkedin.com/oauth/v2/authorization?' .
            http_build_query(
                [
                    'response_type' => 'code',
                    'client_id' => $this->clientId,
                    'redirect_uri' => $this->redirectUri,
                    'state' => $state,
                    'scope' => implode(' ', $scopes)
                ],
                encoding_type: PHP_QUERY_RFC3986
            );
    }

    /**
     * Return issued credentials only to the PHP caller for private storage.
     *
     * @return array<mixed>
     */
    public function exchangeCode(#[\SensitiveParameter] string $code): array
    {
        return new Client('', '202610')->grant([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri,
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret
        ]);
    }

    /**
     * Renew credentials only if LinkedIn actually issued a refresh token for this app.
     *
     * @return array<mixed>
     */
    public function refreshToken(#[\SensitiveParameter] string $refreshToken): array
    {
        return new Client('', '202610')->grant([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret
        ]);
    }
}
