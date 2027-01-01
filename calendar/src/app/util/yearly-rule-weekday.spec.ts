import {of} from 'rxjs';
import {Calendar} from '@fullcalendar/core';
import {MassUtil} from './mass-util';
import {CalendarUtil} from './calendar-util';
import {PeriodService} from '../services/period.service';
import {Mass} from '../model/mass';
import {Rite} from '../enum/rites';

/**
 * #979: az éves szabály napja az időszak napja, a hét napja nem számít.
 *
 * A januári átállás az újévi misékre a 2026-os hét napját is elmentette:
 * `{freq: 'yearly', count: 1, byweekday: ['TH']}`, mert 2026. jan. 1. csütörtök volt. A szerver
 * (SimpleRRule) az éves szabálynál a hét napját nem nézi, a kereső és a nyomtatás minden évben
 * jan. 1-jén mutatja a misét. A naptár rrule.js-e viszont szűrőnek veszi, így 2027-ben (péntek)
 * a templomoldalról eltűnt volna.
 *
 * A naptár valódi útja: MassUtil + PeriodService (adjustEndDates) + FullCalendar a templomoldal
 * beállításaival (rrule-plugin, Europe/Budapest). Az adatok a fejlesztői adatbázisból.
 */

/** A `GET calendar/periods` válasza (a generált `endDate` kizáró). */
const IDOSZAKOK = {
  periods: [
    {id: 10, name: 'Egész évben', weight: 1, startMonthDay: null, endMonthDay: null, startPeriodId: 1, endPeriodId: 2,
      allInclusive: true, multiDay: true, specialType: null, selectable: 1, color: '#807e7e'},
    {id: 15, name: 'Advent', weight: 12, startMonthDay: null, endMonthDay: null, startPeriodId: 14, endPeriodId: 16,
      allInclusive: null, multiDay: true, specialType: null, selectable: 1, color: '#6A0DAD'},
    {id: 1, name: 'Szűz Mária, Isten anyja (Újév)', weight: 15, startMonthDay: '01-01', endMonthDay: '01-01',
      startPeriodId: null, endPeriodId: null, allInclusive: null, multiDay: false, specialType: null, selectable: 1,
      color: '#1E88E5'},
  ],
  generatedPeriods: [
    {id: 720, periodId: 1, name: 'Újév', weight: 15, startDate: '2025-01-01', endDate: '2025-01-02', color: '#1E88E5'},
    {id: 759, periodId: 1, name: 'Újév', weight: 15, startDate: '2026-01-01', endDate: '2026-01-02', color: '#1E88E5'},
    {id: 798, periodId: 1, name: 'Újév', weight: 15, startDate: '2027-01-01', endDate: '2027-01-02', color: '#1E88E5'},
    {id: 751, periodId: 10, name: 'Egész évben', weight: 1, startDate: '2025-01-01', endDate: '2026-01-01', color: '#CCCCCC'},
    {id: 790, periodId: 10, name: 'Egész évben', weight: 1, startDate: '2026-01-01', endDate: '2027-01-01', color: '#CCCCCC'},
    {id: 828, periodId: 10, name: 'Egész évben', weight: 1, startDate: '2027-01-01', endDate: '2028-01-01', color: '#CCCCCC'},
    {id: 792, periodId: 15, name: 'Advent', weight: 12, startDate: '2026-11-29', endDate: '2026-12-24', color: '#6A0DAD'},
  ],
};

function mise(mezok: Partial<Mass>): Mass {
  return {id: 0, churchId: 56, title: 'Szentmise', rite: Rite.ROMAN_CATHOLIC, startDate: '', ...mezok} as Mass;
}

/** @return a naptár alkalmai 2025–2027-ben, faliidőben (`2027-01-01T08:00`) */
function alkalmak(m: Mass): string[] {
  const periodService = new PeriodService({get: () => of(IDOSZAKOK)} as any, jasmine.createSpyObj('MatSnackBarService', ['error']));
  const esemenyek = MassUtil.createCalendarEvent(m, periodService.generatedPeriods$.getValue());
  const naptar = new Calendar(document.createElement('div'), {
    ...CalendarUtil.getSimpleCalendarOptions('Europe/Budapest'),
    now: '2026-12-19',
    initialView: 'haromEv',
    views: {haromEv: {type: 'list', duration: {years: 3}}},
    initialDate: '2025-01-01',
    events: esemenyek as any,
  });
  try {
    // névvel adott zóna időzóna-plugin nélkül: a Date UTC-mezői a faliidő
    return naptar.getEvents().map(e => e.start!.toISOString().slice(0, 16)).sort();
  } finally {
    naptar.destroy();
  }
}

describe('az éves szabály hét-napja (#979)', () => {

  /** 122193, Szombathely (56): a 2026. januári átállás alakja */
  const ujev = () => mise({
    id: 122193, periodId: 1, startDate: '2026-01-01T08:00:00',
    rrule: {freq: 'yearly', count: 1, until: '2026-01-01T23:59:59', dtstart: '2026-01-01T08:00:00', byweekday: ['TH']} as any,
  });

  it('az újévi mise minden évben jan. 1-jén van, nem csak csütörtökön', () => {
    expect(alkalmak(ujev())).toEqual(['2025-01-01T08:00', '2026-01-01T08:00', '2027-01-01T08:00']);
  });

  it('a tárolt szabályt nem írja át, a szerkesztő azt tölti vissza', () => {
    const m = ujev();
    alkalmak(m);
    expect(m.rrule!.byweekday).toEqual(['TH'] as any);
  });

  it('az „Egész évben" éves szabálya is az időszak első napjára esik, mint a szerveren', () => {
    // 122407 (1094): a hét napja szerda, a szerver mégis jan. 1-jére teszi (#1010)
    expect(alkalmak(mise({
      id: 122407, churchId: 1094, periodId: 10, startDate: '2026-01-01T18:00:00',
      rrule: {freq: 'yearly', count: 1, until: '2026-12-31T23:59:59', dtstart: '2026-01-01T18:00:00', byweekday: ['WE']} as any,
    }))).toEqual(['2025-01-01T18:00', '2026-01-01T18:00', '2027-01-01T18:00']);
  });

  it('a heti szabálynál a hét napja továbbra is szűr', () => {
    expect(alkalmak(mise({
      id: 122191, periodId: 15, startDate: '2026-11-29T07:00:00',
      rrule: {freq: 'weekly', until: '2026-12-24T23:59:59', dtstart: '2026-11-29T07:00:00', byweekday: ['TH']} as any,
    }))).toEqual(['2026-12-03T07:00', '2026-12-10T07:00', '2026-12-17T07:00']);
  });

  it('az időszak nélküli (importált) éves szabályban marad a BYDAY, az RFC szerint', () => {
    // január első csütörtöke: 2026-ban 1-je, 2027-ben 7-e
    expect(alkalmak(mise({
      id: -1, startDate: '2026-01-01T10:00:00',
      rrule: {freq: 'yearly', dtstart: '2026-01-01T10:00:00', until: '2027-12-31T23:59:59', bymonth: 1,
        bysetpos: 1, byweekday: ['TH']} as any,
    }))).toEqual(['2026-01-01T10:00', '2027-01-07T10:00']);
  });
});
