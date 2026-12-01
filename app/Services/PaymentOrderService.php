<?php

namespace App\Services;

use App\Models\PaymentOrder;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PaymentOrderService
{
    public const KINDS = [
        'special_permit' => 'Fare Matrix — Special Permit',
        'provisional_authority' => 'Fare Matrix — Provisional Authority',
        'mtop_registration' => 'Fare Matrix and Franchise Verification — MTOP Registration',
        'mtop_renewal' => 'Fare Matrix and Franchise Verification — MTOP Renewal',
    ];

    public static function staff(User $user): bool
    {
        return $user->status === 'approved' && $user->hasAccessRole('admin', 'evaluator');
    }

    public static function cents(string $amount): int
    {
        if (! preg_match('/^\d{1,7}(?:\.\d{1,2})?$/D', $amount)) {
            throw ValidationException::withMessages(['amount' => 'Enter an amount with no more than two decimal places.']);
        }
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');

        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }

    public static function money(int $cents): string
    {
        return number_format($cents / 100, 2, '.', ',');
    }

    public static function allowsBulkMatrices(string $kind): bool
    {
        return in_array($kind, ['special_permit', 'provisional_authority'], true);
    }

    public static function feeLines(string $kind, int $matrixQuantity, int $verificationQuantity = 1): array
    {
        $matrixQuantity = self::allowsBulkMatrices($kind) ? $matrixQuantity : 1;
        $first = (int) config('payment_orders.first_matrix_cents');
        $additional = (int) config('payment_orders.additional_matrix_cents');
        $verification = (int) config('payment_orders.franchise_verification_cents');
        $lines = [['code' => 'fare_matrix_first', 'label' => 'First Fare Matrix', 'quantity' => 1, 'unit_cents' => $first, 'amount_cents' => $first]];
        if ($matrixQuantity > 1) {
            $lines[] = ['code' => 'fare_matrix_additional', 'label' => 'Additional Fare Matrices', 'quantity' => $matrixQuantity - 1, 'unit_cents' => $additional, 'amount_cents' => ($matrixQuantity - 1) * $additional];
        }
        if (in_array($kind, ['mtop_registration', 'mtop_renewal'], true)) {
            $quantity = 1;
            $lines[] = ['code' => 'franchise_verification', 'label' => 'Franchise Verification Fee', 'quantity' => $quantity, 'unit_cents' => $verification, 'amount_cents' => $quantity * $verification];
        }

        return $lines;
    }

    public static function checkVersion(PaymentOrder $order, int $version): void
    {
        abort_unless($order->version === $version, 409, 'This payment order changed. Refresh it before submitting.');
    }

    public static function event(PaymentOrder $order, User $actor, string $action, string $reason, array $details = []): void
    {
        $order->history = [...($order->history ?? []), ['id' => (string) Str::uuid(), 'action' => $action, 'reason' => $reason,
            'actor_id' => $actor->id, 'actor' => $actor->name, 'at' => now()->toIso8601String(), ...$details]];
        $order->version++;
    }
}
