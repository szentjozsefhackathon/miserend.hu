import {ComponentFixture, TestBed} from '@angular/core/testing';
import {MAT_DIALOG_DATA, MatDialogRef} from '@angular/material/dialog';
import {provideTranslateService, TranslateService} from '@ngx-translate/core';
import {of} from 'rxjs';

import {AddFullEventDialogComponent} from './add-full-event-dialog.component';
import {PeriodService} from '../../services/period.service';
import {MassUtil} from '../../util/mass-util';
import {Mass} from '../../model/mass';
import {Rite} from '../../enum/rites';
import {Day} from '../../enum/day';
import {Renum} from '../../enum/recurrence';
import {DialogResponse} from '../../enum/dialog-response';

/**
 * #ISSUE: a hónap n. napjára szóló szabályban több hét-nap is állhat (első csütörtök és
 * első péntek, első péntek és első szombat): az átállás így vonta össze a régi sorokat. A
 * dialógus „Ezen a napon” mezője egy napot mutat, a #453 óta a mentett tömb elsőjét, és
 * mentéskor ebből lett a szabály. A változatlan mentés is eldobta a többi napot.
 *
 * Az időszakokat a valódi PeriodService adja, a misék a fejlesztői adatbázis sorai.
 */

const IDOSZAKOK = {
  periods: [
    {id: 7, name: 'Téli időszámítás', weight: 4, startMonthDay: null, endMonthDay: null, startPeriodId: 4, endPeriodId: 3,
      allInclusive: false, multiDay: true, specialType: null, selectable: 1, color: '#6EC6FF'},
    {id: 8, name: 'Nyári időszámítás', weight: 5, startMonthDay: null, endMonthDay: null, startPeriodId: 3, endPeriodId: 4,
      allInclusive: false, multiDay: true, specialType: null, selectable: 1, color: '#FFD480'},
    {id: 10, name: 'Egész évben', weight: 1, startMonthDay: null, endMonthDay: null, startPeriodId: 1, endPeriodId: 2,
      allInclusive: true, multiDay: true, specialType: null, selectable: 1, color: '#807e7e'},
  ],
  generatedPeriods: [
    {id: 788, periodId: 7, name: 'Tél', weight: 4, startDate: '2026-10-25', endDate: '2027-03-28', color: '#6EC6FF'},
    {id: 789, periodId: 8, name: 'Nyár', weight: 5, startDate: '2026-03-29', endDate: '2026-10-25', color: '#FFD480'},
    {id: 790, periodId: 10, name: 'Egész évben', weight: 1, startDate: '2026-01-01', endDate: '2027-01-01', color: '#CCCCCC'},
  ],
};

/** A szerver alakja (`CalModel::toArray`), a MySQL rendezett JSON-kulcsaival. */
function szerverrol(mezok: Partial<Mass>): Mass {
  return {
    id: 0, churchId: 1, externalCalendarId: null, periodId: null, title: 'Szentmise', types: [],
    rite: Rite.ROMAN_CATHOLIC, startDate: '', duration: null, rrule: null, experiod: null, manualExperiod: null,
    exdate: null, lang: 'hu', comment: '', locationLat: null, locationLon: null, locationName: null, imported: false,
    ...mezok,
  } as Mass;
}

const csutortokPentek = () => szerverrol({
  id: 98231, periodId: 10, startDate: '2026-01-01T18:00:00',
  rrule: {freq: 'monthly', until: '2026-12-31T23:59:59', dtstart: '2026-01-01T18:00:00', bysetpos: 1,
    byweekday: [Day.TH, Day.FR]} as any,
});

const pentekSzombat = () => szerverrol({
  id: 122357, periodId: 8, startDate: '2026-03-29T18:00:00', experiod: [15, 17],
  rrule: {freq: 'monthly', until: '2026-10-25T23:59:59', dtstart: '2026-03-29T18:00:00', bysetpos: 1,
    byweekday: [Day.FR, Day.SA]} as any,
});

/** Ugyanaz a nap kétszer. A jelentése egy nap, de a változatlan mentés ezt se írja át. */
const ketszerPentek = () => szerverrol({
  id: 101611, periodId: 7, startDate: '2026-10-25T07:00:00', experiod: [8],
  rrule: {freq: 'monthly', until: '2027-03-28T23:59:59', dtstart: '2026-10-25T07:00:00', bysetpos: 5,
    byweekday: [Day.FR, Day.FR]} as any,
});

