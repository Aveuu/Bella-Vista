<?php
session_start();
header('Content-Type: application/json');
require '../config/db.php';

$guest_email = $_SESSION['guest_email'] ?? '';
$guest_name  = $_SESSION['guest_name'] ?? 'Guest';

if (!$guest_email) {
    echo json_encode(['error' => 'Not logged in', 'logged_in' => false]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $message = trim($_POST['message'] ?? '');
    $subject = trim($_POST['subject'] ?? 'Guest Chat Inquiry');

    if ($message === '') {
        echo json_encode(['error' => 'Message cannot be empty.']);
        exit;
    }

    // Grab guest's latest active booking_ref if available
    $bStmt = $pdo->prepare("
        SELECT booking_ref FROM bookings
        WHERE guest_email = ?
        ORDER BY created_at DESC LIMIT 1
    ");
    $bStmt->execute([$guest_email]);
    $booking_ref = $bStmt->fetchColumn() ?: null;

    $ins = $pdo->prepare("
        INSERT INTO guest_messages (booking_ref, guest_name, guest_email, subject, message)
        VALUES (?, ?, ?, ?, ?)
    ");
    $ins->execute([$booking_ref, $guest_name, $guest_email, $subject, $message]);

    echo json_encode(['success' => true]);
    exit;
}

// GET: Fetch conversation history for the logged-in guest
$stmt = $pdo->prepare("
    SELECT message_id, subject, message, status, created_at
    FROM guest_messages
    WHERE guest_email = ?
    ORDER BY created_at ASC
");
$stmt->execute([$guest_email]);

echo json_encode([
    'logged_in'  => true,
    'guest_name' => $guest_name,
    'messages'   => $stmt->fetchAll(PDO::FETCH_ASSOC)
]);