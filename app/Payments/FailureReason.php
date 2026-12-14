<?php
declare(strict_types=1);

namespace App\Payments;

final class FailureReason
{
    public const REFUSED = 'refused';
    public const INSUFFICIENT_FUNDS = 'insufficient_funds';
    public const TIMEOUT = 'timeout';
    public const CANCELLED = 'cancelled';
    public const TECHNICAL = 'technical';

    public const MESSAGES = [
        self::REFUSED => 'Le paiement a été refusé.',
        self::INSUFFICIENT_FUNDS => 'Solde insuffisant sur votre compte Mobile Money.',
        self::TIMEOUT => 'Délai dépassé : le paiement n\'a pas été validé à temps.',
        self::CANCELLED => 'Vous avez annulé le paiement.',
        self::TECHNICAL => 'Le service de paiement ne répond pas. Réessayez dans quelques minutes.',
    ];
}
