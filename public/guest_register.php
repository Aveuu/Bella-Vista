<?php
session_start();
require '../config/db.php';

$today_date    = date('Y-m-d');
$max_adult_dob = date('Y-m-d', strtotime('-18 years'));
$min_valid_dob = date('Y-m-d', strtotime('-120 years'));

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $full_name = trim($_POST['full_name'] ?? '');
    $birthday  = trim($_POST['birthday'] ?? '');
    $email     = strtolower(trim($_POST['email'] ?? ''));
    $phone     = trim($_POST['phone'] ?? '');
    $password  = $_POST['password'] ?? '';
    $confirm   = $_POST['confirm_password'] ?? '';

    $dobObj = DateTime::createFromFormat('Y-m-d', $birthday);
    $isValidDob = $dobObj && $dobObj->format('Y-m-d') === $birthday;
    $age = $isValidDob ? $dobObj->diff(new DateTime('today'))->y : 0;

    if ($full_name === '' || $birthday === '' || $email === '' || $phone === '' || $password === '') {
        $error = "Please fill in all required fields.";
    } elseif (preg_match('/[0-9]/', $full_name) || !preg_match("/^[A-Za-z\s.\-']+$/", $full_name) || strlen($full_name) < 2) {
        $error = "Full Name must contain letters only (no numbers or special symbols).";
    } elseif (!$isValidDob || $birthday > $today_date || $birthday < $min_valid_dob) {
        $error = "Please enter a valid date of birth.";
    } elseif ($birthday > $max_adult_dob || $age < 18) {
        $error = "You must be at least 18 years old to register.";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/^[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}$/', $email)) {
        $error = "Please enter a valid Email Address (e.g. juandelacruz@gmail.com).";
    } elseif (str_ends_with($email, '@bellavista.com')) {
        $error = "Reserved domain: @bellavista.com is for staff accounts only.";
    } elseif (!preg_match('/^09[0-9]{9}$/', $phone)) {
        $error = "Mobile Number must be exactly 11 digits starting with 09 (numbers only).";
    } elseif (strlen($password) < 8 || !preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password) || !preg_match('/[0-9]/', $password)) {
        $error = "Password must be at least 8 characters and include an uppercase letter, a lowercase letter, and a number.";
    } elseif ($password !== $confirm) {
        $error = "Passwords do not match.";
    } elseif (!str_starts_with($_POST['id_verified_token'] ?? '', 'VERIFIED_')) {
        $error = "Valid ID verification failed. Please upload clear Front & Back ID photos showing your face, full name, and birthday.";
    } elseif (
        empty($_FILES['id_front']['name']) || $_FILES['id_front']['error'] !== UPLOAD_ERR_OK ||
        empty($_FILES['id_back']['name'])  || $_FILES['id_back']['error'] !== UPLOAD_ERR_OK
    ) {
        $error = "Both Valid ID (Front) and Valid ID (Back) photos are required.";
    } else {
        $check = $pdo->prepare("SELECT user_id FROM users WHERE email = ?");
        $check->execute([$email]);
        if ($check->fetch()) {
            $error = "An account with this email already exists.";
        } else {
            $allowedMimes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $frontMime = $finfo->file($_FILES['id_front']['tmp_name']);
            $backMime  = $finfo->file($_FILES['id_back']['tmp_name']);

            if (!isset($allowedMimes[$frontMime]) || !isset($allowedMimes[$backMime])) {
                $error = "ID Front and ID Back must be valid JPG, PNG, or WEBP images.";
            } else {
                $uploadDir = __DIR__ . '/../uploads/guest_ids/';
                if (!is_dir($uploadDir)) mkdir($uploadDir, 0777, true);

                $frontFn = 'id_front_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $allowedMimes[$frontMime];
                $backFn  = 'id_back_'  . time() . '_' . bin2hex(random_bytes(4)) . '.' . $allowedMimes[$backMime];

                if (
                    move_uploaded_file($_FILES['id_front']['tmp_name'], $uploadDir . $frontFn) &&
                    move_uploaded_file($_FILES['id_back']['tmp_name'],  $uploadDir . $backFn)
                ) {
                    $frontPath = 'uploads/guest_ids/' . $frontFn;
                    $backPath  = 'uploads/guest_ids/' . $backFn;

                    $hash = password_hash($password, PASSWORD_DEFAULT);
                    createRoleUser($pdo, 'guest', [
                        'full_name' => $full_name,
                        'birthday' => $birthday,
                        'email' => $email,
                        'phone' => $phone,
                        'password' => $hash,
                        'id_front_path' => $frontPath,
                        'id_back_path' => $backPath,
                        'id_verified_at' => date('Y-m-d H:i:s')
                    ]);

                    $_SESSION['success'] = "Account & Verified ID saved! Please log in to access your Guest Dashboard.";
                    header("Location: guest_login.php");
                    exit;
                } else {
                    $error = "Failed to save uploaded ID photos. Please try again.";
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>Guest Registration | Bella Vista</title>
  <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-[#1B3B2B] min-h-screen flex items-center justify-center p-6">
  <div class="bg-[#F9F6F0] max-w-md w-full rounded-3xl p-8 shadow-2xl border border-stone-200">
    <div class="text-center mb-6">
      <span class="text-[11px] uppercase tracking-[0.25em] text-[#C5A059] font-bold">Bella Vista Sanctuary</span>
      <h2 class="text-2xl font-bold text-[#1B3B2B] mt-1">Create Guest Account</h2>
      <p class="text-xs text-stone-500 mt-1">Use the same email you used when booking to view your reservations.</p>
    </div>

    <?php if ($error): ?>
      <div class="bg-red-50 border border-red-300 text-red-700 px-4 py-2.5 rounded-xl text-xs font-semibold mb-4">
        <?= htmlspecialchars($error) ?>
      </div>
    <?php endif; ?>

    <form id="guestRegisterForm" method="POST" enctype="multipart/form-data" autocomplete="off" class="space-y-4 text-sm">
      <!-- Full Name -->
      <div>
        <label class="block text-[11px] font-bold uppercase tracking-wider text-stone-600 mb-1">Full Name</label>
        <input type="text" name="full_name" id="regFullName" required
               placeholder="Juan Dela Cruz"
               value="<?= htmlspecialchars($_POST['full_name'] ?? '') ?>"
               class="w-full border border-stone-300 bg-white rounded-xl px-3.5 py-2.5 focus:outline-none focus:border-[#1B3B2B]">
      </div>

      <!-- Date of Birth -->
      <div>
        <label class="block text-[11px] font-bold uppercase tracking-wider text-stone-600 mb-1">Date of Birth</label>
        <input type="date" name="birthday" id="regBirthday" required
               min="<?= $min_valid_dob ?>"
               max="<?= $today_date ?>"
               value="<?= htmlspecialchars($_POST['birthday'] ?? '') ?>"
               class="w-full border border-stone-300 bg-white rounded-xl px-3.5 py-2.5 focus:outline-none focus:border-[#1B3B2B] transition">
        <p id="dobErrorText" class="hidden text-[11px] text-rose-600 mt-1">
          You must be at least 18 years old to register.
        </p>
      </div>

      <!-- Email Address -->
      <div>
        <label class="block text-[11px] font-bold uppercase tracking-wider text-stone-600 mb-1">Email Address</label>
        <input type="email" name="email" id="regEmail" required autocomplete="off"
               placeholder="juandelacruz@gmail.com"
               value="<?= htmlspecialchars($_POST['email'] ?? '') ?>"
               class="w-full border border-stone-300 bg-white rounded-xl px-3.5 py-2.5 focus:outline-none focus:border-[#1B3B2B]">
        <p id="emailHint" class="hidden text-[11px] text-rose-600 mt-1 font-medium"></p>
      </div>

      <!-- Mobile Number -->
      <div>
        <label class="block text-[11px] font-bold uppercase tracking-wider text-stone-600 mb-1">Mobile Number</label>
        <input type="text" name="phone" id="regPhone" required
               maxlength="11" inputmode="numeric" pattern="^09[0-9]{9}$"
               placeholder="09171234567"
               value="<?= htmlspecialchars($_POST['phone'] ?? '09') ?>"
               class="w-full border border-stone-300 bg-white rounded-xl px-3.5 py-2.5 font-mono focus:outline-none focus:border-[#1B3B2B]">
      </div>

      <!-- Create Password -->
      <div>
        <label class="block text-[11px] font-bold uppercase tracking-wider text-stone-600 mb-1">Create Password</label>
        <div class="relative">
          <input type="password" name="password" id="regPassword" required minlength="8" autocomplete="new-password"
                 placeholder="At least 8 characters"
                 class="w-full border border-stone-300 bg-white rounded-xl px-3.5 py-2.5 pr-11 focus:outline-none focus:border-[#1B3B2B]">
          <button type="button" onclick="toggleGuestPwd('regPassword', 'regEye1')"
                  class="absolute inset-y-0 right-0 px-3.5 flex items-center text-stone-400 hover:text-[#1B3B2B]">
            <svg id="regEye1" class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
              <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
            </svg>
          </button>
        </div>

        <div id="regStrengthBox" class="hidden mt-2 space-y-1.5">
          <div class="grid grid-cols-4 gap-1.5">
            <div id="sBar1" class="h-1 rounded-full bg-stone-200 transition-colors"></div>
            <div id="sBar2" class="h-1 rounded-full bg-stone-200 transition-colors"></div>
            <div id="sBar3" class="h-1 rounded-full bg-stone-200 transition-colors"></div>
            <div id="sBar4" class="h-1 rounded-full bg-stone-200 transition-colors"></div>
          </div>
          <div class="flex flex-wrap gap-1.5 text-[11px]">
            <span id="ruleLen" class="px-2 py-0.5 rounded-md bg-stone-200/70 text-stone-600">8+ chars</span>
            <span id="ruleUpper" class="px-2 py-0.5 rounded-md bg-stone-200/70 text-stone-600">Uppercase</span>
            <span id="ruleLower" class="px-2 py-0.5 rounded-md bg-stone-200/70 text-stone-600">Lowercase</span>
            <span id="ruleNum" class="px-2 py-0.5 rounded-md bg-stone-200/70 text-stone-600">Number</span>
          </div>
        </div>
      </div>

      <!-- Confirm Password -->
      <div>
        <div class="flex items-center justify-between mb-1">
          <label class="block text-[11px] font-bold uppercase tracking-wider text-stone-600">Confirm Password</label>
          <span id="confirmHint" class="hidden text-[11px] font-semibold"></span>
        </div>
        <div class="relative">
          <input type="password" name="confirm_password" id="regConfirmPassword" required minlength="8" autocomplete="new-password"
                 placeholder="Re-enter your password"
                 class="w-full border border-stone-300 bg-white rounded-xl px-3.5 py-2.5 pr-11 focus:outline-none focus:border-[#1B3B2B]">
          <button type="button" onclick="toggleGuestPwd('regConfirmPassword', 'regEye2')"
                  class="absolute inset-y-0 right-0 px-3.5 flex items-center text-stone-400 hover:text-[#1B3B2B]">
            <svg id="regEye2" class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
              <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
            </svg>
          </button>
        </div>
      </div>

      <input type="hidden" name="id_verified_token" id="regIdVerifiedToken" value="">
      <input type="hidden" name="id_ocr_text" id="regIdOcrText" value="">

      <div class="p-3.5 rounded-2xl bg-white border border-stone-300 space-y-3">
        <div>
          <span class="block text-[11px] font-bold uppercase tracking-wider text-[#1B3B2B]">Valid Government ID Verification *</span>
          <p class="text-[11px] text-stone-500">Front ID must clearly show your <strong>face, full name, and birthday</strong> matching your details above.</p>
        </div>

        <div class="grid grid-cols-2 gap-2.5">
          <div>
            <label class="block text-[10px] font-bold uppercase text-stone-600 mb-1">ID Front (With Face) *</label>
            <input type="file" name="id_front" id="regIdFront" accept="image/jpeg,image/png,image/webp" required
                   class="w-full text-[11px] border border-stone-300 rounded-xl p-1.5 bg-stone-50">
            <img id="regIdFrontPrev" src="" alt="Front Preview" class="hidden mt-1.5 h-20 w-full object-cover rounded-lg border">
          </div>
          <div>
            <label class="block text-[10px] font-bold uppercase text-stone-600 mb-1">ID Back *</label>
            <input type="file" name="id_back" id="regIdBack" accept="image/jpeg,image/png,image/webp" required
                   class="w-full text-[11px] border border-stone-300 rounded-xl p-1.5 bg-stone-50">
            <img id="regIdBackPrev" src="" alt="Back Preview" class="hidden mt-1.5 h-20 w-full object-cover rounded-lg border">
          </div>
        </div>

        <div id="regIdVerifyStatus" class="hidden p-2.5 rounded-xl border text-[11px] leading-relaxed"></div>
      </div>

      <input type="hidden" name="id_verified_token" id="regIdVerifiedToken" value="">
      <input type="hidden" name="id_ocr_text" id="regIdOcrText" value="">

      <div class="p-3.5 rounded-2xl bg-white border border-stone-300 space-y-3">
        <div>
          <span class="block text-[11px] font-bold uppercase tracking-wider text-[#1B3B2B]">Valid Government ID Verification *</span>
          <p class="text-[11px] text-stone-500">Front ID must clearly show your <strong>face, full name, and birthday</strong> matching your details above.</p>
        </div>

        <div class="grid grid-cols-2 gap-2.5">
          <div>
            <label class="block text-[10px] font-bold uppercase text-stone-600 mb-1">ID Front (With Face) *</label>
            <input type="file" name="id_front" id="regIdFront" accept="image/jpeg,image/png,image/webp" required
                   class="w-full text-[11px] border border-stone-300 rounded-xl p-1.5 bg-stone-50">
            <img id="regIdFrontPrev" src="" alt="Front Preview" class="hidden mt-1.5 h-20 w-full object-cover rounded-lg border">
          </div>
          <div>
            <label class="block text-[10px] font-bold uppercase text-stone-600 mb-1">ID Back *</label>
            <input type="file" name="id_back" id="regIdBack" accept="image/jpeg,image/png,image/webp" required
                   class="w-full text-[11px] border border-stone-300 rounded-xl p-1.5 bg-stone-50">
            <img id="regIdBackPrev" src="" alt="Back Preview" class="hidden mt-1.5 h-20 w-full object-cover rounded-lg border">
          </div>
        </div>

        <div id="regIdVerifyStatus" class="hidden p-2.5 rounded-xl border text-[11px] leading-relaxed"></div>
      </div>

      <input type="hidden" name="id_verified_token" id="regIdVerifiedToken" value="">
      <input type="hidden" name="id_ocr_text" id="regIdOcrText" value="">

      <div class="p-3.5 rounded-2xl bg-white border border-stone-300 space-y-3">
        <div>
          <span class="block text-[11px] font-bold uppercase tracking-wider text-[#1B3B2B]">Valid Government ID Verification *</span>
          <p class="text-[11px] text-stone-500">Front ID must clearly show your <strong>face, full name, and birthday</strong> matching your details above.</p>
        </div>

        <div class="grid grid-cols-2 gap-2.5">
          <div>
            <label class="block text-[10px] font-bold uppercase text-stone-600 mb-1">ID Front (With Face) *</label>
            <input type="file" name="id_front" id="regIdFront" accept="image/jpeg,image/png,image/webp" required
                   class="w-full text-[11px] border border-stone-300 rounded-xl p-1.5 bg-stone-50">
            <img id="regIdFrontPrev" src="" alt="Front Preview" class="hidden mt-1.5 h-20 w-full object-cover rounded-lg border">
          </div>
          <div>
            <label class="block text-[10px] font-bold uppercase text-stone-600 mb-1">ID Back *</label>
            <input type="file" name="id_back" id="regIdBack" accept="image/jpeg,image/png,image/webp" required
                   class="w-full text-[11px] border border-stone-300 rounded-xl p-1.5 bg-stone-50">
            <img id="regIdBackPrev" src="" alt="Back Preview" class="hidden mt-1.5 h-20 w-full object-cover rounded-lg border">
          </div>
        </div>

        <div id="regIdVerifyStatus" class="hidden p-2.5 rounded-xl border text-[11px] leading-relaxed"></div>
      </div>

      <input type="hidden" name="id_verified_token" id="regIdVerifiedToken" value="">
      <input type="hidden" name="id_ocr_text" id="regIdOcrText" value="">

      <div class="p-3.5 rounded-2xl bg-white border border-stone-300 space-y-3">
        <div>
          <span class="block text-[11px] font-bold uppercase tracking-wider text-[#1B3B2B]">Valid Government ID Verification *</span>
          <p class="text-[11px] text-stone-500">Front ID must clearly show your <strong>face, full name, and birthday</strong> matching your details above.</p>
        </div>

        <div class="grid grid-cols-2 gap-2.5">
          <div>
            <label class="block text-[10px] font-bold uppercase text-stone-600 mb-1">ID Front (With Face) *</label>
            <input type="file" name="id_front" id="regIdFront" accept="image/jpeg,image/png,image/webp" required
                   class="w-full text-[11px] border border-stone-300 rounded-xl p-1.5 bg-stone-50">
            <img id="regIdFrontPrev" src="" alt="Front Preview" class="hidden mt-1.5 h-20 w-full object-cover rounded-lg border">
          </div>
          <div>
            <label class="block text-[10px] font-bold uppercase text-stone-600 mb-1">ID Back *</label>
            <input type="file" name="id_back" id="regIdBack" accept="image/jpeg,image/png,image/webp" required
                   class="w-full text-[11px] border border-stone-300 rounded-xl p-1.5 bg-stone-50">
            <img id="regIdBackPrev" src="" alt="Back Preview" class="hidden mt-1.5 h-20 w-full object-cover rounded-lg border">
          </div>
        </div>

        <div id="regIdVerifyStatus" class="hidden p-2.5 rounded-xl border text-[11px] leading-relaxed"></div>
      </div>

      <input type="hidden" name="id_verified_token" id="regIdVerifiedToken" value="">
      <input type="hidden" name="id_ocr_text" id="regIdOcrText" value="">

      <div class="p-3.5 rounded-2xl bg-white border border-stone-300 space-y-3">
        <div>
          <span class="block text-[11px] font-bold uppercase tracking-wider text-[#1B3B2B]">Valid Government ID Verification *</span>
          <p class="text-[11px] text-stone-500">Front ID must clearly show your <strong>face, full name, and birthday</strong> matching your details above.</p>
        </div>

        <div class="grid grid-cols-2 gap-2.5">
          <div>
            <label class="block text-[10px] font-bold uppercase text-stone-600 mb-1">ID Front (With Face) *</label>
            <input type="file" name="id_front" id="regIdFront" accept="image/jpeg,image/png,image/webp" required
                   class="w-full text-[11px] border border-stone-300 rounded-xl p-1.5 bg-stone-50">
            <img id="regIdFrontPrev" src="" alt="Front Preview" class="hidden mt-1.5 h-20 w-full object-cover rounded-lg border">
          </div>
          <div>
            <label class="block text-[10px] font-bold uppercase text-stone-600 mb-1">ID Back *</label>
            <input type="file" name="id_back" id="regIdBack" accept="image/jpeg,image/png,image/webp" required
                   class="w-full text-[11px] border border-stone-300 rounded-xl p-1.5 bg-stone-50">
            <img id="regIdBackPrev" src="" alt="Back Preview" class="hidden mt-1.5 h-20 w-full object-cover rounded-lg border">
          </div>
        </div>

        <div id="regIdVerifyStatus" class="hidden p-2.5 rounded-xl border text-[11px] leading-relaxed"></div>
      </div>

     <input type="hidden" name="id_verified_token" id="regIdVerifiedToken" value="">
      <input type="hidden" name="id_ocr_text" id="regIdOcrText" value="">

      <div class="p-3.5 rounded-2xl bg-white border border-stone-300 space-y-3">
        <div>
          <span class="block text-[11px] font-bold uppercase tracking-wider text-[#1B3B2B]">Valid Government ID Verification *</span>
          <p class="text-[11px] text-stone-500">Front ID must clearly show your <strong>face, full name, and birthday</strong> matching your details above.</p>
        </div>

        <div class="grid grid-cols-2 gap-2.5">
          <div>
            <label class="block text-[10px] font-bold uppercase text-stone-600 mb-1">ID Front (With Face) *</label>
            <input type="file" name="id_front" id="regIdFront" accept="image/jpeg,image/png,image/webp" required
                   class="w-full text-[11px] border border-stone-300 rounded-xl p-1.5 bg-stone-50">
            <img id="regIdFrontPrev" src="" alt="Front Preview" class="hidden mt-1.5 h-20 w-full object-cover rounded-lg border">
          </div>
          <div>
            <label class="block text-[10px] font-bold uppercase text-stone-600 mb-1">ID Back *</label>
            <input type="file" name="id_back" id="regIdBack" accept="image/jpeg,image/png,image/webp" required
                   class="w-full text-[11px] border border-stone-300 rounded-xl p-1.5 bg-stone-50">
            <img id="regIdBackPrev" src="" alt="Back Preview" class="hidden mt-1.5 h-20 w-full object-cover rounded-lg border">
          </div>
        </div>

        <div id="regIdVerifyStatus" class="hidden p-2.5 rounded-xl border text-[11px] leading-relaxed"></div>
      </div>

      <button type="submit" id="regSubmitBtn"
              class="w-full bg-[#1B3B2B] text-[#C5A059] font-bold py-3 rounded-xl hover:bg-[#27523c] transition disabled:opacity-50 disabled:cursor-not-allowed">
        Create Account
      </button>
    </form>

    <div class="mt-5 text-center text-sm space-y-1">
      <p>Already have an account? <a href="guest_login.php" class="text-[#1B3B2B] font-bold underline">Guest Login</a></p>
      <p><a href="index.php" class="text-stone-500 text-xs underline">← Back to Public Home</a></p>
    </div>
  </div>

  <script>
    const maxAdultDob = <?= json_encode($max_adult_dob) ?>;

    function toggleGuestPwd(inputId, iconId) {
      const input = document.getElementById(inputId);
      const icon  = document.getElementById(iconId);
      if (input.type === 'password') {
        input.type = 'text';
        icon.innerHTML = `<path stroke-linecap="round" stroke-linejoin="round" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 5.411m0 0L21 21"/>`;
      } else {
        input.type = 'password';
        icon.innerHTML = `<path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>`;
      }
    }

    function calculateAge(dobStr) {
      if (!dobStr) return null;
      const parts = dobStr.split('-').map(Number);
      if (parts.length !== 3) return null;
      const today = new Date();
      let age = today.getFullYear() - parts[0];
      const m = (today.getMonth() + 1) - parts[1];
      if (m < 0 || (m === 0 && today.getDate() < parts[2])) age--;
      return age;
    }

    const dobInput     = document.getElementById('regBirthday');
    const dobErrorText = document.getElementById('dobErrorText');
    const submitBtn    = document.getElementById('regSubmitBtn');

    function validateDobField() {
      const val = dobInput.value;
      const age = calculateAge(val);
      if (age === null) {
        dobErrorText.classList.add('hidden');
        dobInput.classList.remove('border-rose-400');
        submitBtn.disabled = false;
        return true;
      }

      if (val > maxAdultDob || age < 18) {
        dobErrorText.classList.remove('hidden');
        dobInput.classList.add('border-rose-400');
        submitBtn.disabled = true;
        return false;
      } else {
        dobErrorText.classList.add('hidden');
        dobInput.classList.remove('border-rose-400');
        submitBtn.disabled = false;
        return true;
      }
    }

    dobInput.addEventListener('input', validateDobField);
    dobInput.addEventListener('change', validateDobField);
    if (dobInput.value) validateDobField();

    const fullNameInput = document.getElementById('regFullName');
    fullNameInput.addEventListener('input', function () {
      this.value = this.value.replace(/[^A-Za-z\s.\-']/g, '');
    });

    const emailInput = document.getElementById('regEmail');
    const emailHint  = document.getElementById('emailHint');
    emailInput.addEventListener('input', function () {
      let cleaned = this.value.toLowerCase().replace(/[^a-z0-9@._%+\-]/g, '');
      const parts = cleaned.split('@');
      if (parts.length > 2) cleaned = parts[0] + '@' + parts.slice(1).join('');
      this.value = cleaned;

      if (cleaned.endsWith('@bellavista.com')) {
        emailHint.textContent = 'Reserved domain (@bellavista.com) cannot be used.';
        emailHint.classList.remove('hidden');
      } else {
        emailHint.classList.add('hidden');
      }
    });

    const phoneInput = document.getElementById('regPhone');
    phoneInput.addEventListener('input', function () {
      let digits = this.value.replace(/\D/g, '');
      if (!digits.startsWith('09')) {
        digits = '09' + digits.replace(/^0+/, '').replace(/^9/, '');
      }
      this.value = digits.slice(0, 11);
    });

    const pwdInput     = document.getElementById('regPassword');
    const confirmInput = document.getElementById('regConfirmPassword');
    const confirmHint  = document.getElementById('confirmHint');
    const strengthBox  = document.getElementById('regStrengthBox');

    pwdInput.addEventListener('focus', () => strengthBox.classList.remove('hidden'));

    function setPill(id, valid) {
      const el = document.getElementById(id);
      el.className = valid
        ? 'px-2 py-0.5 rounded-md bg-emerald-100 text-emerald-800 font-semibold border border-emerald-300'
        : 'px-2 py-0.5 rounded-md bg-stone-200/70 text-stone-600';
    }

    function checkPasswordMatch() {
      if (!confirmInput.value) {
        confirmHint.classList.add('hidden');
        return;
      }
      confirmHint.classList.remove('hidden');
      if (pwdInput.value === confirmInput.value) {
        confirmHint.textContent = '✓ Matched';
        confirmHint.className = 'text-[11px] font-semibold text-emerald-700';
      } else {
        confirmHint.textContent = 'Does not match';
        confirmHint.className = 'text-[11px] font-semibold text-rose-600';
      }
    }

    pwdInput.addEventListener('input', function () {
      strengthBox.classList.remove('hidden');
      const v = this.value;
      const checks = [v.length >= 8, /[A-Z]/.test(v), /[a-z]/.test(v), /[0-9]/.test(v)];
      setPill('ruleLen', checks[0]);
      setPill('ruleUpper', checks[1]);
      setPill('ruleLower', checks[2]);
      setPill('ruleNum', checks[3]);

      const score = checks.filter(Boolean).length;
      const colors = ['bg-rose-400', 'bg-amber-400', 'bg-lime-500', 'bg-emerald-600'];
      for (let i = 1; i <= 4; i++) {
        document.getElementById('sBar' + i).className = 'h-1 rounded-full transition-colors ' + (i <= score ? colors[score - 1] : 'bg-stone-200');
      }
      checkPasswordMatch();
    });

    confirmInput.addEventListener('input', checkPasswordMatch);

    document.getElementById('guestRegisterForm').addEventListener('submit', function (e) {
      const name  = fullNameInput.value.trim();
      const email = emailInput.value.trim();
      const phone = phoneInput.value.trim();
      const pwd   = pwdInput.value;
      const conf  = confirmInput.value;

      if (!validateDobField() || !dobInput.value) {
        e.preventDefault();
        dobInput.focus();
      } else if (name.length < 2 || /[0-9]/.test(name)) {
        e.preventDefault();
        fullNameInput.focus();
      } else if (!/^[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}$/.test(email) || email.endsWith('@bellavista.com')) {
        e.preventDefault();
        emailInput.focus();
      } else if (!/^09[0-9]{9}$/.test(phone)) {
        e.preventDefault();
        phoneInput.focus();
      } else if (pwd.length < 8 || !/[A-Z]/.test(pwd) || !/[a-z]/.test(pwd) || !/[0-9]/.test(pwd)) {
        e.preventDefault();
        strengthBox.classList.remove('hidden');
        pwdInput.focus();
      } else if (pwd !== conf) {
        e.preventDefault();
        confirmInput.focus();
      }
    });
  </script>

  <script defer src="https://cdn.jsdelivr.net/npm/face-api.js@0.22.2/dist/face-api.min.js"></script>
  <script defer src="https://cdn.jsdelivr.net/npm/tesseract.js@5/dist/tesseract.min.js"></script>
  <script defer src="assets/js/id_verifier.js"></script>
  <script>
    window.addEventListener('DOMContentLoaded', () => {
      if (window.attachGuestIdVerifier) {
        attachGuestIdVerifier({
          formId: 'guestRegisterForm',
          nameInputId: 'regFullName',
          dobInputId: 'regBirthday',
          frontInputId: 'regIdFront',
          backInputId: 'regIdBack',
          statusBoxId: 'regIdVerifyStatus',
          tokenInputId: 'regIdVerifiedToken',
          ocrInputId: 'regIdOcrText',
          submitBtnId: 'regSubmitBtn',
          frontPreviewId: 'regIdFrontPrev',
          backPreviewId: 'regIdBackPrev'
        });
      }
    });
  </script>
</body>
</html>