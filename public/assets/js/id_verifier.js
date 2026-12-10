/**
 * Bella Vista Smart Guest ID Verifier (v5 - Rotated OCR + Word-Level Name Matching)
 */
(function () {
  const FACE_MODEL_URL = 'https://justadudewhohacks.github.io/face-api.js/models';
  let faceModelLoaded = false;

  async function ensureFaceModel() {
    if (faceModelLoaded) return true;
    if (typeof faceapi === 'undefined') return false;
    await faceapi.nets.tinyFaceDetector.loadFromUri(FACE_MODEL_URL);
    faceModelLoaded = true;
    return true;
  }

  function normalizeText(str) {
    return (str || '')
      .toUpperCase()
      .replace(/[^A-Z0-9\s]/g, ' ')
      .replace(/\s+/g, ' ')
      .trim();
  }

  function escapeHtml(str) {
    return String(str || '').replace(/[&<>"']/g, char => ({
      '&': '&amp;',
      '<': '&lt;',
      '>': '&gt;',
      '"': '&quot;',
      "'": '&#39;'
    })[char]);
  }

  function compactText(str) {
    return (str || '').toUpperCase().replace(/[^A-Z0-9]/g, '');
  }

  function ocrCanonical(str) {
    return compactText(str)
      .replace(/0/g, 'O')
      .replace(/1/g, 'I')
      .replace(/5/g, 'S')
      .replace(/8/g, 'B')
      .replace(/2/g, 'Z')
      .replace(/6/g, 'G')
      .replace(/4/g, 'A');
  }

  function levenshtein(a, b) {
    const m = a.length, n = b.length;
    if (!m) return n;
    if (!n) return m;
    const dp = Array.from({ length: m + 1 }, () => new Array(n + 1).fill(0));
    for (let i = 0; i <= m; i++) dp[i][0] = i;
    for (let j = 0; j <= n; j++) dp[0][j] = j;
    for (let i = 1; i <= m; i++) {
      for (let j = 1; j <= n; j++) {
        const cost = a[i - 1] === b[j - 1] ? 0 : 1;
        dp[i][j] = Math.min(dp[i - 1][j] + 1, dp[i][j - 1] + 1, dp[i - 1][j - 1] + cost);
      }
    }
    return dp[m][n];
  }

  function fuzzyFoundInStream(targetToken, ocrNorm) {
    const target = ocrCanonical(targetToken);
    if (!target || target.length < 2) return false;

    const words = normalizeText(ocrNorm).split(' ').filter(Boolean);
    if (!words.length) return false;

    const maxAllowedDist = target.length <= 3
      ? 0
      : target.length <= 5
        ? 1
        : Math.max(1, Math.floor(target.length * 0.25));

    for (let i = 0; i < words.length; i++) {
      let candidate = '';
      for (let wordCount = 1; wordCount <= 3 && i + wordCount <= words.length; wordCount++) {
        candidate += compactText(words[i + wordCount - 1]);
        if (
          candidate.length >= target.length - maxAllowedDist &&
          candidate.length <= target.length + maxAllowedDist &&
          levenshtein(target, ocrCanonical(candidate)) <= maxAllowedDist
        ) {
          return true;
        }
      }
    }
    return false;
  }

  function buildRotatedCanvas(imgEl, degrees) {
    const width = imgEl.naturalWidth || imgEl.width;
    const height = imgEl.naturalHeight || imgEl.height;
    const rotated = document.createElement('canvas');
    const sideways = Math.abs(degrees) === 90 || Math.abs(degrees) === 270;
    rotated.width = sideways ? height : width;
    rotated.height = sideways ? width : height;
    const ctx = rotated.getContext('2d');

    ctx.translate(rotated.width / 2, rotated.height / 2);
    ctx.rotate(degrees * Math.PI / 180);
    ctx.drawImage(imgEl, -width / 2, -height / 2, width, height);
    return rotated;
  }

  function buildNameRegionCanvas(rotatedImage) {
    const sourceWidth = rotatedImage.width;
    const sourceHeight = rotatedImage.height;
    const cropX = Math.round(sourceWidth * 0.30);
    const cropY = Math.round(sourceHeight * 0.20);
    const cropWidth = Math.round(sourceWidth * 0.42);
    const cropHeight = Math.round(sourceHeight * 0.58);
    const crop = document.createElement('canvas');
    crop.width = cropWidth;
    crop.height = cropHeight;
    crop.getContext('2d').drawImage(
      rotatedImage,
      cropX,
      cropY,
      cropWidth,
      cropHeight,
      0,
      0,
      cropWidth,
      cropHeight
    );
    return buildEnhancedCanvas(crop, 'gray');
  }

  function buildEnhancedCanvas(imgEl, mode = 'red') {
    const targetWidth = 2200;
    const sourceWidth = imgEl.naturalWidth || imgEl.width;
    const sourceHeight = imgEl.naturalHeight || imgEl.height;
    const scale = Math.min(3.5, Math.max(1.8, targetWidth / Math.max(1, sourceWidth)));
    const canvas = document.createElement('canvas');
    canvas.width = Math.round(sourceWidth * scale);
    canvas.height = Math.round(sourceHeight * scale);
    const ctx = canvas.getContext('2d');
    ctx.imageSmoothingEnabled = true;
    ctx.imageSmoothingQuality = 'high';
    ctx.drawImage(imgEl, 0, 0, canvas.width, canvas.height);

    const imgData = ctx.getImageData(0, 0, canvas.width, canvas.height);
    const d = imgData.data;

    for (let i = 0; i < d.length; i += 4) {
      let val;
      if (mode === 'red') {
        // Red channel stays bright on green/yellow card background, dark on black ink
        val = d[i];
      } else {
        val = 0.299 * d[i] + 0.587 * d[i + 1] + 0.114 * d[i + 2];
      }
      // Strong contrast stretch
      val = (val - 128) * 1.75 + 128;
      val = Math.min(255, Math.max(0, val));
      d[i] = d[i + 1] = d[i + 2] = val;
    }
    ctx.putImageData(imgData, 0, 0);
    return canvas;
  }

  function buildDobPatterns(isoDate) {
    if (!isoDate || !/^\d{4}-\d{2}-\d{2}$/.test(isoDate)) return [];
    const [yyyy, mm, dd] = isoDate.split('-');
    const mInt = parseInt(mm, 10);
    const dInt = parseInt(dd, 10);

    const monthsFull = [
      '', 'JANUARY', 'FEBRUARY', 'MARCH', 'APRIL', 'MAY', 'JUNE',
      'JULY', 'AUGUST', 'SEPTEMBER', 'OCTOBER', 'NOVEMBER', 'DECEMBER'
    ];
    const monthsShort = [
      '', 'JAN', 'FEB', 'MAR', 'APR', 'MAY', 'JUN',
      'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC'
    ];

    const mFull = monthsFull[mInt];
    const mShort = monthsShort[mInt];

    return [
      `${yyyy} ${mm} ${dd}`, `${yyyy} ${mInt} ${dInt}`,
      `${mm} ${dd} ${yyyy}`, `${mInt} ${dInt} ${yyyy}`,
      `${dd} ${mm} ${yyyy}`, `${dInt} ${mInt} ${yyyy}`,
      `${mFull} ${dd} ${yyyy}`, `${mFull} ${dInt} ${yyyy}`,
      `${mShort} ${dd} ${yyyy}`, `${mShort} ${dInt} ${yyyy}`,
      `${dd} ${mFull} ${yyyy}`, `${dInt} ${mFull} ${yyyy}`,
      `${dd} ${mShort} ${yyyy}`, `${dInt} ${mShort} ${yyyy}`,
      `${yyyy} ${mFull} ${dd}`, `${yyyy} ${mFull} ${dInt}`,
      `${yyyy} ${mShort} ${dd}`, `${yyyy} ${mShort} ${dInt}`,
      `${mm}${dd}${yyyy}`, `${yyyy}${mm}${dd}`,
      `${mFull}${dd}${yyyy}`, `${mShort}${dd}${yyyy}`
    ];
  }

  function matchSeparatedNameInOcr(firstName, lastName, ocrNorm) {
    const firstTokens = normalizeText(firstName).split(' ').filter(t => t.length >= 2);
    const lastTokens  = normalizeText(lastName).split(' ').filter(t => t.length >= 2);

    if (!firstTokens.length || !lastTokens.length) {
      return { ok: false, reason: 'Please enter both your First Name and Surname.' };
    }

    const lastOk  = lastTokens.every(tok => fuzzyFoundInStream(tok, ocrNorm));
    const firstOk = firstTokens.every(tok => fuzzyFoundInStream(tok, ocrNorm));

    if (!lastOk) {
      return {
        ok: false,
        reason: `Surname ("${escapeHtml(lastName)}") did not match the surname detected on your ID Front.`
      };
    }
    if (!firstOk) {
      return {
        ok: false,
        reason: `First Name ("${escapeHtml(firstName)}") did not match the given name detected on your ID Front.`
      };
    }
    return { ok: true };
  }

  function matchFullNameInOcr(fullName, ocrNorm) {
    const nameTokens = normalizeText(fullName).split(' ').filter(t => t.length >= 2);
    if (!nameTokens.length) {
      return { ok: false, reason: 'Please enter your full name.' };
    }

    if (!nameTokens.every(token => fuzzyFoundInStream(token, ocrNorm))) {
      return {
        ok: false,
        reason: `Full name ("${escapeHtml(fullName)}") did not match the name detected on your ID Front.`
      };
    }
    return { ok: true };
  }

  function matchDobInOcr(isoDob, ocrNorm) {
    const patterns = buildDobPatterns(isoDob);
    if (!patterns.length) {
      return { ok: false, reason: 'Please select your Date of Birth first.' };
    }
    const compactStream = compactText(ocrNorm);
    const found = patterns.some(p => ocrNorm.includes(p) || compactStream.includes(compactText(p)));
    if (!found) {
      return {
        ok: false,
        reason: `Date of Birth (${isoDob}) was not found or did not match the birthday on your ID Front.`
      };
    }
    return { ok: true };
  }

  function loadImageElement(file) {
    return new Promise((resolve, reject) => {
      const url = URL.createObjectURL(file);
      const img = new Image();
      img.onload = () => {
        URL.revokeObjectURL(url);
        resolve(img);
      };
      img.onerror = () => {
        URL.revokeObjectURL(url);
        reject(new Error('Unable to read image file.'));
      };
      img.src = url;
    });
  }

  window.attachGuestIdVerifier = function (cfg) {
    const form       = document.getElementById(cfg.formId);
    const firstInput = document.getElementById(cfg.firstNameInputId);
    const lastInput  = document.getElementById(cfg.lastNameInputId);
    const fullNameInput = document.getElementById(cfg.nameInputId);
    const dobInput   = document.getElementById(cfg.dobInputId);
    const frontInput = document.getElementById(cfg.frontInputId);
    const backInput  = document.getElementById(cfg.backInputId);
    const statusBox  = document.getElementById(cfg.statusBoxId);
    const tokenInput = document.getElementById(cfg.tokenInputId);
    const ocrInput   = document.getElementById(cfg.ocrInputId);
    const submitBtn  = document.getElementById(cfg.submitBtnId);
    const frontPrev  = document.getElementById(cfg.frontPreviewId);
    const backPrev   = document.getElementById(cfg.backPreviewId);

    if (!form || !frontInput || !backInput) return;

    let isVerified = false;
    let isScanning = false;
    let ocrWorker = null;

    function setStatus(type, html) {
      if (!statusBox) return;
      statusBox.classList.remove(
        'hidden',
        'bg-amber-50', 'border-amber-300', 'text-amber-800',
        'bg-rose-50', 'border-rose-300', 'text-rose-700',
        'bg-emerald-50', 'border-emerald-300', 'text-emerald-800'
      );
      if (type === 'loading') {
        statusBox.classList.add('bg-amber-50', 'border-amber-300', 'text-amber-800');
      } else if (type === 'error') {
        statusBox.classList.add('bg-rose-50', 'border-rose-300', 'text-rose-700');
      } else if (type === 'success') {
        statusBox.classList.add('bg-emerald-50', 'border-emerald-300', 'text-emerald-800');
      }
      statusBox.innerHTML = html;
    }

    function resetVerification() {
      isVerified = false;
      if (tokenInput) tokenInput.value = '';
    }

    frontInput.addEventListener('change', () => {
      resetVerification();
      const f = frontInput.files?.[0];
      if (f && frontPrev) {
        frontPrev.src = URL.createObjectURL(f);
        frontPrev.classList.remove('hidden');
      }
      if (f && backInput.files?.[0]) runIdVerification();
    });

    backInput.addEventListener('change', () => {
      resetVerification();
      const f = backInput.files?.[0];
      if (f && backPrev) {
        backPrev.src = URL.createObjectURL(f);
        backPrev.classList.remove('hidden');
      }
      if (f && frontInput.files?.[0]) runIdVerification();
    });

    [firstInput, lastInput, fullNameInput, dobInput].forEach(el => {
      el?.addEventListener('change', () => {
        if (frontInput.files?.[0] && backInput.files?.[0]) {
          resetVerification();
          runIdVerification();
        }
      });
    });

    async function runIdVerification() {
      if (isScanning) return false;
      resetVerification();

      const frontFile = frontInput.files?.[0];
      const backFile  = backInput.files?.[0];
      const firstName = (firstInput?.value || '').trim();
      const lastName  = (lastInput?.value || '').trim();
      const fullName  = (fullNameInput?.value || '').trim();
      const dob       = (dobInput?.value || '').trim();
      const hasSeparatedName = Boolean(firstName && lastName);
      const enteredName = hasSeparatedName ? `${firstName} ${lastName}` : fullName;

      if (!enteredName || !dob) {
        setStatus('error', '⚠️ Please enter your <strong>full name</strong> and <strong>Date of Birth</strong> first.');
        return false;
      }
      if (!frontFile || !backFile) {
        setStatus('error', '⚠️ Please upload both <strong>ID Front</strong> and <strong>ID Back</strong> photos.');
        return false;
      }

      isScanning = true;
      if (submitBtn) submitBtn.disabled = true;

      try {
        setStatus('loading', '⏳ <strong>Step 1/2:</strong> Scanning ID Front for a clear face photo...');

        const imgEl = await loadImageElement(frontFile);
        const modelReady = await ensureFaceModel();
        if (!modelReady) {
          throw new Error('Face detection library failed to load. Please check your internet connection and refresh.');
        }

        let detections = await faceapi.detectAllFaces(
          imgEl,
          new faceapi.TinyFaceDetectorOptions({ inputSize: 416, scoreThreshold: 0.45 })
        );

        for (const degrees of [90, 270]) {
          if (detections && detections.length > 0) break;
          const rotatedImage = buildRotatedCanvas(imgEl, degrees);
          detections = await faceapi.detectAllFaces(
            rotatedImage,
            new faceapi.TinyFaceDetectorOptions({ inputSize: 416, scoreThreshold: 0.45 })
          );
        }

        if (!detections || detections.length === 0) {
          setStatus('error', '❌ <strong>No Face Detected:</strong> Your ID Front must clearly show your face. Please upload a clear, cropped photo of the front of your valid ID.');
          return false;
        }

        setStatus('loading', '⏳ <strong>Step 2/2:</strong> Upscaling ID & verifying Name + Birthday...');

        if (typeof Tesseract === 'undefined') {
          throw new Error('OCR library failed to load. Please check your internet connection and refresh.');
        }
        if (typeof Tesseract.createWorker !== 'function') {
          throw new Error('OCR worker failed to load. Please refresh and try again.');
        }

        ocrWorker = await Tesseract.createWorker('eng');
        const recognize = async (image, pageSegMode) => {
          await ocrWorker.setParameters({ tessedit_pageseg_mode: String(pageSegMode) });
          return ocrWorker.recognize(image);
        };

        // Pass 1: 3x Red-Channel Ink Isolation
        const redCanvas = buildEnhancedCanvas(imgEl, 'red');
        const ocrPass1  = await recognize(redCanvas, 3);
        let combinedOcr = normalizeText(ocrPass1?.data?.text || '');

        const checkName = text => hasSeparatedName
          ? matchSeparatedNameInOcr(firstName, lastName, text)
          : matchFullNameInOcr(fullName, text);
        let nameCheck = checkName(combinedOcr);
        let dobCheck  = matchDobInOcr(dob, combinedOcr);

        // Pass 2: 3x High-Contrast Grayscale
        if (!nameCheck.ok || !dobCheck.ok) {
          const hcCanvas = buildEnhancedCanvas(imgEl, 'gray');
          const ocrPass2 = await recognize(hcCanvas, 3);
          combinedOcr += ' ' + normalizeText(ocrPass2?.data?.text || '');
          nameCheck = checkName(combinedOcr);
          dobCheck  = matchDobInOcr(dob, combinedOcr);
        }

        // Pass 3: Raw original image
        if (!nameCheck.ok || !dobCheck.ok) {
          const ocrPass3 = await recognize(frontFile, 3);
          combinedOcr += ' ' + normalizeText(ocrPass3?.data?.text || '');
          nameCheck = checkName(combinedOcr);
          dobCheck  = matchDobInOcr(dob, combinedOcr);
        }

        for (const degrees of [270, 90]) {
          if (nameCheck.ok && dobCheck.ok) break;
          const rotatedImage = buildRotatedCanvas(imgEl, degrees);
          const rotatedCanvas = buildEnhancedCanvas(rotatedImage, 'gray');
          const rotatedOcr = await recognize(rotatedCanvas, 3);
          combinedOcr += ' ' + normalizeText(rotatedOcr?.data?.text || '');
          nameCheck = checkName(combinedOcr);
          dobCheck = matchDobInOcr(dob, combinedOcr);

          if (!nameCheck.ok || !dobCheck.ok) {
            const nameRegionCanvas = buildNameRegionCanvas(rotatedImage);
            const nameRegionOcr = await recognize(nameRegionCanvas, 11);
            combinedOcr += ' ' + normalizeText(nameRegionOcr?.data?.text || '');
            nameCheck = checkName(combinedOcr);
            dobCheck = matchDobInOcr(dob, combinedOcr);
          }
        }

        const previewSnippet = combinedOcr.trim().slice(-140) || '(no readable text)';

        if (combinedOcr.trim().length < 6) {
          setStatus('error', `❌ <strong>Unreadable ID Text:</strong> Photo is too blurry or low-resolution. Please crop closer to the ID card and upload a clearer photo.`);
          return false;
        }

        if (!nameCheck.ok) {
          setStatus('error', `❌ <strong>Name Mismatch:</strong> ${nameCheck.reason}<br><span class="text-[10px] opacity-80 block mt-1">Scanner read: <code>${previewSnippet}</code> — Tip: Crop closer to the ID card if text is too small.</span>`);
          return false;
        }

        if (!dobCheck.ok) {
          setStatus('error', `❌ <strong>Birthday Mismatch:</strong> ${dobCheck.reason}<br><span class="text-[10px] opacity-80 block mt-1">Scanner read: <code>${previewSnippet}</code></span>`);
          return false;
        }

        isVerified = true;
        if (tokenInput) tokenInput.value = 'VERIFIED_' + Date.now() + '_' + detections.length;
        if (ocrInput)   ocrInput.value   = combinedOcr.slice(0, 500);

        setStatus('success', '✅ <strong>ID Verified!</strong> Face detected, and both <strong>Name</strong> and <strong>Date of Birth</strong> match your ID.');
        return true;

      } catch (err) {
        setStatus('error', '❌ ' + (err.message || 'ID verification failed. Please try again.'));
        return false;
      } finally {
        if (ocrWorker) {
          await ocrWorker.terminate();
          ocrWorker = null;
        }
        isScanning = false;
        if (submitBtn) submitBtn.disabled = false;
      }
    }

    form.addEventListener('submit', async function (e) {
      if (e.defaultPrevented) return;

      // Siguraduhing valid muna ang Email (may @ at .) at iba pang fields bago ang ID verification at submit
      const emailField = form.querySelector('input[name="email"]');
      if (emailField) {
        const emailVal = emailField.value.trim().toLowerCase();
        const emailOk = emailVal.includes('@') &&
                        (emailVal.split('@')[1] || '').includes('.') &&
                        /^[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}$/.test(emailVal) &&
                        !emailVal.endsWith('@bellavista.com');
        if (!emailOk) {
          e.preventDefault();
          const hint = document.getElementById('modalEmailHint');
          if (hint) {
            hint.textContent = 'Email must contain both "@" and "." (e.g., juan@gmail.com).';
            hint.classList.remove('hidden');
          }
          emailField.classList.add('border-rose-400');
          emailField.focus();
          return;
        }
      }

      if (!isVerified) {
        e.preventDefault();
        const ok = await runIdVerification();
        if (ok) {
          if (typeof form.requestSubmit === 'function') {
            form.requestSubmit();
          } else {
            form.submit();
          }
        }
      }
    });
  };
})();