<?php
require '../config/session.php';
startRoleSession('owner');
if (!isset($_SESSION['owner_id']) || ($_SESSION['role'] ?? '') !== 'owner') {
    header("Location: ../public/staff_login.php");
    exit;
}
require '../config/db.php';
require '../config/activity_log.php';

$owner_id = $_SESSION['owner_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_staff'])) {
    $full_name = trim($_POST['full_name']);
    $email     = trim($_POST['email']);
    $phone     = trim($_POST['phone']);
    $role      = in_array($_POST['role'], ['front_desk', 'manager']) ? $_POST['role'] : 'front_desk';
    $hash      = password_hash($_POST['password'], PASSWORD_DEFAULT);

    createRoleUser($pdo, $role, [
        'full_name' => $full_name,
        'email' => $email,
        'phone' => $phone,
        'password' => $hash
    ]);
    logActivity($pdo, $owner_id, 'owner', "Created {$role} account: {$email}");
    header("Location: manage_staff.php?created=1");
    exit;
}

if (isset($_GET['delete'])) {
    $del_id = (int)$_GET['delete'];
    // Prevent deleting self or another owner
    if ($del_id !== $owner_id) {
        deleteRoleUser($pdo, $del_id, ['front_desk', 'manager']);
        logActivity($pdo, $owner_id, 'owner', "Deleted staff user #{$del_id}");
    }
    header("Location: manage_staff.php?deleted=1");
    exit;
}

$staff_list = $pdo->query("SELECT * FROM users WHERE role IN ('front_desk', 'manager', 'owner') ORDER BY role DESC")->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>Manage Staff | Bella Vista</title>
  <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-[#F9F6F0] min-h-screen p-8">
  <div class="max-w-4xl mx-auto">
    <div class="flex justify-between items-center mb-6">
      <h1 class="text-2xl font-bold text-[#1B3B2B]">Manage Personnel Accounts</h1>
      <a href="dashboard.php" class="bg-[#1B3B2B] text-white px-4 py-2 rounded-lg text-sm">← Back</a>
    </div>

    <form method="POST" class="bg-white p-6 rounded-2xl shadow mb-8 grid md:grid-cols-5 gap-3">
      <input type="text" name="full_name" placeholder="Full Name" required class="border rounded-lg px-3 py-2 text-sm">
      <input type="email" name="email" placeholder="Email" required class="border rounded-lg px-3 py-2 text-sm">
      <input type="text" name="phone" placeholder="Phone" required class="border rounded-lg px-3 py-2 text-sm">
      <input type="password" name="password" placeholder="Password" required class="border rounded-lg px-3 py-2 text-sm">
      <div class="flex gap-2">
        <select name="role" class="border rounded-lg px-2 py-2 text-sm">
          <option value="front_desk">Front Desk</option>
          <option value="manager">Manager</option>
        </select>
        <button name="create_staff" class="bg-[#C5A059] text-[#1B3B2B] font-bold px-4 py-2 rounded-lg text-sm">Add</button>
      </div>
    </form>

    <div class="bg-white rounded-2xl shadow divide-y">
      <?php foreach ($staff_list as $s): ?>
        <div class="p-4 flex justify-between items-center">
          <div>
            <p class="font-bold text-[#1B3B2B]"><?= htmlspecialchars($s['full_name']) ?> <span class="text-xs uppercase bg-stone-200 px-2 py-0.5 rounded"><?= $s['role'] ?></span></p>
            <p class="text-xs text-stone-500"><?= htmlspecialchars($s['email']) ?> • <?= htmlspecialchars($s['phone']) ?></p>
          </div>
          <?php if ($s['role'] !== 'owner'): ?>
            <a href="?delete=<?= $s['user_id'] ?>" onclick="return confirm('Delete this staff account?')" class="text-red-600 text-sm font-semibold">Delete</a>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
</body>
</html>