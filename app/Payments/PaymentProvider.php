<?php
declare(strict_types=1);

namespace App\Payments;

/**
 * Contrat d'un opérateur de paiement Mobile Money (Orange Money, MTN MoMo, ou un agrégateur).
 *
 * ┌──────────────────────────────────────────────────────────────────────────────┐
 * │ POUR LE DÉVELOPPEUR QUI BRANCHE UN OPÉRATEUR                                    │
 * │                                                                                │
 * │ Implémentez ces 3 méthodes dans app/Payments/Providers/<Opérateur>Provider.php. │
 * │ Vous n'avez RIEN d'autre à toucher : la création du ticket, l'anti-doublon,     │
 * │ le SMS, la relance automatique et le journal des appels sont gérés par          │
 * │ App\Payments\PaymentService.                                                    │
 * │                                                                                │
 * │ Règles :                                                                       │
 * │  - Ne lancez jamais d'exception pour un refus normal : renvoyez un résultat.    │
 * │  - Une erreur réseau / HTTP 5xx = InitiateResult::error() ou StatusResult::unknown(). │
 * │  - Mettez chaque appel HTTP dans $result->exchanges (via HttpClient) : ils sont │
 * │    enregistrés dans payment_events pour les litiges.                           │
 * │  - Les clés viennent de Config::get('ORANGE_...') / ('MTN_...') (fichier .env). │
 * │  - Testez avec bin/console.php payment:test <orange|mtn> <numéro> <montant>.    │
 * └──────────────────────────────────────────────────────────────────────────────┘
 */
interface PaymentProvider
{
    /** 'orange' ou 'mtn' (valeur de payments.operator). */
    public function operator(): string;

    /**
     * Demande de paiement « push » : le client reçoit une demande sur son téléphone
     * et la valide avec son code secret (jamais sur le portail).
     *
     * Renvoyer InitiateResult::accepted($operatorReference) si l'opérateur a accepté la demande,
     * InitiateResult::refused(FailureReason::X) s'il la refuse tout de suite (numéro invalide…),
     * InitiateResult::error('message') en cas de panne.
     */
    public function initiate(PaymentRequest $request): InitiateResult;

    /**
     * Interroge l'API de l'opérateur sur l'état d'un paiement.
     * Appelé par la relance automatique (toutes les minutes) et pour revérifier un callback non signé.
     *
     * StatusResult::paid($montantConfirmé, $operatorReference)
     * StatusResult::pending()                      — l'opérateur répond clairement « pas encore payé »
     * StatusResult::failed(FailureReason::X)
     * StatusResult::unknown('message')             — pas de réponse claire (panne, format inattendu)
     */
    public function checkStatus(string $reference, ?string $operatorReference): StatusResult;

    /**
     * Lit un callback reçu sur /api/payments/callback/<operator>.
     *
     * Renvoyer la référence interne (ou la référence opérateur) pour retrouver le paiement.
     * trusted = true UNIQUEMENT si la signature du callback a été vérifiée cryptographiquement.
     * Si trusted = false, la plateforme revérifie le statut avec checkStatus() avant d'y croire.
     */
    public function parseCallback(array $headers, string $rawBody, string $remoteIp): CallbackResult;
}
