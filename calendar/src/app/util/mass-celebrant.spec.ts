import {MassUtil} from './mass-util';
import {SuggestionUtil} from './suggestion-util';
import {Mass} from '../model/mass';
import {DialogEvent} from '../model/dialog-event';
import {CalendarEvent} from '../model/calendar/calendar-event';
import {Church} from '../model/church';
import {Rite} from '../enum/rites';
import {Renum} from '../enum/recurrence';
import {Day} from '../enum/day';
import {LanguageCode} from '../enum/language-code';

/**
 * #921: ki tartja a misét — a celebráns neve.
 *
 * Személyes adat. A kliens három dolgot ígér: a kiürített mező TÖRLI a nevet (kifejezett
 * `null` megy a szerverre, nem hiányzó kulcs); a mező nélküli mentés nem nyúl hozzá;
 * és egy változatlan misét nem lát megváltozottnak (#352, fantom-javaslat).
 */

function mise(overrides: Partial<Mass> = {}): Mass {
  return {
    id: 42,
    churchId: 999,
    title: 'Szentmise',
    rite: 'ROMAN_CATHOLIC',
    startDate: '2027-03-07T10:00:00',
    lang: 'hu',
    ...overrides,
  } as Mass;
}

function makeChurch(): Church {
  return {id: 999, rite: Rite.ROMAN_CATHOLIC} as Church;
}

function makeCalendarEvent(): CalendarEvent {
  return {title: 'Szentmise', rrule: {dtstart: '2027-03-07T10:00:00', freq: 'weekly'}} as CalendarEvent;
}

function makeDialogEvent(overrides: Partial<DialogEvent> = {}): DialogEvent {
  return {
    period: null,
    rite: Rite.ROMAN_CATHOLIC,
    types: [],
    title: 'Szentmise',
    start: new Date('2027-03-07T10:00:00'),
    duration: {hours: 1},
    language: [LanguageCode.HU],
    renum: Renum.EVERY_WEEK,
    selectedDays: [Day.SU],
    comment: '',
    editOne: false,
    ...overrides,
  };
}

describe('MassUtil.normalizeCelebrant (#921)', () => {

  it('levágja és összevonja a szóközöket, a sortörést is', () => {
    expect(MassUtil.normalizeCelebrant('  Pál \n\t Ferenc  ')).toBe('Pál Ferenc');
  });

  /** A nem törhető szóköz és a láthatatlan jelek is szóköznek számítanak — ahogy a szerveren. */
  it('a nem törhető szóközt és a nulla szélességű jelet is szóköznek veszi', () => {
    expect(MassUtil.normalizeCelebrant('Pál Ferenc')).toBe('Pál Ferenc');
    expect(MassUtil.normalizeCelebrant('Pál​Ferenc')).toBe('Pál Ferenc');
  });

  it('az üres és a csupa szóköz érték null — vagyis törlés', () => {
    expect(MassUtil.normalizeCelebrant('')).toBeNull();
    expect(MassUtil.normalizeCelebrant('   ')).toBeNull();
    expect(MassUtil.normalizeCelebrant(null)).toBeNull();
    expect(MassUtil.normalizeCelebrant(undefined)).toBeNull();
  });

  /**
   * A szerver karakterre vág (`mb_substr`), a JS `slice` UTF-16 egységre. Ha nem
   * karakterre vágnánk, egy tárolt 100 karakteres név a kliensen „megváltozna".
   */
  it('100 karakterre vág, karakterre és nem UTF-16 egységre', () => {
    expect(MassUtil.normalizeCelebrant('é'.repeat(150))).toBe('é'.repeat(100));

    const emoji = MassUtil.normalizeCelebrant('\u{1F54A}'.repeat(150))!;
    expect(Array.from(emoji).length).toBe(100);
    expect(emoji).toBe('\u{1F54A}'.repeat(100));
  });

  it('a már tisztított nevet nem változtatja meg', () => {
    const nev = 'Dr. Kovács János OSB';
    expect(MassUtil.normalizeCelebrant(MassUtil.normalizeCelebrant(nev))).toBe(nev);
  });
});

describe('MassUtil.createMass — celebráns (#921)', () => {

  it('átviszi a nevet a mentendő misére, tisztítva', () => {
    const mass = MassUtil.createMass(
      makeCalendarEvent(), makeDialogEvent({celebrant: '  Pál  Ferenc '}), makeChurch(), 1);

    expect(mass.celebrant).toBe('Pál Ferenc');
  });

  /**
   * A lényeg: a kiürített mezőből KIFEJEZETT null lesz. A szerver nyers UPDATE-je csak
   * a kapott kulcsokat írja — hiányzó kulccsal a régi név csendben megmaradna.
   */
  it('a kiürített mező kifejezett null-t küld', () => {
    const mass = MassUtil.createMass(
      makeCalendarEvent(), makeDialogEvent({celebrant: ''}), makeChurch(), 1);

    expect('celebrant' in mass).toBeTrue();
    expect(mass.celebrant).toBeNull();
  });

  it('ha a dialógus nem kapta meg a nevet, a kulcsot sem küldi', () => {
    const mass = MassUtil.createMass(makeCalendarEvent(), makeDialogEvent(), makeChurch(), 1);

    expect('celebrant' in mass).toBeFalse();
  });
});

