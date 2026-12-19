import {TestBed} from '@angular/core/testing';
import {of} from 'rxjs';
import {MAT_DIALOG_DATA, MatDialogRef} from '@angular/material/dialog';
import {provideTranslateService} from '@ngx-translate/core';

import {AddFullEventDialogComponent} from './add-full-event-dialog.component';
import {PeriodService} from '../../services/period.service';
import {GeneratedPeriod} from '../../model/generated-period';
import {DialogEvent} from '../../model/dialog-event';
import {Church} from '../../model/church';
import {MassUtil} from '../../util/mass-util';
import {Rite} from '../../enum/rites';
import {LanguageCode} from '../../enum/language-code';
import {Renum} from '../../enum/recurrence';
import {Day} from '../../enum/day';
import {DialogResponse} from '../../enum/dialog-response';

/**
 * #1000: az egyszeri alkalomnak nincs időszaka.
 *
 * A fejlesztői adat 98098-as miséje egyszeri alkalom (`daily`, `count: 1`, 2026-02-22),
 * de ismétlődő korából megmaradt az időszaka (Téli időszámítás) és a kizárásai. A
 * szerkesztő megnyitáskor visszatölti az időszakot, és újramentéskor a
 * `createEventByType()` az időszak elejére (2025-10-26) tette az alkalmat.
 */

const TELI: GeneratedPeriod = {
  id: 2001, periodId: 7, name: 'Téli időszámítás', weight: 4,
  startDate: '2025-10-26', endDate: '2026-03-29', color: '#ccc',
};

function egyszeri(overrides: Partial<DialogEvent> = {}): DialogEvent {
  return {
    period: TELI,
    rite: Rite.ROMAN_CATHOLIC,
    types: [],
    title: 'Szentmise',
    start: new Date('2026-02-22T07:00:00'),
    duration: {hours: 1},
    language: [LanguageCode.HU],
    renum: Renum.NONE,
    selectedDays: [],
    comment: '',
    editOne: false,
    experiod: [15, 17, 18],
    manualExperiod: [15],
    ...overrides,
  };
}

describe('MassUtil.createEventByType egyszeri alkalomnál (#1000)', () => {

  it('a saját napjára teszi, akkor is, ha időszak tapad hozzá', () => {
    const esemeny = MassUtil.createEventByType(egyszeri(), 98098);

    expect(esemeny.rrule).toEqual(jasmine.objectContaining({
      dtstart: '2026-02-22T07:00:00', freq: 'daily', count: 1,
    }));
  });

  it('az ismétlődő mise továbbra is az időszak elejéről indul', () => {
    const esemeny = MassUtil.createEventByType(egyszeri({renum: Renum.EVERY_WEEK, selectedDays: [Day.SU]}), 1);

    expect(esemeny.rrule.dtstart).toBe('2025-10-26T07:00:00');
  });
});

describe('AddFullEventDialogComponent egyszeri alkalom mentése (#1000)', () => {

  async function megnyit(event: DialogEvent) {
    await TestBed.configureTestingModule({
      imports: [AddFullEventDialogComponent],
      providers: [
        provideTranslateService(),
        {provide: MAT_DIALOG_DATA, useValue: {title: 'EDIT_MASS', existingPeriodIds: [7], event}},
        {provide: MatDialogRef, useValue: {close: jasmine.createSpy()}},
        {provide: PeriodService, useValue: {
          getSelectableGeneratedPeriodsByDate: jasmine.createSpy().and.returnValue(of([TELI])),
          getPeriodById: jasmine.createSpy().and.returnValue(null),
          getSpecialPeriodType: jasmine.createSpy().and.returnValue(null),
        }},
      ],
    }).compileComponents();

    const fixture = TestBed.createComponent(AddFullEventDialogComponent);
    fixture.detectChanges();
    return fixture.componentInstance;
  }

  it('a régi időszakot és kizárást nem viszi tovább, és a mise a saját napján marad', async () => {
    const dialog = await megnyit(egyszeri());
    expect(dialog.singleEvent).toBeTrue();

    dialog.onSave();

    expect(dialog.dialogRef.close).toHaveBeenCalledWith(DialogResponse.SAVE);
    expect(dialog.data.event.period).toBeNull();
    expect(dialog.data.event.manualExperiod).toBeNull();

    // Ahogy a church-calendar menti: a szerverre időszak és kizárás nélkül megy.
    const templom = {id: 40, name: 'Teszt', rite: Rite.ROMAN_CATHOLIC, timeZone: 'Europe/Budapest', masses: []} as Church;
    const esemeny = MassUtil.createEventByType(dialog.data.event, 98098);
    const mise = MassUtil.createMass(esemeny, dialog.data.event, templom, 98098);

    expect(mise.startDate).toBe('2026-02-22T07:00:00');
    expect(mise.periodId).toBeUndefined();
    expect(mise.manualExperiod ?? null).toBeNull();
  });

  it('ismétlődő misénél az időszak marad', async () => {
    const dialog = await megnyit(egyszeri({renum: Renum.EVERY_WEEK, selectedDays: [Day.SU], manualExperiod: null}));
    expect(dialog.singleEvent).toBeFalse();

    dialog.onSave();

    expect(dialog.dialogRef.close).toHaveBeenCalledWith(DialogResponse.SAVE);
    expect(dialog.data.event.period).toEqual(TELI);
  });
});
