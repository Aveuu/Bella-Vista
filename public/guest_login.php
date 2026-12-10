<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require '../config/db.php';
require_once '../config/vault_helper.php';

$redirect = $_GET['redirect'] ?? $_POST['redirect'] ?? '';
$target   = ($redirect === 'booking')
    ? '/bella_vista/public/index.php#booking'
    : '/bella_vista/public/index.php';

if (!empty($_SESSION['guest_email'])) {
    header("Location: " . $target);
    exit;
}

$error = '';
$mode  = $_POST['mode'] ?? 'login';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($mode === 'register') {
        $full_name = trim($_POST['full_name'] ?? '');
        $phone     = preg_replace('/\D/', '', $_POST['phone'] ?? '');
        $email     = trim($_POST['email'] ?? '');
        $password  = $_POST['password'] ?? '';

        if (!$full_name || !$phone || !$email || strlen($password) < 4) {
            $error = "Please enter your full name, mobile number, email, and a password (at least 4 characters).";
        } elseif (!preg_match('/^09[0-9]{9}$/', $phone)) {
            $error = "Mobile number must be 11 digits starting with 09 (e.g. 09171234567).";
        } else {
            $check = $pdo->prepare("SELECT user_id FROM users WHERE email = ? LIMIT 1");
            $check->execute([$email]);

            if ($check->fetch()) {
                $error = "That email is already registered. Please switch to the Login tab.";
            } else {
                $hash     = password_hash($password, PASSWORD_DEFAULT);
                $vaultEnc = bvEncryptVaultPassword($password);

                $guestId = createRoleUser($pdo, 'guest', [
                    'full_name' => $full_name,
                    'phone' => $phone,
                    'email' => $email,
                    'password' => $hash,
                    'password_vault' => $vaultEnc
                ]);

                $_SESSION['guest_id']    = $guestId;
                $_SESSION['guest_name']  = $full_name;
                $_SESSION['guest_email'] = $email;

                header("Location: " . $target);
                exit;
            }
        }
    } else {
        $email    = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';

        if (!$email || !$password) {
            $error = "Please enter both your email and password.";
        } else {
            $stmt = $pdo->prepare("SELECT user_id, full_name, email, role, password AS pw, password_vault FROM users WHERE email = ? AND role = 'guest' LIMIT 1");
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            if (!$user) {
                $error = "No account found for {$email}. Please click 'Register Account' to create one.";
            } elseif (!password_verify($password, $user['pw']) && $password !== $user['pw']) {
                $error = "Incorrect password. Please try again.";
            } else {
                if (empty($user['password_vault'])) {
                    updateRoleUser($pdo, (int)$user['user_id'], [
                        'password_vault' => bvEncryptVaultPassword($password)
                    ]);
                }

                $_SESSION['guest_id']    = $user['user_id'];
                $_SESSION['guest_name']  = $user['full_name'];
                $_SESSION['guest_email'] = $user['email'];

                header("Location: " . $target);
                exit;
            }
        }
    }
}

ob_start();
include __DIR__ . '/index.php';
$homepage_html = ob_get_clean();

$floating_modal = '
<style>
  #floatingGuestLogin input.bv-modal-input {
    background-color: #FFFFFF !important;
    color: #261C24 !important;
    -webkit-text-fill-color: #261C24 !important;
    caret-color: #66315D !important;
  }
  #floatingGuestLogin input.bv-modal-input::placeholder {
    color: #8E8385 !important;
    -webkit-text-fill-color: #8E8385 !important;
    opacity: 1 !important;
  }
  #floatingGuestLogin input.bv-modal-input:-webkit-autofill,
  #floatingGuestLogin input.bv-modal-input:-webkit-autofill:focus {
    -webkit-box-shadow: 0 0 0 1000px #FFFFFF inset !important;
    -webkit-text-fill-color: #261C24 !important;
  }
</style>

