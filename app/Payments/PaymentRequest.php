<?php
declare(strict_types=1);

namespace App\Payments;

final class PaymentRequest
{
    public function __construct(
        public readonly string $reference,     // référence interne unique (à renvoyer par l'opérateur)
        public readonly int $amount,           // FCFA (XAF), entier
        public readonly string $phone,         // format international sans + : 2376XXXXXXXX
        public readonly string $description,   // ex. « Wi-Fi MUSS - 3 heures »
        public readonly string $callbackUrl,   // URL à donner à l'opérateur pour le callback
    ) {
    }

    /** Numéro local à 9 chiffres (6XXXXXXXX), si l'API le demande sans indicatif. */
    public function localPhone(): string
    {
        return substr($this->phone, -9);
    }
}
