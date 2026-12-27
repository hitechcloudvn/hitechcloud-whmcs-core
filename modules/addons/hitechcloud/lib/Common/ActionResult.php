<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller;

final class ActionResult
{
    public bool $ok;
    public string $message;
    /** URL to open (console, download) when the action produced one. */
    public ?string $redirect;
    /** @var array<mixed> data to show (e.g. a license key, a password reset result) */
    public array $data;

    /** @param array<mixed> $data */
    private function __construct(bool $ok, string $message, ?string $redirect, array $data)
    {
        $this->ok = $ok;
        $this->message = $message;
        $this->redirect = $redirect;
        $this->data = $data;
    }

    /** @param array<mixed> $data */
    public static function ok(string $message = 'success', array $data = [], ?string $redirect = null): self
    {
        return new self(true, $message, $redirect, $data);
    }

    public static function fail(string $message): self
    {
        return new self(false, $message, null, []);
    }

    /** WHMCS convention: "success" or an error string. */
    public function whmcs(): string
    {
        return $this->ok ? 'success' : $this->message;
    }
}
