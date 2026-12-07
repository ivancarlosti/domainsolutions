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

  // Other tables keep the lightweight client-side sorter. The registrar table
  // sorts on the server because only part of it is in the DOM at any time.
  document.querySelectorAll('table').forEach((table) => {
    if (table.hasAttribute('data-registrar-table')) return;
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

  // Return to the registrars page immediately while the sync keeps running.
  document.querySelectorAll('form[data-sync-form]').forEach((form) => {
    form.addEventListener('submit', () => {
      window.setTimeout(() => {
        form.querySelectorAll('button[type="submit"]').forEach((button) => {
          button.disabled = true;
          button.setAttribute('aria-busy', 'true');
        });
      }, 0);
    });
  });

  const registrarTable = document.querySelector('table[data-registrar-table]');
  const registrar = registrarTable ? initRegistrarTable(registrarTable) : null;
  const syncRoot = document.querySelector('[data-sync-status]');
  if (syncRoot) {
    initRegistrarSync(syncRoot, registrar);
  }

  function initRegistrarTable(table) {
    const form = document.querySelector('form[data-registrar-filters]');
    const body = table.tBodies[0];
    const wrap = document.getElementById('registrar-table-wrap');
    const emptyBox = document.getElementById('registrar-empty');
    const sentinel = document.getElementById('registrar-sentinel');
    const status = document.querySelector('[data-registrar-status]');
    const statusText = status ? status.querySelector('[data-registrar-status-text]') : null;
    const spinner = status ? status.querySelector('[data-registrar-spinner]') : null;
    const retry = status ? status.querySelector('[data-registrar-retry]') : null;
    const totalEl = document.querySelector('[data-registrar-total]');
    const endpoint = table.getAttribute('data-endpoint') || 'registrars_rows.php';
    const perPage = parseInt(table.getAttribute('data-per-page') || '50', 10) || 50;
    const labels = {
      loading: table.getAttribute('data-label-loading') || 'Loading…',
      all: table.getAttribute('data-label-all') || 'All {count} loaded',
      error: table.getAttribute('data-label-error') || 'Could not load',
      retry: table.getAttribute('data-label-retry') || 'Retry',
      empty: table.getAttribute('data-label-empty') || 'No matches',
      defaultEmpty: table.getAttribute('data-label-default') || 'No domains',
    };
    const numberFormat = () => new Intl.NumberFormat(document.documentElement.lang || undefined);

    const state = {
      // Page 1 is already rendered by PHP.
      page: 2,
      sort: table.getAttribute('data-sort') || '',
      dir: table.getAttribute('data-dir') === 'desc' ? 'desc' : 'asc',
      hasMore: table.getAttribute('data-has-more') === '1',
      total: parseInt(table.getAttribute('data-total') || '0', 10) || 0,
      loading: false,
      controller: null,
      observer: null,
    };

    const filterParams = () => {
      const params = new URLSearchParams();
      if (form) {
        new FormData(form).forEach((value, key) => {
          if (typeof value === 'string' && value.trim() !== '') {
            params.set(key, value.trim());
          }
        });
      }
      if (state.sort !== '') {
        params.set('sort', state.sort);
        params.set('dir', state.dir);
      }

      return params;
    };

    const hasFilters = () => {
      if (state.sort !== '') return true;
      if (!form) return false;
      let active = false;
      new FormData(form).forEach((value) => {
        if (typeof value === 'string' && value.trim() !== '' && value.trim() !== '0') active = true;
      });

      return active;
    };

    const updateUrl = () => {
      const params = filterParams();
      const url = new URL(window.location.href);
      url.searchParams.delete('page');
      ['provider', 'status', 'days', 'search', 'sort', 'dir'].forEach((key) => url.searchParams.delete(key));
      params.forEach((value, key) => url.searchParams.set(key, value));
      window.history.replaceState(null, '', url);
    };

    const setStatus = (text, options = {}) => {
      if (statusText) statusText.textContent = text || '';
      if (spinner) spinner.hidden = !options.spinner;
      if (retry) retry.hidden = !options.retry;
    };

    const setEmpty = (empty) => {
      if (!emptyBox) return;
      emptyBox.hidden = !empty;
      if (!empty) return;
      const title = emptyBox.querySelector('[data-empty-title]');
      const help = emptyBox.querySelector('[data-empty-help]');
      if (title) title.textContent = hasFilters() ? labels.empty : labels.defaultEmpty;
      if (help) help.textContent = '';
    };

    const observeMore = () => {
      if (!sentinel || !('IntersectionObserver' in window)) return;
      if (state.observer) {
        state.observer.disconnect();
        state.observer = null;
      }
      if (!state.hasMore) return;
      state.observer = new IntersectionObserver((entries) => {
        if (entries.some((entry) => entry.isIntersecting)) load(false);
      }, { rootMargin: '400px 0px' });
      state.observer.observe(sentinel);
    };

    const load = async (reset) => {
      if (reset) {
        if (state.controller) state.controller.abort();
        state.page = 1;
        state.hasMore = true;
      } else {
        if (state.loading || !state.hasMore) return;
      }

      const controller = new AbortController();
      state.controller = controller;
      state.loading = true;
      setStatus(labels.loading, { spinner: true });

      const params = filterParams();
      params.set('page', String(state.page));
      params.set('per_page', String(perPage));

      let succeeded = false;
      try {
        const response = await fetch(endpoint + '?' + params.toString(), {
          headers: { Accept: 'application/json', 'X-Requested-With': 'fetch' },
          credentials: 'same-origin',
          cache: 'no-store',
          signal: controller.signal,
        });
        if (!response.ok) throw new Error('HTTP ' + response.status);
        const data = await response.json();
        if (!data || data.ok === false) throw new Error('Invalid response');

        if (reset && body) body.innerHTML = '';
        if (body && data.html) body.insertAdjacentHTML('beforeend', data.html);

        state.total = Number(data.total) || 0;
        state.hasMore = data.has_more === true;
        state.page = (Number(data.page) || state.page) + 1;

        if (totalEl) totalEl.textContent = numberFormat().format(state.total);
        const hasRows = state.total > 0;
        if (wrap) wrap.hidden = !hasRows;
        setEmpty(!hasRows);

        if (state.hasMore) {
          setStatus('');
        } else if (state.total > 0) {
          setStatus(labels.all.replace('{count}', numberFormat().format(state.total)));
        } else {
          setStatus('');
        }
        succeeded = true;
      } catch (error) {
        if (error.name !== 'AbortError') {
          setStatus(labels.error, { retry: true });
        }
      } finally {
        if (state.controller === controller) {
          state.loading = false;
          if (spinner) spinner.hidden = true;
          if (succeeded) observeMore();
        }
      }
    };

    const headers = Array.from(table.querySelectorAll('thead th[data-sort]'));
    const updateHeaderUi = () => {
      headers.forEach((header) => {
        const active = header.getAttribute('data-sort') === state.sort;
        header.classList.toggle('asc', active && state.dir === 'asc');
        header.classList.toggle('desc', active && state.dir === 'desc');
        header.setAttribute('aria-sort', active ? (state.dir === 'asc' ? 'ascending' : 'descending') : 'none');
      });
    };

    headers.forEach((header) => {
      header.setAttribute('tabindex', '0');
      header.setAttribute('role', 'button');
      const toggle = () => {
        const key = header.getAttribute('data-sort') || '';
        if (state.sort === key) {
          state.dir = state.dir === 'asc' ? 'desc' : 'asc';
        } else {
          state.sort = key;
          state.dir = 'asc';
        }
        updateHeaderUi();
        updateUrl();
        table.scrollIntoView({ block: 'start', behavior: 'smooth' });
        load(true);
      };
      header.addEventListener('click', toggle);
      header.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' || event.key === ' ') {
          event.preventDefault();
          toggle();
        }
      });
    });
    updateHeaderUi();

    if (form) {
      form.addEventListener('submit', (event) => {
        event.preventDefault();
        updateUrl();
        load(true);
      });
    }

    const resetLink = document.querySelector('[data-registrar-reset]');
    if (resetLink) {
      resetLink.addEventListener('click', (event) => {
        event.preventDefault();
        if (form) {
          form.querySelectorAll('select').forEach((select) => { select.selectedIndex = 0; });
          form.querySelectorAll('input[name="search"]').forEach((input) => { input.value = ''; });
        }
        state.sort = '';
        state.dir = 'asc';
        updateHeaderUi();
        updateUrl();
        load(true);
      });
    }

    if (retry) {
      retry.addEventListener('click', () => load(state.page <= 1));
    }

    if (sentinel && 'IntersectionObserver' in window) {
      observeMore();
    } else if (sentinel) {
      window.addEventListener('scroll', () => {
        if (!state.hasMore || state.loading) return;
        if (window.innerHeight + window.scrollY >= document.documentElement.scrollHeight - 400) {
          load(false);
        }
      }, { passive: true });
    }

    return { reload: () => load(true) };
  }

  function initRegistrarSync(root, registrar) {
    const endpoint = root.getAttribute('data-endpoint') || 'registrars_sync_status.php';
    const banner = document.getElementById('registrar-sync-banner');
    const toastRegion = document.getElementById('toast-region');
    const numberFormat = () => new Intl.NumberFormat(document.documentElement.lang || undefined);
    let wasActive = root.getAttribute('data-active') === '1';
    let timer = 0;
    let failures = 0;

    const selector = (value) => String(value).replace(/\\/g, '\\\\').replace(/"/g, '\\"');

    const apply = (data) => {
      root.setAttribute('data-active', data.active ? '1' : '0');

      if (banner) {
        if (data.banner && data.banner.text) {
          banner.textContent = data.banner.text;
          banner.className = 'alert alert-' + (data.banner.tone || 'info');
          banner.hidden = false;
        } else {
          banner.hidden = true;
        }
      }

      const providers = data.providers || {};
      Object.keys(providers).forEach((id) => {
        const provider = providers[id] || {};
        const card = document.querySelector('[data-sync-provider="' + selector(id) + '"]');
        if (card) {
          card.hidden = !provider.state;
          card.setAttribute('data-sync-state', provider.state || '');
          const label = card.querySelector('[data-sync-label]');
          if (label) label.textContent = provider.label || '';
        }
        const last = document.querySelector('[data-last-sync-value="' + selector(id) + '"]');
        if (last) last.textContent = provider.last_sync || '';
        const error = document.querySelector('[data-sync-error="' + selector(id) + '"]');
        if (error) {
          error.textContent = provider.error || '';
          error.hidden = !provider.error;
        }
      });

      const counts = data.counts || {};
      Object.keys(counts).forEach((key) => {
        const el = document.querySelector('[data-count="' + selector(key) + '"]');
        if (el) el.textContent = numberFormat().format(Number(counts[key]) || 0);
      });
    };

    const showToast = (text, tone) => {
      if (!toastRegion || !text) return;
      const toast = document.createElement('div');
      toast.className = 'toast tone-' + (tone || 'info');
      toast.setAttribute('role', 'status');
      toast.textContent = text;
      toastRegion.appendChild(toast);
      window.setTimeout(() => { toast.remove(); }, 8000);
    };

    const poll = async () => {
      window.clearTimeout(timer);
      try {
        const response = await fetch(endpoint, {
          headers: { Accept: 'application/json', 'X-Requested-With': 'fetch' },
          credentials: 'same-origin',
          cache: 'no-store',
        });
        if (!response.ok) throw new Error('HTTP ' + response.status);
        const data = await response.json();
        failures = 0;
        apply(data);

        if (data.active === true) {
          wasActive = true;
          timer = window.setTimeout(poll, 2000);
          return;
        }

        if (wasActive) {
          wasActive = false;
          if (data.banner && data.banner.text) {
            showToast(data.banner.text, data.banner.tone || 'success');
          }
          if (registrar) {
            registrar.reload();
          } else {
            window.location.reload();
          }
        }
      } catch (error) {
        failures++;
        if (failures < 5) {
          timer = window.setTimeout(poll, 3000 + failures * 1500);
        }
      }
    };

    if (wasActive) {
      timer = window.setTimeout(poll, 800);
    }
  }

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
