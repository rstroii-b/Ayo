<?php

declare(strict_types=1);

namespace Saveurs\Services;

/** Erreur métier de tarification, traduite en réponse HTTP par le contrôleur. */
final class PricingException extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        string $title,
        public readonly string $detail = '',
    ) {
        parent::__construct($title);
    }
}
