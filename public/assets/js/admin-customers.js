'use strict';
document.addEventListener('DOMContentLoaded', function () {
  const table = document.getElementById('customers-table');
  const pagination = document.getElementById('customers-pagination');
  if (!table || !pagination) return;

  const PAGE_SIZE = 25;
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
});
// "Ta bort" on a blocked address: own dialog, the owner types the address again (141)
document.addEventListener('DOMContentLoaded', function () {
  const modal = document.getElementById('modal-unblock');
  if (!modal) return;
  const emailInput = document.getElementById('unblock-email');

  document.querySelectorAll('.js-unblock').forEach(function (button) {
    button.addEventListener('click', function () {
      document.getElementById('unblock-block-id').value = button.dataset.blockId;
      document.getElementById('unblock-date').textContent = button.dataset.date;
      document.getElementById('unblock-reason').textContent = button.dataset.reason;
      emailInput.value = '';
      modal.showModal();
      emailInput.focus();
    });
  });

  // Closes on Avbryt or Esc only: a stray backdrop click must not lose the typed address
  document.getElementById('btn-unblock-cancel').addEventListener('click', function () { modal.close(); });
});
