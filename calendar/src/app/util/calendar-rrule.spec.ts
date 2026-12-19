import {Calendar, CalendarOptions} from '@fullcalendar/core';
import {CalendarUtil} from './calendar-util';
import {MassUtil} from './mass-util';
import {Mass} from '../model/mass';
import {GeneratedPeriod} from '../model/generated-period';
import {DialogEvent} from '../model/dialog-event';
import {Day} from '../enum/day';
import {Renum} from '../enum/recurrence';
import {Rite} from '../enum/rites';
import {LanguageCode} from '../enum/language-code';
import {DateTimeUtil} from './date-time-util';

/**
 * #ISSUE: a naptár ugyanarra a szabályra ugyanazt a napot mutassa, mint a szerver
 * (`SimpleRRule`: misék indexe, keresés, API).
 *
 * Valódi FullCalendar fut, az alkalmazás saját beállításaival (`firstDay: 7`), mert az
 * eltérés épp a pluginban keletkezett: a szabályt nem a nyers rrule.js bontja ki.
 */
describe('#ISSUE a naptár a szerverrel egyező napokat mutat', () => {
  let host: HTMLElement;
  let calendar: Calendar | undefined;

  // Szándékosan kiírt listák (nem a MassUtil állandói): a teszt a hét kezdetét méri,
  // nem azt, hogy melyik hét számít páratlannak.
  const paratlanHetek = Array.from({length: 26}, (_, i) => 2 * i + 1);
  const parosHetek = Array.from({length: 26}, (_, i) => 2 * i + 2);

  beforeEach(() => {
    host = document.createElement('div');
    host.style.width = '900px';
    document.body.appendChild(host);
  });

  afterEach(() => {
    calendar?.destroy();
    calendar = undefined;
    host?.remove();
  });

  /** A naptár által kibontott alkalmak napjai a megadott hónap nézetében. */
  function shownDays(mass: Mass, periods: GeneratedPeriod[], month: string): string[] {
    const options: CalendarOptions = {
      ...CalendarUtil.getSimpleCalendarOptions('Europe/Budapest'),
      initialView: 'dayGridMonth',
      initialDate: month,
      events: MassUtil.createCalendarEvent(mass, DateTimeUtil.adjustEndDates(periods)) as any,
    };
    // A mai naphoz kötött érvényességi tartomány itt csak időzített bomba lenne.
    delete options.validRange;
    calendar = new Calendar(host, options);
    calendar.render();
    return calendar.getEvents()
      .map(e => e.startStr.slice(0, 10))
      .filter(d => d.startsWith(month.slice(0, 7)))
      .sort();
  }

  function period(periodId: number, startDate: string, endDate: string): GeneratedPeriod {
    return {id: periodId, periodId, name: 'időszak', weight: 1, startDate, endDate, color: '#ccc'};
  }

  function mass(periodId: number, rrule: Mass['rrule']): Mass {
    return {
      id: 1, churchId: 1, periodId, title: 'Szentmise', rite: Rite.ROMAN_CATHOLIC,
      startDate: rrule!.dtstart, lang: 'hu', rrule,
    };
  }

  function weekly(byweekno: number[], day: Day): Mass['rrule'] {
    return {dtstart: '2026-01-01T15:00:00', until: '2026-12-31T23:59:59', freq: 'weekly', byweekday: [day], byweekno};
  }

  // Vasárnapi hétkezdettel 2026-ban a hétköznapok, 2027-ben a vasárnapok kerültek a
  // szomszédos hétre: a hét száma ott eggyel eltér az ISO-hététől.

  it('a páratlan heti szombat 2026 decemberében az ISO-hét szerinti páratlan heteken van', () => {
    // ISO 49. hét: dec. 5., 51. hét: dec. 19. A vasárnapi hétkezdet dec. 12-ét és 26-át adta.
    const egeszEv = period(10, '2026-01-01', '2027-01-01');
    expect(shownDays(mass(10, weekly(paratlanHetek, Day.SA)), [egeszEv], '2026-12-01'))
      .toEqual(['2026-12-05', '2026-12-19']);
  });

  it('a páratlan heti vasárnap 2027 januárjában az ISO-hét szerinti páratlan heteken van', () => {
    // ISO 1. hét: jan. 10., 3. hét: jan. 24. A vasárnapi hétkezdet jan. 3-át, 17-ét és 31-ét
    // adta. Jan. 3. az ISO szerint 2026 53. hete, ez a lista nem tartalmazza.
    const egeszEv = period(10, '2027-01-01', '2028-01-01');
    expect(shownDays(mass(10, weekly(paratlanHetek, Day.SU)), [egeszEv], '2027-01-01'))
      .toEqual(['2027-01-10', '2027-01-24']);
  });

  it('a páros heti vasárnap 2027 januárjában az ISO-hét szerinti páros heteken van', () => {
    const egeszEv = period(10, '2027-01-01', '2028-01-01');
    expect(shownDays(mass(10, weekly(parosHetek, Day.SU)), [egeszEv], '2027-01-01'))
      .toEqual(['2027-01-17', '2027-01-31']);
  });

  it('az időszak nélküli, kéthetente ismétlődő alkalom hete is hétfőn kezdődik', () => {
    // Időszak nélküli szabályt a külső naptár importja ad (az INTERVAL-t változatlanul
    // átveszi); ezt a MassUtil másik ága adja át a naptárnak. 2026. jan. 1. csütörtök: a
    // szerver a hétfőn kezdődő hetétől lép kéthetente, így jan. 4. és 18. A vasárnapi
    // hétkezdet jan. 11-ét és 25-ét adta.
    const rrule = {
      dtstart: '2026-01-01T10:00:00', until: '2026-12-31T23:59:59', freq: 'weekly', interval: 2, byweekday: [Day.SU],
    } as Mass['rrule'];
    expect(shownDays({...mass(10, rrule), periodId: null}, [], '2026-01-01'))
      .toEqual(['2026-01-04', '2026-01-18']);
  });

  it('a hétkezdet a mentett szabályba nem kerül bele', () => {
    const rrule = {dtstart: '2026-01-01T09:00:00', freq: 'weekly' as const, byweekday: [Day.SU]};
    const events = MassUtil.createCalendarEvent(mass(10, rrule), [period(10, '2027-01-01', '2028-01-01')]);

    expect(events[0].rrule.wkst).toBe(Day.MO);
    expect((rrule as any).wkst).toBeUndefined();
  });

  it('az évente ismétlődő alkalom az egynapos időszak napján van, akármi a kiválasztott nap', () => {
    // Az Újév időszaka: 2027. jan. 1., kizáró vég jan. 2.
    const ujev = period(1, '2027-01-01', '2027-01-02');
    const dialog: DialogEvent = {
      period: DateTimeUtil.adjustEndDates([ujev])[0], rite: Rite.ROMAN_CATHOLIC, types: [], title: 'Szentmise',
      start: new Date('2027-01-01T08:00:00'), duration: {hours: 1}, language: [LanguageCode.HU],
      renum: Renum.YEARLY, selectedDays: [Day.TH], comment: '', editOne: false,
    };
    const rrule = MassUtil.createEventByType(dialog, -1).rrule;

    // A szerkesztő éves szabályba nem ment hét-napot: az rrule.js szűrőnek venné, és
    // 2027. jan. 1. péntek, tehát a naptárban nem lenne alkalom (a szerveren lenne).
    expect(rrule.byweekday).toBeUndefined();
    expect(shownDays(mass(1, rrule), [ujev], '2027-01-01')).toEqual(['2027-01-01']);
  });
});
