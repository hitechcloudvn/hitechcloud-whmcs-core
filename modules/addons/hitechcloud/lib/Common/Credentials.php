<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller;

/**
 * What the reseller gave us to talk to the User API. A personal access token (hbuat_...) is the
 * recommended form: it survives password changes, never needs a second factor and can be revoked
 * on its own. A JWT pair (token + refresh) obtained through the interactive login is the fallback.
 */
final class Credentials
{
    public Environment $environment;
    public ?string $token;
    public ?string $refreshToken;

    public function __construct(Environment $environment, ?string $token, ?string $refreshToken = null)
    {
        $this->environment = $environment;
        $token = $token !== null ? trim($token) : null;
        $refreshToken = $refreshToken !== null ? trim($refreshToken) : null;
        $this->token = $token === '' ? null : $token;
        $this->refreshToken = $refreshToken === '' ? null : $refreshToken;
    }

    public function isConfigured(): bool
    {
        return $this->token !== null;
    }

    public function isPersonalAccessToken(): bool
    {
        return $this->token !== null && str_starts_with($this->token, 'hbuat_');
    }

    /** Last four characters, for "configured: ••••abcd" style displays. Never the whole value. */
    public function hint(): string
    {
        if ($this->token === null) {
            return '';
        }

        return '••••' . substr($this->token, -4);
    }
}
