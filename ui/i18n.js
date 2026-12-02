// Переводятся элементы интерфейса по языку браузера. Контент записей и текст
// согласия администратора не переводятся автоматически и не меняют язык поиска.
const russian = {
  'Your name':'Ваше имя', 'Email':'Email', 'Company (optional)':'Компания (необязательно)', 'Message (optional)':'Сообщение (необязательно)',
  'View on website':'Открыть на сайте', 'Request a sample':'Запросить сэмпл', 'Preparing request form…':'Готовим форму заявки…',
  'Sample requests are currently unavailable. You can contact the owner on the website.':'Заявки на сэмпл сейчас недоступны. Связаться с владельцем можно на сайте.',
  'Read privacy policy':'Прочитать политику конфиденциальности', 'Send request and get sample':'Отправить заявку и получить сэмпл',
  'Check the same request again':'Проверить эту же заявку повторно', 'Sending request…':'Отправляем заявку…',
  'The mail system accepted your request. Inbox arrival is not guaranteed.':'Почтовая система приняла заявку. Получение письма во входящие не гарантируется.',
  'Open sample':'Открыть сэмпл', 'The sample link is now available for this request.':'Для этой заявки теперь доступна ссылка на сэмпл.',
  'Could not confirm delivery. Check the same request before sending another.':'Не удалось подтвердить отправку. Проверьте эту же заявку, прежде чем отправлять новую.',
  'Catalogue results':'Результаты поиска', 'No matching public items. Try fewer search words.':'Подходящих публичных позиций нет. Попробуйте меньше слов для поиска.',
  'View details':'Подробнее', 'Loading card…':'Загружаем карточку…', 'More results are available. Ask your assistant for the next page.':'Есть ещё результаты. Попросите ассистента показать следующую страницу.',
  'Ask your assistant to find a catalogue item.':'Попросите ассистента найти позицию в каталоге.',
  'Open this card in a client that supports MCP Apps.':'Откройте карточку в клиенте с поддержкой MCP Apps.',
  'The host could not open this link.':'Клиент не смог открыть эту ссылку.', 'The operation could not be completed.':'Не удалось выполнить операцию.',
  'No catalogue item available.':'Позиция каталога недоступна.', 'Request not accepted.':'Заявка не принята.',
  'Check the request fields and try again.':'Проверьте поля заявки и повторите попытку.',
  'Find your next dataset':'Найдите подходящий датасет', 'Ask your assistant to search the catalogue.':'Попросите ассистента выполнить поиск по каталогу.'
};
export const locale = navigator.language?.toLowerCase().startsWith('ru') ? 'ru' : 'en';
export function t(value) { return locale === 'ru' ? russian[value] || value : value; }
