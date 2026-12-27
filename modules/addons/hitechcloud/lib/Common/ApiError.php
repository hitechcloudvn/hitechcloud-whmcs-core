<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller;

use RuntimeException;
use Throwable;

/**
 * Every failure of an upstream call, whatever its shape: HTTP error, transport error, or an
 * HTTP 200 whose body carries an `error` list (the User API reports many failures that way).
 */
final class ApiError extends RuntimeException
{
    public const KIND_HTTP = 'http';
    public const KIND_BODY = 'body';
    public const KIND_NETWORK = 'network';
    public const KIND_AUTH = 'auth';
    public const KIND_MFA = 'mfa_required';
    public const KIND_RATE_LIMIT = 'rate_limit';
    public const KIND_CONFIG = 'config';
    public const KIND_UNSUPPORTED = 'unsupported';

    private string $kind;
    private int $status;
    /** @var list<string> */
    private array $errors;
    private ?float $retryAfter;
    /** @var mixed */
    private $body;

    /**
     * @param list<string> $errors
     * @param mixed $body
     */
    public function __construct(string $message, string $kind = self::KIND_HTTP, int $status = 0, array $errors = [], ?float $retryAfter = null, $body = null, ?Throwable $previous = null)
    {
        parent::__construct($message, $status, $previous);
        $this->kind = $kind;
        $this->status = $status;
        $this->errors = $errors;
        $this->retryAfter = $retryAfter;
        $this->body = $body;
    }

    public static function config(string $message): self
    {
        return new self($message, self::KIND_CONFIG);
    }

    /** The platform asked for something the User API cannot do; never reported as success. */
    public static function unsupported(string $message): self
    {
        return new self($message, self::KIND_UNSUPPORTED);
    }

    public function kind(): string
    {
        return $this->kind;
    }

    public function status(): int
    {
        return $this->status;
    }

    /** @return list<string> */
    public function errors(): array
    {
        return $this->errors;
    }

    public function retryAfter(): ?float
    {
        return $this->retryAfter;
    }

    /** @return mixed */
    public function body()
    {
        return $this->body;
    }

    /** One line suitable for an admin screen or a module log. */
    public function summary(): string
    {
        $msg = $this->getMessage();
        if ($this->retryAfter !== null) {
            $msg .= sprintf(' (retry after %ds)', (int) ceil($this->retryAfter));
        }

        return 'HiTechCloud API: ' . $msg;
    }
}
