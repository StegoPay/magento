<?php
/**
 * An error answer from the StegoPay API (or no answer).
 */

namespace StegoPay\Cryptocurrency\Core;

class ApiError extends \RuntimeException
{
    /** @var int */
    public $status;

    public function __construct(string $message, int $status = 0)
    {
        parent::__construct($message);
        $this->status = $status;
    }
}