describe('a több napos „hónap n. napja” szabály a szerkesztőben (#ISSUE)', () => {

  let periodService: PeriodService;
  let fixture: ComponentFixture<AddFullEventDialogComponent>;

  beforeEach(() => {
    periodService = new PeriodService({get: () => of(IDOSZAKOK)} as any, jasmine.createSpyObj('MatSnackBarService', ['error']));
  });

  /**
   * Ahogy a naptár megnyitja (`openMassFromList`): a mise időszaka a kezdés napjára. A
   * `whenStable` kivárja az ngModel késleltetett írását, különben az a lebontás után futna.
   */
  async function megnyit(mise: Mass): Promise<AddFullEventDialogComponent> {
    const esemeny = MassUtil.massToDialogEvent(mise);
    esemeny.period = periodService.getCurrentGeneratedPeriodByPeriodId(mise.periodId, new Date(mise.startDate));

    TestBed.configureTestingModule({
      imports: [AddFullEventDialogComponent],
      providers: [
        provideTranslateService({lang: 'hu'}),
        {provide: MAT_DIALOG_DATA, useValue: {title: 'EDIT_MASS', event: esemeny, existingPeriodIds: []}},
        {provide: MatDialogRef, useValue: {close: jasmine.createSpy('close')}},
        {provide: PeriodService, useValue: periodService},
      ],
    });
    TestBed.inject(TranslateService).setTranslation('hu', {
      DAYS: {MO: 'Hétfő', TU: 'Kedd', WE: 'Szerda', TH: 'Csütörtök', FR: 'Péntek', SA: 'Szombat', SU: 'Vasárnap'},
      SELECTED_DAY_STORED: 'Napok: {{days}}.',
    });
    fixture = TestBed.createComponent(AddFullEventDialogComponent);
    fixture.detectChanges();
    await fixture.whenStable();
    return fixture.componentInstance;
  }

  /** A naptár mentési útja (`ChurchCalendarComponent.openFullDialog`): a dialógus eseményéből szabály. */
  function mentettSzabaly(dialogus: AddFullEventDialogComponent, mise: Mass) {
    const esemeny = dialogus.data.event;
    return MassUtil.createEventByType(esemeny, mise.id, periodService.getSpecialPeriodType(esemeny.period?.periodId)).rrule;
  }

  /** Az „Ezen a napon” mező alatti megjegyzés. */
  function napMegjegyzes(): string {
    fixture.detectChanges();
    const megjegyzes = (fixture.nativeElement as HTMLElement).querySelector('.mentett-napok');
    return megjegyzes?.textContent?.trim() ?? '';
  }

  for (const [nev, mise] of [
    ['első csütörtök és első péntek', csutortokPentek],
    ['első péntek és első szombat, kizárt időszakokkal', pentekSzombat],
    ['ugyanaz a nap kétszer', ketszerPentek],
  ] as [string, () => Mass][]) {
    it(`${nev}: a változatlan mentés minden mentett napot megtart`, async () => {
      const dialogus = await megnyit(mise());

      dialogus.onSave();

      expect(dialogus.dialogRef.close).toHaveBeenCalledWith(DialogResponse.SAVE);
      const szabaly = mentettSzabaly(dialogus, mise());
      expect(szabaly.byweekday).toEqual(mise().rrule!.byweekday);
      expect(szabaly.bysetpos).toBe(mise().rrule!.bysetpos);
    });
  }

  it('a mező alatt kiírja a mentett napokat', async () => {
    const dialogus = await megnyit(csutortokPentek());

    expect(dialogus.selectedDays).toBe(Day.TH);
    expect(napMegjegyzes()).toBe('Napok: csütörtök, péntek.');
  });

  it('egy napnál nincs megjegyzés, a kétszer mentett egy napnál sem', async () => {
    const egynapos = csutortokPentek();
    egynapos.rrule!.byweekday = [Day.FR];
    await megnyit(egynapos);
    expect(napMegjegyzes()).toBe('');

    TestBed.resetTestingModule();
    await megnyit(ketszerPentek());
    expect(napMegjegyzes()).toBe('');
  });

  it('ha a napot átállítja, csak a kiválasztott nap marad', async () => {
    const dialogus = await megnyit(pentekSzombat());

    dialogus.selectedDays = Day.SU;
    dialogus.onSelectedDaysChange();
    dialogus.onSave();

    expect(mentettSzabaly(dialogus, pentekSzombat()).byweekday).toEqual([Day.SU]);
  });

  it('ha az ismétlődést átállítja, a látható nap marad', async () => {
    const dialogus = await megnyit(pentekSzombat());

    dialogus.data.event.renum = Renum.SECOND_WEEK;
    dialogus.onRenumChange();
    dialogus.onSave();

    const szabaly = mentettSzabaly(dialogus, pentekSzombat());
    expect(szabaly.bysetpos).toBe(2);
    expect(szabaly.byweekday).toEqual([Day.FR]);
  });

  it('oda-vissza váltás után újra a mentett napok mennek', async () => {
    const dialogus = await megnyit(csutortokPentek());

    dialogus.data.event.renum = Renum.EVERY_WEEK;
    dialogus.onRenumChange();
    dialogus.data.event.renum = Renum.FIRST_WEEK;
    dialogus.onRenumChange();
    dialogus.onSave();

    expect(mentettSzabaly(dialogus, csutortokPentek()).byweekday).toEqual([Day.TH, Day.FR]);
  });
});
