import { App } from '@modelcontextprotocol/ext-apps';
import {t, locale} from './i18n.js';

// Этот модуль живёт в iframe AI-клиента, а не в WordPress-админке.
// Обращения к серверу и открытие ссылок идут через MCP Apps host, без fetch к сайту.
const app = new App({name: 'RowanWeb Agent Catalog', version: '0.1.0'});
const root = document.querySelector('#content');
const status = document.querySelector('#status');
document.documentElement.lang = locale;
root.querySelector('h1').textContent = t('Find your next dataset');
root.querySelector('p').textContent = t('Ask your assistant to search the catalogue.');
let selected;
let request;
// Смена карточки увеличивает generation. Запоздавший ответ старой операции
// не должен изменить новую карточку или вернуть ранее показанную ссылку на сэмпл.
let generation = 0;
let pending;

// Данные каталога остаются текстом. Создаваемые теги и обработчики задаёт наш код.
function el(tag, attrs = {}, children = []) {
  const node = document.createElement(tag);
  for (const [key, value] of Object.entries(attrs)) {
    if (key === 'text') node.textContent = value;
    else if (key.startsWith('on')) node.addEventListener(key.slice(2), value);
    else if (value !== false && value != null) node.setAttribute(key, value === true ? '' : value);
  }
  node.append(...children); return node;
}
function url(value) {
  try { const u = new URL(value); return u.protocol === 'https:' && !u.username && !u.password ? u.href : ''; } catch { return ''; }
}
// URL дополнительно проверяется в браузере, а переход выполняет host через openLink.
// Серверный allowlist origins остаётся основной политикой допуска адресов.
async function open(value) {
  const checked = url(value); if (!checked) return;
  try { const result = await app.openLink({url: checked}); if (result?.isError) throw new Error(); }
  catch { status.textContent = t('The host could not open this link.'); }
}
function message(result) {
  try { return JSON.parse(result.content?.find(c => c.type === 'text')?.text || '{}').message || 'The operation could not be completed.'; }
  catch { return 'The operation could not be completed.'; }
}
// Клиенту доступны только tools своего MCP-сервера; WP cookie/nonce здесь не нужны.
async function call(name, args) {
  const result = await app.callServerTool({name, arguments: args});
  if (result.isError || !result.structuredContent) throw new Error(message(result));
  return result.structuredContent;
}
function button(text, handler, extra = {}) { return el('button', {type: 'button', text:t(text), onclick: handler, ...extra}); }
function clear() { generation++; request = undefined; pending = undefined; status.textContent = t(''); root.replaceChildren(); }
// Новая карточка сбрасывает форму, payload повтора и доступный ранее сэмпл.
function showItem(item) {
  clear(); selected = item;
  if (!item.catalog_id || !item.item_id || !item.title) { status.textContent = t('No catalogue item available.'); return; }
  const attrs = el('dl');
  for (const a of (item.attributes || []).slice(0, 12)) attrs.append(el('dt', {text: a.label}), el('dd', {text: a.value}));
  const actions = el('div', {class: 'actions'}, [button('View on website', () => open(item.page_url), {class: 'secondary'})]);
  if (item.action?.type === 'gated_sample') actions.append(button('Request a sample', async event => {
    const current = generation; const clicked = event.currentTarget; clicked.disabled = true; status.textContent = t('Preparing request form…');
    try {
      const data = await call('get_item_action', {catalog_id: item.catalog_id, item_id: item.item_id});
      if (current !== generation) return;
      if (!data.request || data.action?.request_enabled !== true) { status.textContent = t('Sample requests are currently unavailable. You can contact the owner on the website.'); return; }
      request = data.request; drawForm(item, current); status.textContent = t('');
    } catch (error) { if (current === generation) status.textContent = error.message; }
    finally { if (current === generation) clicked.disabled = false; }
  }));
  root.append(el('h1', {text: item.title}), el('p', {text: item.summary || ''}), attrs, actions, el('section', {id: 'request'}));
}
// Форма строится только после отдельного get_item_action с серверным token.
// Согласие и данные проверяются и в UI, и повторно сервисом Requests на сервере.
function drawForm(item, current) {
  const form = el('form');
  const inputs = {};
  for (const [name, label, type, max, required] of [['name','Your name','text',100,true], ['email','Email','email',254,true], ['company','Company (optional)','text',150,false], ['message','Message (optional)','text',1000,false]]) {
    inputs[name] = el(name === 'message' ? 'textarea' : 'input', {type, name, maxlength: max, required, autocomplete: name === 'name' ? 'name' : name === 'email' ? 'email' : 'organization'});
    form.append(el('label', {}, [el('span', {text:t(label)}), inputs[name]]));
  }
  const honeypot = el('input', {type:'text', name:'website', tabindex:'-1', autocomplete:'off', 'aria-hidden':true});
  form.append(el('div', {class:'honeypot'}, [honeypot]));
  const consent = el('input', {type:'checkbox', required:true});
  form.append(el('label', {class:'consent'}, [consent, el('span', {text: request.consent_label})]));
  if (url(request.privacy_url)) form.append(button('Read privacy policy', () => open(request.privacy_url), {class:'secondary'}));
  // MCP Apps hosts can sandbox native form submissions. Use an explicit UI action.
  const submit = el('button', {type:'button', text:t('Send request and get sample'), disabled:true});
  const retry = button('Check the same request again', () => send(), {class:'secondary', hidden:true});
  form.append(submit, retry);
  const token = request.token;
  // Задержка интерфейса лишь повторяет минимальный возраст формы. Обойти её в JS
  // недостаточно: сервер проверяет время подписанного токена независимо от UI.
  setTimeout(() => { if (current === generation) submit.disabled = false; }, Math.max(3, request.minimum_wait_seconds || 3) * 1000);
  // pending фиксируется при первой попытке. После потери ответа повтор отправляет
  // точно те же данные и token, чтобы сервер мог вернуть receipt без второго письма.
  async function send() {
    if (!pending && !form.reportValidity()) return;
    // Preserve identical payload/token after a timeout; never automatically send a fresh request.
    if (!pending) pending = {catalog_id:item.catalog_id, item_id:item.item_id, token, name:inputs.name.value.trim(), email:inputs.email.value.trim(), company:inputs.company.value.trim(), message:inputs.message.value, consent:consent.checked, website:honeypot.value};
    submit.disabled = true; retry.hidden = true;
    for (const input of Object.values(inputs)) input.disabled = true;
    consent.disabled = true; status.textContent = t('Sending request…');
    try {
      const data = await call('submit_request', pending);
      if (current !== generation) return;
      if (data.status !== 'accepted' || data.catalog_id !== item.catalog_id || data.item_id !== item.item_id || !url(data.sample_url)) throw new Error('Request not accepted.');
      status.textContent = t('The mail system accepted your request. Inbox arrival is not guaranteed.');
      form.replaceChildren(button('Open sample', () => open(data.sample_url)), el('p', {text:t('The sample link is now available for this request.')}));
    } catch (error) {
      if (current !== generation) return;
      status.textContent = error.message || 'Could not confirm delivery. Check the same request before sending another.';
      retry.hidden = false;
    }
  }
  submit.addEventListener('click', () => send());
  form.addEventListener('submit', event => event.preventDefault());
  form.addEventListener('keydown', event => { if (event.key === 'Enter' && event.target.tagName !== 'TEXTAREA') { event.preventDefault(); if (!submit.disabled) send(); } });
  document.querySelector('#request').replaceChildren(form);
}
// Первичный tool result может быть выдачей, карточкой либо описанием действия.
// Карточка не ранжирует позиции и не придумывает отсутствующие характеристики.
function render(data) {
  if (Array.isArray(data.items)) {
    clear(); selected = undefined;
    root.append(el('h1', {text:t('Catalogue results')}));
    if (!data.items.length) root.append(el('p', {text:t('No matching public items. Try fewer search words.')}));
    for (const item of data.items) root.append(el('article', {}, [el('h2', {text:item.title}), el('p', {text:item.summary}), button('View details', async () => {
      const current = generation; status.textContent = t('Loading card…');
      try { const card = await call('get_item', {catalog_id:data.catalog_id, item_id:item.item_id}); if (current === generation) showItem(card); }
      catch (error) { if (current === generation) status.textContent = error.message; }
    })]));
    // Cursor is bound to the original query. The host retains search arguments, so pagination stays conversational.
    if (data.has_more) root.append(el('p', {text:t('More results are available. Ask your assistant for the next page.')}));
  } else if (data.title && data.item_id) showItem(data);
  else if (data.action && data.item_id) {
    const current = generation;
    call('get_item', {catalog_id:data.catalog_id, item_id:data.item_id}).then(item => { if (current === generation) showItem(item); }).catch(error => status.textContent = error.message);
  } else { clear(); selected = undefined; status.textContent = t('Ask your assistant to find a catalogue item.'); }
}
// Host передаёт результат инструмента отдельно от исходного статического HTML.
// При teardown старые асинхронные операции становятся неактуальными.
app.ontoolresult = result => { if (result.isError) { clear(); status.textContent = message(result); } else render(result.structuredContent || {}); };
app.onteardown = async () => { generation++; return {}; };
app.connect().catch(() => { status.textContent = t('Open this card in a client that supports MCP Apps.'); });
