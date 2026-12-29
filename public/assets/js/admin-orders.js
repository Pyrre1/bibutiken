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

  // ── Mail batch: part after part until done ─────────────────

  const SENDING_LABEL = 'Skickar…';
  const CLOSE_LABEL = 'Stäng';

  function wait(ms) {
    return new Promise(function (resolve) { setTimeout(resolve, ms); });
  }

  /**
   * Posts the first part, then continues the batch until it is finished.
   * Stops on an error or a part without progress (every row left keeps failing): the batch stays
   * open on the page, to continue or cancel. Resolves with the text to show; never rejects.
   */
  function runMailBatch(firstParams, statusEl) {
    let sent = 0;
    let skipped = 0;
    let last = null;
    const failedOrders = new Set();

    function showProgress(progress) {
      statusEl.textContent = SENDING_LABEL + ' ' + progress.done + ' av ' + progress.total;
    }

    function stoppedText(reason) {
      const done = last ? ' efter ' + last.done + ' av ' + last.total : '';
      let text = 'Avbrutet' + done + '. ' + reason;
      if (failedOrders.size > 0) text += ' Gick inte att skicka: ' + Array.from(failedOrders).join(', ') + '.';
      if (last) text += ' Utskicket finns kvar på sidan: fortsätt eller avbryt resten.';
      return text;
    }

    function step(params) {
      return postJson(params).then(function (progress) {
        last = progress;
        sent += progress.sent;
        skipped += progress.skipped;
        progress.failed_orders.forEach(function (number) { failedOrders.add(number); });
        showProgress(progress);
        if (progress.finished) {
          let text = 'Skickat till ' + sent + ' kunder.';
          if (skipped > 0) text += ' ' + skipped + ' hoppades över (redan hämtade).';
          return text;
        }
        if (progress.sent + progress.skipped === 0) {
          return stoppedText('Inga fler mejl gick att skicka.');
        }
        return wait(progress.pause_ms).then(function () {
          return step({ csrf_token: params.csrf_token, action: 'continue_mail_batch', batch_id: progress.batch_id });
        });
      });
    }

    statusEl.hidden = false;
    statusEl.textContent = SENDING_LABEL;
    return step(firstParams).catch(function (error) { return stoppedText(messageOf(error)); });
  }

  /** Disables the buttons while sending (66): a second click would only get "pågår redan" back. */
  function disableAll(buttons) {
    buttons.forEach(function (btn) { if (btn) btn.disabled = true; });
  }

  /** After a send, the page's counts and banner are stale: closing reloads it (GET). */
  function offerReload(btn) {
    btn.textContent = CLOSE_LABEL;
    btn.disabled = false;
    btn.addEventListener('click', function () { window.location.href = '/admin/ordrar'; }, { once: true });
  }

  // Open batch banner (interrupted send): "Fortsätt utskick" continues with the same loop
  document.querySelectorAll('.admin-mail-batch').forEach(function (banner) {
    const continueForm = banner.querySelector('.js-continue-mail-batch')?.form;
    const statusEl = banner.querySelector('.mail-send-status');
    if (!continueForm || !statusEl) return;
    continueForm.addEventListener('submit', function (event) {
      event.preventDefault();
      const buttons = Array.from(banner.querySelectorAll('button'));
      disableAll(buttons);
      runMailBatch(Object.fromEntries(new FormData(continueForm)), statusEl).then(function (text) {
        statusEl.textContent = text;
        offerReload(buttons[0]);
      });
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
    const statusEl = document.getElementById(mailType === 'info' ? 'info-send-status' : 'reminder-send-status');
    let sending = false;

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

    cancelBtn?.addEventListener('click', function () { if (!sending) modal.close(); });

    // A running send must not be hidden: Esc and backdrop clicks do nothing until it is done
    modal.addEventListener('cancel', function (e) { if (sending) e.preventDefault(); });

    // Close on backdrop click — but not on drag-release outside textarea
    let mousedownTarget = null;
    modal.addEventListener('mousedown', function (e) {
      mousedownTarget = e.target;
    });
    modal.addEventListener('click', function (e) {
      if (e.target === modal && mousedownTarget === modal && !sending) modal.close();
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
        const btnRect = sendBtn.getBoundingClientRect();
        const fakeEvent = {
          clientX: btnRect.left + btnRect.width / 2,
          clientY: btnRect.top
        };
        showConfirmPopup(fakeEvent,
          'Skicka till ' + count + ' kunder. Vill du fortsätta?',
          function () {
            sending = true;
            sendBtn.textContent = SENDING_LABEL;
            disableAll([sendBtn, cancelBtn, previewBtn]);
            runMailBatch(Object.fromEntries(new FormData(sendBtn.form)), statusEl).then(function (text) {
              sending = false;
              statusEl.textContent = text;
              offerReload(cancelBtn);
            });
          }
        );
        // Move popup inside dialog so it renders above the modal backdrop
        const popup = document.querySelector('.admin-confirm-popup');
        if (popup) {
          modal.appendChild(popup);
          popup.style.position = 'absolute';
          popup.style.left = '50%';
          popup.style.top = '50%';
          popup.style.transform = 'translate(-50%, -50%)';
        }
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
