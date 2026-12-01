// Super Admin: Razorpay keys and Smart Collect switches.
// Secrets are write-only: the server never returns them, and this script never stores them.
(function () {
  const SRC = { DB: 'Saved in CBS (encrypted)', ENV: 'From server .env', NONE: 'Not set' };
  let initialFlags = {};

  function resetBtn(name, source) {
    return source === 'DB'
      ? `<button class="btn small danger" type="button" data-rzp-reset="${esc(name)}">Reset to .env</button>`
      : '';
  }

  async function rzpLoad() {
    const d = await api('/api/superadmin/razorpay/settings');
    const notes = [];
    if (!d.table_ready) notes.push('Run bin/migrate_razorpay_settings.php on the server before saving here.');
    if (!d.app_secret_ok) notes.push('APP_SECRET in .env is missing or shorter than 32 characters. Secrets cannot be saved until it is set.');
    qs('#rzp-notes').innerHTML = notes.map(n => `<p class="note"><b>${esc(n)}</b></p>`).join('');

    const rows = [
      { item: 'Key ID', value: d.key_id.configured ? d.key_id.masked : 'Not set', source: SRC[d.key_id.source], reset: resetBtn('RAZORPAY_KEY_ID', d.key_id.source) },
      { item: 'Key Secret', value: d.key_secret.configured ? 'Set (hidden)' : 'Not set', source: SRC[d.key_secret.source], reset: resetBtn('RAZORPAY_KEY_SECRET', d.key_secret.source) },
      { item: 'Webhook Secret', value: d.webhook_secret.configured ? 'Set (hidden)' : 'Not set', source: SRC[d.webhook_secret.source], reset: resetBtn('RAZORPAY_WEBHOOK_SECRET', d.webhook_secret.source) },
      { item: 'Payment Links', value: d.payment_links_enabled.enabled ? 'On' : 'Off', source: SRC[d.payment_links_enabled.source], reset: resetBtn('RAZORPAY_PAYMENT_LINKS_ENABLED', d.payment_links_enabled.source) },
      { item: 'Smart Collect virtual accounts', value: d.virtual_accounts_enabled.enabled ? 'On' : 'Off', source: SRC[d.virtual_accounts_enabled.source], reset: resetBtn('RAZORPAY_VIRTUAL_ACCOUNTS_ENABLED', d.virtual_accounts_enabled.source) },
      { item: 'Webhook URL (register in Razorpay)', value: d.webhook.webhook_url, source: '', reset: '' },
      { item: 'Webhook URL (alternate)', value: d.webhook.webhook_url_alt, source: '', reset: '' },
    ];
    qs('#rzp-status').innerHTML = table(rows, [
      ['Setting', 'item'],
      ['Current value', 'value'],
      ['Source', 'source'],
      ['Action', 'reset', v => v || ''],
    ], 'No data');

    // Show the flags' current effective value in the form, and remember it to detect real changes on save.
    const form = qs('#rzp-form');
    initialFlags = {
      RAZORPAY_PAYMENT_LINKS_ENABLED: d.payment_links_enabled.enabled ? 'true' : 'false',
      RAZORPAY_VIRTUAL_ACCOUNTS_ENABLED: d.virtual_accounts_enabled.enabled ? 'true' : 'false',
      RAZORPAY_VA_AUTO_PROVISION: d.va_auto_provision && d.va_auto_provision.enabled ? 'true' : 'false',
    };
    form.elements.RAZORPAY_PAYMENT_LINKS_ENABLED.value = initialFlags.RAZORPAY_PAYMENT_LINKS_ENABLED;
    form.elements.RAZORPAY_VIRTUAL_ACCOUNTS_ENABLED.value = initialFlags.RAZORPAY_VIRTUAL_ACCOUNTS_ENABLED;
    if (form.elements.RAZORPAY_VA_AUTO_PROVISION) form.elements.RAZORPAY_VA_AUTO_PROVISION.value = initialFlags.RAZORPAY_VA_AUTO_PROVISION;

    qsa('[data-rzp-reset]').forEach(b => b.addEventListener('click', async () => {
      const name = b.dataset.rzpReset;
      if (!confirm(`Remove the value saved in CBS for ${name}? CBS will use the .env value instead.`)) return;
      try {
        await api('/api/superadmin/razorpay/settings', { method: 'POST', body: JSON.stringify({ clear: [name] }) });
        toast('Reset to .env value');
        await rzpLoad();
      } catch (e) { toast(e.message); }
    }));
  }

  async function rzpSave(e) {
    e.preventDefault();
    const form = e.currentTarget;
    const body = {};
    for (const [k, v] of new FormData(form).entries()) {
      if (['RAZORPAY_KEY_ID', 'RAZORPAY_KEY_SECRET', 'RAZORPAY_WEBHOOK_SECRET'].includes(k)) {
        if (String(v).trim() !== '') body[k] = String(v).trim(); // blank = keep current
      }
    }
    // Send a flag only when the admin changed it, so saving keys never flips a switch by accident.
    for (const k of ['RAZORPAY_PAYMENT_LINKS_ENABLED', 'RAZORPAY_VIRTUAL_ACCOUNTS_ENABLED', 'RAZORPAY_VA_AUTO_PROVISION']) {
      if (form.elements[k] && form.elements[k].value !== initialFlags[k]) body[k] = form.elements[k].value;
    }
    if (Object.keys(body).length === 0) { toast('Nothing to save'); return; }
    if (body.RAZORPAY_PAYMENT_LINKS_ENABLED || body.RAZORPAY_VIRTUAL_ACCOUNTS_ENABLED || body.RAZORPAY_VA_AUTO_PROVISION) {
      if (!confirm('Turning a Razorpay switch on or off changes live collections. Continue?')) return;
    }
    try {
      await api('/api/superadmin/razorpay/settings', { method: 'POST', body: JSON.stringify(body) });
      form.querySelectorAll('input[type="password"], input[name="RAZORPAY_KEY_ID"]').forEach(i => { i.value = ''; });
      toast('Razorpay settings saved');
      await rzpLoad();
    } catch (err) { toast(err.message); }
  }

  async function rzpVaLoad() {
    const el = qs('#rzp-va-table');
    if (!el) return;
    const [accounts, status] = await Promise.all([
      api('/api/superadmin/cam/all-accounts'),
      api('/api/superadmin/razorpay/smart-collect/status')
    ]);
    const picker = qs('#rzp-va-account');
    const eligible = (accounts.data || []).filter(a =>
      String(a.status || '').toUpperCase() === 'ACTIVE' &&
      ['SAVING', 'SAVINGS', 'CURRENT', 'CD'].includes(String(a.account_type || '').toUpperCase()));
    const previous = picker.value;
    picker.innerHTML = '<option value="">Select account…</option>' + eligible.map(a =>
      `<option value="${Number(a.id)}">${esc(a.account_no)} · ${esc(a.customer_name)} · ${esc(a.account_type)} · ${esc(a.branch_code || '')}</option>`).join('');
    picker.value = previous;
    el.innerHTML = table(status.data || [], [
      ['Account', 'account_no'], ['Type', 'account_type'], ['Branch', 'branch_id'],
      ['Razorpay Bank VA', 'va_account_number'], ['IFSC', 'ifsc'],
      ['VA Status', 'status', v => statusBadge(v)],
      ['Last Sync', 'last_success_epoch', v => v ? new Date(Number(v) * 1000).toLocaleString() : 'Not yet synced'],
      ['Sync Status', 'last_status', v => esc(v || 'NEW')],
      ['Error / Review', 'last_error', v => esc(v || '')]
    ], 'No Smart Collect VAs created yet.');
  }

  async function rzpVaCreate(e) {
    e.preventDefault();
    const manual = String(qs('#rzp-va-account-id').value || '').trim();
    const selected = String(qs('#rzp-va-account').value || '').trim();
    const id = manual || selected;
    if (!/^[1-9][0-9]*$/.test(id)) return toast('Choose a Savings / Current CBS account');
    if (!confirm('Create or view a REAL Razorpay Smart Collect VA for CBS Account ID ' + id + '? Check provider charges and approval.')) return;
    try {
      const url = '/api/superadmin/razorpay/virtual-accounts/' + encodeURIComponent(id);
      const existing = await api(url);
      const result = existing && existing.status === 'ACTIVE' ? existing
        : await api(url, { method: 'POST', body: '{}' });
      qs('#rzp-va-message').textContent = 'CBS account ' + result.account_no +
        ' · ' + result.account_type + ' · Razorpay VA: ' + (result.va_account_number || 'pending') +
        ' · IFSC: ' + (result.ifsc || '-') + ' · ' + result.status;
      await rzpVaLoad();
    } catch (err) { toast(err.message); }
  }

  // ---- Smart Collect V2: all products (loans, Daily Finance, Group, RD/FD) ----
  const TYPE_LABEL = { ACCOUNT: 'Savings / Current', LOAN: 'Loan / Daily Finance', GROUP: 'Group', PRODUCT_DEPOSIT: 'RD / FD' };

  async function rzpV2Load() {
    if (!qs('#rzp-v2-table')) return;
    const [ov, ex] = await Promise.all([
      api('/api/superadmin/razorpay/va/overview'),
      api('/api/superadmin/razorpay/va/exceptions')
    ]);
    qs('#rzp-v2-table').innerHTML = table(ov.mappings || [], [
      ['Product', 'target_type', v => esc(TYPE_LABEL[v] || v)],
      ['CBS reference', 'target_ref'], ['Kind', 'product_kind'], ['Branch', 'branch_id'],
      ['Razorpay VA', 'va_account_number'], ['IFSC', 'ifsc'],
      ['Status', 'status', v => statusBadge(v)],
      ['Last sync', 'last_success_epoch', v => v ? new Date(Number(v) * 1000).toLocaleString() : 'Not yet'],
      ['Sync', 'last_status', v => esc(v || 'NEW')],
      ['Error', 'error_code', v => esc(v || '')]
    ], 'No virtual accounts yet.');
    qs('#rzp-v2-queue').innerHTML = table(ov.queue || [], [
      ['Product', 'target_type', v => esc(TYPE_LABEL[v] || v)], ['ID', 'target_id'], ['Status', 'status', v => statusBadge(v)],
      ['Attempts', 'attempts'], ['Next try', 'next_attempt_at'], ['Last error', 'last_error', v => esc(v || '')]
    ], 'Nothing waiting.');
    qs('#rzp-v2-exc').innerHTML = table(ex.data || [], [
      ['#', 'id'], ['Kind', 'kind'], ['Payment / refund', 'external_ref'], ['VA', 'rzp_va_id', v => esc(v || '')],
      ['Amount (paise)', 'amount_paise', v => esc(v == null ? '' : v)], ['Detail', 'detail', v => esc(v || '')],
      ['Status', 'status', v => statusBadge(v)], ['Proposal', 'proposal_note', v => esc(v || '')],
      ['Action', 'id', (id, r) => r.status === 'OPEN' ? `<button class="btn small" data-rzp-exc-propose="${Number(id)}">Propose resolution</button>`
        : r.status === 'PROPOSED' ? `<button class="btn small primary" data-rzp-exc-approve="${Number(id)}">Approve (different user)</button>` : '']
    ], 'No exceptions.');
    qsa('[data-rzp-exc-propose]').forEach(b => b.addEventListener('click', async () => {
      const note = prompt('How will this be handled? (minimum 8 characters)');
      if (!note) return;
      try { await api('/api/superadmin/razorpay/va/exceptions/' + Number(b.dataset.rzpExcPropose) + '/propose', { method: 'POST', body: JSON.stringify({ note }) }); toast('Proposal saved'); await rzpV2Load(); }
      catch (e) { toast(e.message); }
    }));
    qsa('[data-rzp-exc-approve]').forEach(b => b.addEventListener('click', async () => {
      if (!confirm('Approve this resolution? A different user than the proposer must approve.')) return;
      try { await api('/api/superadmin/razorpay/va/exceptions/' + Number(b.dataset.rzpExcApprove) + '/approve', { method: 'POST', body: '{}' }); toast('Approved and closed'); await rzpV2Load(); }
      catch (e) { toast(e.message); }
    }));
  }

  async function rzpV2Create(e) {
    e.preventDefault();
    const type = qs('#rzp-v2-type').value, id = String(qs('#rzp-v2-id').value || '').trim();
    if (!/^[1-9][0-9]*$/.test(id)) return toast('Enter the CBS numeric ID');
    if (!confirm('Create or view a REAL Razorpay virtual account for ' + (TYPE_LABEL[type] || type) + ' #' + id + '? Check provider approval and charges.')) return;
    try {
      const r = await api('/api/superadmin/razorpay/va/provision', { method: 'POST', body: JSON.stringify({ target_type: type, target_id: Number(id) }) });
      qs('#rzp-v2-message').textContent = (r.target_ref || r.account_no || '#' + id) + ' · Razorpay VA: ' + (r.va_account_number || 'pending') + ' · IFSC: ' + (r.ifsc || '-') + ' · ' + r.status;
      await rzpV2Load();
    } catch (err) { toast(err.message); await rzpV2Load().catch(() => {}); }
  }

  async function rzpV2Scan() {
    if (!confirm('Detect every eligible record without a virtual account and create them now (provider calls are rate-limited)?')) return;
    try {
      const r = await api('/api/superadmin/razorpay/va/scan', { method: 'POST', body: '{}' });
      qs('#rzp-v2-message').textContent = 'Queued ' + r.queued + ' · tried ' + r.run.tried + ' · created ' + r.run.done + ' · skipped ' + r.run.skipped + ' · retry later ' + r.run.pending + ' · failed ' + r.run.failed;
      await rzpV2Load();
    } catch (err) { toast(err.message); }
  }

  document.addEventListener('DOMContentLoaded', () => {
    qs('#rzp-v2-form')?.addEventListener('submit', rzpV2Create);
    qs('#rzp-v2-scan')?.addEventListener('click', () => rzpV2Scan());
    qs('#rzp-v2-refresh')?.addEventListener('click', () => rzpV2Load().catch(err => toast(err.message)));
    qsa('[data-nav="razorpay-keys"]').forEach(b => b.addEventListener('click', () => (async () => { await rzpLoad(); await rzpVaLoad(); await rzpV2Load(); })().catch(err => toast(err.message))));
    qs('#rzp-refresh')?.addEventListener('click', () => (async () => { await rzpLoad(); await rzpVaLoad(); await rzpV2Load(); })().catch(err => toast(err.message)));
    qs('#rzp-va-refresh')?.addEventListener('click', () => rzpVaLoad().catch(err => toast(err.message)));
    qs('#rzp-va-form')?.addEventListener('submit', rzpVaCreate);
    qs('#rzp-form')?.addEventListener('submit', rzpSave);
  });
})();
