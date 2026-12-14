<?php
declare(strict_types=1);

namespace App\Payments;

use App\Core\Config;
use App\Payments\Providers\MtnMomoProvider;
use App\Payments\Providers\OrangeMoneyProvider;
use App\Payments\Providers\SimulatedProvider;

/** Choisit le fournisseur de chaque opérateur selon le .env (PAYMENT_ORANGE_DRIVER, PAYMENT_MTN_DRIVER). */
final class PaymentGateway
{
    public const OPERATORS = ['orange' => 'Orange Money', 'mtn' => 'MTN Mobile Money'];

    public static function provider(string $operator): PaymentProvider
    {
        $driver = match ($operator) {
            'orange' => Config::get('PAYMENT_ORANGE_DRIVER', 'simulated'),
            'mtn' => Config::get('PAYMENT_MTN_DRIVER', 'simulated'),
            default => throw new \InvalidArgumentException("Opérateur inconnu : $operator"),
        };
        if ($driver === 'simulated') {
            if (!self::simulationAllowed()) {
                throw new \RuntimeException('Paiements simulés interdits en production (ALLOW_SIMULATED_PAYMENTS=1 pour forcer).');
            }
            return new SimulatedProvider($operator);
        }
        return match ($driver) {
            'orange' => new OrangeMoneyProvider(),
            'mtn' => new MtnMomoProvider(),
            // Ajoutez ici un agrégateur : 'cinetpay' => new CinetPayProvider($operator),
            default => throw new \RuntimeException("Fournisseur de paiement inconnu : $driver"),
        };
    }

    /**
     * L'opérateur peut-il encaisser ? Simulé : seulement si la simulation est autorisée.
     * Réel : seulement si son adresse d'API est renseignée dans le .env (sinon le portail masque cet opérateur).
     */
    public static function available(string $operator): bool
    {
        $driver = Config::get($operator === 'orange' ? 'PAYMENT_ORANGE_DRIVER' : 'PAYMENT_MTN_DRIVER', 'simulated');
        return match ($driver) {
            'simulated' => self::simulationAllowed(),
            'orange' => Config::get('ORANGE_API_BASE') !== null,
            'mtn' => Config::get('MTN_API_BASE') !== null,
            default => true, // agrégateur ajouté par le prestataire : il gère sa propre configuration
        };
    }

    public static function isSimulated(string $operator): bool
    {
        return Config::get($operator === 'orange' ? 'PAYMENT_ORANGE_DRIVER' : 'PAYMENT_MTN_DRIVER', 'simulated') === 'simulated';
    }

    public static function simulationAllowed(): bool
    {
        return Config::get('APP_ENV') === 'local' || Config::get('ALLOW_SIMULATED_PAYMENTS') === '1';
    }
}
