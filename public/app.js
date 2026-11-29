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
