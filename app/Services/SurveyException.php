<?php

namespace App\Services;

use RuntimeException;

/** Refus métier du module Sondages : porte le code HTTP et une raison courte lisible par le client JavaScript. */
class SurveyException extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $status, string $message, public readonly array $extra = [])
    {
        parent::__construct($message);
    }
}
