/* RowanWeb Agent Catalog — local assets only, data rendered as text. */
(() => {
  'use strict';
  const cfg = window.rwacAdmin;
  if (!cfg) return;
  const t = cfg.i18n;
  // settings — редактируемый черновик; saved — последний подтверждённый сервером снимок.
  // Предпросмотр использует saved, поэтому несохранённые поля не публикуются случайно.
  let settings = structuredClone(cfg.settings);
  settings.catalogs = {...settings.catalogs};
  let saved = structuredClone(settings);
  let dirty = false;
  let busy = false;
  const root = document.querySelector('.rwac');
  const form = document.querySelector('#rwac-settings');
  // Все значения из настроек/ответов вставляются как текст или известный атрибут.
  // Универсальной вставки HTML здесь нет: строки метаполей не становятся скриптами.
  function el(tag, attrs = {}, children = []) {
    const node = document.createElement(tag);
    for (const [key, value] of Object.entries(attrs)) {
      if (key === 'text') node.textContent = value;
      else if (key.startsWith('on')) node.addEventListener(key.slice(2), value);
      else if (key === 'checked') node.checked = Boolean(value);
      else if (key === 'value') node.value = value;
      else if (value !== false && value != null) node.setAttribute(key, value === true ? '' : value);
    }
    node.append(...children);
    return node;
  }
  function mark() {
    dirty = true;
    document.querySelector('#rwac-dirty').textContent = t.unsaved;
    const save = document.querySelector('#rwac-save');
    if (save) save.disabled = false;
  }
  function showResult(type, message) {
    document.querySelector('#rwac-result').replaceChildren(el('div', {class: `rwac-notice rwac-notice--${type}`, text: message}));
  }
  // Только same-origin admin-ajax с учётной сессией администратора и отдельным nonce.
  // Публичный MCP этой функцией не вызывается и такую сессию принимать не должен.
  async function post(action, data) {
    const body = new FormData(); body.set('action', `rwac_${action}`); body.set('nonce', cfg.nonce);
    for (const [key, value] of Object.entries(data)) body.set(key, value);
    const response = await fetch(cfg.ajaxUrl, {method: 'POST', credentials: 'same-origin', body});
    const json = await response.json();
    if (!response.ok || !json.success) throw new Error(json.data?.message || t.error);
    return json.data;
  }
  // Нативный dialog принадлежит плагину; закрытие разрешает Promise один раз.
  function confirmDialog(title, message) {
    return new Promise(resolve => {
      const dialog = el('dialog', {class: 'rwac-dialog'}, [el('h2', {text: title}), el('p', {text: message})]);
      const actions = el('div', {class: 'rwac-dialog-actions'}, [el('button', {type: 'button', class: 'button', text: t.cancel, onclick: () => dialog.close('cancel')}), el('button', {type: 'button', class: 'button button-primary', text: t.remove, onclick: () => dialog.close('remove')})]);
      dialog.append(actions); root.append(dialog);
      dialog.addEventListener('close', () => { const accepted = dialog.returnValue === 'remove'; dialog.remove(); resolve(accepted); }, {once: true});
      dialog.showModal();
    });
  }
  function inputField(label, value, update, attrs = {}) {
    const {hint, ...rest} = attrs;
    const input = el('input', {type: 'text', value, ...rest});
    input.addEventListener('input', () => { update(input.value); mark(); });
    const parts = [el('span', {text: label}), input];
    if (hint) parts.push(el('small', {class: 'rwac-hint', text: hint}));
    return el('label', {class: 'rwac-field'}, parts);
  }
  function textareaField(label, value, update, hint = '') {
    const input = el('textarea', {rows: 3, value});
    input.addEventListener('input', () => { update(input.value); mark(); });
    const parts = [el('span', {text: label}), input];
    if (hint) parts.push(el('small', {class: 'rwac-hint', text: hint}));
    return el('label', {class: 'rwac-field rwac-field--wide'}, parts);
  }
  function check(label, value, update) {
    const input = el('input', {type: 'checkbox', checked: value});
    input.addEventListener('change', () => { update(input.checked); mark(); });
    return el('label', {}, [input, el('span', {text: label})]);
  }
  function select(label, value, options, update) {
    const input = el('select', {}, options.map(o => el('option', {value: o.value, text: o.label})));
    input.value = value;
    input.addEventListener('change', () => { update(input.value); mark(); });
    return el('label', {class: 'rwac-field'}, [el('span', {text: label}), input]);
  }
  function parseIds(raw) {
    const list = Array.isArray(raw) ? raw : String(raw || '').split(/[\r\n,]+/);
    return [...new Set(list.map(v => parseInt(String(v).trim(), 10)).filter(n => Number.isInteger(n) && n > 0))];
  }
  function renderSummaries(c, box) {
    const ids = parseIds(c.ids);
    c.summaries = c.summaries || {};
    box.hidden = !ids.length;
    box.replaceChildren(
      el('h3', {text: t.summaries}),
      ...ids.map(id => textareaField(`#${id}`, c.summaries[id] || '', v => { c.summaries[id] = v; }))
    );
  }
  // Проверка повторителя для удобства редактирования; сервер всё равно нормализует
  // поля заново. Кнопка добавления блокируется, пока существует неполная строка.
  function validateRows(c, rows, add) {
    let invalid = false;
    const subOk = v => /^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/.test(String(v || ''));
    for (let i = 0; i < c.attributes.length; i++) {
      const f = c.attributes[i];
      const baseOk = /^[a-z0-9][a-z0-9_-]{0,47}$/.test(f.key) && /^[A-Za-z][A-Za-z0-9_-]{0,63}$/.test(f.meta_key) && f.label.trim() && f.meta_key !== c.sample_meta_key && c.attributes.filter(x => x.key === f.key).length === 1;
      const typeOk = f.type === 'scalar' || f.type === 'table_all' || (f.type === 'table' && String(f.row_label || '').trim()) || (f.type === 'flexible' && String(f.row_label || '').trim() && subOk(f.value_subfield)) || ((f.type === 'repeater' || f.type === 'repeater_table') && String(f.row_label || '').trim() && subOk(f.label_subfield) && subOk(f.value_subfield));
      const ok = baseOk && typeOk;
      rows.children[i].querySelector('.rwac-row-error').textContent = ok ? '' : t.invalid;
      invalid ||= !ok;
    }
    add.disabled = invalid || c.attributes.length >= 12;
    return !invalid;
  }
  function repeater(c) {
    const rows = el('div', {class: 'rwac-repeater'});
    const heading = el('h3', {text: `${t.cardColumn} (${c.attributes.length})`});
    const add = el('button', {type: 'button', class: 'button', text: `+ ${t.addField}`});
    const container = el('section', {class: 'rwac-builder-col rwac-field-editor'}, [el('div', {class: 'rwac-toolbar'}, [heading, add]), rows]);
    container.rwacValidate = () => validateRows(c, rows, add);
    container.rwacAddField = field => {
      if (c.attributes.length >= 12) return;
      const slugBase = String(field.key || 'field').toLowerCase().replace(/[^a-z0-9_-]+/g, '_').replace(/^[_-]+|[_-]+$/g, '').slice(0, 40) || 'field';
      let key = slugBase;
      let n = 2;
      while (c.attributes.some(x => x.key === key)) { key = `${slugBase.slice(0, 36)}_${n++}`; }
      c.attributes.push({key, label: field.label || key, meta_key: field.meta_key || '', type: field.type || 'scalar', row_label: field.row_label || '', label_subfield: field.label_subfield || '', value_subfield: field.value_subfield || ''});
      mark(); draw();
    };
    function draw() {
      heading.textContent = `${t.cardColumn} (${c.attributes.length})`;
      if (container.rwacOnChange) container.rwacOnChange();
      rows.replaceChildren(...c.attributes.map((f, i) => {
        const row = el('div', {class: 'rwac-repeater-row'});
        const rowLabelField = inputField(t.rowLabel, f.row_label || '', v => update('row_label', v), {maxlength: 80});
        const labelSubField = inputField(t.labelSubfield, f.label_subfield || '', v => update('label_subfield', v), {maxlength: 64});
        const valueSubField = inputField(t.valueSubfield, f.value_subfield || '', v => update('value_subfield', v), {maxlength: 64});
        const syncVisibility = () => {
          rowLabelField.hidden = f.type === 'scalar' || f.type === 'table_all';
          labelSubField.hidden = f.type !== 'repeater' && f.type !== 'repeater_table';
          valueSubField.hidden = f.type !== 'repeater' && f.type !== 'repeater_table' && f.type !== 'flexible';
        };
        const update = (key, value) => {
          f[key] = value;
          if (key === 'type') syncVisibility();
          validateRows(c, rows, add);
        };
        syncVisibility();
        row.append(
          inputField(t.key, f.key, v => update('key', v), {maxlength: 48}),
          inputField(t.label, f.label, v => update('label', v), {maxlength: 80}),
          inputField(t.meta, f.meta_key, v => update('meta_key', v), {maxlength: 64}),
          el('button', {type: 'button', class: 'button rwac-remove', text: '×', 'aria-label': t.remove, onclick: () => { c.attributes.splice(i, 1); mark(); draw(); }}),
          select(t.fieldType, f.type, [{value: 'scalar', label: t.scalar}, {value: 'table', label: t.table}, {value: 'table_all', label: t.tableAll}, {value: 'repeater', label: t.repeater}, {value: 'repeater_table', label: t.repeaterTable}, {value: 'flexible', label: t.flexible}], v => update('type', v)),
          rowLabelField, labelSubField, valueSubField,
          el('span', {class: 'rwac-row-error', role: 'status'})
        );
        return row;
      }));
      validateRows(c, rows, add);
    }
    add.addEventListener('click', () => { c.attributes.push({key: '', label: '', meta_key: '', type: 'scalar', row_label: '', label_subfield: '', value_subfield: ''}); mark(); draw(); rows.lastElementChild.querySelector('input').focus(); });
    draw(); return container;
  }
  function inspector(c, fieldEditor, onSummaryPick, onSamplePick) {
    const ids = parseIds(c.ids);
    const idInput = el('input', {type: 'number', min: '1', step: '1', value: ids[0] ? String(ids[0]) : ''});
    const scanBtn = el('button', {type: 'button', class: 'button', text: t.inspectBtn});
    const out = el('div', {class: 'rwac-inspect-result'});
    const hasField = (type, meta, rowLabel = '') => c.attributes.some(x => x.type === type && x.meta_key === meta && (x.row_label || '') === (rowLabel || ''));
    let syncButtons = [];
    fieldEditor.rwacOnChange = () => syncButtons.forEach(fn => fn());
    function addRow(text, meta, buttons) {
      return el('div', {class: 'rwac-inspect-row'}, [
        el('div', {class: 'rwac-inspect-info'}, [el('strong', {text}), el('span', {class: 'rwac-muted', text: meta})]),
        el('div', {class: 'rwac-inspect-actions'}, buttons)
      ]);
    }
    function groupBox(title, rows, extraBtn = null, rowFields = []) {
      if (!rows.length) return null;
      const summary = el('summary', {}, [el('span', {text: `${title} (${rows.length})`})]);
      if (rowFields.length) {
        const badge = el('span', {class: 'rwac-pill rwac-pill--good', text: t.addedCard, hidden: true});
        const syncBadge = () => {
          badge.hidden = !rowFields.every(f => hasField(f.type, f.meta_key, f.row_label || ''));
        };
        syncBadge();
        syncButtons.push(syncBadge);
        summary.append(badge);
      }
      if (extraBtn) {
        extraBtn.addEventListener('click', e => { e.preventDefault(); e.stopPropagation(); });
        summary.append(extraBtn);
      }
      return el('details', {class: 'rwac-group'}, [
        summary,
        el('div', {class: 'rwac-group-body'}, rows)
      ]);
    }
    function cardButton(field, customLabel = '') {
      const btn = el('button', {type: 'button', class: 'button'});
      const sync = () => {
        const exists = hasField(field.type, field.meta_key, field.row_label || '');
        btn.textContent = exists ? t.addedCard : (customLabel || t.addCard);
        btn.disabled = exists;
        btn.classList.toggle('rwac-added', exists);
      };
      sync();
      syncButtons.push(sync);
      btn.addEventListener('click', () => {
        if (hasField(field.type, field.meta_key, field.row_label || '')) return;
        fieldEditor.rwacAddField(field);
      });
      return btn;
    }
    scanBtn.addEventListener('click', async () => {
      const postId = parseInt(idInput.value, 10);
      if (!postId || postId < 1) { out.replaceChildren(el('p', {class: 'rwac-notice rwac-notice--bad', text: t.inspectId})); return; }
      scanBtn.disabled = true;
      syncButtons = [];
      out.replaceChildren(el('p', {class: 'rwac-muted', text: t.inspecting}));
      try {
        const data = await post('inspect', {post_id: String(postId), post_type: c.post_type});
        const p = data.post;
        const notes = [];
        notes.push(el('p', {class: `rwac-notice ${p.status === 'publish' && !p.has_password ? 'rwac-notice--good' : 'rwac-notice--warn'}`, text: `#${p.id} ${p.title} — ${p.status !== 'publish' ? t.inspectNotPublished : p.has_password ? t.inspectPassword : t.inspectReady}`}));
        if (!p.has_excerpt && (!c.summary_type || c.summary_type === 'excerpt')) notes.push(el('p', {class: 'rwac-notice rwac-notice--warn', text: t.inspectNoExcerpt}));
        const groups = [];
        const sampleRows = (data.samples || []).map(s => {
          const isSet = c.sample_meta_key === s.meta_key;
          const btn = el('button', {type: 'button', class: 'button', text: isSet ? t.addedSample : t.useSample, disabled: isSet});
          btn.addEventListener('click', () => {
            onSamplePick(s.meta_key);
            btn.textContent = t.addedSample;
            btn.disabled = true;
          });
          return addRow(s.meta_key, s.sample, [btn]);
        });
        if (sampleRows.length) groups.push(groupBox(t.groupSamples, sampleRows));
        const scalarFields = [];
        const scalarRows = (data.scalars || []).map(f => {
          const isSum = c.summary_type === 'scalar' && c.summary_meta_key === f.meta_key;
          const sumBtn = el('button', {type: 'button', class: 'button', text: isSum ? t.addedSummary : t.useSummary, disabled: isSum});
          sumBtn.addEventListener('click', () => {
            onSummaryPick('scalar', f.meta_key, '');
            sumBtn.textContent = t.addedSummary;
            sumBtn.disabled = true;
          });
          const fld = {key: f.meta_key, label: f.meta_key, meta_key: f.meta_key, type: 'scalar'};
          scalarFields.push(fld);
          return addRow(f.meta_key, f.sample, [cardButton(fld), sumBtn]);
        });
        if (scalarRows.length) groups.push(groupBox(t.groupScalars, scalarRows, null, scalarFields));
        for (const tbl of data.tables || []) {
          const tblFields = [];
          const rows = (tbl.rows || []).map(r => {
            const isSum = c.summary_type === 'table' && c.summary_meta_key === tbl.meta_key && (c.summary_row_label || '') === r.row_label;
            const sumBtn = el('button', {type: 'button', class: 'button', text: isSum ? t.addedSummary : t.useSummary, disabled: isSum});
            sumBtn.addEventListener('click', () => {
              onSummaryPick('table', tbl.meta_key, r.row_label);
              sumBtn.textContent = t.addedSummary;
              sumBtn.disabled = true;
            });
            const fld = {key: r.row_label, label: r.row_label, meta_key: tbl.meta_key, type: 'table', row_label: r.row_label};
            tblFields.push(fld);
            return addRow(r.row_label, r.sample, [cardButton(fld), sumBtn]);
          });
          if (rows.length) {
            const allBtn = cardButton({key: tbl.meta_key, label: tbl.meta_key, meta_key: tbl.meta_key, type: 'table_all'}, t.addTable);
            groups.push(groupBox(`${t.groupTable}: ${tbl.meta_key}`, rows, allBtn, tblFields));
          }
        }
        for (const rt of data.repeater_tables || []) {
          const rtFields = [];
          const rows = (rt.rows || []).map(r => {
            const fld = {key: r.row_label, label: r.row_label, meta_key: rt.meta_key, type: 'repeater_table', row_label: r.row_label, label_subfield: rt.label_subfield, value_subfield: rt.value_subfield};
            rtFields.push(fld);
            return addRow(r.row_label, r.sample, [cardButton(fld)]);
          });
          if (rows.length) groups.push(groupBox(`${t.groupRepeaterTable}: ${rt.meta_key}`, rows, null, rtFields));
        }
        for (const rep of data.repeaters || []) {
          const repFields = [];
          const rows = (rep.rows || []).map(r => {
            const fld = {key: r.row_label, label: r.row_label, meta_key: rep.meta_key, type: 'repeater', row_label: r.row_label, label_subfield: rep.label_subfield, value_subfield: rep.value_subfield};
            repFields.push(fld);
            return addRow(r.row_label, r.sample, [cardButton(fld)]);
          });
          if (rows.length) groups.push(groupBox(`${t.groupRepeater}: ${rep.meta_key}`, rows, null, repFields));
        }
        if (!groups.length) notes.push(el('p', {class: 'rwac-muted', text: t.inspectEmpty}));
        out.replaceChildren(...notes, ...groups);
      } catch (err) {
        out.replaceChildren(el('p', {class: 'rwac-notice rwac-notice--bad', text: err.message || t.error}));
      } finally { scanBtn.disabled = false; }
    });
    return el('section', {class: 'rwac-builder-col'}, [
      el('h3', {text: t.inspectColumn}),
      el('p', {class: 'rwac-muted', text: t.hintFields}),
      el('div', {class: 'rwac-inspect-bar'}, [el('label', {class: 'rwac-field'}, [el('span', {text: t.inspectId}), idInput]), scanBtn]),
      out
    ]);
  }
  // Рендерим черновик, не отправляя его на сервер. Удаление касается конфигурации,
  // а не записей CPT; окончательным оно станет только после Save settings.
  function renderCatalogs() {
    const values = Object.values(settings.catalogs);
    document.querySelector('#rwac-catalogs').replaceChildren(...(values.length ? values.map(c => {
      const title = el('h2', {text: c.name || c.id});
      const card = el('article', {class: 'rwac-card rwac-catalog'});
      card.append(el('div', {class: 'rwac-catalog-head'}, [title, el('button', {type: 'button', class: 'button', text: t.remove, onclick: async () => { if (await confirmDialog(t.removeTitle, t.removeBody)) { delete settings.catalogs[Object.keys(settings.catalogs).find(key => settings.catalogs[key] === c)]; mark(); renderCatalogs(); } }})]));
      const summariesBox = el('div', {class: 'rwac-subsection'});
      const idsField = inputField(t.ids, Array.isArray(c.ids) ? c.ids.join(', ') : c.ids, v => { c.ids = v; renderSummaries(c, summariesBox); }, {hint: t.hintIds});
      const syncScope = () => {
        idsField.hidden = Boolean(c.all_published);
        summariesBox.hidden = Boolean(c.all_published) || !parseIds(c.ids).length;
      };
      c.summary_type = c.summary_type || (c.summary_meta_key ? 'scalar' : 'excerpt');
      const summaryMetaField = inputField(t.summaryMeta, c.summary_meta_key || '', v => c.summary_meta_key = v, {maxlength: 64, hint: t.hintSummaryMeta});
      const summaryRowField = inputField(t.summaryRowLabel, c.summary_row_label || '', v => c.summary_row_label = v, {maxlength: 80});
      const summarySelect = select(t.summarySource, c.summary_type, [
        {value: 'excerpt', label: t.summaryExcerpt},
        {value: 'content', label: t.summaryContent},
        {value: 'scalar', label: t.summaryScalar},
        {value: 'table', label: t.summaryTable},
      ], v => { c.summary_type = v; syncSummary(); });
      const syncSummary = () => {
        summarySelect.querySelector('select').value = c.summary_type;
        summaryMetaField.hidden = c.summary_type === 'excerpt' || c.summary_type === 'content';
        summaryRowField.hidden = c.summary_type !== 'table';
      };
      card.append(el('div', {class: 'rwac-fields'}, [
        inputField(t.id, c.id, v => { c.id = v; }, {pattern: '[a-z0-9][a-z0-9_-]{0,47}', required: true, maxlength: 48, hint: t.hintId}),
        inputField(t.name, c.name, v => { c.name = v; title.textContent = v || c.id; }, {maxlength: 100, required: true}),
        select(t.postType, c.post_type, cfg.postTypes, v => c.post_type = v),
        select(t.scopeLabel, c.all_published ? 'all' : 'ids', [{value: 'ids', label: t.scopeIds}, {value: 'all', label: t.scopeAll}], v => { c.all_published = v === 'all'; syncScope(); }),
        idsField,
        summarySelect,
        summaryMetaField,
        summaryRowField,
        select(t.action, c.action, [{value: 'page_link', label: t.pageLink}, {value: 'gated_sample', label: t.gatedSample}], v => { c.action = v; requestSection.hidden = v !== 'gated_sample'; }),
      ]));
      const actionSelect = card.querySelector('.rwac-fields > label:last-child select');
      const sampleMetaField = inputField(t.sampleKey, c.sample_meta_key, v => c.sample_meta_key = v, {maxlength: 64});
      const fieldEditor = repeater(c);
      const inspectCol = inspector(c, fieldEditor, (type, meta, rowLabel) => {
        c.summary_type = type; c.summary_meta_key = meta; c.summary_row_label = rowLabel;
        summaryMetaField.querySelector('input').value = meta;
        summaryRowField.querySelector('input').value = rowLabel;
        syncSummary(); mark();
      }, meta => {
        c.sample_meta_key = meta; c.action = 'gated_sample';
        sampleMetaField.querySelector('input').value = meta;
        if (actionSelect) actionSelect.value = 'gated_sample';
        requestSection.hidden = false; mark();
      });
      const builder = el('section', {class: 'rwac-subsection rwac-builder'}, [inspectCol, fieldEditor]);
      card.append(check(t.reviewed, c.reviewed, v => c.reviewed = v), check(t.enabled, c.enabled, v => c.enabled = v), builder, summariesBox);
      renderSummaries(c, summariesBox);
      syncScope();
      syncSummary();
      const requestSection = el('section', {class: 'rwac-subsection', hidden: c.action !== 'gated_sample'}, [el('h3', {text: t.gatedSample}), check(t.requests, c.requests_enabled, v => c.requests_enabled = v), el('div', {class: 'rwac-fields'}, [inputField(t.recipient, c.email, v => c.email = v, {type: 'email'}), inputField(t.emailSubject, c.email_subject || '', v => c.email_subject = v, {maxlength: 150}), sampleMetaField, inputField(t.privacy, c.privacy_url, v => c.privacy_url = v, {type: 'url'}), textareaField(t.sampleOrigins, c.sample_origins.join('\n'), v => c.sample_origins = v, t.hintSampleOrigins), textareaField(t.consent, c.consent_label, v => c.consent_label = v)])]);
      card.append(requestSection); return card;
    }) : [el('div', {class: 'rwac-card rwac-empty', text: t.empty})]));
    const count = document.querySelector('[data-tab-count]'); count.textContent = values.length; count.hidden = !values.length;
    updatePreview();
  }
  // Список предпросмотра берётся из saved; новые несохранённые каталоги пока недоступны.
  function updatePreview() {
    const items = Object.values(saved.catalogs);
    const select = document.querySelector('#rwac-preview-catalog');
    select.replaceChildren(...items.map(c => el('option', {value: c.id, text: c.name || c.id})));
    select.disabled = !items.length; document.querySelector('#rwac-query').disabled = !items.length; document.querySelector('#rwac-preview').disabled = !items.length;
    if (!items.length) document.querySelector('#rwac-preview-result').replaceChildren(el('div', {class: 'rwac-card rwac-empty', text: t.addFirst}));
  }
  function renderStatus() {
    const status = document.querySelector('#rwac-endpoint-status');
    status.className = `rwac-pill rwac-pill--${saved.enabled ? 'good' : 'mute'}`;
    status.textContent = saved.enabled ? 'MCP · ON' : 'MCP · OFF';
    const list = document.querySelector('#rwac-checklist');
    if (!list) return;
    const active = Object.values(saved.catalogs || {}).filter(c => c.enabled && c.reviewed);
    const needDelivery = active.some(c => c.action === 'gated_sample');
    const deliveryReady = !needDelivery || (!cfg.local && saved.delivery_enabled && active.some(c => c.action === 'gated_sample' && c.requests_enabled && c.email && c.sample_meta_key && c.privacy_url && c.consent_label));
    const endpointUrl = document.querySelector('#rwac-endpoint')?.value || '';
    const items = [
      [!cfg.local && endpointUrl.startsWith('https://'), t.checkHttps],
      [Boolean(saved.enabled), t.checkMcp],
      [active.length > 0, t.checkCatalog],
      [deliveryReady, needDelivery ? t.checkDelivery : t.checkDeliveryNa],
    ];
    list.replaceChildren(...items.map(([ok, label]) => el('li', {class: ok ? 'is-ok' : 'is-warn'}, [el('span', {class: 'rwac-check-mark', text: ok ? '✓' : '•', 'aria-hidden': 'true'}), el('span', {text: label})])));
  }
  // После асинхронного действия восстанавливаем не только доступность контролов,
  // но и ограничения повторителей: нельзя разблокировать Add для ошибочной строки.
  function lock(locked) {
    busy = locked;
    form.querySelectorAll('button,input,select,textarea').forEach(b => b.disabled = locked);
    if (!locked) {
      updatePreview();
      form.querySelectorAll('.rwac-field-editor').forEach(editor => editor.rwacValidate());
      const save = document.querySelector('#rwac-save');
      if (save) save.disabled = !dirty;
    }
  }
  document.querySelector('#rwac-enabled').checked = settings.enabled;
  document.querySelector('#rwac-delivery-enabled').checked = settings.delivery_enabled;
  document.querySelector('#rwac-origins').value = settings.origins.join('\n');
  for (const [id, key] of [['rwac-enabled', 'enabled'], ['rwac-delivery-enabled', 'delivery_enabled']]) document.getElementById(id).addEventListener('change', e => { settings[key] = e.target.checked; mark(); });
  document.querySelector('#rwac-origins').addEventListener('input', e => { settings.origins = e.target.value; mark(); });
  function openTab(name, updateHash = true) {
    if (!document.querySelector(`[data-tab="${name}"]`)) return;
    document.querySelectorAll('[data-tab]').forEach(tab => tab.setAttribute('aria-selected', String(tab.dataset.tab === name)));
    document.querySelectorAll('[data-panel]').forEach(p => p.hidden = p.dataset.panel !== name);
    if (updateHash && history.replaceState) history.replaceState(null, '', `#tab=${name}`);
  }
  document.querySelectorAll('[data-tab]').forEach(tab => tab.addEventListener('click', () => openTab(tab.dataset.tab)));
  const initialTab = location.hash.match(/^#tab=(overview|catalogs|preview)$/);
  if (initialTab) openTab(initialTab[1], false);
  form.addEventListener('invalid', event => {
    const panel = event.target.closest('[data-panel]');
    if (panel) document.querySelector(`[data-tab="${panel.dataset.panel}"]`).click();
  }, true);
  document.querySelector('#rwac-add').addEventListener('click', () => {
    let n = 1; while (settings.catalogs[`catalog-${n}`]) n++;
    const id = `catalog-${n}`;
    settings.catalogs[id] = {id, name: '', post_type: cfg.postTypes[0]?.value || '', ids: [], enabled: false, reviewed: false, all_published: false, action: 'page_link', email: '', email_subject: '', requests_enabled: false, sample_meta_key: '', sample_origins: [], summary_type: 'excerpt', summary_meta_key: '', summary_row_label: '', privacy_url: '', consent_label: '', attributes: [], summaries: {}};
    mark(); renderCatalogs();
    document.querySelector('#rwac-catalogs article:last-child input').focus();
  });
  // Один запрос сохраняет весь черновик. Только подтверждённый ответ заменяет saved
  // и снимает dirty; при ошибке введённые значения остаются у администратора.
  form.addEventListener('submit', async event => {
    event.preventDefault(); if (busy || !form.reportValidity()) return;
    const ids = Object.values(settings.catalogs).map(c => c.id);
    if (new Set(ids).size !== ids.length || document.querySelector('.rwac-row-error:not(:empty)')) { showResult('bad', t.invalid); return; }
    settings.catalogs = Object.fromEntries(Object.values(settings.catalogs).map(c => [c.id, c]));
    lock(true); showResult('warn', t.saving);
    try { const data = await post('save', {settings: JSON.stringify(settings)}); settings = structuredClone(data.settings); settings.catalogs = {...settings.catalogs}; saved = structuredClone(settings); dirty = false; document.querySelector('#rwac-dirty').textContent = ''; renderCatalogs(); renderStatus(); showResult('good', cfg.local ? `${data.message} ${t.noticeLocal}` : data.message); }
    catch (error) { showResult('bad', error.message || t.error); }
    finally { lock(false); }
  });
  async function runPreview(cursor = '') {
    lock(true); showResult('warn', t.previewing);
    const out = document.querySelector('#rwac-preview-result');
    try {
      const data = await post('preview', {
        catalog_id: document.querySelector('#rwac-preview-catalog').value,
        query: document.querySelector('#rwac-query').value,
        cursor
      });
      const cards = data.items.map(item => {
        const parts = [el('h2', {text: item.title}), el('p', {text: item.summary}), el('a', {href: safeURL(item.page_url), target: '_blank', rel: 'noopener noreferrer', text: item.page_url})];
        if (Array.isArray(item.attributes) && item.attributes.length) {
          parts.push(el('dl', {class: 'rwac-preview-attrs'}, item.attributes.flatMap(a => [el('dt', {text: a.label}), el('dd', {text: a.value || '—'})])));
        }
        const badgeMap = {ready: ['good', t.previewSampleReady], origin_blocked: ['bad', t.previewSampleBlocked], missing: ['warn', t.previewSampleMissing], disabled: ['mute', t.previewSampleDisabled]};
        if (badgeMap[item.sample_status]) {
          const [tone, label] = badgeMap[item.sample_status];
          parts.push(el('span', {class: `rwac-pill rwac-pill--${tone}`, text: label}));
        }
        return el('article', {class: 'rwac-card'}, parts);
      });
      let grid = cursor ? out.querySelector('.rwac-preview-grid') : null;
      if (!grid) {
        grid = el('div', {class: 'rwac-preview-grid'}, cards.length ? cards : [el('p', {class: 'rwac-card rwac-empty', text: t.noItems})]);
        out.replaceChildren(grid);
      } else {
        grid.append(...cards);
      }
      const oldMore = out.querySelector('.rwac-preview-more');
      if (oldMore) oldMore.remove();
      if (data.has_more && data.next_cursor) {
        out.append(el('div', {class: 'rwac-savebar rwac-preview-more'}, [el('button', {type: 'button', class: 'button', text: t.loadMore, onclick: () => runPreview(data.next_cursor)})]));
      }
      showResult('good', `${grid.querySelectorAll('article').length} ${t.preview}`);
    } catch (error) { showResult('bad', error.message || t.error); }
    finally { lock(false); }
  }
  document.querySelector('#rwac-preview').addEventListener('click', () => runPreview(''));
  function safeURL(value) { try { const u = new URL(value); return u.protocol === 'https:' && !u.username && !u.password ? u.href : '#'; } catch { return '#'; } }
  window.addEventListener('beforeunload', event => { if (dirty) { event.preventDefault(); event.returnValue = ''; } });
  const copyBtn = document.querySelector('#rwac-copy-url');
  if (copyBtn) {
    copyBtn.addEventListener('click', async () => {
      const input = document.querySelector('#rwac-endpoint');
      if (!input) return;
      try { await navigator.clipboard.writeText(input.value); }
      catch { input.select(); document.execCommand('copy'); }
      copyBtn.textContent = t.copied;
      setTimeout(() => { copyBtn.textContent = t.copy; }, 2000);
    });
  }
  renderCatalogs(); renderStatus();
})();
