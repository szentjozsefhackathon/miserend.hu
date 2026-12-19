import {SuggestionUtil} from './suggestion-util';
import {Mass} from '../model/mass';
import {Rite} from '../enum/rites';
import {MassState, Suggestion} from '../model/suggestion';
import {MassType} from '../enum/types';
import {Day} from '../enum/day';

function makeMass(overrides: Partial<Mass> = {}): Mass {
  return {
    id: 1,
    churchId: 100,
    title: 'Szentmise',
    rite: Rite.ROMAN_CATHOLIC,
    startDate: '2026-03-01T07:00:00',
    lang: 'hu',
    ...overrides,
  };
}

describe('SuggestionUtil.generateSuggestions', () => {

  it('returns an empty array when there are no changes and no deletions', () => {
    const masses = new Map<number, Mass>([[1, makeMass()]]);
    const changes = new Map<number, Mass>();
    const deletedMasses: number[] = [];

    const result = SuggestionUtil.generateSuggestions(masses, changes, deletedMasses);

    expect(result).toEqual([]);
  });

  it('returns an empty array when changes contain only a no-op modification', () => {
    // #419: if the user opens an edit dialog and saves without changing anything,
    // the mass ends up in `changes` but its diff vs. the original is empty.
    // generateSuggestions must drop it so the package is detectable as empty.
    const original = makeMass({id: 42, title: 'Szentmise', startDate: '2026-03-01T07:00:00'});
    const unchanged = makeMass({id: 42, title: 'Szentmise', startDate: '2026-03-01T07:00:00'});

    const masses = new Map<number, Mass>([[42, original]]);
    const changes = new Map<number, Mass>([[42, unchanged]]);

    const result = SuggestionUtil.generateSuggestions(masses, changes, []);

    expect(result).toEqual([]);
  });

  it('returns a MODIFIED suggestion when the changed mass actually differs', () => {
    const original = makeMass({id: 42, startDate: '2026-03-01T07:00:00'});
    const modified = makeMass({id: 42, startDate: '2026-03-01T08:00:00'});

    const result = SuggestionUtil.generateSuggestions(
      new Map([[42, original]]),
      new Map([[42, modified]]),
      [],
    );

    expect(result.length).toBe(1);
    expect(result[0].massState).toBe('MODIFIED' as any);
    expect(result[0].massId).toBe(42);
    expect(result[0].changes['startDate']).toBe('2026-03-01T08:00:00');
  });

  it('returns a NEW suggestion when a change has a negative (tmp) id', () => {
    const tmpId = -123;
    const newMass = makeMass({id: tmpId, title: 'Új mise'});

    const result = SuggestionUtil.generateSuggestions(
      new Map(),
      new Map([[tmpId, newMass]]),
      [],
    );

    expect(result.length).toBe(1);
    expect(result[0].massState).toBe('NEW' as any);
    expect(result[0].changes.id).toBeUndefined();
    expect(result[0].changes.title).toBe('Új mise');
  });

  it('returns a DELETED suggestion for each id in deletedMasses', () => {
    const masses = new Map<number, Mass>([[7, makeMass({id: 7, periodId: 3})]]);

    const result = SuggestionUtil.generateSuggestions(masses, new Map(), [7]);

    expect(result.length).toBe(1);
    expect(result[0].massState).toBe('DELETED' as any);
    expect(result[0].massId).toBe(7);
    expect(result[0].periodId).toBe(3);
  });
});

describe('SuggestionUtil.isMassUnchanged (#352)', () => {

  it('returns true for two identical masses', () => {
    const a = makeMass({id: 5, title: 'Szentmise', startDate: '2026-03-01T07:00:00'});
    const b = makeMass({id: 5, title: 'Szentmise', startDate: '2026-03-01T07:00:00'});

    expect(SuggestionUtil.isMassUnchanged(a, b)).toBe(true);
  });

  it('returns false when a scalar field differs (startDate)', () => {
    const original = makeMass({id: 5, startDate: '2026-03-01T07:00:00'});
    const modified = makeMass({id: 5, startDate: '2026-03-01T08:00:00'});

    expect(SuggestionUtil.isMassUnchanged(original, modified)).toBe(false);
  });

  it('returns false when the modified mass adds a new field', () => {
    const original = makeMass({id: 5});
    const modified = makeMass({id: 5, comment: 'új megjegyzés'});

    expect(SuggestionUtil.isMassUnchanged(original, modified)).toBe(false);
  });

  it('returns false when an optional field becomes null', () => {
    const original = makeMass({id: 5, comment: 'régi'});
    const modified = makeMass({id: 5, comment: null});

    expect(SuggestionUtil.isMassUnchanged(original, modified)).toBe(false);
  });
});

