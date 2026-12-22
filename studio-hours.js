(async function loadStudioHours() {
  const labels = [...document.querySelectorAll('[data-studio-hours]')];
  if (labels.length === 0) return;
  const weekdays = ['Lunedì', 'Martedì', 'Mercoledì', 'Giovedì', 'Venerdì', 'Sabato', 'Domenica'];
  const timePattern = /^([01]\d|2[0-3]):[0-5]\d$/;
  const validRange = item => timePattern.test(item.start) && timePattern.test(item.end) && item.start < item.end;
  const parseDate = value => {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(value));
    if (!match) return null;
    const date = new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]));
    return date.getMonth() === Number(match[2]) - 1 && date.getDate() === Number(match[3]) ? date : null;
  };
  try {
    const response = await fetch('php-booking-backend.php?mode=hours', { headers: { Accept: 'application/json' } });
    if (!response.ok) throw new Error(`Studio hours request failed: ${response.status}`);
    const data = await response.json();
    if (data.success !== true || !Array.isArray(data.studios)) {
      throw new Error('Invalid studio hours response');
    }
    for (const label of labels) {
      const studio = data.studios.find(item => item.nome === label.dataset.studioHours);
      if (!studio) {
        label.textContent = 'Sede non disponibile';
        continue;
      }
      const dates = studio.dates ?? [];
      if (!Array.isArray(studio.hours) || studio.hours.some(item =>
        !Number.isInteger(item.weekday) || item.weekday < 1 || item.weekday > 7 || !validRange(item))
        || !Array.isArray(dates) || dates.some(item => !parseDate(item.date) || !validRange(item))) {
        throw new Error('Invalid studio schedule');
      }
      const parts = [
        ...studio.hours.map(item => `${weekdays[item.weekday - 1]} ${item.start}–${item.end}`),
        ...dates.map(item => {
          const date = parseDate(item.date);
          const day = `${String(date.getDate()).padStart(2, '0')}/${String(date.getMonth() + 1).padStart(2, '0')}`;
          return `${weekdays[(date.getDay() + 6) % 7]} ${day} ${item.start}–${item.end}`;
        })
      ];
      label.textContent = parts.length ? parts.join(' · ') : 'Orari non ancora configurati';
    }
  } catch (error) {
    console.error('Impossibile caricare gli orari delle sedi:', error);
    for (const label of labels) label.textContent = 'Orari temporaneamente non disponibili. Contatta lo studio.';
  }
})();
