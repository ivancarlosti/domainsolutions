(() => {
  'use strict';

  document.querySelectorAll('form[data-confirm]').forEach((form) => {
    form.addEventListener('submit', (event) => {
      const message = form.getAttribute('data-confirm') || '';
      if (message && !window.confirm(message)) {
        event.preventDefault();
      }
    });
  });

  // Buttons inside a provider card reveal the matching panel on demand.
  document.querySelectorAll('[data-toggle-panel]').forEach((button) => {
    const panel = document.getElementById(button.getAttribute('data-toggle-panel') || '');
    if (!panel) return;
    button.addEventListener('click', () => {
      const willOpen = panel.hidden;
      panel.hidden = !willOpen;
      button.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
      if (willOpen) {
        panel.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        const field = panel.querySelector('textarea, input:not([type="hidden"])');
        if (field) field.focus({ preventScroll: true });
      }
    });
  });

  // Filters apply as soon as a select changes, with a short debounce for typing.
  document.querySelectorAll('form[data-live-filter]').forEach((form) => {
    let timer = 0;
    const submit = () => {
      window.clearTimeout(timer);
      if (typeof form.requestSubmit === 'function') {
        form.requestSubmit();
      } else {
        form.submit();
      }
    };

    form.querySelectorAll('select').forEach((select) => {
      select.addEventListener('change', submit);
    });

    form.querySelectorAll('input[type="search"], input[name="search"]').forEach((input) => {
      input.addEventListener('input', () => {
        window.clearTimeout(timer);
        timer = window.setTimeout(submit, 350);
      });
    });
  });

  // Keep the cursor in the search box after a live reload.
  const liveSearch = document.querySelector('form[data-live-filter] input[type="search"]');
  if (liveSearch && new URLSearchParams(window.location.search).has('search')) {
    const end = liveSearch.value.length;
    liveSearch.focus({ preventScroll: true });
    liveSearch.setSelectionRange(end, end);
  }

  document.querySelectorAll('table').forEach((table) => {
    const headers = Array.from(table.querySelectorAll('thead th.sortable'));
    headers.forEach((header) => {
      header.setAttribute('tabindex', '0');
      header.setAttribute('role', 'button');
      const toggle = () => sortTable(table, header, headers);
      header.addEventListener('click', toggle);
      header.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' || event.key === ' ') {
          event.preventDefault();
          toggle();
        }
      });
    });
  });

  document.querySelectorAll('[data-copy-target]').forEach((button) => {
    button.addEventListener('click', async () => {
      const target = document.getElementById(button.getAttribute('data-copy-target') || '');
      if (!target) return;
      const text = target.textContent || '';
      try {
        if (navigator.clipboard && window.isSecureContext) {
          await navigator.clipboard.writeText(text);
        } else {
          const area = document.createElement('textarea');
          area.value = text;
          area.setAttribute('readonly', '');
          area.style.position = 'fixed';
          area.style.opacity = '0';
          document.body.appendChild(area);
          area.select();
          document.execCommand('copy');
          area.remove();
        }
        const original = button.textContent;
        button.textContent = '✓';
        window.setTimeout(() => { button.textContent = original; }, 1400);
      } catch (error) {
        window.prompt('Copy:', text);
      }
    });
  });

  function sortTable(table, header, headers) {
    const body = table.tBodies[0];
    if (!body) return;
    const index = Array.from(header.parentElement.children).indexOf(header);
    const type = header.getAttribute('data-type') || 'string';
    const descending = header.classList.contains('asc');
    const rows = Array.from(body.rows).map((row, position) => ({
      row,
      position,
      value: cellValue(row.cells[index], type),
    }));

    rows.sort((a, b) => {
      let result;
      if (type === 'number') {
        result = (Number(a.value) || 0) - (Number(b.value) || 0);
      } else {
        result = String(a.value).localeCompare(String(b.value), undefined, { numeric: true, sensitivity: 'base' });
      }
      return result === 0 ? a.position - b.position : (descending ? -result : result);
    });

    rows.forEach(({ row }) => body.appendChild(row));
    headers.forEach((other) => {
      other.classList.remove('asc', 'desc');
      other.setAttribute('aria-sort', 'none');
    });
    const direction = descending ? 'desc' : 'asc';
    header.classList.add(direction);
    header.setAttribute('aria-sort', direction === 'asc' ? 'ascending' : 'descending');
  }

  function cellValue(cell, type) {
    if (!cell) return '';
    const value = (cell.textContent || '').trim();
    if (type !== 'number') return value;
    const match = value.replace(',', '.').match(/-?\d+(\.\d+)?/);
    return match ? match[0] : '';
  }
})();