<div id="floatingGuestLogin" class="fixed inset-0 z-[999] flex items-center justify-center bg-[#1E0733]/75 backdrop-blur-sm p-4">
  <div class="relative w-full max-w-md bg-[#FAF7F9] text-[#261C24] rounded-3xl shadow-2xl border border-[#CA9BF7]/40 overflow-hidden">
    <!-- Close (X) returns to index.php -->
    <a href="/bella_vista/public/index.php" title="Close"
       class="absolute top-4 right-4 w-8 h-8 rounded-full bg-white/10 hover:bg-white/20 flex items-center justify-center text-white/80 hover:text-white text-sm font-bold transition">
      ✕
    </a>

    <!-- Royal Plum & Gold Header -->
    <div class="bg-gradient-to-r from-[#1E0733] via-[#4D1C35] to-[#66315D] text-white px-8 py-6 text-center border-b border-white/10">
      <span class="text-[11px] uppercase tracking-[0.26em] text-[#E2BE72] font-semibold">Bella Vista Guest Access</span>
      <h2 class="font-serif text-3xl font-bold mt-1">Login or <span class="italic font-medium text-[#E2BE72]">Register</span></h2>
      <p class="text-xs text-white/80 mt-1">Sign in or create a guest account to complete your reservation.</p>
    </div>

    <!-- Login / Register Tabs -->
    <div class="grid grid-cols-2 border-b border-[#8E8385]/20 text-xs uppercase tracking-wider font-bold bg-[#F3EBF1]">
      <button type="button" id="tab-login" onclick="switchTab(\'login\')"
              class="py-3.5 text-center border-b-2 border-[#66315D] text-[#66315D] bg-white transition">
        Login
      </button>
      <button type="button" id="tab-register" onclick="switchTab(\'register\')"
              class="py-3.5 text-center border-b-2 border-transparent text-[#8E8385] hover:text-[#66315D] transition">
        Register Account
      </button>
    </div>

    <div class="p-7 sm:p-8 bg-white">
      ' . ($error ? '<div class="bg-rose-50 border border-rose-300 text-rose-700 px-4 py-3 rounded-2xl text-xs font-semibold mb-4">' . htmlspecialchars($error) . '</div>' : '') . '

      <!-- LOGIN FORM -->
      <form id="form-login" method="POST" action="guest_login.php" autocomplete="off" class="space-y-4 text-sm">
        <input type="hidden" name="mode" value="login">
        <input type="hidden" name="redirect" value="' . htmlspecialchars($redirect) . '">

        <div>
          <label class="block text-[11px] font-bold uppercase tracking-wider text-[#5E5258] mb-1">Email Address *</label>
          <input type="email" name="email" required autocomplete="off"
                 value="' . htmlspecialchars($_POST['email'] ?? '') . '"
                 placeholder="juan@email.com"
                 class="bv-modal-input w-full border border-[#8E8385]/35 focus:border-[#66315D] focus:outline-none rounded-xl px-3.5 py-2.5">
        </div>

        <div>
          <label class="block text-[11px] font-bold uppercase tracking-wider text-[#5E5258] mb-1">Password *</label>
          <div class="relative">
            <input type="password" name="password" id="loginPasswordField" required autocomplete="new-password" placeholder="Enter your password"
                   class="bv-modal-input w-full border border-[#8E8385]/35 focus:border-[#66315D] focus:outline-none rounded-xl px-3.5 py-2.5 pr-11">
            <button type="button" onclick="toggleGuestPwd(\'loginPasswordField\', \'loginEyeIcon\')"
                    aria-label="Toggle Password"
                    class="absolute inset-y-0 right-0 px-3.5 flex items-center text-[#8E8385] hover:text-[#66315D] transition">
              <svg id="loginEyeIcon" class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
              </svg>
            </button>
          </div>
        </div>

        <button type="submit"
                class="w-full bg-gradient-to-r from-[#CA9BF7] to-[#E2BE72] hover:opacity-95 text-[#1E0733] font-extrabold py-3 rounded-full shadow-md uppercase tracking-wider text-xs transition">
          Sign In to Account
        </button>
      </form>

      <!-- REGISTER FORM -->
      <form id="form-register" method="POST" action="guest_login.php" autocomplete="off" class="space-y-3.5 text-sm hidden">
        <input type="hidden" name="mode" value="register">
        <input type="hidden" name="redirect" value="' . htmlspecialchars($redirect) . '">

        <div>
          <label class="block text-[11px] font-bold uppercase tracking-wider text-[#5E5258] mb-1">Full Name *</label>
          <input type="text" name="full_name" required
                 value="' . htmlspecialchars($_POST['full_name'] ?? '') . '"
                 placeholder="Juan Dela Cruz"
                 class="bv-modal-input w-full border border-[#8E8385]/35 focus:border-[#66315D] focus:outline-none rounded-xl px-3.5 py-2.5">
        </div>

        <div>
          <label class="block text-[11px] font-bold uppercase tracking-wider text-[#5E5258] mb-1">Phone Number *</label>
          <input type="tel" name="phone" required maxlength="11" pattern="09[0-9]{9}"
                 value="' . htmlspecialchars($_POST['phone'] ?? '') . '"
                 placeholder="09171234567"
                 class="bv-modal-input w-full border border-[#8E8385]/35 focus:border-[#66315D] focus:outline-none rounded-xl px-3.5 py-2.5">
        </div>

        <div>
          <label class="block text-[11px] font-bold uppercase tracking-wider text-[#5E5258] mb-1">Email Address *</label>
          <input type="email" name="email" required autocomplete="off"
                 value="' . htmlspecialchars($_POST['email'] ?? '') . '"
                 placeholder="juan@email.com"
                 class="bv-modal-input w-full border border-[#8E8385]/35 focus:border-[#66315D] focus:outline-none rounded-xl px-3.5 py-2.5">
        </div>

        <div>
          <label class="block text-[11px] font-bold uppercase tracking-wider text-[#5E5258] mb-1">Create Password *</label>
          <div class="relative">
            <input type="password" name="password" id="regPasswordField" required minlength="4" autocomplete="new-password" placeholder="At least 4 characters"
                   class="bv-modal-input w-full border border-[#8E8385]/35 focus:border-[#66315D] focus:outline-none rounded-xl px-3.5 py-2.5 pr-11">
            <button type="button" onclick="toggleGuestPwd(\'regPasswordField\', \'regEyeIcon\')"
                    aria-label="Toggle Password"
                    class="absolute inset-y-0 right-0 px-3.5 flex items-center text-[#8E8385] hover:text-[#66315D] transition">
              <svg id="regEyeIcon" class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
                <path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
              </svg>
            </button>
          </div>
        </div>

        <button type="submit"
                class="w-full bg-gradient-to-r from-[#1E0733] via-[#4D1C35] to-[#66315D] hover:opacity-95 text-[#E2BE72] font-extrabold py-3 rounded-full shadow-md uppercase tracking-wider text-xs transition">
          Create Guest Account
        </button>
      </form>
    </div>
  </div>