describe('SuggestionUtil.isMassUnchanged: a szerverről jött alak (#ISSUE)', () => {

  /** A tárolt szabály: a MySQL rendezett kulcsaival, a régi import `until`-jával (Advent). */
  const tarolt = (until: string | null = '2026-12-24T23:59:59'): any =>
    ({freq: 'weekly', until, dtstart: '2026-11-29T07:00:00', byweekday: [Day.MO, Day.FR]});
  /** Ahogy a szerkesztő visszaadja: a saját kulcssorrendjével, az időszak végével. */
  const szerkesztett = (until: string | null = '2026-12-23T23:59'): any =>
    ({dtstart: '2026-11-29T07:00:00', until, freq: 'weekly', byweekday: [Day.MO, Day.FR]});

  it('csak a szabály kulcsainak sorrendje más: változatlan', () => {
    expect(SuggestionUtil.isMassUnchanged(
      makeMass({periodId: 15, rrule: tarolt('2026-12-23T23:59')}),
      makeMass({periodId: 15, rrule: szerkesztett('2026-12-23T23:59')}),
    )).toBeTrue();
  });

  it('időszakos mise: a régi until és az időszak vége ugyanaz a határ', () => {
    expect(SuggestionUtil.isMassUnchanged(
      makeMass({periodId: 15, rrule: tarolt()}),
      makeMass({periodId: 15, rrule: szerkesztett()}),
    )).toBeTrue();
  });

  it('időszak nélkül a tárolt until a határ: az eltérése változás', () => {
    expect(SuggestionUtil.isMassUnchanged(
      makeMass({periodId: null, rrule: tarolt()}),
      makeMass({periodId: null, rrule: szerkesztett()}),
    )).toBeFalse();
  });

  it('másik időszakban az until eltérése is változás', () => {
    const [javaslat] = SuggestionUtil.generateSuggestions(
      new Map([[1, makeMass({periodId: 15, rrule: tarolt()})]]),
      new Map([[1, makeMass({periodId: 10, rrule: szerkesztett('2026-12-31T23:59')})]]),
      [],
    );

    expect(javaslat.changes['rrule'].until).toBe('2026-12-31T23:59');
  });

  it('az until eltűnése változás: a naptár határ nélkül ismételné', () => {
    expect(SuggestionUtil.isMassUnchanged(
      makeMass({periodId: 15, rrule: tarolt()}),
      makeMass({periodId: 15, rrule: szerkesztett(null)}),
    )).toBeFalse();
  });

  it('egyetlen alkalom (count: 1): az until hiánya nem változás', () => {
    expect(SuggestionUtil.isMassUnchanged(
      makeMass({periodId: 38, rrule: {freq: 'yearly', count: 1, until: '2026-05-25T23:59:59', dtstart: '2026-05-25T10:00:00'} as any}),
      makeMass({periodId: 38, rrule: {dtstart: '2026-05-25T10:00:00', freq: 'yearly', count: 1} as any}),
    )).toBeTrue();
  });

  it('a szabály valódi változása a szerkesztő alakjában megy ki', () => {
    const modositott = {...szerkesztett(), byweekday: [Day.MO, Day.WE, Day.FR]};
    const [javaslat] = SuggestionUtil.generateSuggestions(
      new Map([[1, makeMass({periodId: 15, rrule: tarolt()})]]),
      new Map([[1, makeMass({periodId: 15, rrule: modositott})]]),
      [],
    );

    expect(javaslat.changes).toEqual({rrule: modositott});
  });

  it('a null megjegyzés és típuslista ugyanaz, mint az üres', () => {
    expect(SuggestionUtil.isMassUnchanged(
      makeMass({comment: null, types: null}),
      makeMass({comment: '', types: []}),
    )).toBeTrue();
  });

  it('a kitöltött típuslista a null-hoz képest változás', () => {
    expect(SuggestionUtil.isMassUnchanged(
      makeMass({types: null}),
      makeMass({types: [MassType.FAMILY]}),
    )).toBeFalse();
  });
});

describe('SuggestionUtil.mergeMasses', () => {
  it('DELETED eltávolítja a misét a bázisból', () => {
    const base = [makeMass({id: 1, title: 'A'})];
    const suggestions: Suggestion[] = [{massId: 1, massState: MassState.DELETED, changes: {}}];
    expect(SuggestionUtil.mergeMasses(base, suggestions)).toEqual([]);
  });

  it('MODIFIED átírja a meglévő misét', () => {
    const base = [makeMass({id: 1, title: 'A'})];
    const suggestions: Suggestion[] = [{massId: 1, massState: MassState.MODIFIED, changes: {title: 'B'}}];
    const result = SuggestionUtil.mergeMasses(base, suggestions);
    expect(result.length).toBe(1);
    expect(result[0].title).toBe('B');
  });

  it('üres suggestions -> változatlan bázis', () => {
    const base = [makeMass({id: 1, title: 'A'})];
    const result = SuggestionUtil.mergeMasses(base, []);
    expect(result.length).toBe(1);
    expect(result[0].title).toBe('A');
  });
});

describe('SuggestionUtil.modifiedSuggestions', () => {
  it('üres == üres -> false', () => {
    expect(SuggestionUtil.modifiedSuggestions([], [])).toBe(false);
  });

  it('eltérő hossz -> true', () => {
    const s: Suggestion[] = [{massId: 1, massState: MassState.DELETED, changes: {}}];
    expect(SuggestionUtil.modifiedSuggestions(s, [])).toBe(true);
  });

  it('azonos changes + massState -> false', () => {
    const s: Suggestion[] = [{massId: 1, massState: MassState.MODIFIED, changes: {title: 'B'}}];
    const a: Suggestion[] = [{massId: 1, massState: MassState.MODIFIED, changes: {title: 'B'}}];
    expect(SuggestionUtil.modifiedSuggestions(s, a)).toBe(false);
  });

  it('eltérő changes -> true', () => {
    const s: Suggestion[] = [{massId: 1, massState: MassState.MODIFIED, changes: {title: 'B'}}];
    const a: Suggestion[] = [{massId: 1, massState: MassState.MODIFIED, changes: {title: 'C'}}];
    expect(SuggestionUtil.modifiedSuggestions(s, a)).toBe(true);
  });

  it('eltérő massState -> true', () => {
    const s: Suggestion[] = [{massId: 1, massState: MassState.MODIFIED, changes: {}}];
    const a: Suggestion[] = [{massId: 1, massState: MassState.DELETED, changes: {}}];
    expect(SuggestionUtil.modifiedSuggestions(s, a)).toBe(true);
  });
});
