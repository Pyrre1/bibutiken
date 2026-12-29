'use strict';

document.addEventListener('DOMContentLoaded', function () {
  // ── JSON requests to /admin/ordrar ────────────────────────

  const LOGGED_OUT_MESSAGE = 'Du verkar vara utloggad. Ladda om sidan och logga in igen.';
  const NETWORK_ERROR_MESSAGE = 'Nätverksfel, försök igen.';

  /** Error with a text for the owner; anything else (network) becomes NETWORK_ERROR_MESSAGE. */
  function userError(message) {
    const error = new Error(message);
    error.userMessage = message;
    return error;
  }

  function messageOf(error) {
    return error.userMessage ?? NETWORK_ERROR_MESSAGE;
  }

  /**
   * Resolves with the JSON body when the server says ok.
   * An expired session redirects to the login page (HTML, 200): treat any non-JSON answer as logged out (65).
   */
  function postJson(params) {
    return fetch('/admin/ordrar', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' },
      body: new URLSearchParams(params)
    }).then(function (res) {
      const isJson = (res.headers.get('Content-Type') ?? '').includes('application/json');
      if (res.redirected || !isJson) throw userError(LOGGED_OUT_MESSAGE);
      return res.json().then(function (data) {
        if (!data.ok) throw userError(data.error ?? 'Något gick fel, försök igen.');
        return data;
      });
    });
  }

  // ── Status buttons: deliver / un-deliver ─────────────────────

  function bindStatusBtn(btn) {
    if (btn.classList.contains('status-deliver-btn')) {
      btn.addEventListener('click', function (event) {
        showConfirmPopup(event, 'Vill du markera denna order som hämtad?', function () {
          submitStatusChange(btn, btn.dataset.orderId, btn.dataset.csrf, '1');
        });
      });
    } else if (btn.classList.contains('status-undeliver-btn')) {
      btn.addEventListener('click', function (event) {
        showConfirmPopup(event, 'Vill du återta order som ej levererad?', function () {
          submitStatusChange(btn, btn.dataset.orderId, btn.dataset.csrf, '0');
        });
      });
    }
  }

  document.querySelectorAll('.status-deliver-btn, .status-undeliver-btn').forEach(bindStatusBtn);

  function submitStatusChange(btn, orderId, csrf, delivered) {
    const cell = btn.closest('td');
    postJson({ csrf_token: csrf, action: 'set_delivered', order_id: orderId, delivered: delivered })
      .then(function () {
        const reloadBtn = document.getElementById('stats-reload-btn');
        if (reloadBtn) reloadBtn.style.display = '';
        if (delivered === '1') {
          cell.innerHTML = '<button type="button" class="btn-icon status-undeliver-btn" ' +
            'data-order-id="' + orderId + '" data-csrf="' + csrf + '">✅</button>';
          bindStatusBtn(cell.querySelector('.status-undeliver-btn'));
        } else {
          cell.innerHTML = '<button type="button" class="btn-icon status-deliver-btn" ' +
            'data-order-id="' + orderId + '" data-csrf="' + csrf + '">📤</button>';
          bindStatusBtn(cell.querySelector('.status-deliver-btn'));
        }
      })
      .catch(function (error) { alert(messageOf(error)); });
  }

  // ── Paginate (list view) ───────────────────────────
  const table = document.getElementById('orders-table');
  const pagination = document.getElementById('orders-pagination');
  if (table && pagination) {
    const PAGE_SIZE = 20;
    let currentPage = 1;

    const tbody = table.querySelector('tbody');

    function getRows() {
      return Array.from(tbody.querySelectorAll('tr'));
    }

    function renderPage() {
      const rows = getRows();
      const start = (currentPage - 1) * PAGE_SIZE;
      rows.forEach((r, i) => {
        r.style.display = (i >= start && i < start + PAGE_SIZE) ? '' : 'none';
      });
      renderPagination(rows.length);
    }

    function renderPagination(total) {
      const pages = Math.ceil(total / PAGE_SIZE);
      pagination.innerHTML = '';
      if (pages <= 1) return;
      for (let i = 1; i <= pages; i++) {
        const btn = document.createElement('button');
        btn.textContent = i;
        if (i === currentPage) btn.classList.add('active');
        btn.addEventListener('click', () => { currentPage = i; renderPage(); });
        pagination.appendChild(btn);
      }
    }

    renderPage();
  }

  // ── Inline row edit (detail view) ─────────────────────────
  document.querySelectorAll('.btn-edit-row').forEach(function (btn) {
    const row = btn.closest('tr');
    btn.addEventListener('click', function () {
      row.querySelectorAll('.item-display').forEach(el => el.style.display = 'none');
      row.querySelectorAll('.item-edit').forEach(el => el.style.display = '');
      btn.style.display = 'none';

      const productSelect = row.querySelector('select[name="product_id"]');
      const qtyInput = row.querySelector('input[type="number"]');
      const hiddenProduct = row.querySelector('.save-product-id');
      const hiddenQty = row.querySelector('.save-quantity');

      if (productSelect) productSelect.addEventListener('change', () => hiddenProduct.value = productSelect.value);
      if (qtyInput) qtyInput.addEventListener('input', () => hiddenQty.value = qtyInput.value);
    });

    row.querySelector('.btn-cancel-row')?.addEventListener('click', function () {
      row.querySelectorAll('.item-display').forEach(el => el.style.display = '');
      row.querySelectorAll('.item-edit').forEach(el => el.style.display = 'none');
      btn.style.display = '';
    });
  });

  // ── Mail batch: progress dialog, part after part until done ──

  const SENDING_LABEL = 'Skickar…';
  const KEEP_TAB_OPEN = 'Låt fliken vara öppen.';
  const MS_PER_MINUTE = 60000;
  // Long enough to read "Skickat till N kunder." before the page reloads with the same message
  const AUTO_CLOSE_MS = 2000;
  const CANCEL_QUESTION = 'Avbryt resten av utskicket? Redan skickade mejl går inte att ta tillbaka.';
  const MAIL_TYPE_TITLES = { info: 'Skickar varumail', arrival: 'Skickar varumail', reminder: 'Skickar påminnelse' };

  const progressDialog = document.getElementById('modal-mail-progress');
  const progressTitle = document.getElementById('mail-progress-title');
  const progressBar = document.getElementById('mail-progress-bar');
  const progressText = document.getElementById('mail-progress-text');
  const progressCancelBtn = document.getElementById('btn-mail-progress-cancel');
  const progressCloseBtn = document.getElementById('btn-mail-progress-close');
  let batchRunning = false;

  function wait(ms) {
    return new Promise(function (resolve) { setTimeout(resolve, ms); });
  }

  /** The confirm popup is placed on <body>; inside an open <dialog> it must move in, or the backdrop hides it. */
  function confirmInDialog(dialog, anchorBtn, message, onConfirm, onDismiss) {
    const rect = anchorBtn.getBoundingClientRect();
    showConfirmPopup({ clientX: rect.left + rect.width / 2, clientY: rect.top }, message, onConfirm, onDismiss);
    const popup = document.querySelector('.admin-confirm-popup');
    if (popup) {
      dialog.appendChild(popup);
      popup.style.position = 'absolute';
      popup.style.left = '50%';
      popup.style.top = '50%';
      popup.style.transform = 'translate(-50%, -50%)';
    }
  }

  if (progressDialog) {
    // A running send must stay visible: Esc does nothing until it is done
    progressDialog.addEventListener('cancel', function (e) { if (batchRunning) e.preventDefault(); });
    // The page's counts and banner are stale after a send: any close (Stäng or Esc when done) reloads it (GET)
    progressCloseBtn.addEventListener('click', function () { progressDialog.close(); });
    progressDialog.addEventListener('close', function () { window.location.href = '/admin/ordrar'; });
  }

  /** "ca 10 min kvar" from the mails left and the server's pace; empty without a pace. */
  function timeLeftText(progress) {
    const msLeft = progress.remaining * progress.interval_ms;
    if (msLeft <= 0) return '';
    return msLeft < MS_PER_MINUTE ? ', under 1 min kvar' : ', ca ' + Math.ceil(msLeft / MS_PER_MINUTE) + ' min kvar';
  }

  /**
   * Opens the progress dialog and runs the batch: firstParams either creates it (send_*_mail, sends
   * nothing) or continues it (banner). Then one request per mail, paced by the server's pause_ms, until
   * finished, cancelled or stopped. While the "Avbryt?" question is open the next mail waits.
   * Stops on an error or a part without progress (every row left keeps failing); the batch then
   * stays open on the page to continue or cancel. Success reloads the page with the result.
   */
  function runMailBatch(firstParams, mailType) {
    let last = null;
    let cancelRequested = false;
    let cancelling = null; // the cancel request's outcome text, once Ja was clicked
    let held = false;
    let releaseHold = null;
    const failedOrders = new Set();

    function remember(progress) {
      if (last === null || progress.done >= last.done) last = progress;
      progressBar.max = Math.max(progress.total, 1);
      progressBar.value = last.done;
      if (!cancelRequested) {
        progressText.textContent = SENDING_LABEL + ' ' + last.done + ' av ' + last.total + timeLeftText(last) + '. ' + KEEP_TAB_OPEN;
      }
    }

    function failedText() {
      return failedOrders.size > 0 ? ' Gick inte att skicka: ' + Array.from(failedOrders).join(', ') + '.' : '';
    }

    function cancelledText() {
      return 'Avbrutet efter ' + (last ? last.done + ' av ' + last.total : '0') + '. Resten skickas inte.' + failedText();
    }

    function stoppedText(reason) {
      let text = 'Stoppat' + (last ? ' efter ' + last.done + ' av ' + last.total : '') + ': ' + reason + failedText();
      if (last) text += ' Utskicket finns kvar på sidan: fortsätt eller avbryt resten.';
      return text;
    }

    function outcome(text, success) {
      return { text: text, success: success === true };
    }

    function untilReleased() {
      return held ? new Promise(function (resolve) { releaseHold = resolve; }) : Promise.resolve();
    }

    function endHold() {
      held = false;
      if (releaseHold) releaseHold();
      releaseHold = null;
    }

    function step(params) {
      return postJson(params).then(function (progress) {
        progress.failed_orders.forEach(function (number) { failedOrders.add(number); });
        remember(progress);
        progressCancelBtn.disabled = cancelRequested;
        if (progress.cancelled) return outcome(cancelledText());
        if (progress.finished) {
          // Whole batch: after a resume this tab saw only part of it
          const skippedText = progress.batch_skipped > 0 ? ' ' + progress.batch_skipped + ' hoppades över (redan hämtade).' : '';
          return outcome('Skickat till ' + progress.batch_sent + ' kunder.' + skippedText, true);
        }
        const sentAPart = params.action === 'continue_mail_batch';
        // throttled: too soon after the last mail, nothing was tried; not a failure
        if (sentAPart && !progress.throttled && progress.sent + progress.skipped === 0) {
          return outcome(stoppedText('Inga fler mejl gick att skicka.'));
        }
        return wait(progress.pause_ms).then(untilReleased).then(function () {
          if (cancelRequested) return cancelling.then(outcome);
          return step({ csrf_token: params.csrf_token, action: 'continue_mail_batch', batch_id: progress.batch_id });
        });
      });
    }

    function requestCancel() {
      held = true;
      confirmInDialog(progressDialog, progressCancelBtn, CANCEL_QUESTION, function () {
        cancelRequested = true;
        progressCancelBtn.disabled = true;
        progressText.textContent = 'Avbryter…';
        cancelling = postJson({ csrf_token: firstParams.csrf_token, action: 'cancel_mail_batch', batch_id: last.batch_id })
          .then(function (progress) { remember(progress); return cancelledText(); },
                function (error) { return stoppedText('Avbryt gick inte att skicka: ' + messageOf(error)); });
        endHold();
      }, endHold);
    }

    progressTitle.textContent = MAIL_TYPE_TITLES[mailType] ?? SENDING_LABEL;
    progressBar.max = 1;
    progressBar.value = 0;
    progressText.textContent = SENDING_LABEL;
    progressCancelBtn.hidden = false;
    progressCancelBtn.disabled = true; // no batch id until the first answer
    progressCancelBtn.onclick = requestCancel;
    progressCloseBtn.hidden = true;
    batchRunning = true;
    progressDialog.showModal();

    return step(firstParams)
      .catch(function (error) {
        return cancelRequested ? cancelling.then(outcome) : outcome(stoppedText(messageOf(error)));
      })
      .then(function (result) {
        batchRunning = false;
        progressText.textContent = result.text;
        progressCancelBtn.hidden = true;
        progressCloseBtn.hidden = false;
        progressCloseBtn.focus();
        // Success needs no reading: the reloaded page shows the same message. Stops stay open to read.
        if (result.success) {
          setTimeout(function () {
            window.location.href = '/admin/ordrar?msg=' + encodeURIComponent(result.text);
          }, AUTO_CLOSE_MS);
        }
      });
  }

  // Open batch banner (interrupted send): "Fortsätt utskick" opens the same dialog
  document.querySelectorAll('.admin-mail-batch').forEach(function (banner) {
    const continueForm = banner.querySelector('.js-continue-mail-batch')?.form;
    if (!continueForm || !progressDialog) return;
    continueForm.addEventListener('submit', function (event) {
      event.preventDefault();
      runMailBatch(Object.fromEntries(new FormData(continueForm)), banner.dataset.mailType);
    });
  });

  // ── Mail modals ───────────────────────────────────────────

  const csrfToken = document.querySelector('input[name="csrf_token"]')?.value ?? '';

  /** Resolves with {count, preview}; rejects with a user error (e.g. logged out). */
  function fetchRecipientCount(mailType) {
    const excludeSent = mailType === 'info'
      ? (document.getElementById('info-exclude-sent')?.checked ? '1' : '0')
      : '1';
    const minDays = document.getElementById('reminder-min-days')?.value ?? '7';
    return postJson({
      csrf_token: csrfToken,
      action: 'get_recipient_count',
      mail_type: mailType,
      exclude_sent: excludeSent,
      min_days: minDays
    });
  }

  function setupModal(modalId, openBtnId, cancelBtnId, sendBtnId, countSpanId, previewBtnId, previewBoxId, mailType) {
    const modal = document.getElementById(modalId);
    const openBtn = document.getElementById(openBtnId);
    const cancelBtn = document.getElementById(cancelBtnId);
    const sendBtn = document.getElementById(sendBtnId);
    const countSpan = document.getElementById(countSpanId);
    const previewBtn = document.getElementById(previewBtnId);
    const previewBox = document.getElementById(previewBoxId);

    if (!modal || !openBtn) return;

    function refreshCount() {
      countSpan.textContent = '…';
      fetchRecipientCount(mailType)
        .then(function (data) { countSpan.textContent = data.count; })
        .catch(function (error) { countSpan.textContent = '–'; alert(messageOf(error)); });
    }

    openBtn.addEventListener('click', function () {
      previewBox.style.display = 'none';
      sendBtn.style.display = 'none';
      refreshCount();
      modal.showModal();
    });

    cancelBtn?.addEventListener('click', () => modal.close());

    // Close on a backdrop click only. The dialog's own padding is also e.target === modal,
    // so test the point against the frame. Both press and release must be outside, so a text
    // selection dragged out of a field does not close it.
    function isOutsideFrame(e) {
      const frame = modal.getBoundingClientRect();
      return e.clientX < frame.left || e.clientX > frame.right || e.clientY < frame.top || e.clientY > frame.bottom;
    }
    let pressedOutside = false;
    modal.addEventListener('mousedown', function (e) {
      pressedOutside = e.target === modal && isOutsideFrame(e);
    });
    modal.addEventListener('click', function (e) {
      if (pressedOutside && e.target === modal && isOutsideFrame(e)) modal.close();
    });

    // Live count update on filter change
    if (mailType === 'info') {
      document.getElementById('info-exclude-sent')
        ?.addEventListener('change', refreshCount);
    } else {
      document.getElementById('reminder-min-days')
        ?.addEventListener('change', refreshCount);
    }

    // Variable insert buttons
    modal.querySelectorAll('.insert-var-btn').forEach(function (btn) {
      btn.addEventListener('click', function () {
        const targetId = btn.dataset.target;
        const variable = btn.dataset.var;
        const textarea = document.getElementById(targetId);
        if (!textarea) return;
        const start = textarea.selectionStart;
        const end = textarea.selectionEnd;
        const text = textarea.value;
        textarea.value = text.slice(0, start) + variable + text.slice(end);
        textarea.selectionStart = textarea.selectionEnd = start + variable.length;
        textarea.focus();
      });
    });

    // Preview
    previewBtn?.addEventListener('click', function () {
      fetchRecipientCount(mailType).then(function (data) {
        if (!data.preview) {
          previewBox.textContent = 'Inga mottagare att förhandsgranska.';
        } else {
          const subjectEl = document.getElementById(mailType === 'info' ? 'info-subject' : 'reminder-subject');
          const bodyEl = document.getElementById(mailType === 'info' ? 'info-body' : 'reminder-body');
          const substitute = function (text) {
            return text
              .replaceAll('{namn}', data.preview.namn)
              .replaceAll('{varor}', data.preview.vara)
              .replaceAll('{ordernr}', data.preview.ordernr ?? '');
          };
          previewBox.textContent = 'Ämne: ' + substitute(subjectEl?.value ?? '') + '\n\n' + substitute(bodyEl?.value ?? '');
        }
        previewBox.style.display = 'block';
        sendBtn.style.display = '';
      }).catch(function (error) { alert(messageOf(error)); });
    });

    // Send confirmation
    sendBtn?.addEventListener('click', function (e) {
      e.preventDefault();
      if (!sendBtn.form.reportValidity()) return;
      fetchRecipientCount(mailType).then(function (data) {
        const count = data.count;
        if (count === 0) {
          alert('Inga mottagare matchade filtren.');
          return;
        }
        confirmInDialog(modal, sendBtn, 'Skicka till ' + count + ' kunder. Vill du fortsätta?', function () {
          // Editing is over: the progress dialog takes the compose modal's place
          const params = Object.fromEntries(new FormData(sendBtn.form));
          modal.close();
          runMailBatch(params, mailType);
        });
      }).catch(function (error) { alert(messageOf(error)); });
    });
  }

  setupModal(
    'modal-info-mail', 'btn-open-info-mail', 'btn-info-cancel',
    'btn-info-send', 'info-recipient-count', 'btn-info-preview',
    'info-preview-box', 'info'
  );

  setupModal(
    'modal-reminder-mail', 'btn-open-reminder-mail', 'btn-reminder-cancel',
    'btn-reminder-send', 'reminder-recipient-count', 'btn-reminder-preview',
    'reminder-preview-box', 'reminder'
  );

  // ── Export "Alla" confirm popup ───────────────────────────
  document.querySelector('a[href="/admin/exportera/ordrar?type=all"]')
    ?.addEventListener('click', function (e) {
      e.preventDefault();
      const href = this.href;
      showConfirmPopup(e,
        'Denna export är för prisöversikt - inte för att mejla kunder. ' +
        'Mejl skickas via "Ej hämtade". Vill du fortsätta?',
        function () { window.location.href = href; }
      );
    });
});