</div>

<script>
function toggleGuestPwd(inputId, svgId) {
  const input = document.getElementById(inputId);
  const svg   = document.getElementById(svgId);
  if (!input || !svg) return;

  if (input.type === "password") {
    input.type = "text";
    svg.innerHTML = `<path stroke-linecap="round" stroke-linejoin="round" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 5.411m0 0L21 21"/>`;
  } else {
    input.type = "password";
    svg.innerHTML = `<path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>`;
  }
}

function switchTab(tab) {
  const isLogin = tab === "login";
  document.getElementById("form-login").classList.toggle("hidden", !isLogin);
  document.getElementById("form-register").classList.toggle("hidden", isLogin);

  document.getElementById("tab-login").className = isLogin
    ? "py-3.5 text-center border-b-2 border-[#66315D] text-[#66315D] bg-white transition"
    : "py-3.5 text-center border-b-2 border-transparent text-[#8E8385] hover:text-[#66315D] transition";

  document.getElementById("tab-register").className = !isLogin
    ? "py-3.5 text-center border-b-2 border-[#66315D] text-[#66315D] bg-white transition"
    : "py-3.5 text-center border-b-2 border-transparent text-[#8E8385] hover:text-[#66315D] transition";
}

document.getElementById("floatingGuestLogin").addEventListener("click", function(e) {
  if (e.target === this) window.location.href = "/bella_vista/public/index.php";
});
' . ($mode === 'register' ? 'switchTab("register");' : '') . '
</script>
';

echo str_replace('</body>', $floating_modal . '</body>', $homepage_html);