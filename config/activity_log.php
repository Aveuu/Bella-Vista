<?php
function logActivity(PDO $pdo, ?int $user_id, string $role, string $action): void {
    $stmt = $pdo->prepare("INSERT INTO activity_logs (user_id, role, action) VALUES (?, ?, ?)");
    $stmt->execute([$user_id, $role, $action]);
}