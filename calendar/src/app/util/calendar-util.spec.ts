import {CalendarUtil} from './calendar-util';

describe('CalendarUtil.dateFromUrl', () => {
  it('a címben megadott napot adja vissza', () => {
    expect(CalendarUtil.dateFromUrl('?javitas=1&datum=2026-12-30')).toBe('2026-12-30');
  });

  it('nap nélkül vagy hibás nappal a naptár a mai héten nyílik', () => {
    for (const search of ['', '?javitas=1', '?datum=', '?datum=holnap', '?datum=2026-13-45', '?datum=2026-12-30T10:00']) {
      expect(CalendarUtil.dateFromUrl(search)).withContext(search).toBeNull();
    }
  });
});
