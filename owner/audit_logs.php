<?php
require '../config/auth_guard.php';
requireRole(['owner']);
require '../config/db.php';

$logs = $pdo->query("
    SELECT al.*, u.full_name AS actor_name, u.role AS actor_role
    FROM audit_logs al
    LEFT JOIN users u ON al.actor_user_id = u.user_id
    ORDER BY al.created_at DESC
    LIMIT 100
")->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>System Audit Logs | Bella Vista Owner</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@600;700&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
  <style>
    body { font-family: 'Plus Jakarta Sans', sans-serif; background-color: #F9F6F0; color: #222624; }
    h1 { font-family: 'Playfair Display', serif; }
  </style>
</head>
<body class="antialiased">

<nav class="bg-[#1B3B2B] text-[#F9F6F0] px-6 py-4 flex items-center justify-between">
  <div>
    <span class="font-bold text-lg">BELLA VISTA — OWNER AUDIT TRAIL</span>
  </div>
  <div class="flex items-center gap-4 text-sm">
    <a href="dashboard.php" class="text-[#C5A059] underline">← Back to Owner Dashboard</a>
    <a href="../public/logout.php" class="bg-[#C5A059] text-[#1B3B2B] font-semibold px-3 py-1.5 rounded-lg">Logout</a>
  </div>
</nav>

<main class="max-w-6xl mx-auto px-6 py-8">
  <h1 class="text-3xl font-bold text-[#1B3B2B] mb-2">System Security & Operations Audit Logs</h1>
  <p class="text-xs text-stone-600 mb-6">Showing the latest 100 recorded actions across Front Desk, Manager, and Owner accounts.</p>

  <div class="bg-white rounded-2xl shadow-sm border border-stone-200 overflow-hidden">
    <table class="w-full text-left text-sm">
      <thead class="bg-stone-100 text-xs uppercase text-stone-600">
        <tr>
          <th class="py-3 px-4">Timestamp</th>
          <th class="py-3 px-4">Actor (Role)</th>
          <th class="py-3 px-4">Action Type</th>
          <th class="py-3 px-4">Details</th>
        </tr>
      </thead>
      <tbody class="divide-y divide-stone-100">
        <?php foreach ($logs as $l): ?>
        <tr>
          <td class="py-3 px-4 text-xs text-stone-500 whitespace-nowrap"><?= htmlspecialchars($l['created_at']) ?></td>
          <td class="py-3 px-4 text-xs font-semibold">
            <?= htmlspecialchars($l['actor_name'] ?? 'System') ?>
            <span class="text-stone-500 uppercase">(<?= htmlspecialchars($l['actor_role'] ?? 'N/A') ?>)</span>
          </td>
          <td class="py-3 px-4">
            <span class="text-[11px] font-mono font-bold bg-[#1B3B2B]/10 text-[#1B3B2B] px-2 py-0.5 rounded">
              <?= htmlspecialchars($l['action_type']) ?>
            </span>
          </td>
          <td class="py-3 px-4 text-xs text-stone-700"><?= htmlspecialchars($l['details']) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</main>
</body>
</html>