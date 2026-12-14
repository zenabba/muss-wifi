<?php
declare(strict_types=1);

namespace App\Sms;

/**
 * Contrat d'une passerelle SMS.
 *
 * POUR LE DÉVELOPPEUR : implémentez send() et balance() dans app/Sms/Providers/HttpSmsProvider.php
 * (ou une nouvelle classe), puis réglez SMS_DRIVER dans le .env. Les essais, les nouvelles tentatives,
 * l'anti-doublon et le journal sont gérés par App\Sms\SmsService.
 */
interface SmsProvider
{
    /**
     * Envoie un SMS. $phone est au format 2376XXXXXXXX.
     * Ne lance pas d'exception pour un refus : renvoyez SmsResult::failed('raison').
     */
    public function send(string $phone, string $text, string $sender): SmsResult;

    /** Solde restant (nombre de SMS ou crédit), null si inconnu. Affiché au SuperAdmin. */
    public function balance(): ?int;
}