describe('MassUtil.massToDialogEvent — celebráns (#921)', () => {

  it('a nevet átadja a dialógusnak', () => {
    expect(MassUtil.massToDialogEvent(mise({celebrant: 'Pál Ferenc'})).celebrant).toBe('Pál Ferenc');
  });

  it('a null is átmegy — a naptár-végpont így jelzi, hogy nincs név', () => {
    const esemeny = MassUtil.massToDialogEvent(mise({celebrant: null}));

    expect('celebrant' in esemeny).toBeTrue();
    expect(esemeny.celebrant).toBeNull();
  });

  it('a hiányzó kulcs hiányzó marad', () => {
    expect('celebrant' in MassUtil.massToDialogEvent(mise())).toBeFalse();
  });
});

/**
 * #352: a változatlan mise nem lehet javaslat. A celebráns kulcsa mindkét oldalon
 * ugyanúgy szerepeljen — null és hiányzó kulcs a JSON-összevetésben különbözik.
 */
describe('celebráns és a fantom-javaslat (#352, #921)', () => {

  function korbe(eredeti: Mass): Mass {
    const esemeny = MassUtil.massToDialogEvent(eredeti);
    return MassUtil.createMass(makeCalendarEvent(), esemeny, makeChurch(), eredeti.id!);
  }

  it('név nélküli mise (null) változatlanul null marad', () => {
    expect(korbe(mise({celebrant: null})).celebrant).toBeNull();
  });

  it('a tárolt név változatlanul megy vissza', () => {
    expect(korbe(mise({celebrant: 'Pál Ferenc'})).celebrant).toBe('Pál Ferenc');
  });

  it('a csak a celebránsban eltérő mise javaslat — a változatlan nem', () => {
    const eredeti = mise({celebrant: 'Pál Ferenc'});

    expect(SuggestionUtil.isMassUnchanged(eredeti, {...eredeti, celebrant: 'Pál Ferenc'})).toBeTrue();
    expect(SuggestionUtil.isMassUnchanged(eredeti, {...eredeti, celebrant: null})).toBeFalse();
  });
});

describe('MassUtil.createCalendarEvents — celebráns (#921)', () => {

  function esemenyek(misek: Mass[]): CalendarEvent[] {
    return MassUtil.createCalendarEvents(misek, [], [], [], new Map());
  }

  it('a nevet az esemény kiegészítő adataiba teszi', () => {
    const [esemeny] = esemenyek([mise({celebrant: 'Pál Ferenc'})]);

    expect(esemeny.extendedProps?.celebrant).toBe('Pál Ferenc');
  });

  it('név nélkül nem tesz be üres kulcsot', () => {
    const [esemeny] = esemenyek([mise({celebrant: null})]);

    expect(esemeny.extendedProps?.celebrant).toBeUndefined();
  });
});

describe('MassUtil.celebrantsOf (#921)', () => {

  it('ismétlés nélkül, magyar ábécérendben adja a neveket', () => {
    const nevek = MassUtil.celebrantsOf([
      mise({id: 1, celebrant: 'Szabó Péter'}),
      mise({id: 2, celebrant: 'Ács Gábor'}),
      mise({id: 3, celebrant: ' Szabó  Péter '}),
      mise({id: 4, celebrant: null}),
      mise({id: 5}),
    ]);

    expect(nevek).toEqual(['Ács Gábor', 'Szabó Péter']);
  });

  it('név nélküli misékből üres listát ad — ilyenkor nincs szűrő', () => {
    expect(MassUtil.celebrantsOf([mise(), mise({celebrant: ''})])).toEqual([]);
  });
});

describe('MassUtil.matchesCelebrant (#921)', () => {

  it('szűrő nélkül mindent átenged', () => {
    expect(MassUtil.matchesCelebrant(undefined, null)).toBeTrue();
    expect(MassUtil.matchesCelebrant('Pál Ferenc', null)).toBeTrue();
  });

  it('szűrővel csak az egyező nevet engedi át', () => {
    expect(MassUtil.matchesCelebrant('Pál Ferenc', 'Pál Ferenc')).toBeTrue();
    expect(MassUtil.matchesCelebrant('Kovács János', 'Pál Ferenc')).toBeFalse();
  });

  it('a név nélküli eseményt szűrő mellett elrejti', () => {
    expect(MassUtil.matchesCelebrant(undefined, 'Pál Ferenc')).toBeFalse();
  });
});
