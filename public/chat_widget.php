<?php
// Ensure session is active if included on public or member pages
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$cw_guest_name  = $_SESSION['guest_name'] ?? '';
$cw_guest_email = $_SESSION['guest_email'] ?? '';
$cw_is_logged   = !empty($cw_guest_email);
?>

<!-- BELLA VISTA LUXURY CONCIERGE WIDGET -->
<div id="bvChatWidgetRoot" class="fixed bottom-6 right-6 z-[80] font-sans">
  <!-- Floating Concierge Trigger Button -->
  <button type="button" id="bvChatToggleBtn" onclick="toggleBvChat()"
          aria-label="Open Bella Vista Concierge Chat"
          class="group flex items-center gap-3 bg-gradient-to-r from-[#1E0733] via-[#4D1C35] to-[#66315D] text-white pl-4 pr-5 py-3.5 rounded-full shadow-2xl border border-[#C5A059]/60 hover:scale-[1.03] transition-all duration-300">
    <span class="relative flex h-3 w-3">
      <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-[#E2BE72] opacity-75"></span>
      <span class="relative inline-flex rounded-full h-3 w-3 bg-[#E2BE72]"></span>
    </span>
    <span class="text-xs font-bold uppercase tracking-[0.2em] text-white">Concierge</span>
    <svg id="bvChatIconOpen" class="w-4 h-4 text-[#E2BE72] transition-transform duration-300" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24">
      <path stroke-linecap="round" stroke-linejoin="round" d="M8 10h.01M12 10h.01M16 10h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z"/>
    </svg>
  </button>

  <!-- Concierge Chat Window -->
  <div id="bvChatPanel"
       style="background-color: var(--bg-card, #FFFFFF); border-color: var(--border-subtle, rgba(197, 160, 89, 0.35)); color: var(--text-primary, #261C24);"
       class="hidden fixed bottom-24 right-4 sm:right-6 w-[calc(100vw-2rem)] sm:w-[390px] rounded-3xl border shadow-2xl overflow-hidden flex flex-col transition-all duration-300">

    <!-- Luxury Header -->
    <div class="bg-gradient-to-r from-[#1E0733] via-[#4D1C35] to-[#66315D] px-5 py-4 text-white flex items-center justify-between border-b border-[#C5A059]/40">
      <div class="flex items-center gap-3">
        <div class="w-9 h-9 rounded-full border border-[#C5A059]/80 bg-white/10 flex items-center justify-center">
          <span class="font-serif font-bold text-sm text-[#E2BE72]">BV</span>
        </div>
        <div>
          <h4 class="font-serif text-lg font-bold tracking-wide leading-none text-white">Bella Vista Concierge</h4>
          <p class="text-[10px] uppercase tracking-[0.22em] text-[#CA9BF7] mt-1 flex items-center gap-1.5">
            <span class="w-1.5 h-1.5 rounded-full bg-emerald-400"></span>
            Live Guest Support
          </p>
        </div>
      </div>
      <button type="button" onclick="toggleBvChat()"
              class="w-8 h-8 rounded-full bg-white/10 hover:bg-white/20 flex items-center justify-center text-xs text-white transition">
        ✕
      </button>
    </div>

    <!-- Messages Feed -->
    <div id="bvChatMessages"
         style="background-color: var(--bg-primary, #FAF7F9);"
         class="p-4 h-80 overflow-y-auto space-y-3 text-xs leading-relaxed">
      <div style="background-color: var(--bg-card, #FFFFFF); border-color: var(--border-subtle, rgba(142,131,133,0.22));"
           class="border rounded-2xl rounded-tl-sm p-3.5 shadow-sm max-w-[88%]">
        <p class="font-bold text-[#C5A059] text-[10px] uppercase tracking-widest mb-1">Bella Vista Concierge</p>
        <p>
          Welcome<?= $cw_is_logged ? ', <strong>' . htmlspecialchars($cw_guest_name) . '</strong>' : '' ?>! How may we assist with your suite reservation, VIP Jacuzzi upgrade, or Grand Event Hall inquiry today?
        </p>
      </div>
    </div>

    <!-- Quick Inquiry Prompts -->
    <div style="background-color: var(--bg-secondary, #F3EBF1); border-color: var(--border-subtle, rgba(142,131,133,0.22));"
         class="px-3.5 py-2.5 border-t flex gap-1.5 overflow-x-auto">
      <button type="button" onclick="sendQuickBvInquiry('What are your room rates and capacities?')"
              class="shrink-0 px-3 py-1 rounded-full text-[11px] font-semibold bg-[#66315D]/15 text-[#66315D] dark:text-[#CA9BF7] hover:bg-[#66315D] hover:text-white transition">
        Suite Rates
      </button>
      <button type="button" onclick="sendQuickBvInquiry('What time is check-in and check-out?')"
              class="shrink-0 px-3 py-1 rounded-full text-[11px] font-semibold bg-[#66315D]/15 text-[#66315D] dark:text-[#CA9BF7] hover:bg-[#66315D] hover:text-white transition">
        Check-In Hours
      </button>
      <button type="button" onclick="sendQuickBvInquiry('How do I book the VIP Jacuzzi Suite?')"
              class="shrink-0 px-3 py-1 rounded-full text-[11px] font-semibold bg-[#C5A059]/20 text-[#9c7832] dark:text-[#E2BE72] hover:bg-[#C5A059] hover:text-[#1E0733] transition">
        VIP Jacuzzi
      </button>
      <button type="button" onclick="sendQuickBvInquiry('Tell me about the Grand Event Hall package.')"
              class="shrink-0 px-3 py-1 rounded-full text-[11px] font-semibold bg-[#66315D]/15 text-[#66315D] dark:text-[#CA9BF7] hover:bg-[#66315D] hover:text-white transition">
        Event Hall
      </button>
    </div>

    <!-- Message Input Form -->
    <form id="bvChatForm" onsubmit="submitBvChat(event)"
          style="background-color: var(--bg-card, #FFFFFF); border-color: var(--border-subtle, rgba(142,131,133,0.22));"
          class="p-3 border-t flex items-center gap-2">
      <input type="text" id="bvChatInput" required autocomplete="off"
             placeholder="Ask our concierge anything..."
             style="background-color: var(--bg-primary, #FAF7F9); border-color: var(--border-subtle, rgba(142,131,133,0.25)); color: var(--text-primary, #261C24);"
             class="flex-1 border rounded-xl px-3.5 py-2.5 text-xs focus:outline-none focus:border-[#C5A059]">
      <button type="submit"
              class="bg-gradient-to-r from-[#66315D] to-[#4D1C35] hover:opacity-95 text-white px-4 py-2.5 rounded-xl text-xs font-bold uppercase tracking-wider shadow transition">
        Send
      </button>
    </form>
  </div>
</div>

<script>
let bvChatOpen = false;
let bvChatLoaded = false;

function toggleBvChat() {
  const panel = document.getElementById('bvChatPanel');
  bvChatOpen = !bvChatOpen;
  if (bvChatOpen) {
    panel.classList.remove('hidden');
    if (!bvChatLoaded) {
      loadBvChatHistory();
      bvChatLoaded = true;
    }
    setTimeout(() => document.getElementById('bvChatInput')?.focus(), 100);
  } else {
    panel.classList.add('hidden');
  }
}

function appendBvBubble(sender, text, isUser = false, timestamp = '') {
  const box = document.getElementById('bvChatMessages');
  if (!box) return;

  const wrapper = document.createElement('div');
  wrapper.className = isUser ? 'flex justify-end' : 'flex justify-start';

  if (isUser) {
    wrapper.innerHTML = `
      <div class="bg-gradient-to-r from-[#66315D] to-[#4D1C35] text-white rounded-2xl rounded-tr-sm px-3.5 py-2.5 shadow-sm max-w-[85%]">
        <p>${escapeBvHtml(text)}</p>
        ${timestamp ? `<span class="block text-[9px] text-white/65 mt-1 text-right">${escapeBvHtml(timestamp)}</span>` : ''}
      </div>
    `;
  } else {
    wrapper.innerHTML = `
      <div style="background-color: var(--bg-card, #FFFFFF); border-color: var(--border-subtle, rgba(142,131,133,0.22));"
           class="border rounded-2xl rounded-tl-sm px-3.5 py-2.5 shadow-sm max-w-[88%]">
        <p class="font-bold text-[#C5A059] text-[10px] uppercase tracking-widest mb-1">${escapeBvHtml(sender)}</p>
        <p>${escapeBvHtml(text)}</p>
        ${timestamp ? `<span style="color: var(--text-muted, #8E8385);" class="block text-[9px] mt-1">${escapeBvHtml(timestamp)}</span>` : ''}
      </div>
    `;
  }

  box.appendChild(wrapper);
  box.scrollTop = box.scrollHeight;
}

function escapeBvHtml(str) {
  const div = document.createElement('div');
  div.textContent = str ?? '';
  return div.innerHTML;
}

function getInstantConciergeReply(msg) {
  const q = msg.toLowerCase();
  if (q.includes('rate') || q.includes('price') || q.includes('room')) {
    return 'Standard Rooms (A, B, C) are ₱3,500/night (2–3 pax, +₱1,000 for 3rd guest). Family Rooms (FR1–FR3) are ₱6,000/night (up to 5 pax). Grand Event Hall is ₱15,000/night (up to 30 pax, +₱500/extra guest up to 40 pax).';
  }
  if (q.includes('check-in') || q.includes('check in') || q.includes('check-out') || q.includes('hour')) {
    return 'Bella Vista operates Monday through Sunday. Standard Check-In is at 2:00 PM and Check-Out is at 12:00 NN. Quiet hours begin at 10:00 PM.';
  }
  if (q.includes('vip') || q.includes('jacuzzi')) {
    return 'Our VIP 1 & VIP 2 Suites feature private hydro-massage Jacuzzis and panoramic arched windows. You may request a VIP upgrade directly via our Concierge / Contact Manager page.';
  }
  if (q.includes('event') || q.includes('hall') || q.includes('ballroom')) {
    return 'The Bella Vista Grand Event Hall is ₱15,000/night for up to 30 guests (+₱500 per extra guest up to 40 pax) and includes crystal chandeliers and access to our scenic foothills ambiance.';
  }
  return null;
}

async function loadBvChatHistory() {
  try {
    const res = await fetch('/bella_vista/public/realtime_api.php?action=get_messages');
    if (!res.ok) return;
    const data = await res.json();
    if (Array.isArray(data.messages) && data.messages.length > 0) {
      data.messages.forEach(m => {
        const isGuest = (m.sender_role === 'guest' || m.is_guest == 1);
        appendBvBubble(
          isGuest ? 'You' : (m.sender_name || 'Bella Vista Concierge'),
          m.message || m.body || '',
          isGuest,
          m.created_at || ''
        );
      });
    }
  } catch (e) {
    // Silent fallback if endpoint uses a different action name
  }
}

function sendQuickBvInquiry(text) {
  const input = document.getElementById('bvChatInput');
  if (!input) return;
  input.value = text;
  document.getElementById('bvChatForm').dispatchEvent(new Event('submit', { cancelable: true }));
}

async function submitBvChat(e) {
  e.preventDefault();
  const input = document.getElementById('bvChatInput');
  const message = input.value.trim();
  if (!message) return;

  input.value = '';
  appendBvBubble('You', message, true, 'Just now');

  // Instant smart concierge answer if applicable
  const instantReply = getInstantConciergeReply(message);
  if (instantReply) {
    setTimeout(() => {
      appendBvBubble('Bella Vista Concierge', instantReply, false, 'Automated Concierge');
    }, 350);
  }

  // Forward message to realtime_api.php so management sees it live
  try {
    const body = new URLSearchParams({
      action: 'send_message',
      message: message
    });
    const res = await fetch('/bella_vista/public/realtime_api.php', {
      method: 'POST',
      body
    });
    const data = await res.json();
    if (data.reply && !instantReply) {
      appendBvBubble('Bella Vista Concierge', data.reply, false, 'Just now');
    } else if (!instantReply) {
      setTimeout(() => {
        appendBvBubble(
          'Bella Vista Concierge',
          'Thank you! Your message has been forwarded to our Front Desk & Management team. You can also track replies in your Guest Dashboard or Contact Manager page.',
          false,
          'Front Desk'
        );
      }, 450);
    }
  } catch (err) {
    if (!instantReply) {
      appendBvBubble(
        'Bella Vista Concierge',
        'We received your inquiry! For immediate assistance, you may also reach us via the Contact Manager page.',
        false,
        'Concierge'
      );
    }
  }
}
</script>