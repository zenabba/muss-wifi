<?php
declare(strict_types=1);

namespace App\Payments;

final class CallbackResult extends ProviderResult
{
    public function __construct(
        public readonly ?string $reference,          // référence interne si l'opérateur la renvoie
        public readonly ?string $operatorReference,  // sinon, sa propre référence
        public readonly bool $trusted,               // signature vérifiée ?
        public readonly ?StatusResult $status = null, // statut annoncé (utilisé seulement si trusted)
    ) {
    }
}
