<?php
declare(strict_types=1);

namespace Arris\Toolkit\Exceptions;

class CallbackNotFoundException extends CallbackException
{
    public readonly string $reason;
    public readonly ?string $class;
    public readonly ?string $method;
    public readonly ?string $function;
    public readonly ?\Throwable $cause;

    public function __construct(
        string $reason,
        string $message = '',
        ?string $class = null,
        ?string $method = null,
        ?string $function = null,
        ?\Throwable $cause = null
    ) {
        $this->reason = $reason;
        $this->class = $class;
        $this->method = $method;
        $this->function = $function;
        $this->cause = $cause;

        parent::__construct(
            $message !== '' ? $message : "Callback not found ({$reason})",
            0,
            $cause
        );
    }
}
