/* Newest offers of one category on /domy/, /dzialki/, /lokale-komercyjne/ and /mieszkania/.
   The section's markup comes from property-page.js; offers come from api/offers.php. */
(() => {
  const section = document.getElementById('category-offers');
  if (!section) return;
  const lang = ['pl', 'en', 'uk', 'ru'].includes(window.MAZUR_LANG) ? window.MAZUR_LANG : 'pl';
  const copy = {
    pl: { rooms: 'Pokoje', plot: 'działka', month: ' / mies.', all: 'Zobacz wszystkie oferty', empty: 'Nie mamy teraz ofert w tej kategorii. Zadzwoń, a poszukamy dla Ciebie.', error: 'Nie udało się wczytać ofert. Skorzystaj z wyszukiwarki albo spróbuj ponownie za chwilę.' },
    en: { rooms: 'Rooms', plot: 'plot', month: ' / month', all: 'See all properties', empty: 'We have no properties in this category right now. Call us and we will search for you.', error: 'The properties could not be loaded. Use the search or try again in a moment.' },
    uk: { rooms: 'Кімнати', plot: 'ділянка', month: ' / міс.', all: 'Переглянути всі пропозиції', empty: 'Зараз немає пропозицій у цій категорії. Зателефонуйте, і ми пошукаємо для Вас.', error: 'Не вдалося завантажити пропозиції. Скористайтеся пошуком або спробуйте ще раз за мить.' },
    ru: { rooms: 'Комнаты', plot: 'участок', month: ' / мес.', all: 'Смотреть все предложения', empty: 'Сейчас нет предложений в этой категории. Позвоните, и мы поищем для вас.', error: 'Не удалось загрузить предложения. Воспользуйтесь поиском или попробуйте ещё раз чуть позже.' }
  }[lang];
  const SHOWN = 6; // Hostinger answers 429 after about ten quick requests, photos included
  const type = section.dataset.type;
  const grid = section.querySelector('.category-offers-grid');
  const all = section.querySelector('.category-offers-all');
  const tabs = [...section.querySelectorAll('.category-offers-tabs button')];
  const number = new Intl.NumberFormat({ pl: 'pl-PL', en: 'en-GB', uk: 'uk-UA', ru: 'ru-RU' }[lang]);
  const fallback = `../assets/images/category-${{ mieszkania: 'apartments', domy: 'houses', dzialki: 'land', lokale: 'commercial' }[type]}-638.webp`;
  const make = (tag, className, text) => { const el = document.createElement(tag); if (className) el.className = className; if (text !== undefined) el.textContent = text; return el; };

  function card(offer, rent) {
    const link = make('a', 'offer-card category-card');
    link.href = window.mazurLocalizedUrl(`/oferta/?id=${encodeURIComponent(offer.id)}`);
    const image = make('img');
    const photo = offer.images?.[0];
    image.alt = ''; // the title next to it says the same
    image.loading = 'lazy';
    image.decoding = 'async';
    image.width = 600;
    image.height = 450;
    // A refused photo gets one more try before the category picture takes its place.
    image.onerror = () => {
      image.onerror = () => { image.onerror = null; image.removeAttribute('srcset'); image.src = fallback; };
      setTimeout(() => { if (image.srcset) image.srcset = image.srcset; else image.src = image.src; }, 4000);
    };
    if (photo && /\/mls-image\.php\?name=[^&]+$/.test(photo)) {
      image.sizes = '(max-width: 600px) 92vw, (max-width: 960px) 46vw, 440px';
      image.srcset = [600, 1000].map(width => `${photo}&w=${width} ${width}w`).join(', ');
    }
    image.src = photo || fallback;
    const body = make('div', 'category-card-body');
    body.append(make('span', 'category-card-place', [offer.city, offer.district].filter(Boolean).join(' · ')));
    const title = make('h3', '', offer.title);
    title.lang = offer.titleLanguage || 'pl';
    body.append(title);
    const facts = [];
    if (offer.area > 0) facts.push(`${number.format(offer.area)} m²`);
    if (type === 'domy' && offer.plotArea > 0) facts.push(`${copy.plot} ${number.format(offer.plotArea)} m²`);
    if (type !== 'dzialki' && offer.rooms > 0) facts.push(`${copy.rooms}: ${offer.rooms}`);
    body.append(make('p', 'category-card-facts', facts.join(' · ')));
    if (offer.price > 0) body.append(make('p', 'category-card-price', `${number.format(offer.price)} ${offer.currency || 'PLN'}${rent ? copy.month : ''}`));
    link.append(image, body);
    return link;
  }

  let serial = 0;
  async function show(transaction) {
    const request = ++serial;
    tabs.forEach(tab => tab.setAttribute('aria-pressed', String(tab.dataset.transaction === transaction)));
    all.href = window.mazurLocalizedUrl(`/wyniki-wyszukiwania/?type=${type}&transaction=${transaction}`);
    all.textContent = copy.all;
    grid.setAttribute('aria-busy', 'true');
    let content;
    try {
      const query = new URLSearchParams({ lang, type, transaction, sort: 'newest', perPage: '10' });
      const load = () => fetch(`https://api.mazurestate.pl/api/offers.php?${query}`, { headers: { Accept: 'application/json' }, signal: AbortSignal.timeout?.(12000) });
      let response = await load();
      if (response.status === 429) {
        await new Promise(resolve => setTimeout(resolve, 4000));
        if (request !== serial) return;
        response = await load();
      }
      if (!response.ok) throw new Error('Offers unavailable');
      const { offers, count } = await response.json();
      if (!Array.isArray(offers)) throw new Error('Offers invalid');
      if (request !== serial) return;
      content = offers.length ? offers.slice(0, SHOWN).map(offer => card(offer, transaction === 'wynajem')) : [make('p', 'category-offers-note', copy.empty)];
      if (count > 0) all.textContent = `${copy.all} (${number.format(count)})`;
    } catch {
      if (request !== serial) return;
      content = [make('p', 'category-offers-note', copy.error)];
    }
    grid.replaceChildren(...content);
    grid.setAttribute('aria-busy', 'false');
  }
  tabs.forEach(tab => tab.addEventListener('click', () => { if (tab.getAttribute('aria-pressed') !== 'true') show(tab.dataset.transaction); }));
  show(section.dataset.transaction);
})();
