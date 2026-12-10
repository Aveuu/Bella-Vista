<?php

function ensureSecurityDepositSchema(PDO $pdo): void
{
    $definitions = [
        'security_deposit_amount' => '`security_deposit_amount` DECIMAL(10,2) NOT NULL DEFAULT 2000.00',
        'security_deposit_status' => "`security_deposit_status` ENUM('uncollected','collected','refund_due','refunded','deducted') NOT NULL DEFAULT 'uncollected'",
        'security_deposit_collected_at' => '`security_deposit_collected_at` DATETIME DEFAULT NULL',
        'security_deposit_method' => '`security_deposit_method` VARCHAR(50) DEFAULT NULL',
        'security_deposit_reference' => '`security_deposit_reference` VARCHAR(80) DEFAULT NULL',
        'security_deposit_deduction' => '`security_deposit_deduction` DECIMAL(10,2) NOT NULL DEFAULT 0.00',
        'security_deposit_refund_amount' => '`security_deposit_refund_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00',
        'security_deposit_refund_method' => '`security_deposit_refund_method` VARCHAR(50) DEFAULT NULL',
        'security_deposit_refund_reference' => '`security_deposit_refund_reference` VARCHAR(80) DEFAULT NULL',
        'security_deposit_settled_at' => '`security_deposit_settled_at` DATETIME DEFAULT NULL',
    ];

    $existingColumns = $pdo->query('SHOW COLUMNS FROM bookings')->fetchAll(PDO::FETCH_COLUMN);
    $missingDefinitions = [];
    foreach ($definitions as $column => $definition) {
        if (!in_array($column, $existingColumns, true)) {
            $missingDefinitions[] = 'ADD COLUMN ' . $definition;
        }
    }

    if ($missingDefinitions !== []) {
        $pdo->exec('ALTER TABLE bookings ' . implode(', ', $missingDefinitions));
    }
}

function calculateSecurityDepositCheckout(array $booking): array
{
    $depositAmount = max(0, (float)($booking['security_deposit_amount'] ?? 0));
    $finePaidAmount = max(0, (float)($booking['fine_paid_amount'] ?? 0));
    $fineSettled = 1;
    $depositDeduction = 0.0;
    $depositRefund = 0.0;
    $depositStatus = (string)($booking['security_deposit_status'] ?? 'uncollected');

    if ($depositStatus === 'collected' && !empty($booking['security_deposit_collected_at'])) {
        $approvedFineTotal = ((int)($booking['fine_approved'] ?? 0) === 1)
            ? max(0, (float)($booking['damage_fee'] ?? 0) + (float)($booking['smoking_fine'] ?? 0))
            : 0.0;
        $unpaidApprovedFines = ((int)($booking['fine_settled'] ?? 0) === 1)
            ? 0.0
            : max(0, $approvedFineTotal - $finePaidAmount);
        $depositDeduction = min($depositAmount, $unpaidApprovedFines);
        $finePaidAmount += $depositDeduction;
        $depositRefund = max(0, $depositAmount - $depositDeduction);
        $depositStatus = $depositRefund > 0 ? 'refund_due' : 'deducted';
        $fineSettled = $approvedFineTotal <= 0 || $finePaidAmount >= $approvedFineTotal ? 1 : 0;
    }

    return [
        'fine_paid_amount' => $finePaidAmount,
        'fine_paid_now' => $depositDeduction > 0,
        'fine_settled' => $fineSettled,
        'deduction' => $depositDeduction,
        'refund' => $depositRefund,
        'status' => $depositStatus,
        'settled' => $depositStatus === 'deducted',
    ];
}
